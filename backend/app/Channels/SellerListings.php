<?php

namespace App\Channels;

use RuntimeException;
use Throwable;

/** Only SellerCatalogue orchestrates writes. Never retry a failed/ambiguous submission here. */
class SellerListings
{
    public function snapshot(string $channel): array
    {
        return $this->call($channel, false, fn ($provider) => $provider->snapshot());
    }

    public function inspect(string $channel, string $sku, string $id): array
    {
        $this->validateSku($sku);

        return $this->call($channel, false, fn ($provider) => $provider->inspect($sku, $id));
    }

    public function publish(string $channel, array $item, ?string $listingId): string
    {
        return $this->call($channel, true, function ($provider) use ($item, $listingId) {
            if (! is_int($item['price_pence']) || $item['price_pence'] < 1 || ! is_int($item['quantity'])
                || $item['quantity'] < ($listingId === null ? 1 : 0)
                || ($listingId !== null && ListingResponse::quantity($item['observed_quantity'] ?? null) === null)) {
                throw new RuntimeException;
            }
            $this->validateSku($item['sku']);

            return $provider->publish($item, $listingId);
        });
    }

    public function withdraw(string $channel, string $sku, string $listingId): void
    {
        $this->validateSku($sku);
        $this->call($channel, true, fn ($provider) => $provider->withdraw($sku, $listingId));
    }

    private function validateSku(string $sku): void
    {
        if (! preg_match('/^[A-Za-z0-9._ -]{1,40}$/D', $sku) || trim($sku, '. ') === '') {
            throw new RuntimeException('Check seller SKU.');
        }
    }

    private function call(string $channel, bool $write, callable $operation): mixed
    {
        if (! in_array($channel, ChannelDrafts::MARKETPLACES, true) || ! EbayEnvironment::allows($channel)
            || config("marketplaces.catalogue.$channel.read") !== true
            || ($write && config("marketplaces.catalogue.$channel.write") !== true)) {
            throw new RuntimeException('Seller listing access disabled.');
        }
        try {
            $settings = config("marketplaces.$channel");
            foreach (['seller', 'client_id', 'client_secret', 'refresh_token'] as $key) {
                if (blank($settings[$key] ?? null)) {
                    throw new RuntimeException;
                }
            }
            $http = MarketplaceClient::authorisedRequest($channel, $settings);

            return $operation($channel === 'amazon-uk'
                ? new AmazonListings($http, $settings['seller'])
                : new EbayListings($http->withHeaders(['Content-Language' => 'en-GB'])));
        } catch (Throwable) {
            // No raw API errors, credentials, seller payloads or previous exceptions in logs.
            throw new RuntimeException('Check the listing in the seller portal.');
        }
    }
}
