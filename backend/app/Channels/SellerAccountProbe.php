<?php

namespace App\Channels;

use Illuminate\Http\Client\PendingRequest;
use Throwable;

/** Verify an account and UK access without persisting a token, listing or profile. */
final class SellerAccountProbe
{
    public function check(string $channel, #[\SensitiveParameter] array $settings): bool
    {
        if (! in_array($channel, ChannelDrafts::MARKETPLACES, true)) {
            return false;
        }
        foreach (['client_id', 'client_secret', 'refresh_token', 'seller'] as $key) {
            if (! is_string($settings[$key] ?? null) || blank($settings[$key])) {
                return false;
            }
        }
        $seller = $settings['seller'];
        if ($channel === 'amazon-uk' && ! preg_match('/^[A-Za-z0-9]{1,64}$/D', $seller)) {
            return false;
        }

        try {
            $http = MarketplaceClient::authorisedRequest($channel, $settings, probe: true);

            return $channel === 'amazon-uk' ? $this->amazon($http, $seller) : $this->ebay($http, $seller);
        } catch (Throwable) {
            // Transport failures can contain private seller or authentication data.
            return false;
        }
    }

    private function amazon(PendingRequest $http, string $seller): bool
    {
        $markets = (clone $http)->get(MarketplaceClient::AMAZON.'/sellers/v1/marketplaceParticipations');
        if (! $markets->ok() || $markets->json('errors')
            || ! collect($markets->json('payload'))->contains(fn ($entry) => data_get($entry, 'marketplace.id') === MarketplaceClient::UK
                && data_get($entry, 'participation.isParticipating') === true
                && data_get($entry, 'participation.hasSuspendedListings', false) === false)) {
            return false;
        }

        // Participations do not identify the merchant. Check access to this seller's
        // own listings path as well, even when it has no published items.
        $listings = $http->get(MarketplaceClient::AMAZON.'/listings/2021-08-01/items/'.$seller, [
            'marketplaceIds' => MarketplaceClient::UK, 'pageSize' => 1, 'includedData' => 'summaries',
        ]);
        $count = $listings->json('numberOfResults');
        $items = $listings->json('items');
        if (! $listings->ok() || $listings->json('errors') || ! is_int($count) || $count < 0
            || ! is_array($items) || ! array_is_list($items) || count($items) !== min(1, $count)) {
            return false;
        }

        return $count === 0 || data_get($items, '0.summaries.0.marketplaceId') === MarketplaceClient::UK;
    }

    private function ebay(PendingRequest $http, string $seller): bool
    {
        $profile = (clone $http)->get(EbayEnvironment::apiz().'/commerce/identity/v1/user');
        if (! $profile->ok() || $profile->json('errors')
            || ! in_array($seller, [$profile->json('userId'), $profile->json('username')], true)
            || $profile->json('status', 'CONFIRMED') !== 'CONFIRMED') {
            return false;
        }

        $policies = $http->get(EbayEnvironment::api().'/sell/account/v1/fulfillment_policy', ['marketplace_id' => 'EBAY_GB']);
        $rows = $policies->json('fulfillmentPolicies');

        return $policies->ok() && ! $policies->json('errors') && is_array($rows) && array_is_list($rows)
            && ($rows !== [] || $profile->json('registrationMarketplaceId') === 'EBAY_GB')
            && collect($rows)->every(fn ($row) => data_get($row, 'marketplaceId') === 'EBAY_GB');
    }
}
