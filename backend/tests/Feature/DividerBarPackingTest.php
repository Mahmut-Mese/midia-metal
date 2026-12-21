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
            'half full' => [10, [10]],
            'full' => [20, [20]],
            'first split' => [21, [11, 10]],
            'two partial cartons' => [25, [13, 12]],
            'two full cartons' => [40, [20, 20]],
            'third carton' => [41, [14, 14, 13]],
            'bulk order' => [50, [17, 17, 16]],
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
            ['product_id' => $bar->id, 'quantity' => 20, 'selected_variants' => $size],
            ['product_id' => $bar->id, 'quantity' => 30, 'selected_variants' => $size],
        ]);

        $this->assertEquals([
            ['quantity' => 2, 'lengthCm' => 260, 'widthCm' => 15, 'heightCm' => 10, 'weightKg' => 19],
            ['quantity' => 1, 'lengthCm' => 260, 'widthCm' => 15, 'heightCm' => 10, 'weightKg' => 18],
        ], app(TuffnellsGateway::class)->consignmentItems($plan['parcels']));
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
            'items' => [['product_id' => $this->bar()->id, 'quantity' => 999]],
        ])->assertUnprocessable()->assertJsonPath('code', 'tuffnells_consignment_limit');
    }
}
