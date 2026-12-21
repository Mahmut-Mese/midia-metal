<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\DirectCarrierGateway;
use App\Shipping\MockCarrierGateway;
use App\Shipping\ShippingGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CarrierOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.shipping.carriers.palletways.booking_enabled' => true,
            'services.shipping.carriers.tuffnells.enabled' => true,
            'services.shipping.carriers.tuffnells.booking_enabled' => true,
            'services.shipping.carriers.tuffnells.api_key' => 'fake-account',
        ]);
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function router(): DirectCarrierGateway
    {
        // Fakes let us exercise the live routing/cancellation policy with no
        // carrier credentials, purchases or actual labels.
        return new class extends DirectCarrierGateway
        {
            protected function gateway(string $carrier): ShippingGateway
            {
                return new MockCarrierGateway($carrier);
            }
        };
    }

    private function order(array $carriers = ['tuffnells', 'dpd', 'palletways'], bool $mock = false): Order
    {
        config(['services.shipping.mock' => $mock]);
        $parcels = array_map(fn ($carrier, $index) => [
            'carrier' => $carrier, 'reference' => 'parcel_'.$index, 'weight' => 10, 'length' => 40, 'width' => 30, 'height' => 20,
        ], $carriers, array_keys($carriers));
        $router = $this->router();
        $quote = $router->quote([], [], ['parcels' => $parcels])[0];
        $order = Order::factory()->paid()->create(['status' => 'processing', 'shipping_metadata' => ['selected_delivery_option' => $quote]]);
        $order->update($router->createLabel($order, ['parcels' => $parcels]));

        return $order->fresh();
    }

    public function test_mixed_cancellation_rejects_manual_carriers_before_any_tuffnells_cancellation(): void
    {
        $order = $this->order();
        $before = $order->shipping_metadata;
        try {
            $this->router()->voidShipment($order);
            $this->fail('DPD cancellation must be handled through the account.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Cancel DPD shipments', $exception->getMessage());
        }
        $this->assertSame($before, $order->refresh()->shipping_metadata);
        Http::assertNothingSent();
    }

    public static function disabledBookingPairs(): array
    {
        return [
            'pallet disabled' => ['tuffnells', 'palletways'],
            'long parcel disabled' => ['dpd', 'tuffnells'],
        ];
    }

    #[DataProvider('disabledBookingPairs')]
    public function test_disabled_carrier_blocks_the_first_mixed_booking_before_charging_another_carrier(string $first, string $disabled): void
    {
        config(['services.shipping.mock' => false, "services.shipping.carriers.$disabled.booking_enabled" => false]);
        $router = $this->router();
        $context = ['parcels' => [
            ['carrier' => $first, 'reference' => 'first', 'weight' => 4],
            ['carrier' => $disabled, 'reference' => 'second', 'weight' => 120],
        ]];
        $quote = $router->quote([], [], $context)[0];
        $order = Order::factory()->paid()->create(['shipping_metadata' => ['selected_delivery_option' => $quote]]);
        try {
            $router->createLabel($order, $context);
            $this->fail("The disabled $disabled account must block the mixed booking.");
        } catch (BookingNotCreated $exception) {
            $this->assertStringContainsString('not enabled', $exception->getMessage());
        }
        $this->assertArrayNotHasKey('booking_attempts', $order->refresh()->shipping_metadata);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Http::assertNothingSent();
    }

    public function test_admin_can_cancel_tuffnells_only_without_changing_dpd_or_palletways(): void
    {
        $order = $this->order();
        app()->instance(ShippingGateway::class, $this->router());
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $response = $this->postJson('/api/admin/orders/'.$order->id.'/shipping/void', ['carrier' => 'tuffnells'])->assertOk();
        $records = collect($response->json('shipping_metadata.shipments'))->keyBy('provider');
        $this->assertSame('voided', $records['tuffnells']['status']);
        $this->assertSame('pre_transit', $records['dpd']['status']);
        $this->assertSame('pre_transit', $records['palletways']['status']);
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/void', ['carrier' => 'unknown'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_a_delivered_parcel_does_not_mark_a_partially_cancelled_order_as_shipped(): void
    {
        Mail::fake();
        $order = $this->order(['dpd', 'tuffnells']);
        $meta = $order->shipping_metadata;
        $meta['shipments'][0]['status'] = 'delivered';
        $order->update(['shipping_metadata' => $meta]);
        app()->instance(ShippingGateway::class, $this->router());
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/void', ['carrier' => 'tuffnells'])
            ->assertOk()->assertJsonPath('shipping_status', 'failure')->assertJsonPath('status', 'processing');
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_rejected_booking_is_retryable_but_only_an_explicit_not_created_exception_clears_the_pending_attempt(): void
    {
        config(['services.shipping.mock' => true]);
        $router = new class extends DirectCarrierGateway
        {
            public int $attempts = 0;

            protected function gateway(string $carrier): ShippingGateway
            {
                return new class($carrier, $this) extends MockCarrierGateway
                {
                    public function __construct(string $carrier, private DirectCarrierGateway $router)
                    {
                        parent::__construct($carrier);
                    }

                    public function createLabel(Order $order, array $context = []): array
                    {
                        if (++$this->router->attempts === 1) {
                            throw new BookingNotCreated('Service unavailable; no booking sent.');
                        }

                        return parent::createLabel($order, $context);
                    }
                };
            }
        };
        $parcels = [['carrier' => 'dpd', 'reference' => 'dpd-1', 'weight' => 2]];
        $order = Order::factory()->create(['shipping_metadata' => ['selected_delivery_option' => $router->quote([], [], ['parcels' => $parcels])[0]]]);
        try {
            $router->createLabel($order, ['parcels' => $parcels]);
            $this->fail('First attempt should be rejected.');
        } catch (BookingNotCreated) {
            $this->assertSame('rejected', data_get($order->refresh()->shipping_metadata, 'booking_attempts.dpd'));
        }
        $result = $router->createLabel($order, ['parcels' => $parcels]);
        $this->assertSame('complete', data_get($result, 'shipping_metadata.booking_attempts.dpd'));
        $this->assertSame(2, $router->attempts);
    }

    public function test_admin_recovers_private_palletways_labels_without_booking_and_reuses_saved_documents(): void
    {
        $order = $this->order(['palletways', 'palletways']);
        $metadata = $order->shipping_metadata;
        foreach ($metadata['shipments'] as &$shipment) {
            $shipment['shipment_id'] = '99999918050857';
            $shipment['tracking_number'] = '300005277501320338091';
            unset($shipment['label_path'], $shipment['label_disk']);
        }
        unset($shipment);
        $order->update(['shipping_metadata' => $metadata]);
        $url = '/api/admin/orders/'.$order->id.'/shipping/palletways/labels';
        $this->postJson($url)->assertUnauthorized();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        config(['services.shipping.carriers.palletways.api_key' => 'private-test-key']);
        // Rebind the quote to the configured fake account using the same quoting
        // router; account changes must not be bypassed by the retrieval endpoint.
        $metadata['selected_delivery_option'] = $this->router()->quote([], [], ['parcels' => $metadata['selected_delivery_option']['parcels']])[0];
        $metadata['environment'] = $metadata['selected_delivery_option']['environment'];
        $order->update(['shipping_metadata' => $metadata]);
        Http::fake(['api.palletways.com/getLabelsById/*' => Http::response('%PDF-1.7 test consignment', 200)]);
        $response = $this->postJson($url)->assertOk();
        $records = $response->json('shipping_metadata.shipments');
        $this->assertCount(2, $records);
        $this->assertSame($records[0]['label_path'], $records[1]['label_path']);
        $this->assertTrue($records[0]['label_review_required']);
        Storage::disk('public')->assertMissing($records[0]['label_path']);
        $this->get('/api/admin/orders/'.$order->id.'/shipping/label/download?shipment=1')->assertOk()->assertDownload();
        $this->postJson($url)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), '/getLabelsById/99999918050857'));
    }

    public function test_admin_can_replace_an_error_pdf_once_per_consignment_and_failed_refresh_preserves_the_saved_document(): void
    {
        config(['services.shipping.carriers.palletways.api_key' => 'private-test-key']);
        $order = $this->order(['palletways', 'palletways']);
        $metadata = $order->shipping_metadata;
        $path = 'shipping-labels/palletways/old.pdf';
        Storage::disk('local')->put($path, '%PDF-1.7 simulated error');
        foreach ($metadata['shipments'] as &$shipment) {
            $shipment['shipment_id'] = '99999918050857';
            $shipment['label_path'] = $path;
            $shipment['label_review_required'] = true;
        }
        unset($shipment);
        $order->update(['shipping_metadata' => $metadata]);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping/palletways/labels';
        Http::fake(['api.palletways.com/getLabelsById/99999918050857*' => Http::sequence()
            ->push('Not ready')
            ->push('%PDF-1.7 corrected label')]);

        $this->postJson($url, ['force_refresh' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('force_refresh');
        $this->postJson($url, ['force_refresh' => false])->assertOk();
        Http::assertNothingSent();
        $this->postJson($url, ['force_refresh' => true])->assertUnprocessable();
        $this->assertSame($path, $order->refresh()->shipping_metadata['shipments'][0]['label_path']);
        Storage::disk('local')->assertExists($path);
        $records = $this->postJson($url, ['force_refresh' => true])->assertOk()->json('shipping_metadata.shipments');
        $this->assertNotSame($path, $records[0]['label_path']);
        $this->assertSame($records[0]['label_path'], $records[1]['label_path']);
        $this->assertSame('%PDF-1.7 corrected label', Storage::disk('local')->get($records[0]['label_path']));
        $this->assertTrue($records[0]['label_review_required']);
        $this->postJson($url)->assertOk();
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_tracking_poll_is_bounded_and_skips_completed_or_unbooked_orders(): void
    {
        $first = $this->order(['dpd'], true);
        $second = $this->order(['palletways'], true);
        $completed = $this->order(['tuffnells'], true);
        $completed->update(['shipping_status' => 'delivered', 'status' => 'delivered']);
        $unbooked = Order::factory()->create(['shipping_provider' => 'direct_carriers', 'shipping_metadata' => []]);
        $this->artisan('shipping:refresh-tracking --limit=1')->expectsOutput('1 refreshed; 0 failed. No bookings created.')->assertExitCode(0);
        $this->assertNotNull(data_get($first->refresh()->shipping_metadata, 'tracking_polled_at'));
        $this->assertNull(data_get($second->refresh()->shipping_metadata, 'tracking_polled_at'));
        $this->artisan('shipping:refresh-tracking --limit=1')->assertExitCode(0);
        $this->assertNotNull(data_get($second->refresh()->shipping_metadata, 'tracking_polled_at'));
        $this->assertNull(data_get($completed->refresh()->shipping_metadata, 'tracking_polled_at'));
        $this->assertNull(data_get($unbooked->refresh()->shipping_metadata, 'tracking_polled_at'));
        Http::assertNothingSent();
    }

    public function test_palletways_poll_only_requests_its_own_scans_and_preserves_other_carriers_in_mixed_orders(): void
    {
        Mail::fake();
        config([
            'services.shipping.tracking_poll_enabled' => false,
            'services.shipping.carriers.palletways.tracking_poll_enabled' => true,
            'services.shipping.carriers.palletways.api_key' => 'test-only',
            'services.shipping.carriers.palletways.status_map' => [],
        ]);
        $dpd = $this->order(['dpd']);
        $refunded = $this->order(['palletways']);
        $refunded->update(['payment_status' => 'refunded']);
        $mixed = $this->order(['dpd', 'palletways']);
        $metadata = $mixed->shipping_metadata;
        $metadata['shipments'][1]['shipment_id'] = '123';
        $metadata['shipments'][1]['tracking_number'] = null;
        $otherCarrier = $metadata['shipments'][0];
        $metadata['shipments'] = array_reverse($metadata['shipments']);
        $mixed->update(['shipping_metadata' => $metadata, 'tracking_number' => null, 'shipping_shipment_id' => '123']);
        Http::fake([
            'api.palletways.com/constatusbyid/123*' => Http::response(['Detail' => ['Data' => ['dc_syscon' => '234']]]),
            'api.palletways.com/getNotes/trackingid/234*' => Http::response(['Detail' => ['Data' => [
                ['TrackingID' => '234', 'StatusCode' => 900, 'NoteType' => 'POD'],
            ]]]),
        ]);
        $this->travelTo(now()->setTime(10, 30));
        $this->artisan('schedule:run')->assertSuccessful();
        $this->assertNull(data_get($dpd->refresh()->shipping_metadata, 'tracking_polled_at'));
        $this->assertNull(data_get($refunded->refresh()->shipping_metadata, 'tracking_polled_at'));
        $shipments = collect($mixed->refresh()->shipping_metadata['shipments'])->keyBy('provider');
        $this->assertSame('delivered', $shipments['palletways']['status']);
        $this->assertSame('234', $shipments['palletways']['tracking_number']);
        $this->assertSame('234', $mixed->tracking_number);
        $this->assertSame('123', $mixed->shipping_shipment_id);
        $this->assertSame($otherCarrier, $shipments['dpd']);
        $this->assertSame('processing', $mixed->status);

        // The open DPD shipment does not consume the next Palletways batch.
        $this->artisan('shipping:refresh-tracking --palletways-only --limit=1')
            ->expectsOutput('0 refreshed; 0 failed. No bookings created.')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
        Mail::assertNothingSent();
    }

    public function test_not_sent_draft_is_read_only_then_tracks_portal_confirmation_and_completion(): void
    {
        Mail::fake();
        config([
            'services.shipping.carriers.palletways.api_key' => 'test-only',
            'services.shipping.carriers.palletways.status_map' => [],
        ]);
        $order = $this->order(['palletways']);
        $metadata = $order->shipping_metadata;
        $metadata['shipments'][0]['shipment_id'] = '123';
        $metadata['shipments'][0]['tracking_number'] = null;
        $metadata['shipments'][0]['requires_confirmation'] = true;
        $order->update(['shipping_metadata' => $metadata]);
        Http::fake([
            'api.palletways.com/constatusbyid/123*' => Http::sequence()
                ->push(['Detail' => ['Data' => ['status' => 'not sent', 'dc_syscon' => '234']]])
                ->push(['Response' => ['Detail' => ['Data' => [['id' => '123', 'status' => 'sent', 'dc_syscon' => '234']]]]]),
            'api.palletways.com/getNotes/trackingid/234*' => Http::sequence()
                ->push(['Detail' => ['Data' => [['TrackingID' => '234', 'StatusCode' => 675]]]])
                ->push(['Detail' => ['Data' => [['TrackingID' => '234', 'StatusCode' => 800]]]])
                ->push(['Detail' => ['Data' => [['TrackingID' => '234', 'StatusCode' => 900]]]]),
        ]);
        $command = 'shipping:refresh-tracking --palletways-only';
        $this->artisan($command)->assertSuccessful();
        $this->assertTrue($order->refresh()->shipping_metadata['shipments'][0]['requires_confirmation']);
        $this->assertSame('pre_transit', $order->shipping_status);
        $this->artisan($command)->assertSuccessful();
        $this->assertFalse($order->refresh()->shipping_metadata['shipments'][0]['requires_confirmation']);
        $this->assertSame('on_hold', $order->shipping_status);
        $this->assertSame('processing', $order->status);
        Mail::assertNothingSent();
        $this->artisan($command)->assertSuccessful();
        $this->assertSame('out_for_delivery', $order->refresh()->shipping_status);
        $this->assertSame('shipped', $order->status);
        $this->artisan($command)->assertSuccessful();
        $this->assertSame('delivered', $order->refresh()->status);
        $this->artisan($command)->assertSuccessful();
        Http::assertSentCount(5);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
        Mail::assertSentCount(2);
    }

    public function test_failed_tracking_does_not_starve_the_next_order(): void
    {
        $failed = $this->order(['dpd'], true);
        $healthy = $this->order(['tuffnells'], true);
        $metadata = $failed->shipping_metadata;
        $metadata['environment'] = 'old-account';
        $failed->update(['shipping_metadata' => $metadata]);
        $this->artisan('shipping:refresh-tracking --limit=1')->expectsOutput('0 refreshed; 1 failed. No bookings created.')->assertExitCode(1);
        $this->assertNotNull(data_get($failed->refresh()->shipping_metadata, 'tracking_polled_at'));
        $this->artisan('shipping:refresh-tracking --limit=1')->expectsOutput('1 refreshed; 0 failed. No bookings created.')->assertExitCode(0);
        $this->assertNotNull(data_get($healthy->refresh()->shipping_metadata, 'tracking_polled_at'));
        Http::assertNothingSent();
    }

    public function test_partial_palletways_label_failure_preserves_the_download_and_retry_never_rebooks(): void
    {
        config(['services.shipping.carriers.palletways.api_key' => 'private-test-key']);
        $order = $this->order(['palletways', 'palletways']);
        $metadata = $order->shipping_metadata;
        foreach ($metadata['shipments'] as $index => &$shipment) {
            $shipment['shipment_id'] = (string) (12345 + $index);
            unset($shipment['label_path'], $shipment['label_disk']);
        }
        unset($shipment);
        $order->update(['shipping_metadata' => $metadata]);
        $attempts = [];
        Http::fake(function (Request $request) use (&$attempts) {
            $id = basename(parse_url($request->url(), PHP_URL_PATH));
            $attempts[$id] = ($attempts[$id] ?? 0) + 1;

            return $id === '12346' && $attempts[$id] === 1
                ? Http::response([], 503) : Http::response('%PDF-1.7 test label');
        });
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping/palletways/labels';
        $this->postJson($url)->assertUnprocessable();
        $savedPath = data_get($order->refresh()->shipping_metadata, 'shipments.0.label_path');
        Storage::disk('local')->assertExists($savedPath);
        $this->postJson($url)->assertOk();
        $this->assertSame(['12345' => 1, '12346' => 2], $attempts);
        $this->assertSame($savedPath, data_get($order->refresh()->shipping_metadata, 'shipments.0.label_path'));
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET' || str_contains($request->url(), 'createconsignment'));
    }

    public function test_palletways_account_check_does_not_expose_credentials_or_book_shipments(): void
    {
        config(['services.shipping.carriers.palletways.api_key' => 'private-test-key']);
        Http::fake(['api.palletways.com/availableServices/*' => Http::response(['Status' => ['Code' => 'OK'], 'Service' => []])]);
        $this->artisan('shipping:check-carrier palletways --postcode="SW1A 1AA"')
            ->expectsOutput('Palletways account access verified.')
            ->doesntExpectOutputToContain('private-test-key')->assertExitCode(0);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }
}
