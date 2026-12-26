<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminQuantityPriceTiersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function payload(): array
    {
        return [
            'product_code' => 'QTY-01', 'name' => 'Quantity priced product', 'price' => '£12.00',
            'active' => true, 'featured' => true,
            'variants' => [['option' => 'Size', 'value' => 'Standard', 'price' => '£12.00']],
        ];
    }

    private function assertTiers(array $expected, TestResponse $response, string $path = 'quantity_price_tiers'): void
    {
        // MySQL reorders JSON object keys; tier order and scalar types still matter.
        $sortKeys = static function (array $tier): array {
            ksort($tier);

            return $tier;
        };
        $actual = $response->json($path);
        $this->assertIsArray($actual);
        $this->assertSame(array_map($sortKeys, $expected), array_map($sortKeys, $actual));
    }

    public function test_admin_can_save_sorted_tiers_and_the_public_api_exposes_them(): void
    {
        $response = $this->postJson('/api/admin/products', $this->payload() + [
            'quantity_price_tiers' => [
                ['min_quantity' => '100', 'price' => '6.00'],
                ['min_quantity' => 50, 'max_quantity' => 50, 'price' => 8],
                ['min_quantity' => 1, 'max_quantity' => 49, 'price' => 10],
                ['min_quantity' => 51, 'max_quantity' => 99, 'price' => 7],
            ],
        ])->assertCreated();

        $expected = [
            ['min_quantity' => 1, 'max_quantity' => 49, 'price' => 10],
            ['min_quantity' => 50, 'max_quantity' => 50, 'price' => 8],
            ['min_quantity' => 51, 'max_quantity' => 99, 'price' => 7],
            ['min_quantity' => 100, 'max_quantity' => null, 'price' => 6],
        ];
        $product = Product::findOrFail($response->json('id'));
        $this->assertEquals($expected, $product->quantity_price_tiers);
        $this->assertTiers($expected, $this->getJson('/api/admin/products/'.$product->id)->assertOk());
        $this->assertTiers($expected, $this->getJson('/api/v1/products/'.$product->slug)->assertOk());
        $this->assertTiers($expected, $this->getJson('/api/v1/products')->assertOk(), 'data.0.quantity_price_tiers');
        $this->assertTiers($expected, $this->getJson('/api/v1/products/featured')->assertOk(), '0.quantity_price_tiers');
        $this->assertTiers($expected, $this->postJson('/api/admin/products/'.$product->id.'/duplicate')->assertCreated());
    }

    public function test_admin_can_update_and_remove_tiers_without_affecting_older_payloads(): void
    {
        $product = Product::factory()->create();
        $tiers = [['min_quantity' => 50, 'max_quantity' => null, 'price' => 8.25]];
        $path = '/api/admin/products/'.$product->id;
        $this->assertTiers($tiers, $this->putJson($path, $this->payload() + ['quantity_price_tiers' => $tiers])->assertOk());
        $this->assertTiers($tiers, $this->putJson($path, $this->payload())->assertOk());
        $this->putJson($path, $this->payload() + ['quantity_price_tiers' => []])
            ->assertOk()->assertJsonPath('quantity_price_tiers', []);
        $this->putJson($path, $this->payload() + ['quantity_price_tiers' => $tiers])->assertOk();
        $this->putJson($path, $this->payload() + ['quantity_price_tiers' => null])
            ->assertOk()->assertJsonPath('quantity_price_tiers', []);
        $this->assertSame([], $product->fresh()->quantity_price_tiers);
    }

    public function test_gaps_and_zero_prices_are_allowed(): void
    {
        $this->postJson('/api/admin/products', $this->payload() + [
            'quantity_price_tiers' => [
                ['min_quantity' => 10, 'max_quantity' => 20, 'price' => 0],
                ['min_quantity' => 30, 'max_quantity' => null, 'price' => 1.25],
            ],
        ])->assertCreated()->assertJsonPath('quantity_price_tiers.0.price', 0);
    }

    #[DataProvider('invalidTiers')]
    public function test_invalid_tiers_are_rejected(array $tiers, string $field): void
    {
        $this->postJson('/api/admin/products', $this->payload() + ['quantity_price_tiers' => $tiers])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('products', 0);
    }

    public static function invalidTiers(): array
    {
        return [
            'zero minimum' => [[['min_quantity' => 0, 'max_quantity' => 10, 'price' => 10]], 'quantity_price_tiers.0.min_quantity'],
            'fractional quantity' => [[['min_quantity' => 1.5, 'price' => 10]], 'quantity_price_tiers.0.min_quantity'],
            'excess quantity' => [[['min_quantity' => 1000, 'price' => 10]], 'quantity_price_tiers.0.min_quantity'],
            'missing minimum' => [[['price' => 10]], 'quantity_price_tiers.0.min_quantity'],
            'inverted bounds' => [[['min_quantity' => 50, 'max_quantity' => 49, 'price' => 10]], 'quantity_price_tiers.0.max_quantity'],
            'negative price' => [[['min_quantity' => 1, 'price' => -1]], 'quantity_price_tiers.0.price'],
            'fractional penny' => [[['min_quantity' => 1, 'price' => '1.001']], 'quantity_price_tiers.0.price'],
            'missing price' => [[['min_quantity' => 1]], 'quantity_price_tiers.0.price'],
            'formatted price' => [[['min_quantity' => 1, 'price' => '£10.00']], 'quantity_price_tiers.0.price'],
            'invalid row' => [['not a tier'], 'quantity_price_tiers.0'],
            'overlapping endpoints' => [[
                ['min_quantity' => 1, 'max_quantity' => 50, 'price' => 10],
                ['min_quantity' => 50, 'max_quantity' => 99, 'price' => 8],
            ], 'quantity_price_tiers.1.min_quantity'],
            'open ended overlap' => [[
                ['min_quantity' => 100, 'price' => 6],
                ['min_quantity' => 50, 'price' => 8],
            ], 'quantity_price_tiers.0.min_quantity'],
            'duplicate exact quantity' => [[
                ['min_quantity' => 50, 'max_quantity' => 50, 'price' => 8],
                ['min_quantity' => 50, 'max_quantity' => 50, 'price' => 7],
            ], 'quantity_price_tiers.1.min_quantity'],
        ];
    }
}
