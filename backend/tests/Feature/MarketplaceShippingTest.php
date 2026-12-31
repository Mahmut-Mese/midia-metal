<?php

namespace Tests\Feature;

use App\Channels\MarketplaceClient;
use App\Channels\MarketplaceShipping;
use App\Inventory\CatalogInventory;
use App\Inventory\InventoryReservations;
use App\Models\AdminUser;
use App\Models\Customer;
use App\Models\DpdPickup;
use App\Models\Order;
use App\Models\Product;
use App\Shipping\DpdCollectionClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MarketplaceShippingTest extends TestCase
{
    use RefreshDatabase;

    private array $scans = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:55', 'Europe/London'));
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

    private function act(Order $order, string $action = 'book'): TestResponse
    {
        $payload = ['action' => $action];
        if ($action === 'book') {
            $payload['confirmed'] = true;
        }

        return $this->postJson("/api/admin/orders/$order->id/channel-dispatch", $payload);
    }

    private function ready(Order $order): TestResponse
    {
        return $this->postJson("/api/admin/orders/$order->id/shipping/pickup/ready");
    }

    private function scan(string $tracking, string $status): void
    {
        $this->scans = [['parcelNumber' => $tracking, 'deliveryStatus' => $status]];
    }

    public function test_practice_customer_details_are_limited_to_the_individual_order_dialog(): void
    {
        foreach (['amazon-uk', 'ebay-uk'] as $channel) {
            $order = $this->seller($channel);
            $order->update(['customer_name' => 'Practice Recipient', 'customer_phone' => '020 7946 0123',
                'shipping_address' => 'Test warehouse', 'notes' => 'Practice only', 'billing_address' => 'Private billing']);
            $path = "/api/admin/orders/$order->id";
            $this->getJson($path)->assertOk()->assertJsonPath('can_load_marketplace_customer', false)
                ->assertJsonPath('marketplace_customer.name', 'Practice Recipient')
                ->assertJsonPath('marketplace_customer.email', 'test@example.invalid')
                ->assertJsonPath('marketplace_customer.phone', '020 7946 0123')
                ->assertJsonPath('marketplace_customer.shipping_address', 'Test warehouse')
                ->assertJsonPath('marketplace_customer.notes', 'Practice only')
                ->assertJsonMissingPath('customer_email')->assertJsonMissingPath('shipping_address')
                ->assertJsonMissingPath('shipping_metadata')->assertDontSee('Private billing');
            $this->getJson($path.'/channel-customer')->assertForbidden();
            $this->act($order)->assertOk()->assertJsonMissingPath('marketplace_customer')->assertDontSee('Practice Recipient');
            $this->ready($order)->assertOk()->assertJsonMissingPath('order.marketplace_customer')->assertDontSee('Practice Recipient');
        }
        $fba = $this->seller();
        $fba->forceFill(['fulfilment_owner' => 'marketplace'])->save();
        $this->getJson("/api/admin/orders/$fba->id")->assertOk()->assertJsonPath('can_load_marketplace_customer', false)
            ->assertJsonPath('marketplace_customer.email', 'test@example.invalid');
        $this->getJson("/api/admin/orders/$fba->id/channel-customer")->assertForbidden();
        $this->getJson('/api/admin/orders')->assertOk()->assertJsonCount(3, 'data')
            ->assertDontSee('marketplace_customer')->assertDontSee('Practice Recipient')->assertDontSee('test@example.invalid');
        $website = Order::factory()->create();
        $this->getJson("/api/admin/orders/$website->id")->assertOk()->assertJsonMissingPath('marketplace_customer')
            ->assertJsonPath('customer_email', $website->customer_email);
        $this->getJson("/api/admin/orders/$website->id/channel-customer")->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_older_practice_orders_show_details_without_enabling_shipping_or_production_access(): void
    {
        $order = $this->seller();
        $order->forceFill(['shipping_metadata' => null])->save();
        $path = "/api/admin/orders/$order->id";
        $this->getJson($path)->assertOk()->assertJsonPath('marketplace_customer.email', 'test@example.invalid')
            ->assertJsonPath('dispatch.state', 'blocked')->assertJsonPath('can_load_marketplace_customer', false);
        $this->app['env'] = 'production';
        $this->getJson($path)->assertOk()->assertJsonPath('marketplace_customer', null)->assertDontSee('test@example.invalid');
        $this->getJson($path.'/channel-customer')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_amazon_customer_lookup_is_private_read_only_and_uses_the_verified_seller_order(): void
    {
        $order = $this->seller('amazon-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $remote['buyer'] = ['buyerEmail' => 'relay@example.test', 'buyerName' => 'Private Buyer', 'buyerId' => 'Secret identifier'];
        $remote['recipient']['deliveryAddress']['phone'] = '020 7946 0123';
        $path = "/api/admin/orders/$order->id";
        $this->getJson($path)->assertOk()->assertJsonPath('can_load_marketplace_customer', true)
            ->assertJsonPath('marketplace_customer', null)->assertDontSee('test@example.invalid');
        Http::assertNothingSent();

        $result = $this->getJson($path.'/channel-customer')->assertOk()
            ->assertJsonPath('marketplace_customer.name', 'Private Buyer')
            ->assertJsonPath('marketplace_customer.email', 'relay@example.test')
            ->assertJsonPath('marketplace_customer.phone', '020 7946 0123')
            ->assertJsonPath('marketplace_customer.notes', null)->assertDontSee('Secret identifier');
        $this->assertStringContainsString('Private Street', $result->json('marketplace_customer.shipping_address'));
        $this->assertStringContainsString('Private Recipient', $result->json('marketplace_customer.shipping_address'));
        $this->assertStringContainsString('IG6 3UG', $result->json('marketplace_customer.shipping_address'));
        $this->assertTrue($result->headers->hasCacheControlDirective('private'));
        $this->assertTrue($result->headers->hasCacheControlDirective('no-store'));
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), $order->external_order_ref)
            && str_contains($r->url(), 'BUYER') && str_contains($r->url(), 'RECIPIENT'));
        Http::assertSentCount(2); // Token and order read only.
        $this->assertDatabaseEmpty('marketplace_dispatches');
        $this->assertSame('test@example.invalid', $order->refresh()->customer_email);
        $this->assertStringNotContainsString('Private Buyer', json_encode(DB::table('audit_logs')->get()));
        $this->getJson('/api/admin/orders')->assertOk()->assertDontSee('Private Buyer')->assertDontSee('relay@example.test');

        unset($remote['buyer'], $remote['recipient']['deliveryAddress']['phone']);
        $this->getJson($path.'/channel-customer')->assertOk()->assertJsonPath('marketplace_customer.email', null)
            ->assertJsonPath('marketplace_customer.name', 'Private Recipient')
            ->assertJsonPath('marketplace_customer.phone', null)->assertDontSee('test@example.invalid');
        $remote['fulfillment']['fulfilledBy'] = 'AMAZON';
        $this->getJson($path.'/channel-customer')->assertStatus(503)->assertDontSee('Private Recipient');
        $remote['fulfillment']['fulfilledBy'] = 'MERCHANT';
        $remote['orderId'] = 'different-order';
        $this->getJson($path.'/channel-customer')->assertStatus(503)->assertDontSee('Private Recipient')->assertDontSee('Private Street');
    }

    public function test_ebay_customer_lookup_uses_the_shipping_contact_and_never_exposes_the_raw_buyer_record(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $remote['fulfillmentStartInstructions'][0]['shippingStep']['shipTo'] += [
            'email' => 'contact@example.test', 'primaryPhone' => ['phoneNumber' => '020 7946 0123'],
        ];
        $remote['buyerCheckoutNotes'] = 'Use the side entrance';
        $remote['buyer'] = ['username' => 'Private username'];
        $path = "/api/admin/orders/$order->id/channel-customer";
        $result = $this->getJson($path)->assertOk()->assertJsonPath('marketplace_customer.name', 'Private Recipient')
            ->assertJsonPath('marketplace_customer.email', 'contact@example.test')
            ->assertJsonPath('marketplace_customer.phone', '020 7946 0123')
            ->assertJsonPath('marketplace_customer.notes', 'Use the side entrance')
            ->assertDontSee('Private username')->assertDontSee('test@example.invalid');
        $this->assertStringContainsString('Ilford', $result->json('marketplace_customer.shipping_address'));
        $remote['cancelStatus']['cancelState'] = 'CANCEL_PENDING';
        $this->getJson($path)->assertStatus(503)->assertDontSee('contact@example.test');
        $remote['cancelStatus']['cancelState'] = 'NONE_REQUESTED';
        $remote['sellerId'] = 'another-seller';
        $this->getJson($path)->assertStatus(503)->assertDontSee('Private Recipient')->assertDontSee('contact@example.test');
    }

    public function test_ineligible_orders_and_non_admins_cannot_trigger_a_customer_lookup(): void
    {
        $order = $this->seller('amazon-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $path = "/api/admin/orders/$order->id";
        foreach (['fulfilment_owner' => 'marketplace', 'payment_status' => 'pending',
            'channel_exception' => 'Cancellation', 'status' => 'cancelled'] as $field => $value) {
            DB::table('orders')->where('id', $order->id)->update([$field => $value]);
            $this->getJson($path)->assertOk()->assertJsonPath('can_load_marketplace_customer', false)
                ->assertJsonPath('marketplace_customer', null)->assertDontSee('test@example.invalid');
            $this->getJson($path.'/channel-customer')->assertForbidden();
            DB::table('orders')->where('id', $order->id)->update([$field => $order->$field]);
        }
        $this->actingAs(Customer::factory()->create(), 'sanctum');
        $this->getJson($path.'/channel-customer')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_simulated_collection_uses_the_ready_button_and_clock_without_any_external_calls(): void
    {
        $order = $this->seller();
        $path = "/api/admin/orders/$order->id";
        $this->getJson($path)->assertOk()->assertJsonPath('dispatch.state', 'ready')
            ->assertJsonPath('dispatch.simulated', true)->assertJsonMissingPath('customer_email');
        $this->postJson($path.'/channel-dispatch', ['action' => 'book'])->assertUnprocessable();
        $this->postJson($path.'/shipping/label')->assertForbidden();
        $this->postJson($path.'/refund')->assertForbidden();
        $this->ready($order)->assertForbidden();
        $this->getJson($path.'/shipping/label/download')->assertForbidden();
        $tracking = $this->act($order)->assertOk()->assertJsonPath('status', 'processing')
            ->assertJsonPath('dispatch.state', 'labelled')->assertJsonPath('can_mark_dpd_ready', true)
            ->assertJsonMissingPath('shipping_metadata')->json('dispatch.tracking');
        $this->assertStringStartsWith('TEST-DPD-', $tracking);
        $this->assertStringNotContainsString('SIMULATION', DB::table('marketplace_dispatches')->value('label'));
        $this->get($path.'/channel-label')->assertOk()->assertSeeText('NOT VALID FOR SHIPPING');
        $this->act($order)->assertConflict();
        $this->postJson($path.'/channel-dispatch', ['action' => 'handover', 'tracking' => $tracking, 'confirmed' => true])
            ->assertUnprocessable();
        $this->ready($order)->assertOk()->assertJsonPath('order.status', 'processing')
            ->assertJsonPath('order.can_mark_dpd_ready', false)->assertJsonPath('order.dpd_pickup.status', 'ready')
            ->assertJsonPath('order.dpd_pickup.reference', null)->assertJsonMissingPath('order.customer_email');
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $order->id, 'status' => 'practice_ready', 'dpd_pickup_id' => null]);
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->travel(29)->seconds();
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('dpd_pickup.status', 'ready');
        $this->travel(1)->second();
        app(MarketplaceShipping::class)->maintain();
        $this->getJson($path)->assertOk()->assertJsonPath('dpd_pickup.status', 'booked')
            ->assertJsonPath('dpd_pickup.reference', null)->assertJsonPath('status', 'processing')
            ->assertJsonPath('tracking_acknowledgement', null);
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $order->id, 'status' => 'practice_booked', 'dpd_pickup_id' => null]);
        $this->travel(30)->seconds();
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'shipped')
            ->assertJsonPath('tracking_acknowledgement', 'simulated')->assertJsonPath('dispatch.state', 'confirmed');
        $this->getJson($path.'/channel-label')->assertConflict();
        $this->travel(60)->seconds();
        app(MarketplaceShipping::class)->maintain();
        $this->getJson($path)->assertOk()->assertJsonPath('status', 'delivered')
            ->assertJsonPath('tracking_acknowledgement', 'simulated');
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'label' => null]);
        $this->assertDatabaseCount('inventory_holds', 0);
        $this->assertDatabaseEmpty('dpd_pickups');
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_simulated_collection_can_be_removed_and_requeued_without_leaking_into_dpd(): void
    {
        $order = $this->seller('ebay-uk');
        $this->act($order)->assertOk();
        $cancel = "/api/admin/orders/$order->id/shipping/pickup/cancel";
        $this->ready($order)->assertOk();
        $this->postJson($cancel, ['expected_status' => 'ready'])->assertOk()
            ->assertJsonPath('order.can_mark_dpd_ready', true)->assertJsonPath('order.dpd_pickup', null);
        $this->travel(2)->minutes();
        app(MarketplaceShipping::class)->maintain();
        $this->ready($order)->assertOk()->assertJsonPath('order.dpd_pickup.status', 'ready');
        $this->travel(30)->seconds();
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('dpd_pickup.status', 'booked');
        $this->postJson($cancel, ['expected_status' => 'ready'])->assertConflict();
        $this->postJson($cancel, ['expected_status' => 'booked', 'reference' => null])->assertOk()
            ->assertJsonPath('order.can_mark_dpd_ready', true);
        $this->travel(2)->minutes();
        app(MarketplaceShipping::class)->maintain();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'processing', 'tracking_acknowledgement' => null]);
        $this->assertDatabaseEmpty('dpd_pickups');
        Http::assertNothingSent();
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
        $this->act($order)->assertOk();
        $line->update(['quantity' => 2]);
        $this->ready($order)->assertConflict();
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

    public function test_sandbox_target_and_sandbox_orders_cannot_reach_live_dpd_or_tracking(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $client = app(MarketplaceClient::class);
        $this->assertNotNull($client->accountKey($order));
        config(['marketplaces.ebay_environment' => 'sandbox']);
        $this->assertNull($client->accountKey($order));
        $this->app['env'] = 'qa';
        $this->assertNull($client->accountKey($order));
        $this->app['env'] = 'production';
        config(['marketplaces.ebay_environment' => 'production']);
        $order->forceFill(['shipping_metadata' => ['mode' => 'sandbox'] + $order->shipping_metadata])->save();
        $this->assertNull($client->accountKey($order));
        $this->act($order)->assertConflict();
        $this->assertDatabaseEmpty('marketplace_dispatches');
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
        $this->ready($order)->assertConflict();
        $this->assertDatabaseEmpty('dpd_pickup_orders');
        $remote['fulfillmentStartInstructions'][0]['shippingStep']['shipTo']['contactAddress']['city'] = 'Ilford';
        $this->ready($order)->assertOk()->assertJsonPath('order.dpd_pickup.status', 'ready');
        $this->scan($tracking, 'Out for delivery');
        $remote['lineItems'][0]['lineItemId'] = 'replaced';
        $this->act($order, 'refresh')->assertConflict();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipping_fulfillment'));
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'ordered']);
        $remote['lineItems'][0]['lineItemId'] = 'line-1';
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'shipped')->assertJsonPath('dispatch.state', 'confirmed');
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'receipt' => '987', 'label' => null]);
    }

    public function test_live_seller_and_website_parcels_share_one_collection_without_confirming_dispatch(): void
    {
        $order = $this->seller('amazon-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $carrier = $this->mock(DpdCollectionClient::class);
        $carrier->expects('availableDates')->andReturn([[
            'date' => '2026-12-10', 'firstInArea' => '09:00', 'lastInArea' => '17:00', 'collectionCutOff' => '14:00',
        ]]);
        $carrier->expects('book')->with('2026-12-10', '13:55', '17:00', 2, 2.90)->andReturn([
            'collectionReference' => 'REF1234', 'collectionCode' => '1234*12345*123456',
            'contactName' => 'Warehouse', 'email' => 'warehouse@example.test',
        ]);
        $website = Order::factory()->processing()->paid()->create();
        $path = "shipping-labels/dpd/$website->id/label.html";
        Storage::disk('local')->put($path, '<html>Website parcel label</html>');
        $website->update(['shipping_metadata' => [
            'parcels' => [['carrier' => 'dpd', 'reference' => 'parcel_1', 'weight' => 1.25]],
            'shipments' => [['provider' => 'dpd', 'status' => 'pre_transit', 'parcel_reference' => 'parcel_1',
                'shipment_id' => 'website-parcel', 'tracking_number' => '15501234567891', 'label_path' => $path]],
        ]]);
        $this->ready($website)->assertOk();
        $tracking = $this->act($order)->assertOk()->assertJsonPath('dispatch.parcel.weight', 1.65)->json('dispatch.tracking');
        $this->ready($order)->assertOk()->assertJsonPath('order.dpd_pickup.status', 'ready');
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $pickup = DpdPickup::sole();
        $this->assertEqualsCanonicalizing([$website->id, $order->id], $pickup->orders()->pluck('order_id')->all());
        $this->getJson("/api/admin/orders/$order->id")->assertOk()->assertJsonPath('status', 'processing')
            ->assertJsonPath('dpd_pickup.status', 'booked')->assertJsonPath('dpd_pickup.reference', 'REF1234')
            ->assertJsonPath('dpd_pickup.order_count', 2)->assertJsonPath('tracking_acknowledgement', null)
            ->assertJsonMissingPath('customer_email')->assertDontSee('Private Recipient');
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'ordered']);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation'));

        $this->scan($tracking, 'Collected');
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'shipped')->assertJsonPath('dpd_pickup', null);
        $this->postJson("/api/admin/orders/$website->id/shipping/pickup/cancel",
            ['expected_status' => 'booked', 'reference' => 'REF1234'])->assertConflict();
        $this->assertSame('booked', $pickup->refresh()->status);
    }

    public function test_a_collection_after_the_seller_deadline_cannot_be_booked(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote, 201);
        $this->act($order)->assertOk();
        $this->ready($order)->assertOk();
        $carrier = $this->mock(DpdCollectionClient::class);
        $carrier->expects('availableDates')->andReturn([[
            'date' => '2026-12-11', 'firstInArea' => '14:00', 'lastInArea' => '17:00', 'collectionCutOff' => '14:00',
        ]]);
        $carrier->shouldNotReceive('book');
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->getJson("/api/admin/orders/$order->id")->assertOk()->assertJsonPath('dpd_pickup.status', 'failed')
            ->assertJsonPath('status', 'processing')->assertJsonPath('tracking_acknowledgement', null);
    }

    /** Use strict HTTP fakes to exercise the actual production-only paths. */
    private function provider(Order $order, array &$remote, int $response = 204, bool $bookingTimeout = false): void
    {
        $this->app['env'] = 'production';
        config(['marketplaces.ebay_environment' => 'production']);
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
                str_ends_with($url, '/v1/customer/parcel/tracking') => Http::response(['data' => ['parcelDetails' => $this->scans]]),
                str_ends_with($url, '/outboundservices') => Http::response(['data' => [['networkKey' => '1^12', 'networkDesc' => 'DPD NEXT DAY',
                    'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Dpd Next Day'], 'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N']]]),
                str_ends_with($url, '/domestic') => $bookingTimeout ? Http::response('', 504) : Http::response(['data' => [
                    'shipmentId' => 'dpd-test', 'consignments' => [['parcelNumber' => ['15501234567890']]]]]),
                str_contains($url, '/labels') => Http::response(['data' => ['printString' => ['Private Recipient']]]),
                default => throw new \RuntimeException('Unexpected HTTP request'),
            };
        });
    }

    public function test_amazon_waits_for_matching_transit_revalidates_and_only_confirms_once(): void
    {
        $order = $this->seller('amazon-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $tracking = $this->act($order)->assertOk()->assertJsonMissingPath('shipping_address')->assertDontSee('Private Recipient')->json('dispatch.tracking');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation'));
        $this->assertStringNotContainsString('Private Recipient', DB::table('marketplace_dispatches')->value('label'));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $remote['orderItems'][0]['cancellation'] = ['cancellationRequest' => ['requester' => 'BUYER']];
        $this->ready($order)->assertConflict();
        unset($remote['orderItems'][0]['cancellation']);
        $this->ready($order)->assertOk()->assertJsonPath('order.status', 'processing');
        foreach ([['15501234567891', 'Delivered'], [$tracking, 'Customer data received'], [$tracking, 'Unknown']] as [$number, $status]) {
            $this->scan($number, $status);
            $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'processing')
                ->assertJsonPath('tracking_acknowledgement', null);
        }
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/customer/parcel/tracking') && $r['parcelNumbers'] === [$tracking]);
        $this->scan($tracking, 'In transit');
        $remote['recipient']['deliveryAddress']['city'] = 'New destination';
        $this->act($order, 'refresh')->assertConflict();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation'));
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'ordered']);
        $remote['recipient']['deliveryAddress']['city'] = 'Ilford';
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'shipped')
            ->assertJsonPath('tracking_acknowledgement', 'confirmed')->assertDontSee('Private Recipient');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation')
            && $r['packageDetail']['orderItems'] === [['orderItemId' => 'line-1', 'quantity' => 1]]
            && $r['packageDetail']['trackingNumber'] === $tracking && $r['marketplaceId'] === MarketplaceClient::UK);
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'shipped');
        $this->scan($tracking, 'Delivered');
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'delivered')
            ->assertJsonPath('tracking_acknowledgement', 'confirmed');
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'delivered');
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation')));
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'dispatched']);
        $this->assertDatabaseHas('catalog_items', ['on_hand' => 2, 'held' => 0]);
        $this->assertStringNotContainsString('Private Recipient', json_encode(DB::table('audit_logs')->get()));
        Mail::assertNothingSent();
    }

    public function test_polling_can_receive_delivery_first_after_label_expiry_and_dispatch_exactly_once(): void
    {
        $order = $this->seller('amazon-uk', true);
        $remote = [];
        $this->provider($order, $remote);
        $tracking = $this->act($order)->assertOk()->json('dispatch.tracking');
        $this->ready($order)->assertOk();
        $this->scan($tracking, 'Delivered');
        $this->travel(8)->days();
        config(['services.shipping.tracking_poll_enabled' => false]);
        app(MarketplaceShipping::class)->maintain();
        $this->assertDatabaseHas('marketplace_dispatches', ['order_id' => $order->id, 'label' => null]);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/customer/parcel/tracking'));
        config(['services.shipping.tracking_poll_enabled' => true]);
        app(MarketplaceShipping::class)->maintain();
        $this->travel(6)->minutes();
        app(MarketplaceShipping::class)->maintain();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'delivered', 'tracking_acknowledgement' => 'confirmed']);
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'dispatched']);
        $this->assertDatabaseHas('catalog_items', ['on_hand' => 2, 'held' => 0]);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/v1/customer/parcel/tracking')));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/shipmentConfirmation')));
        Mail::assertNothingSent();
    }

    public function test_ebay_uncertain_upload_only_reconciles_by_reading_and_never_rebooks(): void
    {
        $order = $this->seller('ebay-uk', true);
        $remote = [];
        $this->provider($order, $remote, 504);
        $tracking = $this->act($order)->assertOk()->json('dispatch.tracking');
        $this->ready($order)->assertOk();
        $this->scan($tracking, 'Collected');
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('dispatch.state', 'review')
            ->assertJsonPath('tracking_acknowledgement', 'action_required');
        $this->scan($tracking, 'Delivered');
        $this->act($order, 'refresh')->assertOk()->assertJsonPath('status', 'delivered')
            ->assertJsonPath('dispatch.state', 'review');
        $this->act($order, 'check')->assertOk()->assertJsonPath('dispatch.state', 'confirmed')
            ->assertJsonPath('status', 'delivered');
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
