<?php

namespace Tests\Feature;

use App\Channels\ChannelApproval;
use App\Channels\ChannelConnections;
use App\Channels\MarketplaceClient;
use App\Channels\SellerCatalogue;
use App\Channels\SellerListings;
use App\Channels\StockSync;
use App\Models\AdminUser;
use App\Models\CatalogItem;
use App\Models\ChannelListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SellerCatalogueTest extends TestCase
{
    use RefreshDatabase;

    private const CHANNEL = 'amazon-uk';

    private array $offers = [];

    private CatalogItem $item;

    private SellerListings $api;

    private function prepareDraft(string $channel): void
    {
        Http::preventStrayRequests();
        $market = explode('-', $channel)[0];
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $product = $this->postJson('/api/admin/products', [
            'name' => 'Steel filter', 'product_code' => 'STEEL', 'description' => 'Filter.',
            'image' => '/images/filter.jpg', 'price' => '£16.00', 'active' => true, 'track_stock' => true,
            'variants' => [['option' => 'Size', 'value' => '495', 'stock' => 5, 'safety_stock' => 1,
                'shipping_weight_kg' => 2, 'shipping_length_cm' => 50, 'shipping_width_cm' => 50, 'shipping_height_cm' => 5]],
        ])->assertCreated()->json();
        $this->item = CatalogItem::sole();
        $product['preparation_changes'] = [[
            'item_id' => $this->item->id, 'brand' => 'Example', 'manufacturer' => 'Example Works',
            'gtin' => '036000291452', $market.'_category' => $channel === 'ebay-uk' ? '12345' : 'Filters',
            $market.'_match' => 'new', $market.'_allocated' => 3,
        ]];
        $product['channel_changes'] = [['item_id' => $this->item->id, 'channel' => $channel, 'selected' => true]];
        $this->putJson('/api/admin/products/'.$product['id'], $product)->assertOk();
        $this->api = Mockery::mock(SellerListings::class);
        $this->app->instance(SellerListings::class, $this->api);
        $this->api->shouldReceive('snapshot')->andReturnUsing(fn () => $this->offers);
        config(["marketplaces.catalogue.$channel" => ['read' => true, 'write' => true], "order_sync.$channel" => true,
            'marketplaces.checks_enabled' => true, "marketplaces.$channel" => [
                'client_id' => 'example', 'client_secret' => 'example', 'refresh_token' => 'example', 'seller' => 'SELLER',
            ], 'app.frontend_url' => 'https://shop.example']);
    }

    private function setupSeller(): void
    {
        $this->prepareDraft(self::CHANNEL);
        $this->assertSame('disabled', $this->sync());
        $this->decision('approve', 1);
        Http::assertNothingSent();
        $this->app['env'] = 'production';
        Http::fake([
            'https://api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'example']),
            '*/sellers/v1/marketplaceParticipations' => Http::response(['payload' => [[
                'marketplace' => ['id' => MarketplaceClient::UK], 'participation' => ['isParticipating' => true],
            ]]]),
            '*/listings/2021-08-01/items/*' => Http::response(['numberOfResults' => 0, 'items' => []]),
        ]);
        $this->assertSame('verified', app(ChannelConnections::class)->check(self::CHANNEL)['status']);
        DB::table('marketplace_order_syncs')->insert([
            'channel' => self::CHANNEL, 'stream' => 'orders', 'account' => ChannelApproval::account(self::CHANNEL),
            'complete' => true, 'completed_through' => now()->subMinutes(3), 'window_start' => now()->subDay(), 'window_end' => now(),
        ]);
        $this->decision('approve', 1);
        $this->sync();
        $this->assertSame(4, $this->item->fresh()->available());
        $this->decision('approve');
        $this->assertSame(4, $this->item->fresh()->available());
        $this->assertTrue(ChannelListing::sole()->shared_stock);
        $this->assertDatabaseHas('products', ['id' => $this->item->product_id, 'stock_quantity' => 4]);
    }

    private function decision(string $action, int $exit = 0): void
    {
        $this->artisan("channels:listing $action amazon-uk {$this->item->sku} --confirm")->assertExitCode($exit);
    }

    private function sync(): string
    {
        return app(SellerCatalogue::class)->run(self::CHANNEL);
    }

    private function offer(): array
    {
        return ['listing_id' => 'L1', 'sku' => $this->item->sku, 'gtin' => '036000291452', 'title' => 'Filter',
            'live' => true, 'manageable' => true, 'price_pence' => 1600, 'quantity' => 3];
    }

    private function prepareSandboxDraft(): SellerCatalogue
    {
        $this->prepareDraft('ebay-uk');
        $this->app['env'] = 'qa';
        config(['marketplaces.ebay_environment' => 'production']);
        $catalogue = app(SellerCatalogue::class);
        $this->assertSame('disabled', $catalogue->run('ebay-uk'));
        Http::assertNothingSent();

        config(['marketplaces.ebay_environment' => 'sandbox']);
        Http::fake([
            'https://api.sandbox.ebay.com/identity/v1/oauth2/token' => Http::response(['access_token' => 'example']),
            'https://apiz.sandbox.ebay.com/commerce/identity/v1/user' => Http::response(['userId' => 'SELLER', 'registrationMarketplaceId' => 'EBAY_GB']),
            'https://api.sandbox.ebay.com/sell/account/v1/fulfillment_policy*' => Http::response(['fulfillmentPolicies' => []]),
            'https://api.sandbox.ebay.com/sell/fulfillment/v1/order?*' => Http::response(['total' => 0]),
        ]);

        return $catalogue;
    }

    public function test_qa_ebay_recheck_refreshes_offers_only_on_an_explicit_verified_sandbox_read(): void
    {
        $this->prepareSandboxDraft();
        $this->offers = [$this->offer()];
        $this->api->shouldNotReceive('publish', 'withdraw');
        $path = '/api/admin/sales-channels/ebay-uk';
        $this->getJson($path)->assertOk()->assertJsonPath('offers_checked_at', null);
        Http::assertNothingSent();
        $this->assertDatabaseEmpty('seller_snapshots');

        config(['marketplaces.catalogue.ebay-uk.read' => false]);
        $this->postJson($path.'/check-connection')->assertOk()->assertJsonPath('connected', true)
            ->assertJsonMissingPath('offers_refreshed');
        $this->assertDatabaseEmpty('seller_snapshots');

        config(['marketplaces.catalogue.ebay-uk.read' => true]);
        $this->postJson($path.'/check-connection')->assertOk()->assertJsonPath('connected', true)
            ->assertJsonPath('offers_refreshed', true);
        $this->assertDatabaseHas('channel_candidate_offers', ['channel' => 'ebay-uk', 'listing_id' => 'L1']);
        $this->assertNotNull($this->getJson($path)->assertOk()->json('offers_checked_at'));
        $this->assertDatabaseEmpty('marketplace_order_syncs');
        $this->assertNull(ChannelListing::sole()->approved_at);
    }

    public function test_failed_qa_ebay_offer_refresh_keeps_verified_access_and_last_good_snapshot(): void
    {
        $this->prepareSandboxDraft();
        $this->offers = [$this->offer()];
        $path = '/api/admin/sales-channels/ebay-uk/check-connection';
        $this->postJson($path)->assertOk()->assertJsonPath('offers_refreshed', true);
        $this->travel(16)->minutes();
        $this->offers = [['listing_id' => 'private-invalid-offer']];
        $this->postJson($path)->assertOk()->assertJsonPath('connection.status', 'verified')
            ->assertJsonPath('connected', true)->assertJsonPath('offers_refreshed', false)
            ->assertDontSee('private-invalid-offer')->assertDontSee('Incomplete seller response');
        $this->assertDatabaseHas('channel_candidate_offers', ['channel' => 'ebay-uk', 'listing_id' => 'L1']);
        $this->assertNull(ChannelApproval::snapshotTime('ebay-uk'));
    }

    private function publishSandboxDraft(): SellerCatalogue
    {
        $catalogue = $this->prepareSandboxDraft();
        $connections = app(ChannelConnections::class);
        $this->assertSame('verified', $connections->check('ebay-uk')['status']);
        $catalogue->run('ebay-uk', true);
        $approval = "channels:listing approve ebay-uk {$this->item->sku} --confirm";
        $this->artisan($approval)->assertFailed();
        $this->artisan('channels:sync-orders ebay-uk')->assertSuccessful();
        $this->artisan($approval)->assertSuccessful();
        $account = ChannelApproval::account('ebay-uk');
        $this->assertSame($account, ChannelListing::sole()->approved_account);
        $this->assertSame(4, $this->item->fresh()->available());
        $this->api->shouldReceive('publish')->once()->with('ebay-uk', Mockery::on(fn ($data) => $data['category'] === '12345' && $data['quantity'] === 3), null)->andReturn('987');
        $catalogue->run('ebay-uk');
        $this->assertSame('987', ChannelListing::sole()->remote_listing_id);

        return $catalogue;
    }

    public function test_admin_limit_and_all_update_an_approved_offer_without_reserving_inventory(): void
    {
        $catalogue = $this->publishSandboxDraft();
        $this->offers = [['listing_id' => '987'] + $this->offer()];
        $catalogue->run('ebay-uk');
        $this->api->shouldReceive('inspect')->andReturnUsing(fn () => $this->offers[0]);
        $this->api->shouldReceive('publish')->twice()->andReturnUsing(function ($channel, $data, $id) {
            $this->assertTrue($data['stock_only']);
            $this->offers[0]['quantity'] = $data['quantity'];

            return $id;
        });
        $path = '/api/admin/products/'.$this->item->product_id;
        foreach ([2, null] as $limit) {
            $product = $this->getJson($path)->assertOk()->json();
            $product['preparation_changes'] = [['item_id' => $this->item->id, 'ebay_allocated' => $limit]];
            $this->putJson($path, $product)->assertOk();
            $this->assertSame($limit ?? 4, $this->offers[0]['quantity']);
            $this->assertSame(4, $this->item->refresh()->available());
            $this->assertSame($limit, ChannelListing::sole()->planned_units);
        }
    }

    public function test_committed_stock_change_retries_a_failed_read_then_updates_only_stock_and_preserves_newer_intent(): void
    {
        $catalogue = $this->publishSandboxDraft();
        $this->offers = [['listing_id' => '987'] + $this->offer()];
        $catalogue->run('ebay-uk');
        $item = $this->item->refresh();
        $change = function (int $count) use ($item) {
            DB::transaction(function () use ($item, $count) {
                $before = $item->refresh()->balance();
                $item->on_hand = $count;
                $item->record('count', 'count-'.$count, $before);
            });
        };
        DB::beginTransaction();
        $change(2);
        DB::rollBack();
        $this->assertDatabaseEmpty('stock_sync_events');
        $change(3);
        $this->api->shouldReceive('inspect')->once()->andThrow(new \RuntimeException);
        $this->api->shouldReceive('inspect')->andReturnUsing(fn () => $this->offers[0]);
        $this->api->shouldReceive('publish')->twice()->andReturnUsing(function ($channel, $data, $id) use ($change) {
            $this->assertTrue($data['stock_only']);
            $this->assertSame('987', $id);
            $this->offers[0]['quantity'] = $data['quantity'];
            if ($data['quantity'] === 2) {
                $change(1);
            }

            return $id;
        });
        $sync = app(StockSync::class);
        $sync->drain();
        $this->assertDatabaseHas('stock_sync_events', ['attempts' => 1]);
        $this->travel(11)->seconds();
        $sync->drain();
        $this->assertSame(2, $this->offers[0]['quantity']);
        $this->assertDatabaseHas('stock_sync_events', ['attempts' => 0]);
        $sync->drain();
        $this->assertSame(0, $this->offers[0]['quantity']);
        $this->travel(11)->seconds();
        $sync->drain();
        $this->assertDatabaseEmpty('stock_sync_events');
    }

    public function test_ebay_sandbox_approval_requires_fresh_reads_and_cannot_be_reused_in_production(): void
    {
        $this->publishSandboxDraft();
        $account = ChannelListing::sole()->approved_account;
        $this->app['env'] = 'production';
        config(['marketplaces.ebay_environment' => 'production']);
        $this->assertSame(hash('sha256', 'ebay-uk|SELLER'), ChannelApproval::account('ebay-uk'));
        $this->assertNotSame($account, ChannelApproval::account('ebay-uk'));
        $this->assertNull(ChannelApproval::snapshotTime('ebay-uk'));
        $this->assertSame('unchecked', app(ChannelConnections::class)->status('ebay-uk')['status']);
        $this->artisan("channels:listing withdraw ebay-uk {$this->item->sku} --confirm")->assertFailed();
        $this->assertSame('pending', ChannelListing::sole()->sync_state);
    }

    public function test_ebay_confirms_an_uncertain_price_and_stock_update_by_reading_without_replaying_it(): void
    {
        $catalogue = $this->publishSandboxDraft();
        $this->offers = [['listing_id' => '987'] + $this->offer()];
        $catalogue->run('ebay-uk');
        $draft = ChannelListing::sole();
        $this->assertSame('synced', $draft->sync_state);
        $draft->price_override_pence = 1695;
        $draft->planned_units = 4;
        $draft->save();
        $this->api->shouldReceive('publish')->once()->with('ebay-uk', Mockery::on(fn ($data) => $data['observed_quantity'] === 3
            && $data['quantity'] === 4 && $data['price_pence'] === 1695), '987')->andThrow(new \RuntimeException);
        $this->artisan('channels:sync-listings ebay-uk')->assertFailed();
        $this->assertSame('sending', $draft->refresh()->sync_state);

        // A stale snapshot cannot confirm the edit or trigger a second write.
        $catalogue->run('ebay-uk');
        $this->assertSame('sending', $draft->refresh()->sync_state);
        $this->assertNotNull($draft->sync_issue);
        $this->offers[0]['price_pence'] = 1695;
        $this->offers[0]['quantity'] = 4;
        $catalogue->run('ebay-uk');
        $this->assertSame('synced', $draft->refresh()->sync_state);
        $this->assertNull($draft->sync_issue);
        $this->assertSame('987', $draft->remote_listing_id);
    }

    public function test_approval_shares_then_sync_confirms_changes_and_releases_only_after_order_catchup(): void
    {
        $this->setupSeller();
        $this->api->shouldReceive('publish')->once()->with(self::CHANNEL, Mockery::on(fn ($data) => $data['quantity'] === 3 && $data['price_pence'] === 1600 && $data['observed_quantity'] === null), null)->andReturn('L1');
        $this->api->shouldReceive('publish')->once()->with(self::CHANNEL, Mockery::on(fn ($data) => $data['price_pence'] === 1995 && $data['observed_quantity'] === 3), 'L1')->andReturn('L1');
        $this->sync();
        $this->assertSame('pending', ChannelListing::sole()->sync_state);
        $this->sync();
        $this->offers = [$this->offer()];
        $this->sync();
        $this->assertSame('synced', ChannelListing::sole()->sync_state);
        $this->getJson('/api/admin/sales-channels/amazon-uk')->assertOk()->assertJsonPath('live_count', 1)
            ->assertJsonPath('items.0.status', 'Live');
        ChannelListing::query()->update(['price_override_pence' => 1995]);
        $this->sync();
        $this->assertSame(1995, ChannelListing::sole()->sent_price);
        $this->offers[0]['price_pence'] = 1995;
        $this->sync();
        $this->decision('withdraw');
        $this->api->shouldReceive('withdraw')->once();
        $this->sync();
        $this->decision('release', 1);
        $this->offers = [];
        $this->sync();
        $this->decision('release', 1);
        $this->travel(4)->minutes();
        DB::table('marketplace_order_syncs')->update(['completed_through' => now()->subMinutes(3)]);
        $this->decision('release');
        $this->assertSame(4, $this->item->fresh()->available());
        $this->assertNull(ChannelListing::sole()->approved_at);
    }

    public function test_uncertain_create_never_replays_and_only_a_matching_remote_offer_can_be_adopted(): void
    {
        $this->setupSeller();
        $this->api->shouldReceive('publish')->once()->andThrow(new \RuntimeException('private'));
        $this->artisan('channels:sync-listings amazon-uk')->doesntExpectOutputToContain('private')->assertFailed();
        $this->sync();
        $this->decision('adopt', 1);
        $this->offers = [$this->offer()];
        $this->sync();
        $this->decision('retry', 1);
        $this->decision('adopt');
        $this->sync();
        $this->assertSame('synced', ChannelListing::sole()->sync_state);
        $this->offers[0]['quantity'] = 2;
        $this->sync();
        $this->assertStringContainsString('stock reduction', ChannelListing::sole()->sync_issue);
    }

    public function test_admin_requires_explicit_confirmation_and_a_current_review_for_each_action(): void
    {
        $this->setupSeller();
        $path = '/api/admin/sales-channels/amazon-uk';
        $payload = $this->getJson($path)->assertOk()->json('items.0.decision') + ['sku' => $this->item->sku];
        $this->assertSame('withdraw', $payload['action']);
        $this->postJson($path.'/listing', $payload)->assertUnprocessable();
        $payload['confirmed'] = true;
        $this->postJson($path.'/listing', array_replace($payload, ['action' => 'release']))->assertUnprocessable();
        $this->postJson($path.'/listing', $payload)->assertOk();
        $this->postJson($path.'/listing', $payload)->assertUnprocessable();
        $this->assertDatabaseHas('channel_events', ['action' => 'withdraw', 'admin_id' => auth()->id()]);
    }

    public function test_duplicate_snapshot_rolls_back_and_a_new_matching_offer_stops_publication(): void
    {
        $this->setupSeller();
        $this->api->shouldNotReceive('publish');
        $this->offers = [$this->offer()];
        $this->sync();
        $this->assertStringContainsString('duplicate', ChannelListing::sole()->sync_issue);
        $this->offers = [['listing_id' => 'broken']];
        $this->artisan('channels:sync-listings amazon-uk')->assertFailed();
        $this->assertDatabaseHas('channel_candidate_offers', ['listing_id' => 'L1']);
        $this->travel(16)->minutes();
        $this->assertNull(ChannelApproval::snapshotTime(self::CHANNEL));
    }
}
