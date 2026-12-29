<?php

namespace Tests\Feature;

use App\Channels\ChannelConnections;
use App\Channels\GoogleAds;
use App\Channels\GoogleMerchant;
use App\Channels\GoogleSync;
use App\Models\AdminUser;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GoogleSyncTest extends TestCase
{
    use RefreshDatabase;

    private const FEED = 'https://api.example.test/api/google/merchant.xml';

    private const PASSWORD = 'sample-only-feed-password-for-tests';

    private const ADS = 'https://googleads.googleapis.com/v26/customers/1234567890';

    private const ACTION = 'customers/1234567890/conversionActions/765';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $oauth = ['client_id' => 'test', 'client_secret' => 'private', 'refresh_token' => 'refresh'];
        config([
            'app.frontend_url' => 'https://example.test',
            'marketplaces.checks_enabled' => true,
            'marketplaces.google-shopping' => ['account_id' => '12345'] + $oauth,
            'marketplaces.google-ads' => ['customer_id' => '1234567890', 'developer_token' => 'test'] + $oauth,
            'google_channels' => [
                'merchant_enabled' => true, 'feed_password' => self::PASSWORD,
                'reports_enabled' => false, 'campaigns_enabled' => false,
                'conversions_enabled' => false, 'conversion_action_id' => '765',
            ],
        ]);
    }

    private function verify(array $fakes = [], ?object $search = null): void
    {
        $this->app['env'] = 'production';
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'private']),
            'https://merchantapi.googleapis.com/accounts/*' => Http::response(['name' => 'accounts/12345', 'accountId' => '12345']),
            self::ADS.'/googleAds:search' => $search ?? Http::response(['results' => [['customer' => ['id' => '1234567890']]]]),
        ] + $fakes);
        foreach (['google-shopping', 'google-ads'] as $channel) {
            $this->assertSame('verified', app(ChannelConnections::class)->check($channel)['status']);
        }
    }

    private function product(): array
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $product = $this->postJson('/api/admin/products', [
            'name' => 'A & B filter', 'product_code' => 'BF', 'description' => 'Washable filter.',
            'image' => '/uploads/filter.jpg', 'price' => '£16.00', 'active' => true, 'track_stock' => true,
            'variants' => [['option' => 'Size', 'value' => '495 mm', 'stock' => 5, 'safety_stock' => 1,
                'shipping_weight_kg' => 2, 'shipping_length_cm' => 50, 'shipping_width_cm' => 50, 'shipping_height_cm' => 5]],
        ])->assertCreated()->json();
        $item = $product['variants'][0]['item_id'];
        $product['preparation_changes'] = [['item_id' => $item, 'brand' => 'Example', 'gtin' => '036000291452']];
        foreach (['google-shopping', 'google-ads'] as $channel) {
            $product['channel_changes'][] = ['item_id' => $item, 'channel' => $channel, 'selected' => true];
        }
        $this->putJson('/api/admin/products/'.$product['id'], $product)->assertOk();

        return [$item, $product['variants'][0]['sku']];
    }

    public function test_qa_and_unverified_accounts_cannot_fetch_or_sync(): void
    {
        config(['google_channels.reports_enabled' => true, 'google_channels.conversions_enabled' => true]);
        $this->app['env'] = 'qa';
        $this->withBasicAuth('merchant', self::PASSWORD)->get(self::FEED)->assertNotFound();
        app(GoogleSync::class)->run();
        $this->app['env'] = 'production';
        $this->get(self::FEED)->assertStatus(503);
        app(GoogleSync::class)->run();
        Http::assertNothingSent();
    }

    public function test_feed_requires_approval_and_tracks_price_stock_variant_and_destinations(): void
    {
        [$item, $sku] = $this->product();
        $this->verify();
        $this->get(self::FEED)->assertUnauthorized();
        $this->withBasicAuth('merchant', self::PASSWORD)->get(self::FEED)->assertOk()->assertDontSee('<item>', false);
        $this->artisan("channels:listing approve google-shopping $sku --confirm")->assertSuccessful();
        $this->get(self::FEED)->assertOk()->assertSee('<g:excluded_destination>Shopping_ads', false)
            ->assertSee('utm_campaign=free_listings')->assertDontSee('ads_redirect')->assertSee('A & B filter 495 mm')
            ->assertSee('option.Size=495%20mm')->assertSee('16.00 GBP')->assertSee('036000291452')
            ->assertSee('https://example.test/storage/uploads/filter.jpg')->assertDontSee('private');
        $this->artisan("channels:listing approve google-ads $sku --confirm")->assertSuccessful();
        DB::table('catalog_items')->where('id', $item)->update(['on_hand' => 1]);
        $variants = json_decode(DB::table('products')->value('variants'), true);
        $variants[0]['price'] = '£18.50';
        DB::table('products')->update(['variants' => json_encode($variants)]);
        $xml = $this->get(self::FEED)->assertOk()->assertSee('18.50 GBP')->assertSee('out_of_stock')
            ->assertSee('utm_campaign=shopping')->assertSee('ads_redirect')->getContent();
        $this->assertCount(1, simplexml_load_string($xml)->channel->item);
        $this->artisan("channels:listing withdraw google-shopping $sku --confirm")->assertSuccessful();
        $this->get(self::FEED)->assertOk()->assertSee('<g:excluded_destination>Free_listings', false);
        DB::table('channel_listings')->update(['approved_account' => 'old']);
        $this->get(self::FEED)->assertOk()->assertDontSee('<item>', false);
        Http::assertSentCount(4);
    }

    public function test_merchant_status_checks_are_specific_to_country_destination_and_approval(): void
    {
        [$item, $sku] = $this->product();
        $offer = 'midia-'.str_replace('-', '', $item);
        $this->verify(["https://merchantapi.googleapis.com/products/v1/accounts/12345/products/en~GB~$offer" => Http::response([
            'offerId' => $offer, 'productStatus' => [
                'destinationStatuses' => [
                    ['reportingContext' => 'FREE_LISTINGS', 'approvedCountries' => ['GB']],
                    ['reportingContext' => 'SHOPPING_ADS', 'approvedCountries' => ['US'], 'disapprovedCountries' => ['GB']],
                ],
                'itemLevelIssues' => [['reportingContext' => 'SHOPPING_ADS', 'code' => 'missing_mpn', 'description' => 'private']],
            ],
        ])]);
        foreach (['google-shopping', 'google-ads'] as $channel) {
            $this->artisan("channels:listing approve $channel $sku --confirm")->assertSuccessful();
        }
        $service = app(GoogleMerchant::class);
        $service->diagnostics();
        $this->assertSame(1, $service->liveCount('google-shopping'));
        $this->assertSame(0, $service->liveCount('google-ads'));
        $this->assertSame(['status' => 'Disapproved', 'issues' => ['Merchant Center: missing_mpn'], 'live' => false],
            $service->statuses('google-ads', [$item])[$item]);
        $this->travel(25)->hours();
        $this->assertSame(0, $service->liveCount('google-shopping'));
        Http::assertSentCount(6);
    }

    public function test_cost_sync_paginates_and_missing_or_stale_dates_never_show_zero(): void
    {
        config(['google_channels.reports_enabled' => true]);
        $day = now('Europe/London')->toDateString();
        $filters = ['from' => $day, 'through' => $day];
        $this->verify([], Http::sequence()
            ->push(['results' => [['customer' => ['id' => '1234567890']]]])
            ->push(['results' => [['customer' => ['id' => '1234567890', 'currencyCode' => 'GBP', 'timeZone' => 'Europe/London']]]])
            ->push(['results' => [['segments' => ['date' => $day], 'metrics' => ['costMicros' => '1000000']]], 'nextPageToken' => 'two'])
            ->push(['results' => [['segments' => ['date' => $day], 'metrics' => ['costMicros' => '1500000']]]]));
        $ads = app(GoogleAds::class);
        $this->assertNull($ads->summary($filters, 1000)['spend_pence']);
        $ads->reports();
        $ads->reports();
        $this->assertSame(['spend_pence' => 250, 'roas' => 4.0], $ads->summary($filters, 1000));
        Http::assertSent(fn (Request $r) => ($r['pageToken'] ?? null) === 'two' && str_contains($r['query'], "'SHOPPING'"));
        $this->travel(25)->hours();
        $this->assertNull($ads->summary($filters, 1000)['spend_pence']);
    }

    public function test_only_consented_paid_orders_upload_with_stable_ids_retries_and_expiry(): void
    {
        $this->verify([self::ADS.':uploadClickConversions' => Http::sequence()
            ->push(['partialFailureError' => ['message' => 'private']])
            ->push(['results' => [['gclid' => 'click_A', 'conversionAction' => self::ACTION]]])]);
        $paid = Order::factory()->paid()->create(['order_attribution' => 'google_ads_shopping', 'total' => 20]);
        $unpaid = Order::factory()->create(['order_attribution' => 'google_ads_shopping']);
        $old = Order::factory()->paid()->create(['order_attribution' => 'google_ads_shopping']);
        foreach ([$paid, $unpaid, $old] as $order) {
            DB::table('google_clicks')->insert(['order_id' => $order->id, 'gclid' => Crypt::encryptString('click_A'),
                'created_at' => $order === $old ? now()->subDays(90) : now()]);
        }
        app(GoogleSync::class)->run();
        Http::assertSentCount(4);
        config(['google_channels.conversions_enabled' => true]);
        app(GoogleSync::class)->run();
        app(GoogleSync::class)->run();
        Http::assertSentCount(6);
        $this->assertDatabaseHas('google_conversion_uploads', ['order_id' => $paid->id, 'accepted_at' => null]);
        $this->travel(7)->hours();
        app(GoogleSync::class)->run();
        app(GoogleSync::class)->run();
        Http::assertSentCount(8);
        $this->assertDatabaseCount('google_conversion_uploads', 1);
        $this->assertDatabaseCount('google_clicks', 1);
        $this->assertDatabaseHas('google_clicks', ['order_id' => $unpaid->id]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':uploadClickConversions')
            && $r['conversions'][0]['orderId'] === $paid->order_number && $r['conversions'][0]['conversionValue'] == 20
            && ! str_contains($r->body(), $paid->customer_email));
    }

    public function test_campaign_enable_requires_opt_in_and_explicit_confirmation(): void
    {
        $name = 'customers/1234567890/campaigns/55';
        $this->verify([self::ADS.'/campaigns:mutate' => Http::response(['results' => [['resourceName' => $name]]])],
            Http::sequence()->push(['results' => [['customer' => ['id' => '1234567890']]]])
                ->push(['results' => [['campaign' => ['resourceName' => $name, 'advertisingChannelType' => 'SHOPPING', 'status' => 'PAUSED']]]]));
        $command = 'channels:google-campaign 55 enable --confirm=1234567890/55';
        $this->artisan($command)->assertExitCode(2);
        $this->artisan($command.' --allow-spend')->assertFailed();
        Http::assertSentCount(4);
        config(['google_channels.campaigns_enabled' => true]);
        $this->artisan($command.' --allow-spend')->assertSuccessful();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/campaigns:mutate')
            && $r['operations'] === [['update' => ['resourceName' => $name, 'status' => 'ENABLED'], 'updateMask' => 'status']]);
    }
}
