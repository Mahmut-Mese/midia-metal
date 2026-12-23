<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Shipping\ParcelBuilder;
use App\Shipping\TuffnellsGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DividerBarPackingTest extends TestCase
{
    use RefreshDatabase;

    private function bar(bool $divider = true): Product
    {
        return Product::factory()->create([
            'is_divider_bar' => $divider,
            'shipping_length_cm' => 250,
            'shipping_width_cm' => 3,
            'shipping_height_cm' => 0.09,
            'shipping_weight_kg' => 1,
            'shipping_class' => 'standard',
            'ships_separately' => false,
        ]);
    }

    public static function cartonLoads(): array
    {
        return [
            'single' => [1, [1]],
            'partial' => [5, [5]],
            'above old cap' => [21, [21]],
            'bulk order' => [30, [30]],
            'full' => [147, [147]],
            'first split' => [148, [74, 74]],
            'uneven split' => [149, [75, 74]],
            'two full cartons' => [294, [147, 147]],
            'third carton' => [295, [99, 98, 98]],
            'exactly 1000 kg packed' => [986, [141, 141, 141, 141, 141, 141, 140]],
        ];
    }

    #[DataProvider('cartonLoads')]
    public function test_checkout_and_order_use_the_same_balanced_cartons(int $quantity, array $loads): void
    {
        $bar = $this->bar();
        $builder = app(ParcelBuilder::class);
        $plan = $builder->buildForCheckoutItems([['product_id' => $bar->id, 'quantity' => $quantity]]);

        $order = Order::factory()->create();
        OrderItem::factory()->forProduct($bar)->create(['order_id' => $order->id, 'quantity' => $quantity]);
        $this->assertSame($plan, $builder->buildForOrder($order));
        $this->assertNull($plan['freight_plan']);
        $this->assertCount(count($loads), $plan['parcels']);
        $this->assertSame(count($loads), $plan['parcel_summary']['parcel_count']);
        $this->assertEquals($quantity + 2 * count($loads), $plan['parcel_summary']['total_weight_kg']);

        foreach ($loads as $index => $load) {
            $parcel = $plan['parcels'][$index];
            $this->assertSame('tuffnells', $parcel['carrier']);
            $this->assertSame('parcel_'.($index + 1), $parcel['reference']);
            $this->assertEquals([260, 15, 10], [$parcel['length'], $parcel['width'], $parcel['height']]);
            $this->assertEquals($load + 2, $parcel['weight']);
            $this->assertSame([$bar->id], array_column($parcel['items'], 'product_id'));
            $this->assertSame($load, $parcel['items'][0]['quantity']);
        }
    }

    public function test_split_lines_of_the_same_sku_are_balanced_before_grouping_for_tuffnells(): void
    {
        $bar = $this->bar();
        $bar->update(['variants' => [[
            'option' => 'Size', 'value' => '2500 mm', 'shipping_weight_kg' => null,
            'shipping_length_cm' => 250, 'shipping_width_cm' => 3, 'shipping_height_cm' => 0.09,
        ]]]);
        $size = ['Size' => ['value' => '2500 mm']];
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $bar->id, 'quantity' => 147, 'selected_variants' => $size],
            ['product_id' => $bar->id, 'quantity' => 148, 'selected_variants' => $size],
        ]);

        $this->assertEquals([
            ['quantity' => 1, 'lengthCm' => 260, 'widthCm' => 15, 'heightCm' => 10, 'weightKg' => 101],
            ['quantity' => 2, 'lengthCm' => 260, 'widthCm' => 15, 'heightCm' => 10, 'weightKg' => 100],
        ], app(TuffnellsGateway::class)->consignmentItems($plan['parcels']));
    }

    public function test_heavier_bars_split_at_the_packed_weight_limit(): void
    {
        $bar = $this->bar();
        $bar->update(['shipping_weight_kg' => 2]);
        $builder = app(ParcelBuilder::class);
        $full = $builder->buildForCheckoutItems([['product_id' => $bar->id, 'quantity' => 74]]);
        $split = $builder->buildForCheckoutItems([['product_id' => $bar->id, 'quantity' => 75]]);

        $this->assertEquals([150], array_column($full['parcels'], 'weight'));
        $this->assertEquals([78, 76], array_column($split['parcels'], 'weight'));
    }

    public function test_a_single_bar_that_exceeds_the_limit_with_packaging_cannot_be_quoted(): void
    {
        $bar = $this->bar();
        $bar->update(['shipping_weight_kg' => 149]);

        $this->postJson('/api/v1/shipping/options', [
            'shipping_postcode' => 'B1 1BB',
            'items' => [['product_id' => $bar->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonPath('code', 'tuffnells_measurements_invalid');
    }

    public function test_similar_unflagged_products_keep_their_normal_packaging_and_cannot_share_a_divider_carton(): void
    {
        config(['services.shipping.packaging.padding_cm' => 1, 'services.shipping.packaging.tare_weight_kg' => 0.15]);
        $divider = $this->bar();
        $other = $this->bar(false);
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([
            ['product_id' => $other->id, 'quantity' => 2],
            ['product_id' => $divider->id, 'quantity' => 5],
        ]);

        $this->assertCount(2, $plan['parcels']);
        $parcels = collect($plan['parcels'])->keyBy('items.0.product_id');
        $this->assertEquals(7, $parcels[$divider->id]['weight']);
        $ordinary = $parcels[$other->id];
        $this->assertSame('tuffnells', $ordinary['carrier']);
        $this->assertEquals([252, 5, 4, 2.15], [
            $ordinary['length'], $ordinary['width'], $ordinary['height'], $ordinary['weight'],
        ]);
    }

    public function test_separate_packing_and_catalogue_weight_override_the_standard_bundle(): void
    {
        $bar = $this->bar();
        $bar->update(['ships_separately' => true, 'shipping_weight_kg' => 1.125]);
        $plan = app(ParcelBuilder::class)->buildForCheckoutItems([['product_id' => $bar->id, 'quantity' => 2]]);

        $this->assertSame([3.125, 3.125], array_column($plan['parcels'], 'weight'));
        $this->assertTrue($plan['parcel_summary']['contains_separate_parcels']);
    }

    public function test_an_overweight_divider_consignment_stops_before_pricing(): void
    {
        $this->postJson('/api/v1/shipping/options', [
            'shipping_postcode' => 'B1 1BB',
            'items' => [['product_id' => $this->bar()->id, 'quantity' => 987]],
        ])->assertUnprocessable()->assertJsonPath('code', 'tuffnells_consignment_limit');
    }
}
