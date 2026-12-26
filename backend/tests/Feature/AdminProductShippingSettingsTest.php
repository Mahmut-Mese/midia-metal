<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminProductShippingSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function payload(string $mode): array
    {
        return [
            'product_code' => 'SHIP-01', 'name' => 'Shipping settings product', 'price' => '£25.00', 'active' => true,
            'variant_mode' => $mode, 'variant_options' => $mode === 'combination' ? ['Finish'] : null,
            'variants' => [[
                ...($mode === 'combination' ? ['attributes' => ['Finish' => 'Brushed']] : ['option' => 'Size', 'value' => 'Default']),
                'price' => '£25.00', 'stock' => null,
                'shipping_weight_kg' => 1.5, 'shipping_length_cm' => 30, 'shipping_width_cm' => 20, 'shipping_height_cm' => 10,
                'shipping_class' => 'standard', 'ships_separately' => false,
            ]],
        ];
    }

    public static function modes(): array
    {
        return ['legacy' => ['legacy'], 'combination' => ['combination']];
    }

    #[DataProvider('modes')]
    public function test_explicit_product_shipping_settings_survive_create_update_and_reopen(string $mode): void
    {
        $base = [
            'shipping_weight_kg' => 9.25, 'shipping_length_cm' => 66.0, 'shipping_width_cm' => 42.0, 'shipping_height_cm' => 28.0,
            'shipping_class' => 'freight', 'ships_separately' => true,
        ];
        $payload = array_merge($this->payload($mode), $base);
        $created = $this->postJson('/api/admin/products', $payload)->assertCreated();
        $id = $created->json('id');
        $product = Product::findOrFail($id);
        foreach ($base as $key => $expected) {
            $this->assertSame($expected, $product->{$key}, $key.' must not inherit the variant when explicitly supplied.');
        }
        $this->assertSame('standard', $product->variants[0]['shipping_class']);
        $this->assertFalse($product->variants[0]['ships_separately']);

        // False and standard must be just as explicit as true and freight.
        $payload['shipping_class'] = 'standard';
        $payload['ships_separately'] = false;
        $payload['shipping_weight_kg'] = 3.25;
        $payload['variants'][0]['shipping_class'] = 'freight';
        $payload['variants'][0]['ships_separately'] = true;
        $payload['variants'][0]['shipping_weight_kg'] = 50;
        $this->putJson('/api/admin/products/'.$id, $payload)->assertOk();
        $this->getJson('/api/admin/products/'.$id)->assertOk()
            ->assertJsonPath('shipping_class', 'standard')->assertJsonPath('ships_separately', false)
            ->assertJsonPath('shipping_weight_kg', 3.25)
            ->assertJsonPath('variants.0.shipping_class', 'freight')->assertJsonPath('variants.0.ships_separately', true);
        foreach (['shipping_length_cm', 'shipping_width_cm', 'shipping_height_cm'] as $key) {
            $this->assertSame($base[$key], $product->fresh()->{$key});
        }
    }

    #[DataProvider('modes')]
    public function test_only_omitted_product_shipping_fields_inherit_the_primary_variant(string $mode): void
    {
        $payload = $this->payload($mode);
        $payload['shipping_width_cm'] = 37.0;
        $payload['variants'][0]['shipping_class'] = 'freight';
        $payload['variants'][0]['ships_separately'] = true;
        $payload['variants'][0]['shipping_length_cm'] = 65;
        $created = $this->postJson('/api/admin/products', $payload)->assertCreated();
        $product = Product::findOrFail($created->json('id'));
        $this->assertSame(1.5, $product->shipping_weight_kg);
        $this->assertSame(65.0, $product->shipping_length_cm);
        $this->assertSame(37.0, $product->shipping_width_cm);
        $this->assertSame(10.0, $product->shipping_height_cm);
        $this->assertSame('freight', $product->shipping_class);
        $this->assertTrue($product->ships_separately);
    }

    #[DataProvider('modes')]
    public function test_explicit_null_fields_keep_existing_product_values_instead_of_inheriting_changed_variants(string $mode): void
    {
        $payload = array_merge($this->payload($mode), ['shipping_weight_kg' => 8.5, 'shipping_class' => 'freight', 'ships_separately' => true]);
        $created = $this->postJson('/api/admin/products', $payload)->assertCreated();
        $payload['shipping_weight_kg'] = null;
        $payload['shipping_class'] = null;
        $payload['ships_separately'] = null;
        $payload['variants'][0]['shipping_weight_kg'] = 4;
        $this->putJson('/api/admin/products/'.$created->json('id'), $payload)->assertOk()
            ->assertJsonPath('shipping_weight_kg', 8.5)->assertJsonPath('shipping_class', 'freight')->assertJsonPath('ships_separately', true);
    }
}
