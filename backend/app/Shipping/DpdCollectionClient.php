<?php

namespace App\Shipping;

use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;

/** DPD UK Collections API for parcels that already have a shipping label. */
class DpdCollectionClient
{
    private const PATH = '/v1/customer/collection';

    private const COLLECTION_CODE = '/^\d{4}\*\d{5}\*\d{6}$/D';

    public function __construct(private DpdGateway $dpd) {}

    public function availableDates(): array
    {
        $origin = $this->origin();
        $now = now('Europe/London');
        if ($this->mocked()) {
            $dates = [];
            $day = $now->toImmutable();
            while (count($dates) < 5) {
                $day = $day->addWeekday();
                $dates[] = ['date' => $day->toDateString(), 'firstInArea' => '09:00', 'lastInArea' => '17:00', 'collectionCutOff' => '12:00'];
            }

            return $dates;
        }

        try {
            $response = $this->dpd->authenticatedRequest()->get(self::PATH.'/collection-dates', [
                'country' => $origin['countryCode'], 'postcode' => $origin['postcode'],
            ]);
        } catch (ConnectionException|ShippingQuoteException $exception) {
            throw new BookingNotCreated('DPD collection dates could not be retrieved. Check the account connection and try again.', 0, $exception);
        }
        $rows = $response->json('data');
        if (! $response->successful() || $response->json('error') || ! is_array($rows) || ! array_is_list($rows)) {
            throw new BookingNotCreated('DPD could not confirm the available collection dates.');
        }
        $dates = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! $this->validDate($row['date'] ?? null)
                || ! $this->validTime($row['firstInArea'] ?? null) || ! $this->validTime($row['lastInArea'] ?? null)
                || ! $this->validTime($row['collectionCutOff'] ?? null) || $row['firstInArea'] >= $row['lastInArea']) {
                throw new BookingNotCreated('DPD returned an invalid collection window.');
            }
            if ($row['date'] < $now->toDateString() || ($row['date'] === $now->toDateString()
                && $now->format('H:i') >= min($row['collectionCutOff'], $row['lastInArea']))) {
                continue;
            }
            $dates[] = Arr::only($row, ['date', 'firstInArea', 'lastInArea', 'collectionCutOff']);
        }

        return $dates;
    }

    public function book(string $date, string $readyTime, string $closeTime, int $parcelCount, float $weightKg): array
    {
        $now = now('Europe/London');
        if (! $this->validDate($date) || ! $this->validTime($readyTime) || ! $this->validTime($closeTime)
            || $readyTime >= $closeTime || "$date $closeTime" <= $now->format('Y-m-d H:i')) {
            throw new BookingNotCreated('Select a current DPD collection date and time window.');
        }
        if ($parcelCount < 1 || ! is_finite($weightKg) || $weightKg <= 0) {
            throw new BookingNotCreated('The DPD collection requires a positive parcel count and packed weight.');
        }
        $address = $this->origin();
        $name = trim((string) config('services.shipping.from_name'));
        $phone = DpdGateway::formatPhone((string) config('services.shipping.from_phone'));
        $email = trim((string) config('services.shipping.from_email'));
        if ($name === '' || mb_strlen($name) > 35 || ! preg_match('/^\+?\d{7,15}$/D', $phone)) {
            throw new BookingNotCreated('Configure a valid collection contact name and telephone number in the shipping origin settings.');
        }
        if ($this->validEmail($email)) {
            $contact = ['contactName' => $name, 'email' => $email];
            $notify = ['email' => $email];
        } elseif (preg_match('/^(?:0|\+44)(?:7[1-57-9]\d{8}|7624\d{6})$/D', $phone)) {
            $contact = ['contactName' => $name, 'sms' => $phone];
            $notify = ['mobile' => $phone];
        } else {
            throw new BookingNotCreated('Configure a valid origin email address or UK mobile number for DPD collection notifications.');
        }
        $contact['accountIdentity'] = $this->accountIdentity();
        if ($this->mocked()) {
            $reference = 'TEST-'.Str::uuid();

            return ['collectionCode' => $reference, 'collectionReference' => $reference] + $contact;
        }
        $data = $this->submit(self::PATH, ['collection' => [
            'address' => $address,
            'contactDetails' => ['contactName' => $name, 'telephone' => $phone],
            'notificationDetails' => $notify,
            'collectionDate' => $date, 'readyTime' => $readyTime, 'closeTime' => $closeTime,
            'shipment' => ['parcelQuantity' => $parcelCount, 'totalWeight' => $weightKg, 'isBulk' => false],
        ]]);
        $code = $data['collectionCode'] ?? null;
        if (! is_string($code) || ! preg_match(self::COLLECTION_CODE, $code)) {
            throw new RuntimeException('DPD did not return complete collection confirmation. Check the collection in MyDPD.');
        }
        // The create endpoint confirms with the collection code. The formatted reference is optional.
        $reference = $data['collectionReference'] ?? null;
        $reference = is_string($reference) && trim($reference) !== '' && mb_strlen($reference) <= 255 ? trim($reference) : $code;

        return ['collectionCode' => $code, 'collectionReference' => $reference] + $contact;
    }

    public function cancel(string $collectionCode, array $contact): void
    {
        if (($contact['accountIdentity'] ?? null) !== $this->accountIdentity()) {
            throw new BookingNotCreated('The current DPD connection does not match the account that booked this collection. Check the original account in MyDPD.');
        }
        if ($this->mocked()) {
            if (! str_starts_with($collectionCode, 'TEST-')) {
                throw new BookingNotCreated('A carrier collection cannot be cancelled in simulated shipping mode.');
            }

            return;
        }
        $name = $contact['contactName'] ?? null;
        $notify = Arr::only($contact, ['contactName', 'email', 'sms']);
        if (! preg_match(self::COLLECTION_CODE, $collectionCode)
            || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 35
            || (empty($notify['email']) && empty($notify['sms']))
            || (isset($notify['email']) && ! $this->validEmail($notify['email']))
            || (isset($notify['sms']) && (! is_string($notify['sms']) || ! preg_match('/^\+?\d{7,15}$/D', $notify['sms'])))) {
            throw new BookingNotCreated('A valid DPD collection code and its original notification contact are required for cancellation.');
        }
        $data = $this->submit(self::PATH.'/'.rawurlencode($collectionCode).'/actions/can', ['notificationDetails' => $notify]);
        if (($data['collectionCode'] ?? null) !== $collectionCode) {
            throw new RuntimeException('DPD did not confirm cancellation of this collection. Check its status in MyDPD.');
        }
    }

    private function submit(string $path, array $payload): array
    {
        // Authentication happens before the carrier mutation and can safely be retried.
        try {
            $request = $this->dpd->authenticatedRequest();
        } catch (ShippingQuoteException $exception) {
            throw new BookingNotCreated('The collection request could not be sent. Check the DPD account connection.', 0, $exception);
        }
        try {
            $response = $request->post($path, $payload);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('DPD did not confirm the collection request. Check its status in MyDPD before retrying.', 0, $exception);
        }
        if ($response->clientError() && ! in_array($response->status(), [408, 429], true)) {
            throw new BookingNotCreated('DPD rejected the collection request (HTTP '.$response->status().'). Check the collection details and your DPD account.');
        }
        $data = $response->json('data');
        if (! $response->successful() || $response->json('error') || ! is_array($data)) {
            throw new RuntimeException('DPD did not confirm the collection request. Check its status in MyDPD before retrying.');
        }

        return $data;
    }

    private function origin(): array
    {
        $value = static fn (string $field): string => trim((string) config('services.shipping.from_'.$field));
        $country = strtoupper($value('country'));
        if (! in_array($country, ['GB', 'UK', 'GREAT BRITAIN', 'UNITED KINGDOM'], true)) {
            throw new BookingNotCreated('DPD collections require a Great Britain shipping origin.');
        }
        $address = [
            'countryCode' => 'GB', 'postcode' => strtoupper($value('postcode')),
            'organisation' => $value('company'), 'street' => $value('address_line1'), 'locality' => $value('address_line2'),
            'town' => $value('city'), 'county' => $value('county'),
        ];
        // Keep the full workshop address within DPD's 35-character address fields.
        foreach (['organisation', 'street', 'locality', 'town', 'county'] as $field) {
            if (mb_strlen($address[$field]) > 35) {
                $address[$field] = preg_replace('/\s+/u', ' ', $address[$field]);
                if (mb_strlen($address[$field]) > 35) {
                    $address[$field] = str_replace(', ', ' ', $address[$field]);
                }
            }
        }
        if ($address['street'] === '' || $address['town'] === '' || $address['postcode'] === ''
            || mb_strlen($address['postcode']) > 8 || max(array_map('mb_strlen', $address)) > 35) {
            throw new BookingNotCreated('Complete the DPD collection address in the shipping origin settings. Address lines must fit 35 characters and postcode 8.');
        }

        return array_filter($address, static fn (string $value): bool => $value !== '');
    }

    private function validDate(mixed $date): bool
    {
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            return false;
        }

        return DateTimeImmutable::createFromFormat('!Y-m-d', $date)?->format('Y-m-d') === $date;
    }

    private function validTime(mixed $time): bool
    {
        return is_string($time) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) === 1;
    }

    private function validEmail(mixed $email): bool
    {
        return is_string($email) && strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL)
            && preg_match('/^[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,8}$/iD', $email) === 1;
    }

    private function mocked(): bool
    {
        return app()->environment('local', 'testing') && (bool) config('services.shipping.mock', false);
    }

    private function accountIdentity(): string
    {
        if ($this->mocked()) {
            return 'mock';
        }

        return hash('sha256', json_encode([
            rtrim((string) config('services.shipping.carriers.dpd.base_url'), '/'),
            trim((string) config('services.shipping.carriers.dpd.key')),
        ], JSON_THROW_ON_ERROR));
    }
}
