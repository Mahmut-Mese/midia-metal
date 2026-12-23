<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use App\Services\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class TuffnellsInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://www.tuffnells.co.uk/api/v1';

    private const TN = 'TN0481290377';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
        Storage::fake('public');
        config([
            'services.shipping.mock' => false,
            'services.shipping.from_postcode' => 'IG6 3UG',
            'services.shipping.from_country' => 'GB',
            'services.shipping.carriers.tuffnells.enabled' => true,
            'services.shipping.carriers.tuffnells.booking_enabled' => true,
            'services.shipping.carriers.tuffnells.api_key' => 'invoice-test-key',
            'services.shipping.carriers.tuffnells.collection_option' => 'next_day',
        ]);
    }

    private function bar(): Product
    {
        return Product::factory()->create([
            'price' => '£10.00', 'active' => true, 'shipping_class' => 'standard',
            'shipping_length_cm' => 250, 'shipping_width_cm' => 3, 'shipping_height_cm' => 0.09,
            'shipping_weight_kg' => 1, 'ships_separately' => true,
        ]);
    }

    private function price(): array
    {
        return ['quotes' => [[
            'service' => 'lengths', 'serviceLabel' => 'Tuffnells Lengths', 'available' => true,
            'subtotalPence' => 1250, 'vatPence' => 250, 'totalPence' => 1500,
        ]]];
    }

    public function test_divider_bar_checkout_then_staff_invoice_booking_label_tracking_and_cancellation(): void
    {
        $stripe = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $stripe);
        $consignments = self::API.'/consignments';
        $consignment = $consignments.'/'.self::TN;
        Http::fake([
            self::API.'/quotes' => Http::response($this->price()),
            $consignments => Http::response([
                'trackingNumber' => self::TN, 'status' => 'booked', 'paymentMethod' => 'invoice',
                'totalPence' => 1500, 'consignment' => ['id' => self::TN, 'status' => 'booked'],
            ], 201),
            $consignment.'/label' => Http::response('%PDF-1.7 test labels', 200, ['Content-Type' => 'application/pdf']),
            $consignment => Http::response(['id' => self::TN, 'status' => 'booked']),
            $consignment.'/cancel' => Http::response(['ok' => true, 'status' => 'cancelled']),
        ]);

        $payload = [
            'customer_name' => 'Test Customer', 'customer_phone' => '07700 900123',
            'shipping_company_name' => 'Example Metals',
            'customer_email' => 'test@example.invalid', 'shipping_country' => 'GB',
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Birmingham',
            'shipping_postcode' => 'B1 1BB', 'shipping_address' => '10 High Street, Birmingham, B1 1BB',
            'billing_address' => '10 High Street, Birmingham, B1 1BB',
            'fulfilment_method' => 'delivery', 'payment_method' => 'card',
            'items' => [['product_id' => $this->bar()->id, 'quantity' => 2]],
        ];
        $option = $this->postJson('/api/v1/shipping/options', $payload)->assertOk()
            ->assertJsonCount(1, 'options')->assertJsonPath('options.0.carrier', 'Tuffnells')
            ->assertJsonCount(2, 'options.0.parcels')->assertDontSee('invoice-test-key')->json('options.0');
        $payload['shipping_option_token'] = $option['quote_token'];
        $this->postJson('/api/v1/payment/intent', ['shipping_company_name' => null, 'payment_attempt_id' => (string) Str::uuid()] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_option_token');
        $this->postJson('/api/v1/payment/intent', ['customer_phone' => '', 'payment_attempt_id' => (string) Str::uuid()] + $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('customer_phone');
        $this->assertSame([], $stripe->requests);
        $intent = $this->postJson('/api/v1/payment/intent', $payload + [
            'payment_attempt_id' => (string) Str::uuid(),
        ])->assertOk()->json();
        $this->assertSame(3250, $stripe->requests[0]['amount']);
        $stripe->intents[$intent['payment_intent_id']]['status'] = 'succeeded';
        $stripe->intents[$intent['payment_intent_id']]['amount_received'] = 3250;
        $this->postJson('/api/v1/orders', $payload + [
            'stripe_payment_intent_id' => $intent['payment_intent_id'], 'payment_token' => $intent['payment_token'],
        ])->assertCreated();
        $order = Order::sole();
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(12.50, $order->shipping);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/quotes'
            && $request['residential'] === false
            && $request['collectionPostcode'] === 'IG6 3UG' && $request['deliveryPostcode'] === 'B1 1BB'
            && $request['items'][0]['quantity'] === 2 && $request['items'][0]['lengthCm'] >= 250);

        $url = '/api/admin/orders/'.$order->id.'/shipping';
        $this->postJson($url.'/label')->assertUnauthorized();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $records = $this->postJson($url.'/label')->assertOk()->assertJsonPath('tracking_number', self::TN)
            ->assertJsonPath('shipping_metadata.booking_attempts.tuffnells', 'complete')
            ->assertJsonCount(2, 'shipping_metadata.shipments')->json('shipping_metadata.shipments');
        $this->assertSame([self::TN, self::TN], array_column($records, 'tracking_number'));
        $this->assertCount(1, array_filter(array_column($records, 'label_path')));
        $path = $records[0]['label_path'];
        Storage::disk('local')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
        $this->get($url.'/label/download?shipment=0')->assertOk()->assertDownload(basename($path));
        $this->postJson($url.'/label')->assertOk()->assertJsonPath('tracking_number', self::TN);
        Http::assertSent(fn (Request $request) => $request->url() === $consignments
            && $request['residential'] === false && $request['delivery']['company'] === 'Example Metals'
            && $request->method() === 'POST' && $request['expectedTotalPence'] === 1500
            && $request['service'] === 'standard' && $request['collectionOption'] === 'next_day'
            && $request['externalRef'] === $order->order_number && $request['reference'] === $order->order_number
            && $request['items'][0]['quantity'] === 2);
        Http::assertSentCount(3);

        $this->postJson($url.'/track')->assertOk()->assertJsonPath('shipping_status', 'pre_transit');
        $this->deleteJson('/api/admin/orders/'.$order->id)->assertConflict();
        $this->postJson($url.'/void', ['carrier' => 'tuffnells'])->assertOk()
            ->assertJsonPath('shipping_status', 'voided')->assertJsonPath('payment_status', 'paid');
        $this->get($url.'/label/download?shipment=0')->assertNotFound();
        $this->get($url.'/label/download')->assertNotFound();
        $this->postJson($url.'/void', ['carrier' => 'tuffnells'])->assertOk();
        Http::assertSentCount(5);
        $this->assertSame([], $stripe->refundRequests);
    }

    public function test_checkout_quotes_147_divider_bars_as_one_item_even_across_cart_lines(): void
    {
        $bar = $this->bar();
        $bar->update([
            'slug' => 'divide-bar-srBX', 'ships_separately' => false,
            'variants' => [['option' => 'Size', 'value' => '2500 mm', 'shipping_weight_kg' => null]],
        ]);
        $line = ['product_id' => $bar->id, 'selected_variants' => ['Size' => ['value' => '2500 mm']]];
        Http::fake([self::API.'/quotes' => Http::response($this->price())]);

        $this->postJson('/api/v1/shipping/options', [
            'shipping_country' => 'GB', 'shipping_postcode' => 'B1 1BB',
            'items' => [$line + ['quantity' => 100], $line + ['quantity' => 47]],
        ])->assertOk()->assertJsonPath('options.0.carrier', 'Tuffnells')
            ->assertJsonCount(1, 'options.0.parcels')
            ->assertJsonPath('options.0.parcels.0.items.0.quantity', 147)
            ->assertJsonPath('options.0.parcels.0.weight', 149);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/quotes'
            && count($request['items']) === 1 && $request['items'][0]['quantity'] === 1
            && $request['items'][0]['weightKg'] == 149);
    }

    public function test_account_check_prices_a_divider_bar_without_creating_a_consignment(): void
    {
        config(['services.shipping.carriers.tuffnells.booking_enabled' => false]);
        Http::fake([self::API.'/quotes' => Http::response($this->price())]);
        $this->artisan('shipping:check-carrier', [
            'carrier' => 'tuffnells', '--product' => $this->bar()->id, '--postcode' => 'B1 1BB',
        ])->expectsOutputToContain('GBP 12.50 net, GBP 15.00 including VAT')
            ->doesntExpectOutputToContain('invoice-test-key')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::API.'/quotes');
    }

    public function test_quantity_comparison_uses_checkout_packing_and_one_price_request_per_distinct_quantity(): void
    {
        config(['services.shipping.carriers.tuffnells.booking_enabled' => false]);
        $bar = $this->bar();
        $bar->update(['slug' => 'divide-bar-srBX', 'ships_separately' => false]);
        Http::fake([self::API.'/quotes' => Http::response($this->price())]);

        $this->artisan('shipping:check-carrier', [
            'carrier' => 'tuffnells', '--product' => $bar->id, '--postcode' => 'B1 1BB',
            '--quantities' => '5,1,10,25,50,5,147,148',
        ])->expectsTable(['Qty', 'Parcels x cm, kg each', 'Net', 'Inc VAT', 'Per unit', 'Saving'], [
            [1, '1 x 260x15x10, 3', '12.50', '15.00', '15.00', '-'],
            [5, '1 x 260x15x10, 7', '12.50', '15.00', '3.00', '80.0%'],
            [10, '1 x 260x15x10, 12', '12.50', '15.00', '1.50', '90.0%'],
            [25, '1 x 260x15x10, 27', '12.50', '15.00', '0.60', '96.0%'],
            [50, '1 x 260x15x10, 52', '12.50', '15.00', '0.30', '98.0%'],
            [147, '1 x 260x15x10, 149', '12.50', '15.00', '0.10', '99.3%'],
            [148, '2 x 260x15x10, 76', '12.50', '15.00', '0.10', '99.3%'],
        ])->assertSuccessful();

        Http::assertSentCount(7);
        foreach (Http::recorded() as $index => [$request]) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(self::API.'/quotes', $request->url());
            $this->assertSame('B1 1BB', $request['deliveryPostcode']);
            $this->assertSame([$index === 6 ? 2 : 1], array_column($request['items'], 'quantity'));
            $this->assertEquals([[3], [7], [12], [27], [52], [149], [76]][$index], array_column($request['items'], 'weightKg'));
        }
    }

    public function test_quantity_comparison_preserves_other_prices_when_one_quantity_is_unavailable(): void
    {
        Http::fake([self::API.'/quotes' => Http::sequence()
            ->push($this->price())->push([], 422)
            ->push(['quotes' => [[
                'service' => 'lengths', 'available' => true, 'subtotalPence' => 2501, 'vatPence' => 500, 'totalPence' => 3001,
            ]]])]);

        $this->artisan('shipping:check-carrier', [
            'carrier' => 'tuffnells', '--product' => $this->bar()->id, '--postcode' => 'B1 1BB',
            '--quantities' => '1,5,10',
        ])->expectsOutputToContain('Qty 5')
            ->expectsTable(['Qty', 'Parcels x cm, kg each', 'Net', 'Inc VAT', 'Per unit', 'Saving'], [
                [1, '1 x 252x5x3, 1.15', '12.50', '15.00', '15.00', '-'],
                [10, '10 x 252x5x3, 1.15', '25.01', '30.01', '3.00', '80.0%'],
            ])->assertFailed();
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request['items'][0]['quantity'] === 10);
    }

    public function test_invalid_quantity_lists_are_rejected_before_requesting_any_prices(): void
    {
        Http::fake();
        foreach (['1,0', '1,5.5', '5,,10', '1000', ''] as $quantities) {
            $this->artisan('shipping:check-carrier', [
                'carrier' => 'tuffnells', '--product' => 50, '--postcode' => 'B1 1BB', '--quantities' => $quantities,
            ])->assertExitCode(2);
        }
        Http::assertNothingSent();
    }
}
