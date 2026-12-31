<?php

namespace App\Channels;

use App\Channels\ListingResponse as Result;
use Illuminate\Http\Client\PendingRequest;

/** Read UK active listings, including legacy items. Write only single-SKU Inventory API offers. */
final class EbayListings
{
    private readonly string $base;

    public function __construct(private PendingRequest $http)
    {
        $this->base = EbayEnvironment::api().'/sell/inventory/v1/';
    }

    public function snapshot(): array
    {
        $rows = $seen = [];
        $legacy = (new EbayActiveListings)->read($this->http);
        $offset = 0;
        $total = null;
        do {
            $page = Result::json($this->http->get($this->base.'inventory_item', ['limit' => 100, 'offset' => $offset]));
            $total ??= $page['total'] ?? null;
            $items = $page['inventoryItems'] ?? ($total === 0 ? [] : null);
            Result::check(is_int($total) && $total >= 0 && $page['total'] === $total && empty($page['warnings'])
                && is_array($items) && array_is_list($items) && ($items || ! $total));
            foreach ($items as $item) {
                $sku = Result::id($item['sku'] ?? null);
                Result::check(! isset($seen[$sku]));
                $seen[$sku] = true;
                $offers = $this->offers($sku);
                $uk = array_filter($offers, fn ($offer) => $offer['marketplaceId'] === 'EBAY_GB');
                // Inventory stock is shared across linked offers. A non-UK or unlisted item
                // still blocks a destructive createOrReplaceInventoryItem for this SKU.
                if (! $uk) {
                    $rows[] = $this->row($item, [], false);

                    continue;
                }
                foreach ($uk as $offer) {
                    $rows[] = $this->row($item, $offer, count($offers) === 1);
                    if ($offer['status'] === 'PUBLISHED') {
                        $listing = Result::id(data_get($offer, 'listing.listingId'));
                        unset($legacy[$listing]);
                    }
                }
            }
            $offset += count($items);
        } while ($offset < $total);
        Result::check($offset === $total);

        foreach ($legacy as $variations) {
            foreach ($variations as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function offers(string $sku): array
    {
        $response = $this->http->get($this->base.'offer', ['sku' => $sku, 'limit' => 100]);
        if ($response->status() === 404 && $response->json('errors.0.errorId') === 25713) {
            return [];
        }
        $data = Result::json($response);
        $offers = $data['offers'] ?? [];
        Result::check(is_array($offers) && array_is_list($offers) && empty($data['warnings']) && empty($data['next'])
            && ($data['total'] ?? null) === count($offers));
        foreach ($offers as $offer) {
            Result::check(($offer['sku'] ?? null) === $sku && filled($offer['marketplaceId'] ?? null)
                && in_array($offer['status'] ?? null, ['PUBLISHED', 'UNPUBLISHED'], true)
                && preg_match('/^\d{1,40}$/D', Result::id($offer['offerId'] ?? null)));
        }

        return $offers;
    }

    private function row(array $item, array $offer, bool $single): array
    {
        $sku = $item['sku'];
        $product = $item['product'] ?? [];
        $title = mb_substr($product['title'] ?? $sku, 0, 255);
        $gtin = Result::gtin($product['ean'][0] ?? $product['upc'][0] ?? null);
        $live = ($offer['status'] ?? null) === 'PUBLISHED';
        $price = data_get($offer, 'pricingSummary.price');
        $pence = Result::price($price['currency'] ?? null, $price['value'] ?? null);
        $stock = data_get($item, 'availability.shipToLocationAvailability', []);
        $available = Result::quantity($stock['quantity'] ?? null);
        $offered = Result::quantity($offer['availableQuantity'] ?? null);
        $quantity = $available === null || $offered === null ? null : min($available, $offered);
        $manageable = $single && $quantity !== null && $pence !== null && ($offer['format'] ?? null) === 'FIXED_PRICE'
            && ($item['condition'] ?? null) === 'NEW' && empty($item['groupIds']) && empty($stock['availabilityDistributions'])
            && empty($item['availability']['pickupAtLocationAvailability']);

        return compact('sku', 'title', 'gtin', 'live', 'quantity', 'manageable')
            + ['listing_id' => $offer['offerId'] ?? 'inventory-'.hash('sha256', $sku), 'price_pence' => $pence];
    }

    public function inspect(string $sku, string $id): array
    {
        $existing = $this->existing($sku, $id);
        $inventory = Result::json($this->http->get($this->base.'inventory_item/'.rawurlencode($sku)));
        $row = $this->row($inventory, $existing, true);
        Result::check($row['sku'] === $sku && $row['manageable']);

        return $row;
    }

    public function publish(array $item, ?string $id): string
    {
        $sku = $item['sku'];
        $quantity = $item['quantity'];
        $price = ['currency' => 'GBP', 'value' => number_format($item['price_pence'] / 100, 2, '.', '')];
        if ($id !== null) {
            $row = $this->inspect($sku, $id);
            Result::check($row['quantity'] === $item['observed_quantity']);
            $data = Result::json($this->http->post($this->base.'bulk_update_price_quantity', ['requests' => [[
                'sku' => $sku, 'shipToLocationAvailability' => ['quantity' => $quantity],
                'offers' => [['offerId' => $id, 'availableQuantity' => $quantity] + (($item['stock_only'] ?? false) ? [] : ['price' => $price])],
            ]]]));
            $result = $data['responses'][0] ?? [];
            Result::check(count($data['responses'] ?? []) === 1 && ($result['sku'] ?? null) === $sku
                && ($result['offerId'] ?? $id) === $id && ($result['statusCode'] ?? null) === 200 && empty($result['errors']));

            return $id;
        }
        $inventory = $this->inventory($item);
        $policies = config('seller_listings.ebay.policies');
        $location = config('seller_listings.ebay.location');
        Result::check(filled($location) && count($policies) === 3 && preg_match('/^\d+$/D', $item['category']));
        foreach ($policies as $policy) {
            Result::check((bool) preg_match('/^\d+$/D', (string) $policy));
        }
        $url = $this->base.'inventory_item/'.rawurlencode($sku);
        $check = $this->http->get($url);
        Result::check($check->status() === 404 && $check->json('errors.0.errorId') === 25710);
        Result::check($this->http->put($url, $inventory)->status() === 204);
        $created = Result::json($this->http->post($this->base.'offer', [
            'sku' => $sku, 'marketplaceId' => 'EBAY_GB', 'format' => 'FIXED_PRICE',
            'merchantLocationKey' => $location, 'listingPolicies' => $policies, 'categoryId' => $item['category'],
            'listingDescription' => e($item['description']), 'availableQuantity' => $quantity, 'pricingSummary' => ['price' => $price],
        ]), 201);
        $id = Result::id($created['offerId'] ?? null);
        Result::check((bool) preg_match('/^\d+$/D', $id));
        $published = Result::json($this->http->post($this->base.'offer/'.$id.'/publish'));
        Result::id($published['listingId'] ?? null);

        return $id;
    }

    private function inventory(array $item): array
    {
        Result::check(filled($item['title']) && mb_strlen($item['title']) <= 80 && filled($item['description'])
            && filled($item['brand']) && filter_var($item['image'], FILTER_VALIDATE_URL) && str_starts_with($item['image'], 'https://')
            && min($item['weight_kg'], $item['width_cm'], $item['height_cm'], $item['length_cm']) > 0);
        $product = ['title' => $item['title'], 'description' => e($item['description']), 'imageUrls' => [$item['image']],
            'brand' => $item['brand'], 'aspects' => ['Brand' => [$item['brand']]]];
        if (filled($item['mpn'] ?? null)) {
            $product['mpn'] = $item['mpn'];
            $product['aspects']['MPN'] = [$item['mpn']];
        }
        // Required specifics vary by leaf category and item. No guesses from free text.
        $aspects = json_decode(config('seller_listings.ebay.aspects'), true, 32, JSON_THROW_ON_ERROR);
        Result::check(is_array($aspects) && is_array($aspects[$item['sku']] ?? []));
        foreach ($aspects[$item['sku']] ?? [] as $name => $values) {
            Result::check(is_string($name) && filled($name) && ! in_array(strtolower(trim($name)), ['mpn', 'brand', 'ean', 'upc', 'gtin'], true)
                && is_array($values) && array_is_list($values) && count($values) > 0);
            foreach ($values as $value) {
                Result::check(is_string($value) && filled($value));
            }
            $product['aspects'][$name] = $values;
        }
        if (filled($item['gtin'] ?? null)) {
            $gtin = Result::gtin($item['gtin']);
            Result::check($gtin !== null && in_array(strlen($gtin), [8, 12, 13], true));
            $product[strlen($gtin) === 12 ? 'upc' : 'ean'] = [$gtin];
        } else {
            Result::check(filled($item['gtin_exemption'] ?? null) && filled($product['mpn'] ?? null));
        }

        return [
            'condition' => 'NEW', 'product' => $product,
            'availability' => ['shipToLocationAvailability' => ['quantity' => $item['quantity']]],
            'packageWeightAndSize' => [
                'weight' => ['value' => $item['weight_kg'], 'unit' => 'KILOGRAM'],
                'dimensions' => ['unit' => 'CENTIMETER', 'width' => $item['width_cm'], 'height' => $item['height_cm'], 'length' => $item['length_cm']],
            ],
        ];
    }

    private function existing(string $sku, string $id): array
    {
        Result::check((bool) preg_match('/^\d{1,40}$/D', $id));
        $offers = $this->offers($sku);
        $offer = $offers[0] ?? [];
        Result::check(count($offers) === 1 && $offer['offerId'] === $id && $offer['marketplaceId'] === 'EBAY_GB'
            && $offer['status'] === 'PUBLISHED' && $offer['format'] === 'FIXED_PRICE');

        return $offer;
    }

    public function withdraw(string $sku, string $id): void
    {
        $expected = Result::id(data_get($this->existing($sku, $id), 'listing.listingId'));
        $result = Result::json($this->http->post($this->base.'offer/'.$id.'/withdraw'));
        Result::check(($result['listingId'] ?? null) === $expected);
    }
}
