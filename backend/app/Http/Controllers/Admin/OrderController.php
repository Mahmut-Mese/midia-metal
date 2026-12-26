<?php

namespace App\Http\Controllers\Admin;

use App\Channels\ChannelOrders;
use App\Channels\MarketplaceCustomer;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminOrderResource;
use App\Models\Order;
use App\Services\CustomerOrderRequestNotificationService;
use App\Services\CustomerOrderStatusNotificationService;
use App\Services\StripeGateway;
use App\Services\StripeRefundAccounting;
use App\Shipping\PalletwaysCancellation;
use App\Shipping\ShippingManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class OrderController extends Controller
{
    public function __construct(
        private ShippingManager $shippingManager,
        private CustomerOrderRequestNotificationService $orderRequestNotifications,
        private CustomerOrderStatusNotificationService $orderStatusNotifications,
    ) {}

    public function index(Request $request, ChannelOrders $channels)
    {
        $query = Order::with(['items', ...AdminOrderResource::pickupRelations()])->withCount([
            'customerRequests',
            'customerRequests as unread_customer_requests_count' => fn ($customerRequestsQuery) => $customerRequestsQuery->where('read', false),
        ]);

        $channels->apply($query, $channels->filters($request));
        $search = trim((string) $request->search);
        if ($search !== '') {
            $query->where(function ($matches) use ($search) {
                $matches->where('order_number', 'like', "%{$search}%")
                    ->orWhere('external_order_ref', 'like', "%{$search}%")
                    ->orWhere(fn ($web) => $web->where('order_channel', 'website')
                        ->where(fn ($buyer) => $buyer->where('customer_name', 'like', "%{$search}%")
                            ->orWhere('customer_email', 'like', "%{$search}%")));
            });
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }

        $orders = $query->paginate(15);

        return response()->json($orders->through(fn ($order) => new AdminOrderResource($order)));
    }

    public function show(Order $order, MarketplaceCustomer $customers)
    {
        $resource = new AdminOrderResource($order->load(['items', 'customerRequests']));
        if ($order->order_channel === 'website') {
            return $resource;
        }

        return response()->json($resource->resolve() + $customers->detail($order))
            ->header('Cache-Control', 'private, no-store');
    }

    public function marketplaceCustomer(Order $order, MarketplaceCustomer $customers)
    {
        abort_unless($customers->canLoad($order), 403);
        try {
            $details = $customers->fetch($order);
        } catch (\Throwable) {
            // Provider errors can include contact information. Keep the rest of the order usable.
            return response()->json(['message' => 'Customer details are unavailable.'], 503)
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['marketplace_customer' => $details])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, Order $order)
    {
        [$order, $previousOrderStatus] = DB::transaction(function () use ($request, $order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $validated = $request->validate([
                'status' => $order->isClickAndCollect() ? 'sometimes|required|in:pending,processing,ready_for_collection,collected,cancelled' : 'missing',
                'payment_status' => 'missing',
                'notes' => 'nullable|string',
                'tracking_number' => 'missing',
            ], [
                'status.missing' => 'Delivery order status is updated automatically.',
                'payment_status.missing' => 'Payments and refunds update the payment status.',
            ]);
            $previousStatus = $order->status;
            if (isset($validated['status']) && $validated['status'] !== $previousStatus
                && DB::table('inventory_holds')->where('order_id', $order->id)->whereIn('status', ['released', 'dispatched'])->exists()) {
                throw new ConflictHttpException('Stock for this order has already been released or dispatched. Start a new order to reserve it again.');
            }
            $order->update($validated);

            return [$order, $previousStatus];
        }, 3);

        if ($order->status !== $previousOrderStatus) {
            $this->orderStatusNotifications->send($order, $previousOrderStatus);
        }

        return new AdminOrderResource($order->load(['items', 'customerRequests']));
    }

    public function confirmBankPayment(Request $request, Order $order)
    {
        $validated = $request->validate([
            'payment_received' => 'required|accepted',
            'amount_pence' => 'required|integer|min:1',
        ]);

        $order = DB::transaction(function () use ($order, $validated) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ((int) $validated['amount_pence'] !== (int) round($order->total * 100)) {
                throw ValidationException::withMessages(['amount_pence' => 'The order total has changed. Check the payment again.']);
            }
            $details = $order->bank_transfer_details;
            if ($order->isManualBankTransfer() && ($details['provider'] ?? null) === 'manual' && $order->payment_status === 'paid') {
                return $order;
            }
            if (! $order->canConfirmBankPayment()) {
                throw ValidationException::withMessages(['payment_status' => 'This order has no direct bank transfer awaiting confirmation.']);
            }
            $details['amount_remaining'] = 0;
            $order->update(['payment_status' => 'paid', 'bank_transfer_details' => $details]);

            return $order;
        }, 3);

        return new AdminOrderResource($order->load(['items', 'customerRequests']));
    }

    public function confirmBankRefund(Order $order)
    {
        $order = DB::transaction(function () use ($order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! $order->isManualBankTransfer() || ! in_array($order->payment_status, ['manual_refund_pending', 'refunded'], true)) {
                throw ValidationException::withMessages(['payment_status' => 'This order has no bank refund awaiting confirmation.']);
            }
            if ($order->payment_status === 'manual_refund_pending') {
                $order->update(['payment_status' => 'refunded']);
            }

            return $order;
        }, 3);

        if ($order->wasChanged('payment_status')) {
            $this->orderRequestNotifications->sendLatestForOrder($order, 'refund_completed');
        }

        return new AdminOrderResource($order->load(['items', 'customerRequests']));
    }

    public function destroy(Order $order)
    {
        return DB::transaction(function () use ($order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (PalletwaysCancellation::forOrder($order)['required'] ?? false) {
                return response()->json(['message' => 'Resolve the Palletways cancellation before deleting this order.'], 409);
            }
            if (data_get($order->shipping_metadata, 'tuffnells_booking.state') === 'booked'
                && collect($order->shipping_metadata['shipments'] ?? [])->where('provider', 'tuffnells')
                    ->contains(fn ($parcel) => in_array($parcel['status'] ?? '', ['pre_transit', 'in_transit', 'out_for_delivery', 'on_hold'], true))) {
                return response()->json(['message' => 'Resolve the active Tuffnells consignment before deleting this order.'], 409);
            }
            $entry = $order->dpdPickupOrder()->lockForUpdate()->first();
            $pastDelivery = $entry?->status === 'booked' && $order->status === 'delivered'
                && $entry->pickup?->collection_date !== null
                && $entry->pickup->collection_date->toDateString() < now('Europe/London')->toDateString();
            if ($entry && in_array($entry->status, ['booking', 'booked', 'cancelling', 'needs_review'], true) && ! $pastDelivery) {
                return response()->json(['message' => 'Resolve the DPD collection before deleting this order.'], 409);
            }
            if (DB::table('inventory_holds')->where('order_id', $order->id)->where('status', 'ordered')->exists()) {
                throw new ConflictHttpException('This order has reserved stock. Complete or cancel it before deleting it.');
            }
            $order->delete();

            return response()->json(['message' => 'Order deleted']);
        }, 3);
    }

    public function recordPalletwaysCancellation(Request $request, Order $order, PalletwaysCancellation $cancellation)
    {
        $input = $request->validate([
            'token' => 'required|string|size:64',
            'response' => 'required|string|max:500',
        ]);
        try {
            $order = $cancellation->record($order, $input['token'], $input['response'], $request->user()->id);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Another shipping action is in progress. Refresh the order and try again.'], 409);
        } catch (ConflictHttpException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }

        return new AdminOrderResource($order->load(['items', 'customerRequests']));
    }

    public function refund(Request $request, Order $order, StripeGateway $gateway, StripeRefundAccounting $refundAccounting)
    {
        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
        ]);

        if ($order->payment_status !== 'paid' && $order->payment_status !== 'partially_refunded') {
            return response()->json(['message' => 'Order is not paid or already fully refunded.'], 400);
        }

        if (! $order->stripe_payment_intent_id) {
            return response()->json(['message' => 'No Stripe payment intent found for this order.'], 400);
        }

        try {
            $refundParams = [
                'payment_intent' => $order->stripe_payment_intent_id,
            ];

            if (isset($validated['amount'])) {
                // Stripe expects amount in pence/cents
                $refundParams['amount'] = (int) round($validated['amount'] * 100);
            }

            $attempt = hash('sha256', json_encode([$order->id, $order->refunded_amount, $refundParams]));
            $refund = $gateway->createRefund($refundParams, 'admin-refund-'.$attempt);

            if (in_array($refund->status, ['succeeded', 'pending', 'requires_action'], true)) {
                $requestedFullRefund = ! isset($validated['amount'])
                    || round($validated['amount'], 2) >= round((float) $order->total - (float) $order->refunded_amount, 2);
                $previousOrderStatus = $order->status;
                // If reconciliation fails, leave the order pending and let the
                // webhook retry; do not invite another refund for the same request.
                $order->update(['payment_status' => 'refund_pending', 'refunded_amount' => null]);
                $order = $refundAccounting->sync($order, $refund);
                $newStatus = $order->payment_status;
                $isFullRefund = $newStatus === 'refunded' || ($newStatus === 'refund_pending' && $requestedFullRefund);
                if ($isFullRefund) {
                    $order->status = 'cancelled';
                    $order->saveOrFail();
                }
                if ($order->status !== $previousOrderStatus) {
                    $this->orderStatusNotifications->send($order, $previousOrderStatus);
                }
                $this->orderRequestNotifications->sendLatestForOrder(
                    $order,
                    $newStatus === 'refund_pending' ? 'refund_processing' : ($isFullRefund ? 'refund_completed' : 'partial_refund_completed'),
                );

                // Palletways requires manual intervention. Leave mixed carrier
                // groups intact and make the outstanding action visible.
                $manualCancellation = PalletwaysCancellation::forOrder($order)['required'] ?? false;
                if ($isFullRefund && ! $manualCancellation && ($order->shipping_shipment_id || ! empty(data_get($order->shipping_metadata, 'shipments')))) {
                    try {
                        $this->shippingManager->voidShipment($order);
                    } catch (\Throwable $e) {
                        Log::warning("Failed to void shipment for refunded order {$order->order_number}: ".$e->getMessage());
                    }
                }

                return response()->json([
                    'message' => $manualCancellation
                        ? 'Refund processed. Palletways still needs manual cancellation. Check the shipping details.'
                        : 'Refund processed successfully.',
                    'order' => new AdminOrderResource($order->fresh(['items', 'customerRequests'])),
                ]);
            }

            return response()->json(['message' => 'Refund could not be processed.'], 400);
        } catch (ApiErrorException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }
}
