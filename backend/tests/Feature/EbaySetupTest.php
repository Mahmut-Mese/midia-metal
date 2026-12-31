<?php

namespace Tests\Feature;

use App\Channels\EbayOAuth;
use Dotenv\Dotenv;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class EbaySetupTest extends TestCase
{
    private const TOKEN_URL = 'https://api.sandbox.ebay.com/identity/v1/oauth2/token';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->directory = sys_get_temp_dir().'/ebay-test-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        $this->app->useEnvironmentPath($this->directory);
        $this->app['env'] = 'local';
        config([
            'marketplaces.ebay_environment' => 'sandbox',
            'marketplaces.ebay_runame' => 'sandbox-redirect',
            'marketplaces.ebay-uk' => ['client_id' => 'app', 'client_secret' => 'private-cert'],
        ]);
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        foreach (glob($this->directory.'/.env.ebay-*-token.local') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        parent::tearDown();
    }

    public function test_app_check_needs_no_seller_grant_and_does_not_print_tokens(): void
    {
        config(['marketplaces.ebay_runame' => null]);
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'private-access'])]);
        $this->artisan('ebay:connect --check-app')->expectsOutputToContain('Application credentials accepted')
            ->doesntExpectOutputToContain('private-')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::TOKEN_URL
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('app:private-cert'))
            && $request['grant_type'] === 'client_credentials' && $request['scope'] === EbayOAuth::SCOPE);
        $this->assertSame([], glob($this->directory.'/.env*'));
    }

    #[TestWith(['local', 'production'])]
    #[TestWith(['qa', 'production'])]
    #[TestWith(['production', 'sandbox'])]
    #[TestWith(['production', 'invalid'])]
    #[TestWith(['testing', 'sandbox'])]
    public function test_mismatched_or_unknown_environments_never_send_credentials(string $app, string $target): void
    {
        $this->app['env'] = $app;
        config(['marketplaces.ebay_environment' => $target]);
        $this->artisan('ebay:connect --check-app')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_consent_uses_environment_specific_hosts_and_explicit_write_permissions(): void
    {
        $url = EbayOAuth::consentUrl('nonce', false, false);
        $this->assertStringStartsWith('https://auth.sandbox.ebay.com/oauth2/authorize?', $url);
        $this->assertStringNotContainsString('private-', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('nonce', $params['state']);
        $this->assertSame('app', $params['client_id']);
        $this->assertSame('sandbox-redirect', $params['redirect_uri']);
        $this->assertSame(EbayOAuth::SCOPE.' '.EbayOAuth::ACCOUNT_SCOPES.' '.EbayOAuth::SCOPE.'/sell.inventory.readonly '
            .EbayOAuth::SCOPE.'/sell.fulfillment.readonly', $params['scope']);
        $this->artisan('ebay:connect --dispatch')->assertFailed();

        $this->app['env'] = 'production';
        config(['marketplaces.ebay_environment' => 'production', 'marketplaces.ebay_runame' => 'production-redirect']);
        $url = EbayOAuth::consentUrl('nonce', true, true);
        $this->assertStringStartsWith('https://auth.ebay.com/oauth2/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('production-redirect', $params['redirect_uri']);
        $this->assertStringEndsWith('/sell.inventory '.EbayOAuth::SCOPE.'/sell.fulfillment', $params['scope']);
        Http::assertNothingSent();
    }

    public function test_consent_writes_one_private_dotenv_line_without_overwriting_existing_tokens(): void
    {
        Str::createRandomStringsUsing(fn () => 'teststate');
        $refresh = 'v^1.1#private-refresh+123=';
        $file = $this->directory.'/.env.ebay-sandbox-token.local';
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'private-access', 'refresh_token' => $refresh])]);
        $this->artisan('ebay:connect --publish')
            ->expectsQuestion('Paste the full HTTPS address after consent', 'https://example.test/ok?code=private-code%2B%23%3D&state=teststate')
            ->doesntExpectOutputToContain('private-')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request['grant_type'] === 'authorization_code'
            && $request['redirect_uri'] === 'sandbox-redirect' && $request['code'] === 'private-code+#=');
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(['EBAY_UK_REFRESH_TOKEN' => $refresh], Dotenv::parse(file_get_contents($file)));
        $this->artisan('ebay:connect')->expectsOutputToContain('previous private token')->assertFailed();
        Http::assertSentCount(1);
    }

    public function test_wrong_state_and_provider_errors_leave_no_token_or_raw_output(): void
    {
        Str::createRandomStringsUsing(fn () => 'teststate');
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'private-data'], 401)]);
        foreach (['wrong', 'teststate'] as $state) {
            $this->artisan('ebay:connect')
                ->expectsQuestion('Paste the full HTTPS address after consent', "https://example.test/?code=private-code&state=$state")
                ->doesntExpectOutputToContain('private-')->assertFailed();
        }
        Http::assertSentCount(1);
        $this->assertSame([], glob($this->directory.'/.env*'));
    }
}
