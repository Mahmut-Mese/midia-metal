<?php

namespace App\Shipping;

use App\Channels\DispatchBlocked;
use App\Channels\MarketplaceParcel;
use App\Channels\MarketplaceShipping;
use App\Models\DpdPickupOrder;
use App\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class DpdPickupOrders
{
    private const UNAVAILABLE = ['summary' => null, 'warning' => null];

    private const LABEL_REQUIRED = ['summary' => null, 'warning' => 'Create the shipping label for every DPD parcel before marking this order ready for pickup.'];

    public static function requiresPaymentConfirmation(Order $order): bool
    {
        return $order->payment_status === 'pending' && $order->isBankTransfer();
    }

    /** A ready mark by itself is insufficient if the payment changed after the order was packed. */
    public static function paymentAllowsCollection(DpdPickupOrder $entry): bool
    {
        return $entry->order->payment_status === 'paid'
            || (self::requiresPaymentConfirmation($entry->order)
                && $entry->payment_confirmed_by && $entry->payment_confirmed_at);
    }

    /** @return array{parcel_count: int, weight_kg: float}|null */
    public static function parcelSummary(Order $order, ?CarbonInterface $closes = null): ?array
    {
        return self::readiness($order, false, $closes)['summary'];
    }

    /** @return array{summary: array{parcel_count: int, weight_kg: float}|null, warning: string|null} */
    public static function readiness(Order $order, bool $includePractice = false, ?CarbonInterface $closes = null): array
    {
        if (($order->order_channel ?? 'website') !== 'website') {
            return ['summary' => app(MarketplaceShipping::class)->pickupSummary($order, $includePractice, $closes), 'warning' => null];
        }
        $metadata = $order->shipping_metadata ?? [];
        $option = $metadata['selected_delivery_option'] ?? [];
        $mock = ($metadata['mode'] ?? $option['mode'] ?? '') === 'mock';
        if (($order->payment_status !== 'paid' && ! self::requiresPaymentConfirmation($order))
            || ! in_array($order->status, ['pending', 'processing'], true)
            || ($metadata['fulfilment_method'] ?? $metadata['fulfillment_method'] ?? 'delivery') !== 'delivery'
            || ($mock && (! app()->environment('local', 'testing') || ! config('services.shipping.mock')))) {
            return self::UNAVAILABLE;
        }
        if (isset($option['environment']) && (! is_array($option['carrier_options'] ?? null) || ! is_string($option['environment'])
            || ! app(DirectCarrierGateway::class)->matchesAccountEnvironment($option))) {
            return self::UNAVAILABLE;
        }

        $shipments = collect($metadata['shipments'] ?? [])->where('provider', 'dpd')->values();
        if ($shipments->isEmpty() && empty($metadata['shipments']) && $order->shipping_provider === 'dpd') {
            $shipments->push([
                'shipment_id' => $order->shipping_shipment_id, 'tracking_number' => $order->tracking_number,
                'status' => $order->shipping_status, 'label_disk' => $metadata['label_disk'] ?? 'local',
                'label_path' => $metadata['label_path'] ?? null,
            ]);
        }
        $dpdOption = $option['carrier_options']['dpd'] ?? [];
        $allParcels = $option['parcels'] ?? $metadata['parcels'] ?? null;
        $parcels = $allParcels === null
            ? collect($dpdOption['parcels'] ?? [])
            : collect($allParcels)->filter(fn ($parcel) => ($parcel['carrier'] ?? null) === 'dpd'
                || (! isset($parcel['carrier']) && $order->shipping_provider === 'dpd'));
        if ($shipments->isEmpty()) {
            $expectsDpd = $parcels->isNotEmpty() || isset($option['carrier_options']['dpd'])
                || ($option['provider'] ?? $order->shipping_provider) === 'dpd'
                || in_array(strtolower((string) $order->shipping_carrier), ['dpd', 'dpd local'], true);

            return $expectsDpd ? self::LABEL_REQUIRED : self::UNAVAILABLE;
        }
        foreach ($shipments as $shipment) {
            if (! in_array($shipment['status'] ?? null, [null, '', 'pre_transit', 'voided'], true)) {
                return self::UNAVAILABLE;
            }
            $path = $shipment['label_path'] ?? '';
            if (($shipment['status'] ?? null) !== 'pre_transit' || empty($shipment['tracking_number']) || empty($shipment['shipment_id'])
                || ($shipment['label_disk'] ?? 'local') !== 'local' || ! is_string($path)) {
                return self::LABEL_REQUIRED;
            }
            $validPath = $mock
                ? str_starts_with($shipment['shipment_id'], 'test_dpd_') && $path === 'shipping/labels/'.$shipment['shipment_id'].'.txt'
                : dirname($path) === 'shipping-labels/dpd/'.$order->id && str_ends_with($path, '.html');
            if (! $validPath || ! Storage::disk('local')->exists($path)) {
                return self::LABEL_REQUIRED;
            }
        }

        if ($shipments->contains('dpd_test_label', true)) {
            // Only verified sandbox documents may share one masked number across several parcels.
            if (! DpdSandboxLabels::hasPickupLabels($order, $parcels->values()->all(), $shipments->all())) {
                return self::UNAVAILABLE;
            }
        } elseif ($shipments->pluck('tracking_number')->duplicates()->isNotEmpty()) {
            return self::UNAVAILABLE;
        }
        if ($parcels->isEmpty() && $allParcels === null) {
            // Legacy single-carrier records can have only the booked parcel summary.
            $summary = $dpdOption['parcel_summary']
                ?? ($order->shipping_provider === 'dpd' ? ($metadata['parcel_summary'] ?? $option['parcel_summary'] ?? []) : []);
            $weight = $summary['total_weight_kg'] ?? null;
            $expected = (int) ($summary['parcel_count'] ?? 0);
            if ($expected !== $shipments->count() || ! is_numeric($weight) || (float) $weight <= 0) {
                return $expected > $shipments->count() ? self::LABEL_REQUIRED : self::UNAVAILABLE;
            }
        } else {
            if ($parcels->count() !== $shipments->count() || $parcels->contains(fn ($parcel) => ! is_numeric($parcel['weight'] ?? null) || (float) $parcel['weight'] <= 0)) {
                return $parcels->count() > $shipments->count() ? self::LABEL_REQUIRED : self::UNAVAILABLE;
            }
            $references = $parcels->pluck('reference');
            $booked = $shipments->pluck('parcel_reference');
            // Old single-parcel bookings sometimes omit a reference. Multiple parcels must map one-to-one.
            if (($parcels->count() > 1 || ($references->first() && $booked->first()))
                && ($references->filter()->unique()->count() !== $parcels->count() || $references->sort()->values()->all() !== $booked->sort()->values()->all())) {
                return self::UNAVAILABLE;
            }
            $weight = $parcels->sum('weight');
        }

        return ['summary' => ['parcel_count' => $shipments->count(), 'weight_kg' => round((float) $weight, 3)], 'warning' => null];
    }

    public static function removeInvalidReadyMark(Order $order): void
    {
        $queued = $order->dpdPickupOrder()->where('status', 'ready');
        if ($queued->exists() && self::parcelSummary($order) === null) {
            $queued->update(['status' => 'cancelled', 'dpd_pickup_id' => null]);
        }
    }

    public function markReady(Order $order, ?int $paymentConfirmedBy = null): void
    {
        $marketplace = ($order->order_channel ?? 'website') !== 'website';
        if ($marketplace) {
            try {
                app(MarketplaceShipping::class)->verifyPickup($order);
            } catch (DispatchBlocked $e) {
                throw $e;
            } catch (Throwable) {
                throw new DispatchBlocked('Unable to check the marketplace order. Refresh and try again.');
            }
        }
        DB::transaction(function () use ($order, $paymentConfirmedBy, $marketplace) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (($order->order_channel ?? 'website') !== $locked->order_channel || $order->external_order_ref !== $locked->external_order_ref) {
                throw new ConflictHttpException('This order changed. Refresh before marking ready.');
            }
            $ready = $marketplace && app(MarketplaceParcel::class)->simulated($locked) ? 'practice_ready' : 'ready';
            $entry = $locked->dpdPickupOrder()->lockForUpdate()->first();
            if ($entry && ! in_array($entry->status, [$ready, 'failed', 'cancelled'], true)) {
                throw new ConflictHttpException('This order already belongs to a DPD collection. Refresh the order to see its current status.');
            }
            $readiness = self::readiness($locked, $marketplace);
            if ($readiness['summary'] === null) {
                throw new RuntimeException($readiness['warning'] ?? 'Pickup requires an active delivery order with payment confirmed or a pending bank transfer, saved DPD labels and confirmed parcel weights.');
            }
            if ($entry?->status === $ready) {
                return;
            }
            $pendingTransfer = self::requiresPaymentConfirmation($locked);
            if ($pendingTransfer && ! $paymentConfirmedBy) {
                throw new RuntimeException('Confirm you received payment by bank transfer, cash or card before marking this order ready for pickup.');
            }
            $entry ??= new DpdPickupOrder(['order_id' => $locked->id]);
            // This confirmation releases only the current pickup. It never settles the bank transfer.
            $entry->fill([
                'status' => $ready, 'dpd_pickup_id' => null,
                'payment_confirmed_by' => $pendingTransfer ? $paymentConfirmedBy : null,
                'payment_confirmed_at' => $pendingTransfer ? now() : null,
            ])->save();
        }, 3);
    }
}
