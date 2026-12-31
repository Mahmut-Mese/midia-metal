<?php

namespace App\Channels;

use App\Channels\ListingResponse as Result;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** Seller SKU identifies a UK offer. Many sellers may share an ASIN. */
final class AmazonListings
{
    private const MARKET = MarketplaceClient::UK;

    private const READ = ['marketplaceIds' => self::MARKET, 'includedData' => 'summaries,offers,fulfillmentAvailability,attributes'];

    private string $base;

    public function __construct(private PendingRequest $http, string $seller)
    {
        Result::check((bool) preg_match('/^[A-Za-z0-9]{1,64}$/D', $seller));
        $this->base = MarketplaceClient::AMAZON.'/listings/2021-08-01/items/'.$seller;
    }

    public function snapshot(): array
    {
        $rows = $tokens = [];
        $total = $token = null;
        do {
            $page = Result::json($this->http->get($this->base, self::READ + ['pageSize' => 20, 'pageToken' => $token]));
            $total ??= $page['numberOfResults'] ?? null;
            // searchListingsItems cannot page beyond 1,000 results.
            Result::check(is_int($total) && $total >= 0 && $total <= 1000 && $page['numberOfResults'] === $total
                && is_array($page['items'] ?? null) && array_is_list($page['items']));
            foreach ($page['items'] as $item) {
                $row = $this->row($item);
                Result::check(! isset($rows[$row['sku']]));
                $rows[$row['sku']] = $row;
            }
            $token = data_get($page, 'pagination.nextToken');
            if ($token !== null) {
                Result::check(is_string($token) && filled($token) && ! isset($tokens[$token]) && $page['items'] && count($rows) < $total);
                $tokens[$token] = true;
            }
        } while ($token !== null);
        Result::check(count($rows) === $total);

        return array_values($rows);
    }

    private function row(array $item): array
    {
        $sku = Result::id($item['sku'] ?? null);
        $summary = $item['summaries'][0] ?? [];
        Result::check(count($item['summaries'] ?? []) === 1 && ($summary['marketplaceId'] ?? null) === self::MARKET
            && is_array($summary['status'] ?? null));
        $title = mb_substr($summary['itemName'] ?? $sku, 0, 255);
        $live = in_array('BUYABLE', $summary['status'], true);
        $availability = $item['fulfillmentAvailability'] ?? [];
        $quantity = count($availability) === 1 && ($availability[0]['fulfillmentChannelCode'] ?? '') === 'DEFAULT'
            ? Result::quantity($availability[0]['quantity'] ?? null) : null;
        $gtin = Result::gtin(data_get($item, 'attributes.externally_assigned_product_identifier.0.value'));
        $offers = $item['offers'] ?? [];
        $offer = $offers[0] ?? [];
        $price = $offer['price'] ?? [];
        $pence = Result::price($price['currencyCode'] ?? null, $price['amount'] ?? null);
        $manageable = $quantity !== null && $pence !== null && count($offers) === 1
            && ($offer['marketplaceId'] ?? null) === self::MARKET && ($offer['offerType'] ?? '') === 'B2C'
            && ($summary['conditionType'] ?? null) === 'new_new';

        return compact('sku', 'title', 'gtin', 'live', 'quantity', 'manageable') + ['listing_id' => $sku, 'price_pence' => $pence];
    }

    public function inspect(string $sku, string $id): array
    {
        return $this->row($this->existing($sku, $id));
    }

