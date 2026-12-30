<?php

namespace App\Http\Resources;

use App\Channels\MarketplaceShipping;
use App\Models\AdminUser;
use App\Models\Order;
use App\Shipping\DpdPickupOrders;
use App\Shipping\DpdSandboxLabels;
use App\Shipping\PalletwaysCancellation;
use App\Shipping\PalletwaysDraft;
use App\Shipping\PalletwaysGateway;
use App\Shipping\TuffnellsBooking;
use App\Shipping\TuffnellsGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/** @mixin Order */
class AdminOrderResource extends JsonResource
{
    public static $wrap = null;

    public static function pickupRelations(): array
    {
        return ['dpdPickupOrder.pickup' => fn ($query) => $query->withCount('orders')];
    }

    public function toArray(Request $request): array
    {
        $order = $this->resource;
        $source = [
            'order_channel' => $order->order_channel ?? 'website',
            'order_attribution' => $order->order_attribution,
            'placed_at' => $order->placed_at?->toIso8601String(),
            'fulfilment_owner' => $order->fulfilment_owner ?? 'seller',
        ];
        if ($source['order_channel'] !== 'website') {
            // Detail only. Never return buyer fields, raw metadata or the label.
            if ($order->relationLoaded('customerRequests')) {
                $source['dispatch'] = app(MarketplaceShipping::class)->summary($order);
            }

            return $source + $this->pickupDetails($order, true) + $order->only([
                'id', 'order_number', 'status', 'payment_status', 'total', 'created_at',
                'external_order_ref', 'ship_by', 'tracking_acknowledgement',
            ]) + [
                'channel_exception' => match ($order->channel_exception) {
                    'allocation_required' => 'Check all SKUs and reserved stock. Order import will retry after correction.',
                    'order_changed' => 'Order changed after import. Reconcile quantities and shipment in the seller portal.',
                    'refund_review' => 'Check the refund amount in the seller portal.',
                    'seller_portal' => 'Manage this order in the seller portal. Website stock was not reserved.',
                    null => null,
                    default => 'Check the order in the seller portal before dispatch.',
                },
                'items' => $order->items->map->only(['product_name', 'product_price', 'quantity', 'sku']),
            ];
        }
        $palletways = config('services.shipping.carriers.palletways');
        $meta = $order->shipping_metadata ?? [];
        $hasPalletways = data_get($meta, 'selected_delivery_option.carrier_options.palletways') !== null;
        $lastEvent = last($meta['palletways_history'] ?? []);
        $cancellation = PalletwaysCancellation::forOrder($order);

        $superAdmin = $request->user()?->job_role === AdminUser::SUPER_ADMIN;
        $data = $order->toArray();
        if (! $superAdmin) {
            // Use the same restricted projection for lists, details and embedded carrier responses.
            $data = Arr::only($data, [
                'id', 'order_number', 'status', 'created_at', 'payment_method', 'payment_status',
                'total', 'refunded_amount', 'customer_name', 'customer_email', 'customer_phone',
                'company_name', 'shipping_address', 'notes', 'items', 'tracking_number', 'shipping_status',
                'shipping_provider', 'shipping_carrier', 'shipping_service', 'shipping_shipment_id',
                'shipping_label_url', 'shipping_tracking_url',
            ]);
            $data['shipping_metadata'] = Arr::only($meta, [
                'fulfilment_method', 'fulfillment_method', 'mode', 'shipments', 'tracking_detail',
                'selected_delivery_option', 'label_path', 'parcel_summary', 'parcels',
                'booking_attempts', 'dpd_booking', 'palletways_booking',
            ]);
        }
        $data += $source;
        if ($order->relationLoaded('items')) {
            foreach ($order->items as $index => $item) {
                if ($item->sku !== null) {
                    $data['items'][$index]['sku'] = $item->sku;
                }
            }
        }

        return array_merge($data, [
            'tuffnells_booking' => TuffnellsBooking::adminDetails($order),
            'can_book_tuffnells' => isset($meta['selected_delivery_option']['carrier_options']['tuffnells'])
                && (TuffnellsBooking::enabled() || (config('services.shipping.mock') && app()->environment('local', 'testing')))
                && TuffnellsGateway::canBook($order),
            'palletways_cancellation' => $cancellation,
            'palletways_draft_deleted' => ! $cancellation && empty($meta['palletways_booking'])
                && empty($meta['booking_attempts']['palletways'])
                && ($lastEvent['event'] ?? null) === 'deleted' && ($lastEvent['verified'] ?? false),
            'palletways_draft' => $hasPalletways ? app(PalletwaysDraft::class)->details($order) : null,
            'palletways_booking_mode' => $hasPalletways ? match (true) {
                config('services.shipping.mock') && app()->environment('local', 'testing') => 'mock',
                ! ($palletways['booking_enabled'] ?? false) => 'disabled',
                (bool) ($palletways['confirm_bookings'] ?? false) => 'confirm',
                default => 'draft',
            } : null,
            'can_book_palletways' => $hasPalletways && PalletwaysGateway::canBook($order),
            'can_confirm_bank_payment' => $superAdmin && $order->canConfirmBankPayment(),
            'can_retrieve_dpd_test_labels' => DpdSandboxLabels::canRetrieve($meta),
        ], $this->pickupDetails($order, false));
    }

    private function pickupDetails(Order $order, bool $marketplace): array
    {
        $order->loadMissing(self::pickupRelations());
        $entry = $order->dpdPickupOrder;
        [$status, $pickup] = match ($entry?->status) {
            'practice_ready' => ['ready', null],
            'practice_booked' => ['booked', null],
            default => [$entry?->status, $entry?->pickup],
        };
        // Clearing a ready mark before booking leaves the order without a collection.
        if (($status === 'cancelled' && $pickup === null) || ($marketplace && $order->status !== 'processing')) {
            $entry = null;
        }
        $readiness = DpdPickupOrders::readiness($order, $marketplace);
        $summary = $readiness['summary'];
        $error = $pickup?->error;
        if ($marketplace && ($error || $status === 'failed')) {
            $error = 'Check the dispatch deadline, label and pickup availability in MyDPD before trying again.';
        }
        $canQueue = ! $entry || in_array($status, ['failed', 'cancelled'], true);

        return [
            'can_mark_dpd_ready' => $summary !== null && $canQueue,
            'dpd_pickup_payment_confirmation_required' => ! $marketplace && $summary !== null && $canQueue
                && DpdPickupOrders::requiresPaymentConfirmation($order),
            'dpd_ready_warning' => $canQueue || $status === 'ready' ? $readiness['warning'] : null,
            'dpd_pickup' => $entry ? [
                'id' => $entry->id,
                'status' => $status,
                'reference' => $pickup?->reference ?: $pickup?->collection_code,
                'collection_date' => $pickup?->collection_date?->toDateString(),
                'parcel_count' => $status === 'cancelled' ? null : ($pickup?->parcel_count ?? $summary['parcel_count'] ?? null),
                'order_count' => $status === 'cancelled' ? null : ($pickup?->orders_count ?? 1),
                'error' => $error,
                'updated_at' => $entry->updated_at?->toIso8601String(),
            ] : null,
        ];
    }
}
