<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\DpdPickup;
use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\DpdCollectionClient;
use App\Shipping\DpdPickupOrders;
use Carbon\CarbonImmutable;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class DpdPickupWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private MockInterface $carrier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:55', 'Europe/London'));
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->carrier = $this->mock(DpdCollectionClient::class);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function readyOrder(float $weight = 1.25): Order
    {
        $order = Order::factory()->create(['payment_status' => 'paid', 'status' => 'processing']);
        $path = "shipping-labels/dpd/{$order->id}/label.html";
        Storage::disk('local')->put($path, '<html>Parcel label</html>');
        $order->update(['shipping_metadata' => [
            'parcels' => [['carrier' => 'dpd', 'reference' => 'parcel_1', 'weight' => $weight]],
            'shipments' => [['provider' => 'dpd', 'status' => 'pre_transit', 'parcel_reference' => 'parcel_1',
                'shipment_id' => "shipment-{$order->id}", 'tracking_number' => "parcel-{$order->id}", 'label_path' => $path]],
        ]]);
        app(DpdPickupOrders::class)->markReady($order);

        return $order;
    }

    private function slot(string $date, string $cutoff = '14:00'): array
    {
        return ['date' => $date, 'firstInArea' => '09:00', 'lastInArea' => '17:00', 'collectionCutOff' => $cutoff];
    }

    private function receipt(): array
    {
        return ['collectionCode' => '1234*12345*123456', 'collectionReference' => 'REF1234',
            'contactName' => 'Warehouse', 'email' => 'warehouse@example.test'];
    }

    private function cancel(Order $order, string $status, ?string $ref = null)
    {
        return $this->postJson("/api/admin/orders/{$order->id}/shipping/pickup/cancel", ['expected_status' => $status, 'reference' => $ref]);
    }

    public function test_shared_pickup_lifecycle_and_orders_marked_during_dispatch(): void
    {
        $first = $this->readyOrder(1.25);
        $second = $this->readyOrder(2.5);
        $late = null;
        $this->carrier->expects('availableDates')->andReturnUsing(function () use (&$late) {
            $late = $this->readyOrder();

            return [$this->slot('2026-12-10')];
        });
        $this->carrier->expects('book')->with('2026-12-10', '13:55', '17:00', 2, 3.75)->andReturn($this->receipt());
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $pickup = DpdPickup::sole();
        $this->assertSame('booked', $pickup->status);
        $this->assertSame(2, $pickup->orders()->count());
        $this->assertSame('ready', $late->dpdPickupOrder()->firstOrFail()->status);
        // An admin who still sees the old ready state cannot cancel a confirmed group by accident.
        $this->cancel($first, 'ready')->assertConflict();
        $this->cancel($first, 'booked', 'OLD-REF')->assertConflict();
        $this->carrier->expects('cancel')->with($pickup->collection_code, ['contactName' => 'Warehouse', 'email' => 'warehouse@example.test']);
        $this->cancel($first, 'booked', 'REF1234')->assertOk()->assertJsonPath('order.dpd_pickup.status', 'cancelled')
            ->assertJsonPath('order.dpd_pickup.reference', 'REF1234');
        $this->assertSame('cancelled', $pickup->fresh()->status);
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $second->id, 'status' => 'ready', 'dpd_pickup_id' => null]);
        $this->cancel($second, 'ready')->assertOk()->assertJsonPath('order.dpd_pickup', null)
            ->assertJsonPath('order.can_mark_dpd_ready', true);
        $this->cancel($late, 'ready')->assertOk();
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertDatabaseCount('dpd_pickups', 1);
    }

    public function test_removing_ready_mark_during_availability_check_prevents_booking(): void
    {
        $only = $this->readyOrder();
        $this->carrier->expects('availableDates')->andReturnUsing(function () use ($only) {
            $this->cancel($only, 'ready')->assertOk();

            return [$this->slot('2026-12-10')];
        });
        $this->carrier->shouldNotReceive('book', 'cancel');
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertDatabaseEmpty('dpd_pickups');
    }

    public function test_ambiguous_booking_is_not_resubmitted_or_cancelled_by_guessing(): void
    {
        $order = $this->readyOrder();
        $this->carrier->expects('availableDates')->andReturn([$this->slot('2026-12-10')]);
        $this->carrier->expects('book')->andThrow(new RuntimeException('Connection lost after submission'));
        $this->artisan('shipping:book-dpd-pickups')->assertFailed();
        $this->assertSame('needs_review', DpdPickup::sole()->status);
        $this->cancel($order, 'ready')->assertConflict();
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertDatabaseCount('dpd_pickups', 1);
    }

    public function test_only_confirmed_cancellation_releases_booked_parcels(): void
    {
        $order = $this->readyOrder();
        $this->carrier->expects('availableDates')->andReturn([$this->slot('2026-12-10')]);
        $this->carrier->expects('book')->andReturn($this->receipt());
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->carrier->expects('cancel')->andThrow(new BookingNotCreated('Cancellation rejected'));
        $this->cancel($order, 'booked', 'REF1234')->assertUnprocessable();
        $this->assertSame('booked', DpdPickup::sole()->status);
        $this->carrier->expects('cancel')->andThrow(new RuntimeException('Connection lost'));
        $this->cancel($order, 'booked', 'REF1234')->assertUnprocessable();
        $this->assertSame('needs_review', DpdPickup::sole()->status);
        $this->cancel($order, 'booked', 'REF1234')->assertConflict();
        $this->assertDatabaseHas('dpd_pickup_orders', ['order_id' => $order->id, 'status' => 'needs_review']);
    }

    public function test_saved_receipt_can_cancel_through_the_admin_route_using_original_contact(): void
    {
        $this->app->forgetInstance(DpdCollectionClient::class);
        $host = 'https://developers.api.customers.dpd.co.uk';
        $collection = $host.'/v1/customer/collection';
        $code = '0046*20715*038881';
        $cancelUrl = $collection.'/'.rawurlencode($code).'/actions/can';
        config([
            'services.shipping.mock' => false, 'services.shipping.carriers.dpd.base_url' => $host,
            'services.shipping.carriers.dpd.key' => 'test-key', 'services.shipping.carriers.dpd.secret' => 'test-secret',
            'services.shipping.from_name' => 'Workshop', 'services.shipping.from_email' => 'workshop@example.test',
            'services.shipping.from_phone' => '02012345678', 'services.shipping.from_country' => 'GB',
            'services.shipping.from_postcode' => 'IG6 3UG', 'services.shipping.from_address_line1' => '1 High Road',
            'services.shipping.from_city' => 'Ilford',
        ]);
        Http::fake([
            $host.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'fake-token']]),
            $collection.'/collection-dates*' => Http::response(['data' => [$this->slot('2026-12-10')]]),
            $collection => Http::response(['data' => ['collectionCode' => $code, 'collectionReference' => 'REF-01']]),
            $cancelUrl => Http::response(['data' => ['collectionCode' => $code]]),
        ]);
        $order = $this->readyOrder();
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        config(['services.shipping.from_email' => 'newcontact@example.test']);
        $this->cancel($order, 'booked', 'REF-01')->assertOk()->assertJsonPath('order.dpd_pickup.status', 'cancelled');
        [$cancellation] = Http::recorded(fn (Request $request) => $request->url() === $cancelUrl)->sole();
        $this->assertSame('POST', $cancellation->method());
        $this->assertJsonStringEqualsJsonString(
            '{"notificationDetails":{"contactName":"Workshop","email":"workshop@example.test"}}',
            $cancellation->body(),
        );
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $collection));
    }

    public function test_uses_next_available_open_date_and_does_not_repeat_an_existing_pickup(): void
    {
        $this->readyOrder();
        DpdPickup::create(['status' => 'booked', 'collection_date' => '2026-12-11']);
        $this->carrier->expects('availableDates')->andReturn([
            $this->slot('2026-12-10', '13:00'), $this->slot('2026-12-11'),
            $this->slot('2026-12-13'), $this->slot('2026-12-14'),
        ]);
        $this->carrier->expects('book')->with('2026-12-14', '09:00', '17:00', 1, 1.25)->andReturn($this->receipt());
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertDatabaseCount('dpd_pickups', 2);
    }

    public function test_scheduler_dispatches_ready_parcels_in_process_only_once(): void
    {
        $order = $this->readyOrder();
        $this->carrier->expects('availableDates')->andReturn([$this->slot('2026-12-10')]);
        $this->carrier->expects('book')->with('2026-12-10', '13:55', '17:00', 1, 1.25)->andReturn($this->receipt());

        $this->artisan('schedule:run')->assertSuccessful();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('booked', $order->dpdPickupOrder()->sole()->status);
        $this->assertSame('REF1234', DpdPickup::sole()->reference);
    }

    public function test_scheduler_reports_failed_booking_and_does_not_repeat_it(): void
    {
        Event::fake([ScheduledTaskFailed::class]);
        $this->readyOrder();
        $this->carrier->expects('availableDates')->andThrow(new BookingNotCreated('Unable to get collection dates.'));
        $this->carrier->shouldNotReceive('book');

        $this->artisan('schedule:run')->run();
        $this->artisan('schedule:run')->run();

        Event::assertDispatchedTimes(ScheduledTaskFailed::class, 1);
        $this->assertSame('failed', DpdPickup::sole()->status);
    }

    public function test_scheduler_runs_at_1355_london_in_winter_and_summer(): void
    {
        $event = collect(app(Schedule::class)->events())->sole(fn ($item) => $item->getSummaryForDisplay() === 'shipping:book-dpd-pickups');
        $this->assertInstanceOf(CallbackEvent::class, $event);
        $this->assertTrue($event->withoutOverlapping);
        foreach (['2026-12-10 13:55', '2026-06-10 12:55'] as $utc) {
            $scheduled = CarbonImmutable::parse($utc, 'UTC');
            $this->travelTo($scheduled);
            $this->assertTrue($event->isDue(app()));
            $this->travelTo($scheduled->subMinute());
            $this->assertFalse($event->isDue(app()));
            $this->travelTo($scheduled->addMinute());
            $this->assertFalse($event->isDue(app()));
        }
    }
}
