<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\ShippingQuoteException;
use App\Shipping\TuffnellsGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TuffnellsGatewayTest extends TestCase
{
    private const API = 'https://www.tuffnells.co.uk/api/v1';

    private const TN = 'TN0481290377';

    private const QUOTE = [
        'service' => 'lengths', 'available' => true,
        'subtotalPence' => 1070, 'vatPence' => 214, 'totalPence' => 1284,
        'delivery' => ['from' => '2027-01-07', 'to' => '2027-01-08'],
    ];

    private const PARCEL = [
        'reference' => 'parcel_1', 'carrier' => 'tuffnells',
        'length' => 16, 'width' => 250.1, 'height' => 10, 'weight' => 3.1208,
    ];

    private TuffnellsGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.shipping.carriers.tuffnells.enabled' => true,
            'services.shipping.carriers.tuffnells.booking_enabled' => true,
            'services.shipping.carriers.tuffnells.api_key' => 'private-key',
            'services.shipping.carriers.tuffnells.collection_option' => 'next_day',
            'services.shipping.from_postcode' => 'IG6 3UG',
        ]);
        Http::preventStrayRequests();
        Storage::fake('local');
        $this->gateway = new TuffnellsGateway;
    }

    private function order(): Order
    {
        return new Order([
            'order_number' => 'SO-10492', 'status' => 'processing', 'payment_status' => 'paid',
            'customer_name' => 'Test Customer', 'customer_phone' => '07700900000',
            'customer_email' => 'customer@example.test', 'shipping_address_line1' => '10 High Street',
            'shipping_city' => 'London', 'shipping_postcode' => 'SW1A 1AA', 'shipping_country' => 'United Kingdom',
            'shipping_metadata' => [],
        ]);
    }

    private function quote(array $parcels = [self::PARCEL]): array
    {
        return $this->gateway->quote(['postcode' => 'sw1a1aa', 'country' => 'GB'], [], ['parcels' => $parcels])[0];
    }

    private function context(): array
    {
        return [
            'parcels' => [self::PARCEL, ['reference' => 'parcel_2'] + self::PARCEL],
            'selected_delivery_option' => [
                'service_code' => 'standard', 'tax_basis' => TuffnellsGateway::TAX_BASIS,
                'collection_option' => 'next_day', 'total_pence' => 1284,
            ],
        ];
    }

    private function booked(): array
    {
        return ['trackingNumber' => self::TN, 'status' => 'booked', 'paymentMethod' => 'invoice', 'totalPence' => 1284];
    }

    private function withRecords(): Order
    {
        $order = $this->order();
        $order->shipping_metadata = ['tuffnells_booking' => ['state' => 'booked', 'tracking_number' => self::TN, 'reference' => $order->order_number]];
        $order->shipping_metadata = $order->shipping_metadata + ['shipments' => $this->gateway->confirmedRecords($order, $this->context()['parcels'])];

        return $order;
    }

    public function test_prices_only_standard_with_grouped_sorted_packed_items_and_net_amount(): void
    {
        Http::fake([self::API.'/quotes' => Http::response(['quotes' => [
            ['service' => 'timed'] + self::QUOTE, ['available' => false] + self::QUOTE, self::QUOTE,
        ]])]);
        $option = $this->quote(array_fill(0, 100, self::PARCEL));
        $this->assertSame('standard', $option['service_code']);
        $this->assertSame('lengths', $option['item_service']);
        $this->assertSame('2027-01-08', $option['estimated_delivery_date']);
        $this->assertSame(10.7, $option['rate']);
        $this->assertSame(0.0, $option['vat_amount']);
        $this->assertSame(214, $option['vat_pence']);
        $this->assertSame(1284, $option['total_pence']);
        $this->assertStringNotContainsString('private-key', json_encode($option));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer private-key')
            && $request['collectionPostcode'] === 'IG6 3UG'
            && $request['deliveryPostcode'] === 'SW1A 1AA'
            && $request['residential'] === true
            && $request['collection'] === ['option' => 'next_day']
            && $request['items'][0] === ['quantity' => 99, 'lengthCm' => 251, 'widthCm' => 16, 'heightCm' => 10, 'weightKg' => 3.121]
            && $request['items'][1]['quantity'] === 1);
        Http::assertSentCount(1);
    }

    public function test_invalid_or_unsupported_rates_never_become_a_checkout_price(): void
    {
        Http::fake([self::API.'/quotes' => Http::response(['quotes' => [
            ['available' => false] + self::QUOTE,
            ['service' => 'timed'] + self::QUOTE,
            ['subtotalPence' => '1070'] + self::QUOTE,
            ['totalPence' => 100] + self::QUOTE,
            ['vatPence' => -1] + self::QUOTE,
            ['currency' => 'USD'] + self::QUOTE,
        ]])]);
        $this->expectException(ShippingQuoteException::class);
        $this->quote();
    }

    public function test_invalid_dimensions_or_consignment_limits_are_blocked_before_http(): void
    {
        Http::fake();
        foreach ([
            [['length' => 650.1] + self::PARCEL],
            [['carrier' => 'dpd'] + self::PARCEL],
            [['weight' => '15kg'] + self::PARCEL],
            [['weight' => 151] + self::PARCEL],
            array_fill(0, 7, ['weight' => 150] + self::PARCEL),
            [['width' => 300, 'length' => 300, 'height' => 300] + self::PARCEL],
            array_map(fn ($index) => ['length' => $index] + self::PARCEL, range(100, 150)),
        ] as $parcels) {
            try {
                $this->quote($parcels);
                $this->fail('The invalid parcel plan should have failed.');
            } catch (ShippingQuoteException $exception) {
                $this->assertSame('tuffnells', $exception->carrier);
            }
        }
        Http::assertNothingSent();
    }

    public function test_invalid_credentials_or_non_tuffnells_endpoint_do_not_receive_requests(): void
    {
        Http::fake();
        foreach (['api_key' => '', 'base_url' => 'https://example.com/api/v1', 'enabled' => false] as $name => $value) {
            $key = 'services.shipping.carriers.tuffnells.'.$name;
            $old = config($key);
            config([$key => $value]);
            try {
                $this->quote();
                $this->fail('Incomplete or untrusted configuration cannot send a request.');
            } catch (ShippingQuoteException $e) {
                $this->assertSame('tuffnells', $e->carrier);
            }
            config([$key => $old]);
        }
        Http::assertNothingSent();
    }

    public function test_invoice_booking_uses_gross_price_guard_and_one_private_pdf_for_two_parcels(): void
    {
        Http::fake([
            self::API.'/consignments' => Http::response($this->booked(), 201),
            self::API.'/consignments/'.self::TN.'/label' => Http::response('%PDF-1.7 mock'),
        ]);
        $order = $this->order();
        $result = $this->gateway->createLabel($order, $this->context());
        $this->assertSame('booked', $order->shipping_metadata['tuffnells_booking']['state']);
        $this->assertSame(self::TN, $result['tracking_number']);
        $records = $result['shipping_metadata']['shipments'];
        $this->assertSame(['parcel_1', 'parcel_2'], array_column($records, 'parcel_reference'));
        $this->assertSame('local', $records[0]['label_disk']);
        Storage::disk('local')->assertExists($records[0]['label_path']);
        $this->assertNull($records[1]['label_path']);
        $this->assertNull($result['shipping_label_url']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['service'] === 'standard'
            && $r['expectedTotalPence'] === 1284 && $r['collectionOption'] === 'next_day'
            && $r['residential'] === true && $r['externalRef'] === 'SO-10492' && $r['reference'] === 'SO-10492'
            && $r['delivery']['address']['postcode'] === 'SW1A 1AA' && $r['items'][0]['quantity'] === 2);
        Http::assertSentCount(2);
    }

    public function test_a_long_order_number_is_kept_in_full_and_only_the_printed_reference_is_shortened(): void
    {
        $order = $this->order();
        $order->order_number = str_repeat('A', 60).str_repeat('B', 60);
        Http::fake([
            self::API.'/consignments' => Http::response($this->booked() + [
                'consignment' => ['externalRef' => $order->order_number, 'reference' => str_repeat('A', 60)],
            ], 201),
            self::API.'/consignments/'.self::TN.'/label' => Http::response('%PDF-1.7 labels'),
        ]);
        $this->gateway->createLabel($order, $this->context());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['externalRef'] === $order->order_number
            && $r['reference'] === str_repeat('A', 60));
        $this->assertSame($order->order_number, $order->shipping_metadata['tuffnells_booking']['reference']);
        Http::assertSentCount(2);
    }

    public function test_too_long_order_number_is_rejected_instead_of_truncating_its_identity(): void
    {
        Http::fake();
        $order = $this->order();
        $order->order_number = str_repeat('A', 121);
        try {
            $this->gateway->createLabel($order, $this->context());
            $this->fail('A truncated order number could link an unrelated shipment.');
        } catch (BookingNotCreated $error) {
            $this->assertStringContainsString('120', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_payment_link_stays_private_and_pending_attempt_is_never_reposted(): void
    {
        $url = 'https://checkout.stripe.com/c/pay/cs_live_test#example';
        Http::fake([self::API.'/consignments' => Http::response([
            'error' => ['code' => 'payment_required'], 'checkoutUrl' => $url,
        ], 402)]);
        $order = $this->order();
        foreach ([1, 2] as $_) {
            $result = $this->gateway->createLabel($order, $this->context());
            $this->assertSame(['shipments' => []], $result['shipping_metadata']);
            $booking = $order->shipping_metadata['tuffnells_booking'];
            $this->assertSame('awaiting_payment', $booking['state']);
            $this->assertSame($url, Crypt::decryptString($booking['checkout_url']));
            $this->assertStringNotContainsString($url, json_encode($booking, JSON_UNESCAPED_SLASHES));
        }
        Http::assertSentCount(1);
    }

    public function test_label_failure_keeps_tracking_and_subsequent_attempt_only_downloads_labels(): void
    {
        Http::fake([
            self::API.'/consignments' => Http::response($this->booked(), 201),
            self::API.'/consignments/'.self::TN.'/label' => Http::sequence()->push('private error', 500)->push('%PDF-1.5 mock'),
        ]);
        $order = $this->order();
        $first = $this->gateway->createLabel($order, $this->context());
        $this->assertSame(self::TN, $first['tracking_number']);
        $this->assertNotEmpty($first['shipping_metadata']['shipments'][0]['label_error']);
        $retry = $this->gateway->createLabel($order, $this->context());
        $this->assertNotEmpty($retry['shipping_metadata']['shipments'][0]['label_path']);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
    }

    public function test_unpaid_refunded_or_disabled_orders_cannot_be_booked(): void
    {
        Http::fake();
        foreach (['pending', 'refunded', 'paid'] as $state) {
            $order = $this->order();
            $order->payment_status = $state;
            if ($state === 'paid') {
                config(['services.shipping.carriers.tuffnells.booking_enabled' => false]);
            }
            try {
                $this->gateway->createLabel($order, $this->context());
                $this->fail('Invalid order should not be booked.');
            } catch (BookingNotCreated $e) {
                $this->assertStringContainsString('paid', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public static function bookingFailures(): array
    {
        return [
            'quote changed' => [409, ['error' => ['code' => 'price_changed']], true],
            'postcode not found' => [422, ['error' => ['code' => 'postcode_not_found']], true],
            'unknown outcome' => [503, ['error' => ['message' => 'PRIVATE']], false],
            'untrusted payment link' => [402, ['error' => ['code' => 'payment_required'], 'checkoutUrl' => 'https://checkout.stripe.com.evil.test/c/pay/PRIVATE'], false],
            'unrelated checkout' => [402, ['error' => ['code' => 'payment_required'], 'externalRef' => 'OTHER', 'checkoutUrl' => 'https://checkout.stripe.com/c/pay/PRIVATE'], false],
            'only the label matches' => [201, ['trackingNumber' => self::TN, 'status' => 'booked', 'totalPence' => 1284,
                'consignment' => ['reference' => 'SO-10492', 'externalRef' => 'OTHER']], false],
            'tracking missing' => [201, ['status' => 'booked'], false],
            'incorrect price' => [201, ['trackingNumber' => self::TN, 'status' => 'booked', 'totalPence' => 1285], false],
            'mismatched tracking' => [201, ['trackingNumber' => self::TN, 'status' => 'booked', 'totalPence' => 1284, 'consignment' => ['id' => 'TN11111']], false],
        ];
    }

    #[DataProvider('bookingFailures')]
    public function test_only_confirmed_rejections_can_be_retried(int $status, array $body, bool $rejected): void
    {
        Http::fake([self::API.'/consignments' => Http::response($body, $status)]);
        try {
            $this->gateway->createLabel($this->order(), $this->context());
            $this->fail('Invalid response must fail.');
        } catch (RuntimeException $e) {
            $this->assertSame($rejected, $e instanceof BookingNotCreated);
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_ambiguous_timeout_is_not_retried_or_reported_as_a_rejection(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('PRIVATE');
        });
        try {
            $this->gateway->createLabel($this->order(), $this->context());
            $this->fail('A timeout should fail.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(BookingNotCreated::class, $e);
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
        }
        $this->assertSame(1, $calls);
    }

    public function test_tracking_and_cancellation_each_use_one_request_for_the_whole_consignment(): void
    {
        Http::fake([
            self::API.'/consignments/'.self::TN => Http::response(['id' => self::TN, 'status' => 'collected', 'reference' => 'SO-10492']),
            self::API.'/consignments/'.self::TN.'/cancel' => Http::response(['ok' => true, 'status' => 'cancelled']),
        ]);
        $order = $this->withRecords();
        $this->assertSame('in_transit', $this->gateway->track($order)['shipping_status']);
        $this->assertSame('voided', $this->gateway->voidShipment($order)['shipping_status']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/cancel'));
        Http::assertSentCount(2);
    }

    public function test_tracking_uses_the_external_reference_even_when_the_label_says_something_else(): void
    {
        Http::fake([self::API.'/consignments/'.self::TN => Http::sequence()
            ->push(['id' => self::TN, 'status' => 'collected', 'reference' => 'Box A', 'externalRef' => 'SO-10492'])
            ->push(['id' => self::TN, 'status' => 'delivered', 'reference' => 'SO-10492', 'externalRef' => 'OTHER'])]);
        $order = $this->withRecords();
        $this->assertSame('in_transit', $this->gateway->track($order)['shipping_status']);
        $this->expectException(RuntimeException::class);
        $this->gateway->track($order);
    }

    public function test_tracking_refuses_mismatched_consignment_identity(): void
    {
        Http::fake([self::API.'/consignments/'.self::TN => Http::response(['id' => 'TN999999', 'status' => 'delivered'])]);
        $this->expectException(RuntimeException::class);
        $this->gateway->lookup(self::TN);
    }

    public function test_collection_day_refusal_leaves_the_booking_active(): void
    {
        Http::fake([self::API.'/consignments/'.self::TN.'/cancel' => Http::response(['error' => ['code' => 'not_cancellable']], 409)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no longer cancel');
        $this->gateway->voidShipment($this->withRecords());
    }
}
