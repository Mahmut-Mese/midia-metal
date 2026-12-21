<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Customer;
use App\Models\Order;
use App\Services\StripeGateway;
use App\Services\StripeRefundAccounting;
use App\Shipping\PalletwaysCancellation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Fakes\StripeGatewayFake;
use Tests\TestCase;

class PalletwaysCancellationTest extends TestCase
{
    use RefreshDatabase;

    private AdminUser $admin;

    private StripeGatewayFake $gateway;

    private const SHIPMENT = [
        'provider' => 'palletways', 'shipment_id' => '101', 'consignment_reference' => 'MM123',
        'requires_confirmation' => false, 'status' => 'pre_transit',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin = AdminUser::factory()->create(), 'sanctum');
        $this->app->instance(StripeGateway::class, $this->gateway = new StripeGatewayFake);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_full_refund_warns_once_per_consignment_and_preserves_other_carriers_until_staff_resolve_it(): void
    {
        $shipments = [
            ['provider' => 'tuffnells', 'shipment_id' => 'TN0481290377', 'status' => 'pre_transit'],
            self::SHIPMENT + ['parcel_reference' => 'pallet_1'],
            self::SHIPMENT + ['parcel_reference' => 'pallet_2'],
        ];
        $customer = Customer::factory()->create();
        $order = Order::factory()->paid()->forCustomer($customer)->create([
            'total' => 100, 'shipping_metadata' => ['mode' => 'live', 'shipments' => $shipments],
        ]);
        $url = '/api/admin/orders/'.$order->id;
        $this->postJson($url.'/refund', ['amount' => 20])->assertOk()
            ->assertJsonPath('order.palletways_cancellation', null);
        $this->postJson($url.'/refund')->assertOk()
            ->assertJsonPath('order.payment_status', 'refunded')
            ->assertJsonPath('order.palletways_cancellation.required', true)
            ->assertJsonCount(1, 'order.palletways_cancellation.consignments')
            ->assertJsonPath('order.palletways_cancellation.consignments.0.reference', 'MM123')
            ->assertJsonPath('order.palletways_cancellation.consignments.0.draft', false)
            ->assertJsonPath('order.palletways_cancellation.consignments.0.uncertain', false)
            ->assertJsonPath('message', fn ($text) => str_contains($text, 'Palletways'));
        $this->deleteJson($url)->assertConflict();
        $this->getJson('/api/admin/orders')->assertJsonPath('data.0.palletways_cancellation.required', true);
        $token = $this->getJson($url)->assertOk()->json('palletways_cancellation.token');
        $payload = ['token' => $token, 'response' => 'Depot confirmed cancellation by phone'];
        $save = $url.'/shipping/palletways/cancellation';
        $this->postJson($save, $payload)->assertOk()
            ->assertJsonPath('palletways_cancellation.required', false)
            ->assertJsonPath('palletways_cancellation.response', $payload['response'])
            ->assertJsonPath('palletways_cancellation.recorded_at', fn ($time) => is_string($time));
        $this->postJson($save, $payload)->assertConflict();
        $this->getJson($url)->assertJsonPath('palletways_cancellation.required', false);
        $order->refresh();
        $this->assertSame($this->admin->id, $order->shipping_metadata['palletways_cancellation']['admin_id']);
        $this->assertEquals($shipments, $order->shipping_metadata['shipments']);
        $this->assertCount(2, $this->gateway->refundRequests);
        Http::assertNothingSent();

        $this->actingAs($customer, 'sanctum');
        $this->postJson($save, $payload)->assertForbidden();
        $this->getJson('/api/v1/customer/orders/'.$order->id)->assertOk()
            ->assertJsonMissingPath('shipping_metadata.palletways_cancellation')
            ->assertJsonMissingPath('palletways_cancellation')
            ->assertDontSee($payload['response']);
    }

