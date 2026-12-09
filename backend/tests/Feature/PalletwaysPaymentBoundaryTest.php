<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Services\StripeCheckoutContext;
use App\Services\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class PalletwaysPaymentBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private StripeGatewayFake $gateway;

    private Product $product;

    private array $payload;

    private array $quote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-04 23:59:30', 'Europe/London'));
        config([
            'services.shipping.mock' => false,
            'services.shipping.carriers.palletways.api_key' => 'test-only-key',
            'services.shipping.carriers.palletways.pricebook_enabled' => true,
            'services.shipping.carriers.palletways.fuel_mode' => 'percentage',
            'services.shipping.carriers.palletways.fuel_percent' => '12.5',
            'services.shipping.carriers.palletways.fuel_basis' => 'base_carriage',
            'services.shipping.carriers.palletways.fuel_valid_from' => '2026-12-01',
            'services.shipping.carriers.palletways.fuel_valid_until' => '2026-12-04',
            'services.shipping.carriers.palletways.fuel_source' => 'Test-only depot confirmation',
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.palletways.com/availableServices/*' => Http::response([
            'Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
                ['ServiceGroupCode' => 'A', 'ServiceCode' => 'A'], ['ServiceGroupCode' => 'B', 'ServiceCode' => 'B'],
            ]],
        ])]);
        Mail::fake();
        $this->gateway = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $this->gateway);
        $this->product = Product::factory()->tracked(3)->create([
            'price' => '£50.00', 'active' => true, 'shipping_class' => 'freight', 'is_divider_bar' => false,
            'shipping_length_cm' => 100, 'shipping_width_cm' => 90, 'shipping_height_cm' => 80,
            'shipping_weight_kg' => 200, 'variants' => null,
        ]);
        $this->payload = [
            'customer_name' => 'Midnight Checkout', 'customer_email' => 'midnight@example.invalid',
            'shipping_address' => '10 High Street, Ilford, IG6 3UG', 'billing_address' => '10 High Street, Ilford, IG6 3UG',
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford', 'shipping_postcode' => 'IG6 3UG',
            'shipping_country' => 'GB', 'payment_method' => 'card', 'fulfilment_method' => 'delivery',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ];
        $this->quote = $this->postJson('/api/v1/shipping/options', $this->payload)->assertOk()->json('options.0');
        $this->payload['shipping_option_token'] = $this->quote['quote_token'];
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function prepareIntent(): array
    {
        $intent = $this->postJson('/api/v1/payment/intent', $this->payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertOk()->json();

        return $this->payload + ['stripe_payment_intent_id' => $intent['payment_intent_id'], 'payment_token' => $intent['payment_token']];
    }

    private function completeAfterMidnight(array $payload): void
    {
        $this->travelTo(Carbon::parse('2026-12-05 00:00:10', 'Europe/London'));
        $id = $payload['stripe_payment_intent_id'];
        $this->gateway->intents[$id]['status'] = 'succeeded';
        $this->gateway->intents[$id]['amount_received'] = $this->gateway->intents[$id]['amount'];
    }

    public function test_already_authorized_card_payment_keeps_its_price_across_fuel_expiry(): void
    {
        $payload = $this->prepareIntent();
        $this->assertSame(13122, $this->gateway->requests[0]['amount']);
        $this->completeAfterMidnight($payload);
        $this->postJson('/api/v1/orders', $payload)->assertCreated();
        $order = Order::sole();
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(131.22, $order->total);
        $this->assertEquals(81.22, $order->shipping);
        $this->assertSame('2026-12-04', data_get($order->shipping_metadata, 'selected_delivery_option.carrier_options.palletways.fuel_terms.valid_until'));
        $this->assertSame(2, $this->product->fresh()->stock_quantity);
        $this->postJson('/api/v1/orders', $payload)->assertCreated()->assertJsonPath('order_number', $order->order_number);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(2, $this->product->fresh()->stock_quantity);
    }

    public function test_accepted_delivery_price_survives_quote_cache_expiry_during_payment(): void
    {
        $payload = $this->prepareIntent();
        $this->completeAfterMidnight($payload);
        Cache::forget('shipping_quote:direct_v1:'.$this->quote['quote_token']);
        // A client cannot lower shipping by adding an option outside the signed context.
        $payload['authorized_shipping_option'] = ['rate' => 0, 'provider' => 'direct_carriers'];
        $payload['shipping_option'] = ['rate' => 0];
        $this->postJson('/api/v1/orders', $payload)->assertCreated();
        $this->assertEquals(81.22, Order::sole()->shipping);
    }

    public function test_new_payment_intent_after_fuel_expiry_is_rejected_even_with_a_previous_token(): void
    {
        $payload = $this->prepareIntent();
        $this->completeAfterMidnight($payload);
        $this->postJson('/api/v1/payment/intent', $payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_option_token');
        $this->assertCount(1, $this->gateway->requests);
    }

    public function test_changing_a_merchant_estimate_requires_a_new_quote_for_new_payments(): void
    {
        config(['services.shipping.carriers.palletways.fuel_mode' => 'merchant_estimate']);
        $quote = $this->postJson('/api/v1/shipping/options', $this->payload)->assertOk()->json('options.0');
        $this->payload['shipping_option_token'] = $quote['quote_token'];
        $accepted = $this->prepareIntent();

        config(['services.shipping.carriers.palletways.fuel_percent' => '20']);
        $this->postJson('/api/v1/payment/intent', $this->payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_option_token');
        $updatedQuote = $this->postJson('/api/v1/shipping/options', $this->payload)->assertOk()->json('options.0');
        $this->assertNotSame($quote['carrier_options']['palletways']['pricing_fingerprint'], $updatedQuote['carrier_options']['palletways']['pricing_fingerprint']);
        $this->assertGreaterThan($quote['rate'], $updatedQuote['rate']);

        $this->completeAfterMidnight($accepted);
        $this->postJson('/api/v1/orders', $accepted)->assertCreated();
        $this->assertEquals($quote['rate'], Order::sole()->shipping);
    }

    #[DataProvider('changedCheckout')]
    public function test_accepted_quote_never_authorizes_changed_checkout_details(string $change): void
    {
        $payload = $this->prepareIntent();
        $this->completeAfterMidnight($payload);
        match ($change) {
            'basket' => $payload['items'][0]['quantity'] = 2,
            'address' => $payload['shipping_postcode'] = 'L1 1AA',
            'account' => config(['services.shipping.carriers.palletways.api_key' => 'different-account-key']),
            'amount' => $this->gateway->intents[$payload['stripe_payment_intent_id']]['amount'] = 1,
            'stock' => $this->product->update(['stock_quantity' => 0]),
            'product_price' => $this->product->update(['price' => '£60.00']),
            'parcel' => $this->product->update(['shipping_weight_kg' => 250]),
            'token' => $payload['payment_token'] = 'not-a-valid-encrypted-token',
            'different_intent' => $payload['stripe_payment_intent_id'] = 'pi_another_attempt',
        };
        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
    }

    public static function changedCheckout(): array
    {
        return array_map(fn ($value) => [$value], ['basket', 'address', 'account', 'amount', 'stock', 'product_price', 'parcel', 'token', 'different_intent']);
    }

    public function test_legacy_payment_context_keeps_existing_validation_instead_of_bypassing_pricing(): void
    {
        $payload = $this->prepareIntent();
        $context = json_decode(Crypt::decryptString($payload['payment_token']), true, 512, JSON_THROW_ON_ERROR);
        unset($context['shipping_option']);
        $payload['payment_token'] = Crypt::encryptString(json_encode($context, JSON_THROW_ON_ERROR));
        $this->completeAfterMidnight($payload);
        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors('shipping_option_token');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_payment_context_retains_existing_seven_day_expiry(): void
    {
        $payload = $this->prepareIntent();
        $this->completeAfterMidnight($payload);
        $this->travelTo(Carbon::parse('2026-12-12 00:00:00', 'Europe/London'));
        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_99_parcel_snapshot_round_trips_within_normal_request_and_browser_storage_limits(): void
    {
        $option = $this->quote;
        $option['parcels'] = [];
        $option['carrier_options']['palletways']['parcels'] = [];
        $option['carrier_options']['palletways']['pallets'] = [];
        for ($i = 1; $i <= 99; $i++) {
            $parcel = array_replace($this->quote['parcels'][0], ['reference' => 'parcel-'.$i]);
            $option['parcels'][] = $parcel;
            $option['carrier_options']['palletways']['parcels'][] = $parcel;
            $option['carrier_options']['palletways']['pallets'][] = ['parcel_reference' => 'parcel-'.$i, 'type' => 'HP', 'weight_kg' => 220.15];
        }
        // Size stress case only, not a valid 750 kg consignment.
        $context = app(StripeCheckoutContext::class);
        $token = $context->issue('pi_size_test', $context->fingerprint($this->payload, null), $option);
        $this->assertLessThan(256 * 1024, strlen($token));
        $decoded = $context->authorizedShippingOption($this->payload + ['payment_token' => $token, 'stripe_payment_intent_id' => 'pi_size_test'], null);
        $this->assertCount(99, $decoded['parcels']);
        $this->assertEquals($option, $decoded);
    }
}
