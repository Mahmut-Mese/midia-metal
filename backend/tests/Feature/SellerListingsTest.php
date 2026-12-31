<?php

namespace Tests\Feature;

use App\Channels\MarketplaceClient;
use App\Channels\SellerListings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class SellerListingsTest extends TestCase
{
    private const TOKEN = ['access_token' => 'sample-token'];

    private const ITEM = [
        'sku' => 'SKU-1', 'title' => 'A filter', 'gtin' => '036000291452', 'brand' => 'Acme',
        'description' => 'A steel filter', 'image' => 'https://example.org/item.jpg', 'category' => '12345',
        'price_pence' => 1099, 'quantity' => 3, 'observed_quantity' => 4, 'weight_kg' => 2, 'width_cm' => 30, 'length_cm' => 40, 'height_cm' => 5,
    ];

    private const AMAZON = [
        'sku' => 'SKU-1', 'summaries' => [['marketplaceId' => MarketplaceClient::UK, 'status' => ['BUYABLE'],
            'conditionType' => 'new_new', 'itemName' => 'A filter']],
        'offers' => [['offerType' => 'B2C', 'marketplaceId' => MarketplaceClient::UK, 'price' => ['currencyCode' => 'GBP', 'amount' => '12.95']]],
        'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'DEFAULT', 'quantity' => 4]],
        'attributes' => ['externally_assigned_product_identifier' => [['value' => '036000291452']],
            'purchasable_offer' => [['our_price' => [['schedule' => [['value_with_tax' => 12.95]]]]]]],
    ];

    private const INVENTORY = [
        'sku' => 'SKU-1', 'condition' => 'NEW', 'product' => ['title' => 'Product'],
        'availability' => ['shipToLocationAvailability' => ['quantity' => 5]],
    ];

    private const EBAY = [
        'sku' => 'SKU-1', 'status' => 'PUBLISHED', 'marketplaceId' => 'EBAY_GB', 'offerId' => '987',
        'listing' => ['listingId' => '251'], 'format' => 'FIXED_PRICE', 'availableQuantity' => 4,
        'pricingSummary' => ['price' => ['currency' => 'GBP', 'value' => '12.95']],
    ];

    private SellerListings $api;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app['env'] = 'production';
        config(['marketplaces.ebay_environment' => 'production']);
        foreach (['amazon-uk', 'ebay-uk'] as $channel) {
            config(["marketplaces.catalogue.$channel" => ['read' => true, 'write' => true],
                "marketplaces.$channel" => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh', 'seller' => 'SELLER']]);
        }
        $this->api = new SellerListings;
    }

    #[TestWith(['qa', 'sandbox', 'amazon-uk'])]
    #[TestWith(['qa', 'production', 'ebay-uk'])]
    #[TestWith(['local', 'production', 'ebay-uk'])]
    #[TestWith(['production', 'sandbox', 'ebay-uk'])]
    #[TestWith(['production', 'invalid', 'ebay-uk'])]
    public function test_mismatched_environments_block_listing_access_before_authorisation(string $app, string $target, string $channel): void
    {
        Http::fake();
        $this->app['env'] = $app;
        config(['marketplaces.ebay_environment' => $target]);
        $this->expectException(RuntimeException::class);
        try {
            $this->api->snapshot($channel);
        } finally {
            Http::assertNothingSent();
        }
    }

    public static function ebayTargets(): array
    {
        return [
            'production' => ['production', 'production', 'https://api.ebay.com'],
            'sandbox' => ['qa', 'sandbox', 'https://api.sandbox.ebay.com'],
        ];
    }

    #[TestWith(['production', 'production'])]
    #[TestWith(['local', 'sandbox'])]
    public function test_disabled_writes_are_blocked_before_authorisation(string $app, string $target): void
    {
        Http::fake();
        $this->app['env'] = $app;
        config(['marketplaces.ebay_environment' => $target, 'marketplaces.catalogue.ebay-uk.write' => false]);
        $this->expectException(RuntimeException::class);
        try {
            $this->api->withdraw('ebay-uk', 'SKU-1', '987');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_amazon_paginates_and_protects_fba(): void
    {
        Http::fakeSequence()->push(self::TOKEN)
            ->push(['numberOfResults' => 2, 'items' => [self::AMAZON], 'pagination' => ['nextToken' => 'page2']])
            ->push(['numberOfResults' => 2, 'items' => [['sku' => 'SKU-2',
                'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'AMAZON_EU', 'quantity' => 3]]] + self::AMAZON]]);
        [$one, $two] = $this->api->snapshot('amazon-uk');
        $this->assertSame('SKU-1', $one['listing_id']);
        $this->assertSame(1295, $one['price_pence']);
        $this->assertSame(4, $one['quantity']);
        $this->assertTrue($one['manageable']);
        $this->assertFalse($two['manageable']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'pageToken=page2'));
    }

    public function test_incomplete_catalogue_is_rejected(): void
    {
        Http::fakeSequence()->push(self::TOKEN)->push(['numberOfResults' => 2, 'items' => [self::AMAZON]]);
        $this->expectException(RuntimeException::class);
        $this->api->snapshot('amazon-uk');
    }

    public function test_amazon_creates_a_matching_offer_then_changes_price_and_stock_and_withdraws(): void
    {
        $accepted = ['status' => 'ACCEPTED', 'sku' => 'SKU-1', 'submissionId' => '1234'];
        Http::fakeSequence()->push(self::TOKEN)->push(['numberOfResults' => 1, 'items' => [[
            'asin' => 'B123456789', 'summaries' => [['marketplaceId' => MarketplaceClient::UK, 'brand' => 'Acme']],
            'identifiers' => [['marketplaceId' => MarketplaceClient::UK, 'identifiers' => [['identifier' => '036000291452']]]],
        ]]])
            ->push(['errors' => [['code' => 'NOT_FOUND']]], 404)->push($accepted, 202)
            ->push(self::TOKEN)->push(self::AMAZON)->push($accepted, 202)
            ->push(self::TOKEN)->push(self::AMAZON)->push($accepted, 202);
        $this->assertSame('SKU-1', $this->api->publish('amazon-uk', self::ITEM, null));
        $this->assertSame('SKU-1', $this->api->publish('amazon-uk', ['quantity' => 0] + self::ITEM, 'SKU-1'));
        $this->api->withdraw('amazon-uk', 'SKU-1', 'SKU-1');
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['requirements'] === 'LISTING_OFFER_ONLY'
            && $r['attributes']['merchant_suggested_asin'][0]['value'] === 'B123456789');
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r['patches'][0]['value'][0]['quantity'] === 0
            && $r['patches'][1]['value'][0]['our_price'][0]['schedule'][0]['value_with_tax'] === 10.99);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/SELLER/SKU-1?marketplaceIds='.MarketplaceClient::UK));
    }

    public function test_amazon_does_not_guess_between_asins(): void
    {
        Http::fakeSequence()->push(self::TOKEN)->push(['numberOfResults' => 2, 'items' => []]);
        try {
            $this->api->publish('amazon-uk', self::ITEM, null);
            $this->fail();
        } catch (RuntimeException) {
            Http::assertSentCount(2);
        }
    }

    #[TestWith(['sandbox', '0', '0.00', true])]
    #[TestWith(['production', '0', '0.00', false])]
    #[TestWith(['sandbox', '1', '0.00', false])]
    #[TestWith(['sandbox', '0', '12.50', false])]
    #[TestWith(['sandbox', '', '', false])]
    public function test_summary_without_active_list_requires_explicit_empty_sandbox_counts(string $target, string $count, string $value, bool $empty): void
    {
        $this->app['env'] = $target === 'sandbox' ? 'local' : 'production';
        config(['marketplaces.ebay_environment' => $target]);
        Http::fakeSequence()->push(self::TOKEN)->push(<<<XML
            <GetMyeBaySellingResponse xmlns="urn:ebay:apis:eBLBaseComponents">
              <Ack>Success</Ack><Summary>
                <ActiveAuctionCount>0</ActiveAuctionCount><AuctionSellingCount>$count</AuctionSellingCount>
                <ClassifiedAdCount>0</ClassifiedAdCount><TotalAuctionSellingValue>$value</TotalAuctionSellingValue>
              </Summary>
            </GetMyeBaySellingResponse>
            XML)->push(['total' => 0]);
        if (! $empty) {
            $this->expectException(RuntimeException::class);
        }
        $this->assertSame([], $this->api->snapshot('ebay-uk'));
        Http::assertSentCount(3);
    }

    #[DataProvider('ebayTargets')]
    public function test_ebay_combines_legacy_and_inventory_without_duplicates(string $app, string $target, string $origin): void
    {
        $this->app['env'] = $app;
        config(['marketplaces.ebay_environment' => $target]);
        Http::fakeSequence()->push(self::TOKEN)->push(<<<'XML'
            <GetMyeBaySellingResponse xmlns="urn:ebay:apis:eBLBaseComponents">
              <Ack>Success</Ack><ActiveList>
              <PaginationResult><TotalNumberOfPages>1</TotalNumberOfPages><TotalNumberOfEntries>2</TotalNumberOfEntries></PaginationResult>
              <ItemArray><Item><ItemID>251</ItemID><SKU>SKU-1</SKU></Item>
              <Item><ItemID>252</ItemID><SKU>LEGACY</SKU><Title>Legacy</Title><QuantityAvailable>3</QuantityAvailable>
              <SellingStatus><CurrentPrice currencyID="GBP">15.50</CurrentPrice></SellingStatus></Item></ItemArray>
              </ActiveList>
            </GetMyeBaySellingResponse>
            XML)
            ->push(['total' => 1, 'inventoryItems' => [self::INVENTORY]])
            ->push(['total' => 1, 'offers' => [self::EBAY]]);
        $rows = $this->api->snapshot('ebay-uk');
        $this->assertCount(2, $rows);
        $this->assertSame('987', $rows[0]['listing_id']);
        $this->assertSame(4, $rows[0]['quantity']);
        $this->assertTrue($rows[0]['manageable']);
        $this->assertSame(1550, $rows[1]['price_pence']);
        $this->assertFalse($rows[1]['manageable']);
        Http::assertNotSent(fn (Request $r) => ! str_starts_with($r->url(), $origin.'/'));
        Http::assertSent(fn (Request $r) => $r->url() === $origin.'/identity/v1/oauth2/token' && $r['grant_type'] === 'refresh_token');
        Http::assertSent(fn (Request $r) => $r->url() === $origin.'/ws/api.dll' && $r->hasHeader('X-EBAY-API-IAF-TOKEN', 'sample-token')
            && $r->hasHeader('X-EBAY-API-COMPATIBILITY-LEVEL', config('seller_listings.ebay.trading_version'))
            && $r->hasHeader('X-EBAY-API-CALL-NAME', 'GetMyeBaySelling') && ! $r->hasHeader('Authorization'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), $origin.'/sell/inventory/v1/inventory_item?')
            && $r->hasHeader('Authorization', 'Bearer sample-token'));
    }

    #[DataProvider('ebayTargets')]
    public function test_ebay_create_update_and_withdraw_use_the_offer_id(string $app, string $target, string $origin): void
    {
        $this->app['env'] = $app;
        config(['marketplaces.ebay_environment' => $target, 'seller_listings.ebay.aspects' => '{"SKU-1":{"Material":["Steel"]}}',
            'seller_listings.ebay.location' => 'london', 'seller_listings.ebay.policies' => [
                'paymentPolicyId' => '1', 'returnPolicyId' => '2', 'fulfillmentPolicyId' => '3',
            ]]);
        Http::fakeSequence()->push(self::TOKEN)->push(['errors' => [['errorId' => 25710]]], 404)
            ->push('', 204)->push(['offerId' => '987'], 201)->push(['listingId' => '251'])
            ->push(self::TOKEN)->push(['total' => 1, 'offers' => [self::EBAY]])
            ->push(self::INVENTORY)->push(['responses' => [['sku' => 'SKU-1', 'statusCode' => 200, 'offerId' => '987']]])
            ->push(self::TOKEN)->push(['total' => 1, 'offers' => [self::EBAY]])->push(['listingId' => '251']);
        $this->assertSame('987', $this->api->publish('ebay-uk', self::ITEM, null));
        $this->assertSame('987', $this->api->publish('ebay-uk', ['quantity' => 0] + self::ITEM, '987'));
        $this->api->withdraw('ebay-uk', 'SKU-1', '987');
        Http::assertNotSent(fn (Request $r) => ! str_starts_with($r->url(), $origin.'/'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['product']['upc'] === ['036000291452'] && $r['product']['aspects']['Material'] === ['Steel']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/offer') && $r['merchantLocationKey'] === 'london'
            && $r['pricingSummary']['price'] === ['currency' => 'GBP', 'value' => '10.99'] && $r->hasHeader('Content-Language', 'en-GB'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === $origin.'/sell/inventory/v1/offer/987/publish');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/bulk_update_price_quantity')
            && $r['requests'][0]['offers'][0]['availableQuantity'] === 0);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/offer/987/withdraw'));
    }

    public function test_targeted_stock_updates_use_only_existing_offers_and_leave_prices_untouched(): void
    {
        $ebay = ['total' => 1, 'offers' => [self::EBAY]];
        Http::fakeSequence()->push(self::TOKEN)->push(self::AMAZON)
            ->push(self::TOKEN)->push(self::AMAZON)->push(['status' => 'ACCEPTED', 'sku' => 'SKU-1', 'submissionId' => '1234'], 202)
            ->push(self::TOKEN)->push($ebay)->push(self::INVENTORY)
            ->push(self::TOKEN)->push($ebay)->push(self::INVENTORY)
            ->push(['responses' => [['sku' => 'SKU-1', 'statusCode' => 200, 'offerId' => '987']]]);
        foreach (['amazon-uk' => 'SKU-1', 'ebay-uk' => '987'] as $channel => $id) {
            $this->assertSame(4, $this->api->inspect($channel, 'SKU-1', $id)['quantity']);
            $this->assertSame($id, $this->api->publish($channel, ['stock_only' => true] + self::ITEM, $id));
        }
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && count($r['patches']) === 1
            && $r['patches'][0]['path'] === '/attributes/fulfillment_availability' && $r['patches'][0]['value'][0]['quantity'] === 3);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/bulk_update_price_quantity')
            && $r['requests'][0]['offers'] === [['offerId' => '987', 'availableQuantity' => 3]]);
    }

    public function test_stock_changes_since_reading_the_snapshot_block_a_write(): void
    {
        Http::fakeSequence()->push(self::TOKEN)->push(self::AMAZON)
            ->push(self::TOKEN)->push(['total' => 1, 'offers' => [self::EBAY]])->push(self::INVENTORY);
        foreach (['amazon-uk' => 'SKU-1', 'ebay-uk' => '987'] as $channel => $id) {
            try {
                $this->api->publish($channel, ['observed_quantity' => 8] + self::ITEM, $id);
                $this->fail();
            } catch (RuntimeException) {
                Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH' || str_contains($r->url(), 'bulk_update_price_quantity'));
            }
        }
        Http::assertSentCount(5);
    }

    public function test_ebay_fails_closed_on_a_per_offer_error_in_a_successful_http_call(): void
    {
        Http::fakeSequence()->push(self::TOKEN)->push(['total' => 1, 'offers' => [self::EBAY]])
            ->push(self::INVENTORY)->push(['responses' => [['sku' => 'SKU-1', 'statusCode' => 400, 'errors' => [['message' => 'sensitive']]]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Check the listing in the seller portal.');
        $this->api->publish('ebay-uk', self::ITEM, '987');
    }
}
