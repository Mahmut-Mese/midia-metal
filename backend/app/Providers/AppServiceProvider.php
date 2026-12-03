<?php

namespace App\Providers;

use App\Shipping\DirectCarrierGateway;
use App\Shipping\ShippingGateway;
use App\Shipping\ShippingManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ShippingGateway::class, DirectCarrierGateway::class);

        // Shipping manager — uses gateway from the container
        $this->app->singleton(ShippingManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
