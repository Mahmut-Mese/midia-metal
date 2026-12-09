<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Shipping\FedExGateway;
use App\Shipping\ShippingQuoteException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FedExGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
        config(['services.shipping.carriers.fedex' => [
            'base_url' => 'https://apis-sandbox.fedex.com', 'client_id' => 'test-client',
            'client_secret' => 'test-secret', 'account_number' => '123456789',
        ]]);
    }

    public function test_quotes_real_account_rates_for_all_packages_using_metric_units(): void
    {
        $this->fake(['rate/v1/rates/quotes' => $this->rates()]);
        $parcels = $this->context()['parcels'];
        $parcels[] = array_merge($parcels[0], ['reference' => 'divider_2', 'weight' => 2.1251]);
        $options = (new FedExGateway)->quote($this->address(), [], ['parcels' => $parcels]);

        $this->assertCount(1, $options);
        $this->assertSame(14.25, $options[0]['rate']);
        $this->assertSame(14.25, $options[0]['carrier_net_rate']);
        $this->assertSame(0.0, $options[0]['vat_rate']);
        $this->assertSame(0.0, $options[0]['vat_amount']);
        $this->assertSame('carrier_net_freight_and_surcharges', $options[0]['tax_basis']);
        $this->assertSame('FEDEX_PRIORITY', $options[0]['service_code']);
        $this->assertNull($options[0]['delivery_days']);
        $this->assertCount(2, $options[0]['rate_ids']);
        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/rate/v1/rates/quotes')) {
                return false;
            }

            return $request->hasHeader('Authorization', 'Bearer account-token')
                && $request['accountNumber']['value'] === '123456789'
                && $request['requestedShipment']['rateRequestType'] === ['ACCOUNT']
                && $request['requestedShipment']['recipient']['address']['countryCode'] === 'GB'
                && count($request['requestedShipment']['requestedPackageLineItems']) === 2
                && $request['requestedShipment']['requestedPackageLineItems'][0]['dimensions'] === ['units' => 'CM', 'length' => 151, 'width' => 10, 'height' => 5]
                && $request['requestedShipment']['requestedPackageLineItems'][1]['weight'] === ['units' => 'KG', 'value' => 2.126];
        });
    }

    public function test_missing_credentials_fail_before_any_http_request(): void
    {
        Http::fake();
        config(['services.shipping.carriers.fedex.client_secret' => '']);
        try {
            (new FedExGateway)->quote($this->address(), [], $this->context());
            $this->fail('Missing account credentials should block FedEx.');
        } catch (ShippingQuoteException $e) {
            $this->assertSame('fedex_credentials_missing', $e->reason);
            $this->assertSame('fedex', $e->carrier);
            $this->assertStringContainsString('not configured', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    #[DataProvider('quoteFailureResponses')]
    public function test_quote_failures_identify_the_cause_without_exposing_carrier_response_data(string $path, int $status, array|string $body, string $reason): void
    {
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'account-token', 'expires_in' => 3600]),
            '*'.$path => Http::response($body, $status),
        ]);

        try {
            (new FedExGateway)->quote($this->address(), [], $this->context());
            $this->fail('The failed carrier response must not produce a delivery option.');
        } catch (ShippingQuoteException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame('fedex', $e->carrier);
            $this->assertStringContainsString('FedEx', $e->getMessage());
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            $this->assertStringNotContainsString('test-secret', $e->getMessage());
        }

        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), $path)));
    }

    public static function quoteFailureResponses(): array
    {
        $privateError = ['errors' => [['code' => 'PRIVATE.ACCOUNT.DATA', 'message' => 'PRIVATE response test-secret']]];

        return [
            'authentication rejected' => ['/oauth/token', 401, $privateError, 'fedex_authentication_failed'],
            'authentication response invalid' => ['/oauth/token', 200, ['access_token' => 'PRIVATE', 'expires_in' => 0], 'fedex_authentication_failed'],
            'authentication service unavailable' => ['/oauth/token', 503, $privateError, 'fedex_service_unavailable'],
            'rate account access rejected' => ['/rate/v1/rates/quotes', 403, $privateError, 'fedex_authentication_failed'],
            'rate service overloaded' => ['/rate/v1/rates/quotes', 429, $privateError, 'fedex_service_unavailable'],
            'rate service unavailable' => ['/rate/v1/rates/quotes', 503, $privateError, 'fedex_service_unavailable'],
            'rate request rejected' => ['/rate/v1/rates/quotes', 400, $privateError, 'fedex_request_rejected'],
            'rate error in successful HTTP response' => ['/rate/v1/rates/quotes', 200, $privateError, 'fedex_request_rejected'],
            'rate response invalid' => ['/rate/v1/rates/quotes', 200, '<html>PRIVATE test-secret</html>', 'fedex_invalid_response'],
            'no account rates' => ['/rate/v1/rates/quotes', 200, ['output' => ['rateReplyDetails' => []]], 'fedex_rates_unavailable'],
        ];
    }

    #[DataProvider('connectionFailurePaths')]
    public function test_connection_failures_have_a_safe_specific_warning_and_are_not_retried(string $path): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use ($path, &$attempts) {
            if (str_ends_with($request->url(), $path)) {
                $attempts++;
                throw new ConnectionException('PRIVATE request URL with test-secret and account data');
            }

            return Http::response(['access_token' => 'account-token', 'expires_in' => 3600]);
        });

        try {
            (new FedExGateway)->quote($this->address(), [], $this->context());
            $this->fail('An unreachable carrier cannot produce a delivery quote.');
        } catch (ShippingQuoteException $e) {
            $this->assertSame('fedex_connection_failed', $e->reason);
            $this->assertSame('fedex', $e->carrier);
            $this->assertStringContainsString('FedEx could not be reached', $e->getMessage());
            $this->assertStringNotContainsString('PRIVATE', $e->getMessage());
            $this->assertStringNotContainsString('test-secret', $e->getMessage());
        }
        $this->assertSame(1, $attempts);
    }

    public static function connectionFailurePaths(): array
    {
        return [
            'authentication endpoint' => ['/oauth/token'],
            'rates endpoint' => ['/rate/v1/rates/quotes'],
        ];
    }

    public function test_rounded_measurements_over_the_fedex_girth_limit_are_rejected_before_quoting_or_booking(): void
    {
        Http::fake();
        // Decimal length plus girth is 329.5 cm, but the API receives 332 cm.
        $context = ['parcels' => [array_merge($this->context()['parcels'][0], [
            'length' => 273.5, 'width' => 20.5, 'height' => 7.5,
        ])]];

        foreach (['quote', 'createLabel'] as $action) {
            try {
                $gateway = new FedExGateway;
                if ($action === 'quote') {
                    $gateway->quote($this->address(), [], $context);
                } else {
                    $gateway->createLabel($this->order(), $context);
                }
                $this->fail('FedEx must reject rounded parcels over its limit before '.$action.'.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('exceeds the FedEx parcel limits after rounding', $e->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_rounded_measurements_exactly_at_the_fedex_girth_limit_can_be_quoted(): void
    {
        $this->fake(['rate/v1/rates/quotes' => $this->rates()]);
        $context = ['parcels' => [array_merge($this->context()['parcels'][0], [
            'length' => 7.5, 'width' => 273.5, 'height' => 19.5,
        ])]];

        $this->assertCount(1, (new FedExGateway)->quote($this->address(), [], $context));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/rate/v1/rates/quotes')
            && $request['requestedShipment']['requestedPackageLineItems'][0]['dimensions'] === [
                'units' => 'CM', 'length' => 274, 'width' => 20, 'height' => 8,
            ]);
    }

    public function test_destinations_requiring_customs_data_are_rejected_before_quoting_or_booking(): void
    {
        Http::fake();
        foreach ([['country' => 'FR', 'postcode' => '75001'], ['country' => 'GB', 'postcode' => 'BT1 1AA']] as $destination) {
            try {
                (new FedExGateway)->quote(array_merge($this->address(), $destination), [], $this->context());
                $this->fail('Unsupported customs destinations must not receive a purchasable quote.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Great Britain domestic', $e->getMessage());
            }
        }
        $order = $this->order();
        $order->shipping_postcode = 'BT1 1AA';
        try {
            (new FedExGateway)->createLabel($order, $this->context());
            $this->fail('Unsupported customs destinations must not be booked.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Great Britain domestic', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_oauth_is_cached_per_account_and_credential_set(): void
    {
        $this->fake(['rate/v1/rates/quotes' => $this->rates()]);
        $gateway = new FedExGateway;
        $gateway->quote($this->address(), [], $this->context());
        $gateway->quote($this->address(), [], $this->context());
        config(['services.shipping.carriers.fedex.account_number' => '987654321']);
        $gateway->quote($this->address(), [], $this->context());

        $this->assertCount(2, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/oauth/token')));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth/token')
            && $r['grant_type'] === 'client_credentials' && $r['client_id'] === 'test-client');
    }

    public function test_list_rates_and_foreign_currency_are_not_substituted_for_account_rates(): void
    {
        $rates = $this->rates();
        $rates['output']['rateReplyDetails'][0]['ratedShipmentDetails'] = [
            ['rateType' => 'PAYOR_LIST_SHIPMENT', 'totalNetCharge' => 9.99, 'currency' => 'GBP'],
            ['rateType' => 'PAYOR_ACCOUNT_SHIPMENT', 'totalNetCharge' => 8.99, 'currency' => 'USD'],
        ];
        $this->fake(['rate/v1/rates/quotes' => $rates]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no GBP account rates');
        (new FedExGateway)->quote($this->address(), [], $this->context());
    }

    public function test_customer_is_charged_the_explicit_net_fedex_amount(): void
    {
        $rates = $this->rates();
        $rates['output']['rateReplyDetails'][0]['ratedShipmentDetails'][0] = [
            'rateType' => 'ACCOUNT', 'totalNetFedExCharge' => 10.00, 'totalNetCharge' => 12.00,
            'totalVatCharge' => 2.00, 'totalNetChargeWithDutiesAndTaxes' => 16.00, 'currency' => 'GBP',
        ];
        $this->fake(['rate/v1/rates/quotes' => $rates]);
        $option = (new FedExGateway)->quote($this->address(), [], $this->context())[0];

        $this->assertSame(10.0, $option['rate']);
        $this->assertSame(10.0, $option['carrier_net_rate']);
        $this->assertSame(0.0, $option['vat_amount']);
    }

    public function test_an_ambiguous_tax_basis_is_not_used_as_a_checkout_price(): void
    {
        $rates = $this->rates();
        unset($rates['output']['rateReplyDetails'][0]['ratedShipmentDetails'][0]['totalNetFedExCharge']);
        $this->fake(['rate/v1/rates/quotes' => $rates]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no GBP account rates');
        (new FedExGateway)->quote($this->address(), [], $this->context());
    }

    public function test_booking_uses_selected_service_and_saves_each_pdf_privately(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->fake(['ship/v1/shipments' => $this->booking()]);
        $order = $this->order();
        $context = $this->context();
        $context['parcels'][] = array_merge($context['parcels'][0], ['reference' => 'divider_2']);
        $context['selected_delivery_option'] = ['service_code' => 'FEDEX_PRIORITY', 'service' => 'FedEx Priority'];
        $result = (new FedExGateway)->createLabel($order, $context);

        $this->assertSame('100000000001', $result['shipping_shipment_id']);
        $this->assertNull($result['shipping_label_url']);
        $this->assertSame('pre_transit', $result['shipping_status']);
        $this->assertCount(2, $result['shipping_metadata']['shipments']);
        foreach ($result['shipping_metadata']['shipments'] as $shipment) {
            $this->assertSame('local', $shipment['label_disk']);
            Storage::disk('local')->assertExists($shipment['label_path']);
            Storage::disk('public')->assertMissing($shipment['label_path']);
            $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($shipment['label_path']));
        }
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/ship/v1/shipments')
            && $r['labelResponseOptions'] === 'LABEL'
            && $r['requestedShipment']['serviceType'] === 'FEDEX_PRIORITY'
            && $r['requestedShipment']['totalPackageCount'] === 2
            && $r['requestedShipment']['labelSpecification']['imageType'] === 'PDF');
    }

    public function test_missing_label_preserves_confirmed_booking_for_reconciliation(): void
    {
        Storage::fake('local');
        $response = $this->booking();
        $response['output']['transactionShipments'][0]['pieceResponses'][0]['packageDocuments'][0]['encodedLabel'] = base64_encode('<html>error</html>');
        $this->fake(['ship/v1/shipments' => $response]);
        $result = (new FedExGateway)->createLabel($this->order(), $this->context());

        $this->assertSame('100000000001', $result['tracking_number']);
        $this->assertNull($result['shipping_metadata']['shipments'][0]['label_path']);
        $this->assertNotEmpty($result['shipping_metadata']['shipments'][0]['label_error']);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/v1/shipments')));
    }

    public function test_missing_selected_service_never_books_a_different_service(): void
    {
        Http::fake();
        $order = $this->order();
        $order->shipping_metadata = [];
        try {
            (new FedExGateway)->createLabel($order, $this->context());
            $this->fail('A booking requires the quoted service.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Select a quoted FedEx service', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_tracking_maps_fedex_status_and_does_not_track_other_carriers(): void
    {
        $this->fake(['track/v1/trackingnumbers' => ['output' => ['completeTrackResults' => [[
            'trackingNumber' => '100000000001', 'trackResults' => [[
                'trackingNumberInfo' => ['trackingNumber' => '100000000001'],
                'latestStatusDetail' => ['code' => 'DL', 'statusByLocale' => 'Delivered'],
            ]],
        ]]]]]);
        $order = $this->orderWithShipment();
        $metadata = $order->shipping_metadata;
        $metadata['shipments'][] = ['provider' => 'dpd', 'tracking_number' => 'dpd123'];
        $order->shipping_metadata = $metadata;
        $result = (new FedExGateway)->track($order);

        $this->assertSame('delivered', $result['shipping_status']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/track/v1/trackingnumbers')
            && $r['trackingInfo'] === [['trackingNumberInfo' => ['trackingNumber' => '100000000001']]]);
    }

    public function test_cancellation_requires_explicit_carrier_confirmation(): void
    {
        $this->fake(['ship/v1/shipments/cancel' => ['output' => ['cancelledShipment' => false]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not confirm cancellation');
        (new FedExGateway)->voidShipment($this->orderWithShipment());
    }

    public function test_confirmed_cancellation_voids_master_shipment_once(): void
    {
        $this->fake(['ship/v1/shipments/cancel' => ['output' => ['cancelledShipment' => true]]]);
        $order = $this->orderWithShipment();
        $metadata = $order->shipping_metadata;
        $metadata['shipments'][] = array_merge($metadata['shipments'][0], ['tracking_number' => '100000000002']);
        $order->shipping_metadata = $metadata;
        $result = (new FedExGateway)->voidShipment($order);

        $this->assertSame('voided', $result['shipping_status']);
        $this->assertCount(1, $result['shipping_metadata']['void_results']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/ship/v1/shipments/cancel')
            && $r->method() === 'PUT' && $r['trackingNumber'] === '100000000001'
            && $r['deletionControl'] === 'DELETE_ALL_PACKAGES');
    }

    public function test_carrier_failure_is_not_retried_and_does_not_expose_response_content(): void
    {
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 'account-token', 'expires_in' => 3600]),
            '*/ship/v1/shipments' => Http::response(['errors' => [['code' => 'ACCOUNT.ERROR', 'message' => 'Private account data']]], 503),
        ]);
        try {
            (new FedExGateway)->createLabel($this->order(), $this->context());
            $this->fail('Carrier failure must not create a successful shipment.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('Private account data', $e->getMessage());
        }
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/ship/v1/shipments')));
    }

    private function fake(array $responses): void
    {
        $fakes = ['*/oauth/token' => Http::response(['access_token' => 'account-token', 'expires_in' => 3600])];
        foreach ($responses as $path => $response) {
            $fakes['https://apis-sandbox.fedex.com/'.$path] = Http::response($response);
        }
        Http::fake($fakes);
    }

    private function context(): array
    {
        return ['parcels' => [['reference' => 'divider_1', 'carrier' => 'fedex', 'length' => 150.2, 'width' => 10, 'height' => 5, 'weight' => 2.1]]];
    }

    private function address(): array
    {
        return ['street1' => '10 High Street', 'city' => 'London', 'postcode' => 'SW1A 1AA', 'country' => 'United Kingdom'];
    }

    private function rates(): array
    {
        return ['output' => ['rateReplyDetails' => [[
            'serviceType' => 'FEDEX_PRIORITY', 'serviceName' => 'FedEx Priority',
            'ratedShipmentDetails' => [['rateType' => 'PAYOR_ACCOUNT_SHIPMENT', 'totalNetCharge' => 17.10, 'totalNetFedExCharge' => 14.25, 'currency' => 'GBP']],
        ]]]];
    }

    private function booking(): array
    {
        $pieces = [];
        foreach ([1, 2] as $number) {
            $pieces[] = ['trackingNumber' => '10000000000'.$number, 'packageSequenceNumber' => $number,
                'packageDocuments' => [['contentType' => 'LABEL', 'docType' => 'PDF', 'encodedLabel' => base64_encode('%PDF-1.4 test label')]],
            ];
        }

        return ['output' => ['transactionShipments' => [['masterTrackingNumber' => '100000000001', 'pieceResponses' => $pieces]]]];
    }

    private function order(): Order
    {
        return new Order([
            'order_number' => 'MM-TEST', 'customer_name' => 'Test Customer', 'customer_phone' => '07700900000',
            'customer_email' => 'customer@example.test', 'shipping_address_line1' => '10 High Street',
            'shipping_city' => 'London', 'shipping_postcode' => 'SW1A 1AA', 'shipping_country' => 'United Kingdom',
            'shipping_metadata' => ['selected_delivery_option' => ['service_code' => 'FEDEX_PRIORITY', 'service' => 'FedEx Priority']],
        ]);
    }

    private function orderWithShipment(): Order
    {
        $order = $this->order();
        $order->shipping_provider = 'fedex';
        $order->shipping_metadata = ['shipments' => [[
            'provider' => 'fedex', 'carrier' => 'FedEx', 'tracking_number' => '100000000001',
            'shipment_id' => '100000000001', 'status' => 'pre_transit',
        ]]];

        return $order;
    }
}
