<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Services\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DirectBankReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const RECEIPT = ['payment_received' => true, 'amount_pence' => 2751];

    private function order(array $attributes = []): Order
    {
        Http::fake();
        $this->mock(StripeGateway::class)->shouldNotReceive('retrieveIntent', 'createIntent', 'createRefund');

        return Order::factory()->create($attributes + [
            'order_number' => 'ORD-DIRECT', 'total' => 27.51,
            'payment_method' => 'bank_transfer', 'payment_status' => 'pending',
            'bank_transfer_details' => ['provider' => 'manual', 'amount_remaining' => 2751, 'reference' => 'ORD-DIRECT', 'currency' => 'gbp'],
            'shipping_metadata' => ['fulfilment_method' => 'delivery', 'selected_delivery_option' => ['rate' => 6.03]],
        ]);
    }

    #[TestWith(['pending'])]
    #[TestWith(['processing'])]
    #[TestWith(['ready_for_collection'])]
    #[TestWith(['shipped'])]
    #[TestWith(['delivered'])]
    #[TestWith(['collected'])]
    public function test_admin_can_record_receipt_once_without_changing_fulfilment(string $status): void
    {
        $collection = in_array($status, ['ready_for_collection', 'collected'], true);
        $order = $this->order(['status' => $status] + ($collection ? ['shipping_metadata' => ['fulfilment_method' => 'click_collect']] : []));
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin, 'sanctum');
        $url = "/api/admin/orders/{$order->id}/confirm-bank-payment";
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url, self::RECEIPT)->assertOk()->assertJsonPath('payment_status', 'paid')
                ->assertJsonPath('bank_transfer_details.amount_remaining', 0)
                ->assertJsonPath('bank_transfer_details.reference', 'ORD-DIRECT')->assertJsonPath('status', $status);
        }
        $this->assertSame($order->shipping_metadata, $order->fresh()->shipping_metadata);
        $this->assertDatabaseEmpty('dpd_pickup_orders');
        Http::assertNothingSent();
        $audit = AuditLog::where('model_type', Order::class)->where('model_id', $order->id)->where('action', 'updated')->sole();
        $this->assertSame($admin->id, $audit->admin_user_id);
        $this->assertSame('pending', $audit->changes['before']['payment_status']);
        $this->assertSame('paid', $audit->changes['after']['payment_status']);
    }

    public function test_only_an_admin_confirming_the_full_amount_can_record_a_transfer(): void
    {
        $order = $this->order();
        $url = "/api/admin/orders/{$order->id}/confirm-bank-payment";
        $this->postJson($url, self::RECEIPT)->assertUnauthorized();
        $this->actingAs(Customer::factory()->create(), 'sanctum')->postJson($url, self::RECEIPT)->assertForbidden();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        foreach ([
            ['amount_pence' => 2751],
            ['payment_received' => false, 'amount_pence' => 2751],
            ['payment_received' => true],
            ['payment_received' => true, 'amount_pence' => 27.51],
            ['payment_received' => true, 'amount_pence' => 2750],
            ['payment_received' => true, 'amount_pence' => 2752],
        ] as $invalid) {
            $this->postJson($url, $invalid)->assertUnprocessable();
        }
        $this->assertSame('pending', $order->refresh()->payment_status);
        $this->assertSame(2751, $order->bank_transfer_details['amount_remaining']);
    }

    #[TestWith([['payment_method' => 'card']])]
    #[TestWith([['stripe_payment_intent_id' => 'pi_legacy_transfer']])]
    #[TestWith([['bank_transfer_details' => ['provider' => 'stripe']]])]
    #[TestWith([['bank_transfer_details' => null]])]
    #[TestWith([['status' => 'cancelled']])]
    #[TestWith([['payment_status' => 'failed']])]
    #[TestWith([['payment_status' => 'manual_refund_pending']])]
    #[TestWith([['payment_status' => 'refunded']])]
    public function test_other_payment_types_and_ineligible_orders_cannot_be_confirmed(array $attributes): void
    {
        // Compare persisted values on both sides, since MySQL reorders JSON keys.
        $order = $this->order($attributes)->refresh();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum')
            ->postJson("/api/admin/orders/{$order->id}/confirm-bank-payment", self::RECEIPT)->assertUnprocessable();
        $this->assertSame($order->payment_status, $order->fresh()->payment_status);
        $this->assertSame($order->bank_transfer_details, $order->fresh()->bank_transfer_details);
    }
}
