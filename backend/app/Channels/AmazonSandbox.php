<?php

namespace App\Channels;

use App\Channels\ListingResponse as Result;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** Isolated QA simulations. Never feed a sandbox response to live account checks, allocations or orders. */
final class AmazonSandbox
{
    private const API = 'https://sandbox.sellingpartnerapi-eu.amazon.com';

    private const ITEMS = self::API.'/listings/2021-08-01/items/AXXXXXXXXXXXX/';

    private const SAMPLE_MARKET = 'ATVPDKIKX0DER';

    private const SKU = 'GM-ZDPI-9B4E';

    public static function available(): bool
    {
        return app()->environment('qa') && config('app.debug') === false
            && rtrim((string) config('app.url'), '/') === 'https://test.midiametal.com'
            && config('marketplaces.catalogue.amazon-uk.read') === false
            && config('marketplaces.catalogue.amazon-uk.write') === false
            && config('marketplaces.amazon-uk.enabled') === false
            && config('order_sync.amazon-uk') === false;
    }

    /** Only the QA encrypted file is eligible. Never fall back to seller credentials. */
    private function credentials(): ?array
    {
        $file = storage_path('amazon-sandbox.enc');
        try {
            if (! is_file($file) || is_link($file) || (fileperms($file) & 0777) !== 0600 || filesize($file) > 65536) {
                return null;
            }
            $values = json_decode(Crypt::decryptString(file_get_contents($file)), true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($values) || count($values) !== 3) {
                return null;
            }
            foreach (['client_id', 'client_secret', 'refresh_token'] as $key) {
                if (! is_string($values[$key] ?? null) || ! preg_match('/^[!-~]{1,8192}$/D', $values[$key])) {
                    return null;
                }
            }

            return $values;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Simulate one saved group of offers. Only the fixed sandbox acknowledgement counts.
     *
     * @param  array<string, array{sku:string,title:string,price_pence:int,quantity:int,category?:string}>  $listings
     * @return array<string, bool>
     */
    public function submit(array $listings): array
    {
        $accepted = array_fill_keys(array_keys($listings), false);
        if (! $listings || ! self::available()) {
            return $accepted;
        }

        $eligible = array_filter($listings, static fn ($item) => is_array($item)
            && is_string($item['sku'] ?? null) && filled($item['sku']) && ! in_array($item['sku'], ['.', '..'], true)
            && is_string($item['title'] ?? null) && filled($item['title'])
            && is_int($item['price_pence'] ?? null) && $item['price_pence'] > 0
            && Result::quantity($item['quantity'] ?? null) !== null);
        if (! $eligible || ($values = $this->credentials()) === null) {
            return $accepted;
        }

        // Include the single OAuth exchange in the time budget for this save.
        $deadline = hrtime(true) + 18_000_000_000;
        try {
            $http = MarketplaceClient::authorisedRequest('amazon-uk', $values, probe: true);
        } catch (Throwable) {
            return $accepted;
        }

        foreach ($eligible as $id => $item) {
            $seconds = min(4, ($deadline - hrtime(true)) / 1_000_000_000);
            if ($seconds < 1) {
                break;
            }
            try {
                $request = (clone $http)->connectTimeout(min(3, $seconds))->timeout($seconds);
                $accepted[$id] = $this->submitItem($request, $item);
            } catch (Throwable) {
                // Keep the failure local to this item. Do not expose the request or response.
                $accepted[$id] = false;
            }
        }

        return $accepted;
    }

    private function submitItem(PendingRequest $http, array $item): bool
    {
        $target = self::ITEMS.rawurlencode($item['sku']).'?marketplaceIds='.MarketplaceClient::UK;
        // Older drafts may contain a category name. Only a UK browse node ID belongs in the listing.
        $node = $item['category'] ?? null;
        $category = is_string($node) && preg_match('/^[1-9][0-9]{0,14}$/D', $node)
            ? ['recommended_browse_nodes' => [['marketplace_id' => MarketplaceClient::UK, 'value' => $node]]]
            : [];
        $body = Result::json($http->put($target, [
            'productType' => 'PRODUCT', 'requirements' => 'LISTING',
            'attributes' => [
                ...$category,
                'item_name' => [['marketplace_id' => MarketplaceClient::UK, 'language_tag' => 'en_GB', 'value' => $item['title']]],
                'condition_type' => [['marketplace_id' => MarketplaceClient::UK, 'value' => 'new_new']],
                'fulfillment_availability' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => $item['quantity']]],
                'purchasable_offer' => [['marketplace_id' => MarketplaceClient::UK, 'currency' => 'GBP',
                    'our_price' => [['schedule' => [['value_with_tax' => $item['price_pence'] / 100]]]]]],
            ],
        ]));

        // This static example never echoes our SKU and does not persist a seller listing.
        return ($body['sku'] ?? null) === self::SKU && ($body['status'] ?? null) === 'ACCEPTED'
            && ($body['submissionId'] ?? null) === 'f1dc2914-75dd-11ea-bc55-0242ac130003'
            && ($body['issues'] ?? null) === [];
    }

