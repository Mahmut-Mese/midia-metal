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

Schedule::command('shipping:book-dpd-pickups')->timezone('Europe/London')->dailyAt('13:55')->withoutOverlapping(5);
