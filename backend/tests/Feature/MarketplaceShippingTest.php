<?php

namespace Tests\Feature;

use App\Channels\MarketplaceClient;
use App\Channels\MarketplaceShipping;
use App\Inventory\CatalogInventory;
use App\Inventory\InventoryReservations;
use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarketplaceShippingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function seller(string $channel = 'amazon-uk', bool $liveContract = false): Order
    {
        $product = Product::factory()->tracked(3)->create(['product_code' => 'FILTER-'.Str::upper(Str::random(6)),
            'shipping_weight_kg' => 1.5, 'shipping_length_cm' => 49.5, 'shipping_width_cm' => 49.5, 'shipping_height_cm' => 4.7]);
        app(CatalogInventory::class)->initialise($product->id, true);
        $item = $product->catalogItems()->sole();
        $order = Order::factory()->processing()->create([
            'customer_email' => 'test@example.invalid', 'payment_status' => 'paid', 'refunded_amount' => 0,
            'order_number' => ($liveContract ? 'WEB-' : 'MOCK-').Str::random(6),
            'order_channel' => $channel, 'payment_method' => $liveContract ? 'marketplace' : 'mock',
            'external_order_ref' => $liveContract ? ($channel === 'amazon-uk' ? '123-4567890-1234567' : '12-34567-12345') : 'MOCK-'.Str::random(8),
            'fulfilment_owner' => 'seller', 'ship_by' => now()->addDay(),
            'shipping_metadata' => $liveContract ? ['mode' => 'live', 'marketplace' => [
                'seller' => 'test-seller', 'service' => 'STANDARD', 'programme' => 'seller_standard',
            ]] : ['mode' => 'marketplace_simulation'],
        ]);
        $order->items()->create(['product_id' => $product->id, 'product_name' => $product->name, 'product_price' => '£17.00',
            'catalog_item_id' => $item->id, 'sku' => $item->sku, 'quantity' => 1]);
        if ($liveContract) {
            DB::transaction(fn () => app(InventoryReservations::class)->reserveOrder($order, [
                ['product_id' => $product->id, 'inventory_item_id' => $item->id, 'quantity' => 1, 'variant_details' => []],
            ]));
        }

        return $order->refresh();
    }

    private function act(Order $order, string $action = 'book', ?string $tracking = null)
    {
        return $this->postJson("/api/admin/orders/$order->id/channel-dispatch", array_filter([
            'action' => $action, 'confirmed' => true, 'tracking' => $tracking,
        ]));
    }

    public function test_simulation_never_calls_a_courier_or_seller_and_handover_is_single_use(): void
    {
        $order = $this->seller();
        $path = "/api/admin/orders/$order->id";
        $this->getJson($path)->assertOk()->assertJsonPath('dispatch.state', 'ready')
            ->assertJsonPath('dispatch.simulated', true)->assertJsonMissingPath('customer_email');
        $this->postJson($path.'/channel-dispatch', ['action' => 'book'])->assertUnprocessable();
        $this->postJson($path.'/shipping/label')->assertForbidden();
        $this->postJson($path.'/refund')->assertForbidden();
        $this->postJson($path.'/shipping/pickup/ready')->assertForbidden();
        $this->getJson($path.'/shipping/label/download')->assertForbidden();
        $tracking = $this->act($order)->assertOk()->assertJsonPath('status', 'processing')
            ->assertJsonPath('dispatch.state', 'labelled')->assertJsonMissingPath('shipping_metadata')->json('dispatch.tracking');
        $this->assertStringStartsWith('TEST-DPD-', $tracking);
        $this->assertStringNotContainsString('SIMULATION', DB::table('marketplace_dispatches')->value('label'));
        $this->get($path.'/channel-label')->assertOk()->assertSeeText('NOT VALID FOR SHIPPING');
        $this->act($order)->assertConflict();
        $this->act($order, 'handover', 'wrong')->assertConflict();
        $this->act($order, 'handover', $tracking)->assertOk()->assertJsonPath('status', 'shipped')
            ->assertJsonPath('tracking_acknowledgement', 'simulated')->assertJsonPath('dispatch.state', 'confirmed');
        $this->act($order, 'handover', $tracking)->assertConflict();
        $this->getJson($path.'/channel-label')->assertConflict();
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'label' => null]);
        $this->assertDatabaseCount('inventory_holds', 0);
        $this->assertDatabaseCount('dpd_pickup_orders', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_website_fba_unpaid_hold_missing_item_and_stale_parcel_fail_closed(): void
    {
        $order = $this->seller('ebay-uk');
        foreach (['order_channel' => 'website', 'fulfilment_owner' => 'marketplace'] as $field => $value) {
            $before = $order->$field;
            $order->forceFill([$field => $value])->save();
            $this->act($order)->assertForbidden();
            $order->forceFill([$field => $before])->save();
        }
        foreach (['payment_status' => 'pending', 'channel_exception' => 'Cancellation', 'ship_by' => now()->subDay(),
            'shipping_status' => 'voided', 'tracking_number' => 'already shipped', 'payment_method' => 'marketplace'] as $field => $value) {
            $before = $order->$field;
            $order->forceFill([$field => $value])->save();
            $this->act($order)->assertConflict();
            $order->forceFill([$field => $before])->save();
        }
        $line = $order->items()->sole();
        $sku = $line->sku;
        $line->update(['sku' => 'unmapped']);
        $this->act($order)->assertConflict();
        $line->update(['sku' => $sku, 'quantity' => 2]);
        $line->product->update(['ships_separately' => true]);
        $this->act($order)->assertConflict();
        $line->update(['quantity' => 1]);
        $tracking = $this->act($order)->assertOk()->json('dispatch.tracking');
        $line->update(['quantity' => 2]);
        $this->act($order, 'handover', $tracking)->assertConflict();
        $this->travel(8)->days();
        app(MarketplaceShipping::class)->maintain();
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'label' => null]);
        Http::assertNothingSent();
    }

    public function test_no_live_dispatch_or_mock_fallback_in_qa_or_production(): void
    {
        $order = $this->seller('ebay-uk', true);
        $simulation = $this->seller();
        $this->app['env'] = 'qa';
        $this->act($order)->assertConflict();
        $this->app['env'] = 'production';
        $this->act($simulation)->assertConflict();
        $this->act($order)->assertConflict();
        Http::assertNothingSent();
    }

    public function test_marketplace_size_uses_the_mapped_variant_rather_than_parent_measurements(): void
    {
        $product = Product::factory()->withVariants([
            ['option' => 'Size', 'value' => '495 mm', 'price' => '£17.00', 'shipping_weight_kg' => 1.5,
                'shipping_length_cm' => 49.5, 'shipping_width_cm' => 49.5, 'shipping_height_cm' => 4.7],
            ['option' => 'Size', 'value' => '445 mm', 'price' => '£16.00'],
        ])->create(['product_code' => 'PACK', 'shipping_length_cm' => 30]);
        app(CatalogInventory::class)->initialise($product->id, true);
        $item = $product->catalogItems()->get()->first(fn ($item) => $item->selection['Size'] === '495 mm');
        $order = $this->seller();
        $order->items()->sole()->update(['product_id' => $product->id, 'catalog_item_id' => $item->id,
            'sku' => $item->sku, 'variant_details' => $item->selection]);
        $this->getJson("/api/admin/orders/$order->id")->assertJsonPath('dispatch.parcel.length', 51.5)
            ->assertJsonPath('dispatch.parcel.weight', 1.65);
        $this->act($order)->assertOk();
        $this->get("/api/admin/orders/$order->id/channel-label")->assertOk()->assertSee('51.5')->assertSee($item->sku);
        Http::assertNothingSent();
    }

    public function test_ebay_rechecks_instructions_and_address_and_records_a_valid_fulfilment_reference(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote, 201);
        $remote['fulfillmentStartInstructions'][0]['ebaySupportedFulfillment'] = true;
        $this->act($order)->assertConflict();
        unset($remote['fulfillmentStartInstructions'][0]['ebaySupportedFulfillment']);
        $tracking = $this->act($order)->assertOk()->json('dispatch.tracking');
        $remote['fulfillmentStartInstructions'][0]['shippingStep']['shipTo']['contactAddress']['city'] = 'Changed';
        $this->act($order, 'handover', $tracking)->assertConflict();
        $remote['fulfillmentStartInstructions'][0]['shippingStep']['shipTo']['contactAddress']['city'] = 'Ilford';
        $this->act($order, 'handover', $tracking)->assertOk()->assertJsonPath('dispatch.state', 'confirmed');
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'receipt' => '987', 'label' => null]);
    }

    /** Use strict HTTP fakes to exercise the actual production-only paths. */
    private function provider(Order $order, array &$remote, int $response = 204, bool $bookingTimeout = false): void
    {
        $this->app['env'] = 'production';
        $channel = $order->order_channel;
        config([
            'marketplaces.'.$channel => ['enabled' => true, 'seller' => 'test-seller', 'service' => 'STANDARD',
                'client_id' => 'test', 'client_secret' => 'test', 'refresh_token' => 'test', 'carrier_code' => 'DPD'],
            'services.shipping.mock' => false, 'services.shipping.carriers.dpd.base_url' => 'https://api.customers.dpd.co.uk',
            'services.shipping.carriers.dpd.key' => 'test', 'services.shipping.carriers.dpd.secret' => 'test',
            'services.shipping.carriers.dpd.service_code' => '', 'services.shipping.carriers.dpd.pricebook_enabled' => true,
            'services.shipping.from_city' => 'Ilford', 'services.shipping.from_country' => 'GB',
            'services.shipping.from_county' => '', 'services.shipping.from_address_line2' => '',
            'services.shipping.from_company' => 'Example Ltd', 'services.shipping.from_name' => 'Warehouse',
            'services.shipping.from_phone' => '020 7946 0123',
            'services.shipping.from_postcode' => 'IG6 3UG', 'services.shipping.from_address_line1' => 'Unit 1',
        ]);
        $recipient = ['addressLine1' => 'Private Street', 'city' => 'Ilford', 'postalCode' => 'IG6 3UG', 'countryCode' => 'GB'];
        $sku = $order->items()->sole()->sku;
        $by = now()->addDay()->toIso8601String();
        $remote = $channel === 'amazon-uk' ? [
            'orderId' => $order->external_order_ref, 'salesChannel' => ['marketplaceId' => MarketplaceClient::UK],
            'fulfillment' => ['fulfilledBy' => 'MERCHANT', 'fulfillmentStatus' => 'UNSHIPPED', 'fulfillmentServiceLevel' => 'STANDARD', 'shipByWindow' => ['latestDateTime' => $by]],
            'recipient' => ['deliveryAddress' => ['name' => 'Private Recipient'] + $recipient],
            'orderItems' => [['orderItemId' => 'line-1', 'quantityOrdered' => 1, 'product' => ['sellerSku' => $sku]]],
        ] : [
            'orderId' => $order->external_order_ref, 'sellerId' => 'test-seller', 'orderPaymentStatus' => 'PAID',
            'orderFulfillmentStatus' => 'NOT_STARTED', 'cancelStatus' => ['cancelState' => 'NONE_REQUESTED'],
            'fulfillmentStartInstructions' => [['fulfillmentInstructionsType' => 'SHIP_TO',
                'shippingStep' => ['shippingServiceCode' => 'STANDARD', 'shipTo' => ['fullName' => 'Private Recipient', 'contactAddress' => $recipient]]]],
            'lineItems' => [['purchaseMarketplaceId' => 'EBAY_GB', 'sku' => $sku, 'lineItemId' => 'line-1', 'quantity' => 1,
                'lineItemFulfillmentStatus' => 'NOT_STARTED', 'lineItemFulfillmentInstructions' => ['shipByDate' => $by]]],
        ];
        Http::fake(function (Request $r) use (&$remote, $response, $bookingTimeout) {
            $url = $r->url();
            if (str_contains($url, 'shipping_fulfillment')) {
                if ($r->method() === 'GET') {
                    return Http::response(['fulfillments' => [['fulfillmentId' => '987', 'shippingCarrierCode' => 'DPD',
                        'shipmentTrackingNumber' => '15501234567890', 'lineItems' => [['lineItemId' => 'line-1', 'quantity' => 1]]]]]);
                }

                return Http::response('', $response, ['Location' => $url.'/987']);
            }

            return match (true) {
                str_ends_with($url, '/token') => Http::response(['access_token' => 'test']),
                str_ends_with($url, '/shipmentConfirmation') => Http::response('', $response),
                str_contains($url, '/orders/2026-01-01/') => Http::response(['order' => $remote]),
                str_contains($url, '/sell/fulfillment/v1/order/') => Http::response($remote),
                str_ends_with($url, '/auth/access') => Http::response(['data' => ['accessToken' => 'test']]),
                str_ends_with($url, '/outboundservices') => Http::response(['data' => [['networkKey' => '1^12', 'networkDesc' => 'DPD NEXT DAY',
                    'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Dpd Next Day'], 'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N']]]),
                str_ends_with($url, '/domestic') => $bookingTimeout ? Http::response('', 504) : Http::response(['data' => [
                    'shipmentId' => 'dpd-test', 'consignments' => [['parcelNumber' => ['15501234567890']]]]]),
                str_contains($url, '/labels') => Http::response(['data' => ['printString' => ['Private Recipient']]]),
                default => throw new \RuntimeException('Unexpected HTTP request'),
            };
        });
    }

    public function test_amazon_revalidates_before_handover_and_only_confirms_once_without_disclosing_the_address(): void
    {
        $order = $this->seller('amazon-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $tracking = $this->act($order)->assertOk()->assertJsonMissingPath('shipping_address')->assertDontSee('Private Recipient')->json('dispatch.tracking');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation'));
        $this->assertStringNotContainsString('Private Recipient', DB::table('marketplace_dispatches')->value('label'));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $remote['orderItems'][0]['cancellation'] = ['cancellationRequest' => ['requester' => 'BUYER']];
        $this->act($order, 'handover', $tracking)->assertConflict();
        unset($remote['orderItems'][0]['cancellation']);
        $this->act($order, 'handover', $tracking)->assertOk()->assertJsonPath('tracking_acknowledgement', 'confirmed');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation')
            && $r['packageDetail']['orderItems'] === [['orderItemId' => 'line-1', 'quantity' => 1]]
            && $r['packageDetail']['trackingNumber'] === $tracking && $r['marketplaceId'] === MarketplaceClient::UK);
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'dispatched']);
        $this->assertDatabaseHas('catalog_items', ['on_hand' => 2, 'held' => 0]);
        $this->assertStringNotContainsString('Private Recipient', json_encode(DB::table('audit_logs')->get()));
        $this->act($order, 'handover', $tracking)->assertConflict();
        Mail::assertNothingSent();
    }

    public function test_ebay_uncertain_upload_only_reconciles_by_reading_and_never_rebooks(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote, 504);
        $tracking = $this->act($order)->assertOk()->json('dispatch.tracking');
        $this->act($order, 'handover', $tracking)->assertOk()->assertJsonPath('dispatch.state', 'review');
        $this->act($order, 'check')->assertOk()->assertJsonPath('dispatch.state', 'confirmed');
        app(MarketplaceShipping::class)->sync($order->id);
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/domestic'))->count());
        $this->assertSame(1, Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/shipping_fulfillment')
            && $r['lineItems'] === [['lineItemId' => 'line-1', 'quantity' => 1]] && $r['trackingNumber'] === $tracking)->count());
    }

    public function test_ambiguous_carrier_outcome_is_locked_to_manual_review(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote, 201, true);
        $this->act($order)->assertConflict();
        $this->act($order)->assertConflict();
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'state' => 'booking_review']);
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/domestic'))->count());
    }
}
