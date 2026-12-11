<?php

namespace App\Console\Commands;

use App\Shipping\DpdPickupService;
use Illuminate\Console\Command;

class BookDpdPickups extends Command
{
    protected $signature = 'shipping:book-dpd-pickups';

    protected $description = 'Request one DPD collection for the parcels marked ready in admin';

    public function handle(DpdPickupService $service): int
    {
        $pickup = $service->bookReady();
        if ($pickup === null) {
            $this->info('No parcels are awaiting a DPD collection.');

            return self::SUCCESS;
        }
        if ($pickup->status !== 'booked') {
            $this->error($pickup->error);

            return self::FAILURE;
        }
        $this->info("DPD collection {$pickup->reference} booked for {$pickup->collection_date->toDateString()} ({$pickup->parcel_count} parcels).");

        return self::SUCCESS;
    }
}
