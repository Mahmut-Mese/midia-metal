<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use App\Shipping\ParcelBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CarrierRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.shipping.packaging.padding_cm' => 1,
            'services.shipping.packaging.tare_weight_kg' => 0.15,
            'services.shipping.carriers.fedex.limits' => [
                'max_weight_kg' => 68, 'max_length_cm' => 274, 'max_length_plus_girth_cm' => 330,
            ],
        ]);
    }

    private function product(array $attributes = []): Product
    {
        return Product::factory()->create(array_replace([
            'shipping_weight_kg' => 2,
            'shipping_length_cm' => 30,
            'shipping_width_cm' => 20,
            'shipping_height_cm' => 10,
            'shipping_class' => 'standard',
            'is_divider_bar' => false,
        ], $attributes));
    }

    private function plan(Product $product, int $quantity = 1, ?array $selections = null): array
    {
        return app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $product->id, 'quantity' => $quantity, 'selected_variants' => $selections],
        ]);
    }

    #[DataProvider('dpdBoundaries')]
    public function test_dpd_limits_apply_to_the_final_package(array $profile, string $expectedCarrier): void
    {
        $parcel = $this->plan($this->product($profile))['parcels'][0];

        $this->assertSame($expectedCarrier, $parcel['carrier']);
        $this->assertSame('kg', $parcel['mass_unit']);
        $this->assertSame('cm', $parcel['distance_unit']);
    }

    public static function dpdBoundaries(): array
    {
        return [
            'weight inclusive' => [['shipping_weight_kg' => 29.85], 'dpd'],
            'weight exceeded by packaging' => [['shipping_weight_kg' => 29.851], 'palletways'],
            '100 cm packed' => [['shipping_length_cm' => 98], 'dpd'],
            'padding takes length over 100 cm' => [['shipping_length_cm' => 98.01], 'fedex'],
            'longest edge is width' => [['shipping_width_cm' => 98.01], 'fedex'],
            'long but explicitly pallet freight' => [['shipping_length_cm' => 110, 'shipping_class' => 'freight'], 'palletways'],
            'FedEx maximum length and girth inclusive' => [['shipping_length_cm' => 272, 'shipping_width_cm' => 12, 'shipping_height_cm' => 12], 'fedex'],
            'exceeds FedEx length' => [['shipping_length_cm' => 272.01, 'shipping_width_cm' => 3, 'shipping_height_cm' => 3], 'palletways'],
            'rounding FedEx dimensions takes girth over limit' => [['shipping_length_cm' => 271.1, 'shipping_width_cm' => 12.1, 'shipping_height_cm' => 11.8], 'palletways'],
            'long but exceeds FedEx weight after packing' => [['shipping_length_cm' => 110, 'shipping_weight_kg' => 67.851], 'palletways'],
        ];
    }

    public function test_routing_respects_configured_dpd_length_sum_and_girth_limits(): void
    {
        config(['services.shipping.carriers.dpd.limits' => [
            'max_weight_kg' => 30, 'max_length_cm' => 90, 'max_dimension_sum_cm' => 270, 'max_dimensions_cm' => null,
        ]]);
        $product = $this->product(['shipping_length_cm' => 88]);
        $this->assertSame('dpd', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['shipping_length_cm' => 88.01]);
        $this->assertSame('fedex', $this->plan($product)['parcels'][0]['carrier']);

        config(['services.shipping.carriers.dpd.limits.max_length_cm' => 200]);
        $product->update(['shipping_length_cm' => 99]);
        $this->assertSame('fedex', $this->plan($product)['parcels'][0]['carrier']);

        $product->update(['shipping_length_cm' => 96, 'shipping_width_cm' => 86, 'shipping_height_cm' => 82]);
        $this->assertSame('dpd', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['shipping_height_cm' => 82.01]);
        $this->assertSame('palletways', $this->plan($product)['parcels'][0]['carrier']);

        config(['services.shipping.carriers.dpd.limits.max_length_plus_girth_cm' => 300]);
        $product->update(['shipping_length_cm' => 96, 'shipping_width_cm' => 48.5, 'shipping_height_cm' => 48.5]);
        $this->assertSame('dpd', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['shipping_length_cm' => 96.01]);
        $this->assertSame('palletways', $this->plan($product)['parcels'][0]['carrier']);
    }

    public function test_account_dimensions_accept_rotated_boxes_and_route_oversized_boxes_to_palletways(): void
    {
        config(['services.shipping.carriers.dpd.limits' => [
            'max_weight_kg' => 30, 'max_length_cm' => 100, 'max_dimensions_cm' => [100, 60, 70],
        ]]);
        $product = $this->product(['shipping_length_cm' => 58, 'shipping_width_cm' => 98, 'shipping_height_cm' => 68]);
        $this->assertSame('dpd', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['shipping_length_cm' => 58.01]);
        $this->assertSame('palletways', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['shipping_length_cm' => 58, 'shipping_height_cm' => 68.01]);
        $this->assertSame('palletways', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['shipping_height_cm' => 68, 'shipping_width_cm' => 98.01]);
        $this->assertSame('palletways', $this->plan($product)['parcels'][0]['carrier']);
    }

    public function test_packable_quantity_splits_into_dpd_parcels_instead_of_becoming_pallet_freight(): void
    {
        $plan = $this->plan($this->product(['shipping_weight_kg' => 15]), 2);

        $this->assertCount(2, $plan['parcels']);
        $this->assertSame(['dpd', 'dpd'], array_column($plan['parcels'], 'carrier'));
        $this->assertNull($plan['freight_plan']);
        $this->assertSame(30.3, $plan['parcel_summary']['total_weight_kg']);
    }

    public function test_small_items_still_combine_and_ships_separately_is_preserved(): void
    {
        $product = $this->product();
        $combined = $this->plan($product, 2);
        $this->assertCount(1, $combined['parcels']);
        $this->assertSame(2, $combined['parcels'][0]['items'][0]['quantity']);

        $product->update(['ships_separately' => true]);
        $separate = $this->plan($product, 2);
        $this->assertCount(2, $separate['parcels']);
        $this->assertTrue($separate['parcel_summary']['contains_separate_parcels']);
    }

    public function test_divider_bars_use_fedex_even_when_they_exceed_dpd_or_have_a_freight_class(): void
    {
        $plan = $this->plan($this->product([
            'is_divider_bar' => true, 'shipping_class' => 'freight',
            'shipping_length_cm' => 270, 'shipping_width_cm' => 10, 'shipping_height_cm' => 10,
        ]));

        $this->assertSame('fedex', $plan['parcels'][0]['carrier']);
        $this->assertNull($plan['freight_plan']);
    }

    public function test_divider_bars_over_fedex_limits_require_a_quote_without_falling_back_to_palletways(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('divider bar exceeds the FedEx parcel limits');
        $this->plan($this->product(['is_divider_bar' => true, 'shipping_weight_kg' => 68]));
    }

    public function test_divider_quantity_splits_at_fedex_limits(): void
    {
        $plan = $this->plan($this->product(['is_divider_bar' => true, 'shipping_weight_kg' => 35]), 2);
        $this->assertSame(['fedex', 'fedex'], array_column($plan['parcels'], 'carrier'));
    }

    public function test_automatic_fedex_parcels_split_at_the_girth_limit_and_pack_apart_from_dividers(): void
    {
        $rail = $this->product(['shipping_length_cm' => 240, 'shipping_width_cm' => 20, 'shipping_height_cm' => 11]);
        $divider = $this->product(['is_divider_bar' => true, 'shipping_length_cm' => 120, 'shipping_width_cm' => 2, 'shipping_height_cm' => 2]);
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $rail->id, 'quantity' => 2],
            ['product_id' => $divider->id, 'quantity' => 1],
        ]);

        $this->assertSame(['fedex', 'fedex', 'fedex'], array_column($plan['parcels'], 'carrier'));
        $this->assertNull($plan['freight_plan']);
        foreach ($plan['parcels'] as $parcel) {
            $this->assertCount(1, $parcel['items']);
            $this->assertSame(1, $parcel['items'][0]['quantity']);
        }
    }

    public function test_a_long_item_with_a_missing_measurement_requires_a_quote(): void
    {
        $product = $this->product(['shipping_length_cm' => 210, 'shipping_width_cm' => 0]);
        $this->postJson('/api/v1/shipping/options', [
            'shipping_postcode' => 'IG6 3UG',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonPath('carrier', 'fedex')
            ->assertJsonPath('code', 'shipping_measurements_missing')
            ->assertJsonMissingPath('options.0');
    }

    public function test_mixed_orders_keep_all_three_carriers_separate(): void
    {
        $ordinary = $this->product();
        $divider = $this->product(['is_divider_bar' => true]);
        $freight = $this->product(['shipping_class' => 'freight', 'freight_delivery_price' => 150]);
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $ordinary->id, 'quantity' => 2],
            ['product_id' => $divider->id, 'quantity' => 1],
            ['product_id' => $freight->id, 'quantity' => 1],
        ]);
        $parcels = collect($plan['parcels'])->keyBy('carrier');

        $this->assertCount(3, $parcels);
        foreach (['dpd' => $ordinary, 'fedex' => $divider, 'palletways' => $freight] as $carrier => $product) {
            $this->assertSame([$product->id], array_column($parcels[$carrier]['items'], 'product_id'));
        }
        $this->assertSame($freight->id, $plan['freight_plan']['items'][0]['product_id']);
        $this->assertSame(1, $plan['freight_plan']['items'][0]['quantity']);
        $this->assertArrayNotHasKey('flat_rate', $plan['freight_plan']);
    }

    public function test_pallets_retain_dimensions_and_routing_does_not_require_a_manual_price(): void
    {
        $plan = $this->plan($this->product(['shipping_class' => 'freight', 'freight_delivery_price' => null]), 2);
        $this->assertCount(2, $plan['parcels']);
        $this->assertSame(['palletways', 'palletways'], array_column($plan['parcels'], 'carrier'));
        $this->assertSame(32.0, $plan['parcels'][0]['length']);
        $this->assertSame(22.15, $plan['parcels'][0]['weight']);
        $this->assertSame(27.0, $plan['parcels'][0]['height']);
        $this->assertArrayNotHasKey('flat_rate', $plan['freight_plan']);
        $this->assertArrayNotHasKey('freight_delivery_price', $plan['freight_plan']['items'][0]);
        $this->assertSame(2, $plan['freight_plan']['items'][0]['quantity']);
    }

    public function test_customer_supplied_shipping_values_cannot_override_a_stored_variant(): void
    {
        $product = $this->product(['variants' => [
            ['option' => 'Size', 'value' => 'Heavy', 'shipping_weight_kg' => 40, 'shipping_length_cm' => 80, 'shipping_class' => 'freight', 'ships_separately' => true],
            ['option' => 'Size', 'value' => 'Light', 'shipping_weight_kg' => 1],
        ]]);
        $plan = $this->plan($product, 1, ['Size' => [
            'value' => 'Heavy', 'shipping_weight_kg' => 1, 'shipping_length_cm' => 2,
            'shipping_width_cm' => 2, 'shipping_height_cm' => 2,
            'shipping_class' => 'standard', 'ships_separately' => false, 'is_divider_bar' => true,
        ]]);

        $this->assertSame('palletways', $plan['parcels'][0]['carrier']);
        $this->assertSame(60.15, $plan['parcels'][0]['weight']);
        $this->assertSame(82.0, $plan['parcels'][0]['length']);
        $this->assertTrue($plan['parcels'][0]['ships_separately']);
    }

    public function test_combination_variants_use_the_saved_shipping_profile(): void
    {
        $product = $this->product([
            'variant_mode' => 'combination', 'variant_options' => ['Size'],
            'variants' => [
                ['attributes' => ['Size' => 'Long'], 'shipping_length_cm' => 210],
                ['attributes' => ['Size' => 'Short'], 'shipping_length_cm' => 30],
            ],
        ]);
        $plan = $this->plan($product, 1, ['Size' => ['value' => 'Long', 'shipping_length_cm' => 1]]);
        $this->assertSame('fedex', $plan['parcels'][0]['carrier']);
        $this->assertSame(212.0, $plan['parcels'][0]['length']);
    }

    public function test_product_shipping_restrictions_cannot_be_weakened_by_variant_defaults(): void
    {
        $product = $this->product([
            'ships_separately' => true,
            'variants' => [['option' => 'Size', 'value' => 'Standard', 'shipping_class' => 'standard', 'ships_separately' => false]],
        ]);
        $plan = $this->plan($product, 2);
        $this->assertCount(2, $plan['parcels']);
        $this->assertSame(['dpd', 'dpd'], array_column($plan['parcels'], 'carrier'));
        $this->assertSame([true, true], array_column($plan['parcels'], 'ships_separately'));

        $product->update(['shipping_class' => 'freight']);
        $this->assertSame('palletways', $this->plan($product)['parcels'][0]['carrier']);
        $product->update(['is_divider_bar' => true]);
        $this->assertSame('fedex', $this->plan($product)['parcels'][0]['carrier']);
    }

    public function test_admin_can_save_and_change_explicit_divider_classification(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $payload = ['name' => 'Divider', 'price_on_request' => true, 'variants' => [], 'is_divider_bar' => true];
        $created = $this->postJson('/api/admin/products', $payload)->assertCreated()->assertJsonPath('is_divider_bar', true);
        $this->putJson('/api/admin/products/'.$created->json('id'), array_replace($payload, ['is_divider_bar' => false]))
            ->assertOk()->assertJsonPath('is_divider_bar', false);
        $this->assertFalse(Product::findOrFail($created->json('id'))->is_divider_bar);
    }
}
