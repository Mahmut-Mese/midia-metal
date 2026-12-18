<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Services\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class StripeCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private StripeGatewayFake $gateway;

    private array $payload;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->gateway = new StripeGatewayFake;
        $this->app->instance(StripeGateway::class, $this->gateway);
        config(['services.stripe.webhook_secret' => 'whsec_test_only']);
        $product = Product::factory()->tracked(1)->create(['price' => '£100.00']);
        $this->payload = [
            'customer_name' => 'Checkout Test', 'customer_email' => 'checkout@example.com',
            'shipping_address' => 'Collection', 'billing_address' => 'Test address',
            'payment_method' => 'card', 'fulfilment_method' => 'click_collect',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ];
    }

    private function prepare(): array
    {
        $setup = $this->postJson('/api/v1/payment/intent', $this->payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertOk()->json();

        return $this->payload + ['stripe_payment_intent_id' => $setup['payment_intent_id'], 'payment_token' => $setup['payment_token']];
    }

    private function webhook(string $id, string $type = 'payment_intent.succeeded', string $secret = 'whsec_test_only')
    {
        $object = str_starts_with($type, 'refund.') ? ['id' => 're_test', 'payment_intent' => $id] : $this->gateway->intents[$id];
        $body = json_encode(['id' => 'evt_test', 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $time = time();
        $signature = hash_hmac('sha256', $time.'.'.$body, $secret);

        return $this->call('POST', '/api/v1/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=$signature",
        ], $body);
    }

    private function legacyBankOrder(): string
    {
        // Existing Stripe-funded orders still receive webhooks after checkout switches to manual transfers.
        $intent = $this->gateway->createIntent([
            'amount' => 10000, 'currency' => 'gbp', 'customer' => 'cus_existing',
            'payment_method_types' => ['customer_balance'], 'metadata' => ['checkout_source' => 'midia-metal'],
        ], 'legacy-bank-transfer');
        $order = Order::factory()->create([
            'subtotal' => 100.00, 'shipping' => 0, 'total' => 100.00,
            'payment_method' => 'bank_transfer', 'payment_status' => 'pending',
            'stripe_payment_intent_id' => $intent->id,
            'bank_transfer_details' => ['provider' => 'stripe', 'reference' => 'STRIPE-TEST-REFERENCE', 'amount_remaining' => 10000],
        ]);
        $product = Product::sole();
        $order->items()->create([
            'product_id' => $product->id, 'product_name' => $product->name, 'product_price' => $product->price, 'quantity' => 1,
        ]);
        $product->decrement('stock_quantity');

        return $intent->id;
    }

    public function test_partial_transfer_remains_pending_then_full_payment_is_reconciled_once(): void
    {
        $id = $this->legacyBankOrder();
        $this->gateway->intents[$id]['next_action']['display_bank_transfer_instructions']['amount_remaining'] = 4000;
        $this->webhook($id, 'payment_intent.partially_funded')->assertOk();
        $this->assertSame('pending', Order::first()->payment_status);
        $this->assertSame(4000, Order::first()->bank_transfer_details['amount_remaining']);
        $this->gateway->intents[$id]['status'] = 'succeeded';
        $this->gateway->intents[$id]['amount_received'] = 10000;
        $this->gateway->intents[$id]['next_action'] = null;
        $this->webhook($id)->assertOk();
        $this->webhook($id)->assertOk();
        $this->webhook($id, 'payment_intent.partially_funded')->assertOk();
        $this->assertSame('paid', Order::first()->payment_status);
        $this->assertSame(0, Order::first()->bank_transfer_details['amount_remaining']);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, Product::first()->stock_quantity);
    }

    public function test_only_a_successful_card_payment_places_a_paid_order(): void
    {
        $payload = $this->prepare();
        $this->assertSame(['card'], $this->gateway->requests[0]['payment_method_types']);
        $this->postJson('/api/v1/payment/status', $payload)->assertOk()->assertJsonPath('status', 'requires_payment_method');
        $this->postJson('/api/v1/orders', $payload)->assertStatus(422);
        $id = $payload['stripe_payment_intent_id'];
        $this->gateway->intents[$id]['status'] = 'succeeded';
        $this->gateway->intents[$id]['amount_received'] = 10000;
        $this->postJson('/api/v1/payment/status', $payload)->assertOk()->assertJsonPath('status', 'succeeded');
        $first = $this->postJson('/api/v1/orders', $payload)->assertCreated();
        $this->postJson('/api/v1/orders', $payload)->assertCreated()->assertJsonPath('order_number', $first->json('order_number'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(0, Product::sole()->stock_quantity);
        $this->assertSame('paid', Order::first()->payment_status);
        $this->assertNull(Order::first()->bank_transfer_details);
    }

    public function test_tampered_checkout_and_missing_payment_are_rejected(): void
    {
        $this->postJson('/api/v1/orders', $this->payload)->assertStatus(422)->assertJsonValidationErrors(['payment_token', 'stripe_payment_intent_id']);
        $payload = $this->prepare();
        $payload['customer_email'] = 'different@example.com';
        $this->postJson('/api/v1/payment/status', $payload)->assertStatus(403);
        $this->postJson('/api/v1/orders', $payload)->assertStatus(422);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_wrong_currency_amount_method_and_metadata_are_rejected(): void
    {
        $payload = $this->prepare();
        $id = $payload['stripe_payment_intent_id'];
        $original = array_replace($this->gateway->intents[$id], ['status' => 'succeeded', 'amount_received' => 10000]);
        foreach ([['currency' => 'eur'], ['amount' => 1], ['payment_method_types' => ['customer_balance']], ['metadata' => []]] as $change) {
            $this->gateway->intents[$id] = array_replace($original, $change);
            $this->postJson('/api/v1/orders', $payload)->assertStatus(422);
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_invalid_signature_and_unconfigured_webhook_fail_closed(): void
    {
        $id = $this->legacyBankOrder();
        $this->webhook($id, 'payment_intent.succeeded', 'wrong_secret')->assertStatus(400);
        config(['services.stripe.webhook_secret' => null]);
        $this->webhook($id)->assertStatus(503);
        $this->assertSame('pending', Order::first()->payment_status);
    }

    public function test_card_webhook_before_order_requests_retry(): void
    {
        $payload = $this->prepare();
        $this->webhook($payload['stripe_payment_intent_id'])->assertStatus(503);
    }

    public function test_mismatched_amount_cannot_mark_an_existing_stripe_transfer_paid(): void
    {
        $id = $this->legacyBankOrder();
        $this->gateway->intents[$id]['status'] = 'succeeded';
        $this->gateway->intents[$id]['amount_received'] = 50;
        $this->webhook($id)->assertStatus(503);
        $this->assertSame('pending', Order::first()->payment_status);
    }

    public function test_same_attempt_reuses_intent_and_existing_customer(): void
    {
        $customer = Customer::factory()->create(['stripe_customer_id' => 'cus_existing']);
        $this->actingAs($customer, 'sanctum');
        $data = $this->payload + ['payment_attempt_id' => (string) Str::uuid()];
        $first = $this->postJson('/api/v1/payment/intent', $data)->assertOk();
        $this->postJson('/api/v1/payment/intent', $data)->assertOk()->assertJsonPath('payment_intent_id', $first->json('payment_intent_id'));
        $this->assertSame('cus_existing', $this->gateway->requests[0]['customer']);
        $this->assertCount(0, $this->gateway->customers);
        $this->assertCount(1, $this->gateway->intents);
    }

    public function test_bank_checkout_cannot_use_the_stripe_intent_or_status_endpoints(): void
    {
        $this->payload['payment_method'] = 'bank_transfer';
        $this->postJson('/api/v1/payment/intent', $this->payload + ['payment_attempt_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->postJson('/api/v1/payment/status', $this->payload + [
            'stripe_payment_intent_id' => 'pi_bank', 'payment_token' => 'bank-token',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertCount(0, $this->gateway->requests);
        $this->assertCount(0, $this->gateway->customers);
    }

    public function test_imported_stripe_customer_is_replaced_for_card_checkout(): void
    {
        $other = Customer::factory()->create(['stripe_customer_id' => 'cus_other']);
        $this->gateway->missingCustomers = ['cus_previous_account'];
        $customer = Customer::factory()->create(['stripe_customer_id' => 'cus_previous_account']);
        $this->actingAs($customer, 'sanctum');
        $data = $this->payload + ['payment_attempt_id' => (string) Str::uuid()];
        $first = $this->postJson('/api/v1/payment/intent', $data)->assertOk();
        $this->assertSame('cus_checkout_test', $customer->fresh()->stripe_customer_id);
        $this->assertSame('cus_checkout_test', $this->gateway->requests[0]['customer']);
        $this->postJson('/api/v1/payment/intent', $data)->assertOk()
            ->assertJsonPath('payment_intent_id', $first->json('payment_intent_id'));
        $this->assertSame('customer-'.$customer->id.'-replace-'.hash('sha256', 'cus_previous_account'), $this->gateway->customerKeys[0]);
        $this->assertCount(1, $this->gateway->customers);
        $this->assertCount(1, $this->gateway->intents);
        $this->assertSame('cus_other', $other->fresh()->stripe_customer_id);
    }

    public function test_missing_stripe_customer_does_not_expose_stale_saved_cards_or_delete_them(): void
    {
        $customer = Customer::factory()->create(['stripe_customer_id' => 'cus_previous_account']);
        $card = CustomerPaymentMethod::create([
            'customer_id' => $customer->id, 'stripe_payment_method_id' => 'pm_previous_account',
            'brand' => 'visa', 'last4' => '4242', 'exp_month' => '12', 'exp_year' => '2030',
        ]);
        $this->gateway->missingCustomers = ['cus_previous_account'];
        $this->actingAs($customer, 'sanctum');
        $this->getJson('/api/v1/customer/payment-methods')->assertOk()->assertExactJson([]);
        $this->assertSame('cus_previous_account', $customer->fresh()->stripe_customer_id);
        $this->assertDatabaseHas('customer_payment_methods', ['id' => $card->id]);
        $this->assertCount(0, $this->gateway->customers);
    }

    public function test_stripe_lookup_failure_does_not_replace_an_existing_customer(): void
    {
        $customer = Customer::factory()->create(['stripe_customer_id' => 'cus_existing']);
        $this->gateway->customerLookupError = new \RuntimeException('Temporary Stripe failure');
        $this->actingAs($customer, 'sanctum');
        $this->postJson('/api/v1/payment/intent', $this->payload + ['payment_attempt_id' => (string) Str::uuid()])->assertStatus(503);
        $this->assertSame('cus_existing', $customer->fresh()->stripe_customer_id);
        $this->assertCount(0, $this->gateway->customers);
        $this->assertCount(0, $this->gateway->intents);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_refunds_wait_for_stripe_and_payment_events_do_not_override_them(): void
    {
        $id = $this->legacyBankOrder();
        $this->gateway->intents[$id]['status'] = 'succeeded';
        $this->gateway->intents[$id]['amount_received'] = 10000;
        $this->webhook($id)->assertOk();
        $this->gateway->refunds = [['status' => 'requires_action', 'amount' => 10000]];
        $this->webhook($id, 'refund.created')->assertOk();
        $this->assertSame('refund_pending', Order::first()->payment_status);
        $this->assertSame('0.00', Order::first()->refunded_amount);
        $this->webhook($id)->assertOk();
        $this->assertSame('refund_pending', Order::first()->payment_status);
        $this->gateway->refunds = [['status' => 'succeeded', 'amount' => 6000], ['status' => 'pending', 'amount' => 4000]];
        $this->webhook($id, 'refund.updated')->assertOk();
        $this->webhook($id, 'refund.updated')->assertOk();
        $this->assertSame('60.00', Order::first()->refunded_amount);
        $this->assertSame('refund_pending', Order::first()->payment_status);
        $this->gateway->refunds[1]['status'] = 'failed';
        $this->webhook($id, 'refund.failed')->assertOk();
        $this->assertSame('60.00', Order::first()->refunded_amount);
        $this->assertSame('partially_refunded', Order::first()->payment_status);
        $this->gateway->refunds[1]['status'] = 'succeeded';
        $this->webhook($id, 'refund.updated')->assertOk();
        $this->webhook($id, 'refund.updated')->assertOk();
        $this->assertSame('refunded', Order::first()->payment_status);
        $this->assertSame('100.00', Order::first()->refunded_amount);
    }
}
