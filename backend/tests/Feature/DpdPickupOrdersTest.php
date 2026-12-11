<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\DpdPickup;
use App\Models\Order;
use App\Shipping\DpdPickupOrders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DpdPickupOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function labelledOrder(): Order
    {
        $order = Order::factory()->create(['payment_status' => 'paid', 'status' => 'processing']);
        $path = 'shipping-labels/dpd/'.$order->id.'/label.html';
        Storage::disk('local')->put($path, '<html>Label</html>');
        $order->update(['shipping_metadata' => [
            'selected_delivery_option' => ['parcels' => [
                ['carrier' => 'dpd', 'reference' => 'p1', 'weight' => 1.25],
                ['carrier' => 'palletways', 'reference' => 'p2', 'weight' => 120],
            ]],
            'shipments' => [
                ['provider' => 'dpd', 'parcel_reference' => 'p1', 'shipment_id' => 'S11', 'tracking_number' => 'P11', 'status' => 'pre_transit', 'label_path' => $path, 'label_disk' => 'local'],
                ['provider' => 'palletways', 'parcel_reference' => 'p2', 'status' => 'pre_transit'],
            ],
        ]]);

        return $order;
    }

    public function test_mark_ready_counts_only_dpd_parcels_and_never_books_during_the_admin_request(): void
    {
        $order = $this->labelledOrder();
        $path = '/api/admin/orders/'.$order->id;
        $this->postJson($path.'/shipping/pickup/ready')->assertUnauthorized();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->getJson($path)->assertOk()->assertJsonPath('can_mark_dpd_ready', true)->assertJsonPath('dpd_pickup', null);
        $this->assertSame(['parcel_count' => 1, 'weight_kg' => 1.25], DpdPickupOrders::parcelSummary($order));
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($path.'/shipping/pickup/ready')->assertOk()
                ->assertJsonPath('order.dpd_pickup.status', 'ready')->assertJsonPath('order.dpd_pickup.parcel_count', 1)
                ->assertJsonPath('order.can_mark_dpd_ready', false)->assertJsonMissingPath('order.dpd_pickup_order');
        }
        $this->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.dpd_pickup.status', 'ready');
        $this->assertDatabaseCount('dpd_pickup_orders', 1);
        $this->assertDatabaseCount('dpd_pickups', 0);
        $this->assertArrayNotHasKey('dpd_pickup_order', $order->load('dpdPickupOrder.pickup')->toArray());
        Http::assertNothingSent();
    }

    public function test_requires_all_dpd_parcels_to_be_paid_pre_transit_and_labelled(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $order = $this->labelledOrder();
        $path = '/api/admin/orders/'.$order->id.'/shipping/pickup/ready';
        foreach ([['status', 'shipped'], ['payment_status', 'refunded']] as [$attribute, $value]) {
            $original = $order->$attribute;
            $order->update([$attribute => $value]);
            $this->postJson($path)->assertUnprocessable();
            $order->update([$attribute => $original]);
        }
        $original = $order->shipping_metadata;
        foreach ([
            'fulfilment_method' => 'click_collect', 'shipments.0.parcel_reference' => 'some-other-parcel',
            'shipments.0.status' => 'in_transit', 'selected_delivery_option.parcels.0.weight' => null,
            'selected_delivery_option.parcels.2' => ['carrier' => 'dpd', 'reference' => 'unbooked', 'weight' => 1],
        ] as $key => $value) {
            $metadata = $original;
            data_set($metadata, $key, $value);
            $order->update(['shipping_metadata' => $metadata]);
            $this->postJson($path)->assertUnprocessable();
        }
        $order->update(['shipping_metadata' => $original]);
        Storage::disk('local')->delete($original['shipments'][0]['label_path']);
        $this->postJson($path)->assertUnprocessable()->assertJsonPath('message', 'Create the shipping label for every DPD parcel before marking this order ready for pickup.');
        $this->assertDatabaseEmpty('dpd_pickup_orders');
    }

    public function test_unknown_collection_cannot_be_overwritten_and_a_definitive_failure_can_be_requeued(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $order = $this->labelledOrder();
        $other = $this->labelledOrder();
        $pickup = DpdPickup::create(['status' => 'needs_review', 'reference' => 'SEARCHABLE', 'collection_code' => 'PRIVATE-ID',
            'collection_date' => '2026-12-11', 'parcel_count' => 2, 'error' => 'Confirm the previous request with DPD.',
            'contact' => ['email' => 'private@example.test']]);
        foreach ([$order, $other] as $member) {
            $member->dpdPickupOrder()->create(['dpd_pickup_id' => $pickup->id, 'status' => 'needs_review']);
        }
        $path = '/api/admin/orders/'.$order->id;
        $this->getJson($path)->assertOk()->assertJsonPath('dpd_pickup.reference', 'SEARCHABLE')
            ->assertJsonPath('dpd_pickup.collection_date', '2026-12-11')->assertJsonPath('dpd_pickup.order_count', 2)
            ->assertJsonPath('dpd_pickup.error', 'Confirm the previous request with DPD.')->assertDontSee('private@example.test');
        $this->postJson($path.'/shipping/pickup/ready')->assertConflict();
        $this->deleteJson($path)->assertConflict();
        $pickup->update(['status' => 'failed']);
        $pickup->orders()->update(['status' => 'failed']);
        $this->postJson($path.'/shipping/pickup/ready')->assertOk()->assertJsonPath('order.dpd_pickup.reference', null);
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $order->id, 'status' => 'ready', 'dpd_pickup_id' => null]);
    }

    public function test_legacy_single_dpd_parcel_requires_a_label_and_a_known_weight(): void
    {
        $order = $this->labelledOrder();
        $metadata = ['label_path' => $order->shipping_metadata['shipments'][0]['label_path'], 'label_disk' => 'local',
            'parcel_summary' => ['parcel_count' => 1, 'total_weight_kg' => 1.5]];
        $order->update(['shipping_provider' => 'dpd', 'shipping_shipment_id' => 'S1', 'tracking_number' => 'P1',
            'shipping_status' => 'pre_transit', 'shipping_metadata' => $metadata]);
        $this->assertSame(['parcel_count' => 1, 'weight_kg' => 1.5], DpdPickupOrders::parcelSummary($order));
        unset($metadata['parcel_summary']);
        $order->update(['shipping_metadata' => $metadata]);
        $this->assertNull(DpdPickupOrders::parcelSummary($order));
    }

    public function test_completed_delivery_can_be_deleted_after_its_confirmed_collection_date(): void
    {
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $order = $this->labelledOrder();
        $order->update(['status' => 'delivered']);
        $pickup = DpdPickup::create(['status' => 'booked', 'collection_date' => now('Europe/London')->subDay()->toDateString()]);
        $order->dpdPickupOrder()->create(['dpd_pickup_id' => $pickup->id, 'status' => 'booked']);
        $this->deleteJson('/api/admin/orders/'.$order->id)->assertOk();
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('dpd_pickups', ['id' => $pickup->id]);
    }

    public function test_simulated_labels_can_only_be_marked_for_simulated_collections(): void
    {
        $order = $this->labelledOrder();
        $metadata = $order->shipping_metadata;
        $metadata['mode'] = 'mock';
        $metadata['shipments'][0]['shipment_id'] = 'test_dpd_example';
        $metadata['shipments'][0]['label_path'] = 'shipping/labels/test_dpd_example.txt';
        Storage::disk('local')->put($metadata['shipments'][0]['label_path'], 'TEST LABEL');
        $order->update(['shipping_metadata' => $metadata]);
        config(['services.shipping.mock' => true]);
        $this->assertSame(['parcel_count' => 1, 'weight_kg' => 1.25], DpdPickupOrders::parcelSummary($order));
        config(['services.shipping.mock' => false]);
        $this->assertNull(DpdPickupOrders::parcelSummary($order));
    }
}
