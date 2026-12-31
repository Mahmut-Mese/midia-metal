<?php

use App\Channels\ChannelConnections;
use App\Channels\ChannelDrafts;
use App\Channels\GoogleSync;
use App\Channels\MarketplaceShipping;
use App\Channels\StockSync;
use App\Inventory\CardHolds;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('inventory:expire-holds', function (CardHolds $holds) {
    $unresolved = $holds->expire();
    $this->info("Unresolved card reservations: $unresolved");

    return $unresolved ? 1 : 0;
})->purpose('Release only abandoned card reservations confirmed cancelled by Stripe');

Schedule::call(fn () => app(CardHolds::class)->expire())
    ->name('inventory:expire-holds')->everyFiveMinutes()->withoutOverlapping(15);

Artisan::command('channels:check-drafts', function (ChannelDrafts $drafts) {
    $this->info('Local drafts checked: '.$drafts->checkPending());
})->purpose('Review changed channel drafts locally without contacting sellers');

Schedule::call(fn () => app(ChannelDrafts::class)->checkPending())
    ->name('channels:check-drafts')->everyMinute()->withoutOverlapping(2);

Schedule::call(fn () => app(StockSync::class)->drain())
    ->name('channels:stock-retries')->everyMinute()->withoutOverlapping(5);

Schedule::call(fn () => app(MarketplaceShipping::class)->maintain())
    ->name('channels:dispatch')->everyMinute()->withoutOverlapping(10);

// Keep account reads away from the 13:55 UK pickup window.
Schedule::call(fn () => app(ChannelConnections::class)->checkNext())
    ->name('channels:check-accounts')->cron('2,12,22,32,42,52 * * * *')->withoutOverlapping(5)
    ->when(fn () => app(ChannelConnections::class)->enabled());

// Complete the order import before checking quantities against seller offers.
// Offset the longer tasks from the UK pickup at 13:55 and from each other.
foreach (['channels:sync-orders' => '1-59/5', 'channels:sync-listings' => '3-59/5'] as $command => $minutes) {
    Schedule::call(static function () use ($command) {
        if (Artisan::call($command) !== 0) {
            Log::error($command.' incomplete. Review channel status and seller portals.');
        }
    })->name($command)->cron($minutes.' * * * *')->withoutOverlapping(20)
        ->when(fn () => app()->environment('production'));
}

Schedule::call(fn () => app(GoogleSync::class)->run())
    ->name('channels:google')->cron('4-59/5 * * * *')->withoutOverlapping(15)
    ->when(fn () => app()->environment('production'));

// Run in-process on hosts where PHP cannot start a subprocess.
Schedule::call(static function (): bool {
    $options = ['--limit' => 50];
    if (! config('services.shipping.tracking_poll_enabled', false)) {
        $options['--palletways-only'] = true;
    }
    if (Artisan::call('shipping:refresh-tracking', $options) !== 0) {
        Log::error('Carrier tracking refresh failed. Review the saved shipment statuses in Admin Orders.');

        return false;
    }

    return true;
})->name('shipping:refresh-tracking')->everyThirtyMinutes()->withoutOverlapping(65)
    ->when(fn () => config('services.shipping.tracking_poll_enabled', false)
        || config('services.shipping.carriers.palletways.tracking_poll_enabled', false));

Schedule::command('shipping:book-dpd-pickups')->timezone('Europe/London')->dailyAt('13:55')->withoutOverlapping(5);
