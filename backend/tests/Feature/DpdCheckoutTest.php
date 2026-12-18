<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Services\StripeGateway;
use App\Shipping\DirectCarrierGateway;
use App\Shipping\ShippingManager;
use App\Shipping\ShippingQuoteStore;
use App\Support\CheckoutCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class DpdCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://developers.api.customers.dpd.co.uk';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shipping.mock' => false,
            'services.shipping.carriers.dpd.base_url' => self::HOST,
            'services.shipping.carriers.dpd.key' => 'test-key',
            'services.shipping.carriers.dpd.secret' => 'test-secret',
            'services.shipping.carriers.dpd.service_code' => '',
            'services.shipping.carriers.dpd.saturday_service_code' => '',
            'services.shipping.carriers.dpd.collection_cutoff' => null,
            'services.shipping.carriers.dpd.pricebook_enabled' => true,
            'services.shipping.carriers.dpd.fuel_percent' => null,
        ]);
        SiteSetting::updateOrCreate(['key' => 'footer_working_hours'], [
            'value' => "Mon-Fri: 9 AM — 6 PM\nSaturday: 9 AM — 4 PM\nSunday: Closed",
            'type' => 'textarea', 'group' => 'general',
        ]);
        Http::preventStrayRequests();
    }

    private function fakeServices(int $authStatus = 200, int $servicesStatus = 200): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response($authStatus === 200 ? ['data' => ['accessToken' => 'test-access']] : ['error' => 'test-secret'], $authStatus),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [[
                'networkKey' => '1^12', 'networkDesc' => 'DPD NEXT DAY',
                'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Dpd Next Day'],
                'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N',
            ], [
                'networkKey' => '2^71', 'networkDesc' => 'Parcel Saturday',
                'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Saturday'],
                'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N',
            ]]], $servicesStatus),
        ]);
    }

    private function product(): Product
    {
        return Product::factory()->create(['active' => true, 'price' => '£50.00',
            'shipping_class' => 'standard', 'shipping_weight_kg' => 2, 'shipping_length_cm' => 30,
            'shipping_width_cm' => 20, 'shipping_height_cm' => 10]);
    }

    private function requestBody(Product $product): array
    {
        return ['shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'items' => [['product_id' => $product->id, 'quantity' => 1]]];
    }

    public function test_checkout_quotes_a_real_packed_product_and_payment_uses_the_saved_price(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 10:00', 'Europe/London'));
        $this->fakeServices();
        $product = $this->product();
        $options = $this->postJson('/api/v1/shipping/options', $this->requestBody($product))->assertOk()->json('options');
        $byTariff = collect($options)->keyBy('carrier_options.dpd.dpd_tariff_service');
        $quote = $byTariff->get('weekday');
        $this->assertSame('Expected Wednesday 9 to Thursday 10 December', $quote['delivery_notes']);
        $this->assertSame('Expected Saturday 12 December', $byTariff->get('saturday')['delivery_notes']);
        $this->assertEquals(6.03, $quote['rate']);
        $this->assertSame('live', $quote['mode']);
        $this->assertSame('approved_pricebook', $quote['carrier_options']['dpd']['price_source']);
        $this->assertEquals(2.15, $quote['parcels'][0]['weight']);
        $this->assertSame('1^12', $quote['carrier_options']['dpd']['service_code']);
        $this->assertEquals(6.03, app(ShippingQuoteStore::class)->resolve($quote['quote_token'])['rate']);
        $totals = app(CheckoutCalculator::class)->calculate(
            [['product_id' => $product->id, 'quantity' => 1]], null, 'delivery', $quote['quote_token'],
            ['street1' => '10 High Street', 'city' => 'Ilford', 'postcode' => 'IG6 3UG', 'country' => 'GB'],
        );
        $this->assertEquals(6.03, $totals['shipping']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/outboundservices')
            && $request['totalWeight'] === 2.15 && $request['numberOfParcels'] === 1);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/shipments/'));
    }

    #[DataProvider('filterOrders')]
    public function test_filter_parcels_share_one_weekday_consignment_at_checkout_and_payment(
        int $quantity,
        array $filtersPerParcel,
        float $packedWeight,
        float $rate,
    ): void {
        $this->fakeServices();
        $product = $this->product();
        $size = 'Size : H 495 x W 495 x D 47mm (20" x 20" x 2")';
        $product->update(['variant_mode' => 'legacy', 'variants' => [
            ['option' => 'Size', 'value' => 'H 445 x W 445 x D 47mm', 'price' => '£16.00',
                'shipping_length_cm' => 44.5, 'shipping_width_cm' => 44.5, 'shipping_height_cm' => 4.7, 'shipping_weight_kg' => 1.4],
            ['option' => 'Size', 'value' => $size, 'price' => '£17.00',
                'shipping_length_cm' => 49.5, 'shipping_width_cm' => 49.5, 'shipping_height_cm' => 4.7, 'shipping_weight_kg' => 1.5],
        ]]);
        $body = $this->requestBody($product);
        $body['items'][0]['quantity'] = $quantity;
        $body['items'][0]['selected_variants'] = ['Size' => ['value' => $size]];

        $options = $this->postJson('/api/v1/shipping/options', $body)->assertOk()->json('options');
        $quote = collect($options)->firstWhere('carrier_options.dpd.dpd_tariff_service', 'weekday');
        $this->assertSame($filtersPerParcel, data_get($quote, 'parcels.*.items.0.quantity'));
        $this->assertEquals($packedWeight, $quote['parcel_summary']['total_weight_kg']);
        $this->assertEquals($rate, $quote['rate']);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/outboundservices')
            && $request['numberOfParcels'] === count($filtersPerParcel) && $request['totalWeight'] === $packedWeight);

        $totals = app(CheckoutCalculator::class)->calculate(
            $body['items'], null, 'delivery', $quote['quote_token'],
            ['street1' => '10 High Street', 'city' => 'Ilford', 'postcode' => 'IG6 3UG', 'country' => 'GB'],
        );
        $this->assertEquals($rate, $totals['shipping']);
        $this->assertEquals(17 * $quantity + $rate, $totals['total']);
    }

    public static function filterOrders(): array
    {
        return [
            'single parcel' => [6, [6], 9.15, 6.03],
            'first girth split' => [8, [7, 1], 12.30, 6.23],
            'four parcels' => [24, [7, 7, 7, 3], 36.60, 12.57],
            'extra weight in fourth parcel' => [25, [7, 7, 7, 4], 38.10, 13.27],
        ];
    }

    public function test_a_single_item_over_the_dpd_girth_limit_still_requires_a_manual_quote(): void
    {
        $product = $this->product();
        $product->update(['shipping_length_cm' => 38.01, 'shipping_width_cm' => 48, 'shipping_height_cm' => 48]);

        $this->postJson('/api/v1/shipping/options', $this->requestBody($product))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'dpd_special_handling_required')
            ->assertJsonMissingPath('options.0');
        Http::assertNothingSent();
    }

    public function test_tuesday_order_after_shop_closing_has_thursday_weekday_and_saturday_delivery(): void
    {
        $this->travelTo(Carbon::parse('2026-12-08 22:55', 'Europe/London'));
        $this->fakeServices();
        $options = $this->postJson('/api/v1/shipping/options', $this->requestBody($this->product()))->assertOk()->json('options');
        $byTariff = collect($options)->keyBy('carrier_options.dpd.dpd_tariff_service');
        $this->assertSame('Expected Thursday 10 December', $byTariff->get('weekday')['delivery_notes']);
        $this->assertSame('Expected Saturday 12 December', $byTariff->get('saturday')['delivery_notes']);
    }

    public function test_at_the_friday_collection_cutoff_saturday_delivery_rolls_forward_one_week(): void
    {
        config(['services.shipping.carriers.dpd.collection_cutoff' => '15:00']);
        $this->travelTo(Carbon::parse('2026-12-11 15:00', 'Europe/London'));
        $this->fakeServices();
        $options = $this->postJson('/api/v1/shipping/options', $this->requestBody($this->product()))->assertOk()->json('options');
        $saturday = collect($options)->firstWhere('carrier_options.dpd.dpd_tariff_service', 'saturday');
        $this->assertSame('Expected Saturday 19 December', $saturday['delivery_notes']);
    }

    #[DataProvider('weekendAndBankHolidayOrders')]
    public function test_weekday_checkout_estimates_respect_weekends_and_bank_holidays(string $orderDate, string $deliveryDate): void
    {
        $this->travelTo(Carbon::parse($orderDate.' 10:00', 'Europe/London'));
        $this->fakeServices();
        $options = $this->postJson('/api/v1/shipping/options', $this->requestBody($this->product()))->assertOk()->json('options');
        $weekday = collect($options)->firstWhere('carrier_options.dpd.dpd_tariff_service', 'weekday');
        $this->assertSame('Expected '.$deliveryDate, $weekday['delivery_notes']);
    }

    public static function weekendAndBankHolidayOrders(): array
    {
        return [
            'Saturday order, Monday collection' => ['2026-12-12', 'Tuesday 15 December'],
            'Sunday order, Monday collection' => ['2026-12-13', 'Tuesday 15 December'],
            'Christmas order, Tuesday collection after Boxing Day substitute' => ['2026-12-25', 'Wednesday 30 December'],
        ];
    }

    #[DataProvider('priceChanges')]
    public function test_pricing_changes_reject_unpaid_quotes_but_preserve_the_account_identity(string $setting, mixed $value): void
    {
        $this->fakeServices();
        $product = $this->product();
        $quote = $this->postJson('/api/v1/shipping/options', $this->requestBody($product))->assertOk()->json('options.0');
        $gateway = app(DirectCarrierGateway::class);
        $this->assertTrue($gateway->matchesEnvironment($quote));
        config(['services.shipping.carriers.dpd.'.$setting => $value]);
        $this->assertFalse($gateway->matchesEnvironment($quote));
        $this->assertTrue($gateway->matchesAccountEnvironment($quote));
        try {
            app(CheckoutCalculator::class)->calculate(
                [['product_id' => $product->id, 'quantity' => 1]], null, 'delivery', $quote['quote_token'],
                ['street1' => '10 High Street', 'city' => 'Ilford', 'postcode' => 'IG6 3UG', 'country' => 'GB'],
            );
            $this->fail('Unpaid quotes must be refreshed after pricing changes.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('shipping_option_token', $exception->errors());
        }
    }

    public static function priceChanges(): array
    {
        return [['fuel_percent', 20], ['pricebook_enabled', false], ['service_code', '1^99'], ['fuel_percent', 'invalid']];
    }

    public function test_an_authorized_payment_keeps_its_dpd_price_when_fuel_changes(): void
    {
        $this->fakeServices();
        Mail::fake();
        $stripe = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $stripe);
        $payload = $this->requestBody($this->product()) + [
            'customer_name' => 'DPD Checkout Test', 'customer_email' => 'checkout@example.invalid',
            'shipping_address' => '10 High Street, Ilford, IG6 3UG', 'billing_address' => '10 High Street, Ilford, IG6 3UG',
            'fulfilment_method' => 'delivery', 'payment_method' => 'card',
        ];
        $quote = $this->postJson('/api/v1/shipping/options', $payload)->assertOk()->json('options.0');
        $payload['shipping_option_token'] = $quote['quote_token'];
        $intent = $this->postJson('/api/v1/payment/intent', $payload + ['payment_attempt_id' => (string) Str::uuid()])->assertOk()->json();
        $this->assertSame(5603, $stripe->requests[0]['amount']);
        config(['services.shipping.carriers.dpd.fuel_percent' => 30]);
        $this->postJson('/api/v1/payment/intent', $payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_option_token');
        $stripe->intents[$intent['payment_intent_id']]['status'] = 'succeeded';
        $stripe->intents[$intent['payment_intent_id']]['amount_received'] = 5603;
        $this->postJson('/api/v1/orders', $payload + [
            'stripe_payment_intent_id' => $intent['payment_intent_id'], 'payment_token' => $intent['payment_token'],
        ])->assertCreated();
        $order = Order::sole();
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(6.03, $order->shipping);
        $this->assertEquals(56.03, $order->total);
        $this->assertEquals(16.5, data_get($order->shipping_metadata, 'selected_delivery_option.carrier_options.dpd.price_breakdown.fuel_percent'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/shipments/'));
    }

    public function test_friday_customer_can_choose_pay_for_and_book_the_saturday_service(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11 16:00', 'Europe/London'));
        $this->fakeServices();
        config(['services.shipping.from_address_line2' => '']);
        Mail::fake();
        Storage::fake('local');
        $stripe = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $stripe);
        $payload = $this->requestBody($this->product()) + [
            'customer_name' => 'Saturday Customer', 'customer_email' => 'checkout@example.invalid', 'customer_phone' => '07700 900123',
            'shipping_address' => '10 High Street, Ilford, IG6 3UG', 'billing_address' => '10 High Street, Ilford, IG6 3UG',
            'fulfilment_method' => 'delivery', 'payment_method' => 'card',
        ];

        $options = $this->postJson('/api/v1/shipping/options', $payload)->assertOk()->assertJsonCount(2, 'options')->json('options');
        $byTariff = collect($options)->keyBy('carrier_options.dpd.dpd_tariff_service');
        $weekday = $byTariff->get('weekday');
        $saturday = $byTariff->get('saturday');
        $this->assertEquals(6.03, $weekday['rate']);
        $this->assertSame('Expected Monday 14 to Tuesday 15 December', $weekday['delivery_notes']);
        $this->assertEquals(11.85, $saturday['rate']);
        $this->assertSame('DPD Saturday delivery', $saturday['service']);
        $this->assertSame('Expected Saturday 12 or Saturday 19 December', $saturday['delivery_notes']);
        $this->assertNull($saturday['estimated_delivery_date']);
        $this->assertNotSame($weekday['quote_token'], $saturday['quote_token']);
        $saved = app(ShippingQuoteStore::class)->resolve($saturday['quote_token']);
        $this->assertSame('2^71', $saved['carrier_options']['dpd']['service_code']);

        $payload['shipping_option_token'] = $saturday['quote_token'];
        $intent = $this->postJson('/api/v1/payment/intent', $payload + ['payment_attempt_id' => (string) Str::uuid()])->assertOk()->json();
        $this->assertSame(6185, $stripe->requests[0]['amount']);
        $stripe->intents[$intent['payment_intent_id']]['status'] = 'succeeded';
        $stripe->intents[$intent['payment_intent_id']]['amount_received'] = 6185;
        $this->postJson('/api/v1/orders', $payload + [
            'stripe_payment_intent_id' => $intent['payment_intent_id'], 'payment_token' => $intent['payment_token'],
        ])->assertCreated();
        $order = Order::sole();
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(11.85, $order->shipping);
        $this->assertEquals(61.85, $order->total);
        $this->assertSame('saturday', data_get($order->shipping_metadata, 'selected_delivery_option.carrier_options.dpd.dpd_tariff_service'));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/shipments/'));

        Http::fake([
            self::HOST.'/v1/customer/shipping/shipments/domestic' => Http::response(['data' => [
                'shipmentId' => 'sat-booking', 'consignments' => [['parcelNumber' => ['15501234567890']]],
            ]]),
            self::HOST.'/v1/customer/shipping/shipments/sat-booking/labels*' => Http::response(['printString' => ['<html>Saturday label</html>']]),
        ]);
        $booked = app(ShippingManager::class)->createLabel($order);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic')
            && $request['outboundConsignment']['networkCode'] === '2^71');
        $this->assertSame('2^71', data_get($booked->shipping_metadata, 'dpd_booking.service_code'));
    }

    public function test_invalid_connection_settings_are_not_misreported_as_an_outage(): void
    {
        config(['services.shipping.carriers.dpd.base_url' => 'invalid-url']);
        $this->postJson('/api/v1/shipping/options', $this->requestBody($this->product()))
            ->assertUnprocessable()->assertJsonPath('code', 'dpd_configuration_invalid');
        Http::assertNothingSent();
    }

    #[DataProvider('carrierFailures')]
    public function test_carrier_failures_return_specific_safe_errors_and_no_payable_option(int $authStatus, int $serviceStatus, string $reason): void
    {
        $this->fakeServices($authStatus, $serviceStatus);
        $response = $this->postJson('/api/v1/shipping/options', $this->requestBody($this->product()))
            ->assertUnprocessable()->assertJsonPath('code', $reason)->assertJsonPath('carrier', 'dpd')->assertJsonMissingPath('options.0');
        $this->assertStringNotContainsString('test-secret', $response->getContent());
        $this->assertStringNotContainsString('test-key', $response->getContent());
        $this->assertStringNotContainsString('test-access', $response->getContent());
    }

    public static function carrierFailures(): array
    {
        return [[401, 200, 'dpd_authentication_failed'], [200, 503, 'dpd_service_unavailable'], [200, 400, 'dpd_request_rejected']];
    }

    public function test_a_mixed_basket_without_pallet_pricing_cannot_offer_the_dpd_portion(): void
    {
        $this->fakeServices();
        config(['services.shipping.carriers.palletways.pricebook_enabled' => false]);
        $body = $this->requestBody($this->product());
        $pallet = Product::factory()->create(['shipping_class' => 'freight',
            'shipping_weight_kg' => 75, 'shipping_length_cm' => 100, 'shipping_width_cm' => 90, 'shipping_height_cm' => 80]);
        $body['items'][] = ['product_id' => $pallet->id, 'quantity' => 1];
        $this->postJson('/api/v1/shipping/options', $body)->assertUnprocessable()
            ->assertJsonPath('code', 'palletways_pricebook_disabled')->assertJsonMissingPath('options.0');
        Http::assertNothingSent();
    }

    public function test_account_check_reports_the_price_without_booking(): void
    {
        $this->fakeServices();
        $this->artisan('shipping:check-carrier', ['carrier' => 'dpd', '--postcode' => 'IG6 3UG', '--product' => $this->product()->id])
            ->expectsOutputToContain('GBP 6.03 delivery charge')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/shipments/'));
    }
}