    /** Reads the last preview on page load. Only a deliberate POST refreshes the samples. */
    public function preview(bool $refresh = false): array
    {
        abort_unless(self::available(), 404);
        $values = $this->credentials();
        $empty = [
            'configured' => $values !== null, 'checked_at' => null, 'connection' => null,
            'listing' => null, 'orders' => [], 'errors' => [],
        ];
        if ($values === null) {
            return $empty;
        }
        $key = 'amazon-sandbox:v1:'.hash_hmac('sha256', serialize($values), config('app.key'));
        if (! $refresh) {
            return Cache::get($key, $empty);
        }
        $lock = Cache::lock($key.':running', 90);
        abort_unless($lock->get(), 429, 'A sandbox test is already running.');
        try {
            $result = $this->samples($values, $empty);
            $result['checked_at'] = now()->toIso8601String();
            Cache::put($key, $result, now()->addDay());

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function samples(#[\SensitiveParameter] array $values, array $result): array
    {
        try {
            $http = MarketplaceClient::authorisedRequest('amazon-uk', $values, probe: true)->timeout(6);
            $markets = Result::json((clone $http)->get(self::API.'/sellers/v1/marketplaceParticipations'));
            $sample = $markets['payload'][0] ?? [];
            Result::check(data_get($sample, 'marketplace.id') === self::SAMPLE_MARKET
                && data_get($sample, 'participation.isParticipating') === true
                && data_get($sample, 'participation.hasSuspendedListings') === false);
            $result['connection'] = true;
        } catch (Throwable) {
            $result['connection'] = false;
            $result['errors'][] = 'connection';

            return $result;
        }

        // Report independent failures without retaining raw provider messages or prior samples.
        try {
            $result['listing'] = $this->listing(clone $http);
        } catch (Throwable) {
            $result['errors'][] = 'listing';
        }
        try {
            $result['orders'] = $this->orders(clone $http);
        } catch (Throwable) {
            $result['errors'][] = 'orders';
        }

        return $result;
    }

    private function listing(PendingRequest $http): array
    {
        // Amazon's EU sandbox accepts the UK request and returns a fixed US listing.
        $row = Result::json($http->get(self::ITEMS.self::SKU, [
            'marketplaceIds' => MarketplaceClient::UK, 'includedData' => 'summaries,offers,fulfillmentAvailability',
        ]));
        $summary = $row['summaries'][0] ?? [];
        $offer = $row['offers'][0] ?? [];
        $stock = $row['fulfillmentAvailability'][0] ?? [];
        $price = data_get($offer, 'price.amount');
        $quantity = Result::quantity($stock['quantity'] ?? null);
        Result::check(($row['sku'] ?? null) === self::SKU && ($summary['asin'] ?? null) === 'B071VG5N9D'
            && is_string($summary['itemName'] ?? null) && filled($summary['itemName'])
            && ($offer['marketplaceId'] ?? null) === self::SAMPLE_MARKET && ($offer['offerType'] ?? null) === 'B2C'
            && data_get($offer, 'price.currencyCode') === 'USD' && is_numeric($price)
            && preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string) $price)
            && ($stock['fulfillmentChannelCode'] ?? null) === 'DEFAULT' && $quantity !== null);

        return [
            'sku' => self::SKU, 'title' => mb_substr($summary['itemName'], 0, 255), 'asin' => $summary['asin'],
            'quantity' => $quantity, 'price_minor' => (int) round((float) $price * 100), 'currency' => 'USD',
        ];
    }

    private function orders(PendingRequest $http): array
    {
        // This exact parameter set selects Amazon's static UK example. Never retain the buyer or address.
        $page = Result::json($http->get(self::API.'/orders/2026-01-01/orders', [
            'createdAfter' => '2024-12-23T00:00:00Z', 'marketplaceIds' => MarketplaceClient::UK,
            'includedData' => 'BUYER,RECIPIENT,PROCEEDS,EXPENSE,PROMOTION,CANCELLATION,FULFILLMENT,PACKAGES',
            'paginationToken' => '9ZhB4RmVyc2lvbiAxLjAgb2YgdGhl',
        ]));
        $order = $page['orders'][0] ?? [];
        $total = data_get($order, 'proceeds.grandTotal');
        $minor = Result::price($total['currencyCode'] ?? null, $total['amount'] ?? null);
        $units = Result::quantity(data_get($order, 'orderItems.0.quantityOrdered'));
        Result::check(count($page['orders'] ?? []) === 1 && ($order['orderId'] ?? null) === '202-7654321-1098765'
            && data_get($order, 'salesChannel.marketplaceId') === MarketplaceClient::UK
            && data_get($order, 'fulfillment.fulfillmentStatus') === 'SHIPPED'
            && count($order['orderItems'] ?? []) === 1 && $units > 0 && $minor !== null
            && is_string($order['createdTime'] ?? null) && filled($order['createdTime']));

        return [[
            'number' => $order['orderId'], 'status' => $order['fulfillment']['fulfillmentStatus'],
            'placed_at' => CarbonImmutable::parse($order['createdTime'])->toIso8601String(),
            'units' => $units, 'total_minor' => $minor, 'currency' => 'GBP',
        ]];
    }
}
