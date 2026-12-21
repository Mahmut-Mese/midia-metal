<?php

namespace App\Jobs;

use App\Models\Order;
use App\Shipping\ShippingManager;
use App\Shipping\TuffnellsGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileTuffnellsConsignment implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public string $trackingNumber, public ?string $reference) {}

    public function handle(ShippingManager $shipping, TuffnellsGateway $gateway): void
    {
        $query = Order::query()->whereNotNull('shipping_metadata->booking_attempts->tuffnells');
        if (filled($this->reference)) {
            $order = $query->where('order_number', $this->reference)->first();
        } else {
            $order = (clone $query)->where('shipping_metadata->tuffnells_booking->tracking_number', $this->trackingNumber)->first();
            if (! $order) {
                // A card checkout has no tracking number until the very first event.
                // Resolve the reference here, then verify again under the order lock.
                $reference = TuffnellsGateway::orderReference($gateway->lookup($this->trackingNumber));
                if ($reference === null) {
                    return;
                }
                $order = $query->where('order_number', $reference)->first();
            }
        }

        // Other bookings on this carrier account are not shop orders.
        if (! $order || ! in_array(data_get($order->shipping_metadata, 'booking_attempts.tuffnells'),
            ['pending', 'awaiting_payment', 'complete'], true)) {
            return;
        }

        $shipping->confirmTuffnells($order, $this->trackingNumber);
    }
}
