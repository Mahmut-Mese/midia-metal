<?php

namespace Tests\Feature;

use App\Channels\ChannelConnections;
use App\Channels\ChannelDrafts;
use App\Models\AdminUser;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChannelConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/admin/sales-channels/google-shopping';

    private const MERCHANT = [
        'account_id' => '539123', 'client_id' => 'private-client',
        'client_secret' => 'private-secret', 'refresh_token' => 'private-refresh',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (ChannelDrafts::DESTINATIONS as $channel) {
            config(["marketplaces.$channel" => []]);
        }
        config(['marketplaces.checks_enabled' => true, 'marketplaces.google-shopping' => self::MERCHANT]);
    }

    public function test_no_credentials_are_accepted_from_the_browser_and_tests_cannot_use_live_access(): void
    {
        $this->postJson(self::PATH.'/check-connection')->assertUnauthorized();
        $this->actingAs(Customer::factory()->create(), 'sanctum');
        $this->postJson(self::PATH.'/check-connection')->assertForbidden();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        foreach (['local', 'qa', 'testing'] as $env) {
            $this->app['env'] = $env;
            $this->postJson(self::PATH.'/check-connection')->assertOk()->assertJsonPath('connection.status', 'disabled');
            app(ChannelConnections::class)->checkNext();
        }
        $this->app['env'] = 'production';
        config(['marketplaces.checks_enabled' => false]);
        $this->postJson(self::PATH.'/check-connection')->assertOk()->assertJsonPath('connection.status', 'disabled');
        config(['marketplaces.checks_enabled' => true, 'marketplaces.google-shopping.client_secret' => '']);
        $this->postJson(self::PATH.'/check-connection', self::MERCHANT)->assertOk()->assertExactJson([
            'view' => 'google-shopping', 'connected' => false, 'connection' => ['status' => 'missing', 'checked_at' => null],
        ]);
        Http::assertNothingSent();
    }

    public function test_only_external_channels_can_be_checked_and_requests_are_rate_limited(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson('/api/admin/sales-channels/website/check-connection')->assertNotFound();
        $this->postJson('/api/admin/sales-channels/other/check-connection')->assertNotFound();
        for ($i = 0; $i < 4; $i++) {
            $this->postJson(self::PATH.'/check-connection')->assertOk();
        }
        $this->postJson(self::PATH.'/check-connection')->assertTooManyRequests();
        Http::assertNothingSent();
    }

    public function test_only_verified_account_access_is_shown_and_credential_rotation_invalidates_it(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->app['env'] = 'production';
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'private-access']),
            'https://merchantapi.googleapis.com/accounts/v1/accounts/539123?*' => Http::sequence()
                ->push(['name' => 'accounts/539123', 'accountId' => '539123'])
                ->push(['error' => 'private-error'], 403),
        ]);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('connection.status', 'unchecked')
            ->assertJsonPath('connected', false)->assertDontSee('private-');
        Http::assertNothingSent();
        $verified = $this->postJson(self::PATH.'/check-connection')->assertOk()
            ->assertJsonPath('connection.status', 'verified')->assertJsonPath('connected', true)
            ->assertDontSee('private-')->assertDontSee('539123');
        $this->assertTrue($verified->headers->hasCacheControlDirective('no-store'));
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('connected', true)
            ->assertJsonPath('live_count', 0)->assertJsonPath('connection.checked_at', $verified->json('connection.checked_at'));
        $this->travel(25)->hours();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('connection.status', 'stale')->assertJsonPath('connected', false);
        Http::assertSentCount(2);
        $this->postJson(self::PATH.'/check-connection')->assertOk()->assertJsonPath('connection.status', 'failed')
            ->assertJsonPath('connected', false)->assertDontSee('private-');
        config(['marketplaces.google-shopping.refresh_token' => 'replacement']);
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('connection.status', 'unchecked')->assertJsonPath('connection.checked_at', null);
        $this->assertDatabaseEmpty('marketplace_dispatches');
        $this->assertDatabaseEmpty('channel_listings');
        Http::assertSentCount(4);
    }

    public function test_automatic_checks_are_bounded_and_retry_failed_accounts_after_an_hour(): void
    {
        $this->app['env'] = 'production';
        config(['marketplaces.google-ads' => [
            'developer_token' => 'private-developer', 'customer_id' => '1234567890',
        ] + self::MERCHANT]);
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'private-error'], 403)]);
        $checks = app(ChannelConnections::class);
        $checks->checkNext();
        Http::assertSentCount(1);
        $this->assertSame('failed', $checks->status('google-shopping')['status']);
        $this->assertSame('unchecked', $checks->status('google-ads')['status']);
        $checks->checkNext();
        $checks->checkNext();
        Http::assertSentCount(2);
        $this->travel(61)->minutes();
        $checks->checkNext();
        Http::assertSentCount(3);
    }

    public function test_command_reports_status_without_showing_keys_or_contacting_unconfigured_accounts(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('channels:check-accounts --status')->expectsOutputToContain('google-shopping  unchecked')
            ->expectsOutputToContain('amazon-uk  missing')->expectsOutputToContain('ebay-uk  missing')
            ->expectsOutputToContain('google-ads  missing')->doesntExpectOutputToContain('private-')->assertSuccessful();
        $this->artisan('channels:check-accounts website')->assertExitCode(2);
        $this->artisan('channels:check-accounts amazon-uk')->assertFailed();
        Http::assertNothingSent();
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'private-access']),
            'https://merchantapi.googleapis.com/accounts/v1/accounts/539123?*' => Http::response(['name' => 'accounts/539123', 'accountId' => '539123']),
        ]);
        $this->artisan('channels:check-accounts google-shopping')->expectsOutputToContain('google-shopping  verified')
            ->doesntExpectOutputToContain('private-')->assertSuccessful();
        Http::assertSentCount(2);
    }
}
