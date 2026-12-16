<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run in-process on hosts where PHP cannot start a subprocess.
Schedule::call(static function (): bool {
    if (Artisan::call('shipping:refresh-tracking', ['--limit' => 50]) !== 0) {
        Log::error('Carrier tracking refresh failed. Review the saved shipment statuses in Admin Orders.');

        return false;
    }

    return true;
})->name('shipping:refresh-tracking')->everyThirtyMinutes()->withoutOverlapping(65)
    ->when(fn () => (bool) config('services.shipping.tracking_poll_enabled', false));

// The live PHP CLI disables proc_open. Run the command inside the scheduler process.
Schedule::call(static function (): bool {
    if (Artisan::call('shipping:book-dpd-pickups') !== 0) {
        Log::error('DPD pickup booking failed. Check the pickup status in Admin Orders.');

        return false;
    }
    Log::info('DPD pickup scheduler completed.');

    return true;
})->name('shipping:book-dpd-pickups')->timezone('Europe/London')->dailyAt('13:55')->withoutOverlapping(5);
