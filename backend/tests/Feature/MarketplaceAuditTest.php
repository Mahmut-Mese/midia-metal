<?php

namespace Tests\Feature;

use App\Channels\DispatchBlocked;
use App\Channels\MarketplaceClient;
use App\Models\AdminUser;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\DpdPickup;
use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\DpdCollectionClient;
use App\Shipping\DpdPickupService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class MarketplaceAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_model_events_keep_status_changes_without_customer_content_or_loaded_relations(): void
    {
        $order = Order::factory()->create([
            'customer_name' => 'Private Buyer', 'customer_email' => 'private@example.test',
            'shipping_metadata' => ['contact' => 'Private Recipient'], 'bank_transfer_details' => ['reference' => 'Private Bank'],
        ]);
        $message = ContactMessage::create([
            'order_id' => $order->id, 'name' => 'Private Buyer', 'email' => 'private@example.test',
            'subject' => 'Private Subject', 'message' => 'Private Message', 'reason' => 'Private Reason',
            'details' => 'Private Details', 'message_type' => 'order_request', 'request_type' => 'cancel',
            'request_status' => 'pending', 'read' => false,
        ]);
        $order->update(['notes' => 'Private Notes']);
        $order->update(['payment_status' => 'paid', 'shipping_metadata' => ['phone' => 'Private Phone']]);
        $message->update(['request_status' => 'approved', 'message' => 'Private Reply']);
        $message->load('order')->delete();
        $order->delete();

        $events = AuditLog::orderBy('id')->get();
        $this->assertCount(7, $events);
        $this->assertAuditChanges(['status' => 'pending', 'payment_status' => 'pending'], $events[0]->changes);
        $this->assertAuditChanges(['message_type' => 'order_request', 'request_type' => 'cancel', 'request_status' => 'pending', 'read' => false], $events[1]->changes);
        $this->assertNull($events[2]->changes);
        $this->assertAuditChanges(['before' => ['payment_status' => 'pending'], 'after' => ['payment_status' => 'paid']], $events[3]->changes);
        $this->assertAuditChanges(['before' => ['request_status' => 'pending'], 'after' => ['request_status' => 'approved']], $events[4]->changes);
        $this->assertSame('approved', $events[5]->changes['request_status']);
        $this->assertAuditChanges(['status' => 'pending', 'payment_status' => 'paid'], $events[6]->changes);
        $this->assertTrue($events->every(fn ($event) => $event->ip_address === null));
        $this->assertStringNotContainsStringIgnoringCase('private', $events->toJson());
    }

    private function assertAuditChanges(array $expected, ?array $actual): void
    {
        // MySQL can reorder JSON object keys. Keep the values and their types strict.
        $this->assertIsArray($actual);
        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual);
    }

    public function test_only_verified_amazon_personal_data_requests_are_logged_for_staff_and_scheduled_reads(): void
    {
        Http::preventStrayRequests();
        $order = Order::factory()->processing()->create([
            'order_channel' => 'amazon-uk', 'external_order_ref' => '123-4567890-1234567',
            'shipping_metadata' => ['marketplace' => ['seller' => 'seller', 'service' => 'STANDARD', 'programme' => 'seller_standard']],
        ]);
        $admin = AdminUser::factory()->create();
        $this->app['env'] = 'production';
        config([
            'marketplaces.amazon-uk' => ['enabled' => true, 'seller' => 'seller', 'service' => 'STANDARD',
                'carrier_code' => 'DPD', 'client_id' => 'test', 'client_secret' => 'test', 'refresh_token' => 'test'],
            'services.shipping.mock' => false,
            'services.shipping.carriers.dpd.base_url' => 'https://api.customers.dpd.co.uk',
            'services.shipping.carriers.dpd.key' => 'test', 'services.shipping.carriers.dpd.secret' => 'test',
        ]);
        $payload = ['order' => ['orderId' => $order->external_order_ref, 'salesChannel' => ['marketplaceId' => MarketplaceClient::UK],
            'recipient' => ['deliveryAddress' => ['name' => 'Private Recipient']], 'buyer' => ['buyerEmail' => 'private@example.test']]];
        Http::fake([
            'https://api.amazon.com/auth/o2/token' => Http::response(['access_token' => 'private-token']),
            MarketplaceClient::AMAZON.'/orders/*' => Http::sequence()->push($payload)->push($payload)->push($payload)
                ->push(['order' => ['orderId' => 'wrong-order']]),
        ]);
        $client = app(MarketplaceClient::class);
        $client->read($order, recipient: false);
        $client->read($order, recipient: true);
        $this->actingAs($admin, 'sanctum');
        $client->read($order, recipient: true, buyer: true);
        try {
            $client->read($order, recipient: true);
            $this->fail('Unverified order accepted.');
        } catch (DispatchBlocked) {
        }

        Http::assertSentCount(8);
        $events = AuditLog::where('action', 'like', 'amazon.%')->orderBy('id')->get();
        $this->assertSame(['amazon.recipient_read', 'amazon.buyer_recipient_read'], $events->pluck('action')->all());
        $this->assertSame([null, $admin->id], $events->pluck('admin_user_id')->all());
        foreach ($events as $event) {
            $this->assertSame(['order_id' => $order->id], $event->changes);
        }
        $this->assertStringNotContainsStringIgnoringCase('private', $events->toJson());
        $this->assertStringNotContainsString($order->external_order_ref, $events->toJson());
    }

    #[TestWith(['availability', 'failed'])]
    #[TestWith(['rejected', 'failed'])]
    #[TestWith(['unknown', 'needs_review'])]
    public function test_pickup_booking_keeps_raw_carrier_exceptions_out_of_storage_and_logs(string $failure, string $state): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 13:55', 'Europe/London'));
        Storage::fake('local');
        $order = Order::factory()->processing()->paid()->create();
        $path = "shipping-labels/dpd/{$order->id}/label.html";
        Storage::disk('local')->put($path, 'test');
        $order->update(['shipping_metadata' => [
            'parcels' => [['carrier' => 'dpd', 'reference' => 'parcel', 'weight' => 1]],
            'shipments' => [['provider' => 'dpd', 'status' => 'pre_transit', 'parcel_reference' => 'parcel',
                'shipment_id' => 'S1', 'tracking_number' => 'P1', 'label_path' => $path]],
        ]]);
        $order->dpdPickupOrder()->create(['status' => 'ready']);
        $carrier = $this->mock(DpdCollectionClient::class);
        $exception = $failure === 'unknown' ? new RuntimeException('Private Response') : new BookingNotCreated('Private Rejection');
        if ($failure === 'availability') {
            $carrier->expects('availableDates')->andThrow($exception);
            $carrier->shouldNotReceive('book');
        } else {
            $carrier->expects('availableDates')->andReturn([['date' => '2026-12-10', 'firstInArea' => '09:00', 'lastInArea' => '17:00', 'collectionCutOff' => '14:00']]);
            $carrier->expects('book')->andThrow($exception);
        }
        Exceptions::fake();
        Log::spy();
        $pickup = app(DpdPickupService::class)->bookReady();
        $this->assertSame($state, $pickup->status);
        $this->assertStringNotContainsString('Private', $pickup->error);
        Exceptions::assertNothingReported();
        if ($failure === 'unknown') {
            Log::shouldHaveReceived('warning')->once()->with('DPD pickup booking could not be confirmed.', ['pickup_id' => $pickup->id]);
        }
    }

    #[TestWith([true, 'booked'])]
    #[TestWith([false, 'needs_review'])]
    public function test_mixed_amazon_pickup_cancellation_does_not_forward_or_report_private_exceptions(bool $rejected, string $state): void
    {
        $pickup = DpdPickup::create(['status' => 'booked', 'reference' => 'ref', 'collection_code' => 'code', 'contact' => ['email' => 'private@example.test']]);
        $website = Order::factory()->processing()->paid()->create();
        $amazon = Order::factory()->processing()->create(['order_channel' => 'amazon-uk']);
        foreach ([$website, $amazon] as $order) {
            $order->dpdPickupOrder()->create(['status' => 'booked', 'dpd_pickup_id' => $pickup->id]);
        }
        $error = $rejected ? new BookingNotCreated('Private Rejection') : new RuntimeException('Private Response');
        $this->mock(DpdCollectionClient::class)->expects('cancel')->andThrow($error);
        Exceptions::fake();
        Log::spy();
        try {
            app(DpdPickupService::class)->cancel($website, 'booked', 'ref');
            $this->fail('Cancellation should have failed.');
        } catch (RuntimeException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('Private', $e->getMessage());
            $this->assertSame($e->getMessage(), $pickup->refresh()->error);
        }
        $this->assertSame($state, $pickup->status);
        $this->assertSame($state, $amazon->dpdPickupOrder->status);
        Exceptions::assertNothingReported();
        if (! $rejected) {
            Log::shouldHaveReceived('warning')->once()->with('DPD pickup cancellation could not be confirmed.', ['pickup_id' => $pickup->id]);
        }
    }
}
