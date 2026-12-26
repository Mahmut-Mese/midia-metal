<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Product;
use App\Shipping\CarrierRoutingPolicy;
use App\Shipping\ParcelBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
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
            'services.shipping.carriers.tuffnells.limits' => [
                'max_weight_kg' => 150, 'max_dimensions_cm' => [650, 300, 300],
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
        ], $attributes));
    }

    private function plan(Product $product, int $quantity = 1, ?array $selections = null): array
    {
        return app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $product->id, 'quantity' => $quantity, 'selected_variants' => $selections],
        ]);
    }

    #[DataProvider('parcelBoundaries')]
    public function test_carrier_limits_apply_to_the_final_package(array $profile, string $expectedCarrier): void
    {
        $parcel = $this->plan($this->product($profile))['parcels'][0];

        $this->assertSame($expectedCarrier, $parcel['carrier']);
        $this->assertSame('kg', $parcel['mass_unit']);
        $this->assertSame('cm', $parcel['distance_unit']);
    }

    public static function parcelBoundaries(): array
    {
        return [
            'weight inclusive' => [['shipping_weight_kg' => 29.85], 'dpd'],
            'weight exceeded by packaging' => [['shipping_weight_kg' => 29.851], 'palletways'],
            '100 cm packed' => [['shipping_length_cm' => 98], 'dpd'],
            'padding takes length over 100 cm' => [['shipping_length_cm' => 98.01], 'tuffnells'],
            'longest edge is width' => [['shipping_width_cm' => 98.01], 'tuffnells'],
            'long but explicitly pallet freight' => [['shipping_length_cm' => 110, 'shipping_class' => 'freight'], 'palletways'],
            'Tuffnells maximum length inclusive' => [['shipping_length_cm' => 648], 'tuffnells'],
            'exceeds Tuffnells length after padding' => [['shipping_length_cm' => 648.01], 'palletways'],
            'Tuffnells second side inclusive rotated' => [['shipping_width_cm' => 450, 'shipping_height_cm' => 298], 'tuffnells'],
            'exceeds Tuffnells second side rotated' => [['shipping_width_cm' => 450, 'shipping_height_cm' => 298.01], 'palletways'],
            'Tuffnells maximum weight inclusive' => [['shipping_length_cm' => 110, 'shipping_weight_kg' => 149.85], 'tuffnells'],
            'exceeds Tuffnells weight after packing' => [['shipping_length_cm' => 110, 'shipping_weight_kg' => 149.851], 'palletways'],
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
        $this->assertSame('tuffnells', $this->plan($product)['parcels'][0]['carrier']);

        config(['services.shipping.carriers.dpd.limits.max_length_cm' => 200]);
        $product->update(['shipping_length_cm' => 99]);
        $this->assertSame('tuffnells', $this->plan($product)['parcels'][0]['carrier']);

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

    public function test_rotated_boxes_use_tuffnells_only_when_longer_than_the_dpd_length_limit(): void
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
        $this->assertSame('tuffnells', $this->plan($product)['parcels'][0]['carrier']);
    }

    public function test_packable_quantity_splits_into_dpd_parcels_instead_of_becoming_pallet_freight(): void
    {
        $plan = $this->plan($this->product(['shipping_weight_kg' => 15]), 2);

        $this->assertCount(2, $plan['parcels']);
        $this->assertSame(['dpd', 'dpd'], array_column($plan['parcels'], 'carrier'));
        $this->assertNull($plan['freight_plan']);
        $this->assertSame(30.3, $plan['parcel_summary']['total_weight_kg']);
    }

    public function test_shared_dpd_parcels_split_only_above_the_standard_girth_limit(): void
    {
        // Two units with padding measure 40 × 50 × 50 cm, exactly 230 cm length plus girth.
        $product = $this->product(['shipping_length_cm' => 38, 'shipping_width_cm' => 48, 'shipping_height_cm' => 24]);
        $this->assertCount(1, $this->plan($product, 2)['parcels']);

        $product->update(['shipping_length_cm' => 38.01]);
        $split = $this->plan($product, 2);
        $this->assertSame(['dpd', 'dpd'], array_column($split['parcels'], 'carrier'));
        $this->assertSame(4.3, $split['parcel_summary']['total_weight_kg']);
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

    #[DataProvider('dividerProfiles')]
    public function test_legacy_divider_flag_does_not_override_normal_routing(array $profile, string $expectedCarrier): void
    {
        $product = $this->product(['is_divider_bar' => true, ...$profile]);
        $this->assertTrue((bool) $product->fresh()->getRawOriginal('is_divider_bar'));

        $this->assertSame($expectedCarrier, $this->plan($product)['parcels'][0]['carrier']);
    }

    public static function dividerProfiles(): array
    {
        return [
            'short bar' => [['shipping_length_cm' => 80], 'dpd'],
            'catalogue bar' => [['shipping_length_cm' => 250, 'shipping_width_cm' => 3, 'shipping_height_cm' => 0.09, 'shipping_weight_kg' => 1], 'tuffnells'],
            'explicit pallet delivery' => [['shipping_length_cm' => 110, 'shipping_class' => 'freight'], 'palletways'],
            'too heavy for Tuffnells' => [['shipping_length_cm' => 110, 'shipping_weight_kg' => 150], 'palletways'],
        ];
    }

    public function test_packed_divider_box_uses_tuffnells_and_unknown_carriers_are_rejected(): void
    {
        $routing = app(CarrierRoutingPolicy::class);
        $box = ['length' => 250, 'width' => 16, 'height' => 10, 'weight' => 31];

        $this->assertSame('tuffnells', $routing->route($box));
        $this->assertFalse($routing->accepts('unsupported', $box));
    }

    public function test_long_items_split_at_tuffnells_weight_limits(): void
    {
        $product = $this->product(['shipping_length_cm' => 250, 'shipping_weight_kg' => 75]);
        $plan = $this->plan($product, 2);
        $this->assertSame(['tuffnells', 'tuffnells'], array_column($plan['parcels'], 'carrier'));
        $this->assertSame(150.3, $plan['parcel_summary']['total_weight_kg']);

        $product->update(['shipping_weight_kg' => 74.925]);
        $combined = $this->plan($product, 2);
        $this->assertCount(1, $combined['parcels']);
        $this->assertSame(150.0, $combined['parcels'][0]['weight']);
    }

    public function test_tuffnells_bundles_split_at_the_second_side_limit_and_respect_separate_packing(): void
    {
        $rail = $this->product(['shipping_length_cm' => 400, 'shipping_width_cm' => 4, 'shipping_height_cm' => 149]);
        $combined = $this->plan($rail, 2);
        $this->assertCount(1, $combined['parcels']);
        $this->assertSame(300.0, $combined['parcels'][0]['height']);

        $rail->update(['shipping_height_cm' => 149.01]);
        $split = $this->plan($rail, 2);
        $this->assertSame(['tuffnells', 'tuffnells'], array_column($split['parcels'], 'carrier'));

        $rail->update(['shipping_height_cm' => 1, 'ships_separately' => true]);
        $this->assertCount(2, $this->plan($rail, 2)['parcels']);
    }

    public function test_dividers_can_share_tuffnells_parcels_with_other_long_items_within_packed_limits(): void
    {
        $rail = $this->product(['shipping_length_cm' => 240, 'shipping_width_cm' => 20, 'shipping_height_cm' => 11, 'shipping_weight_kg' => 80]);
        $divider = $this->product(['is_divider_bar' => true, 'shipping_length_cm' => 120, 'shipping_width_cm' => 2, 'shipping_height_cm' => 2]);
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $rail->id, 'quantity' => 2],
            ['product_id' => $divider->id, 'quantity' => 1],
        ]);

        $this->assertSame(['tuffnells', 'tuffnells'], array_column($plan['parcels'], 'carrier'));
        $this->assertNull($plan['freight_plan']);
        $this->assertSame([$rail->id, $divider->id], array_column($plan['parcels'][0]['items'], 'product_id'));
        $this->assertSame([$rail->id], array_column($plan['parcels'][1]['items'], 'product_id'));
    }

    public function test_a_long_item_with_a_missing_measurement_requires_a_quote(): void
    {
        $product = $this->product(['is_divider_bar' => true, 'shipping_length_cm' => 210, 'shipping_width_cm' => 0]);
        $this->postJson('/api/v1/shipping/options', [
            'shipping_postcode' => 'IG6 3UG',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonPath('carrier', 'tuffnells')
            ->assertJsonPath('code', 'shipping_measurements_missing')
            ->assertJsonMissingPath('options.0');
    }

    public function test_mixed_orders_keep_all_three_carriers_separate(): void
    {
        $ordinary = $this->product();
        $divider = $this->product(['shipping_length_cm' => 175]);
        $freight = $this->product(['shipping_class' => 'freight', 'freight_delivery_price' => 150]);
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $ordinary->id, 'quantity' => 2],
            ['product_id' => $divider->id, 'quantity' => 1],
            ['product_id' => $freight->id, 'quantity' => 1],
        ]);
        $parcels = collect($plan['parcels'])->keyBy('carrier');

        $this->assertCount(3, $parcels);
        foreach (['dpd' => $ordinary, 'tuffnells' => $divider, 'palletways' => $freight] as $carrier => $product) {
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
        $this->assertSame('tuffnells', $plan['parcels'][0]['carrier']);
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
    }

    public function test_admin_product_api_ignores_and_hides_legacy_divider_flag(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $payload = ['name' => 'Divider', 'product_code' => 'DIV-TEST', 'price_on_request' => true, 'variants' => [], 'is_divider_bar' => true];
        $created = $this->postJson('/api/admin/products', $payload)->assertCreated()->assertJsonMissingPath('is_divider_bar');
        $this->assertDatabaseHas('products', ['id' => $created->json('id'), 'is_divider_bar' => false]);

        $legacy = $this->product(['is_divider_bar' => true]);
        $this->putJson('/api/admin/products/'.$legacy->id, array_replace($payload, ['product_code' => 'DIV-LEGACY', 'is_divider_bar' => false, 'shipping_length_cm' => 80]))
            ->assertOk()->assertJsonMissingPath('is_divider_bar');
        $this->assertDatabaseHas('products', ['id' => $legacy->id, 'is_divider_bar' => true, 'shipping_length_cm' => 80]);
    }
}
