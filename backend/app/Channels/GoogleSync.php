<?php

namespace App\Channels;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class GoogleSync
{
    public function __construct(private GoogleAds $ads, private GoogleMerchant $merchant) {}

    public function run(): void
    {
        if (! app()->environment('production')) {
            return;
        }
        Cache::lock('channels:google:sync', 900)->get(function () {
            foreach (['conversions' => $this->ads, 'reports' => $this->ads, 'diagnostics' => $this->merchant] as $task => $service) {
                try {
                    $service->$task();
                } catch (Throwable) {
                    Log::warning("Google $task incomplete. Check the channel configuration and account.");
                }
            }
        });
    }
}
