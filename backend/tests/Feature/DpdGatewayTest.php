<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\DpdGateway;
use App\Shipping\ShippingQuoteException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DpdGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://developers.api.customers.dpd.co.uk';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
        config([
            'services.shipping.carriers.dpd.base_url' => self::HOST,
            'services.shipping.carriers.dpd.key' => 'test-key',
            'services.shipping.carriers.dpd.secret' => 'test-secret',
            'services.shipping.carriers.dpd.service_code' => '',
            'services.shipping.carriers.dpd.saturday_service_code' => '',
            'services.shipping.carriers.dpd.pricebook_enabled' => true,
            'services.shipping.carriers.dpd.fuel_percent' => null,
            'services.shipping.carriers.dpd.limits' => [
                'max_weight_kg' => 30, 'max_length_cm' => 100, 'max_dimensions_cm' => [100, 70, 60],
            ],
            'services.shipping.from_name' => 'Midia Metal',
            'services.shipping.from_company' => 'Midia Metal',
            'services.shipping.from_address_line1' => 'Unit 8A Cromwell Centre',
            'services.shipping.from_address_line2' => '',
            'services.shipping.from_city' => 'Ilford',
            'services.shipping.from_county' => '',
            'services.shipping.from_postcode' => 'IG6 3UG',
            'services.shipping.from_country' => 'GB',
            'services.shipping.from_phone' => '020 1234 5678',
        ]);
    }

    private function order(array $attributes = []): Order
    {
        return Order::factory()->create(array_replace([
            'customer_name' => 'Test Customer', 'customer_email' => 'customer@example.com',
            'customer_phone' => '07700 900123', 'shipping_address_line1' => '10 High Street',
            'shipping_city' => 'London', 'shipping_postcode' => 'SW1A 1AA', 'shipping_country' => 'GB',
        ], $attributes));
    }

    private function context(int $count = 1): array
    {
        return [
            'parcels' => array_map(fn (int $index) => [
                'reference' => 'parcel_'.$index, 'carrier' => 'dpd', 'weight' => 2.15,
                'length' => 32, 'width' => 22, 'height' => 12, 'distance_unit' => 'cm', 'mass_unit' => 'kg',
            ], range(1, $count)),
            'selected_delivery_option' => ['service' => 'DPD Next Day', 'service_code' => '1^12'],
        ];
    }

    private function bookingResponse(int $count = 1): array
    {
        return ['data' => [
            'shipmentId' => 'dpd-shipment-1',
            'consignments' => [['consignmentNumber' => '1564352774', 'parcelNumber' => array_slice(['15501234567890', '15501234567891'], 0, $count)]],
        ]];
    }

    private function standardService(string $code = '1^12'): array
    {
        return ['networkKey' => $code, 'networkDesc' => 'DPD NEXT DAY',
            'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Dpd Next Day'],
            'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N'];
    }

    public function test_quotes_the_agreed_tariff_only_after_the_api_confirms_the_standard_parcel_service(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [$this->standardService('account-network')]]),
        ]);
        $options = app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG', 'country' => 'GB'], [], $this->context());
        $this->assertCount(1, $options);
        $this->assertEquals(6.03, $options[0]['rate']);
        $this->assertEquals(6.03, $options[0]['net_rate']);
        $this->assertSame('account-network', $options[0]['service_code']);
        $this->assertSame('approved_pricebook', $options[0]['price_source']);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/shipments/'));
    }

    #[DataProvider('unpricedServices')]
    public function test_other_services_cannot_receive_the_standard_parcel_price(array $overrides): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [array_replace_recursive($this->standardService(), $overrides)]]),
        ]);
        try {
            app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG'], [], $this->context());
            $this->fail('Only an eligible agreed parcel service may receive a price.');
        } catch (ShippingQuoteException $exception) {
            $this->assertSame('dpd_service_unavailable', $exception->reason);
        }
        Http::assertSentCount(2);
    }

    public static function unpricedServices(): array
    {
        return [
            'timed' => [['networkDesc' => 'DPD 12:00']],
            'weekday network with Saturday service description' => [['service' => ['serviceDesc' => 'Saturday']]],
            'bag' => [['product' => ['productDesc' => 'Expresspak']]],
            'pickup' => [['networkDetails' => ['shipToPickup' => 'Y']]],
            'customs' => [['proforma' => 'M']],
            'missing identity' => [['product' => ['productDesc' => null]]],
        ];
    }

    public function test_actual_dpd_local_service_names_select_only_untimed_weekday_and_saturday_parcels(): void
    {
        // Account service names observed on 8 Dec 2026, with additional ineligible examples.
        $services = array_map(fn (array $row) => ['networkKey' => $row[0], 'networkDesc' => $row[1],
            'product' => ['productDesc' => $row[2]], 'service' => ['serviceDesc' => $row[3]],
            'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N'], [
                ['2^08', 'Parcel By 1030', 'Parcel', 'By 10:30'],
                ['example-sat-1030', 'Parcel Sat By 1030', 'Parcel', 'Saturday By 10:30'],
                ['example-sat-12', 'Parcel Sat By 12', 'Parcel', 'Saturday By 12'],
                ['2^12', 'Parcel Next Day', 'Parcel', 'Next Day'],
                ['2^32', 'Expak 5 Next Day', 'Expresspak 5', 'Next Day'],
                ['2^71', 'Parcel Saturday', 'Parcel', 'Saturday'],
                ['example-sat-expak', 'Expak 5 Saturday', 'Expresspak 5', 'Saturday'],
                ['example-sat-freight', 'Freight Saturday', 'Freight', 'Saturday'],
                ['example-sunday', 'Parcel Sunday', 'Parcel', 'Sunday'],
                ['2^82', 'Freight Next Day', 'Freight', 'Next Day'],
            ]);
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => $services]),
        ]);
        $options = app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG'], [], $this->context());
        $this->assertCount(2, $options);
        $this->assertEquals(['2^12' => 6.03, '2^71' => 11.85], array_column($options, 'rate', 'service_code'));
        Http::assertSentCount(2);
    }

    public function test_account_can_offer_the_saturday_service_on_its_own(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [[
                'networkKey' => '2^71', 'networkDesc' => 'Parcel Saturday',
                'product' => ['productDesc' => 'Parcel'], 'service' => ['serviceDesc' => 'Saturday'],
                'networkDetails' => ['shipToPickup' => 'N'], 'proforma' => 'N',
            ]]]),
        ]);
        $options = app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG'], [], $this->context());
        $this->assertCount(1, $options);
        $this->assertSame('2^71', $options[0]['service_code']);
        $this->assertEquals(11.85, $options[0]['rate']);
    }

    public function test_multiple_standard_services_require_an_explicit_account_code(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [$this->standardService(), $this->standardService('1^99')]]),
        ]);
        try {
            app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG'], [], $this->context());
            $this->fail('Ambiguous network selection must be configured.');
        } catch (ShippingQuoteException $exception) {
            $this->assertSame('dpd_service_ambiguous', $exception->reason);
        }
        config(['services.shipping.carriers.dpd.service_code' => '1^99']);
        $this->assertSame('1^99', app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG'], [], $this->context())[0]['service_code']);
        config(['services.shipping.carriers.dpd.service_code' => 'missing-network']);
        $this->expectException(ShippingQuoteException::class);
        app(DpdGateway::class)->quote(['postcode' => 'IG6 3UG'], [], $this->context());
    }

    public function test_ambiguous_saturday_network_leaves_weekday_available_and_accepts_a_separate_override(): void
    {
        $saturday = array_replace($this->standardService('2^71'), [
            'networkDesc' => 'Parcel Saturday', 'service' => ['serviceDesc' => 'Saturday'],
        ]);
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [
                $this->standardService('2^12'), $saturday, array_replace($saturday, ['networkKey' => 'other-saturday']),
            ]]),
        ]);
        $gateway = app(DpdGateway::class);
        $destination = ['postcode' => 'IG6 3UG'];
        config(['services.shipping.carriers.dpd.service_code' => '2^12']);
        $weekday = $gateway->quote($destination, [], $this->context());
        $this->assertSame(['2^12'], array_column($weekday, 'service_code'));

        config(['services.shipping.carriers.dpd.saturday_service_code' => 'other-saturday']);
        $options = $gateway->quote($destination, [], $this->context());
        $this->assertEquals(['2^12' => 6.03, 'other-saturday' => 11.85], array_column($options, 'rate', 'service_code'));
    }

    #[DataProvider('changedPricedServices')]
    public function test_a_priced_service_that_changes_type_is_rejected_before_booking(?string $quotedTariff, string $networkDesc, string $serviceDesc): void
    {
        $replacement = array_replace($this->standardService(), ['networkDesc' => $networkDesc, 'service' => ['serviceDesc' => $serviceDesc]]);
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [$replacement]]),
        ]);
        $context = $this->context();
        $context['selected_delivery_option']['price_source'] = 'approved_pricebook';
        if ($quotedTariff !== null) {
            $context['selected_delivery_option']['dpd_tariff_service'] = $quotedTariff;
        }
        $order = $this->order();
        try {
            app(DpdGateway::class)->createLabel($order, $context);
            $this->fail('The quoted network now identifies a different service.');
        } catch (BookingNotCreated) {
            $this->assertNull(data_get($order->refresh()->shipping_metadata, 'dpd_booking_attempt'));
        }
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/shipments/'));
    }

    public static function changedPricedServices(): array
    {
        return [
            'legacy weekday quote cannot book Saturday' => [null, 'Parcel Saturday', 'Saturday'],
            'weekday quote cannot book Saturday' => ['weekday', 'Parcel Saturday', 'Saturday'],
            'Saturday quote cannot book weekday' => ['saturday', 'Parcel Next Day', 'Next Day'],
            'Saturday quote cannot book a timed upgrade' => ['saturday', 'Parcel Sat By 12', 'Saturday By 12'],
        ];
    }

    public function test_books_all_dpd_parcels_once_with_official_authentication_and_stores_private_labels(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [['networkKey' => '1^12']]]),
            self::HOST.'/v1/customer/shipping/shipments/domestic' => Http::response($this->bookingResponse(2)),
            self::HOST.'/v1/customer/shipping/shipments/dpd-shipment-1/labels*' => Http::response(['printString' => ['<html>DPD label</html>']]),
        ]);
        $order = $this->order(['shipping_metadata' => [
            'selected_delivery_option' => ['service_code' => 'old-service'],
            'shipments' => [['provider' => 'tuffnells', 'shipment_id' => 'TN0481290377']],
        ]]);
        $gateway = app(DpdGateway::class);
        $result = $gateway->createLabel($order, $this->context(2));

        Http::assertSent(fn (Request $request) => $request->url() === self::HOST.'/v1/customer/auth/access'
            && $request->method() === 'GET' && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-key:test-secret')));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic')
            && $request->hasHeader('Authorization', 'Bearer test-access') && $request->hasHeader('client-id', 'test-key')
            && $request['outboundConsignment']['networkCode'] === '1^12'
            && $request['outboundConsignment']['numberOfParcels'] === 2
            && $request['outboundConsignment']['totalWeight'] === 4.3
            && $request['outboundConsignment']['deliveryDetails']['address']['postcode'] === 'SW1A 1AA');
        $this->assertSame('dpd', $result['shipping_provider']);
        $this->assertSame('pre_transit', $result['shipping_status']);
        $this->assertNull($result['shipping_label_url']);
        $this->assertCount(2, $result['shipping_metadata']['shipments']);
        foreach ($result['shipping_metadata']['shipments'] as $shipment) {
            $this->assertSame('local', $shipment['label_disk']);
            $this->assertSame('<html>DPD label</html>', Storage::disk('local')->get($shipment['label_path']));
        }
        $this->assertCount(3, $order->refresh()->shipping_metadata['shipments']);
        $this->assertSame('TN0481290377', $order->shipping_metadata['shipments'][0]['shipment_id']);
        $gateway->createLabel($order, $this->context(2));
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/reference/outboundservices')
            && $request['shipmentType'] === 0 && $request['numberOfParcels'] === 2 && $request['totalWeight'] === 4.3
            && $request['collectionDetails']['address']['postcode'] === 'IG6 3UG'
            && $request['deliveryDetails']['address']['postcode'] === 'SW1A 1AA');
    }

    #[DataProvider('failedLabelResponses')]
    public function test_label_failure_keeps_booking_and_recovers_without_another_booking(array $failedResponse, int $status): void
    {
        $labelUrl = self::HOST.'/v1/customer/shipping/shipments/dpd-shipment-1/labels?printerType=0&parcelNumbers=';
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [['networkKey' => '1^12']]]),
            self::HOST.'/v1/customer/shipping/shipments/domestic' => Http::response($this->bookingResponse(2)),
            $labelUrl.'15501234567890' => Http::sequence()->push(['printString' => ['<html>First label</html>']]),
            $labelUrl.'15501234567891' => Http::sequence()->push($failedResponse, $status)
                ->push(['data' => ['printString' => ['<html>Second label</html>']]]),
        ]);
        $order = $this->order();
        $gateway = app(DpdGateway::class);
        try {
            $gateway->createLabel($order, $this->context(2));
            $this->fail('The second label retrieval should fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($status === 200 ? 'already booked' : 'retrieve the label', $exception->getMessage());
        }
        $this->assertCount(2, $order->refresh()->shipping_metadata['shipments']);
        $this->assertSame('dpd-shipment-1', $order->shipping_metadata['dpd_booking']['shipment_id']);
        $this->assertNotEmpty($order->shipping_metadata['shipments'][0]['label_path']);
        $this->assertArrayNotHasKey('label_path', $order->shipping_metadata['shipments'][1]);
        $result = $gateway->createLabel($order, $this->context(2));
        $this->assertSame('<html>Second label</html>', Storage::disk('local')->get($result['shipping_metadata']['shipments'][1]['label_path']));
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic')));
        Http::assertSequencesAreEmpty();
    }

    public static function failedLabelResponses(): array
    {
        return [
            'service unavailable' => [[], 503],
            'carrier error alongside label' => [['error' => ['code' => 'LABEL_ERROR'], 'data' => ['printString' => ['label']]], 200],
            'keyed object in place of list' => [['data' => ['printString' => ['unexpected' => 'label']]], 200],
            'more than one label for a single parcel' => [['data' => ['printString' => ['one', 'two']]], 200],
            'empty label' => [['data' => ['printString' => ['  ']]], 200],
        ];
    }

    #[DataProvider('notificationRules')]
    public function test_booking_uses_the_selected_services_notification_rule(
        ?string $rule, string $email, string $phone, ?array $notifications, bool $includeName
    ): void {
        $eligibleService = array_filter(['networkKey' => '1^12', 'notifyRequired' => $rule]);
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response([
                'data' => [['networkKey' => '1^13', 'notifyRequired' => 'M'], $eligibleService],
            ]),
            self::HOST.'/v1/customer/shipping/shipments/domestic' => Http::response($this->bookingResponse()),
            self::HOST.'/v1/customer/shipping/shipments/dpd-shipment-1/labels*' => Http::response(['printString' => ['label']]),
        ]);
        $order = $this->order(['customer_email' => $email, 'customer_phone' => $phone]);
        $context = $this->context();
        $context['parcels'][0]['weight'] = 0.03;
        app(DpdGateway::class)->createLabel($order, $context);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/reference/outboundservices') && $request['totalWeight'] === 0.1);
        $bookings = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic'));
        $this->assertCount(1, $bookings);
        $consignment = $bookings->first()[0]['outboundConsignment'];
        $this->assertSame(0.1, $consignment['totalWeight']);
        $delivery = $consignment['deliveryDetails'];
        $this->assertSame($notifications !== null, array_key_exists('notificationDetails', $delivery));
        $this->assertSame($notifications, $delivery['notificationDetails'] ?? null);
        $this->assertSame($includeName ? 'Test Customer' : null, $delivery['contactDetails']['contactName'] ?? null);
        $this->assertNotEmpty($delivery['contactDetails']['telephone']);
    }

    public static function notificationRules(): array
    {
        $email = 'customer@example.com';

        return [
            'mandatory UK mobile' => ['M', $email, '+44 (0)7700 900123', ['email' => $email, 'mobile' => '+447700900123'], true],
            'mandatory international number' => ['M', $email, '0033 6 12 34 56 78', ['email' => $email, 'mobile' => '+33612345678'], true],
            'optional valid email only' => ['Y', $email, '07700 900123', ['email' => $email], true],
            'optional invalid email omitted' => ['Y', 'invalid', '020 7946 0123', null, true],
            'prohibited' => ['N', $email, '07700 900123', null, false],
            'unspecified' => [null, $email, '07700 900123', null, false],
        ];
    }

    #[DataProvider('invalidNotificationInputs')]
    public function test_unusable_notification_details_stop_booking_before_a_pending_attempt(string $rule, array $attributes): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [['networkKey' => '1^12', 'notifyRequired' => $rule]]]),
        ]);
        $order = $this->order($attributes);
        try {
            app(DpdGateway::class)->createLabel($order, $this->context());
            $this->fail('Invalid notification details must be caught before booking.');
        } catch (BookingNotCreated $exception) {
            $this->assertStringContainsString('notification', $exception->getMessage());
        }

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic'));
        $this->assertNull(data_get($order->refresh()->shipping_metadata, 'dpd_booking_attempt'));
    }

    public static function invalidNotificationInputs(): array
    {
        return [
            'missing name' => ['M', ['customer_name' => ' ']],
            'invalid email' => ['M', ['customer_email' => 'invalid']],
            'email exceeds carrier limit' => ['M', ['customer_email' => str_repeat('a', 60).'@'.str_repeat('b', 40).'.com']],
            'missing phone' => ['M', ['customer_phone' => null]],
            'UK landline' => ['M', ['customer_phone' => '+44 20 7946 0123']],
            'malformed phone' => ['M', ['customer_phone' => '07700 900123 ext 0']],
            'overlong international number' => ['M', ['customer_phone' => '+33612345678901234']],
            'unknown service rule' => ['other', []],
        ];
    }

    public function test_ambiguous_booking_failure_requires_account_check_before_a_repeat_attempt(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [['networkKey' => '1^12']]]),
            self::HOST.'/v1/customer/shipping/shipments/domestic' => Http::response([], 500),
        ]);
        $order = $this->order();
        $gateway = app(DpdGateway::class);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $gateway->createLabel($order, $this->context());
                $this->fail('Ambiguous bookings must not be retried.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Check the DPD account', $exception->getMessage());
            }
        }
        $this->assertSame('uncertain', $order->refresh()->shipping_metadata['dpd_booking_attempt']['status']);
        Http::assertSentCount(3);
    }

    public function test_incomplete_success_does_not_trigger_duplicate_booking(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [['networkKey' => '1^12']]]),
            self::HOST.'/v1/customer/shipping/shipments/domestic' => Http::response(['data' => ['shipmentId' => 'already-booked']]),
        ]);
        $order = $this->order();
        $gateway = app(DpdGateway::class);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $gateway->createLabel($order, $this->context());
                $this->fail('Incomplete booking details must be checked.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Check the DPD account', $exception->getMessage());
            }
        }
        $this->assertSame('already-booked', $order->refresh()->shipping_metadata['dpd_booking']['shipment_id']);
        Http::assertSentCount(3);
    }

    public function test_unavailable_service_is_rejected_without_sending_a_booking(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/shipping/reference/outboundservices' => Http::response(['data' => [['networkKey' => '1^13']]]),
        ]);
        $order = $this->order();
        try {
            app(DpdGateway::class)->createLabel($order, $this->context());
            $this->fail('An unavailable network code must not be booked.');
        } catch (BookingNotCreated $exception) {
            $this->assertStringContainsString('service is unavailable', $exception->getMessage());
        }
        $this->assertNull(data_get($order->refresh()->shipping_metadata, 'dpd_booking_attempt'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/shipments/domestic'));
    }

    public function test_missing_credentials_and_wrong_carrier_are_rejected_before_booking(): void
    {
        Http::fake();
        config(['services.shipping.carriers.dpd.key' => '']);
        $order = $this->order();
        try {
            app(DpdGateway::class)->createLabel($order, $this->context());
            $this->fail('Credentials must be required.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('account is not configured', $exception->getMessage());
        }
        $context = $this->context();
        $context['parcels'][0]['carrier'] = 'tuffnells';
        try {
            app(DpdGateway::class)->createLabel($order, $context);
            $this->fail('Tuffnells parcels must not be sent to DPD.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('not eligible', $exception->getMessage());
        }
        Http::assertNothingSent();
        $this->assertNull($order->refresh()->shipping_metadata);
    }

    public function test_tracking_uses_actual_dpd_parcel_status_without_marking_unfinished_packages_delivered(): void
    {
        Http::fake([
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
            self::HOST.'/v1/customer/parcel/tracking' => Http::response(['data' => ['parcelDetails' => [
                ['parcelNumber' => '15501234567890', 'deliveryStatus' => 'Delivered', 'trackingEvents' => [['type' => 'Delivery']]],
                ['parcelNumber' => '15501234567891', 'deliveryStatus' => 'Out for delivery'],
            ]]]),
        ]);
        $shipments = array_map(fn (string $number) => [
            'provider' => 'dpd', 'carrier' => 'DPD', 'service' => 'DPD Next Day', 'service_code' => '1^12',
            'shipment_id' => 'dpd-shipment-1', 'tracking_number' => $number, 'status' => 'pre_transit',
        ], ['15501234567890', '15501234567891']);
        $result = app(DpdGateway::class)->track($this->order(['shipping_metadata' => ['shipments' => $shipments]]));

        $this->assertSame('in_transit', $result['shipping_status']);
        $this->assertSame(['delivered', 'out_for_delivery'], array_column($result['shipping_metadata']['shipments'], 'status'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/parcel/tracking')
            && $request['parcelNumbers'] === ['15501234567890', '15501234567891']);
    }

    public function test_void_does_not_claim_success_without_a_documented_carrier_cancellation_api(): void
    {
        Http::fake();
        try {
            app(DpdGateway::class)->voidShipment($this->order());
            $this->fail('Cancellation cannot be invented.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not support shipment cancellation', $exception->getMessage());
        }
        Http::assertNothingSent();
    }
}
