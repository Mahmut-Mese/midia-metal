<?php

namespace App\Shipping;

use App\Models\Order;
use App\Services\CustomerOrderStatusNotificationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ShippingManager
{
    // DPD permits 99 parcels and labels can require separate bounded requests.
    private const ACTION_LOCK_SECONDS = 3600;

    public function __construct(
        private ParcelBuilder $parcelBuilder,
        private ShippingGateway $gateway,
        private CustomerOrderStatusNotificationService $orderStatusNotifications,
    ) {}

    public function gateway(): ShippingGateway
    {
        return $this->gateway;
    }

    public function createLabel(Order $order, bool $palletwaysDraft = false, bool $dpdTestLabelsOnly = false): Order
    {
        if (($order->order_channel ?? 'website') !== 'website') {
            throw new \RuntimeException('Use the marketplace dispatch workflow for this order.');
        }

        return Cache::lock('carrier-booking:'.$order->id, self::ACTION_LOCK_SECONDS)->block(1, function () use ($order, $palletwaysDraft, $dpdTestLabelsOnly) {
            $order->refresh();
            $parcelPlan = $this->resolveParcelPlanForOrder($order);
            $parcelPlan['palletways_draft'] = $palletwaysDraft;
            $parcelPlan['dpd_test_labels_only'] = $dpdTestLabelsOnly;
            DpdPickupOrders::removeInvalidReadyMark($order);

            return $this->persist($order, $this->gateway()->createLabel($order, $parcelPlan));
        });
    }

    /** Only called after claiming the marketplace order in the dispatch ledger. */
    public function createMarketplaceLabel(Order $order, array $plan, array $address): array
    {
        if (! app()->environment('production') || config('services.shipping.mock')
            || rtrim((string) config('services.shipping.carriers.dpd.base_url'), '/') !== 'https://api.customers.dpd.co.uk'
            || ! in_array($order->order_channel, ['amazon-uk', 'ebay-uk'], true)
            || $order->fulfilment_owner !== 'seller' || $order->payment_method !== 'marketplace'
            || count($plan['parcels']) !== 1 || $plan['parcels'][0]['carrier'] !== 'dpd') {
            throw new BookingNotCreated('Marketplace booking is not available for this parcel.');
        }

        return app(DpdGateway::class)->marketplaceLabel($order->order_number, $address, $plan);
    }

    /**
     * @param  array<string, mixed>  $toAddress
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function quoteOptions(array $toAddress, array $items = [], array $context = []): array
    {
        $parcelPlan = $this->parcelBuilder->buildForCheckoutItems($items);

        $options = $this->gateway()->quote($toAddress, $items, array_merge($context, $parcelPlan));

        return array_map(fn ($option) => array_merge($option, [
            'parcel_signature' => self::parcelSignature($parcelPlan['parcels']),
            'address_signature' => self::addressSignature($toAddress),
        ]), $options);
    }

    public function refreshTracking(Order $order, ?string $carrier = null): Order
    {
        return Cache::lock('carrier-booking:'.$order->id, self::ACTION_LOCK_SECONDS)->block(1, function () use ($order, $carrier) {
            $order->refresh();

            try {
                $gateway = $this->gateway();
                if ($carrier === null) {
                    return $this->persist($order, $gateway->track($order));
                }
                if (! $gateway instanceof DirectCarrierGateway) {
                    throw new \RuntimeException('Carrier-specific tracking is unavailable for this integration.');
                }
                // A draft may have been removed or the order refunded while waiting for this lock.
                if ($carrier === 'palletways' && ! PalletwaysGateway::hasTrackableShipment($order)) {
                    return $order;
                }

                return $this->persist($order, $gateway->track($order, $carrier));
            } finally {
                // Advance failed orders too, so one unavailable account cannot
                // starve other orders in bounded scheduled batches.
                $order->refresh();
                $order->update(['shipping_metadata' => array_merge((array) $order->shipping_metadata, ['tracking_polled_at' => now()->toIso8601String()])]);
            }
        });
    }

    /** Attach a carrier-paid consignment without issuing a fresh booking for any order line. */
    public function confirmTuffnells(Order $order, ?string $trackingNumber): Order
    {
        return Cache::lock('carrier-booking:'.$order->id, self::ACTION_LOCK_SECONDS)->block(1, function () use ($order, $trackingNumber) {
            $gateway = $this->gateway();
            if (! $gateway instanceof DirectCarrierGateway || $order->refresh()->isClickAndCollect()) {
                throw new \RuntimeException('This order cannot be linked to a Tuffnells consignment.');
            }

            return $this->persist($order, $gateway->confirmTuffnells($order, $trackingNumber));
        });
    }

    /**
     * Request carrier cancellation. This does not refund the customer's payment.
     */
    public function voidShipment(Order $order, ?string $carrier = null): Order
    {
        return Cache::lock('carrier-booking:'.$order->id, self::ACTION_LOCK_SECONDS)->block(1, function () use ($order, $carrier) {
            $order->refresh();

            $gateway = $this->gateway();
            if ($carrier !== null && ! $gateway instanceof DirectCarrierGateway) {
                throw new \RuntimeException('Carrier-specific cancellation is unavailable for this integration.');
            }

            $updated = $this->persist($order, $gateway instanceof DirectCarrierGateway ? $gateway->voidShipment($order, $carrier) : $gateway->voidShipment($order));
            DpdPickupOrders::removeInvalidReadyMark($updated);

            return $updated;
        });
    }

    public function retrievePalletwaysLabels(Order $order, bool $forceRefresh = false): Order
    {
        return Cache::lock('carrier-booking:'.$order->id, self::ACTION_LOCK_SECONDS)->block(1, function () use ($order, $forceRefresh) {
            $order->refresh();
            $gateway = $this->gateway();
            if (! $gateway instanceof DirectCarrierGateway) {
                throw new \RuntimeException('Palletways label retrieval is unavailable for this integration.');
            }

            return $this->persist($order, $gateway->retrievePalletwaysLabels($order, $forceRefresh));
        });
    }

    public static function parcelSignature(array $parcels): string
    {
        return hash('sha256', json_encode($parcels, JSON_THROW_ON_ERROR));
    }

    public static function addressSignature(array $address): string
    {
        $normalized = [];
        foreach (['street1', 'street2', 'city', 'postcode', 'county', 'country'] as $key) {
            $normalized[$key] = strtolower(preg_replace('/\s+/', ' ', trim((string) ($address[$key] ?? ''))));
        }
        $normalized['postcode'] = str_replace(' ', '', $normalized['postcode']);
        if (in_array($normalized['country'], ['', 'uk', 'gb', 'united kingdom'], true)) {
            $normalized['country'] = 'gb';
        }

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    public static function checkoutAddress(array $data): array
    {
        return [
            'residential' => blank($data['shipping_company_name'] ?? null),
            'street1' => $data['shipping_address_line1'] ?? '',
            'street2' => $data['shipping_address_line2'] ?? '',
            'city' => $data['shipping_city'] ?? '',
            'postcode' => $data['shipping_postcode'] ?? '',
            'county' => $data['shipping_county'] ?? '',
            'country' => $data['shipping_country'] ?? 'GB',
        ];
    }

    /**
     * Validate a shipping address via the courier.
     *
     * @param  array<string, mixed>  $address
     * @return array{valid: bool, messages: array<int, string>, verified_address: array<string, mixed>|null}
     */
    public function validateAddress(array $address): array
    {
        return $this->gateway()->validateAddress($address);
    }

    private function persist(Order $order, array $payload): Order
    {
        // Refunds can complete during a carrier request. Lock only the local write,
        // so a delayed tracking response cannot reopen a cancelled order.
        [$updatedOrder, $previousOrderStatus] = DB::transaction(function () use ($order, $payload) {
            $current = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $previousStatus = $current->status;
            $this->applyShippingUpdate($current, $payload);

            return [$current, $previousStatus];
        });

        $updatedOrder->load('items');
        if ($updatedOrder->status !== $previousOrderStatus) {
            $this->orderStatusNotifications->send($updatedOrder, $previousOrderStatus);
        }

        return $updatedOrder;
    }

    private function applyShippingUpdate(Order $order, array $payload): void
    {
        $trackingStatus = $payload['shipping_status'] ?? $order->shipping_status;
        $nextOrderStatus = in_array($order->payment_status, ['refunded', 'manual_refund_pending'], true)
            ? $order->status
            : $this->mapTrackingStatusToOrderStatus((string) $trackingStatus, (string) $order->status);
        $existingMetadata = is_array($order->shipping_metadata) ? $order->shipping_metadata : [];
        $payloadMetadata = is_array($payload['shipping_metadata'] ?? null) ? $payload['shipping_metadata'] : [];
        $mergedMetadata = array_merge($existingMetadata, $payloadMetadata);

        $order->update(array_filter([
            'tracking_number' => $payload['tracking_number'] ?? $order->tracking_number,
            'shipping_provider' => $payload['shipping_provider'] ?? $order->shipping_provider,
            'shipping_carrier' => $payload['shipping_carrier'] ?? $order->shipping_carrier,
            'shipping_service' => $payload['shipping_service'] ?? $order->shipping_service,
            'shipping_status' => $trackingStatus,
            'shipping_shipment_id' => $payload['shipping_shipment_id'] ?? $order->shipping_shipment_id,
            'shipping_label_url' => $payload['shipping_label_url'] ?? $order->shipping_label_url,
            'shipping_tracking_url' => $payload['shipping_tracking_url'] ?? $order->shipping_tracking_url,
            'shipping_metadata' => $mergedMetadata,
            'status' => $nextOrderStatus,
        ], static fn ($value) => $value !== null));
    }

    private function mapTrackingStatusToOrderStatus(string $shippingStatus, string $currentOrderStatus): string
    {
        if ($currentOrderStatus === 'cancelled') {
            return $currentOrderStatus;
        }

        return match ($shippingStatus) {
            'pre_transit' => in_array($currentOrderStatus, ['pending', 'processing'], true) ? 'processing' : $currentOrderStatus,
            'in_transit', 'out_for_delivery' => 'shipped',
            'delivered' => 'delivered',
            'voided' => $currentOrderStatus,
            default => $currentOrderStatus,
        };
    }

    /**
     * @return array{parcels: array<int, array<string, mixed>>, parcel_summary: array<string, mixed>}
     */
    private function resolveParcelPlanForOrder(Order $order): array
    {
        $storedParcels = data_get($order->shipping_metadata, 'selected_delivery_option.parcels');
        $storedSummary = data_get($order->shipping_metadata, 'selected_delivery_option.parcel_summary');

        if (is_array($storedParcels) && count($storedParcels) > 0) {
            return [
                'parcels' => $storedParcels,
                'parcel_summary' => is_array($storedSummary) ? $storedSummary : [
                    'parcel_count' => count($storedParcels),
                ],
            ];
        }

        return $this->parcelBuilder->buildForOrder($order);
    }
}