    public function publish(array $item, ?string $id): string
    {
        $sku = $item['sku'];
        $url = $this->base.'/'.rawurlencode($sku);
        $target = $url.'?marketplaceIds='.self::MARKET;
        $stock = [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => $item['quantity']]];
        $offer = [['marketplace_id' => self::MARKET, 'currency' => 'GBP',
            'our_price' => [['schedule' => [['value_with_tax' => $item['price_pence'] / 100]]]]]];
        if ($id !== null) {
            $existing = $this->existing($sku, $id);
            Result::check($existing['fulfillmentAvailability'][0]['quantity'] === $item['observed_quantity']);
            $quantityPatch = ['op' => 'merge', 'path' => '/attributes/fulfillment_availability', 'value' => $stock];
            if ($item['stock_only'] ?? false) {
                $response = $this->http->patch($target, ['productType' => 'PRODUCT', 'patches' => [$quantityPatch]]);
                $this->accepted($response, $sku);

                return $sku;
            }
            // Do not replace a seller's promotions, rules, tiered prices or extra fulfillment channels.
            $old = $existing['attributes']['purchasable_offer'] ?? [];
            Result::check(count($old) === 1 && ! array_diff(array_keys($old[0]), ['currency', 'marketplace_id', 'our_price', 'audience'])
                && ($old[0]['audience'] ?? 'ALL') === 'ALL' && count($old[0]['our_price']) === 1
                && count($old[0]['our_price'][0]['schedule']) === 1
                && array_keys($old[0]['our_price'][0]['schedule'][0]) === ['value_with_tax']);
            $response = $this->http->patch($target, ['productType' => 'PRODUCT', 'patches' => [
                $quantityPatch,
                ['op' => 'replace', 'path' => '/attributes/purchasable_offer', 'value' => $offer],
            ]]);
        } else {
            $asin = $this->resolveAsin($item);
            // PUT replaces an existing listing. Refuse to send it for an occupied SKU.
            $check = $this->http->get($url, ['marketplaceIds' => self::MARKET]);
            Result::check($check->status() === 404 && $check->json('errors.0.code') === 'NOT_FOUND');
            $response = $this->http->put($target, [
                'productType' => 'PRODUCT', 'requirements' => 'LISTING_OFFER_ONLY',
                'attributes' => [
                    'merchant_suggested_asin' => [['marketplace_id' => self::MARKET, 'value' => $asin]],
                    'condition_type' => [['marketplace_id' => self::MARKET, 'value' => 'new_new']],
                    'fulfillment_availability' => $stock, 'purchasable_offer' => $offer,
                ],
            ]);
        }
        $this->accepted($response, $sku);

        return $sku;
    }

    private function resolveAsin(array $item): string
    {
        $gtin = Result::gtin($item['gtin'] ?? null);
        Result::check($gtin !== null && filled($item['brand'] ?? null));
        $matches = Result::json($this->http->get(MarketplaceClient::AMAZON.'/catalog/2022-04-01/items', [
            'marketplaceIds' => self::MARKET, 'identifiers' => $gtin, 'identifiersType' => match (strlen($gtin)) {
                12 => 'UPC', 14 => 'GTIN', default => 'EAN',
            }, 'includedData' => 'identifiers,summaries',
        ]));
        $product = $matches['items'][0] ?? [];
        $summary = $product['summaries'][0] ?? [];
        $codes = $product['identifiers'][0] ?? [];
        Result::check(($matches['numberOfResults'] ?? null) === 1 && count($matches['items']) === 1
            && ($summary['marketplaceId'] ?? null) === self::MARKET && ($codes['marketplaceId'] ?? null) === self::MARKET
            && in_array($gtin, array_column($codes['identifiers'] ?? [], 'identifier'), true)
            && strcasecmp($summary['brand'] ?? '', $item['brand']) === 0
            && preg_match('/^[A-Z0-9]{10}$/D', $product['asin'] ?? ''));

        return $product['asin'];
    }

    private function existing(string $sku, string $id): array
    {
        Result::check($sku === $id);
        $item = Result::json($this->http->get($this->base.'/'.rawurlencode($sku), self::READ));
        $row = $this->row($item);
        Result::check($row['sku'] === $id && $row['manageable']);

        return $item;
    }

    public function withdraw(string $sku, string $id): void
    {
        $this->existing($sku, $id);
        $this->accepted($this->http->delete($this->base.'/'.rawurlencode($sku).'?marketplaceIds='.self::MARKET), $sku);
    }

    private function accepted(Response $response, string $sku): void
    {
        $body = Result::json($response, 202);
        Result::check(($body['sku'] ?? null) === $sku && ($body['status'] ?? null) === 'ACCEPTED'
            && filled($body['submissionId'] ?? null) && ! collect($body['issues'] ?? [])->contains('severity', 'ERROR'));
    }
}
