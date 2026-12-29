<?php

namespace Tests\Feature;

use App\Mail\CustomerOrderConfirmation;
use App\Models\AdminUser;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Services\DirectBankTransfer;
use App\Services\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DirectBankAccountTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = [
        'account_name' => 'Fixture Fabrication Ltd', 'bank_name' => 'Fixture Bank',
        'sort_code' => '011203', 'account_number' => '00123456',
    ];

    private string $environment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->environment = app()->environment();
        app()->instance('env', 'production');
        config(['services.bank_transfer' => self::ACCOUNT]);
        $this->mock(StripeGateway::class)->shouldNotReceive('createIntent', 'retrieveIntent', 'createCustomer', 'customerExists');
    }

    protected function tearDown(): void
    {
        app()->instance('env', $this->environment);
        parent::tearDown();
    }

    #[TestWith(['testing'])]
    #[TestWith(['local'])]
    public function test_local_checkout_uses_only_the_test_account(string $environment): void
    {
        app()->instance('env', $environment);
        $bank = app(DirectBankTransfer::class);
        $details = $bank->instructions('ORD-TEST', 1257);
        $this->assertTrue($details['test_only']);
        $this->assertSame('Test account', $details['account_name']);
        $this->assertSame('Test bank', $details['bank_name']);
        $this->assertSame('00-00-00', $details['sort_code']);
        $this->assertSame('00000000', $details['account_number']);
        $this->assertTrue($bank->status()['test_only']);
        $this->assertSame('0000', $bank->status()['account_last_four']);
    }

    public function test_qa_reads_the_configured_dummy_account_and_rejects_real_numbers(): void
    {
        app()->instance('env', 'qa');
        $bank = app(DirectBankTransfer::class);
        $this->assertFalse($bank->status()['configured']);
        config(['services.bank_transfer.sort_code' => '00-00-00', 'services.bank_transfer.account_number' => '00000000']);
        $details = $bank->instructions('ORD-QATEST', 1257);
        $this->assertTrue($details['test_only']);
        $this->assertSame(self::ACCOUNT['account_name'], $details['account_name']);
        $this->assertSame(self::ACCOUNT['bank_name'], $details['bank_name']);
        $this->assertSame('00-00-00', $details['sort_code']);
        $this->assertSame('00000000', $details['account_number']);
        $this->assertTrue($bank->status()['test_only']);
    }

    #[TestWith(['011203', 'Fixture Bank'])]
    #[TestWith(['01-12-03', ''])]
    public function test_production_instructions_preserve_leading_zeros_and_use_the_order_reference(string $sortCode, string $bankName): void
    {
        config(['services.bank_transfer.sort_code' => $sortCode, 'services.bank_transfer.bank_name' => $bankName]);
        $details = app(DirectBankTransfer::class)->instructions('ORD-DIRECT', 1257);
        $this->assertSame('manual', $details['provider']);
        $this->assertFalse($details['test_only']);
        $this->assertSame(self::ACCOUNT['account_name'], $details['account_name']);
        $this->assertSame('01-12-03', $details['sort_code']);
        $this->assertSame('00123456', $details['account_number']);
        $this->assertSame('ORD-DIRECT', $details['reference']);
        $this->assertSame(1257, $details['amount_remaining']);
        $this->assertSame('gbp', $details['currency']);
    }

    #[TestWith(['account_name', ' '])]
    #[TestWith(['sort_code', '01-12'])]
    #[TestWith(['sort_code', '01-12-0X'])]
    #[TestWith(['sort_code', '00-00-00'])]
    #[TestWith(['account_number', '1234567'])]
    #[TestWith(['account_number', '0123456X'])]
    #[TestWith(['account_number', '00000000'])]
    public function test_invalid_production_details_cannot_generate_instructions(string $field, string $value): void
    {
        config(['services.bank_transfer.'.$field => $value]);
        $bank = app(DirectBankTransfer::class);
        $this->assertFalse($bank->status()['configured']);
        try {
            $bank->instructions('ORD-INVALID', 1257);
            $this->fail('Invalid transfer details must block checkout.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_method', $exception->errors());
        }
    }

    public function test_customer_email_uses_the_original_account_even_if_configuration_changes(): void
    {
        $transfer = app(DirectBankTransfer::class);
        $order = Order::factory()->create([
            'order_number' => 'ORD-BANKTEST', 'payment_status' => 'pending', 'payment_method' => 'bank_transfer',
            'stripe_payment_intent_id' => null, 'total' => 12.57,
            'bank_transfer_details' => $transfer->instructions('ORD-BANKTEST', 1257),
            'shipping_metadata' => ['fulfilment_method' => 'delivery'],
        ]);
        config(['services.bank_transfer.account_name' => 'New beneficiary']);
        $email = (new CustomerOrderConfirmation($order->fresh()))->render();
        foreach (['Fixture Fabrication Ltd', 'Fixture Bank', '01-12-03', '00123456', 'ORD-BANKTEST', '£12.57',
            'email or call us', 'arrange delivery'] as $expected) {
            $this->assertStringContainsString($expected, $email);
        }
        $this->assertStringNotContainsString('New beneficiary', $email);
        $this->assertStringNotContainsString('Test only', $email);
        $this->assertStringNotContainsStringIgnoringCase('stripe', $email);
        $order->update(['payment_status' => 'paid']);
        $paid = (new CustomerOrderConfirmation($order))->render();
        $this->assertStringNotContainsString('00123456', $paid);
        $this->assertStringNotContainsString('email or call us', $paid);
    }

    public function test_missing_production_account_stops_checkout_before_creating_an_order_or_using_stripe(): void
    {
        config(['services.bank_transfer' => []]);
        Mail::fake();
        $this->assertFalse(app(DirectBankTransfer::class)->status()['configured']);
        $product = Product::factory()->tracked(1)->create(['price' => '£12.57']);
        $this->postJson('/api/v1/orders', [
            'customer_name' => 'Transfer Test', 'customer_email' => 'transfer@example.com',
            'shipping_address' => 'Collection', 'billing_address' => 'Test address',
            'payment_method' => 'bank_transfer', 'fulfilment_method' => 'click_collect',
            'payment_attempt_id' => (string) Str::uuid(), 'expected_total' => 12.57,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
        $this->assertDatabaseEmpty('orders');
        $this->assertSame(1, $product->fresh()->stock_quantity);
        Mail::assertNothingSent();
    }

    public function test_only_admins_can_view_masked_status_and_public_settings_never_expose_bank_details(): void
    {
        SiteSetting::updateOrCreate(['key' => 'bank_transfer_accounts'], [
            'value' => json_encode([self::ACCOUNT], JSON_THROW_ON_ERROR), 'group' => 'payment',
        ]);
        $this->getJson('/api/v1/settings')->assertOk()->assertDontSee('bank_transfer_accounts')
            ->assertDontSee('Fixture Fabrication Ltd')->assertDontSee('Fixture Bank')
            ->assertDontSee('00123456')->assertDontSee('011203')->assertDontSee('01-12-03');
        $url = 'https://localhost/api/admin/settings/bank-transfer';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(Customer::factory()->create(), 'sanctum')->getJson($url)->assertForbidden();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum')->getJson($url)
            ->assertOk()->assertExactJson([
                'configured' => true, 'test_only' => false, 'account_name' => self::ACCOUNT['account_name'],
                'bank_name' => self::ACCOUNT['bank_name'], 'account_last_four' => '3456',
            ]);
    }
}
