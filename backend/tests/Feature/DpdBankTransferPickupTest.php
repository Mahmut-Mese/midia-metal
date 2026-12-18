<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use App\Shipping\DpdCollectionClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DpdBankTransferPickupTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $carrier;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.shipping.mock' => false,
            'services.shipping.carriers.dpd.base_url' => 'https://api.customers.dpd.co.uk',
        ]);
        Http::preventStrayRequests();
        Http::fake();
        Storage::fake('local');
        $this->carrier = $this->mock(DpdCollectionClient::class);
        $this->admin = AdminUser::factory()->create();
        $this->actingAs($this->admin, 'sanctum');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:55', 'Europe/London'));
    }

    private function labelledOrder(array $attributes = [], float $weight = 1.25): Order
    {
        $order = Order::factory()->create($attributes + [
            'payment_method' => 'bank_transfer', 'payment_status' => 'pending',
            'status' => 'processing', 'shipping_status' => 'pre_transit',
        ]);
        $path = "shipping-labels/dpd/{$order->id}/label.html";
        Storage::disk('local')->put($path, '<html>DPD parcel label</html>');
        $order->update(['shipping_metadata' => [
            'fulfilment_method' => 'delivery', 'mode' => 'live',
            'selected_delivery_option' => ['parcels' => [
                ['carrier' => 'dpd', 'reference' => 'parcel_1', 'weight' => $weight],
            ]],
            'booking_attempts' => ['dpd' => 'complete'],
            'shipments' => [[
                'provider' => 'dpd', 'status' => 'pre_transit', 'parcel_reference' => 'parcel_1',
                'shipment_id' => "shipment-{$order->id}", 'tracking_number' => sprintf('1550%010d', $order->id),
                'label_disk' => 'local', 'label_path' => $path,
            ]],
        ]]);

        return $order;
    }

    #[DataProvider('bankTransfers')]
    public function test_pending_bank_transfer_requires_staff_confirmation_without_changing_order_or_payment(string $method, ?string $intent): void
    {
        $order = $this->labelledOrder(['payment_method' => $method, 'stripe_payment_intent_id' => $intent]);
        $url = "/api/admin/orders/{$order->id}";
        $this->getJson($url)->assertOk()->assertJsonPath('can_mark_dpd_ready', true)
            ->assertJsonPath('dpd_pickup_payment_confirmation_required', true);
        $this->postJson($url.'/shipping/pickup/ready')->assertUnprocessable();
        $this->postJson($url.'/shipping/pickup/ready', ['payment_received' => false])->assertUnprocessable();
        $this->assertDatabaseEmpty('dpd_pickup_orders');

        $this->postJson($url.'/shipping/pickup/ready', ['payment_received' => true])->assertOk()
            ->assertJsonPath('order.dpd_pickup.status', 'ready')->assertJsonPath('order.dpd_pickup.parcel_count', 1)
            ->assertJsonPath('order.dpd_pickup_payment_confirmation_required', false)
            ->assertJsonPath('order.payment_status', 'pending');
        $this->assertDatabaseHas('dpd_pickup_orders', [
            'order_id' => $order->id, 'status' => 'ready',
            'payment_confirmed_by' => $this->admin->id, 'payment_confirmed_at' => now()->toDateTimeString(),
        ]);
        $this->assertSame('pending', $order->refresh()->payment_status);
        $this->assertSame('processing', $order->status);
        $this->assertSame($method, $order->payment_method);
        $this->assertSame($intent, $order->stripe_payment_intent_id);
        $this->assertDatabaseEmpty('dpd_pickups');
        $this->carrier->shouldNotHaveReceived('availableDates');
        $this->carrier->shouldNotHaveReceived('book');
        Http::assertNothingSent();
    }

    public static function bankTransfers(): array
    {
        return [
            'Stripe transfer' => ['bank_transfer', 'pi_waiting_for_transfer'],
            'manual transfer' => ['bank_transfer', null],
            'legacy transfer' => ['Direct Bank Transfer', null],
        ];
    }

    public function test_retry_preserves_the_original_confirmation_but_marking_again_after_undo_requires_a_new_one(): void
    {
        $order = $this->labelledOrder();
        $url = "/api/admin/orders/{$order->id}/shipping/pickup";
        $confirmedAt = now()->toDateTimeString();
        $this->postJson($url.'/ready', ['payment_received' => true])->assertOk();

        $this->travel(2)->minutes();
        $otherAdmin = AdminUser::factory()->create();
        $this->actingAs($otherAdmin, 'sanctum');
        $this->postJson($url.'/ready', ['payment_received' => true])->assertOk();
        $this->assertDatabaseCount('dpd_pickup_orders', 1);
        $this->assertDatabaseHas('dpd_pickup_orders', [
            'order_id' => $order->id, 'payment_confirmed_by' => $this->admin->id, 'payment_confirmed_at' => $confirmedAt,
        ]);

        $this->postJson($url.'/cancel', ['expected_status' => 'ready'])->assertOk()
            ->assertJsonPath('order.dpd_pickup', null)->assertJsonPath('order.dpd_pickup_payment_confirmation_required', true);
        $this->postJson($url.'/ready')->assertUnprocessable();
        $this->assertSame('cancelled', $order->dpdPickupOrder()->sole()->status);
        $this->postJson($url.'/ready', ['payment_received' => true])->assertOk();
        $this->assertDatabaseHas('dpd_pickup_orders', [
            'order_id' => $order->id, 'status' => 'ready',
            'payment_confirmed_by' => $otherAdmin->id, 'payment_confirmed_at' => now()->toDateTimeString(),
        ]);
        Http::assertNothingSent();
    }

    public function test_pending_bank_transfer_still_requires_an_active_delivery_with_a_saved_pre_transit_label(): void
    {
        $order = $this->labelledOrder();
        $url = "/api/admin/orders/{$order->id}";
        $metadata = $order->shipping_metadata;
        foreach ([
            ['payment_method' => 'card'],
            ['payment_status' => 'failed'],
            ['payment_status' => 'refunded', 'refunded_amount' => 0],
            ['status' => 'cancelled'],
            ['shipping_metadata' => array_replace($metadata, ['fulfilment_method' => 'click_collect'])],
            ['shipping_metadata' => array_replace_recursive($metadata, ['shipments' => [['status' => 'in_transit']]])],
        ] as $change) {
            $original = $order->only(array_keys($change));
            $order->update($change);
            $this->getJson($url)->assertOk()->assertJsonPath('can_mark_dpd_ready', false)
                ->assertJsonPath('dpd_pickup_payment_confirmation_required', false);
            $this->postJson($url.'/shipping/pickup/ready', ['payment_received' => true])->assertUnprocessable();
            $order->update($original);
        }
        Storage::disk('local')->delete($metadata['shipments'][0]['label_path']);
        $this->getJson($url)->assertOk()->assertJsonPath('can_mark_dpd_ready', false)
            ->assertJsonPath('dpd_pickup_payment_confirmation_required', false);
        $this->postJson($url.'/shipping/pickup/ready', ['payment_received' => true])->assertUnprocessable();
        $this->assertDatabaseEmpty('dpd_pickup_orders');
        Http::assertNothingSent();
    }

    public function test_scheduled_pickup_accepts_a_staff_confirmed_transfer_while_stripe_payment_is_pending(): void
    {
        $order = $this->labelledOrder(['status' => 'pending', 'stripe_payment_intent_id' => 'pi_waiting_for_transfer']);
        $url = "/api/admin/orders/{$order->id}";
        $this->postJson($url.'/shipping/pickup/ready', ['payment_received' => true])->assertOk();
        $this->carrier->shouldNotHaveReceived('availableDates');
        $this->carrier->shouldNotHaveReceived('book');
        $this->assertDatabaseEmpty('dpd_pickups');
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $order->id, 'status' => 'ready', 'dpd_pickup_id' => null]);
        $this->expectCollection(1, 1.25);
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertSame('booked', $order->dpdPickupOrder()->sole()->status);
        $this->assertSame('pending', $order->refresh()->payment_status);
        $this->assertSame('pending', $order->status);
        $this->assertSame('pi_waiting_for_transfer', $order->stripe_payment_intent_id);
        Http::assertNothingSent();
    }

    public function test_paid_and_staff_confirmed_parcels_share_one_scheduled_pickup(): void
    {
        $pending = $this->labelledOrder();
        $paid = $this->labelledOrder(['payment_method' => 'card', 'payment_status' => 'paid'], 2.5);
        $this->postJson("/api/admin/orders/{$pending->id}/shipping/pickup/ready", ['payment_received' => true])->assertOk();
        $this->getJson("/api/admin/orders/{$paid->id}")->assertOk()->assertJsonPath('dpd_pickup_payment_confirmation_required', false);
        $this->postJson("/api/admin/orders/{$paid->id}/shipping/pickup/ready")->assertOk();
        $this->assertDatabaseHas('dpd_pickup_orders', [
            'order_id' => $paid->id, 'payment_confirmed_by' => null, 'payment_confirmed_at' => null,
        ]);

        $this->expectCollection(2, 3.75);
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $pickup = $paid->dpdPickupOrder()->sole();
        $this->assertSame('booked', $pickup->status);
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $pending->id, 'status' => 'booked', 'dpd_pickup_id' => $pickup->dpd_pickup_id]);
        Http::assertNothingSent();
    }

    public function test_payment_is_checked_again_before_claiming_the_parcels_for_collection(): void
    {
        $order = $this->labelledOrder(['payment_status' => 'paid']);
        $this->postJson("/api/admin/orders/{$order->id}/shipping/pickup/ready")->assertOk();
        $this->carrier->expects('availableDates')->andReturnUsing(function () use ($order) {
            $order->update(['payment_status' => 'pending']);

            return [['date' => '2026-12-10', 'firstInArea' => '09:00', 'lastInArea' => '17:00', 'collectionCutOff' => '14:00']];
        });
        $this->carrier->shouldNotReceive('book');
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertDatabaseEmpty('dpd_pickups');
        $this->assertSame('cancelled', $order->dpdPickupOrder()->sole()->status);
        Http::assertNothingSent();
    }

    private function expectCollection(int $parcelCount, float $weight): void
    {
        $this->carrier->expects('availableDates')->andReturn([[
            'date' => '2026-12-10', 'firstInArea' => '09:00', 'lastInArea' => '17:00', 'collectionCutOff' => '14:00',
        ]]);
        $this->carrier->expects('book')->with('2026-12-10', '13:55', '17:00', $parcelCount, $weight)->andReturn([
            'collectionCode' => '1234*12345*123456', 'collectionReference' => 'REF1234',
        ]);
    }
}
