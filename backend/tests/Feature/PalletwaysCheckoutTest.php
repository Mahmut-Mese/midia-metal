<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use App\Shipping\DirectCarrierGateway;
use App\Shipping\ShippingManager;
use App\Support\CheckoutCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PalletwaysCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.shipping.mock' => false,
            'services.shipping.carriers.palletways.api_key' => 'test-only-secret',
            'services.shipping.carriers.palletways.pricebook_enabled' => true,
            'services.shipping.carriers.palletways.booking_enabled' => true,
            'services.shipping.carriers.palletways.confirm_bookings' => false,
            'services.shipping.carriers.palletways.fuel_percent' => 0,
            'services.shipping.carriers.palletways.fuel_mode' => 'percentage',
            'services.shipping.carriers.palletways.fuel_basis' => 'base_carriage',
            'services.shipping.carriers.palletways.fuel_valid_from' => now('Europe/London')->toDateString(),
            'services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->addMonth()->toDateString(),
            'services.shipping.carriers.palletways.fuel_source' => 'Test fixture only: confirmed zero',
        ]);
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->fakeCarrier();
    }

    private function fakeCarrier(?string $bookingError = null, bool $badLabel = false, ?callable $onRequest = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($bookingError, $badLabel, $onRequest) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($onRequest) {
                $onRequest($path);
            }
            if (str_starts_with($path, '/availableServices/')) {
                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
                    ['ServiceGroupCode' => 'A', 'ServiceCode' => 'A'], ['ServiceGroupCode' => 'B', 'ServiceCode' => 'B'],
                ]]]);
            }
            if ($path === '/createconsignment') {
                if ($bookingError === 'timeout') {
                    throw new ConnectionException('Unknown booking outcome');
                }
                if ($bookingError !== null) {
                    return Http::response(['Status' => ['Code' => $bookingError]]);
                }
                $manifest = json_decode($request['data'], true);
                $reference = data_get($manifest, 'Manifest.Depot.Account.0.Consignment.0.ImportID');

                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['ImportDetail' => ['ImportID' => $reference, 'ResponseID' => '123456789']]]);
            }
            if (str_starts_with($path, '/getLabelsById/')) {
                return Http::response($badLabel ? 'Label not ready' : '%PDF-1.7 test thermal label');
            }
            if (str_starts_with($path, '/constatusbyid/')) {
                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => ['dc_syscon' => '300005277501320338091']]]);
            }
            if (str_starts_with($path, '/getNotes/trackingid/')) {
                return Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
                    ['StatusCode' => 'TEST', 'NoteDate' => '2026-12-04', 'NoteTime' => '12:00:00', 'NoteText' => 'At depot'],
                ]]]);
            }
            throw new RuntimeException('Unexpected carrier request');
        });
    }

    private function product(array $extra = []): Product
    {
        return Product::factory()->create(array_replace([
            'active' => true, 'price' => '£50.00', 'shipping_class' => 'freight',
            'shipping_length_cm' => 100, 'shipping_width_cm' => 90, 'shipping_height_cm' => 80, 'shipping_weight_kg' => 200,
        ], $extra));
    }

    private function quote(?Product $product = null): array
    {
        return $this->postJson('/api/v1/shipping/options', [
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford', 'shipping_county' => 'Essex', 'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'items' => [['product_id' => ($product ?? $this->product())->id, 'quantity' => 1]],
        ])->assertOk()->json('options.0');
    }

    private function order(): Order
    {
        $quote = $this->quote();
        // Exercise MySQL's object-key reordering on SQLite too.
        $quote['carrier_options']['palletways']['pallets'] = array_map(
            static fn ($pallet) => array_reverse($pallet, true),
            $quote['carrier_options']['palletways']['pallets'],
        );

        return Order::factory()->paid()->create([
            'customer_name' => 'Test Customer', 'customer_phone' => '07700 900123',
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford', 'shipping_county' => 'Essex',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'shipping_metadata' => ['selected_delivery_option' => $quote],
        ]);
    }

    private function savedDraft(bool $confirmEnabled = true): array
    {
        config(['services.shipping.carriers.palletways.confirm_bookings' => $confirmEnabled]);
        $order = $this->order();
        $order->update(['status' => 'processing', 'payment_status' => 'paid']);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping';
        $this->postJson($url.'/label', ['palletways_draft' => true])->assertOk()
            ->assertJsonPath('palletways_draft.can_confirm', $confirmEnabled)
            ->assertJsonPath('palletways_draft.can_delete', true)
            ->assertJsonPath('palletways_draft.weight_kg', 221)
            ->assertJsonPath('palletways_draft.units.HP', 1);
        $reference = $order->refresh()->shipping_metadata['palletways_booking']['reference'];
        Http::swap(new Factory);
        Http::preventStrayRequests();

        return [$order, $url.'/palletways/draft', $reference];
    }

    private function draftResponse(string $reference, array $changes = []): array
    {
        return ['Status' => ['Code' => 'OK', 'Count' => 1], 'Detail' => ['Data' => $changes + [
            'id' => '123456789', 'type' => 'D', 'con_no' => $reference, 'status' => 'not sent',
            'dc_syscon' => '', 'lifts' => '1', 'weight' => '221', 'bunits' => 'HP-1',
        ]]];
    }

    private function carrierPaths(): array
    {
        return Http::recorded()->map(fn ($pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->all();
    }

    public function test_confirm_saved_draft_sends_only_once_and_reconciles_the_same_consignment(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        Http::fakeSequence()->push($this->draftResponse($reference))
            ->push(['Status' => ['Code' => 'OK']])
            ->push($this->draftResponse($reference, ['status' => 'sent', 'dc_syscon' => '300005277501320338091']));
        $request = ['reference' => $reference, 'action' => 'confirm'];
        $this->postJson($url, $request)->assertOk()->assertJsonPath('state', 'confirmed')
            ->assertJsonPath('order.palletways_draft', null)
            ->assertJsonPath('order.shipping_metadata.shipments.0.requires_confirmation', false)
            ->assertJsonPath('order.tracking_number', '300005277501320338091')
            ->assertJsonMissingPath('order.shipping_metadata.palletways_history');
        $this->postJson($url, $request)->assertConflict();
        $this->assertSame(['/constatusbyid/123456789', '/manifestconsignment/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'commit='));
        $this->assertSame(['confirm_requested', 'confirmed'], array_column($order->refresh()->shipping_metadata['palletways_history'], 'event'));
    }

    public function test_committed_delete_checks_the_same_shipment_before_releasing_the_booking(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        Http::fakeSequence()->push($this->draftResponse($reference))
            ->push(['Status' => ['Code' => 'OK', 'Description' => 'Successful'], 'Detail' => ['Data' => ['ID' => '123456789']]])
            ->push($this->draftResponse('', ['status' => 'deleted by customer', 'cust_ref' => $order->order_number]));

        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertOk()
            ->assertJsonPath('state', 'deleted')->assertJsonPath('order.shipping_status', 'voided')
            ->assertJsonPath('order.palletways_draft', null)->assertJsonPath('order.payment_status', 'paid');

        $this->assertSame(['/constatusbyid/123456789', '/deletepcconsignment/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
        $this->assertSame([null, 'true', null], Http::recorded()->map(function ($pair) {
            parse_str(parse_url($pair[0]->url(), PHP_URL_QUERY), $params);

            return $params['commit'] ?? null;
        })->all());
        $history = $order->refresh()->shipping_metadata['palletways_history'];
        $this->assertSame(['delete_requested', 'deleted'], array_column($history, 'event'));
        $this->assertSame('123456789', $history[0]['response']['detail_id']);
    }

    public function test_wrong_id_in_a_delete_receipt_never_releases_the_draft(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        Http::fakeSequence()->push($this->draftResponse($reference))
            ->push(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => ['ID' => '99999']]]);
        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertOk()
            ->assertJsonPath('state', 'pending')->assertJsonPath('order.palletways_draft.can_confirm', false);
        $receipt = $order->refresh()->shipping_metadata['palletways_history'][0]['response'];
        $this->assertTrue($receipt['id_mismatch']);
        $this->assertFalse($receipt['acknowledged']);
        $this->assertNull($receipt['detail_id']);
    }

    public function test_delete_after_refund_removes_only_the_verified_draft_and_cancellation_warning(): void
    {
        [$order, $url, $reference] = $this->savedDraft(false);
        $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
        Http::fakeSequence()->push($this->draftResponse($reference))
            ->push(['Status' => ['Code' => 'OK']])
            ->push($this->draftResponse($reference, ['status' => 'deleted']));
        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertOk()
            ->assertJsonPath('state', 'deleted')->assertJsonPath('order.palletways_cancellation', null)
            ->assertJsonPath('order.status', 'cancelled')->assertJsonPath('order.payment_status', 'refunded')
            ->assertJsonPath('order.shipping_status', 'voided')->assertJsonPath('order.shipping_metadata.shipments', [])
            ->assertJsonMissingPath('order.shipping_metadata.palletways_booking');
        $this->assertSame(['/constatusbyid/123456789', '/deletepcconsignment/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
        $this->assertNull($order->refresh()->shipping_shipment_id);
        $this->assertArrayHasKey('selected_delivery_option', $order->shipping_metadata);
    }

    public function test_delete_keeps_a_safe_receipt_and_does_not_accept_an_error_inside_an_ok_response(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        Http::fakeSequence()->push($this->draftResponse($reference))
            ->push(['Response' => [
                'Status' => ['Code' => 'OK', 'Description' => 'Successful', 'Count' => '0'],
                'Detail' => ['Error' => 'private message', 'Request' => 'https://example.invalid/?apikey=private'],
            ]]);

        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertOk()
            ->assertJsonPath('state', 'pending')
            ->assertJsonPath('order.palletways_draft.delete_verification', 'unverified')
            ->assertJsonMissingPath('order.shipping_metadata.palletways_history');

        $receipt = $order->refresh()->shipping_metadata['palletways_history'][0]['response'];
        $this->assertSame(200, $receipt['http_status']);
        $this->assertSame('OK', $receipt['code']);
        $this->assertSame('Successful', $receipt['description']);
        $this->assertSame(0, $receipt['count']);
        $this->assertTrue($receipt['error']);
        $this->assertFalse($receipt['acknowledged']);
        $this->assertStringNotContainsString('private', json_encode($order->shipping_metadata));
        $this->assertSame(['/constatusbyid/123456789', '/deletepcconsignment/123456789'], $this->carrierPaths());
    }

    public function test_delete_ok_and_missing_record_stay_pending_until_customer_deletion_is_verified(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        Http::fakeSequence()->push($this->draftResponse($reference))
            ->push(['Status' => ['Code' => 'OK']])
            ->push(['Status' => ['Code' => 'OK', 'Count' => 0], 'Detail' => ['Data' => []]])
            ->push($this->draftResponse('', ['status' => 'deleted by customer', 'cust_ref' => $order->order_number]));

        $delete = ['reference' => $reference, 'action' => 'delete'];
        $this->postJson($url, $delete)->assertOk()
            ->assertJsonPath('state', 'pending')
            ->assertJsonPath('order.palletways_draft.pending_action', 'delete')
            ->assertJsonPath('order.palletways_draft.delete_verification', 'missing')
            ->assertJsonPath('order.palletways_draft.can_confirm', false)
            ->assertJsonPath('order.palletways_draft.can_delete', false);
        $this->assertSame('123456789', $order->refresh()->shipping_shipment_id);
        $this->postJson($url, $delete)->assertConflict();
        $this->postJson($url, ['reference' => $reference, 'action' => 'confirm'])->assertConflict();

        $this->postJson($url, ['reference' => $reference, 'action' => 'check'])->assertOk()
            ->assertJsonPath('state', 'deleted')
            ->assertJsonPath('order.palletways_draft', null)
            ->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonPath('order.shipping_status', 'voided')
            ->assertJsonPath('order.shipping_metadata.shipments', []);
        $this->assertNull($order->refresh()->shipping_shipment_id);
        $this->assertSame(['/constatusbyid/123456789', '/deletepcconsignment/123456789',
            '/constatusbyid/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
    }

    public function test_cleared_consignment_number_cannot_hide_a_mismatched_or_tracked_deletion(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        $deleted = ['status' => 'deleted by customer', 'cust_ref' => $order->order_number];
        $invalid = [
            ['cust_ref' => 'ORD-OTHER'], ['cust_ref' => ''], ['id' => '123456780'],
            ['type' => 'C'], ['dc_syscon' => '300001'], ['con_no' => 'other'], ['status' => 'not sent'],
        ];
        $sequence = Http::fakeSequence();
        foreach ($invalid as $change) {
            $sequence->push($this->draftResponse('', $change + $deleted));
        }
        foreach ($invalid as $_) {
            $this->postJson($url, ['reference' => $reference, 'action' => 'check'])->assertUnprocessable();
            $this->assertSame($reference, $order->refresh()->shipping_metadata['palletways_booking']['reference']);
        }
        $this->assertSame(array_fill(0, count($invalid), '/constatusbyid/123456789'), $this->carrierPaths());
    }

    public function test_outstanding_draft_blocks_replayed_requests_and_rebooking_until_verified_deletion(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        $unchanged = $this->draftResponse($reference);
        $message = 'No data has been changed as it was not requested.';
        Http::fakeSequence()->push($unchanged)->push(['Status' => ['Code' => 'OK', 'Description' => 'Successful'], 'Detail' => ['Message' => $message]])
            ->push($unchanged)->push($unchanged)->push($this->draftResponse($reference, ['status' => 'deleted']));
        $request = ['reference' => $reference, 'action' => 'delete'];
        $this->postJson($url, $request)->assertOk()->assertJsonPath('state', 'pending')
            ->assertJsonPath('order.palletways_draft.pending_action', 'delete')
            ->assertJsonPath('order.palletways_draft.delete_verification', 'outstanding')
            ->assertJsonPath('order.palletways_draft.can_confirm', false)
            ->assertJsonPath('order.palletways_draft.can_delete', true)
            ->assertJsonPath('order.palletways_draft.delete_version', 1);
        $this->assertSame($message, $order->refresh()->shipping_metadata['palletways_history'][0]['response']['detail_message']);
        $this->postJson($url, $request)->assertConflict();
        $this->postJson($url, ['reference' => $reference, 'action' => 'confirm'])->assertConflict();
        $check = ['reference' => $reference, 'action' => 'check'];
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'deleted');
        $this->assertSame(['/constatusbyid/123456789', '/deletepcconsignment/123456789', '/constatusbyid/123456789',
            '/constatusbyid/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
        $this->fakeCarrier();
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label', ['palletways_draft' => true])->assertOk()
            ->assertJsonPath('palletways_draft_deleted', false);
        $this->assertNotSame($reference, $order->refresh()->shipping_metadata['palletways_booking']['reference']);
        $this->postJson($url, $request)->assertConflict();
    }

    public function test_cancelled_order_can_delete_an_earlier_outstanding_draft_only_after_verification(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        // Earlier versions could acknowledge the request without committing it.
        $meta = $order->shipping_metadata;
        $meta['palletways_booking'] += ['pending_action' => 'delete', 'acknowledged' => true];
        $meta['palletways_history'][] = ['event' => 'delete_requested', 'reference' => $reference];
        $order->update(['status' => 'cancelled', 'payment_status' => 'refunded', 'shipping_metadata' => $meta]);
        $draft = $this->draftResponse($reference, ['cust_ref' => $order->order_number]);
        Http::fakeSequence()->push($draft)->push($draft)
            ->push(['Status' => ['Code' => 'OK']])
            ->push($this->draftResponse('', ['status' => 'deleted by customer', 'cust_ref' => $order->order_number]));

        $delete = ['reference' => $reference, 'action' => 'delete', 'delete_version' => 1];
        $this->postJson($url, $delete)->assertConflict();
        $this->postJson($url, ['reference' => $reference, 'action' => 'check'])->assertOk()
            ->assertJsonPath('order.palletways_draft.delete_verification', 'outstanding')
            ->assertJsonPath('order.palletways_draft.can_delete', true)
            ->assertJsonPath('order.palletways_draft.delete_version', 1)
            ->assertJsonPath('order.palletways_draft.can_confirm', false)
            ->assertJsonPath('order.palletways_cancellation.required', true)
            ->assertJsonPath('order.palletways_draft_deleted', false);
        $this->deleteJson('/api/admin/orders/'.$order->id)->assertConflict();
        $this->postJson($url, ['reference' => $reference, 'action' => 'confirm'])->assertConflict();
        $this->assertSame(['/constatusbyid/123456789'], $this->carrierPaths());
        $this->postJson($url, $delete)->assertOk()->assertJsonPath('state', 'deleted')
            ->assertJsonPath('order.palletways_draft', null)->assertJsonPath('order.palletways_cancellation', null)
            ->assertJsonPath('order.palletways_draft_deleted', true)
            ->assertJsonPath('order.status', 'cancelled')->assertJsonPath('order.payment_status', 'refunded');
        $this->getJson('/api/admin/orders/'.$order->id)->assertOk()->assertJsonPath('palletways_draft_deleted', true);
        $this->postJson($url, $delete)->assertConflict();
        $this->assertSame(['/constatusbyid/123456789', '/constatusbyid/123456789',
            '/deletepcconsignment/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'commit=true'));
    }

    public function test_each_outstanding_delete_consumes_its_version_and_uncertainty_removes_permission(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        $draft = $this->draftResponse($reference);
        $ok = ['Status' => ['Code' => 'OK']];
        Http::fakeSequence()->push($draft)->push($ok)->push($draft)
            ->push($draft)->push($ok)->push($draft)
            ->push($draft)->push(['Status' => ['Code' => 'ERROR']])
            ->push($draft)->push($this->draftResponse($reference, ['status' => 'sent']));
        $delete = ['action' => 'delete', 'reference' => $reference];
        $this->postJson($url, $delete)->assertOk()->assertJsonPath('order.palletways_draft.delete_version', 1);
        $this->postJson($url, $delete + ['delete_version' => 1])->assertOk()->assertJsonPath('order.palletways_draft.delete_version', 2);
        $this->postJson($url, $delete + ['delete_version' => 1])->assertConflict();
        $this->postJson($url, $delete + ['delete_version' => 2])->assertOk()
            ->assertJsonPath('order.palletways_draft.delete_verification', 'unverified')
            ->assertJsonPath('order.palletways_draft.can_delete', false)
            ->assertJsonPath('order.palletways_draft.delete_version', null);
        $this->postJson($url, $delete + ['delete_version' => 3])->assertConflict();
        $this->postJson($url, ['action' => 'check', 'reference' => $reference])->assertOk()
            ->assertJsonPath('order.palletways_draft.delete_version', 3);
        // Dispatch in the portal between Check status and Delete draft wins.
        $this->postJson($url, $delete + ['delete_version' => 3])->assertOk()
            ->assertJsonPath('state', 'confirmed')->assertJsonPath('order.palletways_draft_deleted', false);
        $this->assertSame(3, array_count_values($this->carrierPaths())['/deletepcconsignment/123456789']);
        $this->assertSame(['delete_requested', 'delete_requested', 'delete_requested', 'confirmed'],
            array_column($order->refresh()->shipping_metadata['palletways_history'], 'event'));
    }

    public function test_mismatched_preflight_invalidates_the_earlier_outstanding_result_without_deleting(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        $draft = $this->draftResponse($reference);
        Http::fakeSequence()->push($draft)->push(['Status' => ['Code' => 'OK']])->push($draft)
            ->push($this->draftResponse($reference, ['cust_ref' => 'OTHER-ORDER']));
        $delete = ['action' => 'delete', 'reference' => $reference];
        $this->postJson($url, $delete)->assertOk()->assertJsonPath('order.palletways_draft.delete_version', 1);
        $this->postJson($url, $delete + ['delete_version' => 1])->assertUnprocessable();
        $this->getJson('/api/admin/orders/'.$order->id)->assertOk()
            ->assertJsonPath('palletways_draft.delete_verification', 'unverified')
            ->assertJsonPath('palletways_draft.can_delete', false)
            ->assertJsonPath('palletways_draft_deleted', false);
        $this->postJson($url, $delete + ['delete_version' => 1])->assertConflict();
        $this->assertSame(['/constatusbyid/123456789', '/deletepcconsignment/123456789',
            '/constatusbyid/123456789', '/constatusbyid/123456789'], $this->carrierPaths());
    }

    public function test_uncertain_confirmation_cannot_be_repeated_and_an_absent_record_does_not_prove_deletion(): void
    {
        [, $url, $reference] = $this->savedDraft();
        $count = 0;
        Http::fake(function () use ($reference, &$count) {
            return match (++$count) {
                1 => Http::response($this->draftResponse($reference)),
                2 => throw new ConnectionException('Timeout'),
                3 => Http::response(['Status' => ['Code' => 'OK', 'Count' => 0]]),
                default => Http::response($this->draftResponse($reference, ['status' => 'manifested'])),
            };
        });
        $request = ['reference' => $reference, 'action' => 'confirm'];
        $this->postJson($url, $request)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson($url, $request)->assertConflict();
        $check = ['reference' => $reference, 'action' => 'check'];
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'pending');
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'confirmed');
        $this->assertSame(4, $count);
    }

    public function test_draft_controls_require_eligible_account_matching_reference_and_a_server_owned_id(): void
    {
        [$order, $url, $reference] = $this->savedDraft(false);
        $request = ['reference' => $reference, 'action' => 'confirm'];
        $this->postJson($url, $request)->assertConflict();
        $this->postJson($url, $request + ['shipment_id' => '900'])->assertUnprocessable();
        $this->postJson($url, ['reference' => 'other', 'action' => 'delete'])->assertConflict();
        $this->postJson($url, ['reference' => $reference, 'action' => 'other'])->assertUnprocessable();
        config(['services.shipping.carriers.palletways.confirm_bookings' => true]);
        $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
        $this->postJson($url, $request)->assertConflict();
        config(['services.shipping.carriers.palletways.api_key' => 'different-test-account']);
        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_preflight_prevents_sending_if_payment_changes_during_status_lookup(): void
    {
        [$order, $url, $reference] = $this->savedDraft();
        Http::fake(function () use ($order, $reference) {
            $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);

            return Http::response($this->draftResponse($reference));
        });
        $this->postJson($url, ['reference' => $reference, 'action' => 'confirm'])->assertConflict();
        $this->assertSame(['/constatusbyid/123456789'], $this->carrierPaths());
    }

    public function test_preflight_rejects_mismatched_consignments_or_load_and_detects_external_dispatch(): void
    {
        [, $url, $reference] = $this->savedDraft();
        $sequence = Http::fakeSequence();
        $invalid = [['id' => '8'], ['con_no' => 'other'], ['type' => 'C'], ['status' => 'unknown'],
            ['weight' => '120'], ['lifts' => '2'], ['bunits' => 'FP-1'], ['bunits' => 'HP-1|???'],
            ['dc_syscon' => '300001'], ['status' => 'voided', 'dc_syscon' => '300001']];
        foreach ($invalid as $change) {
            $sequence->push($this->draftResponse($reference, $change));
        }
        $sequence->push($this->draftResponse($reference, ['status' => 'sent']));
        foreach ($invalid as $_) {
            $this->postJson($url, ['reference' => $reference, 'action' => 'confirm'])->assertUnprocessable();
        }
        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertOk()->assertJsonPath('state', 'confirmed');
        $this->assertSame(array_fill(0, count($invalid) + 1, '/constatusbyid/123456789'), $this->carrierPaths());
    }

    public function test_missing_portal_record_stops_actions_until_a_status_check_resolves_it(): void
    {
        [, $url, $reference] = $this->savedDraft();
        Http::fakeSequence()->push(['Status' => ['Code' => 'OK', 'Count' => 0]])
            ->push($this->draftResponse($reference))->push($this->draftResponse($reference, ['status' => 'deleted']));
        $check = ['reference' => $reference, 'action' => 'check'];
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'missing')
            ->assertJsonPath('order.palletways_draft.missing', true)
            ->assertJsonPath('order.palletways_draft.can_confirm', false)
            ->assertJsonPath('order.palletways_draft.can_delete', false);
        $this->postJson($url, ['reference' => $reference, 'action' => 'delete'])->assertConflict();
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'draft')
            ->assertJsonPath('order.palletways_draft.can_confirm', true);
        $this->postJson($url, $check)->assertOk()->assertJsonPath('state', 'deleted')
            ->assertJsonPath('order.palletways_draft', null);
        $this->assertSame(array_fill(0, 3, '/constatusbyid/123456789'), $this->carrierPaths());
    }

    public function test_checkout_uses_pricebook_and_real_service_lookup_with_pallet_packaging(): void
    {
        $quote = $this->quote();
        $this->assertSame('live', $quote['mode']);
        $option = $quote['carrier_options']['palletways'];
        $this->assertSame('approved_pricebook', $option['price_source']);
        $this->assertEquals(72.75, $quote['rate']); // Zone 36 HP £67.75 plus £5 tail lift.
        $this->assertSame('HP', $option['pallets'][0]['type']);
        $this->assertEquals(220.15, $quote['parcels'][0]['weight']);
        $this->assertEquals(97, $quote['parcels'][0]['height']);
        $this->assertStringContainsString('Kerbside', $quote['delivery_notes']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
    }

    public function test_price_or_packing_changes_invalidate_unpaid_quotes_but_not_existing_tracking_identity(): void
    {
        $quote = $this->quote();
        $router = app(DirectCarrierGateway::class);
        $this->assertTrue($router->matchesEnvironment($quote));
        config(['services.shipping.carriers.palletways.fuel_percent' => 5]);
        $this->assertFalse($router->matchesEnvironment($quote));
        config(['services.shipping.carriers.palletways.fuel_percent' => 0, 'services.shipping.carriers.palletways.packaging.tare_weight_kg' => 25]);
        $this->assertFalse($router->matchesEnvironment($quote));
    }

    public function test_invalid_postcode_and_overweight_baskets_fail_before_requesting_carrier_services(): void
    {
        foreach ([
            ['CB2 1AA', [], 'palletways_postcode_manual_quote'],
            ['HS1 1AA', [], 'palletways_postcode_manual_quote'],
            ['IG6', [], 'palletways_postcode_invalid'],
            ['IG6 3UG', ['shipping_weight_kg' => 730], 'palletways_pallet_weight_exceeded'],
            ['IG6 3UG', ['shipping_length_cm' => 150], 'palletways_dimensions_exceeded'],
            ['IG6 3UG', ['shipping_length_cm' => 0], 'shipping_measurements_missing'],
        ] as [$postcode, $extra, $reason]) {
            $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => $postcode, 'items' => [
                ['product_id' => $this->product($extra)->id, 'quantity' => 1],
            ]])->assertUnprocessable()->assertJsonPath('code', $reason)->assertJsonPath('carrier', 'palletways');
        }
        Http::assertNothingSent();
    }

    public function test_legacy_zero_without_confirmation_cannot_offer_a_payable_quote(): void
    {
        config(['services.shipping.carriers.palletways.fuel_mode' => null]);
        $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
            ['product_id' => $this->product()->id, 'quantity' => 1],
        ]])->assertUnprocessable()->assertJsonMissingPath('options.0')
            ->assertJsonPath('code', 'palletways_fuel_unconfirmed')
            ->assertJsonPath('message', 'Palletways fuel-surcharge terms have not been confirmed. Please contact us for a delivery quote.');
        Http::assertNothingSent();
    }

    public function test_checkout_distinguishes_expired_future_and_invalid_fuel_terms(): void
    {
        $product = $this->product();
        foreach ([
            [now('Europe/London')->subMonth()->toDateString(), now('Europe/London')->subDay()->toDateString(), 'palletways_fuel_expired', 'have expired'],
            [now('Europe/London')->addDay()->toDateString(), now('Europe/London')->addMonth()->toDateString(), 'palletways_fuel_not_yet_valid', 'not yet valid'],
            ['invalid-date', now('Europe/London')->addMonth()->toDateString(), 'palletways_fuel_invalid', 'need correcting'],
        ] as [$from, $until, $reason, $messagePart]) {
            config([
                'services.shipping.carriers.palletways.fuel_valid_from' => $from,
                'services.shipping.carriers.palletways.fuel_valid_until' => $until,
            ]);
            $response = $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ]])->assertUnprocessable()->assertJsonPath('code', $reason)->assertJsonPath('carrier', 'palletways');
            $this->assertStringContainsString($messagePart, $response->json('message'));
            $this->assertStringNotContainsString('Test fixture only', $response->getContent());
        }
        Http::assertNothingSent();
    }

    public function test_missing_carrier_connection_has_a_specific_checkout_warning(): void
    {
        config(['services.shipping.carriers.palletways.api_key' => '']);
        $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
            ['product_id' => $this->product()->id, 'quantity' => 1],
        ]])->assertUnprocessable()->assertJsonPath('code', 'palletways_credentials_missing')
            ->assertJsonPath('message', 'The Palletways carrier account connection is not configured. Please contact us for a delivery quote.');
        Http::assertNothingSent();
    }

    public function test_fuel_expiry_rejects_an_existing_payment_quote_without_a_server_error(): void
    {
        $product = $this->product();
        $quote = $this->quote($product);
        config(['services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->subDay()->toDateString()]);
        $this->assertFalse(app(DirectCarrierGateway::class)->matchesEnvironment($quote));
        try {
            app(CheckoutCalculator::class)->calculate(
                [['product_id' => $product->id, 'quantity' => 1]], null, 'delivery', $quote['quote_token'],
                ['street1' => '10 High Street', 'city' => 'Ilford', 'county' => 'Essex', 'postcode' => 'IG6 3UG', 'country' => 'GB'],
            );
            $this->fail('An expired fuel rate must invalidate payment');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('shipping_option_token', $e->errors());
        }
    }

    public function test_unavailable_standard_service_cannot_be_quoted_even_when_tariff_exists(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.palletways.com/*' => Http::response(['Status' => ['Code' => 'OK'], 'Detail' => ['Data' => [
            ['ServiceGroupCode' => 'A', 'ServiceCode' => 'F'], // Saturday is not standard Premium.
        ]]])]);
        $this->postJson('/api/v1/shipping/options', ['shipping_postcode' => 'IG6 3UG', 'items' => [
            ['product_id' => $this->product()->id, 'quantity' => 1],
        ]])->assertUnprocessable()->assertJsonPath('code', 'palletways_service_unavailable')
            ->assertJsonPath('message', 'No standard Palletways service is available for this address. Please contact us for a delivery quote.');
    }

    #[DataProvider('ineligibleOrders')]
    public function test_ineligible_orders_cannot_create_palletways_consignments_or_portal_drafts(array $fields): void
    {
        $order = $this->order();
        $order->update($fields);
        $this->fakeCarrier();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping/label';
        $this->postJson($url)->assertUnprocessable();
        $this->postJson($url, ['palletways_draft' => true])->assertUnprocessable();
        $this->assertArrayNotHasKey('booking_attempts', $order->refresh()->shipping_metadata);
        Http::assertNothingSent();
    }

    public static function ineligibleOrders(): array
    {
        return [
            'bank transfer pending' => [['payment_method' => 'bank_transfer', 'payment_status' => 'pending']],
            'cancelled' => [['status' => 'cancelled']],
            'fully refunded' => [['payment_status' => 'refunded']],
            'refund pending' => [['payment_status' => 'refund_pending']],
            'partial refund covers the total' => [['payment_status' => 'partially_refunded', 'refunded_amount' => 100, 'total' => 100]],
            'already shipped' => [['status' => 'shipped']],
            'already delivered' => [['status' => 'delivered']],
        ];
    }

    #[DataProvider('confirmationModes')]
    public function test_admin_can_only_override_confirmation_towards_a_draft(bool $autoConfirm, bool $draft, string $expected): void
    {
        config(['services.shipping.carriers.palletways.confirm_bookings' => $autoConfirm]);
        $order = $this->order();
        $order->update(['status' => 'processing', 'payment_status' => 'partially_refunded', 'refunded_amount' => 1, 'total' => 100]);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping/label';
        $this->postJson($url, ['palletways_draft' => $draft])->assertOk()
            ->assertJsonPath('shipping_metadata.shipments.0.requires_confirmation', $expected === 'no');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['commit'] === 'true' && json_decode($request['data'], true)['Manifest']['Confirm'] === $expected);
        $this->postJson($url, ['palletways_draft' => ! $draft])->assertOk()
            ->assertJsonPath('shipping_metadata.shipments.0.requires_confirmation', $expected === 'no');
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }

    public static function confirmationModes(): array
    {
        return [
            'account auto-confirms' => [true, false, 'yes'],
            'admin overrides to draft' => [true, true, 'no'],
            'account requires draft' => [false, false, 'no'],
        ];
    }

    public function test_admin_draft_cannot_enable_booking_on_a_disabled_account(): void
    {
        $order = $this->order();
        config(['services.shipping.carriers.palletways.booking_enabled' => false]);
        $this->fakeCarrier();
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping/label';
        $this->postJson($url, ['palletways_draft' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('palletways_draft');
        $this->postJson($url, ['palletways_draft' => true])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_refund_during_service_lookup_stops_booking_before_submission(): void
    {
        $order = $this->order();
        $this->fakeCarrier(onRequest: function ($path) use ($order) {
            if (str_starts_with($path, '/availableServices/')) {
                $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
            }
        });
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertUnprocessable();
        $this->assertSame('cancelled', $order->refresh()->status);
        $this->assertArrayNotHasKey('palletways_booking', $order->shipping_metadata);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_refund_during_submission_preserves_the_acknowledgement_and_the_cancellation(): void
    {
        $order = $this->order();
        $this->fakeCarrier(onRequest: function ($path) use ($order) {
            if ($path === '/createconsignment') {
                $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
            }
        });
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertOk()
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('shipping_metadata.palletways_booking.shipment_id', '123456789')
            ->assertJsonPath('palletways_cancellation.required', true);
    }

    public function test_tracking_cannot_reopen_or_notify_an_order_refunded_during_the_carrier_request(): void
    {
        $manager = app(ShippingManager::class);
        $order = $manager->createLabel($this->order());
        Mail::fake();
        config(['services.shipping.carriers.palletways.status_map' => ['TEST' => 'in_transit']]);
        $this->fakeCarrier(onRequest: function ($path) use ($order) {
            if (str_starts_with($path, '/getNotes/')) {
                Order::whereKey($order->id)->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
            }
        });

        $updated = $manager->refreshTracking($order);
        $this->assertSame('in_transit', $updated->shipping_status);
        $this->assertSame('cancelled', $updated->status);
        $this->assertSame('refunded', $updated->payment_status);
        Mail::assertNothingSent();
    }

    public function test_scheduler_resolves_tracking_and_applies_a_mapped_status_to_active_orders_only(): void
    {
        $this->travelTo(now()->setTime(10, 30));
        config([
            'services.shipping.tracking_poll_enabled' => true,
            'services.shipping.carriers.palletways.status_map' => ['TEST' => 'delivered'],
        ]);
        $manager = app(ShippingManager::class);
        $active = $manager->createLabel($this->order());
        $refunded = $manager->createLabel($this->order());
        $refunded->update(['payment_status' => 'refunded']);
        $this->fakeCarrier();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame('delivered', $active->refresh()->status);
        $this->assertSame('300005277501320338091', data_get($active->shipping_metadata, 'shipments.0.tracking_number'));
        $this->assertSame('pre_transit', $refunded->refresh()->shipping_status);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_first_label_failure_allows_tracking_and_dedicated_recovery_without_rebooking_after_cancellation(): void
    {
        $order = $this->order();
        $this->fakeCarrier(null, true);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping';
        $this->postJson($url.'/label')->assertUnprocessable();
        $metadata = $order->refresh()->shipping_metadata;
        $this->assertSame($metadata['selected_delivery_option']['environment'], $metadata['environment']);
        $this->assertSame('pending', $metadata['booking_attempts']['palletways']);
        $this->postJson($url.'/track')->assertOk()->assertJsonPath('shipping_metadata.shipments.0.tracking_number', '300005277501320338091');

        // The order can be cancelled between acceptance and a retry. Retrieving
        // its existing consignment must not start another booking or reopen it.
        $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
        $this->fakeCarrier();
        $this->postJson($url.'/palletways/labels')->assertOk()
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('shipping_metadata.booking_attempts.palletways', 'complete')
            ->assertJsonPath('shipping_metadata.shipments.0.shipment_id', '123456789');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_contains($request->url(), '/getLabelsById/123456789'));
    }

    public function test_recovery_of_older_pending_bookings_verifies_account_and_pallet_plan_before_downloading(): void
    {
        $order = $this->order();
        $this->fakeCarrier(null, true);
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
        $url = '/api/admin/orders/'.$order->id.'/shipping';
        $this->postJson($url.'/label')->assertUnprocessable();
        $metadata = $order->refresh()->shipping_metadata;
        unset($metadata['environment']);
        $this->fakeCarrier();
        $order->update(['shipping_metadata' => $metadata + ['environment' => 'other-account']]);
        $this->postJson($url.'/palletways/labels')->assertUnprocessable();
        $changed = $metadata;
        $changed['shipments'][0]['parcel_reference'] = 'wrong-pallet';
        $order->update(['shipping_metadata' => $changed]);
        $this->postJson($url.'/palletways/labels')->assertUnprocessable();
        $changed = $metadata;
        $changed['shipments'][0]['shipment_id'] = '987654321';
        $order->update(['shipping_metadata' => $changed]);
        $this->postJson($url.'/palletways/labels')->assertUnprocessable();
        $this->postJson($url.'/track')->assertUnprocessable();
        $this->postJson($url.'/label')->assertUnprocessable();
        $changed = $metadata;
        $changed['selected_delivery_option']['environment'] = 'previous-account';
        $order->update(['shipping_metadata' => $changed]);
        $this->postJson($url.'/palletways/labels')->assertUnprocessable();
        Http::assertNothingSent();
        $order->update(['shipping_metadata' => $metadata]);
        $this->postJson($url.'/palletways/labels')->assertOk()
            ->assertJsonPath('shipping_metadata.environment', $metadata['selected_delivery_option']['environment'])
            ->assertJsonPath('shipping_metadata.booking_attempts.palletways', 'complete');
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_draft_booking_uses_quoted_billing_units_and_retries_only_document_retrieval(): void
    {
        $order = $this->order();
        $this->fakeCarrier(null, true);
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('The invalid PDF must be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('did not return a PDF', $e->getMessage());
        }
        $order->refresh();
        $this->assertSame('123456789', data_get($order->shipping_metadata, 'shipments.0.shipment_id'));
        $this->assertSame('pending', data_get($order->shipping_metadata, 'booking_attempts.palletways'));
        Http::assertSent(function (Request $request) {
            if ($request->method() !== 'POST') {
                return false;
            }
            $manifest = json_decode($request['data'], true);
            $job = data_get($manifest, 'Manifest.Depot.Account.0.Consignment.0');

            return $request['commit'] === 'true' && $manifest['Manifest']['Confirm'] === 'no'
                && $job['Type'] === 'D' && $job['TailLift'] === 'true' && $job['Weight'] === '221'
                && $job['Service'] === ['Type' => 'Delivery', 'Code' => 'B', 'Surcharge' => 'B']
                && $job['BillUnit'] === [['Type' => 'HP', 'Amount' => '1']];
        });
        $this->fakeCarrier();
        // Paid orders keep their accepted delivery price when tariff terms expire.
        config(['services.shipping.carriers.palletways.fuel_valid_until' => now('Europe/London')->subDay()->toDateString()]);
        $completed = app(ShippingManager::class)->createLabel($order);
        $this->assertSame('complete', data_get($completed->shipping_metadata, 'booking_attempts.palletways'));
        $this->assertTrue(data_get($completed->shipping_metadata, 'shipments.0.requires_confirmation'));
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        $tracked = app(ShippingManager::class)->refreshTracking($completed);
        $this->assertSame('300005277501320338091', data_get($tracked->shipping_metadata, 'shipments.0.tracking_number'));
        $this->assertSame('At depot', data_get($tracked->shipping_metadata, 'shipments.0.tracking_detail'));
    }

    public function test_ambiguous_booking_response_cannot_be_retried(): void
    {
        $order = $this->order();
        $this->fakeCarrier('timeout');
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('Expected timeout');
        } catch (RuntimeException) {
            $this->assertSame('pending', data_get($order->fresh()->shipping_metadata, 'booking_attempts.palletways'));
        }
        $this->fakeCarrier();
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('A duplicate booking must not be sent');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('reconciliation', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_changed_quoted_pallets_are_rejected_before_booking(): void
    {
        foreach (['type' => 'LP', 'weight_kg' => 1, 'parcel_reference' => 'different-pallet'] as $field => $value) {
            $order = $this->order();
            $metadata = $order->shipping_metadata;
            $metadata['selected_delivery_option']['carrier_options']['palletways']['pallets'][0][$field] = $value;
            $order->update(['shipping_metadata' => $metadata]);
            $this->fakeCarrier();
            try {
                app(ShippingManager::class)->createLabel($order);
                $this->fail('Changed pallet details must not be booked');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('matching Palletways pricebook quote', $e->getMessage());
            }
            Http::assertNothingSent();
        }
    }

    public function test_explicit_validation_rejection_is_retryable(): void
    {
        $order = $this->order();
        $this->fakeCarrier('ERROR_VALIDATION');
        try {
            app(ShippingManager::class)->createLabel($order);
            $this->fail('Expected validation rejection');
        } catch (RuntimeException) {
            $this->assertSame('rejected', data_get($order->fresh()->shipping_metadata, 'booking_attempts.palletways'));
        }
        $this->fakeCarrier();
        $completed = app(ShippingManager::class)->createLabel($order);
        $this->assertSame('complete', data_get($completed->shipping_metadata, 'booking_attempts.palletways'));
    }
}
