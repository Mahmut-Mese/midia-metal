<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Shipping\DirectCarrierGateway;
use App\Shipping\ShippingManager;
use App\Support\CheckoutCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class PalletwaysCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shipping.mock' => false,
            'services.shipping.carriers.palletways.api_key' => 'test-only-secret',
            'services.shipping.carriers.palletways.pricebook_enabled' => true,
            'services.shipping.carriers.palletways.booking_enabled' => true,
            'services.shipping.carriers.palletways.confirm_bookings' => false,
            'services.shipping.carriers.palletways.fuel_percent' => 0,
            'services.shipping.carriers.palletways.fuel_mode' => 'percentage',
            'services.shipping.carriers.palletways.fuel_basis' => 'base_carriage',
            'services.shipping.carriers.palletways.fuel_valid_from' => now('Europe/London')->toDateString(),
            'services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->addMonth()->toDateString(),
            'services.shipping.carriers.palletways.fuel_source' => 'Test fixture only: confirmed zero',
        ]);
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->fakeCarrier();
    }

    private function fakeCarrier(?string $bookingError = null, bool $badLabel = false): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($bookingError, $badLabel) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_starts_with($path, '/availableServices/')) {
                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
                    ['ServiceGroupCode' => 'A', 'ServiceCode' => 'A'], ['ServiceGroupCode' => 'B', 'ServiceCode' => 'B'],
                ]]]);
            }
            if ($path === '/createconsignment') {
                if ($bookingError === 'timeout') {
                    throw new ConnectionException('Unknown booking outcome');
                }
                if ($bookingError !== null) {
                    return Http::response(['Status' => ['Code' => $bookingError]]);
                }
                $manifest = json_decode($request['data'], true);
                $reference = data_get($manifest, 'Manifest.Depot.Account.0.Consignment.0.ImportID');

                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['ImportDetail' => ['ImportID' => $reference, 'ResponseID' => '123456789']]]);
            }
            if (str_starts_with($path, '/getLabelsById/')) {
                return Http::response($badLabel ? 'Label not ready' : '%PDF-1.7 test thermal label');
            }
            if (str_starts_with($path, '/constatusbyid/')) {
                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => ['dc_syscon' => '300005277501320338091']]]);
            }
            if (str_starts_with($path, '/getNotes/trackingid/')) {
                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
                    ['StatusCode' => 'TEST', 'NoteDate' => '2026-12-04', 'NoteTime' => '12:00:00', 'NoteText' => 'At depot'],
                ]]]);
            }
            throw new RuntimeException('Unexpected carrier request');
        });
    }

    private function product(array $extra = []): Product
    {
        return Product::factory()->create(array_replace([
            'active' => true, 'is_divider_bar' => false, 'price' => '£50.00', 'shipping_class' => 'freight',
            'shipping_length_cm' => 100, 'shipping_width_cm' => 90, 'shipping_height_cm' => 80, 'shipping_weight_kg' => 200,
        ], $extra));
    }

    private function quote(?Product $product = null): array
    {
        return $this->postJson('/api/v1/shipping/options', [
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford', 'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'items' => [['product_id' => ($product ?? $this->product())->id, 'quantity' => 1]],
        ])->assertOk()->json('options.0');
    }

    private function order(): Order
    {
        $quote = $this->quote();
        // Exercise MySQL's object-key reordering on SQLite too.
        $quote['carrier_options']['palletways']['pallets'] = array_map(
            static fn ($pallet) => array_reverse($pallet, true),
            $quote['carrier_options']['palletways']['pallets'],
        );

        return Order::factory()->create([
            'customer_name' => 'Test Customer', 'customer_phone' => '07700 900123',
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford', 'shipping_county' => 'Essex',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'shipping_metadata' => ['selected_delivery_option' => $quote],
        ]);
    }

    public function test_checkout_uses_pricebook_and_real_service_lookup_with_pallet_packaging(): void
    {
        $quote = $this->quote();
        $this->assertSame('live', $quote['mode']);
        $option = $quote['carrier_options']['palletways'];
        $this->assertSame('approved_pricebook', $option['price_source']);
        $this->assertEquals(72.75, $quote['rate']); // Zone 36 HP £67.75 plus £5 tail lift.
        $this->assertSame('HP', $option['pallets'][0]['type']);
        $this->assertEquals(220.15, $quote['parcels'][0]['weight']);
        $this->assertEquals(97, $quote['parcels'][0]['height']);
        $this->assertStringContainsString('Kerbside', $quote['delivery_notes']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_price_or_packing_changes_invalidate_unpaid_quotes_but_not_existing_tracking_identity(): void
    {
        $quote = $this->quote();
        $router = app(DirectCarrierGateway::class);
        $this->assertTrue($router->matchesEnvironment($quote));
        config(['services.shipping.carriers.palletways.fuel_percent' => 5]);
        $this->assertFalse($router->matchesEnvironment($quote));
        config(['services.shipping.carriers.palletways.fuel_percent' => 0, 'services.shipping.carriers.palletways.packaging.tare_weight_kg' => 25]);
        $this->assertFalse($router->matchesEnvironment($quote));
    }

    public function test_invalid_postcode_and_overweight_baskets_fail_before_requesting_carrier_services(): void
    {
        foreach ([
            ['CB2 1AA', [], 'palletways_postcode_manual_quote'],
            ['HS1 1AA', [], 'palletways_postcode_manual_quote'],
            ['IG6', [], 'palletways_postcode_invalid'],
            ['IG6 3UG', ['shipping_weight_kg' => 730], 'palletways_pallet_weight_exceeded'],
            ['IG6 3UG', ['shipping_length_cm' => 150], 'palletways_dimensions_exceeded'],
            ['IG6 3UG', ['shipping_length_cm' => 0], 'shipping_measurements_missing'],
        ] as [$postcode, $extra, $reason]) {
            $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => $postcode, 'items' => [
                ['product_id' => $this->product($extra)->id, 'quantity' => 1],
            ]])->assertUnprocessable()->assertJsonPath('code', $reason)->assertJsonPath('carrier', 'palletways');
        }
        Http::assertNothingSent();
    }

    public function test_legacy_zero_without_confirmation_cannot_offer_a_payable_quote(): void
    {
        config(['services.shipping.carriers.palletways.fuel_mode' => null]);
        $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
            ['product_id' => $this->product()->id, 'quantity' => 1],
        ]])->assertUnprocessable()->assertJsonMissingPath('options.0')
            ->assertJsonPath('code', 'palletways_fuel_unconfirmed')
            ->assertJsonPath('message', 'Palletways fuel-surcharge terms have not been confirmed. Please contact us for a delivery quote.');
        Http::assertNothingSent();
    }

    public function test_checkout_distinguishes_expired_future_and_invalid_fuel_terms(): void
    {
        $product = $this->product();
        foreach ([
            [now('Europe/London')->subMonth()->toDateString(), now('Europe/London')->subDay()->toDateString(), 'palletways_fuel_expired', 'have expired'],
            [now('Europe/London')->addDay()->toDateString(), now('Europe/London')->addMonth()->toDateString(), 'palletways_fuel_not_yet_valid', 'not yet valid'],
            ['invalid-date', now('Europe/London')->addMonth()->toDateString(), 'palletways_fuel_invalid', 'need correcting'],
        ] as [$from, $until, $reason, $messagePart]) {
            config([
                'services.shipping.carriers.palletways.fuel_valid_from' => $from,
                'services.shipping.carriers.palletways.fuel_valid_until' => $until,
            ]);
            $response = $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ]])->assertUnprocessable()->assertJsonPath('code', $reason)->assertJsonPath('carrier', 'palletways');
            $this->assertStringContainsString($messagePart, $response->json('message'));
            $this->assertStringNotContainsString('Test fixture only', $response->getContent());
        }
        Http::assertNothingSent();
    }

    public function test_missing_carrier_connection_has_a_specific_checkout_warning(): void
    {
        config(['services.shipping.carriers.palletways.api_key' => '']);
        $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
            ['product_id' => $this->product()->id, 'quantity' => 1],
        ]])->assertUnprocessable()->assertJsonPath('code', 'palletways_credentials_missing')
            ->assertJsonPath('message', 'The Palletways carrier account connection is not configured. Please contact us for a delivery quote.');
        Http::assertNothingSent();
    }

    public function test_fuel_expiry_rejects_an_existing_payment_quote_without_a_server_error(): void
    {
        $product = $this->product();
        $quote = $this->quote($product);
        config(['services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->subDay()->toDateString()]);
        $this->assertFalse(app(DirectCarrierGateway::class)->matchesEnvironment($quote));
        try {
            app(CheckoutCalculator::class)->calculate(
                [['product_id' => $product->id, 'quantity' => 1]], null, 'delivery', $quote['quote_token'],
                ['street1' => '10 High Street', 'city' => 'Ilford', 'postcode' => 'IG6 3UG', 'country' => 'GB'],
            );
            $this->fail('An expired fuel rate must invalidate payment');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shipping_option_token', $e->errors());
        }
    }

    public function test_unavailable_standard_service_cannot_be_quoted_even_when_tariff_exists(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.palletways.com/*' => Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
            ['ServiceGroupCode' => 'A', 'ServiceCode' => 'F'], // Saturday is not standard Premium.
        ]]])]);
        $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
            ['product_id' => $this->product()->id, 'quantity' => 1],
        ]])->assertUnprocessable()->assertJsonPath('code', 'palletways_service_unavailable')
            ->assertJsonPath('message', 'No standard Palletways service is available for this address. Please contact us for a delivery quote.');
    }

    public function test_draft_booking_uses_quoted_billing_units_and_retries_only_document_retrieval(): void
    {
        $order = $this->order();
        $this->fakeCarrier(null, true);
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('The invalid PDF must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not return a PDF', $e->getMessage());
        }
        $order->refresh();
        $this->assertSame('123456789', data_get($order->shipping_metadata, 'shipments.0.shipment_id'));
        $this->assertSame('pending', data_get($order->shipping_metadata, 'booking_attempts.palletways'));
        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST') {
                return false;
            }
            $manifest = json_decode($request['data'], true);
            $job = data_get($manifest, 'Manifest.Depot.Account.0.Consignment.0');

            return $request['commit'] === 'true' && $manifest['Manifest']['Confirm'] === 'no'
                && $job['Type'] === 'D' && $job['TailLift'] === 'true' && $job['Weight'] === '221'
                && $job['Service'] === ['Type' => 'Delivery', 'Code' => 'B', 'Surcharge' => 'B']
                && $job['BillUnit'] === [['Type' => 'HP', 'Amount' => '1']];
        });
        $this->fakeCarrier();
        // Paid orders keep their accepted delivery price when tariff terms expire.
        config(['services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->subDay()->toDateString()]);
        $completed = app(ShippingManager::class)->createLabel($order);
        $this->assertSame('complete', data_get($completed->shipping_metadata, 'booking_attempts.palletways'));
        $this->assertTrue(data_get($completed->shipping_metadata, 'shipments.0.requires_confirmation'));
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        $tracked = app(ShippingManager::class)->refreshTracking($completed);
        $this->assertSame('300005277501320338091', data_get($tracked->shipping_metadata, 'shipments.0.tracking_number'));
        $this->assertSame('At depot', data_get($tracked->shipping_metadata, 'shipments.0.tracking_detail'));
    }

    public function test_ambiguous_booking_response_cannot_be_retried(): void
    {
        $order = $this->order();
        $this->fakeCarrier('timeout');
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('Expected timeout');
        } catch (RuntimeException) {
            $this->assertSame('pending', data_get($order->fresh()->shipping_metadata, 'booking_attempts.palletways'));
        }
        $this->fakeCarrier();
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('A duplicate booking must not be sent');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('reconciliation', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_changed_quoted_pallets_are_rejected_before_booking(): void
    {
        foreach (['type' => 'LP', 'weight_kg' => 1, 'parcel_reference' => 'different-pallet'] as $field => $value) {
            $order = $this->order();
            $metadata = $order->shipping_metadata;
            $metadata['selected_delivery_option']['carrier_options']['palletways']['pallets'][0][$field] = $value;
            $order->update(['shipping_metadata' => $metadata]);
            $this->fakeCarrier();
            try {
                app(ShippingManager::class)->createLabel($order);
                $this->fail('Changed pallet details must not be booked');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('matching Palletways pricebook quote', $e->getMessage());
            }
            Http::assertNothingSent();
        }
    }

    public function test_explicit_validation_rejection_is_retryable(): void
    {
        $order = $this->order();
        $this->fakeCarrier('ERROR_VALIDATION');
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('Expected validation rejection');
        } catch (RuntimeException) {
            $this->assertSame('rejected', data_get($order->fresh()->shipping_metadata, 'booking_attempts.palletways'));
        }
        $this->fakeCarrier();
        $completed = app(ShippingManager::class)->createLabel($order);
        $this->assertSame('complete', data_get($completed->shipping_metadata, 'booking_attempts.palletways'));
    }
}
