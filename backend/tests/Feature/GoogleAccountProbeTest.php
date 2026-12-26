<?php

namespace Tests\Feature;

use App\Channels\GoogleAccountProbe;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoogleAccountProbeTest extends TestCase
{
    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const MERCHANT = 'https://merchantapi.googleapis.com/accounts/v1/accounts/12345';

    private const ADS = 'https://googleads.googleapis.com/v26/customers/1234567890/googleAds:search';

    private const OAUTH = ['client_id' => 'client', 'client_secret' => 'private', 'refresh_token' => 'refresh'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_merchant_center_checks_the_requested_account_without_listing_products(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'access']),
            self::MERCHANT.'?*' => Http::sequence()
                ->push(['name' => 'accounts/12345', 'accountId' => '12345'])
                ->push(['name' => 'accounts/12345', 'accountId' => '54321'])
                ->push(['name' => 'accounts/54321', 'accountId' => '12345']),
        ]);
        $probe = new GoogleAccountProbe;
        $config = ['account_id' => '12345'] + self::OAUTH;
        $this->assertTrue($probe->check('google-shopping', $config));
        $this->assertFalse($probe->check('google-shopping', $config));
        $this->assertFalse($probe->check('google-shopping', $config));
        Http::assertSentCount(6);
        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN && $request->isForm()
            && $request->data() === ['grant_type' => 'refresh_token'] + self::OAUTH
            && ! $request->hasHeader('developer-token'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_starts_with($request->url(), self::MERCHANT.'?')
            && $request->hasHeader('Authorization', 'Bearer access') && ! $request->hasHeader('developer-token'));
    }

    public function test_ads_checks_only_customer_identity_with_optional_manager_access(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'access']),
            self::ADS => Http::sequence()
                ->push(['results' => [['customer' => ['id' => '1234567890']]]])
                ->push(['results' => [['customer' => ['id' => '9876543210']]]])
                ->push(['error' => ['message' => 'private response']], 403),
        ]);
        $probe = new GoogleAccountProbe;
        $config = ['customer_id' => '1234567890', 'developer_token' => 'developer'] + self::OAUTH;
        $this->assertTrue($probe->check('google-ads', $config + ['login_customer_id' => '9988776655']));
        $this->assertFalse($probe->check('google-ads', $config));
        $this->assertFalse($probe->check('google-ads', $config));
        Http::assertSentCount(6);
        Http::assertSent(fn (Request $request) => $request->url() === self::ADS && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer access') && $request->hasHeader('developer-token', 'developer')
            && $request->hasHeader('login-customer-id', '9988776655')
            && $request->data() === ['query' => 'SELECT customer.id FROM customer LIMIT 1']);
        Http::assertSent(fn (Request $request) => $request->url() === self::ADS && ! $request->hasHeader('login-customer-id'));
    }

    public function test_malformed_settings_and_missing_credentials_do_not_make_requests(): void
    {
        $probe = new GoogleAccountProbe;
        $this->assertFalse($probe->check('google-shopping', ['account_id' => '12345']));
        $this->assertFalse($probe->check('google-shopping', ['account_id' => '12345/other'] + self::OAUTH));
        $this->assertFalse($probe->check('google-shopping', ['account_id' => '12345', 'credentials_file' => 'https://invalid.test/key'] + self::OAUTH));
        $this->assertFalse($probe->check('google-ads', ['customer_id' => '1234567890'] + self::OAUTH));
        $this->assertFalse($probe->check('google-ads', ['customer_id' => '1234567890', 'developer_token' => 'dev',
            'login_customer_id' => '999-888-7777'] + self::OAUTH));
        Http::assertNothingSent();
    }

    public function test_token_errors_stop_the_check_and_do_not_follow_redirects(): void
    {
        Http::fake([self::TOKEN => Http::sequence()
            ->push(['access_token' => 'do-not-use'], 302, ['Location' => 'https://invalid.test'])
            ->push(['error' => 'sensitive provider message'], 400)
            ->push(['access_token' => ''])]);
        $probe = new GoogleAccountProbe;
        foreach (range(1, 3) as $attempt) {
            $this->assertFalse($probe->check('google-shopping', ['account_id' => '12345'] + self::OAUTH));
        }
        Http::assertSentCount(3);
    }

    public function test_private_merchant_service_account_assertion_is_signed_and_uses_only_google_endpoints(): void
    {
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'access']),
            self::MERCHANT.'?*' => Http::response(['name' => 'accounts/12345', 'accountId' => '12345']),
        ]);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $credentials = ['type' => 'service_account', 'private_key' => $pem, 'client_email' => 'merchant@example.test'];
        $file = tempnam(sys_get_temp_dir(), 'probe-');
        try {
            $probe = new GoogleAccountProbe;
            $config = ['account_id' => '12345', 'credentials_file' => $file];
            file_put_contents($file, json_encode($credentials + ['token_uri' => 'https://invalid.test']));
            $this->assertFalse($probe->check('google-shopping', $config));
            Http::assertNothingSent();

            file_put_contents($file, json_encode($credentials));
            $this->assertTrue($probe->check('google-shopping', $config));
            Http::assertSentCount(2);
            $request = Http::recorded()->first()[0];
            $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $request['grant_type']);
            $this->assertStringNotContainsString('PRIVATE KEY', $request->body());
            [$header, $payload, $signature] = explode('.', $request['assertion']);
            $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
            $this->assertSame('merchant@example.test', $claims['iss']);
            $this->assertSame(self::TOKEN, $claims['aud']);
            $this->assertSame('https://www.googleapis.com/auth/content', $claims['scope']);
            $this->assertSame(300, $claims['exp'] - $claims['iat']);
            $this->assertSame(1, openssl_verify("$header.$payload", base64_decode(strtr($signature, '-_', '+/')),
                openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256));
        } finally {
            unlink($file);
        }
    }
}
