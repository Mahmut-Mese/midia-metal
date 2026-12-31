<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AmazonSandboxTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/admin/sales-channels/amazon-uk';

    private const RUN = self::PATH.'/sandbox';

    private const LWA = 'https://api.amazon.com/auth/o2/token';

    private const EU = 'https://sandbox.sellingpartnerapi-eu.amazon.com';

    private const CREDENTIALS = ['client_id' => 'private-id', 'client_secret' => 'private-secret', 'refresh_token' => 'private-refresh'];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->directory = sys_get_temp_dir().'/amazon-test-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        $this->app->useStoragePath($this->directory);
        $this->app['env'] = 'qa';
        url()->forceScheme('https');
        config([
            'app.url' => 'https://test.midiametal.com', 'app.debug' => false,
            'marketplaces.amazon-uk' => ['enabled' => false], 'order_sync.amazon-uk' => false,
            'marketplaces.catalogue.amazon-uk' => ['read' => false, 'write' => false],
        ]);
        $file = storage_path('amazon-sandbox.enc');
        file_put_contents($file, Crypt::encryptString(json_encode(self::CREDENTIALS)));
        chmod($file, 0600);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_only_super_admins_can_run_the_fixed_check_and_browser_input_is_rejected(): void
    {
        Http::fake();
        $this->postJson(self::RUN)->assertUnauthorized();
        $this->actingAs(AdminUser::factory()->create(['job_role' => AdminUser::ADMIN]), 'sanctum');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('amazon_sandbox', null);
        $this->postJson(self::RUN)->assertForbidden();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson(self::RUN, ['endpoint' => 'https://example.org'] + self::CREDENTIALS)->assertUnprocessable();
        Http::assertNothingSent();
    }

    #[TestWith(['production', []])]
    #[TestWith(['qa', ['app.url' => 'https://midiametal.com']])]
    #[TestWith(['qa', ['app.debug' => true]])]
    #[TestWith(['qa', ['marketplaces.amazon-uk.enabled' => true]])]
    #[TestWith(['qa', ['marketplaces.catalogue.amazon-uk.read' => true]])]
    #[TestWith(['qa', ['marketplaces.catalogue.amazon-uk.write' => true]])]
    #[TestWith(['qa', ['order_sync.amazon-uk' => true]])]
    public function test_unsafe_settings_block_all_requests(string $environment, array $settings): void
    {
        Http::fake();
        $this->app['env'] = $environment;
        config($settings);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson(self::RUN)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_missing_and_corrupt_credentials_fail_closed(): void
    {
        Http::fake();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $file = storage_path('amazon-sandbox.enc');
        file_put_contents($file, 'private-broken');
        $this->postJson(self::RUN)->assertOk()->assertJsonPath('amazon_sandbox.configured', false)->assertDontSee('private-');
        unlink($file);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('amazon_sandbox.configured', false);
        Http::assertNothingSent();
    }

    public function test_manual_checks_replace_only_the_sanitised_preview(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        Http::fake([
            self::LWA => Http::response(['access_token' => 'private-access']),
            self::EU.'/sellers/v1/marketplaceParticipations' => Http::response(['payload' => [[
                'marketplace' => ['id' => 'ATVPDKIKX0DER'],
                'participation' => ['isParticipating' => true, 'hasSuspendedListings' => false],
            ]]]),
            self::EU.'/listings/2021-08-01/items/AXXXXXXXXXXXX/GM-ZDPI-9B4E?*' => Http::sequence()->push([
                'sku' => 'GM-ZDPI-9B4E', 'attributes' => ['private-extra'],
                'summaries' => [['marketplaceId' => 'ATVPDKIKX0DER', 'asin' => 'B071VG5N9D', 'itemName' => 'Sample luggage']],
                'offers' => [['marketplaceId' => 'ATVPDKIKX0DER', 'offerType' => 'B2C', 'price' => ['amount' => '100.00', 'currencyCode' => 'USD']]],
                'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'DEFAULT', 'quantity' => 100]],
            ])->push(['errors' => ['private-error']], 403),
            self::EU.'/orders/2026-01-01/orders?*' => Http::response(['orders' => [[
                'orderId' => '202-7654321-1098765', 'createdTime' => '2024-12-24T14:20:00Z',
                'salesChannel' => ['marketplaceId' => 'A1F83G8C2ARO7P'], 'fulfillment' => ['fulfillmentStatus' => 'SHIPPED'],
                'orderItems' => [['quantityOrdered' => 1]], 'proceeds' => ['grandTotal' => ['amount' => '34.99', 'currencyCode' => 'GBP']],
                'buyer' => ['buyerEmail' => 'private-email'], 'recipient' => ['deliveryAddress' => ['name' => 'private-name']],
            ]]]),
        ]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('amazon_sandbox.configured', true)
            ->assertJsonPath('amazon_sandbox.checked_at', null)->assertDontSee('private-');
        Http::assertNothingSent();
        $result = $this->postJson(self::RUN)->assertOk()->assertDontSee('private-')
            ->assertJsonPath('amazon_sandbox.connection', true)->assertJsonPath('amazon_sandbox.errors', [])
            ->assertJsonPath('amazon_sandbox.listing.price_minor', 10000)->assertJsonPath('amazon_sandbox.listing.currency', 'USD')
            ->assertJsonPath('amazon_sandbox.listing.quantity', 100)->assertJsonPath('amazon_sandbox.orders.0.total_minor', 3499)
            ->assertJsonPath('amazon_sandbox.orders.0.currency', 'GBP')->assertJsonPath('amazon_sandbox.orders.0.units', 1);
        $this->assertTrue($result->headers->hasCacheControlDirective('no-store'));
        Http::assertSent(fn ($r) => $r->url() === self::LWA && $r->method() === 'POST' && $r->data() == ['grant_type' => 'refresh_token'] + self::CREDENTIALS);
        Http::assertSent(fn ($r) => $r->url() === self::EU.'/listings/2021-08-01/items/AXXXXXXXXXXXX/GM-ZDPI-9B4E?'.http_build_query([
            'marketplaceIds' => 'A1F83G8C2ARO7P', 'includedData' => 'summaries,offers,fulfillmentAvailability',
        ]));
        Http::assertSent(fn ($r) => $r->url() === self::EU.'/orders/2026-01-01/orders?'.http_build_query([
            'createdAfter' => '2024-12-23T00:00:00Z', 'marketplaceIds' => 'A1F83G8C2ARO7P',
            'includedData' => 'BUYER,RECIPIENT,PROCEEDS,EXPENSE,PROMOTION,CANCELLATION,FULFILLMENT,PACKAGES',
            'paginationToken' => '9ZhB4RmVyc2lvbiAxLjAgb2YgdGhl',
        ]));
        Http::assertNotSent(fn ($r) => $r->url() !== self::LWA && ($r->method() !== 'GET' || ! $r->hasHeader('x-amz-access-token', 'private-access')));
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('connected', false)
            ->assertJsonPath('amazon_sandbox', $result->json('amazon_sandbox'));
        Http::assertSentCount(4);

        $this->postJson(self::RUN)->assertOk()->assertJsonPath('amazon_sandbox.errors', ['listing'])->assertDontSee('private-');
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('amazon_sandbox.listing', null)
            ->assertJsonCount(1, 'amazon_sandbox.orders')->assertJsonPath('connected', false)->assertDontSee('private-');
        Http::assertSentCount(8);
        foreach (['orders', 'marketplace_dispatches', 'channel_listings', 'channel_candidate_offers'] as $table) {
            $this->assertDatabaseEmpty($table);
        }
    }

    public function test_authentication_error_never_exposes_the_response_or_continues(): void
    {
        Http::fake([self::LWA => Http::response(['error' => 'private-error'], 401)]);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson(self::RUN)->assertOk()->assertJsonPath('amazon_sandbox.connection', false)
            ->assertJsonPath('amazon_sandbox.errors', ['connection'])->assertDontSee('private-');
        Http::assertSentCount(1);
    }
}
