<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('shipping:refresh-tracking --limit=50')->everyThirtyMinutes()
    ->withoutOverlapping(65)->when(fn () => (bool) config('services.shipping.tracking_poll_enabled', false));

// The live PHP CLI disables proc_open. Run the command inside the scheduler process.
Schedule::call(static function (): bool {
    if (Artisan::call('shipping:book-dpd-pickups') !== 0) {
        Log::error('DPD pickup booking failed. Check the pickup status in Admin Orders.');

        return false;
    }
    Log::info('DPD pickup scheduler completed.');

    return true;
})->name('shipping:book-dpd-pickups')->timezone('Europe/London')->dailyAt('13:55')->withoutOverlapping(5);
