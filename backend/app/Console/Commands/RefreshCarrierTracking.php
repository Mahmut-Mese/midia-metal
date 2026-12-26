<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Shipping\PalletwaysGateway;
use App\Shipping\ShippingManager;
use Illuminate\Console\Command;
use Throwable;

class RefreshCarrierTracking extends Command
{
    protected $signature = 'shipping:refresh-tracking
        {--limit=50 : Maximum orders per run, from 1 to 500}
        {--palletways-only : Refresh only Palletways shipments, including those in mixed orders}';

    protected $description = 'Refresh active carrier shipments; never creates or cancels bookings';

    public function handle(ShippingManager $shipping): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) {
            $this->error('--limit must be between 1 and 500.');

            return self::INVALID;
        }
        $palletwaysOnly = $this->option('palletways-only');
        $query = Order::query()->where('order_channel', 'website')->where('shipping_provider', 'direct_carriers')
            ->whereNotIn('status', ['cancelled', 'collected', 'ready_for_collection'])
            ->where(fn ($query) => $query->whereNull('payment_status')->orWhereNotIn('payment_status', ['refunded', 'manual_refund_pending']))
            ->where(fn ($query) => $query->whereNull('shipping_status')->orWhereNotIn('shipping_status', ['delivered', 'voided', 'return_to_sender']))
            ->whereNotNull('shipping_metadata->shipments')
            ->orderBy('shipping_metadata->tracking_polled_at')->orderBy('id');

        // Filter booked parcels before applying the limit. A mixed order may still
        // have open DPD shipments long after its Palletways delivery is complete.
        $orders = $palletwaysOnly
            ? $query->whereNotNull('shipping_metadata->selected_delivery_option->carrier_options->palletways')
                ->cursor()->filter([PalletwaysGateway::class, 'hasTrackableShipment'])->take($limit)->collect()
            : $query->limit($limit)->get();
        $failed = 0;
        foreach ($orders as $order) {
            try {
                // The manager serializes this with label and cancellation actions.
                if ($palletwaysOnly) {
                    $shipping->refreshTracking($order, 'palletways');
                } else {
                    $shipping->refreshTracking($order);
                }
            } catch (Throwable) {
                $failed++;
                $this->warn('Tracking could not be refreshed for order '.$order->id.'. Retry from admin to view the carrier message.');
            }
        }
        $this->info(($orders->count() - $failed).' refreshed; '.$failed.' failed. No bookings created.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
