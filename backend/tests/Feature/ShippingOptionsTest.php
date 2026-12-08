<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Shipping\ShippingManager;
use App\Shipping\ShippingQuoteStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class ShippingOptionsTest extends TestCase
{
    use RefreshDatabase;

    // ─── Standard shipping ────────────────────────────────────────────

    public function test_returns_shipping_options_for_standard_product(): void
    {
        $product = Product::factory()->create([
            'price' => '£50.00',
            'shipping_class' => 'standard',
            'shipping_weight_kg' => 2,
            'shipping_length_cm' => 30,
            'shipping_width_cm' => 20,
            'shipping_height_cm' => 10,
        ]);

        $response = $this->postJson('/api/v1/shipping/options', [
            'shipping_address_line1' => '123 High Street',
            'shipping_city' => 'London',
            'shipping_postcode' => 'SW1A 1AA',
            'shipping_country' => 'United Kingdom',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertOk();
        $response->assertJsonStructure([
            'fulfilment_method',
            'options' => [
                '*' => ['rate', 'service', 'quote_token'],
            ],
        ]);
        $this->assertSame('delivery', $response->json('fulfilment_method'));
        $this->assertNotEmpty($response->json('options'));
    }

    public function test_click_and_collect_returns_empty_options(): void
    {
        $product = Product::factory()->create(['price' => '£50.00']);

        $response = $this->postJson('/api/v1/shipping/options', [
            'fulfilment_method' => 'click_collect',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertOk();
        $this->assertSame('click_collect', $response->json('fulfilment_method'));
        $this->assertEmpty($response->json('options'));
    }

    // ─── Freight shipping ─────────────────────────────────────────────

    public function test_freight_product_returns_pallet_delivery_option(): void
    {
        $product = Product::factory()->freight(150.00)->create(['price' => '£999.00']);

        $response = $this->postJson('/api/v1/shipping/options', [
            'shipping_address_line1' => '123 High Street',
            'shipping_city' => 'London',
            'shipping_postcode' => 'SW1A 1AA',
            'shipping_country' => 'United Kingdom',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertOk();
        $options = $response->json('options');
        $this->assertNotEmpty($options);

        // Should contain a freight/pallet option
        $freightOption = collect($options)->first(function ($opt) {
            return str_contains(strtolower($opt['service'] ?? ''), 'freight')
                || str_contains(strtolower($opt['service'] ?? ''), 'pallet');
        });
        $this->assertNotNull($freightOption, 'Freight product should return a pallet delivery option');
    }

    public function test_mixed_cart_keeps_standard_and_freight_carriers_separate(): void
    {
        $standardProduct = Product::factory()->create([
            'price' => '£25.00',
            'shipping_class' => 'standard',
            'shipping_weight_kg' => 2, 'shipping_length_cm' => 30, 'shipping_width_cm' => 20, 'shipping_height_cm' => 10,
        ]);
        $freightProduct = Product::factory()->freight(200.00)->create(['price' => '£1500.00']);

        $response = $this->postJson('/api/v1/shipping/options', [
            'shipping_address_line1' => '10 Downing Street',
            'shipping_city' => 'London',
            'shipping_postcode' => 'SW1A 2AA',
            'shipping_country' => 'United Kingdom',
            'items' => [
                ['product_id' => $standardProduct->id, 'quantity' => 1],
                ['product_id' => $freightProduct->id, 'quantity' => 1],
            ],
        ]);

        $response->assertOk();
        $options = $response->json('options');
        $this->assertNotEmpty($options);

        // Both carrier groups must remain present in the aggregate price.
        $hasFreight = collect($options)->contains(function ($opt) {
            return str_contains(strtolower($opt['service'] ?? ''), 'freight')
                || str_contains(strtolower($opt['service'] ?? ''), 'pallet');
        });
        $this->assertTrue($hasFreight, 'Mixed cart with freight item should include pallet delivery option');
        $this->assertArrayHasKey('dpd', $options[0]['carrier_options']);
        $this->assertArrayHasKey('palletways', $options[0]['carrier_options']);
    }

    // ─── Validation ───────────────────────────────────────────────────

    public function test_rejects_missing_items(): void
    {
        $response = $this->postJson('/api/v1/shipping/options', [
            'shipping_postcode' => 'SW1A 1AA',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['items']);
    }

    public function test_rejects_invalid_fulfilment_method(): void
    {
        $product = Product::factory()->create(['price' => '£50.00']);

        $response = $this->postJson('/api/v1/shipping/options', [
            'fulfilment_method' => 'drone',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['fulfilment_method']);
    }

    public function test_real_dpd_failure_identifies_the_missing_account_connection(): void
    {
        config(['services.shipping.mock' => false, 'services.shipping.carriers.dpd.key' => '', 'services.shipping.carriers.dpd.secret' => '']);
        Http::preventStrayRequests();
        Log::spy();
        $product = Product::factory()->create([
            'shipping_class' => 'standard', 'is_divider_bar' => false,
            'shipping_weight_kg' => 2, 'shipping_length_cm' => 30,
            'shipping_width_cm' => 20, 'shipping_height_cm' => 10,
        ]);

        $this->postJson('/api/v1/shipping/options', [
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertExactJson([
            'message' => 'The DPD delivery account is not configured. Please contact us for a delivery quote or choose click & collect.',
            'code' => 'dpd_credentials_missing', 'carrier' => 'dpd',
        ]);

        Log::shouldHaveReceived('warning')->once()->with('Delivery quote unavailable.', [
            'reason' => 'dpd_credentials_missing', 'carrier' => 'dpd', 'product_ids' => [$product->id],
        ]);
        Http::assertNothingSent();
    }

    public function test_missing_product_measurements_identify_the_affected_item(): void
    {
        $product = Product::factory()->create([
            'name' => 'Extraction canopy', 'shipping_class' => 'freight',
            'is_divider_bar' => false, 'shipping_weight_kg' => 0,
            'shipping_length_cm' => 0, 'shipping_width_cm' => 0, 'shipping_height_cm' => 0,
        ]);

        $this->postJson('/api/v1/shipping/options', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'shipping_measurements_missing')
            ->assertJsonPath('carrier', 'palletways')
            ->assertJsonPath('message', 'The weight and dimensions for "Extraction canopy" need to be confirmed before pallet delivery can be priced. Please contact us for a delivery quote.');
    }

    public function test_unavailable_product_is_distinct_from_a_carrier_failure(): void
    {
        $this->postJson('/api/v1/shipping/options', [
            'items' => [['product_id' => 999999, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonPath('code', 'shipping_product_unavailable')
            ->assertJsonPath('carrier', null);
    }

    public function test_unexpected_errors_do_not_expose_private_provider_data(): void
    {
        Log::spy();
        $private = 'secret-key-123 https://carrier.invalid?apikey=private account=98765';
        $this->mock(ShippingManager::class, function ($mock) use ($private) {
            $mock->shouldReceive('quoteOptions')->once()->andThrow(new RuntimeException($private));
        });

        $response = $this->postJson('/api/v1/shipping/options', [
            'items' => [['product_id' => 1, 'quantity' => 1]],
        ])->assertUnprocessable()->assertExactJson([
            'message' => 'An unexpected error prevented us from calculating delivery. Please try again or contact us for a delivery quote.',
            'code' => 'shipping_quote_failed', 'carrier' => null,
        ]);

        $this->assertStringNotContainsString($private, $response->getContent());
        Log::shouldHaveReceived('error')->once()->with('Unexpected delivery quote failure.', \Mockery::on(
            fn (array $context) => $context['reason'] === 'shipping_quote_failed'
                && $context['exception_class'] === RuntimeException::class
                && ! str_contains(json_encode($context), $private)
                && ! isset($context['exception']) && ! isset($context['message'])
        ));
    }

    public function test_quote_storage_failures_also_return_the_safe_shipping_warning(): void
    {
        $this->mock(ShippingManager::class, function ($mock) {
            $mock->shouldReceive('quoteOptions')->once()->andReturn([['rate' => 10]]);
        });
        $this->mock(ShippingQuoteStore::class, function ($mock) {
            $mock->shouldReceive('issue')->once()->andThrow(new RuntimeException('private cache connection details'));
        });

        $response = $this->postJson('/api/v1/shipping/options', [
            'items' => [['product_id' => 1, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonPath('code', 'shipping_quote_failed');
        $this->assertStringNotContainsString('private cache connection details', $response->getContent());
    }
}
