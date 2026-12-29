<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderConfirmation;
use App\Models\Order;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Services\StripeGateway;
use App\Shipping\ShippingQuoteStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderPlacementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mock(StripeGateway::class)->shouldNotReceive('createIntent', 'retrieveIntent', 'createCustomer', 'customerExists');
    }

    private function postBankOrder(float $expectedTotal, array $payload)
    {
        return $this->postJson('/api/v1/orders', $payload + [
            'payment_attempt_id' => (string) Str::uuid(), 'expected_total' => $expectedTotal,
        ]);
    }

    private function issueShippingQuote(array $option = []): string
    {
        $store = app(ShippingQuoteStore::class);
        $quote = $store->issue(array_merge([
            'rate' => 6.50,
            'service' => 'Test Delivery',
            'carrier' => 'dpd',
            'provider' => 'test_fixture',
        ], $option));

        return $quote['quote_token'];
    }

    private function seedNotificationEmail(): void
    {
        SiteSetting::create([
            'key' => 'contact_email',
            'value' => 'test@example.com',
            'group' => 'contact',
        ]);
    }

    // ─── Successful order placement ───────────────────────────────────

    public function test_places_bank_transfer_order(): void
    {
        $this->seedNotificationEmail();
        $product = Product::factory()->create(['price' => '£100.00']);
        $token = $this->issueShippingQuote();

        SiteSetting::create(['key' => 'contact_phone', 'value' => '020 7946 0123', 'group' => 'contact']);

        $response = $this->postBankOrder(206.50, [
            'customer_name' => 'John Doe',
            'customer_email' => 'john@example.com',
            'customer_phone' => '07700900000',
            'shipping_address' => '123 High St, London, SW1A 1AA',
            'shipping_address_line1' => '123 High St',
            'shipping_city' => 'London',
            'shipping_postcode' => 'SW1A 1AA',
            'shipping_country' => 'United Kingdom',
            'billing_address' => '123 High St, London, SW1A 1AA',
            'payment_method' => 'bank_transfer',
            'fulfilment_method' => 'delivery',
            'shipping_option_token' => $token,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonStructure(['message', 'order_number']);

        $orderNumber = $response->json('order_number');
        $this->assertStringStartsWith('ORD-', $orderNumber);

        // Verify order was persisted
        $order = Order::where('order_number', $orderNumber)->firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('bank_transfer', $order->payment_method);
        $this->assertNull($order->stripe_payment_intent_id);
        $this->assertSame('manual', $order->bank_transfer_details['provider']);
        $this->assertSame($orderNumber, $order->bank_transfer_details['reference']);
        $this->assertSame(20650, $order->bank_transfer_details['amount_remaining']);
        $this->assertSame('gbp', $order->bank_transfer_details['currency']);
        $this->assertEquals(200.00, (float) $order->subtotal);
        $this->assertEquals(6.50, (float) $order->shipping);
        Mail::assertSent(CustomerOrderConfirmation::class, function ($mail) use ($orderNumber) {
            $email = $mail->render();
            $this->assertStringContainsString('Test only. Do not send money.', $email);
            $this->assertStringContainsString('£206.50', $email);
            $this->assertStringContainsString('email or call us', $email);
            $this->assertStringContainsString('mailto:test@example.com', $email);
            $this->assertStringContainsString('tel:02079460123', $email);
            $this->assertStringContainsString('arrange delivery', $email);
            $this->assertStringContainsString($orderNumber, $email);
            $this->assertStringNotContainsString('arrange collection', $email);

            return $mail->hasTo('john@example.com');
        });
        $this->assertEquals(206.50, (float) $order->total);

        // Verify order items
        $this->assertCount(1, $order->items);
        $this->assertSame($product->id, $order->items->first()->product_id);
        $this->assertSame(2, $order->items->first()->quantity);
        $this->assertSame('£100.00', $order->items->first()->product_price);
    }

    public function test_transfer_retries_use_one_order_and_server_supplied_instructions_without_stripe(): void
    {
        config(['services.stripe.secret' => null, 'services.stripe.webhook_secret' => null]);
        $product = Product::factory()->tracked(1)->create(['price' => '£100.00']);
        $payload = [
            'customer_name' => 'Checkout Test', 'customer_email' => 'checkout@example.com',
            'shipping_address' => 'Collection', 'billing_address' => 'Test address',
            'payment_method' => 'bank_transfer', 'fulfilment_method' => 'click_collect',
            'payment_attempt_id' => (string) Str::uuid(), 'expected_total' => 100,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'bank_transfer_details' => ['account_number' => '12345678', 'reference' => 'UNTRUSTED'],
            'payment_status' => 'paid',
        ];
        $first = $this->postJson('/api/v1/orders', $payload + ['shopping' => [
            'source' => 'google_ads_shopping', 'consent' => true, 'gclid' => 'Example_123',
        ]])->assertCreated();
        $this->assertSame('google_ads_shopping', Order::sole()->order_attribution);
        $encrypted = DB::table('google_clicks')->sole()->gclid;
        $this->assertSame('Example_123', Crypt::decryptString($encrypted));
        $this->postJson('/api/v1/orders', $payload)->assertCreated()->assertJsonPath('order_number', $first->json('order_number'));
        $this->postJson('/api/v1/orders', array_replace($payload, ['customer_email' => 'other@example.com']))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_attempt_id')->assertJsonMissingPath('confirmation');
        $order = Order::sole();
        $this->assertSame(0, $product->fresh()->stock_quantity);
        $this->assertTrue($order->isManualBankTransfer());
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('00000000', $order->bank_transfer_details['account_number']);
        Mail::assertSent(CustomerOrderConfirmation::class, 1);
        $email = (new CustomerOrderConfirmation($order))->render();
        $this->assertStringContainsString($order->order_number, $email);
        $this->assertStringContainsString('arrange collection from our workshop', $email);
        $this->assertStringNotContainsString('arrange delivery', $email);
        $this->assertStringContainsString('00000000', $email);
        $this->assertStringNotContainsString('payments.stripe.com', $email);
        $this->getJson('/api/v1/orders/confirmation?'.http_build_query($first->json('confirmation')))
            ->assertOk()->assertJsonPath('payment_status', 'pending')
            ->assertJsonPath('bank_transfer_details.provider', 'manual')
            ->assertJsonPath('bank_transfer_details.test_only', true)
            ->assertJsonPath('bank_transfer_details.reference', $order->order_number)
            ->assertJsonPath('bank_transfer_details.amount_remaining', 10000)
            ->assertJsonPath('bank_transfer_details.account_name', 'Test account')
            ->assertJsonPath('bank_transfer_details.sort_code', '00-00-00');
    }

    public function test_bank_checkout_requires_a_valid_attempt_and_current_total_and_rejects_stripe_fields(): void
    {
        $product = Product::factory()->tracked(1)->create(['price' => '£75.00']);
        $payload = [
            'customer_name' => 'Checkout Test', 'customer_email' => 'checkout@example.com',
            'shipping_address' => 'Collection', 'billing_address' => 'Test address',
            'payment_method' => 'bank_transfer', 'fulfilment_method' => 'click_collect',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];
        $this->postJson('/api/v1/orders', $payload)->assertUnprocessable()->assertJsonValidationErrors(['payment_attempt_id', 'expected_total']);
        $this->postJson('/api/v1/orders', $payload + ['payment_attempt_id' => 'bad-id', 'expected_total' => 75])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_attempt_id');
        $payload['payment_attempt_id'] = (string) Str::uuid();
        $this->postJson('/api/v1/orders', $payload + ['expected_total' => 74.99])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_total');
        $this->postJson('/api/v1/orders', $payload + [
            'expected_total' => 75, 'stripe_payment_intent_id' => 'pi_unused', 'payment_token' => 'unused', 'save_card' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['stripe_payment_intent_id', 'payment_token', 'save_card']);
        $this->assertDatabaseEmpty('orders');
        $this->assertSame(1, $product->fresh()->stock_quantity);
        Mail::assertNothingSent();
    }

    public function test_places_click_and_collect_order(): void
    {
        $this->seedNotificationEmail();
        $product = Product::factory()->create(['price' => '£75.00']);

        $response = $this->postBankOrder(75.00, [
            'customer_name' => 'Jane Doe',
            'customer_email' => 'jane@example.com',
            'shipping_address' => 'Collection from store',
            'billing_address' => '456 Oak Ave, Manchester',
            'payment_method' => 'bank_transfer',
            'fulfilment_method' => 'click_collect',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertCreated();

        $order = Order::where('order_number', $response->json('order_number'))->firstOrFail();
        $this->assertEquals(75.00, (float) $order->subtotal);
        $this->assertEquals(0, (float) $order->shipping);
        $this->assertEquals(75.00, (float) $order->total);
    }

    // ─── Stock decrement ──────────────────────────────────────────────

    public function test_decrements_stock_on_tracked_product(): void
    {
        $this->seedNotificationEmail();
        $product = Product::factory()->tracked(10)->create(['price' => '£25.00']);
        $token = $this->issueShippingQuote();

        $response = $this->postBankOrder(81.50, [
            'customer_name' => 'Stock Buyer',
            'customer_email' => 'stock@example.com',
            'shipping_address' => '789 Elm Lane',
            'billing_address' => '789 Elm Lane',
            'payment_method' => 'bank_transfer',
            'fulfilment_method' => 'delivery',
            'shipping_option_token' => $token,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3],
            ],
        ]);

        $response->assertCreated();
        $this->assertSame(7, $product->fresh()->stock_quantity);
    }

    public function test_does_not_decrement_untracked_stock(): void
    {
        $this->seedNotificationEmail();
        $product = Product::factory()->create([
            'price' => '£25.00',
            'track_stock' => false,
            'stock_quantity' => null,
        ]);
        $token = $this->issueShippingQuote();

        $response = $this->postBankOrder(131.50, [
            'customer_name' => 'No Track Buyer',
            'customer_email' => 'notrack@example.com',
            'shipping_address' => '101 Pine St',
            'billing_address' => '101 Pine St',
            'payment_method' => 'bank_transfer',
            'fulfilment_method' => 'delivery',
            'shipping_option_token' => $token,
            'items' => [
                ['product_id' => $product->id, 'quantity' => 5],
            ],
        ]);

        $response->assertCreated();
        $this->assertNull($product->fresh()->stock_quantity);
    }

    // ─── Validation ───────────────────────────────────────────────────

    public function test_rejects_order_without_items(): void
    {
        $response = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Bad Buyer',
            'customer_email' => 'bad@example.com',
            'shipping_address' => '123 No Items',
            'billing_address' => '123 No Items',
            'items' => [],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['items']);
    }

    public function test_rejects_order_without_customer_details(): void
    {
        $product = Product::factory()->create(['price' => '£50.00']);

        $response = $this->postJson('/api/v1/orders', [
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['customer_name', 'customer_email', 'shipping_address', 'billing_address']);
    }

    public function test_rejects_order_with_invalid_fulfilment_method(): void
    {
        $product = Product::factory()->create(['price' => '£50.00']);

        $response = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Test Buyer',
            'customer_email' => 'test@example.com',
            'shipping_address' => '123 Test St',
            'billing_address' => '123 Test St',
            'fulfilment_method' => 'teleport',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['fulfilment_method']);
    }

    public function test_rejects_removed_cash_payment_method(): void
    {
        $product = Product::factory()->create(['price' => '£50.00']);

        $response = $this->postJson('/api/v1/orders', [
            'customer_name' => 'Test Buyer',
            'customer_email' => 'test@example.com',
            'shipping_address' => '123 Test St',
            'billing_address' => '123 Test St',
            'payment_method' => 'cod',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['payment_method']);
    }

    // ─── Multi-item order ─────────────────────────────────────────────

    public function test_places_multi_item_order_with_correct_totals(): void
    {
        $this->seedNotificationEmail();
        $productA = Product::factory()->create(['price' => '£50.00']);
        $productB = Product::factory()->create(['price' => '£30.00']);
        $token = $this->issueShippingQuote(['rate' => 9.99]);

        $response = $this->postBankOrder(199.99, [
            'customer_name' => 'Multi Buyer',
            'customer_email' => 'multi@example.com',
            'shipping_address' => '123 Multi Lane',
            'billing_address' => '123 Multi Lane',
            'payment_method' => 'bank_transfer',
            'fulfilment_method' => 'delivery',
            'shipping_option_token' => $token,
            'items' => [
                ['product_id' => $productA->id, 'quantity' => 2],
                ['product_id' => $productB->id, 'quantity' => 3],
            ],
        ]);

        $response->assertCreated();

        $order = Order::where('order_number', $response->json('order_number'))->firstOrFail();
        // (50×2) + (30×3) = 190 subtotal, + 9.99 shipping = 199.99
        $this->assertEquals(190.00, (float) $order->subtotal);
        $this->assertEquals(9.99, (float) $order->shipping);
        $this->assertEquals(199.99, (float) $order->total);
        $this->assertCount(2, $order->items);
    }

    // ─── Variant order ────────────────────────────────────────────────

    public function test_places_order_with_variant_selection(): void
    {
        $this->seedNotificationEmail();
        $product = Product::factory()->withVariants([
            ['option' => 'Size', 'value' => 'Large', 'price' => '£75.00', 'stock' => null],
        ])->create(['price' => '£50.00']);
        $token = $this->issueShippingQuote();

        $response = $this->postBankOrder(81.50, [
            'customer_name' => 'Variant Buyer',
            'customer_email' => 'variant@example.com',
            'shipping_address' => '123 Variant St',
            'billing_address' => '123 Variant St',
            'payment_method' => 'bank_transfer',
            'fulfilment_method' => 'delivery',
            'shipping_option_token' => $token,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'selected_variants' => [
                        'Size' => ['option' => 'Size', 'value' => 'Large'],
                    ],
                ],
            ],
        ]);

        $response->assertCreated();

        $order = Order::where('order_number', $response->json('order_number'))->firstOrFail();
        // Variant price £75 should be used, not base £50
        $this->assertEquals(75.00, (float) $order->subtotal);
        $this->assertSame('£75.00', $order->items->first()->product_price);
        $this->assertNotNull($order->items->first()->variant_details);
    }
}