    public function test_bank_refund_draft_requires_a_response_and_rejects_stale_or_concurrent_updates(): void
    {
        $draft = array_replace(self::SHIPMENT, ['requires_confirmation' => true]);
        $order = Order::factory()->cancelled()->create([
            'payment_status' => 'manual_refund_pending', 'shipping_metadata' => ['shipments' => [$draft]],
        ]);
        $url = '/api/admin/orders/'.$order->id;
        $token = $this->getJson($url)->assertJsonPath('palletways_cancellation.consignments.0.draft', true)
            ->json('palletways_cancellation.token');
        $this->postJson($url.'/confirm-bank-refund')->assertOk()->assertJsonPath('palletways_cancellation.required', true);
        $save = $url.'/shipping/palletways/cancellation';
        $this->postJson($save, ['token' => $token, 'response' => '   '])->assertUnprocessable();
        $payload = ['token' => $token, 'response' => 'Draft deleted in portal'];
        $lock = Cache::lock('carrier-booking:'.$order->id, 60);
        $lock->get(fn () => $this->postJson($save, $payload)->assertConflict());
        $order->update(['shipping_metadata' => ['shipments' => [self::SHIPMENT]]]);
        $this->postJson($save, $payload)->assertConflict();
        $this->getJson($url)->assertJsonPath('palletways_cancellation.required', true)
            ->assertJsonPath('palletways_cancellation.consignments.0.draft', false);
        Http::assertNothingSent();
    }

    public function test_webhook_refund_reconciliation_without_status_change_flags_an_uncertain_booking(): void
    {
        $order = Order::factory()->paid()->processing()->create([
            'total' => 100,
            'shipping_metadata' => [
                'palletways_booking' => ['reference' => 'MMPENDING', 'state' => 'pending'],
                'booking_attempts' => ['palletways' => 'pending'],
            ],
        ]);
        $this->gateway->refunds = [['id' => 're_123', 'status' => 'succeeded', 'amount' => 10000]];
        app(StripeRefundAccounting::class)->sync($order);
        $this->getJson('/api/admin/orders/'.$order->id)->assertOk()
            ->assertJsonPath('status', 'processing')
            ->assertJsonPath('palletways_cancellation.required', true)
            ->assertJsonPath('palletways_cancellation.consignments.0.uncertain', true)
            ->assertJsonPath('palletways_cancellation.consignments.0.reference', 'MMPENDING');
    }

    public function test_acknowledgement_only_covers_the_reviewed_consignments(): void
    {
        $order = Order::factory()->paid()->cancelled()->create([
            'shipping_metadata' => ['shipments' => [self::SHIPMENT]],
        ]);
        $url = '/api/admin/orders/'.$order->id;
        $save = $url.'/shipping/palletways/cancellation';
        $token = $this->getJson($url)->json('palletways_cancellation.token');
        $this->postJson($save, ['token' => $token, 'response' => 'Depot confirmed MM123'])->assertOk();
        $metadata = $order->fresh()->shipping_metadata;
        $metadata['shipments'][] = ['provider' => 'palletways', 'shipment_id' => '102', 'consignment_reference' => 'MM456'];
        $order->update(['shipping_metadata' => $metadata]);
        $updated = $this->getJson($url)->assertOk()
            ->assertJsonPath('palletways_cancellation.required', true)
            ->assertJsonPath('palletways_cancellation.response', null)
            ->assertJsonCount(2, 'palletways_cancellation.consignments')
            ->json('palletways_cancellation.token');
        $this->assertNotSame($token, $updated);
        $this->postJson($save, ['token' => $updated, 'response' => 'Both jobs confirmed cancelled'])->assertOk();
        $this->deleteJson($url)->assertOk();
    }

    public function test_no_cancellation_for_unbooked_rejected_simulated_or_completed_jobs(): void
    {
        foreach ([
            ['selected_delivery_option' => ['carrier_options' => ['palletways' => []]]],
            ['booking_attempts' => ['palletways' => 'rejected'], 'palletways_booking' => ['reference' => 'MM123', 'state' => 'pending']],
            ['mode' => 'mock', 'shipments' => [self::SHIPMENT]],
            ['shipments' => [array_replace(self::SHIPMENT, ['status' => 'delivered'])]],
            ['shipments' => [array_replace(self::SHIPMENT, ['status' => 'voided'])]],
        ] as $metadata) {
            $order = new Order(['status' => 'cancelled', 'shipping_metadata' => $metadata]);
            $this->assertNull(PalletwaysCancellation::forOrder($order));
        }
    }
}
