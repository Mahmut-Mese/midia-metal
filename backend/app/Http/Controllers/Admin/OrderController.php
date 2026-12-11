<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminOrderResource;
use App\Models\Order;
use App\Services\CustomerOrderRequestNotificationService;
use App\Services\CustomerOrderStatusNotificationService;
use App\Services\StripeGateway;
use App\Services\StripeRefundAccounting;
use App\Shipping\ShippingManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;

class OrderController extends Controller
{
    public function __construct(
        private ShippingManager $shippingManager,
        private CustomerOrderRequestNotificationService $orderRequestNotifications,
        private CustomerOrderStatusNotificationService $orderStatusNotifications,
    ) {}

    public function index(Request $request)
    {
        $query = Order::with(['items', ...AdminOrderResource::pickupRelations()])->withCount([
            'customerRequests',
            'customerRequests as unread_customer_requests_count' => fn ($customerRequestsQuery) => $customerRequestsQuery->where('read', false),
        ]);

        $search = trim((string) $request->search);
        if ($search !== '') {
            $query->where(function ($matches) use ($search) {
                $matches->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', "%{$search}%");
            });
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }

        $orders = $query->latest()->orderByDesc('id')->paginate(15);

        return response()->json($orders->through(fn ($order) => new AdminOrderResource($order)));
    }

    public function show(Order $order)
    {
        return new AdminOrderResource($order->load(['items', 'customerRequests']));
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
            $order->update($validated);

            return [$order, $previousStatus];
        }, 3);

        if ($order->status !== $previousOrderStatus) {
            $this->orderStatusNotifications->send($order, $previousOrderStatus);
        }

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
            $entry = $order->dpdPickupOrder()->lockForUpdate()->first();
            $pastDelivery = $entry?->status === 'booked' && $order->status === 'delivered'
                && $entry->pickup?->collection_date !== null
                && $entry->pickup->collection_date->toDateString() < now('Europe/London')->toDateString();
            if ($entry && in_array($entry->status, ['booking', 'booked', 'cancelling', 'needs_review'], true) && ! $pastDelivery) {
                return response()->json(['message' => 'Resolve the DPD collection before deleting this order.'], 409);
            }
            $order->delete();

            return response()->json(['message' => 'Order deleted']);
        }, 3);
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
                    $order->update(['status' => 'cancelled']);
                }
                if ($order->status !== $previousOrderStatus) {
                    $this->orderStatusNotifications->send($order, $previousOrderStatus);
                }
                $this->orderRequestNotifications->sendLatestForOrder(
                    $order,
                    $newStatus === 'refund_pending' ? 'refund_processing' : ($isFullRefund ? 'refund_completed' : 'partial_refund_completed'),
                );

                // Void the shipping label on full refund
                if ($isFullRefund && ($order->shipping_shipment_id || ! empty(data_get($order->shipping_metadata, 'shipments')))) {
                    try {
                        $this->shippingManager->voidShipment($order);
                    } catch (\Throwable $e) {
                        Log::warning("Failed to void shipment for refunded order {$order->order_number}: ".$e->getMessage());
                    }
                }

                return response()->json([
                    'message' => 'Refund processed successfully.',
                    'order' => new AdminOrderResource($order->fresh(['items', 'customerRequests'])),
                ]);
            }

            return response()->json(['message' => 'Refund could not be processed.'], 400);
        } catch (ApiErrorException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }
}
