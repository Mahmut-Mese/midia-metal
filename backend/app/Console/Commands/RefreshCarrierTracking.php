<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Shipping\ShippingManager;
use Illuminate\Console\Command;
use Throwable;

class RefreshCarrierTracking extends Command
{
    protected $signature = 'shipping:refresh-tracking {--limit=50 : Maximum orders per run, from 1 to 500}';

    protected $description = 'Refresh active carrier shipments; never creates or cancels bookings';

    public function handle(ShippingManager $shipping): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) {
            $this->error('--limit must be between 1 and 500.');

            return self::INVALID;
        }
        $orders = Order::query()->where('shipping_provider', 'direct_carriers')
            ->whereNotIn('status', ['cancelled', 'collected', 'ready_for_collection'])
            ->where(fn ($query) => $query->whereNull('payment_status')->orWhereNotIn('payment_status', ['refunded', 'manual_refund_pending']))
            ->where(fn ($query) => $query->whereNull('shipping_status')->orWhereNotIn('shipping_status', ['delivered', 'voided', 'return_to_sender']))
            ->whereNotNull('shipping_metadata->shipments')
            ->orderBy('shipping_metadata->tracking_polled_at')->orderBy('id')->limit($limit)->get();
        $failed = 0;
        foreach ($orders as $order) {
            try {
                // The manager serializes this with label and cancellation actions.
                $shipping->refreshTracking($order);
            } catch (Throwable) {
                $failed++;
                $this->warn('Tracking could not be refreshed for order '.$order->id.'. Retry from admin to view the carrier message.');
            }
        }
        $this->info(($orders->count() - $failed).' refreshed; '.$failed.' failed. No bookings created.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
