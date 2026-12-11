<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('shipping:refresh-tracking --limit=50')->everyThirtyMinutes()
    ->withoutOverlapping(65)->when(fn () => (bool) config('services.shipping.tracking_poll_enabled', false));

Schedule::command('shipping:book-dpd-pickups')->timezone('Europe/London')->dailyAt('13:55')->withoutOverlapping(5);
