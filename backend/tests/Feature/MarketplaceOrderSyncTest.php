<?php

namespace Tests\Feature;

use App\Channels\ChannelApproval;
use App\Channels\ChannelConnections;
use App\Channels\MarketplaceClient;
use App\Channels\MarketplaceOrderSync;
use App\Channels\MarketplaceParcel;
use App\Channels\SellerListings;
use App\Channels\StockSync;
use App\Inventory\CatalogInventory;
use App\Inventory\InventoryReservations;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MarketplaceOrderSyncTest extends TestCase
{
    use RefreshDatabase;

    private array $amazon = [];

    private array $ebay = [];

    private array $refunds = [];

    private ?string $next = null;

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->startOfSecond());
        Http::preventStrayRequests();
        Mail::fake();
        $this->app['env'] = 'production';
        config(['marketplaces.checks_enabled' => true, 'marketplaces.ebay_environment' => 'production']);
        foreach (['amazon-uk', 'ebay-uk'] as $channel) {
            config(["order_sync.$channel" => true, "marketplaces.$channel" => [
                'seller' => 'SELLER', 'client_id' => 'private-client', 'client_secret' => 'private-secret',
                'refresh_token' => 'private-token', 'service' => 'STANDARD', 'enabled' => true, 'carrier_code' => 'DPD',
            ]]);
        }
        Http::fake(function (Request $request) {
            return match (parse_url($request->url(), PHP_URL_PATH)) {
                '/auth/o2/token', '/identity/v1/oauth2/token' => Http::response(['access_token' => 'private-access']),
                '/sellers/v1/marketplaceParticipations' => Http::response(['payload' => [[
                    'marketplace' => ['id' => MarketplaceClient::UK], 'participation' => ['isParticipating' => true],
                ]]]),
                '/listings/2021-08-01/items/SELLER' => Http::response(['numberOfResults' => 0, 'items' => []]),
                '/commerce/identity/v1/user' => Http::response(['userId' => 'SELLER', 'registrationMarketplaceId' => 'EBAY_GB']),
                '/sell/account/v1/fulfillment_policy' => Http::response(['fulfillmentPolicies' => []]),
                '/orders/2026-01-01/orders' => Http::response(['orders' => $this->amazon, 'pagination' => ['nextToken' => $this->next]], $this->status),
                '/orders/2026-01-01/orders/123-4567890-1234567' => Http::response(['order' => $this->amazon[0]], $this->status),
                '/sell/fulfillment/v1/order/12-34567-12345' => Http::response($this->ebay[0], $this->status),
                '/sell/fulfillment/v1/order' => Http::response(['orders' => $this->ebay, 'total' => count($this->ebay)], $this->status),
                '/finances/2024-06-19/transactions' => Http::response(['payload' => ['transactions' => $this->refunds]]),
                default => throw new \RuntimeException('Unexpected HTTP request'),
            };
        });
    }

    private function item(string $channel, int $units = 2): CatalogItem
    {
        $product = Product::factory()->tracked(6)->create(['product_code' => 'METAL-1', 'shipping_weight_kg' => 1.5,
            'shipping_length_cm' => 49.5, 'shipping_width_cm' => 49.5, 'shipping_height_cm' => 4.7]);
        app(CatalogInventory::class)->initialise($product->id, true);
        $item = $product->catalogItems()->sole();
        $item->forceFill([explode('-', $channel)[0].'_allocated' => $units])->save();
        DB::table('channel_listings')->insert(['item_id' => $item->id, 'channel' => $channel,
            'approved_at' => now()->subDay(), 'approved_account' => ChannelApproval::account($channel)]);

        return $item;
    }

    private function amazon(string $sku): array
    {
        return [
            'orderId' => '123-4567890-1234567', 'salesChannel' => ['marketplaceId' => MarketplaceClient::UK],
            'createdTime' => now()->subHour()->toISOString(), 'lastUpdatedTime' => now()->subMinutes(10)->toISOString(),
            'fulfillment' => ['fulfilledBy' => 'MERCHANT', 'fulfillmentStatus' => 'UNSHIPPED',
                'fulfillmentServiceLevel' => 'STANDARD', 'shipByWindow' => ['latestDateTime' => now()->addDay()->toISOString()]],
            'proceeds' => ['grandTotal' => ['amount' => '22.50', 'currencyCode' => 'GBP']],
            'orderItems' => [['quantityOrdered' => 2, 'product' => ['sellerSku' => $sku, 'title' => 'private-product',
                'price' => ['unitPrice' => ['amount' => '11.25', 'currencyCode' => 'GBP']]]]],
            'buyer' => ['buyerName' => 'private-buyer'],
        ];
    }

    private function ebay(string $sku): array
    {
        return [
            'sellerId' => 'SELLER', 'orderId' => '12-34567-12345', 'creationDate' => now()->subHour()->toISOString(),
            'lastModifiedDate' => now()->subMinutes(10)->toISOString(), 'orderFulfillmentStatus' => 'NOT_STARTED',
            'orderPaymentStatus' => 'PAID', 'cancelStatus' => ['cancelState' => 'NONE_REQUESTED'],
            'fulfillmentStartInstructions' => [['fulfillmentInstructionsType' => 'SHIP_TO',
                'shippingStep' => ['shippingServiceCode' => 'STANDARD', 'shipTo' => ['fullName' => 'private-recipient']]]],
            'lineItems' => [['purchaseMarketplaceId' => 'EBAY_GB', 'sku' => $sku, 'quantity' => 1,
                'lineItemCost' => ['currency' => 'GBP', 'value' => '35.00'],
                'lineItemFulfillmentInstructions' => ['shipByDate' => now()->addDay()->toISOString()]]],
            'pricingSummary' => ['total' => ['currency' => 'GBP', 'value' => '35.00']],
        ];
    }

    private function runSync(string $channel = 'amazon-uk'): void
    {
        $connections = app(ChannelConnections::class);
        if ($connections->status($channel)['status'] !== 'verified') {
            $this->assertSame('verified', $connections->check($channel)['status']);
        }
        app(MarketplaceOrderSync::class)->run($channel);
    }

    public function test_signed_order_triggers_a_single_import_after_response_without_a_scheduled_run(): void
    {
        config(['order_sync.amazon_event_secret' => $secret = str_repeat('x', 32)]);
        $this->assertSame('verified', app(ChannelConnections::class)->check('amazon-uk')['status']);
        $item = $this->item('amazon-uk', 0);
        DB::table('channel_listings')->update(['shared_stock' => true]);
        $this->amazon = [$this->amazon($item->sku)];
        $body = ['seller' => 'SELLER', 'market' => MarketplaceClient::UK, 'order' => $this->amazon[0]['orderId'], 'notification' => 'verified'];
        $stamp = (string) now()->timestamp;
        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/webhooks/orders/amazon-uk', $body, [
                'X-Midia-Timestamp' => $stamp, 'X-Midia-Signature' => hash_hmac('sha256', $stamp.'.'.json_encode($body), $secret),
            ])->assertNoContent();
            $this->assertSame(4, $item->refresh()->available());
        }
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertDatabaseEmpty('marketplace_order_syncs');
        $this->assertNotNull(DB::table('stock_sync_events')->sole()->completed_at);
    }

    public function test_notifications_and_website_share_eight_units_without_double_deductions(): void
    {
        $item = $this->item('amazon-uk', 0);
        $item->forceFill(['on_hand' => 8])->save();
        DB::table('channel_listings')->insert(['item_id' => $item->id, 'channel' => 'ebay-uk',
            'approved_at' => now()->subDay(), 'approved_account' => ChannelApproval::account('ebay-uk')]);
        DB::table('channel_item_profiles')->insert(['item_id' => $item->id, 'amazon_match' => 'link', 'ebay_match' => 'link',
            'amazon_listing_id' => 'AMZ', 'ebay_listing_id' => '123']);
        $remote = ['amazon-uk' => 8, 'ebay-uk' => 8];
        foreach (['amazon-uk' => 'AMZ', 'ebay-uk' => '123'] as $channel => $id) {
            config(["marketplaces.catalogue.$channel" => ['read' => true, 'write' => true]]);
            $this->runSync($channel);
            DB::table('channel_listings')->where('channel', $channel)->update(['shared_stock' => true, 'sync_state' => 'synced',
                'sent_price' => 1500, 'sent_quantity' => 8, 'remote_listing_id' => $id]);
        }
        $api = $this->mock(SellerListings::class);
        $api->shouldReceive('inspect')->andReturnUsing(function ($channel, $sku, $id) use (&$remote) {
            return ['listing_id' => $id, 'sku' => $sku, 'gtin' => null, 'live' => true, 'manageable' => true,
                'price_pence' => 1500, 'quantity' => $remote[$channel]];
        });
        $api->shouldReceive('publish')->times(4)->andReturnUsing(function ($channel, $data, $id) use (&$remote) {
            $this->assertTrue($data['stock_only']);
            $this->assertSame($remote[$channel], $data['observed_quantity']);
            $remote[$channel] = $data['quantity'];

            return $id;
        });
        $sync = app(StockSync::class);
        $this->amazon = [$this->amazon($item->sku)];
        $this->amazon[0]['orderItems'][0]['quantityOrdered'] = 5;
        $remote['amazon-uk'] = 3;
        $id = $this->amazon[0]['orderId'];
        foreach (['event-a', 'event-a', 'event-b'] as $event) {
            StockSync::receive('amazon-uk', $event, $id);
        }
        $this->status = 503;
        $sync->drain();
        $this->assertDatabaseCount('stock_sync_events', 2);
        $this->assertSame(8, $item->refresh()->available());
        $this->status = 200;
        $this->travel(11)->seconds();
        $sync->drain();
        $this->assertSame(3, $item->refresh()->available());
        $this->assertSame([3, 3], array_values($remote));
        $this->runSync('amazon-uk');
        $this->assertSame(5, $item->refresh()->held);
        $this->assertDatabaseCount('inventory_holds', 1);
        $inventory = app(InventoryReservations::class);
        $line = ['product_id' => $item->product_id, 'inventory_item_id' => $item->id, 'variant_details' => [], 'quantity' => 2];
        $inventory->reserveCard([$line], 'attempt', 'test-card');
        $sync->drain();
        $this->assertSame(1, $item->refresh()->available());
        $this->assertSame([1, 1], array_values($remote));
        $this->ebay = [$this->ebay($item->sku)];
        $remote['ebay-uk'] = 0;
        StockSync::receive('ebay-uk', 'event-c', $this->ebay[0]['orderId']);
        $sync->drain();
        $this->assertSame(0, $item->refresh()->available());
        $this->assertSame([0, 0], array_values($remote));
        $this->assertSame(0, (int) Product::find($item->product_id)->stock_quantity);
        $this->ebay[0]['cancelStatus']['cancelState'] = 'CANCELED';
        $this->ebay[0]['lastModifiedDate'] = now()->toISOString();
        StockSync::receive('ebay-uk', 'event-d', $this->ebay[0]['orderId']);
        config(['marketplaces.catalogue.ebay-uk.write' => false, 'marketplaces.catalogue.amazon-uk.write' => false]);
        $sync->drain();
        $this->runSync('ebay-uk');
        $this->assertSame(1, $item->refresh()->available());
        $inventory->releaseCancelledIntent('test-card');
        $inventory->releaseCancelledIntent('test-card');
        $this->assertSame(3, $item->refresh()->available());
        $this->assertSame(0, $item->allocated());
        Mail::assertNothingSent();
    }

    public function test_disabled_unverified_and_qa_commands_make_no_calls(): void
    {
        $this->artisan('channels:sync-orders amazon-uk')->assertFailed();
        $this->app['env'] = 'qa';
        $this->artisan('channels:sync-orders')->assertSuccessful();
        $this->app['env'] = 'production';
        config(['order_sync.amazon-uk' => false]);
        $this->artisan('channels:sync-orders amazon-uk')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_ebay_order_sync_blocks_incompatible_and_unknown_targets_before_contacting_ebay(): void
    {
        foreach ([['production', 'sandbox'], ['qa', 'production'], ['local', 'production'], ['production', 'typo']] as [$app, $target]) {
            $this->app->detectEnvironment(fn () => $app);
            config(['marketplaces.ebay_environment' => $target]);
            $this->assertFalse(app(MarketplaceOrderSync::class)->enabled('ebay-uk'));
            $this->artisan('channels:sync-orders ebay-uk')->expectsOutputToContain('ebay-uk disabled')->assertSuccessful();
        }
        Http::assertNothingSent();
        $this->assertDatabaseEmpty('marketplace_order_syncs');
    }

    public function test_ebay_sandbox_imports_are_identifiable_and_ineligible_for_live_dispatch(): void
    {
        $productionAccount = ChannelApproval::account('ebay-uk');
        $this->app->detectEnvironment(fn () => 'qa');
        config(['marketplaces.ebay_environment' => 'sandbox']);
        $this->assertNotSame($productionAccount, ChannelApproval::account('ebay-uk'));
        $item = $this->item('ebay-uk');
        $this->ebay[] = $this->ebay($item->sku);
        $this->runSync('ebay-uk');
        $this->runSync('ebay-uk');
        Http::assertSent(fn (Request $r) => $r->method() === 'GET'
            && str_starts_with($r->url(), 'https://api.sandbox.ebay.com/sell/fulfillment/v1/order?'));
        Http::assertNotSent(fn (Request $r) => ! in_array(parse_url($r->url(), PHP_URL_HOST),
            ['api.sandbox.ebay.com', 'apiz.sandbox.ebay.com'], true));
        $order = Order::sole();
        $this->assertSame('EBY-SANDBOX-'.$this->ebay[0]['orderId'], $order->order_number);
        $this->assertSame('sandbox', $order->shipping_metadata['mode']);
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertDatabaseHas('catalog_items', ['ebay_allocated' => 1, 'held' => 1]);
        $this->assertTrue(app(MarketplaceOrderSync::class)->fresh('ebay-uk'));

        $this->app->detectEnvironment(fn () => 'production');
        config(['marketplaces.ebay_environment' => 'production', 'services.shipping.mock' => false,
            'services.shipping.carriers.dpd.key' => 'test', 'services.shipping.carriers.dpd.secret' => 'test',
            'services.shipping.carriers.dpd.base_url' => 'https://api.customers.dpd.co.uk']);
        $this->assertNull(app(MarketplaceParcel::class)->account($order));
        $this->assertNull(app(MarketplaceClient::class)->accountKey($order));
        $this->assertSame('unchecked', app(ChannelConnections::class)->status('ebay-uk')['status']);
        $this->assertFalse(app(MarketplaceOrderSync::class)->fresh('ebay-uk'));
        $this->assertDatabaseEmpty('marketplace_dispatches');
        Mail::assertNothingSent();
    }

    public function test_sandbox_only_reserves_sales_after_approval_and_releases_a_cancelled_sale_once(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        config(['marketplaces.ebay_environment' => 'sandbox']);
        $item = $this->item('ebay-uk');
        $item->channelDrafts()->update(['approved_at' => now()->subMinutes(30)]);
        $old = $this->ebay($item->sku);
        $sale = array_replace($old, ['orderId' => '12-34567-12346', 'creationDate' => now()->subMinutes(20)->toISOString()]);
        $this->ebay = [$old, $sale];
        $this->runSync('ebay-uk');
        $this->runSync('ebay-uk');

        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseHas('orders', ['external_order_ref' => $old['orderId'], 'channel_exception' => 'seller_portal']);
        $order = Order::where('external_order_ref', $sale['orderId'])->sole();
        $this->assertNull($order->channel_exception);
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'ordered']);
        $this->assertDatabaseHas('catalog_items', ['id' => $item->id, 'ebay_allocated' => 1, 'held' => 1]);

        $this->ebay[1]['cancelStatus']['cancelState'] = 'CANCELED';
        $this->ebay[1]['orderPaymentStatus'] = 'FULLY_REFUNDED';
        $this->ebay[1]['lastModifiedDate'] = now()->subMinutes(5)->toISOString();
        $this->runSync('ebay-uk');
        $this->runSync('ebay-uk');

        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertSame('refunded', $order->payment_status);
        $this->assertSame('35.00', $order->refunded_amount);
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertDatabaseHas('inventory_holds', ['order_id' => $order->id, 'status' => 'released']);
        $this->assertDatabaseHas('catalog_items', ['id' => $item->id, 'ebay_allocated' => 2, 'held' => 0, 'on_hand' => 6]);
        $this->assertDatabaseEmpty('marketplace_dispatches');
        Mail::assertNothingSent();
    }

    public function test_sandbox_cannot_retry_or_replace_a_live_order_with_the_same_seller_and_reference(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        config(['marketplaces.ebay_environment' => 'sandbox']);
        $item = $this->item('ebay-uk', 0);
        $this->ebay[] = $this->ebay($item->sku);
        $this->runSync('ebay-uk');
        $order = Order::sole();
        $this->assertSame('allocation_required', $order->channel_exception);
        $order->forceFill(['shipping_metadata' => ['mode' => 'live'] + $order->shipping_metadata,
            'order_number' => 'EBY-'.$order->external_order_ref])->saveQuietly();
        $item->ebay_allocated = 2;
        $item->save();
        $this->ebay[0]['cancelStatus']['cancelState'] = 'CANCELED';
        $this->artisan('channels:sync-orders ebay-uk')->assertFailed();
        $this->assertSame('live', $order->refresh()->shipping_metadata['mode']);
        $this->assertSame('allocation_required', $order->channel_exception);
        $this->assertSame('processing', $order->status);
        $this->assertDatabaseHas('catalog_items', ['ebay_allocated' => 2, 'held' => 0]);
        $this->assertDatabaseEmpty('inventory_holds');
    }

    public function test_amazon_pagination_reserves_once_and_cancel_restores_allocated_units(): void
    {
        $item = $this->item('amazon-uk');
        $this->amazon[] = $this->amazon($item->sku);
        $this->next = 'secret-next-page';
        $this->runSync();
        $sync = app(MarketplaceOrderSync::class);
        $this->assertFalse($sync->fresh('amazon-uk'));
        $this->assertStringNotContainsString($this->next, DB::table('marketplace_order_syncs')->value('continuation'));
        $this->next = null;
        $this->runSync();
        Http::assertSent(fn ($request) => str_contains($request->url(), 'paginationToken=secret-next-page'));
        $this->assertTrue($sync->fresh('amazon-uk'));
        $order = Order::sole();
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(22.5, $order->total);
        $this->assertSame('£11.25', $order->items()->sole()->product_price);
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->assertDatabaseHas('catalog_items', ['amazon_allocated' => 0, 'held' => 2, 'on_hand' => 6]);
        $this->assertSame(4, $item->refresh()->available());
        $this->assertStringNotContainsString('private-', json_encode($order->load('items')));
        config(['services.shipping.mock' => false, 'services.shipping.carriers.dpd.key' => 'test',
            'services.shipping.carriers.dpd.secret' => 'test', 'services.shipping.carriers.dpd.base_url' => 'https://api.customers.dpd.co.uk']);
        $this->assertSame(2, app(MarketplaceParcel::class)->local($order)['lines'][$item->sku]['quantity']);
        $this->amazon[0]['fulfillment']['fulfillmentStatus'] = 'CANCELLED';
        $this->amazon[0]['lastUpdatedTime'] = now()->subMinutes(5)->toISOString();
        $this->runSync();
        $this->runSync();
        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertDatabaseHas('inventory_holds', ['status' => 'released']);
        $this->assertDatabaseHas('catalog_items', ['amazon_allocated' => 2, 'held' => 0, 'on_hand' => 6]);
        Mail::assertNothingSent();
    }

    public function test_cancellation_after_release_does_not_reserve_stock_for_an_unapproved_plan(): void
    {
        $item = $this->item('amazon-uk');
        $this->amazon[] = $this->amazon($item->sku);
        $this->runSync();
        $item->channelDrafts()->update(['approved_at' => null, 'approved_account' => null, 'planned_units' => 0]);
        $this->amazon[0]['fulfillment']['fulfillmentStatus'] = 'CANCELLED';
        $this->amazon[0]['lastUpdatedTime'] = now()->subMinutes(5)->toISOString();
        $this->runSync();
        $this->assertSame(6, $item->refresh()->available());
        $this->assertSame(0, $item->amazon_allocated);
    }

    public function test_ebay_retries_shortages_and_never_reverses_an_external_dispatch_for_a_refund(): void
    {
        $item = $this->item('ebay-uk', 0);
        $data = $this->ebay($item->sku);
        $this->ebay = [$data];
        $this->runSync('ebay-uk');
        $order = Order::sole();
        $this->assertSame('live', $order->shipping_metadata['mode']);
        $this->assertSame('EBY-'.$data['orderId'], $order->order_number);
        $this->assertSame('allocation_required', $order->channel_exception);
        $this->assertFalse(app(MarketplaceOrderSync::class)->fresh('ebay-uk'));
        $this->assertDatabaseEmpty('inventory_holds');
        $item->ebay_allocated = 2;
        $item->save();
        $this->ebay = [];
        $this->runSync('ebay-uk');
        $this->assertNull($order->refresh()->channel_exception);
        $this->assertDatabaseHas('catalog_items', ['ebay_allocated' => 1, 'held' => 1]);
        $this->assertTrue(app(MarketplaceOrderSync::class)->fresh('ebay-uk'));
        $data['orderFulfillmentStatus'] = 'FULFILLED';
        $data['orderPaymentStatus'] = 'PARTIALLY_REFUNDED';
        $data['paymentSummary']['refunds'][] = ['refundStatus' => 'REFUNDED', 'amount' => ['value' => '4.70', 'currency' => 'GBP']];
        $this->ebay = [$data];
        $this->runSync('ebay-uk');
        $this->runSync('ebay-uk');
        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertSame('4.70', $order->refunded_amount);
        $this->assertDatabaseHas('catalog_items', ['ebay_allocated' => 1, 'held' => 0, 'on_hand' => 5]);
        $this->assertStringNotContainsString('private-', json_encode($order->load('items')));
        $this->ebay[0]['orderPaymentStatus'] = 'FULLY_REFUNDED';
        $this->runSync('ebay-uk');
        $this->assertSame('refunded', $order->refresh()->payment_status);
        $this->assertSame('35.00', $order->refunded_amount);
        $this->assertDatabaseHas('inventory_holds', ['status' => 'dispatched']);
        Mail::assertNothingSent();
    }

    public function test_amazon_finance_replays_use_gross_refund_only_and_never_reserve_fba(): void
    {
        $item = $this->item('amazon-uk');
        $this->amazon[] = $this->amazon($item->sku);
        $this->amazon[0]['fulfillment']['fulfilledBy'] = 'AMAZON';
        $this->refunds[] = [
            'transactionType' => 'Refund', 'transactionStatus' => 'RELEASED', 'transactionId' => 'private-transaction',
            'relatedIdentifiers' => [['relatedIdentifierName' => 'ORDER_ID', 'relatedIdentifierValue' => $this->amazon[0]['orderId']]],
            'totalAmount' => ['currencyAmount' => -5, 'currencyCode' => 'GBP'],
            'breakdowns' => [['breakdownType' => 'RefundedSales', 'breakdownAmount' => ['currencyAmount' => -6.75, 'currencyCode' => 'GBP']]],
        ];
        $this->runSync();
        $this->runSync();
        $order = Order::sole();
        $this->assertSame('marketplace', $order->fulfilment_owner);
        $this->assertSame('6.75', $order->refunded_amount);
        $this->assertSame('partially_refunded', $order->payment_status);
        $this->assertDatabaseEmpty('inventory_holds');
        $this->assertStringNotContainsString('private-', json_encode($order));
        $this->refunds[0]['transactionId'] = 'second';
        unset($this->refunds[0]['breakdowns']);
        $this->runSync();
        $this->assertNull($order->refresh()->refunded_amount);
        $this->assertSame('refund_review', $order->channel_exception);
    }

    public function test_preexisting_unmanaged_orders_stay_external_after_adoption_and_errors_do_not_advance_the_window(): void
    {
        $this->amazon[] = $this->amazon('METAL-1');
        $this->runSync();
        $this->item('amazon-uk');
        $this->runSync();
        $this->assertSame('seller_portal', Order::sole()->channel_exception);
        $this->assertDatabaseEmpty('inventory_holds');
        $this->status = 429;
        $query = DB::table('marketplace_order_syncs')->where('stream', 'orders');
        $completed = $query->value('completed_through');
        $this->travel(5)->minutes();
        $this->artisan('channels:sync-orders amazon-uk')->assertFailed();
        $this->assertSame($completed, $query->value('completed_through'));
        $this->assertFalse(app(MarketplaceOrderSync::class)->fresh('amazon-uk'));
        $this->status = 200;
        $this->amazon[0]['proceeds']['grandTotal']['currencyCode'] = 'USD';
        $this->artisan('channels:sync-orders amazon-uk')->assertFailed();
        $this->assertSame($completed, $query->value('completed_through'));
        $this->assertDatabaseEmpty('inventory_holds');
    }

    public function test_a_mixed_ebay_order_reserves_only_approved_lines_and_ignores_stale_updates(): void
    {
        $item = $this->item('ebay-uk');
        $before = Product::findOrFail($item->product_id)->inventory_version;
        $data = $this->ebay($item->sku);
        $data['lineItems'][] = ['sku' => 'OTHER'] + $data['lineItems'][0];
        $this->ebay = [$data];
        $this->runSync('ebay-uk');
        $this->runSync('ebay-uk');
        $this->assertDatabaseHas('catalog_items', ['ebay_allocated' => 1, 'held' => 1]);
        $this->assertEquals($before + 1, Product::findOrFail($item->product_id)->inventory_version);
        $order = Order::sole();
        $this->assertSame('seller_portal', $order->channel_exception);
        $this->ebay[0]['cancelStatus']['cancelState'] = 'CANCELED';
        $this->ebay[0]['lastModifiedDate'] = now()->subMinutes(30)->toISOString();
        $this->runSync('ebay-uk');
        $this->assertSame('processing', $order->refresh()->status);
        $this->ebay[0]['lastModifiedDate'] = now()->subMinutes(5)->toISOString();
        $this->runSync('ebay-uk');
        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertDatabaseHas('catalog_items', ['ebay_allocated' => 2, 'held' => 0, 'on_hand' => 6]);
        $this->assertDatabaseCount('inventory_holds', 1);
    }

    public function test_pending_amazon_payment_holds_stock_and_changed_quantities_cannot_silently_ship(): void
    {
        $item = $this->item('amazon-uk');
        $paid = $this->amazon($item->sku);
        $this->amazon = [$paid];
        $this->amazon[0]['fulfillment']['fulfillmentStatus'] = 'PENDING';
        $this->amazon[0]['lastUpdatedTime'] = now()->subMinutes(30)->toISOString();
        unset($this->amazon[0]['proceeds']);
        $this->runSync();
        $order = Order::sole();
        $this->assertSame('pending', $order->payment_status);
        $this->assertDatabaseHas('catalog_items', ['amazon_allocated' => 0, 'held' => 2]);
        $this->amazon = [$paid];
        $this->runSync();
        $this->assertSame('paid', $order->refresh()->payment_status);
        $this->assertEquals(22.5, $order->total);
        $this->assertDatabaseCount('inventory_holds', 1);
        $this->amazon[0]['orderItems'][0]['quantityOrdered'] = 1;
        $this->amazon[0]['fulfillment']['fulfillmentStatus'] = 'SHIPPED';
        $this->runSync();
        $this->assertSame('order_changed', $order->refresh()->channel_exception);
        $this->assertSame('processing', $order->status);
        $this->assertFalse(app(MarketplaceOrderSync::class)->fresh('amazon-uk'));
        $this->assertDatabaseHas('catalog_items', ['held' => 2, 'on_hand' => 6]);
    }
}
