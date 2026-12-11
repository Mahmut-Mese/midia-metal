<?php

namespace Tests\Feature;

use App\Shipping\BookingNotCreated;
use App\Shipping\DpdCollectionClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DpdCollectionGatewayTest extends TestCase
{
    private const HOST = 'https://developers.api.customers.dpd.co.uk';

    private const CODE = '0046*20715*038881';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-08-10 10:00', 'Europe/London'));
        Http::preventStrayRequests();
        config([
            'services.shipping.mock' => false,
            'services.shipping.carriers.dpd.base_url' => self::HOST,
            'services.shipping.carriers.dpd.key' => 'test-key',
            'services.shipping.carriers.dpd.secret' => 'test-secret',
            'services.shipping.from_name' => 'Dispatch',
            'services.shipping.from_company' => 'Metal Shop',
            'services.shipping.from_address_line1' => '1 High Road',
            'services.shipping.from_address_line2' => '',
            'services.shipping.from_city' => 'Ilford',
            'services.shipping.from_county' => 'Essex',
            'services.shipping.from_postcode' => 'IG6 3UG',
            'services.shipping.from_country' => 'GB',
            'services.shipping.from_email' => 'dispatch@example.com',
            'services.shipping.from_phone' => '020 1234 5678',
        ]);
    }

    private function fake(array $responses): void
    {
        Http::fake($responses + [
            self::HOST.'/v1/customer/auth/access' => Http::response(['data' => ['accessToken' => 'test-access']]),
        ]);
    }

    public function test_dates_use_origin_and_london_time_and_skip_expired_carrier_windows(): void
    {
        $window = ['firstInArea' => '12:00', 'lastInArea' => '15:00', 'collectionCutOff' => '10:00'];
        $this->fake([self::HOST.'/v1/customer/collection/collection-dates*' => Http::response(['data' => [
            ['date' => '2026-08-09'] + $window,
            ['date' => '2026-08-10'] + $window,
            ['date' => '2026-08-11', 'extra' => 'discard'] + $window,
        ]])]);
        $this->assertSame([['date' => '2026-08-11'] + $window], app(DpdCollectionClient::class)->availableDates());
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::HOST.'/v1/customer/collection/collection-dates?country=GB&postcode=IG6%203UG'
            && $request->hasHeader('client-id', 'test-key') && $request->hasHeader('Authorization', 'Bearer test-access'));
    }

    public function test_malformed_availability_does_not_suggest_a_window(): void
    {
        $this->fake([self::HOST.'/v1/customer/collection/collection-dates*' => Http::response(['data' => [
            ['date' => '2026-08-32', 'firstInArea' => '10:01', 'lastInArea' => '16:00', 'collectionCutOff' => '09:00'],
        ]])]);
        $this->expectException(BookingNotCreated::class);
        app(DpdCollectionClient::class)->availableDates();
    }

    public function test_prelabelled_request_sends_group_totals_and_cancel_uses_original_contact_and_code(): void
    {
        $path = self::HOST.'/v1/customer/collection';
        $cancelPath = $path.'/'.rawurlencode(self::CODE).'/actions/can';
        $this->fake([
            $path => Http::response(['data' => ['collectionCode' => self::CODE, 'collectionReference' => '0046 038 881']]),
            $cancelPath => Http::response(['data' => ['collectionCode' => self::CODE]]),
        ]);
        $client = app(DpdCollectionClient::class);
        $booking = $client->book('2026-08-11', '12:00', '15:00', 3, 9.345);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $booking['accountIdentity']);
        $this->assertSame([
            'collectionCode' => self::CODE, 'collectionReference' => '0046 038 881',
            'contactName' => 'Dispatch', 'email' => 'dispatch@example.com',
        ], Arr::except($booking, ['accountIdentity']));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === $path
            && $request->data() === ['collection' => [
                'address' => ['countryCode' => 'GB', 'postcode' => 'IG6 3UG', 'organisation' => 'Metal Shop',
                    'street' => '1 High Road', 'town' => 'Ilford', 'county' => 'Essex'],
                'contactDetails' => ['contactName' => 'Dispatch', 'telephone' => '02012345678'],
                'notificationDetails' => ['email' => 'dispatch@example.com'],
                'collectionDate' => '2026-08-11', 'readyTime' => '12:00', 'closeTime' => '15:00',
                'shipment' => ['parcelQuantity' => 3, 'totalWeight' => 9.345, 'isBulk' => false],
            ]]);
        config(['services.shipping.from_email' => 'changed@example.com']);
        $client->cancel(self::CODE, $booking);
        Http::assertSent(fn (Request $request) => $request->url() === $cancelPath && $request->method() === 'POST'
            && $request->data() === ['notificationDetails' => ['contactName' => 'Dispatch', 'email' => 'dispatch@example.com']]);
        Http::assertSentCount(3);
    }

    public function test_origin_mobile_can_supply_the_saved_cancellation_contact(): void
    {
        config(['services.shipping.from_email' => '', 'services.shipping.from_phone' => '+44 (0)7700 900123']);
        $this->fake([self::HOST.'/v1/customer/collection' => Http::response(['data' => ['collectionCode' => self::CODE]])]);
        $booking = app(DpdCollectionClient::class)->book('2026-08-11', '12:00', '15:00', 1, 2);
        $this->assertSame(self::CODE, $booking['collectionReference']);
        $this->assertSame('+447700900123', $booking['sms']);
        Http::assertSent(fn (Request $request) => data_get($request->data(), 'collection.notificationDetails') === ['mobile' => '+447700900123']);
    }

    public function test_collection_fits_the_workshop_locality_without_dropping_address_words(): void
    {
        config(['services.shipping.from_address_line2' => 'Roebuck Road, Hainault Business Park']);
        $this->fake([self::HOST.'/v1/customer/collection' => Http::response(['data' => ['collectionCode' => self::CODE]])]);
        $client = app(DpdCollectionClient::class);
        $client->book('2026-08-11', '12:00', '15:00', 1, 2);
        Http::assertSent(fn (Request $request) => data_get($request->data(), 'collection.address.locality') === 'Roebuck Road Hainault Business Park');

        config(['services.shipping.from_address_line2' => 'Roebuck Road, Hainault Business Park Extension']);
        try {
            $client->book('2026-08-11', '12:00', '15:00', 1, 2);
            $this->fail('An address must not be truncated to fit carrier limits.');
        } catch (BookingNotCreated $exception) {
            $this->assertStringContainsString('35 characters', $exception->getMessage());
        }
        Http::assertSentCount(2);
    }

    #[DataProvider('failedCarrierResponses')]
    public function test_booking_failure_distinguishes_rejection_from_unconfirmed_outcome(int $status, array $payload, bool $rejected): void
    {
        $this->fake([self::HOST.'/v1/customer/collection' => Http::response($payload, $status)]);
        try {
            app(DpdCollectionClient::class)->book('2026-08-11', '12:00', '15:00', 1, 1);
            $this->fail('An unconfirmed collection cannot be reported as booked.');
        } catch (RuntimeException $exception) {
            $this->assertSame($rejected, $exception instanceof BookingNotCreated);
        }
        Http::assertSentCount(2);
    }

    public static function failedCarrierResponses(): array
    {
        return [
            'validation rejected' => [400, ['error' => [['code' => 101]]], true],
            'timed out' => [408, [], false],
            'server failure' => [503, [], false],
            'reference without a collection code' => [200, ['data' => ['collectionReference' => '0046 038 881']], false],
            'malformed code' => [200, ['data' => ['collectionCode' => 'bad', 'collectionReference' => 'ref']], false],
        ];
    }

    public function test_authentication_failure_does_not_send_a_booking(): void
    {
        $this->fake([self::HOST.'/v1/customer/auth/access' => Http::response([], 503)]);
        try {
            app(DpdCollectionClient::class)->book('2026-08-11', '12:00', '15:00', 1, 2);
            $this->fail('Authentication must succeed before booking.');
        } catch (BookingNotCreated) {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        }
    }

    public function test_cancellation_requires_matching_carrier_acknowledgement(): void
    {
        $this->fake([
            self::HOST.'/v1/customer/collection' => Http::response(['data' => ['collectionCode' => self::CODE]]),
            self::HOST.'/v1/customer/collection/*/actions/can' => Http::response(['data' => ['collectionCode' => '0046*20715*038882']]),
        ]);
        $client = app(DpdCollectionClient::class);
        $booking = $client->book('2026-08-11', '12:00', '15:00', 1, 2);
        try {
            $client->cancel(self::CODE, $booking);
            $this->fail('Only the requested collection may be reported cancelled.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(BookingNotCreated::class, $exception);
            $this->assertStringContainsString('did not confirm', $exception->getMessage());
        }
    }

    #[DataProvider('changedAccounts')]
    public function test_cancellation_requires_the_same_account_and_environment(array $changedSettings): void
    {
        $this->fake([self::HOST.'/v1/customer/collection' => Http::response(['data' => ['collectionCode' => self::CODE]])]);
        $client = app(DpdCollectionClient::class);
        $booking = $client->book('2026-08-11', '12:00', '15:00', 1, 2);
        config($changedSettings);
        try {
            $client->cancel(self::CODE, $booking);
            $this->fail('A changed carrier account must not receive the cancellation.');
        } catch (BookingNotCreated $exception) {
            $this->assertStringContainsString('original account', $exception->getMessage());
        }
        Http::assertSentCount(2);
    }

    public static function changedAccounts(): array
    {
        return [
            'sandbox changed to live' => [['services.shipping.carriers.dpd.base_url' => 'https://api.customers.dpd.co.uk']],
            'different client' => [['services.shipping.carriers.dpd.key' => 'another-client']],
            'switched to simulated mode' => [['services.shipping.mock' => true]],
        ];
    }

    public function test_simulated_collections_stay_offline_and_cannot_acknowledge_a_real_cancellation(): void
    {
        config(['services.shipping.mock' => true]);
        Http::fake();
        $client = app(DpdCollectionClient::class);
        $this->assertNotEmpty($client->availableDates());
        $booking = $client->book('2026-08-11', '12:00', '15:00', 1, 2);
        $this->assertStringStartsWith('TEST-', $booking['collectionCode']);
        $client->cancel($booking['collectionCode'], $booking);
        try {
            $client->cancel(self::CODE, $booking);
            $this->fail('Simulated shipping cannot acknowledge cancellation of a real collection.');
        } catch (BookingNotCreated) {
            Http::assertNothingSent();
        }
    }
}
