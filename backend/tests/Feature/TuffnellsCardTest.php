<?php

namespace Tests\Feature;

use App\Jobs\ReconcileTuffnellsConsignment;
use App\Models\AdminUser;
use App\Models\Order;
use App\Shipping\DirectCarrierGateway;
use App\Shipping\MockCarrierGateway;
use App\Shipping\ShippingGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TuffnellsCardTest extends TestCase
{
    use RefreshDatabase;

    private const PAYMENT = 'https://checkout.stripe.com/c/pay/cs_example';

    private const TN = 'TN0481290377';

    private const HOOK = '/api/v1/webhooks/tuffnells';

    private const API = 'https://www.tuffnells.co.uk/api/v1';

    private string $status = 'booked';

    private string $reference = 'MID-TEST-50';

    private ?string $externalRef = null;

    private array $pages = [];

    private int $gross = 1500;

    private bool $timeout = false;

    private bool $priceChanged = false;

    private bool $labelReady = true;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        config([
            'queue.default' => 'sync',
            'services.shipping.mock' => false,
            'services.shipping.carriers.tuffnells.enabled' => true,
            'services.shipping.carriers.tuffnells.booking_enabled' => true,
            'services.shipping.carriers.tuffnells.api_key' => 'unit-test-key',
            'services.shipping.carriers.tuffnells.webhook_secret' => 'fake-secret',
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = $request->method().' '.str_replace(self::API, '', $request->url());
            if (str_starts_with($path, 'GET /consignments?')) {
                $this->assertNotEmpty($this->pages);

                return Http::response(array_shift($this->pages));
            }

            return match ($path) {
                'POST /quotes' => Http::response(['quotes' => [[
                    'service' => 'lengths', 'available' => true,
                    'subtotalPence' => 1250, 'vatPence' => 250, 'totalPence' => 1500,
                ]]]),
                'POST /consignments' => match (true) {
                    $this->timeout => Http::response([], 504),
                    $this->priceChanged => Http::response(['error' => ['code' => 'price_changed'], 'quote' => ['totalPence' => 1800]], 409),
                    default => Http::response(['error' => ['code' => 'payment_required'], 'checkoutUrl' => self::PAYMENT], 402),
                },
                'GET /consignments/'.self::TN => Http::response(['id' => self::TN,
                    'externalRef' => $this->externalRef, 'reference' => $this->reference,
                    'status' => $this->status, 'quote' => ['totalPence' => $this->gross]]),
                'GET /consignments/'.self::TN.'/label' => $this->labelReady
                    ? Http::response('%PDF-1.7 example', 200, ['Content-Type' => 'application/pdf']) : Http::response([], 422),
                default => $this->fail("Unexpected carrier request: $path"),
            };
        });
    }

    private function order(bool $mixed = false): Order
    {
        $parcels = [['carrier' => 'tuffnells', 'reference' => 'long-1', 'weight' => 31, 'length' => 250, 'width' => 16, 'height' => 10]];
        if ($mixed) {
            $parcels[] = ['carrier' => 'dpd', 'reference' => 'short-1', 'weight' => 1, 'length' => 24, 'width' => 16, 'height' => 10];
            app()->instance(ShippingGateway::class, new class extends DirectCarrierGateway
            {
                protected function gateway(string $carrier): ShippingGateway
                {
                    return $carrier === 'dpd' ? new MockCarrierGateway('dpd') : parent::gateway($carrier);
                }
            });
        }
        $selected = app(ShippingGateway::class)->quote(['postcode' => 'B1 1BB'], [], ['parcels' => $parcels])[0];
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');

        return Order::factory()->paid()->create([
            'order_number' => $this->reference, 'shipping_postcode' => 'B1 1BB', 'customer_phone' => '07700 900123',
            'shipping_address_line1' => '10 Test Road', 'shipping_metadata' => ['selected_delivery_option' => $selected],
        ]);
    }

    private function label(Order $order): TestResponse
    {
        return $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label');
    }

    private function confirm(Order $order): TestResponse
    {
        return $this->postJson('/api/admin/orders/'.$order->id.'/shipping/tuffnells/confirm', ['tracking_number' => self::TN]);
    }

    private function findBooking(Order $order): TestResponse
    {
        return $this->postJson('/api/admin/orders/'.$order->id.'/shipping/tuffnells/confirm', ['find_by_reference' => true]);
    }

    private function sendEvent(string $event = 'consignment.booked', ?array $payload = null, string $secret = 'fake-secret'): TestResponse
    {
        $body = json_encode($payload ?? ['consignment' => ['id' => self::TN, 'reference' => $this->reference]], JSON_PRETTY_PRINT);

        return $this->call('POST', self::HOOK, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_TUFFNELLS_EVENT' => $event,
            'HTTP_TUFFNELLS_SIGNATURE' => hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    private function assertOneBooking(): void
    {
        $this->assertCount(1, Http::recorded(fn ($r) => $r->url() === self::API.'/consignments' && $r->method() === 'POST'));
    }

    public function test_carrier_payment_is_private_and_repeat_actions_never_rebook(): void
    {
        $order = $this->order();
        $this->label($order)->assertOk()->assertJsonPath('tuffnells_booking.checkout_url', self::PAYMENT)
            ->assertJsonPath('tuffnells_booking.state', 'awaiting_payment')
            ->assertJsonPath('tuffnells_booking.total_pence', 1500)->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('tracking_number', null)->assertJsonPath('shipping_status', 'pre_transit');
        $this->assertStringNotContainsString('cs_example', $order->refresh()->getRawOriginal('shipping_metadata'));
        $this->assertArrayNotHasKey('tuffnells_booking', $order->toArray()['shipping_metadata']);
        $this->label($order)->assertOk()->assertJsonPath('tuffnells_booking.checkout_url', self::PAYMENT);
        Http::assertSentCount(2);
        $this->confirm($order)->assertOk()->assertJsonPath('tuffnells_booking.state', 'booked')
            ->assertJsonPath('tuffnells_booking.checkout_url', null)->assertJsonPath('tracking_number', self::TN)
            ->assertJsonPath('shipping_metadata.booking_attempts.tuffnells', 'complete');
        Storage::disk('local')->assertExists($order->refresh()->shipping_metadata['shipments'][0]['label_path']);
        $this->assertArrayNotHasKey('checkout_url', $order->shipping_metadata['tuffnells_booking']);
        $this->label($order)->assertOk();
        $this->assertOneBooking();
    }

    public function test_a_lost_link_never_rebooks_or_loses_the_other_carriers_label(): void
    {
        $order = $this->order(mixed: true);
        $this->label($order)->assertOk()->assertJsonPath('tuffnells_booking.checkout_url', self::PAYMENT)
            ->assertJsonPath('shipping_metadata.booking_attempts.dpd', 'complete')
            ->assertJsonPath('shipping_metadata.booking_attempts.tuffnells', 'awaiting_payment');
        $meta = $order->refresh()->shipping_metadata;
        $dpd = $meta['shipments'][0];
        $this->assertSame('dpd', $dpd['provider']);
        $meta['tuffnells_booking']['checkout_url'] = 'lost-encryption-key';
        $order->update(['shipping_metadata' => $meta]);
        $this->label($order)->assertOk()->assertJsonPath('tuffnells_booking.checkout_url', null);
        $this->sendEvent()->assertAccepted();
        $meta = $order->refresh()->shipping_metadata;
        $this->assertSame($dpd, $meta['shipments'][0]);
        $this->assertSame(self::TN, $meta['shipments'][1]['tracking_number']);
        $this->status = 'delivered';
        $this->sendEvent('consignment.delivered')->assertAccepted();
        $this->assertSame('pre_transit', $order->refresh()->shipping_status);
        $this->assertSame('processing', $order->status);
        $this->assertOneBooking();
    }

    public function test_refunded_or_unpaid_orders_never_expose_a_payable_link(): void
    {
        $order = $this->order();
        $order->update(['payment_status' => 'pending']);
        $this->label($order)->assertUnprocessable();
        Http::assertSentCount(1);
        $order->update(['payment_status' => 'paid']);
        $this->label($order)->assertOk();
        $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
        $this->getJson('/api/admin/orders/'.$order->id)->assertOk()->assertJsonPath('tuffnells_booking.checkout_url', null);
        $this->assertOneBooking();
    }

    public function test_ambiguous_post_requires_verified_recovery_instead_of_a_duplicate_charge(): void
    {
        $order = $this->order();
        $this->timeout = true;
        $this->label($order)->assertUnprocessable();
        $this->getJson('/api/admin/orders/'.$order->id)->assertJsonPath('tuffnells_booking.state', 'needs_review');
        $this->label($order)->assertUnprocessable();
        $this->reference = 'OTHER';
        $this->confirm($order)->assertUnprocessable();
        $this->reference = $order->order_number;
        $this->gross = 1999;
        $this->confirm($order)->assertUnprocessable();
        $this->gross = 1500;
        $this->status = 'payment_required';
        $this->confirm($order)->assertUnprocessable();
        $this->assertNull($order->refresh()->tracking_number);
        $this->status = 'booked';
        $this->confirm($order)->assertOk()->assertJsonPath('tracking_number', self::TN);
        $this->assertOneBooking();
    }

    public function test_a_timeout_can_be_recovered_by_paging_through_consignments_and_checking_the_tn(): void
    {
        $order = $this->order();
        $this->timeout = true;
        $this->label($order)->assertUnprocessable();
        $this->externalRef = $order->order_number;
        $this->reference = 'Label only';
        $this->pages = [
            ['consignments' => [
                ['id' => 'TN0001', 'externalRef' => 'OTHER', 'reference' => $order->order_number],
                ['id' => 'TN0002', 'reference' => $order->order_number],
            ], 'nextCursor' => 'page/2='],
            ['consignments' => [['id' => self::TN, 'externalRef' => $order->order_number]], 'nextCursor' => null],
        ];
        $this->findBooking($order)->assertOk()->assertJsonPath('tracking_number', self::TN)
            ->assertJsonPath('tuffnells_booking.state', 'booked')
            ->assertJsonPath('shipping_metadata.booking_attempts.tuffnells', 'complete');
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/consignments?limit=50');
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/consignments?limit=50&cursor=page%2F2%3D');
        Http::assertSent(fn (Request $r) => $r->url() === self::API.'/consignments/'.self::TN);
        Http::assertSentCount(6);
        $this->findBooking($order)->assertOk()->assertJsonPath('tracking_number', self::TN);
        $this->assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), '/consignments?')));
        $this->assertOneBooking();
    }

    public static function inconclusiveSearches(): array
    {
        $first = ['consignments' => [['id' => self::TN, 'externalRef' => 'MID-TEST-50']], 'nextCursor' => 'page2'];

        return [
            'no result' => [[['consignments' => []]], 'No matching'],
            'label alone' => [[['consignments' => [['id' => self::TN, 'reference' => 'MID-TEST-50']]]], 'No matching'],
            'duplicate across pages' => [[$first, ['consignments' => [['id' => 'TN2222', 'externalRef' => 'MID-TEST-50']]]], 'Several'],
            'repeated cursor' => [[$first, $first], 'Could not complete'],
            'bad response' => [[$first, ['private' => 'DO-NOT-EXPOSE']], 'Could not complete'],
            'missing cursor' => [[['consignments' => [], 'hasMore' => true]], 'Could not complete'],
            'bounded search' => [array_map(fn ($i) => ['consignments' => [], 'nextCursor' => (string) $i], range(1, 10)), 'Could not complete'],
        ];
    }

    #[DataProvider('inconclusiveSearches')]
    public function test_search_never_unlocks_resubmission_or_links_an_uncertain_result(array $pages, string $message): void
    {
        $this->timeout = true;
        $order = $this->order();
        $this->label($order)->assertUnprocessable();
        $before = $order->refresh()->shipping_metadata;
        $this->pages = $pages;
        $this->findBooking($order)->assertUnprocessable()->assertSee($message)->assertDontSee('DO-NOT-EXPOSE');
        $this->label($order)->assertUnprocessable();
        $this->assertSame($before, $order->refresh()->shipping_metadata);
        $this->assertNull($order->tracking_number);
        $this->assertSame([], $this->pages);
        Http::assertSentCount(2 + count($pages));
        $this->assertOneBooking();
    }

    public function test_search_is_explicit_and_restricted_to_the_same_account_and_unresolved_orders(): void
    {
        $order = $this->order();
        $endpoint = '/api/admin/orders/'.$order->id.'/shipping/tuffnells/confirm';
        $this->postJson($endpoint, [])->assertUnprocessable()->assertJsonValidationErrors('tracking_number');
        $this->postJson($endpoint, ['find_by_reference' => true, 'tracking_number' => self::TN])
            ->assertUnprocessable()->assertJsonValidationErrors('find_by_reference');
        $this->findBooking($order)->assertUnprocessable();
        $this->label($order)->assertOk();
        config(['services.shipping.carriers.tuffnells.api_key' => 'different-account']);
        $this->findBooking($order)->assertUnprocessable();
        config(['services.shipping.carriers.tuffnells.api_key' => 'unit-test-key']);
        $order->update(['status' => 'cancelled', 'payment_status' => 'refunded']);
        $this->findBooking($order)->assertUnprocessable();
        Http::assertSentCount(2);
    }

    public function test_search_rechecks_external_ref_and_pending_card_link_is_reused_after_failure(): void
    {
        $order = $this->order();
        $this->label($order)->assertOk();
        $this->externalRef = 'OTHER';
        $page = ['consignments' => [['trackingNumber' => self::TN, 'externalRef' => $order->order_number]]];
        $this->pages = [$page, $page, $page];
        $this->findBooking($order)->assertUnprocessable();
        $this->confirm($order)->assertUnprocessable();
        $this->externalRef = null;
        $this->findBooking($order)->assertUnprocessable();
        $this->label($order)->assertOk()->assertJsonPath('tuffnells_booking.checkout_url', self::PAYMENT);
        $this->externalRef = $order->order_number;
        $this->findBooking($order)->assertOk()->assertJsonPath('tracking_number', self::TN)
            ->assertJsonPath('tuffnells_booking.checkout_url', null);
        $this->assertOneBooking();
    }

    public function test_a_price_change_stops_resubmission_until_staff_link_the_manually_accepted_price(): void
    {
        $order = $this->order();
        $this->priceChanged = true;
        $this->label($order)->assertUnprocessable();
        $this->getJson('/api/admin/orders/'.$order->id)->assertOk()
            ->assertJsonPath('tuffnells_booking.state', 'price_changed')
            ->assertJsonPath('tuffnells_booking.total_pence', 1500)
            ->assertJsonPath('tuffnells_booking.new_total_pence', 1800)
            ->assertJsonPath('tuffnells_booking.checkout_url', null);
        $this->label($order)->assertUnprocessable();
        $this->findBooking($order)->assertUnprocessable();
        $this->sendEvent()->assertAccepted();
        Http::assertSentCount(2);
        $this->confirm($order)->assertUnprocessable();
        $this->gross = 1800;
        $this->confirm($order)->assertOk()->assertJsonPath('tracking_number', self::TN);
        $this->status = 'collected';
        $this->sendEvent('consignment.scan')->assertAccepted();
        $this->assertSame('shipped', $order->refresh()->status);
        $this->assertSame(1500, $order->shipping_metadata['selected_delivery_option']['carrier_options']['tuffnells']['total_pence']);
        $this->assertOneBooking();
    }

    public function test_first_card_payment_event_can_resolve_the_order_even_without_a_reference(): void
    {
        $order = $this->order();
        $this->label($order)->assertOk();
        $this->reference = 'UNRELATED';
        $this->sendEvent(payload: ['trackingNumber' => self::TN])->assertAccepted();
        $this->assertNull($order->refresh()->tracking_number);
        $this->reference = $order->order_number;
        $this->sendEvent(payload: ['trackingNumber' => self::TN])->assertAccepted();
        $this->assertSame(self::TN, $order->refresh()->tracking_number);
        $this->assertSame('booked', $order->shipping_metadata['tuffnells_booking']['state']);
        $this->assertOneBooking();
    }

    public function test_webhook_checks_signature_and_queues_identifiers_only(): void
    {
        Queue::fake();
        $this->sendEvent(secret: 'incorrect')->assertUnauthorized();
        $this->sendEvent('ping', [])->assertOk();
        $this->sendEvent('claim.updated', [])->assertOk();
        $this->sendEvent(payload: ['id' => 'not a consignment'])->assertUnprocessable();
        $this->sendEvent(payload: ['id' => self::TN, 'externalRef' => str_repeat('a', 121), 'reference' => $this->reference])->assertUnprocessable();
        Queue::assertNothingPushed();
        $this->sendEvent(payload: ['data' => ['id' => self::TN, 'reference' => 'Label', 'externalRef' => $this->reference]])->assertAccepted();
        Queue::assertPushed(ReconcileTuffnellsConsignment::class, fn ($job) => $job->trackingNumber === self::TN
            && $job->reference === $this->reference);
        Http::assertNothingSent();
    }

    public static function consignmentEvents(): array
    {
        return [
            'booked' => ['booked', 'booked', 'pre_transit'],
            'scan' => ['scan', 'collected', 'in_transit'],
            'collected' => ['collected', 'collected', 'in_transit'],
            'at depot' => ['at_depot', 'at_depot', 'in_transit'],
            'in transit' => ['in_transit', 'in_transit', 'in_transit'],
            'out for delivery' => ['out_for_delivery', 'out_for_delivery', 'out_for_delivery'],
            'delivered' => ['delivered', 'delivered', 'delivered'],
            'failed attempt' => ['failed_attempt', 'failed_attempt', 'failure'],
            'exception' => ['exception', 'exception', 'failure'],
            'cancelled' => ['cancelled', 'cancelled', 'voided'],
            'returned' => ['returned', 'returned', 'failure'],
            'reschedule' => ['reschedule', 'reschedule', 'on_hold'],
            'rescheduled status' => ['reschedule', 'rescheduled', 'on_hold'],
        ];
    }

    #[DataProvider('consignmentEvents')]
    public function test_account_events_refresh_the_verified_consignment_status(string $event, string $status, string $expected): void
    {
        $order = $this->order();
        $this->label($order)->assertOk();
        $this->externalRef = $order->order_number;
        $this->status = $status;
        $this->sendEvent('consignment.'.$event, ['id' => self::TN, 'externalRef' => $order->order_number])->assertAccepted();
        $this->assertSame($expected, $order->refresh()->shipping_status);
        $this->assertSame($status, $order->shipping_metadata['shipments'][0]['tracking_detail']);
        $this->assertOneBooking();
    }

    public function test_webhook_and_consignment_lookup_prefer_the_full_order_number_to_the_label(): void
    {
        $order = $this->order();
        $this->label($order)->assertOk();
        $this->externalRef = $order->order_number;
        $this->reference = 'OTHER';
        $this->sendEvent(payload: ['id' => self::TN, 'externalRef' => 'OTHER', 'reference' => $order->order_number])->assertAccepted();
        Http::assertSentCount(2);
        $this->sendEvent(payload: ['consignment' => ['id' => self::TN, 'externalRef' => $order->order_number, 'reference' => 'OTHER']])
            ->assertAccepted();
        $this->assertSame(self::TN, $order->refresh()->tracking_number);
        $this->assertOneBooking();
    }

    public function test_signed_callbacks_verify_the_carrier_status_and_do_not_duplicate_labels_or_reopen_delivery(): void
    {
        $order = $this->order();
        $this->label($order)->assertOk();
        $this->sendEvent('consignment.delivered')->assertAccepted();
        $this->assertSame('pre_transit', $order->refresh()->shipping_status);
        $this->assertSame(self::TN, $order->tracking_number);
        $this->sendEvent()->assertAccepted();
        $this->assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/label')));
        $this->status = 'collected';
        $this->sendEvent('consignment.scan', ['id' => self::TN])->assertAccepted();
        $this->assertSame('shipped', $order->refresh()->status);
        $this->status = 'delivered';
        $this->sendEvent('consignment.delivered')->assertAccepted();
        $this->status = 'booked';
        $this->sendEvent()->assertAccepted();
        $this->assertSame('delivered', $order->refresh()->status);
        $this->assertSame('delivered', $order->shipping_status);
        $this->assertOneBooking();
    }

    public function test_failed_label_is_retried_without_a_second_payment(): void
    {
        $order = $this->order();
        $this->labelReady = false;
        $this->label($order)->assertOk();
        $this->sendEvent()->assertAccepted();
        $this->getJson('/api/admin/orders/'.$order->id)->assertJsonPath('tuffnells_booking.needs_label', true);
        $this->labelReady = true;
        $this->label($order)->assertOk()->assertJsonPath('tuffnells_booking.needs_label', false);
        $this->assertOneBooking();
    }
}
