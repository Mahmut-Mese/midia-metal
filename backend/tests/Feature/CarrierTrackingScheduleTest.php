<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Shipping\ShippingManager;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CarrierTrackingScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_tracking_runs_in_process_only_on_the_enabled_half_hour_and_reports_failures(): void
    {
        Http::preventStrayRequests();
        Event::fake([ScheduledTaskFailed::class]);
        $event = collect(app(Schedule::class)->events())->sole(fn ($event) => $event->getSummaryForDisplay() === 'shipping:refresh-tracking');
        $this->assertInstanceOf(CallbackEvent::class, $event);
        $this->assertTrue($event->withoutOverlapping);
        Order::factory()->create([
            'shipping_provider' => 'direct_carriers', 'shipping_status' => 'pre_transit',
            'shipping_metadata' => ['shipments' => [['provider' => 'palletways', 'shipment_id' => '123']]],
        ]);
        $shipping = $this->mock(ShippingManager::class);
        $shipping->expects('refreshTracking')->once()->andThrow(new RuntimeException('Offline'));

        $this->travelTo(now()->setTime(10, 0));
        config([
            'services.shipping.tracking_poll_enabled' => false,
            'services.shipping.carriers.palletways.tracking_poll_enabled' => false,
        ]);
        $this->artisan('schedule:run')->assertSuccessful();
        // Enabling both still runs the all-carrier command only once.
        config([
            'services.shipping.tracking_poll_enabled' => true,
            'services.shipping.carriers.palletways.tracking_poll_enabled' => true,
        ]);
        $this->travel(29)->minutes();
        $this->artisan('schedule:run')->assertSuccessful();
        Event::assertNotDispatched(ScheduledTaskFailed::class);
        $this->travel(1)->minute();
        $this->artisan('schedule:run')->run();
        Event::assertDispatchedTimes(ScheduledTaskFailed::class, 1);
        Http::assertNothingSent();
    }
}
