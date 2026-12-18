<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use App\Models\Order;
use App\Models\Product;
use App\Shipping\DpdCollectionClient;
use App\Shipping\DpdPickupOrders;
use App\Shipping\ShippingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DpdSandboxLabelsTest extends TestCase
{
    use RefreshDatabase;

    private const SANDBOX = 'https://developers.api.customers.dpd.co.uk';

    private const LIVE = 'https://api.customers.dpd.co.uk';

    private const SHIPMENT = '123456789';

    private const NUMBER = '1550XXXXXXXXXX';

    private const LABELS = self::SANDBOX.'/v1/customer/shipping/shipments/'.self::SHIPMENT.'/labels?printerType=0';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        $this->actingAs(AdminUser::factory()->create(), 'sanctum');
    }

    private function order(bool $booked = true, string $host = self::SANDBOX): Order
    {
        config([
            'services.shipping.mock' => false,
            'services.shipping.carriers.dpd.base_url' => $host,
            'services.shipping.carriers.dpd.key' => 'test-key',
            'services.shipping.carriers.dpd.secret' => 'test-secret',
            'services.shipping.carriers.dpd.service_code' => '2^12',
            'services.shipping.carriers.dpd.pricebook_enabled' => true,
            'services.shipping.from_address_line2' => '',
        ]);
        Http::fake([
            $host.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            $host.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [[
                'networkKey' => '2^12', 'networkDesc' => 'DPD NEXT DAY',
                'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Next Day'],
            ]]]),
        ]);
        $product = Product::factory()->create([
            'ships_separately' => true, 'shipping_weight_kg' => 2,
            'shipping_length_cm' => 30, 'shipping_width_cm' => 20, 'shipping_height_cm' => 10,
        ]);
        $quote = app(ShippingManager::class)->quoteOptions(
            ['street1' => '10 High Street', 'city' => 'Ilford', 'postcode' => 'IG6 3UG', 'country' => 'GB'],
            [['product_id' => $product->id, 'quantity' => 3]],
        )[0];
        $metadata = ['fulfilment_method' => 'delivery', 'selected_delivery_option' => $quote];
        if ($booked) {
            $metadata += [
                'environment' => $quote['environment'], 'mode' => $quote['mode'],
                'booking_attempts' => ['dpd' => 'pending'],
                'dpd_booking_attempt' => ['status' => 'created'],
                'dpd_booking' => [
                    'shipment_id' => self::SHIPMENT, 'service_code' => '2^12',
                    'parcel_references' => array_column($quote['parcels'], 'reference'),
                    'tracking_numbers' => array_fill(0, 3, self::NUMBER),
                ],
            ];
        }

        return Order::factory()->paid()->processing()->create([
            'order_number' => 'ORD-SANDBOX-12345678901234567890',
            'customer_name' => 'Test Customer', 'customer_phone' => '07700 900123',
            'shipping_address_line1' => '10 High Street', 'shipping_city' => 'Ilford',
            'shipping_postcode' => 'IG6 3UG', 'shipping_country' => 'GB',
            'shipping_metadata' => $metadata,
        ]);
    }

    private function labels(Order $order, array $pieces = [1, 2, 3]): string
    {
        $reference = mb_substr($order->order_number, 0, 25);
        $pages = array_map(fn ($piece) => "<div>{$reference}</div>\n<div>".self::NUMBER."</div>\n<div>{$piece} of 3</div>", $pieces);

        return "<html><body>\n".implode("\n", $pages)."\n</body></html>";
    }

    public function test_admin_recovers_one_private_combined_label_without_booking_or_looking_up_services_again(): void
    {
        $order = $this->order();
        $url = '/api/admin/orders/'.$order->id;
        $this->getJson($url)->assertOk()->assertJsonPath('can_retrieve_dpd_test_labels', true);
        // The sandbox splits the printed number across spans and the position across lines.
        $html = str_replace([self::NUMBER, ' of 3'], ["<span>1550</span>\n<span>XXXXXXXXXX</span>", "\nof\n3"], $this->labels($order));
        Http::fake([self::LABELS => Http::response(['printString' => [$html]])]);

        $this->postJson($url.'/shipping/label', ['dpd_test_labels_only' => true])
            ->assertOk()->assertJsonPath('can_retrieve_dpd_test_labels', false)
            ->assertJsonPath('can_mark_dpd_ready', true);
        $metadata = $order->refresh()->shipping_metadata;
        $this->assertSame('complete', $metadata['booking_attempts']['dpd']);
        $records = $metadata['shipments'];
        $this->assertSame(['parcel_1', 'parcel_2', 'parcel_3'], array_column($records, 'parcel_reference'));
        $this->assertCount(3, $records);
        $path = $records[0]['label_path'];
        foreach ($records as $record) {
            $this->assertTrue($record['dpd_test_label']);
            $this->assertSame(self::SHIPMENT, $record['shipment_id']);
            $this->assertSame(self::NUMBER, $record['tracking_number']);
            $this->assertSame('local', $record['label_disk']);
            $this->assertSame($path, $record['label_path']);
        }
        $this->assertSame([$path], Storage::disk('local')->allFiles());
        $this->assertSame($html, Storage::disk('local')->get($path));
        Storage::disk('public')->assertMissing($path);
        $this->postJson($url.'/shipping/label')->assertOk();
        $this->postJson($url.'/shipping/track')->assertOk()->assertJsonPath('shipping_status', 'pre_transit');
        Http::assertSentInOrder([
            self::SANDBOX.'/v1/customer/auth/access',
            fn (Request $request) => $request->method() === 'GET' && $request->url() === self::LABELS,
        ]);
    }

    private function fakeDuplicateBooking(string $host, Order $order): void
    {
        Http::fake([
            $host.'/v1/customer/shipping/shipments/domestic' => Http::response(['data' => [
                'shipmentId' => self::SHIPMENT, 'consignments' => [['parcelNumber' => array_fill(0, 3, self::NUMBER)]],
            ]]),
            $host.'/v1/customer/shipping/shipments/'.self::SHIPMENT.'/labels?printerType=0' => Http::response(['data' => ['printString' => [$this->labels($order)]]]),
        ]);
    }

    public function test_new_sandbox_booking_with_repeated_numbers_fetches_the_combined_document_once(): void
    {
        $order = $this->order(booked: false);
        $this->fakeDuplicateBooking(self::SANDBOX, $order);
        $url = '/api/admin/orders/'.$order->id.'/shipping/label';
        $this->postJson($url)->assertOk()->assertJsonPath('shipping_metadata.booking_attempts.dpd', 'complete')
            ->assertJsonPath('can_mark_dpd_ready', true);
        $this->postJson($url)->assertOk();
        $this->assertSame([true, true, true], array_column($order->refresh()->shipping_metadata['shipments'], 'dpd_test_label'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/shipments/domestic')
            && $request['outboundConsignment']['numberOfParcels'] === 3);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === self::LABELS);
        Http::assertSentCount(4); // Authentication, service lookup, one booking and one label.
    }

    private function labelledOrder(): Order
    {
        $order = $this->order();
        Http::fake([self::LABELS => Http::response(['printString' => [$this->labels($order)]])]);
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label', ['dpd_test_labels_only' => true])->assertOk();
        Http::fake(); // Record only calls made after the labels have been saved.

        return $order->refresh();
    }

    public function test_admin_can_mark_and_unmark_all_three_sandbox_parcels_without_another_carrier_call(): void
    {
        $order = $this->labelledOrder();
        $url = '/api/admin/orders/'.$order->id.'/shipping/pickup';
        $this->assertSame(['parcel_count' => 3, 'weight_kg' => 6.45], DpdPickupOrders::parcelSummary($order));
        $this->postJson($url.'/ready')->assertOk()
            ->assertJsonPath('order.dpd_pickup.status', 'ready')
            ->assertJsonPath('order.dpd_pickup.parcel_count', 3)
            ->assertJsonPath('order.can_mark_dpd_ready', false);
        $this->postJson($url.'/cancel', ['expected_status' => 'ready'])->assertOk()
            ->assertJsonPath('order.dpd_pickup', null)->assertJsonPath('order.can_mark_dpd_ready', true);
        $this->assertDatabaseEmpty('dpd_pickups');
        Http::assertNothingSent();
    }

    public function test_queued_test_labels_cannot_be_submitted_after_switching_to_a_live_account(): void
    {
        $order = $this->labelledOrder();
        app(DpdPickupOrders::class)->markReady($order);
        config(['services.shipping.carriers.dpd.base_url' => self::LIVE]);
        $carrier = $this->mock(DpdCollectionClient::class);
        $carrier->allows('availableDates')->andReturn([]);
        $carrier->shouldNotReceive('book');

        $this->artisan('shipping:book-dpd-pickups')->assertSuccessful();
        $this->assertSame('cancelled', $order->dpdPickupOrder()->sole()->status);
        $this->assertDatabaseEmpty('dpd_pickups');
        Http::assertNothingSent();
    }

    private function assertPickupUnavailable(Order $order): void
    {
        $url = '/api/admin/orders/'.$order->id;
        $this->getJson($url)->assertOk()->assertJsonPath('can_mark_dpd_ready', false);
        $this->postJson($url.'/shipping/pickup/ready')->assertUnprocessable();
        $this->assertDatabaseEmpty('dpd_pickup_orders');
        Http::assertNothingSent();
    }

    public function test_pickup_requires_the_saved_document_to_still_cover_every_parcel_on_this_order(): void
    {
        $order = $this->labelledOrder();
        $path = $order->shipping_metadata['shipments'][0]['label_path'];
        foreach (['<html>Invalid label</html>', $this->labels($order, [1, 2]), str_replace('ORD-SANDBOX', 'ORD-OTHER', $this->labels($order))] as $html) {
            Storage::disk('local')->put($path, $html);
            $this->assertPickupUnavailable($order);
        }
        Storage::disk('local')->delete($path);
        $this->assertPickupUnavailable($order);
    }

    #[DataProvider('invalidPickupRecords')]
    public function test_pickup_rejects_records_that_no_longer_match_the_confirmed_booking(string $field, mixed $value): void
    {
        $order = $this->labelledOrder();
        $metadata = $order->shipping_metadata;
        data_set($metadata, $field, $value);
        $order->update(['shipping_metadata' => $metadata]);
        $this->assertPickupUnavailable($order);
    }

    public static function invalidPickupRecords(): array
    {
        return [
            'incomplete booking' => ['booking_attempts.dpd', 'pending'],
            'missing test marker' => ['shipments.1.dpd_test_label', false],
            'different shipment' => ['shipments.1.shipment_id', '987654321'],
            'different tracking number' => ['shipments.1.tracking_number', '2999XXXXXXXXXX'],
            'different parcel' => ['shipments.1.parcel_reference', 'parcel_4'],
            'different network' => ['shipments.1.service_code', '2^71'],
        ];
    }

    public function test_pickup_requires_a_paid_order_and_the_original_sandbox_account_and_environment(): void
    {
        $order = $this->labelledOrder();
        $order->update(['payment_status' => 'pending']);
        $this->assertPickupUnavailable($order);
        $order->update(['payment_status' => 'paid']);
        config(['services.shipping.carriers.dpd.key' => 'another-account']);
        $this->assertPickupUnavailable($order);
        config(['services.shipping.carriers.dpd.key' => 'test-key', 'services.shipping.carriers.dpd.base_url' => self::LIVE]);
        $this->assertPickupUnavailable($order);
        config(['services.shipping.carriers.dpd.base_url' => self::SANDBOX]);
        $previous = app()->environment();
        app()->instance('env', 'production');
        try {
            $this->assertPickupUnavailable($order);
        } finally {
            app()->instance('env', $previous);
        }
    }

    public function test_new_live_booking_with_duplicate_numbers_requires_reconciliation_and_cannot_be_rebooked(): void
    {
        $order = $this->order(booked: false, host: self::LIVE);
        $this->fakeDuplicateBooking(self::LIVE, $order);
        $url = '/api/admin/orders/'.$order->id.'/shipping/label';
        $this->postJson($url)->assertUnprocessable();
        $this->postJson($url)->assertUnprocessable();
        $metadata = $order->refresh()->shipping_metadata;
        $this->assertSame('pending', $metadata['booking_attempts']['dpd']);
        $this->assertSame(self::SHIPMENT, $metadata['dpd_booking']['shipment_id']);
        $this->assertEmpty($metadata['shipments'] ?? []);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/labels'));
        Http::assertSentCount(3); // Authentication, service lookup and a single booking.
    }

    public function test_labels_only_action_cannot_create_a_fresh_booking(): void
    {
        $order = $this->order(booked: false);
        Http::fake();
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label', ['dpd_test_labels_only' => true])
            ->assertUnprocessable();
        $this->assertArrayNotHasKey('booking_attempts', $order->refresh()->shipping_metadata);
        Http::assertNothingSent();
    }

    public function test_production_cannot_retrieve_test_labels_even_with_matching_sandbox_credentials(): void
    {
        $order = $this->order();
        Http::fake();
        $previous = app()->environment();
        app()->instance('env', 'production');
        try {
            $url = '/api/admin/orders/'.$order->id;
            $this->getJson($url)->assertOk()->assertJsonPath('can_retrieve_dpd_test_labels', false);
            $this->postJson($url.'/shipping/label')->assertUnprocessable();
            Http::assertNothingSent();
        } finally {
            app()->instance('env', $previous);
        }
    }

    #[DataProvider('invalidBookings')]
    public function test_ineligible_bookings_never_trigger_retrieval_or_rebooking(string $field, mixed $value, string $host = self::SANDBOX): void
    {
        $order = $this->order(host: $host);
        Http::fake();
        $metadata = $order->shipping_metadata;
        data_set($metadata, $field, $value);
        $order->update(['shipping_metadata' => $metadata]);
        $url = '/api/admin/orders/'.$order->id;
        $this->getJson($url)->assertOk()->assertJsonPath('can_retrieve_dpd_test_labels', false);
        $this->postJson($url.'/shipping/label')->assertUnprocessable();
        $this->assertSame('pending', $order->refresh()->shipping_metadata['booking_attempts']['dpd']);
        $this->assertEmpty($order->shipping_metadata['shipments'] ?? []);
        Http::assertNothingSent();
    }

    public static function invalidBookings(): array
    {
        return [
            'unconfirmed booking' => ['dpd_booking_attempt.status', 'uncertain'],
            'missing shipment ID' => ['dpd_booking.shipment_id', ''],
            'invalid shipment ID' => ['dpd_booking.shipment_id', '123/456'],
            'different network' => ['dpd_booking.service_code', '2^71'],
            'different parcel' => ['dpd_booking.parcel_references.1', 'parcel_4'],
            'different number' => ['dpd_booking.tracking_numbers.1', '15501234567891'],
            'missing number' => ['dpd_booking.tracking_numbers', [self::NUMBER, self::NUMBER]],
            'invalid numbers' => ['dpd_booking.tracking_numbers', array_fill(0, 3, '123')],
            'duplicate numeric numbers' => ['dpd_booking.tracking_numbers', array_fill(0, 3, '15501234567890')],
            'different account' => ['environment', 'other-account'],
            'matching live account' => ['dpd_booking_attempt.status', 'created', self::LIVE],
        ];
    }

    #[DataProvider('invalidLabels')]
    public function test_incomplete_or_unrelated_documents_cannot_complete_a_saved_booking(array $pieces, string $search, string $replace): void
    {
        $order = $this->order();
        $html = Str::replaceFirst($search, $replace, $this->labels($order, $pieces));
        Http::fake([self::LABELS => Http::response(['printString' => [$html]])]);
        $this->postJson('/api/admin/orders/'.$order->id.'/shipping/label')->assertUnprocessable();
        $metadata = $order->refresh()->shipping_metadata;
        $this->assertSame('pending', $metadata['booking_attempts']['dpd']);
        $this->assertEmpty($metadata['shipments'] ?? []);
        $this->assertSame([], Storage::disk('local')->allFiles());
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === self::LABELS);
        Http::assertSentCount(2);
    }

    public static function invalidLabels(): array
    {
        return [
            'missing page' => [[1, 2], '', ''],
            'duplicate page' => [[1, 2, 2], '', ''],
            'wrong order' => [[1, 2, 3], 'ORD-SANDBOX', 'ORD-ANOTHER'],
            'wrong number' => [[1, 2, 3], self::NUMBER, '15501234567891'],
        ];
    }
}
