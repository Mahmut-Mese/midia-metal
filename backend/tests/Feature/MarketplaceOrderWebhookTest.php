<?php

namespace Tests\Feature;

use App\Channels\MarketplaceClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketplaceOrderWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const AMAZON = '/api/webhooks/orders/amazon-uk';

    private const EBAY = '/api/webhooks/orders/ebay-uk';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->app['env'] = 'qa';
        config(['app.url' => 'https://shop.example', 'marketplaces.ebay_environment' => 'sandbox',
            'marketplaces.ebay-uk.seller' => 'SELLER', 'marketplaces.amazon-uk.seller' => 'SELLER',
            'order_sync.amazon-uk' => true, 'order_sync.ebay-uk' => true]);
    }

    public function test_disabled_or_wrong_environment_receivers_do_nothing(): void
    {
        $this->postJson(self::EBAY, [])->assertNotFound();
        $this->getJson(self::EBAY.'?challenge_code=aa')->assertNotFound();
        config(['order_sync.amazon_event_secret' => str_repeat('x', 32)]);
        $this->postJson(self::AMAZON, [])->assertNotFound();
        $this->assertDatabaseEmpty('stock_sync_events');
        Http::assertNothingSent();
    }

    public function test_signed_amazon_event_is_account_scoped_fresh_and_replay_safe(): void
    {
        $this->app['env'] = 'production';
        config(['order_sync.amazon_event_secret' => $secret = str_repeat('x', 32)]);
        $data = ['notification' => 'one', 'order' => '123-1234567-1234567', 'market' => MarketplaceClient::UK, 'seller' => 'SELLER'];
        $headers = static function ($data, int $age = 0) use ($secret) {
            $stamp = (string) (now()->timestamp - $age);

            return ['X-Midia-Timestamp' => $stamp, 'X-Midia-Signature' => hash_hmac('sha256', $stamp.'.'.json_encode($data), $secret)];
        };
        $other = ['seller' => 'OTHER'] + $data;
        $this->postJson(self::AMAZON, $other, $headers($data))->assertUnauthorized();
        $this->postJson(self::AMAZON, $other, $headers($other))->assertForbidden();
        $this->postJson(self::AMAZON, $data, $headers($data, 400))->assertUnauthorized();
        $this->assertDatabaseEmpty('stock_sync_events');
        $this->postJson(self::AMAZON, $data, $headers($data))->assertNoContent();
        DB::table('stock_sync_events')->update(['completed_at' => now()]);
        $this->postJson(self::AMAZON, $data, $headers($data))->assertNoContent();
        $this->assertDatabaseCount('stock_sync_events', 1);
        $this->assertNotNull(DB::table('stock_sync_events')->sole()->completed_at);
        Http::assertNothingSent();
    }

    public function test_ebay_challenge_and_signature_use_the_configured_site_and_trusted_key(): void
    {
        config(['order_sync.ebay_verification_token' => $token = str_repeat('z', 36),
            'marketplaces.ebay-uk.client_id' => 'test', 'marketplaces.ebay-uk.client_secret' => 'fake']);
        $this->getJson(self::EBAY.'?challenge_code=abc')->assertOk()->assertExactJson([
            'challengeResponse' => hash('sha256', 'abc'.$token.'https://shop.example'.self::EBAY),
        ]);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        Http::fake([
            'https://api.sandbox.ebay.com/identity/v1/oauth2/token' => Http::response(['access_token' => 'fake']),
            'https://api.sandbox.ebay.com/commerce/notification/v1/public_key/test' => Http::response([
                'key' => openssl_pkey_get_details($key)['key'], 'algorithm' => 'ECDSA', 'digest' => 'SHA256',
            ]),
        ]);
        $headers = static function ($data) use ($key) {
            openssl_sign(json_encode($data), $sig, $key, OPENSSL_ALGO_SHA256);

            return ['X-EBAY-SIGNATURE' => base64_encode(json_encode(['alg' => 'ECDSA', 'kid' => 'test',
                'digest' => 'SHA256', 'signature' => base64_encode($sig)]))];
        };
        $order = ['orderId' => '12-12345-12345'];
        $user = ['username' => 'SELLER'];
        $data = ['metadata' => ['topic' => 'ORDER_CONFIRMATION'], 'notification' => ['notificationId' => 'sale', 'data' => compact('user', 'order')]];
        $this->postJson(self::EBAY, $data, $headers([]))->assertUnauthorized();
        $this->assertDatabaseEmpty('stock_sync_events');
        $this->postJson(self::EBAY, $data, $headers($data))->assertOk();
        $data = ['metadata' => ['topic' => 'ORDER_CANCELLATION_ACTIVITY'], 'notification' => ['notificationId' => 'cancel',
            'data' => ['orderCancellation' => ['seller' => $user, 'cancellationLineItems' => [$order, $order]]]]];
        $this->postJson(self::EBAY, $data, $headers($data))->assertOk();
        $this->assertDatabaseCount('stock_sync_events', 2);
        $this->assertDatabaseHas('stock_sync_events', ['channel' => 'ebay-uk', 'reference' => $order['orderId']]);
        Http::assertSentCount(2);
    }
}
