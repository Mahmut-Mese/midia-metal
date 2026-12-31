<?php

namespace App\Channels;

/** Sandbox access is an exception for eBay only. Live credentials require an explicit production target. */
final class EbayEnvironment
{
    public static function sandbox(): bool
    {
        return config('marketplaces.ebay_environment') === 'sandbox';
    }

    public static function allows(string $channel): bool
    {
        if ($channel !== 'ebay-uk') {
            return app()->environment('production');
        }

        return match (config('marketplaces.ebay_environment')) {
            'sandbox' => app()->environment('local', 'qa'),
            'production' => app()->environment('production'),
            default => false,
        };
    }

    /** Only fixed eBay hosts can receive credentials, even on a direct client call. */
    public static function api(): string
    {
        DispatchBlocked::unless(self::allows('ebay-uk'), 'Check the eBay environment.');

        return self::sandbox() ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com';
    }

    public static function apiz(): string
    {
        DispatchBlocked::unless(self::allows('ebay-uk'), 'Check the eBay environment.');

        return self::sandbox() ? 'https://apiz.sandbox.ebay.com' : 'https://apiz.ebay.com';
    }

    public static function orders(): string
    {
        // Sandbox serves Fulfillment orders on api, while Identity still uses apiz.
        $base = self::sandbox() ? self::api() : self::apiz();

        return $base.'/sell/fulfillment/v1/order';
    }

    public static function shippingFulfilments(string $orderId): string
    {
        return self::api().'/sell/fulfillment/v1/order/'.rawurlencode($orderId).'/shipping_fulfillment';
    }

    public static function consent(): string
    {
        DispatchBlocked::unless(self::allows('ebay-uk'), 'Check the eBay environment.');

        return self::sandbox() ? 'https://auth.sandbox.ebay.com/oauth2/authorize' : 'https://auth.ebay.com/oauth2/authorize';
    }
}
