<?php

namespace Tests\Feature;

use App\Channels\SellerAccountProbe;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SellerAccountProbeTest extends TestCase
{
    private const SETTINGS = ['seller' => 'A123ABC', 'client_id' => 'test-app', 'client_secret' => 'test-secret', 'refresh_token' => 'test-refresh'];

    private const UK = 'A1F83G8C2ARO7P';

    private const MARKETS = ['payload' => [[
        'marketplace' => ['id' => self::UK],
        'participation' => ['isParticipating' => true, 'hasSuspendedListings' => false],
    ]]];

    private const PROFILE = ['userId' => 'A123ABC', 'username' => 'seller-uk', 'registrationMarketplaceId' => 'EBAY_GB'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'production';
        config(['marketplaces.ebay_environment' => 'production']);
        Http::preventStrayRequests();
    }

    public function test_amazon_confirms_access_to_the_configured_uk_merchants_listings(): void
    {
        Http::fakeSequence()->push(['access_token' => 'test-token'])->push(self::MARKETS)
            ->push(['numberOfResults' => 7, 'items' => [['sku' => 'A', 'summaries' => [['marketplaceId' => self::UK]]]]]);

        $this->assertTrue(app(SellerAccountProbe::class)->check('amazon-uk', self::SETTINGS));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.amazon.com/auth/o2/token'
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'test-refresh'
            && $request['client_id'] === 'test-app' && $request['client_secret'] === 'test-secret');
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://sellingpartnerapi-eu.amazon.com/sellers/v1/marketplaceParticipations'
            && $request->hasHeader('x-amz-access-token', 'test-token'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://sellingpartnerapi-eu.amazon.com/listings/2021-08-01/items/A123ABC?marketplaceIds='.self::UK.'&pageSize=1&includedData=summaries'
            && $request->hasHeader('x-amz-access-token', 'test-token'));
    }

    public function test_ebay_requests_read_only_scopes_and_verifies_identity_and_uk_policies(): void
    {
        Http::fakeSequence()->push(['access_token' => 'test-token'])->push(self::PROFILE)
            ->push(['fulfillmentPolicies' => [['marketplaceId' => 'EBAY_GB']]]);

        $this->assertTrue(app(SellerAccountProbe::class)->check('ebay-uk', self::SETTINGS));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.ebay.com/identity/v1/oauth2/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-app:test-secret'))
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'test-refresh'
            && $request['scope'] === 'https://api.ebay.com/oauth/api_scope/commerce.identity.readonly https://api.ebay.com/oauth/api_scope/sell.account.readonly');
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://apiz.ebay.com/commerce/identity/v1/user'
            && $request->hasHeader('Authorization', 'Bearer test-token'));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.ebay.com/sell/account/v1/fulfillment_policy?marketplace_id=EBAY_GB'
            && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_verified_uk_accounts_can_be_empty_and_existing_ebay_username_can_match(): void
    {
        Http::fakeSequence()
            ->push(['access_token' => 'test-token'])->push(self::MARKETS)->push(['numberOfResults' => 0, 'items' => []])
            ->push(['access_token' => 'test-token'])->push(self::PROFILE)->push(['fulfillmentPolicies' => []]);
        $probe = app(SellerAccountProbe::class);
        $this->assertTrue($probe->check('amazon-uk', self::SETTINGS));
        $this->assertTrue($probe->check('ebay-uk', ['seller' => 'seller-uk'] + self::SETTINGS));
        Http::assertSentCount(6);
    }

    public static function rejected(): array
    {
        return [
            'not participating' => ['amazon-uk', ['payload' => [['marketplace' => ['id' => self::UK], 'participation' => ['isParticipating' => false]]]]],
            'wrong marketplace' => ['amazon-uk', ['payload' => [['marketplace' => ['id' => 'OTHER'], 'participation' => ['isParticipating' => true]]]]],
            'no seller grant' => ['amazon-uk', self::MARKETS, ['errors' => [['message' => 'Private seller details']]], 403],
            'missing result' => ['amazon-uk', self::MARKETS, []],
            'wrong Amazon listing' => ['amazon-uk', self::MARKETS, ['numberOfResults' => 1, 'items' => [['summaries' => [['marketplaceId' => 'OTHER']]]]]],
            'wrong seller' => ['ebay-uk', ['userId' => 'another-seller'] + self::PROFILE],
            'seller on hold' => ['ebay-uk', ['status' => 'ACCOUNTONHOLD'] + self::PROFILE],
            'wrong eBay policy' => ['ebay-uk', self::PROFILE, ['fulfillmentPolicies' => [['marketplaceId' => 'EBAY_US']]]],
            'missing policy response' => ['ebay-uk', self::PROFILE, []],
            'no UK registration or policies' => ['ebay-uk', ['registrationMarketplaceId' => 'EBAY_US'] + self::PROFILE, ['fulfillmentPolicies' => []]],
        ];
    }

    #[DataProvider('rejected')]
    public function test_a_valid_access_token_alone_is_insufficient(string $channel, array $account, ?array $result = null, int $status = 200): void
    {
        $responses = Http::fakeSequence()->push(['access_token' => 'test-token'])->push($account);
        if ($result !== null) {
            $responses->push($result, $status);
        }
        $this->assertFalse(app(SellerAccountProbe::class)->check($channel, self::SETTINGS));
        Http::assertSentCount($result === null ? 2 : 3);
    }

    public function test_invalid_configuration_never_contacts_a_provider(): void
    {
        Http::fake();
        $probe = app(SellerAccountProbe::class);
        $this->assertFalse($probe->check('amazon-uk', ['seller' => '../secret'] + self::SETTINGS));
        $this->assertFalse($probe->check('ebay-uk', ['client_secret' => ''] + self::SETTINGS));
        $this->assertFalse($probe->check('unsupported', self::SETTINGS));
        Http::assertNothingSent();
    }

    public function test_authentication_failures_do_not_leak_or_retry(): void
    {
        Http::fakeSequence()->push(['error_description' => 'Private credentials'], 401)
            ->push([], 302, ['Location' => 'https://example.invalid/']);
        $probe = app(SellerAccountProbe::class);
        $this->assertFalse($probe->check('amazon-uk', self::SETTINGS));
        $this->assertFalse($probe->check('ebay-uk', self::SETTINGS));
        Http::assertSentCount(2);
    }
}
