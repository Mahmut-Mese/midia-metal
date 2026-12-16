<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Shipping\PalletwaysGateway;
use App\Shipping\ShippingQuoteException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PalletwaysGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.shipping.carriers.palletways' => ['base_url' => 'https://api.palletways.com', 'api_key' => 'private-test-key'],
            'services.shipping.from_country' => 'GB', 'services.shipping.from_postcode' => 'IG6 3UG',
        ]);
    }

    public function test_does_not_substitute_a_freight_price_or_free_shipping_for_a_live_quote(): void
    {
        Http::fake();
        try {
            (new PalletwaysGateway)->quote(['postcode' => 'SW1A 1AA'], [], [
                'parcels' => [$this->pallet()], 'freight_plan' => ['flat_rate' => 25, 'rate_available' => true],
            ]);
            $this->fail('Account pricing is required.');
        } catch (ShippingQuoteException $e) {
            $this->assertSame('palletways_pricebook_disabled', $e->reason);
            $this->assertStringContainsString('delivery pricing has not been enabled', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    #[DataProvider('oversizedPallets')]
    public function test_oversized_pallets_require_a_depot_quote(string $field, float $value): void
    {
        Http::fake();
        config(['services.shipping.carriers.palletways.pricebook_enabled' => true]);
        $pallet = array_merge($this->pallet(), [$field => $value]);
        try {
            (new PalletwaysGateway)->quote(['postcode' => 'SW1A 1AA'], [], ['parcels' => [$pallet]]);
            $this->fail('Oversized pallet should need a depot quote.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('exceeds the Palletways', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public static function oversizedPallets(): array
    {
        return [['length', 120.01], ['width', 120.01], ['height', 220.01], ['weight', 750.01]];
    }

    public function test_no_live_booking_is_sent_without_verified_quote_and_complete_account_schema(): void
    {
        Http::fake();
        try {
            (new PalletwaysGateway)->createLabel(new Order, [
                'parcels' => [$this->pallet()],
                'selected_delivery_option' => ['provider' => 'palletways', 'service_code' => 'A', 'rate' => 25],
            ]);
            $this->fail('Do not create a consignment from incomplete account details.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('booking is not enabled', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_available_services_uses_documented_route_and_keeps_availability_separate_from_rates(): void
    {
        $carrierData = ['Status' => ['Code' => 'OK'], 'Service' => [['ServiceCode' => 'B', 'ServiceName' => 'Economy', 'ServiceDaysMin' => 2, 'ServiceDaysMax' => 3]]];
        Http::fake(['api.palletways.com/*' => Http::response($carrierData)]);
        $services = (new PalletwaysGateway)->availableServices(['country' => 'GB', 'postcode' => 'SW1A 1AA']);

        $this->assertSame($carrierData, $services);
        $this->assertArrayNotHasKey('rate', $services);
        Http::assertSent(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === '/availableServices/D/GB/IG6%203UG/GB/SW1A%201AA'
            && $request['apikey'] === 'private-test-key' && $request['outputformat'] === 'json');
    }

    #[DataProvider('serviceFailures')]
    public function test_service_failures_identify_the_problem_without_exposing_carrier_data(int $status, string $body, string $reason): void
    {
        Http::fake(['api.palletways.com/*' => Http::response($body, $status)]);
        try {
            (new PalletwaysGateway)->availableServices(['country' => 'GB', 'postcode' => 'SW1A 1AA']);
            $this->fail('An unsuccessful service response cannot supply availability.');
        } catch (ShippingQuoteException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame('palletways', $e->carrier);
            $this->assertStringNotContainsString('private-test-key', $e->getMessage());
            $this->assertStringNotContainsString('private-carrier-details', $e->getMessage());
        }
    }

    public static function serviceFailures(): array
    {
        return [
            'unauthorised account' => [401, 'private-carrier-details', 'palletways_authentication_failed'],
            'forbidden account' => [403, 'private-carrier-details', 'palletways_authentication_failed'],
            'rate limited' => [429, 'private-carrier-details', 'palletways_service_unreachable'],
            'carrier outage' => [503, 'private-carrier-details', 'palletways_service_unreachable'],
            'request rejected' => [400, 'private-carrier-details', 'palletways_request_rejected'],
            'malformed response' => [200, 'private-carrier-details', 'palletways_response_invalid'],
            'carrier rejected data' => [200, '{"Status":{"Code":"ERROR","Description":"private-carrier-details"}}', 'palletways_request_rejected'],
        ];
    }

    public function test_tracking_keeps_raw_carrier_notes_without_guessing_a_delivered_status(): void
    {
        $id = '300005277501320338091';
        Http::fake(['api.palletways.com/*' => Http::response([
            'Status' => ['Code' => 'OK'], 'Result' => ['TrackingID' => $id, 'SysNote' => [
                ['Status_Code' => '999', 'NoteText' => 'Delivered to depot for onward delivery', 'Note_Date' => '2026-12-01', 'Note_Time' => '09:30:00'],
                ['Status_Code' => '100', 'NoteText' => 'Collected', 'Note_Date' => '2026-11-30', 'Note_Time' => '14:00:00'],
            ]],
        ])]);
        $order = new Order([
            'shipping_provider' => 'palletways', 'shipping_status' => 'in_transit',
            'shipping_metadata' => ['shipments' => [[
                'provider' => 'palletways', 'tracking_number' => $id, 'shipment_id' => '99999918050857', 'status' => 'in_transit',
            ]]],
        ]);
        $result = (new PalletwaysGateway)->track($order);

        $this->assertSame('in_transit', $result['shipping_status']);
        $shipment = $result['shipping_metadata']['shipments'][0];
        $this->assertSame('in_transit', $shipment['status']);
        $this->assertSame('999', $shipment['carrier_status_code']);
        $this->assertSame('Delivered to depot for onward delivery', $shipment['tracking_detail']);
        $this->assertCount(2, $shipment['tracking_events']);
        Http::assertSent(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === '/getNotes/trackingid/'.$id);
    }

    public static function unusableTrackingIds(): array
    {
        return [
            [['dc_syscon' => '0000'], false],
            [['dc_syscon' => '234', 'status' => 'deleted'], false],
            [['dc_syscon' => '234', 'id' => '456'], true],
            [['dc_syscon' => '234', 'con_no' => 'wrong'], true],
            [[['dc_syscon' => '234'], ['dc_syscon' => '345']], true],
        ];
    }

    #[DataProvider('unusableTrackingIds')]
    public function test_tracking_never_promotes_a_draft_with_a_missing_or_unmatched_tracking_id(array $data, bool $conflict): void
    {
        Http::fake(['api.palletways.com/constatusbyid/123*' => Http::response(['Detail' => ['Data' => $data]])]);
        $order = new Order(['shipping_metadata' => ['shipments' => [[
            'provider' => 'palletways', 'shipment_id' => '123', 'consignment_reference' => 'ours',
            'status' => 'pre_transit', 'requires_confirmation' => true,
        ]]]]);
        if ($conflict) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('different consignment');
        }
        $result = (new PalletwaysGateway)->track($order);
        $this->assertTrue($result['shipping_metadata']['shipments'][0]['requires_confirmation']);
        $this->assertSame('pre_transit', $result['shipping_status']);
        Http::assertSentCount(1);
    }

    public static function ukLifecycle(): array
    {
        return [
            [100, 'pre_transit'], [300, 'in_transit'], [350, 'in_transit'],
            [500, 'in_transit'], [525, 'in_transit'], [530, 'in_transit'],
            [550, 'in_transit'], [675, 'on_hold'], [700, 'in_transit'],
            [800, 'out_for_delivery'], [900, 'delivered'],
        ];
    }

    #[DataProvider('ukLifecycle')]
    public function test_uk_codes_work_without_a_depot_map_and_ignore_other_jobs_and_attachments(int $code, string $expected): void
    {
        Http::fake(['api.palletways.com/getNotes/trackingid/12345*' => Http::response(['Detail' => ['Data' => [
            ['TrackingID' => '12345', 'StatusCode' => $code, 'NoteTime' => '11:00:00'],
            ['TrackingID' => '12345', 'StatusCode' => 900, 'NoteType' => ' img ', 'NoteTime' => '11:01:00'],
            ['TrackingID' => '12345', 'StatusCode' => 900, 'NoteType' => 'IMAGE SCANNED', 'NoteTime' => '11:02:00'],
            ['TrackingID' => '12346', 'StatusCode' => 900, 'NoteTime' => '11:03:00'],
        ]]])]);
        $order = new Order(['shipping_provider' => 'palletways', 'shipping_status' => 'pre_transit', 'tracking_number' => '12345']);
        $result = (new PalletwaysGateway)->track($order);
        $this->assertSame($expected, $result['shipping_status']);
        $this->assertSame((string) $code, $result['shipping_metadata']['shipments'][0]['carrier_status_code']);
        Http::assertSentCount(1);
    }

    public function test_numeric_depot_overrides_take_priority_without_disabling_other_uk_codes(): void
    {
        config(['services.shipping.carriers.palletways.status_map' => ['800' => 'in_transit']]);
        Http::fake(['api.palletways.com/getNotes/trackingid/12345*' => Http::sequence()
            ->push(['Detail' => ['Data' => [['StatusCode' => '800']]]])
            ->push(['Detail' => ['Data' => [['StatusCode' => '900']]]])]);
        $order = new Order(['shipping_provider' => 'palletways', 'shipping_status' => 'pre_transit', 'tracking_number' => '12345']);
        $gateway = new PalletwaysGateway;
        $this->assertSame('in_transit', $gateway->track($order)['shipping_status']);
        $this->assertSame('delivered', $gateway->track($order)['shipping_status']);
    }

    public function test_existing_label_is_fetched_privately_and_flagged_for_pdf_review(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Http::fake(['api.palletways.com/*' => Http::response('%PDF-1.7 existing label', 200, ['Content-Type' => 'application/pdf'])]);
        $label = (new PalletwaysGateway)->downloadLabelById('99999918050857');

        $this->assertSame('local', $label['label_disk']);
        $this->assertTrue($label['label_review_required']);
        Storage::disk('local')->assertExists($label['label_path']);
        Storage::disk('public')->assertMissing($label['label_path']);
        Http::assertSent(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH) === '/getLabelsById/99999918050857');
    }

    public function test_depot_status_mapping_handles_lowercase_fields_without_guessing_from_notes(): void
    {
        config(['services.shipping.carriers.palletways.status_map' => ['TEST-DELIVERED' => 'delivered']]);
        Http::fake(['api.palletways.com/*' => Http::response([
            'Status' => ['Code' => 'OK'], 'Result' => ['tracking_id' => '123456789', 'SysNote' => [
                ['status_code' => 'TEST-DELIVERED', 'note_text' => 'Signed for', 'note_date' => '2026-12-04', 'note_time' => '11:00:00'],
                ['status_code' => 'UNKNOWN', 'note_text' => 'Collected', 'note_date' => '2026-12-03', 'note_time' => '12:00:00'],
            ]],
        ])]);
        $order = new Order(['shipping_provider' => 'palletways', 'shipping_status' => 'in_transit', 'tracking_number' => '123456789']);
        $result = (new PalletwaysGateway)->track($order);
        $this->assertSame('delivered', $result['shipping_status']);
        $this->assertSame('TEST-DELIVERED', $result['shipping_metadata']['shipments'][0]['carrier_status_code']);
        $this->assertSame('Pallet delivery', $result['shipping_metadata']['shipments'][0]['service']);
        $this->assertSame('Signed for', $result['shipping_metadata']['shipments'][0]['tracking_detail']);
    }

    public function test_unknown_status_never_regresses_a_delivered_consignment(): void
    {
        config(['services.shipping.carriers.palletways.status_map' => ['TEST-COLLECTED' => 'in_transit']]);
        Http::fake(['api.palletways.com/*' => Http::response(['Status' => ['Code' => 'OK'], 'Result' => ['status_code' => 'TEST-COLLECTED', 'note_text' => 'Earlier event']])]);
        $order = new Order(['shipping_provider' => 'palletways', 'shipping_status' => 'delivered', 'tracking_number' => '123456789']);
        $this->assertSame('delivered', (new PalletwaysGateway)->track($order)['shipping_status']);
    }

    public function test_paperwork_and_later_notes_do_not_hide_or_reverse_proof_of_delivery(): void
    {
        $date = ['NoteDate' => '2026-12-04', 'TrackingID' => '12345'];
        Http::fake(['api.palletways.com/*' => Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
            ['NoteTime' => '17:54:43', 'StatusCode' => '0', 'NoteType' => 'IMG', 'NoteText' => 'paperwork.jpg'] + $date,
            ['NoteTime' => '17:54:42', 'StatusCode' => '900', 'NoteType' => 'POD', 'NoteText' => 'Signed for'] + $date,
            ['NoteTime' => '16:00:00', 'StatusCode' => '100'] + $date,
            ['NoteTime' => '18:00:00', 'StatusCode' => '100'] + $date,
        ]]])]);
        $order = new Order(['shipping_provider' => 'palletways', 'shipping_status' => 'in_transit', 'tracking_number' => '12345']);
        $result = (new PalletwaysGateway)->track($order);
        $shipment = $result['shipping_metadata']['shipments'][0];
        $this->assertSame('delivered', $result['shipping_status']);
        $this->assertSame('900', $shipment['carrier_status_code']);
        $this->assertSame('Signed for', $shipment['tracking_detail']);
        $this->assertCount(4, $shipment['tracking_events']);
        $this->assertSame('IMG', $shipment['tracking_events'][2]['NoteType']);
    }

    public function test_only_notes_for_this_consignment_with_an_approved_status_change_its_state(): void
    {
        config(['services.shipping.carriers.palletways.status_map' => ['900' => 'delivered', '100' => 'in_transit']]);
        Http::fake(['api.palletways.com/*' => Http::response(['Detail' => ['Data' => [
            ['TrackingID' => '12345', 'StatusCode' => '100', 'NoteTime' => '09:00:01'],
            ['TrackingID' => '12345', 'StatusCode' => '0', 'NoteType' => 'IMG', 'NoteTime' => '09:00:02'],
            ['TrackingID' => '12345', 'StatusCode' => 'UNKNOWN', 'NoteText' => 'Delivered', 'NoteTime' => '09:00:03'],
            ['TrackingID' => '12346', 'StatusCode' => '900', 'NoteTime' => '09:01:00'],
        ]]])]);
        $order = new Order(['shipping_provider' => 'palletways', 'shipping_status' => 'pre_transit', 'tracking_number' => '12345']);
        $result = (new PalletwaysGateway)->track($order);
        $this->assertSame('in_transit', $result['shipping_status']);
        $this->assertCount(3, $result['shipping_metadata']['shipments'][0]['tracking_events']);
        $this->assertSame('100', $result['shipping_metadata']['shipments'][0]['carrier_status_code']);
    }

    public function test_manifest_validation_always_posts_commit_false_and_does_not_return_private_carrier_data(): void
    {
        Http::fake(['api.palletways.com/createconsignment' => Http::response(['Status' => ['Code' => 'OK'], 'Result' => ['private' => 'carrier-response']])]);
        $manifest = ['Manifest' => ['Confirm' => true, 'Depot' => []]];
        $result = (new PalletwaysGateway)->validateManifest($manifest);
        $this->assertSame(['validated' => true, 'committed' => false], $result);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.palletways.com/createconsignment'
            && $request['apikey'] === 'private-test-key' && $request['commit'] === 'false'
            && $request['inputformat'] === 'json' && json_decode($request['data'], true) === $manifest);
    }

    public function test_manifest_validation_requires_explicit_carrier_acknowledgement(): void
    {
        Http::fake(['api.palletways.com/*' => Http::response(['Result' => []])]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not confirm manifest validation');
        (new PalletwaysGateway)->validateManifest(['Manifest' => ['Depot' => []]]);
    }

    public function test_json_errors_are_not_saved_as_pdf_labels(): void
    {
        Storage::fake('local');
        Http::fake(['api.palletways.com/*' => Http::response(['error' => 'Not found'], 200)]);
        try {
            (new PalletwaysGateway)->downloadLabelById('99999918050857');
            $this->fail('A JSON error must not become a label.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not return a PDF', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_transport_failures_do_not_expose_query_credentials(): void
    {
        Http::fake(fn () => throw new ConnectionException('Failed https://api.palletways.com/?apikey=private-test-key'));
        try {
            (new PalletwaysGateway)->getConsignment('12345');
            $this->fail('Transport errors must be surfaced safely.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('private-test-key', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_missing_credentials_and_bad_tracking_ids_do_not_make_requests(): void
    {
        Http::fake();
        config(['services.shipping.carriers.palletways.api_key' => '']);
        try {
            (new PalletwaysGateway)->getConsignment('12345');
            $this->fail('Credentials are required.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not configured', $e->getMessage());
        }
        try {
            (new PalletwaysGateway)->getConsignment('../another-endpoint');
            $this->fail('Tracking IDs must not contain paths.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('valid Palletways', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_error_responses_do_not_claim_successful_tracking(): void
    {
        Http::fake(['api.palletways.com/*' => Http::response(['Status' => ['Code' => 'ERROR', 'Description' => 'Authentication failed']])]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Palletways rejected');
        (new PalletwaysGateway)->getConsignment('12345');
    }

    public function test_cancellation_directs_admin_to_depot_without_changing_status(): void
    {
        Http::fake();
        $order = new Order(['shipping_status' => 'pre_transit']);
        try {
            (new PalletwaysGateway)->voidShipment($order);
            $this->fail('Do not invent a cancellation endpoint.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Contact your Palletways depot', $e->getMessage());
        }
        $this->assertSame('pre_transit', $order->shipping_status);
        Http::assertNothingSent();
    }

    private function pallet(): array
    {
        return ['reference' => 'pallet_1', 'carrier' => 'palletways', 'length' => 120, 'width' => 120, 'height' => 220, 'weight' => 750, 'distance_unit' => 'cm', 'mass_unit' => 'kg'];
    }
}
