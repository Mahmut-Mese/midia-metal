<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Shipping\DpdPickupOrders;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
        $order->loadMissing(self::pickupRelations());
        $entry = $order->dpdPickupOrder;
        $pickup = $entry?->pickup;
        // Clearing a ready mark before booking leaves the order without a collection.
        if ($entry?->status === 'cancelled' && $pickup === null) {
            $entry = null;
        }
        $readiness = DpdPickupOrders::readiness($order);
        $summary = $readiness['summary'];
        $canQueue = ! $entry || in_array($entry->status, ['failed', 'cancelled'], true);

        return array_merge($order->toArray(), [
            'can_mark_dpd_ready' => $summary !== null && $canQueue,
            'dpd_ready_warning' => $canQueue || $entry->status === 'ready' ? $readiness['warning'] : null,
            'dpd_pickup' => $entry ? [
                'id' => $entry->id,
                'status' => $entry->status,
                'reference' => $pickup?->reference ?: $pickup?->collection_code,
                'collection_date' => $pickup?->collection_date?->toDateString(),
                'parcel_count' => $entry->status === 'cancelled' ? null : ($pickup?->parcel_count ?? $summary['parcel_count'] ?? null),
                'order_count' => $entry->status === 'cancelled' ? null : ($pickup?->orders_count ?? 1),
                'error' => $pickup?->error,
                'updated_at' => $entry->updated_at?->toIso8601String(),
            ] : null,
        ]);
    }
}
