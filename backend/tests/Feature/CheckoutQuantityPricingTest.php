<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Services\StripeGateway;
use App\Support\CheckoutCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class CheckoutQuantityPricingTest extends TestCase
{
    use RefreshDatabase;

    private function tiers(): array
    {
        return [
            ['min_quantity' => 1, 'max_quantity' => 49, 'price' => 10],
            ['min_quantity' => 50, 'max_quantity' => 50, 'price' => 8],
            ['min_quantity' => 51, 'max_quantity' => 99, 'price' => 7],
            ['min_quantity' => 100, 'max_quantity' => null, 'price' => 6],
        ];
    }

    private function calculate(Product $product, int $quantity, ?array $selection = null): array
    {
        return app(CheckoutCalculator::class)->calculate([
            ['product_id' => $product->id, 'quantity' => $quantity, 'selected_variants' => $selection],
        ], null, 'click_collect');
    }

    public function test_each_inclusive_boundary_prices_every_piece_at_the_matching_rate(): void
    {
        $product = Product::factory()->create(['price' => '£12.00', 'quantity_price_tiers' => $this->tiers()]);
        foreach ([1 => 10, 49 => 10, 50 => 8, 51 => 7, 99 => 7, 100 => 6, 999 => 6] as $quantity => $price) {
            $totals = $this->calculate($product, $quantity);
            $this->assertSame((float) $price, $totals['items'][0]['unit_price']);
            $this->assertSame((float) ($quantity * $price), $totals['subtotal']);
            $this->assertSame($totals['subtotal'], $totals['total']);
        }
    }

    public function test_gaps_and_no_tiers_use_the_regular_price_and_zero_price_is_respected(): void
    {
        $product = Product::factory()->create(['price' => '£12.00', 'quantity_price_tiers' => [
            ['min_quantity' => 50, 'max_quantity' => 50, 'price' => 0],
        ]]);
        $this->assertSame(12.0, $this->calculate($product, 49)['items'][0]['unit_price']);
        $this->assertSame(0.0, $this->calculate($product, 50)['items'][0]['unit_price']);
        $this->assertSame(12.0, $this->calculate($product, 51)['items'][0]['unit_price']);
        foreach ([[], null] as $tiers) {
            $product->update(['quantity_price_tiers' => $tiers]);
            $this->assertSame(12.0, $this->calculate($product, 50)['items'][0]['unit_price']);
        }
    }

    public function test_tiers_override_selected_variant_prices_but_do_not_combine_different_variants(): void
    {
        $product = Product::factory()->combination(['Size'], [
            ['attributes' => ['Size' => 'Small'], 'price' => '£12.00', 'stock' => null],
            ['attributes' => ['Size' => 'Large'], 'price' => '£20.00', 'stock' => null],
        ])->create(['quantity_price_tiers' => [['min_quantity' => 50, 'max_quantity' => null, 'price' => 8]]]);
        $small = ['Size' => ['option' => 'Size', 'value' => 'Small']];
        $large = ['Size' => ['option' => 'Size', 'value' => 'Large']];
        $this->assertSame(8.0, $this->calculate($product, 50, $large)['items'][0]['unit_price']);
        $totals = app(CheckoutCalculator::class)->calculate([
            ['product_id' => $product->id, 'quantity' => 30, 'selected_variants' => $small],
            ['product_id' => $product->id, 'quantity' => 30, 'selected_variants' => $large],
        ], null, 'click_collect');
        $this->assertSame(12.0, $totals['items'][0]['unit_price']);
        $this->assertSame(20.0, $totals['items'][1]['unit_price']);
        $this->assertSame(960.0, $totals['subtotal']);
    }

    public function test_quantity_tiers_cannot_bypass_stock_or_quote_only_restrictions(): void
    {
        $product = Product::factory()->tracked(49)->create(['quantity_price_tiers' => $this->tiers()]);
        try {
            $this->calculate($product, 50);
            $this->fail('Stock must be checked before tier pricing.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('items.0.quantity', $error->errors());
        }
        $product->update(['track_stock' => false, 'price_on_request' => true]);
        try {
            $this->calculate($product, 50);
            $this->fail('Quote-only products cannot be purchased using tiers.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('items.0.product_id', $error->errors());
        }
    }

    public function test_payment_and_order_use_server_tiers_before_coupon_and_vat(): void
    {
        Mail::fake();
        $gateway = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $gateway);
        $product = Product::factory()->create(['price' => '£12.00', 'quantity_price_tiers' => $this->tiers()]);
        Coupon::create(['code' => 'TEN', 'type' => 'percentage', 'value' => 10, 'active' => true]);
        $payload = [
            'customer_name' => 'Quantity Buyer', 'customer_email' => 'quantity@example.com',
            'shipping_address' => 'Collection', 'billing_address' => 'Test address',
            'payment_method' => 'card', 'fulfilment_method' => 'click_collect', 'coupon_code' => 'TEN',
            'items' => [[
                'product_id' => $product->id, 'quantity' => 100, 'unit_price' => 0.01,
                'quantity_price_tiers' => [['min_quantity' => 1, 'price' => 0.01]],
            ]],
            'subtotal' => 1, 'total' => 1,
        ];
        $setup = $this->postJson('/api/v1/payment/intent', $payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('amount', 540)->json();
        $this->assertSame(54000, $gateway->requests[0]['amount']);
        $id = $setup['payment_intent_id'];
        $gateway->intents[$id]['status'] = 'succeeded';
        $gateway->intents[$id]['amount_received'] = 54000;
        $this->postJson('/api/v1/orders', $payload + [
            'stripe_payment_intent_id' => $id, 'payment_token' => $setup['payment_token'],
        ])->assertCreated();
        $order = Order::firstOrFail();
        $this->assertSame(600.0, (float) $order->subtotal);
        $this->assertSame(60.0, (float) $order->discount_amount);
        $this->assertSame(540.0, (float) $order->total);
        $this->assertSame(90.0, (float) $order->tax_amount);
        $this->assertSame('£6.00', $order->items->first()->product_price);
        $this->assertSame(100, $order->items->first()->quantity);
    }
}
