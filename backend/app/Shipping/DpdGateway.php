<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** DPD UK customer API: https://developers.api.dpd.co.uk/shipping/introduction */
class DpdGateway implements ShippingGateway
{
    private ?string $accessToken = null;

    public function provider(): string
    {
        return 'dpd';
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        $parcels = array_values($context['parcels'] ?? []);
        $book = app(DpdPricebook::class);
        // Reject unpriced destinations and parcel shapes before calling the carrier.
        $weekdayPrice = $book->price($toAddress, $parcels);
        $services = $this->availableServices($toAddress, $parcels);
        $codes = [
            'weekday' => trim((string) config('services.shipping.carriers.dpd.service_code')),
            'saturday' => trim((string) config('services.shipping.carriers.dpd.saturday_service_code')),
        ];
        $networks = [];
        foreach ($services as $service) {
            $tariff = $this->parcelTariff($service);
            if ($tariff !== null && ($codes[$tariff] === '' || $codes[$tariff] === $service['networkKey'])) {
                $networks[$tariff][] = $service['networkKey'];
            }
        }
        if ($networks === []) {
            throw new ShippingQuoteException('dpd_service_unavailable', 'DPD has not confirmed a weekday or Saturday parcel service for this basket and address. Please contact us for a delivery quote.', 'dpd');
        }

        $notes = app(DpdDeliveryEstimates::class)->notes(now('Europe/London')->toImmutable());
        $options = [];
        foreach (['weekday', 'saturday'] as $tariff) {
            $matches = array_values(array_unique($networks[$tariff] ?? []));
            if (count($matches) !== 1) {
                continue;
            }
            $saturday = $tariff === 'saturday';
            $price = $saturday ? $book->price($toAddress, $parcels, $tariff) : $weekdayPrice;
            $options[] = array_merge($price, [
                'provider' => 'dpd', 'carrier' => 'DPD Local',
                'service' => $saturday ? 'DPD Saturday delivery' : 'DPD weekday delivery',
                'service_code' => $matches[0],
                'parcels' => $parcels, 'parcel_summary' => $context['parcel_summary'] ?? null,
                'delivery_days' => null, 'estimated_delivery_date' => null,
                'delivery_notes' => $notes[$tariff],
            ]);
        }
        if ($options === []) {
            throw new ShippingQuoteException('dpd_service_ambiguous', 'The DPD account has more than one matching delivery service. Please contact us so we can select the correct service.', 'dpd');
        }

        return $options;
    }

    private function parcelTariff(array $service): ?string
    {
        $normalize = static fn ($value) => is_string($value) ? strtoupper(trim(preg_replace('/\s+/', ' ', $value))) : '';
        if ($normalize(data_get($service, 'product.productDesc')) !== 'PARCEL'
            || in_array(data_get($service, 'networkDetails.shipToPickup'), ['Y', 'M'], true)
            || in_array($service['proforma'] ?? null, ['Y', 'M'], true)) {
            return null;
        }
        $network = $normalize($service['networkDesc'] ?? null);
        $description = $normalize(data_get($service, 'service.serviceDesc'));
        if (in_array($network, ['DPD NEXT DAY', 'DPD LOCAL NEXT DAY', 'PARCEL NEXT DAY'], true)
            && in_array($description, ['DPD NEXT DAY', 'DPD LOCAL NEXT DAY', 'NEXT DAY'], true)) {
            return 'weekday';
        }
        if (in_array($network, ['DPD SATURDAY', 'DPD LOCAL SATURDAY', 'PARCEL SATURDAY'], true)
            && in_array($description, ['DPD SATURDAY', 'DPD LOCAL SATURDAY', 'SATURDAY'], true)) {
            return 'saturday';
        }

        return null;
    }

    public function createLabel(Order $order, array $context = []): array
    {
        return $this->issueLabel($order, $context, false);
    }

    /** The dispatch ledger owns the booking lock and encrypted document.
     * Never copy the marketplace recipient onto a persisted website order. */
    public function marketplaceLabel(string $number, array $address, array $plan): array
    {
        $delivery = new Order;
        $delivery->fill($address);
        $delivery->order_number = $number;
        try {
            $option = collect($this->quote(ShippingManager::checkoutAddress($address), [], $plan))
                ->firstWhere('dpd_tariff_service', 'weekday');
        } catch (ShippingQuoteException $e) {
            throw new BookingNotCreated($e->getMessage());
        }
        if (! $option) {
            throw new BookingNotCreated('No eligible DPD weekday service.');
        }

        return $this->issueLabel($delivery, ['selected_delivery_option' => $option] + $plan, true);
    }

    private function issueLabel(Order $order, array $context, bool $private): array
    {
        $parcels = array_values($context['parcels'] ?? []);
        try {
            $this->validateParcels($parcels);
        } catch (RuntimeException $exception) {
            throw new BookingNotCreated($exception->getMessage());
        }

        $selected = $context['selected_delivery_option'] ?? data_get($order->shipping_metadata, 'selected_delivery_option', []);
        $serviceCode = trim((string) ($selected['service_code'] ?? config('services.shipping.carriers.dpd.service_code', '')));
        $service = trim((string) ($selected['service'] ?? config('services.shipping.carriers.dpd.service_name', 'DPD')));
        $shipments = $this->shipments($order);
        $booking = data_get($order->shipping_metadata, 'dpd_booking', []);

        $newBooking = $shipments === [] && empty($booking['shipment_id']);
        if ($newBooking) {
            if (in_array(data_get($order->shipping_metadata, 'dpd_booking_attempt.status'), ['pending', 'uncertain'], true)) {
                throw new RuntimeException('The previous DPD booking has an uncertain outcome. Check the DPD account before attempting another booking.');
            }
            try {
                if ($serviceCode === '') {
                    throw new RuntimeException('A DPD account network/service code is required before booking a shipment.');
                }
                $services = $this->availableServices([
                    'country' => $order->shipping_country, 'postcode' => $order->shipping_postcode,
                    'city' => $order->shipping_city, 'county' => $order->shipping_county,
                ], $parcels);
                $eligibleService = collect($services)->firstWhere('networkKey', '===', $serviceCode);
                if ($eligibleService === null) {
                    throw new RuntimeException('The selected DPD service is unavailable for this address and parcel plan. Obtain a new quote.');
                }
                // Quotes issued before Saturday was introduced always used the weekday tariff.
                $tariff = $selected['dpd_tariff_service'] ?? 'weekday';
                if (($selected['price_source'] ?? '') === 'approved_pricebook' && $this->parcelTariff($eligibleService) !== $tariff) {
                    throw new RuntimeException('The selected DPD service no longer matches the agreed '.$tariff.' parcel tariff. Contact DPD before booking.');
                }
                $payload = $this->bookingPayload($order, $parcels, $eligibleService);
            } catch (RuntimeException $exception) {
                throw new BookingNotCreated($exception->getMessage());
            }
            $this->saveMetadata($order, ['dpd_booking_attempt' => ['status' => 'pending', 'started_at' => now()->toIso8601String()]]);

            try {
                $response = $this->request('post', '/v1/customer/shipping/shipments/domestic', $payload);
            } catch (Throwable $exception) {
                $this->saveMetadata($order, ['dpd_booking_attempt' => ['status' => 'uncertain', 'started_at' => now()->toIso8601String()]]);
                throw new RuntimeException('DPD did not confirm whether the shipment was created. Check the DPD account before retrying.', 0, $exception);
            }
            if (! $response->successful()) {
                $certainRejection = $response->clientError() && ! in_array($response->status(), [408, 429], true);
                $this->saveMetadata($order, ['dpd_booking_attempt' => ['status' => $certainRejection ? 'rejected' : 'uncertain', 'http_status' => $response->status()]]);
                if ($certainRejection) {
                    throw new BookingNotCreated('DPD rejected the shipment. Check the address and account service settings before retrying.');
                }
                throw new RuntimeException('DPD did not confirm whether the shipment was created. Check the DPD account before retrying.');
            }
            $id = $response->json('data.shipmentId');
            $shipmentId = is_string($id) || is_int($id) ? trim((string) $id) : '';
            $trackingNumbers = [];
            $consignments = $response->json('data.consignments', []);
            foreach (is_array($consignments) ? $consignments : [] as $consignment) {
                $numbers = is_array($consignment) ? ($consignment['parcelNumber'] ?? []) : [];
                foreach (is_array($numbers) ? $numbers : [] as $number) {
                    if ((is_string($number) || is_int($number)) && trim((string) $number) !== '') {
                        $trackingNumbers[] = (string) $number;
                    }
                }
            }
            $booking = [
                'shipment_id' => $shipmentId,
                'parcel_references' => array_column($parcels, 'reference'),
                'tracking_numbers' => $trackingNumbers,
                'service_code' => $serviceCode,
                'service' => $service,
            ];
            $this->saveMetadata($order, ['dpd_booking' => $booking, 'dpd_booking_attempt' => ['status' => $shipmentId !== '' ? 'created' : 'uncertain']]);
        }

        $combinedTestLabel = DpdSandboxLabels::matchesBooking($order->shipping_metadata ?? [], $parcels);
        if ($shipments === []) {
            $shipmentId = $booking['shipment_id'] ?? '';
            $trackingNumbers = $booking['tracking_numbers'] ?? [];
            if (! $combinedTestLabel && (! $newBooking || $shipmentId === '' || count($trackingNumbers) !== count($parcels)
                || count(array_unique($trackingNumbers)) !== count($parcels))) {
                throw new RuntimeException('DPD returned incomplete booking details. Check the DPD account before creating any further shipment.');
            }
            foreach ($parcels as $index => $parcel) {
                $shipments[] = [
                    'provider' => 'dpd', 'carrier' => 'DPD', 'service' => $service, 'service_code' => $serviceCode,
                    'parcel_reference' => $parcel['reference'], 'tracking_number' => $trackingNumbers[$index],
                    'shipment_id' => $shipmentId, 'status' => 'pre_transit',
                ];
            }
            // Keep the test booking pending until its whole document has been verified.
            if (! $combinedTestLabel) {
                $this->saveShipments($order, $shipments);
            }
        }

        if (count($shipments) !== count($parcels)
            || array_diff(array_column($parcels, 'reference'), array_column($shipments, 'parcel_reference')) !== []) {
            throw new RuntimeException('Existing DPD booking details do not match these parcels. Check the DPD account before proceeding.');
        }

        if ($private) {
            $shipment = $shipments[0];

            return [
                'shipment_id' => $shipment['shipment_id'], 'tracking' => $shipment['tracking_number'],
                'label' => $this->labelDocument($shipment['shipment_id'], $shipment['tracking_number']),
            ];
        }
        if ($combinedTestLabel) {
            $number = $booking['tracking_numbers'][0];
            $html = $this->labelDocument($booking['shipment_id']);
            if (! DpdSandboxLabels::coversAllParcels($html, mb_substr((string) $order->order_number, 0, 25), $number, count($parcels))) {
                throw new RuntimeException('DPD’s test document does not match every parcel. The booking is saved. Retrieve the test labels again.');
            }
            $path = $this->storeLabel($order, $booking['shipment_id'], 'test-combined', $html);
            foreach ($shipments as $index => $shipment) {
                $shipments[$index]['label_path'] = $path;
                $shipments[$index]['label_disk'] = 'local';
                $shipments[$index]['dpd_test_label'] = true;
            }
            $this->saveShipments($order, $shipments);

            return $this->result($shipments, ['dpd_booking' => $booking]);
        }

        foreach ($shipments as $index => $shipment) {
            if (! empty($shipment['label_path']) && Storage::disk('local')->exists($shipment['label_path'])) {
                continue;
            }
            $html = $this->labelDocument($shipment['shipment_id'], $shipment['tracking_number']);
            $shipments[$index]['label_path'] = $this->storeLabel($order, $shipment['shipment_id'], $shipment['tracking_number'], $html);
            $shipments[$index]['label_disk'] = 'local';
            $this->saveShipments($order, $shipments);
        }

        return $this->result($shipments, ['dpd_booking' => $booking]);
    }

    private function labelDocument(string $shipmentId, ?string $number = null): string
    {
        $query = ['printerType' => 0];
        if ($number !== null) {
            $query['parcelNumbers'] = $number;
        }
        $response = $this->request('get', '/v1/customer/shipping/shipments/'.rawurlencode($shipmentId).'/labels', $query);
        $this->assertSuccessful($response, 'retrieve the label');
        // DPD's examples wrap printString in data, while its schema also permits it at the root.
        $labels = $response->json('data.printString', $response->json('printString'));
        if ($response->json('error') || ! is_array($labels) || count($labels) !== 1
            || ! is_string($labels[0] ?? null) || trim($labels[0]) === '') {
            throw new RuntimeException('DPD returned no usable label. The shipment is already booked. Retry label retrieval to download it.');
        }

        return $labels[0];
    }

    private function storeLabel(Order $order, string $shipmentId, string $key, string $html): string
    {
        $path = 'shipping-labels/dpd/'.$order->id.'/'.hash('sha256', $shipmentId.'/'.$key).'.html';
        if (! Storage::disk('local')->put($path, $html)) {
            throw new RuntimeException('The DPD label could not be saved. The shipment is already booked. Retry label retrieval.');
        }

        return $path;
    }

    public function track(Order $order): array
    {
        $shipments = $this->shipments($order);
        if ($shipments === []) {
            throw new RuntimeException('No DPD shipment is available to track.');
        }
        if (! empty($shipments[0]['dpd_test_label'])) {
            // The sandbox's shared number cannot track individual parcels.
            return $this->result($shipments);
        }
        $details = [];
        foreach (array_chunk(array_column($shipments, 'tracking_number'), 10) as $numbers) {
            $response = $this->request('post', '/v1/customer/parcel/tracking', ['parcelNumbers' => $numbers]);
            $this->assertSuccessful($response, 'retrieve tracking');
            foreach ($response->json('data.parcelDetails', []) as $detail) {
                $details[(string) ($detail['parcelNumber'] ?? '')] = $detail;
            }
        }
        foreach ($shipments as &$shipment) {
            $detail = $details[$shipment['tracking_number']] ?? null;
            if (! is_array($detail)) {
                continue;
            }
            $rawStatus = trim((string) ($detail['deliveryStatus'] ?? ''));
            $shipment['provider_status'] = $rawStatus;
            $shipment['status'] = $this->trackingStatus($rawStatus, (string) ($shipment['status'] ?? 'pre_transit'));
            $shipment['tracking_events'] = $detail['trackingEvents'] ?? [];
        }
        unset($shipment);

        return $this->result($shipments);
    }

    public function voidShipment(Order $order): array
    {
        throw new RuntimeException('DPD’s published customer API does not support shipment cancellation. Cancel this shipment through your DPD account or account representative.');
    }

    public function validateAddress(array $address): array
    {
        return ['valid' => false, 'messages' => ['DPD checks delivery details when validating a shipment; standalone address verification is unavailable.'], 'verified_address' => null];
    }

    /** The carrier returns eligible network codes, not delivery prices. */
    public function availableServices(array $toAddress, array $parcels): array
    {
        $this->validateParcels($parcels);
        $this->assertMainlandDestination((string) ($toAddress['country'] ?? 'GB'), (string) ($toAddress['postcode'] ?? ''));
        $address = function (array $values): array {
            $result = [
                'countryCode' => strtoupper(trim((string) ($values['country'] ?? 'GB'))),
                'town' => trim((string) ($values['city'] ?? '')),
                'postcode' => strtoupper(trim((string) ($values['postcode'] ?? ''))),
                'county' => trim((string) ($values['county'] ?? '')),
            ];
            if (in_array($result['countryCode'], ['UK', 'UNITED KINGDOM', 'GREAT BRITAIN'], true)) {
                $result['countryCode'] = 'GB';
            }
            if (! preg_match('/^[A-Z]{2}$/', $result['countryCode']) || $result['postcode'] === '' || mb_strlen($result['postcode']) > 8
                || mb_strlen($result['town']) > 35 || mb_strlen($result['county']) > 35) {
                throw new ShippingQuoteException('dpd_address_invalid', 'Valid origin and destination details are required to check DPD services. Please check the address or contact us for delivery assistance.', 'dpd');
            }

            return $result;
        };
        $response = $this->request('post', '/v1/customer/shipping/reference/outboundservices', [
            'deliveryDetails' => ['address' => $address($toAddress)],
            'collectionDetails' => ['address' => $address([
                'country' => config('services.shipping.from_country'), 'postcode' => config('services.shipping.from_postcode'),
                'city' => config('services.shipping.from_city'), 'county' => config('services.shipping.from_county'),
            ])],
            'shipmentType' => 0, 'numberOfParcels' => count($parcels),
            'totalWeight' => $this->declaredWeight($parcels),
        ]);
        $this->assertSuccessful($response, 'check service availability');
        $services = $response->json('data');
        if (! is_array($services) || ! array_is_list($services) || $response->json('error')) {
            throw new ShippingQuoteException('dpd_response_invalid', 'DPD returned an invalid service availability response. Please try again or contact us for a delivery quote.', 'dpd');
        }

        return array_values(array_filter($services, static fn ($service) => is_array($service)
            && is_string($service['networkKey'] ?? null) && trim($service['networkKey']) !== ''));
    }

    private function declaredWeight(array $parcels): float
    {
        return max(0.1, round(array_sum(array_column($parcels, 'weight')), 3));
    }

    private function bookingPayload(Order $order, array $parcels, array $eligibleService): array
    {
        $this->assertMainlandDestination((string) $order->shipping_country, (string) $order->shipping_postcode);
        $fromAddress = [
            'countryCode' => strtoupper((string) config('services.shipping.from_country', 'GB')),
            'organisation' => (string) config('services.shipping.from_company', config('services.shipping.from_name', '')),
            'street' => (string) config('services.shipping.from_address_line1'),
            'locality' => (string) config('services.shipping.from_address_line2'),
            'town' => (string) config('services.shipping.from_city'),
            'county' => (string) config('services.shipping.from_county'),
            'postcode' => (string) config('services.shipping.from_postcode'),
        ];
        $toAddress = [
            'countryCode' => 'GB', 'organisation' => (string) ($order->company_name ?: $order->customer_name),
            'street' => (string) ($order->shipping_address_line1 ?: $order->shipping_address),
            'locality' => (string) $order->shipping_address_line2, 'town' => (string) $order->shipping_city,
            'county' => (string) $order->shipping_county, 'postcode' => (string) $order->shipping_postcode,
        ];
        foreach ([$fromAddress, $toAddress] as $address) {
            foreach (['countryCode', 'street', 'town', 'postcode'] as $key) {
                if (trim($address[$key]) === '') {
                    throw new RuntimeException('Complete the sender and delivery address before booking DPD.');
                }
            }
            foreach ($address as $key => $value) {
                $maximum = $key === 'postcode' ? 8 : ($key === 'countryCode' ? 2 : 35);
                if (mb_strlen($value) > $maximum) {
                    throw new RuntimeException('DPD address fields must fit the carrier limits: 35 characters per address line and 8 for the postcode.');
                }
            }
        }

        return [
            'shipmentDate' => now()->format('Y-m-d\TH:i:s'),
            'generateCustomsData' => false,
            'outboundConsignment' => [
                'numberOfParcels' => count($parcels), 'totalWeight' => $this->declaredWeight($parcels),
                'networkCode' => $eligibleService['networkKey'], 'shippingRef1' => mb_substr((string) $order->order_number, 0, 25),
                'collectionDetails' => [
                    'address' => $fromAddress,
                    'contactDetails' => ['contactName' => mb_substr((string) config('services.shipping.from_name'), 0, 35), 'telephone' => self::formatPhone((string) config('services.shipping.from_phone'))],
                ],
                'deliveryDetails' => ['address' => $toAddress] + $this->deliveryContacts($order, $eligibleService),
            ],
        ];
    }

    private function deliveryContacts(Order $order, array $eligibleService): array
    {
        $rule = $eligibleService['notifyRequired'] ?? 'N';
        if (! in_array($rule, ['M', 'Y', 'N'], true)) {
            throw new RuntimeException('DPD returned an unrecognised notification rule for the selected service.');
        }

        $phone = self::formatPhone((string) $order->customer_phone);
        $contact = array_filter(['telephone' => $phone]);
        $notifications = [];
        if ($rule !== 'N') {
            $name = trim((string) $order->customer_name);
            $email = trim((string) $order->customer_email);
            if ($name !== '') {
                $contact['contactName'] = mb_substr($name, 0, 35);
            }
            if (mb_strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $notifications['email'] = $email;
            }
            if ($rule === 'M') {
                $ukMobile = preg_match('/^(?:0|\+44)(?:7[1-57-9]\d{8}|7624\d{6})$/D', $phone);
                $internationalNumber = ! str_starts_with($phone, '+44') && preg_match('/^\+[1-9]\d{5,13}$/D', $phone);
                if ($name === '' || ! isset($notifications['email']) || (! $ukMobile && ! $internationalNumber)) {
                    throw new RuntimeException('The selected DPD service requires a recipient name, a valid email of up to 100 characters and a mobile number for delivery notifications.');
                }
                $notifications['mobile'] = $phone;
            }
        }

        return array_filter(['contactDetails' => $contact, 'notificationDetails' => $notifications]);
    }

    public static function formatPhone(string $value): string
    {
        $number = preg_replace('/[\s().-]+/', '', preg_replace('/^(\+44|0044)\s*\(0\)/', '$1', trim($value)));
        $number = preg_replace('/^00/', '+', $number);

        return preg_match('/^(?:\+[1-9]\d{0,13}|\d{1,15})$/D', $number) ? $number : '';
    }

    private function validateParcels(array $parcels): void
    {
        if ($parcels === [] || count($parcels) > 99) {
            throw new ShippingQuoteException('dpd_parcel_count_invalid', 'DPD requires between 1 and 99 parcels per shipment.', 'dpd');
        }
        foreach ($parcels as $parcel) {
            if (($parcel['carrier'] ?? '') !== 'dpd' || ! app(CarrierRoutingPolicy::class)->accepts('dpd', $parcel)) {
                throw new ShippingQuoteException('dpd_parcel_limits_exceeded', 'This parcel is not eligible for DPD delivery. Please contact us for a delivery quote.', 'dpd');
            }
        }
    }

    private function assertMainlandDestination(string $country, string $postcode): void
    {
        if (! in_array(strtoupper(trim($country)), ['', 'GB', 'UK', 'UNITED KINGDOM', 'GREAT BRITAIN'], true)
            || preg_match('/^(BT|GY|JE|IM|HS|ZE)/i', trim($postcode))) {
            throw new ShippingQuoteException('dpd_destination_unsupported', 'This DPD destination needs additional delivery arrangements. Please contact your DPD account representative.', 'dpd');
        }
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        $key = trim((string) config('services.shipping.carriers.dpd.key'));
        $secret = trim((string) config('services.shipping.carriers.dpd.secret'));
        if ($key === '' || $secret === '') {
            throw new ShippingQuoteException('dpd_credentials_missing', 'The DPD delivery account is not configured. Please contact us for a delivery quote or choose click & collect.', 'dpd');
        }
        $url = $this->baseUrl().'/v1/customer/auth/access';
        try {
            $response = Http::withoutRedirecting()->acceptJson()->withBasicAuth($key, $secret)->connectTimeout(10)->timeout(30)
                ->get($url);
        } catch (Throwable) {
            throw new ShippingQuoteException('dpd_connection_failed', 'DPD authentication could not be reached. Please try again later.', 'dpd');
        }
        $this->assertSuccessful($response, 'authenticate the account');
        $token = $response->json('data.accessToken');
        if (! is_string($token) || $token === '') {
            throw new ShippingQuoteException('dpd_authentication_failed', 'DPD could not authorise the delivery account. Please contact us for delivery assistance.', 'dpd');
        }

        return $this->accessToken = $token;
    }

    public function authenticatedRequest(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())->withoutRedirecting()->acceptJson()->withToken($this->token())
            ->withHeaders(['client-id' => (string) config('services.shipping.carriers.dpd.key')])->connectTimeout(10)->timeout(30);
    }

    private function request(string $method, string $path, array $data = []): Response
    {
        $request = $this->authenticatedRequest();

        try {
            return $method === 'get' ? $request->get($path, $data) : $request->post($path, $data);
        } catch (Throwable) {
            throw new ShippingQuoteException('dpd_connection_failed', 'DPD could not be reached. Please try again later.', 'dpd');
        }
    }

    private function baseUrl(): string
    {
        $base = rtrim((string) config('services.shipping.carriers.dpd.base_url', 'https://developers.api.customers.dpd.co.uk'), '/');
        $parts = parse_url($base);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ShippingQuoteException('dpd_configuration_invalid', 'The DPD delivery connection is incorrectly configured. Please contact us for delivery assistance.', 'dpd');
        }

        return $base;
    }

    private function assertSuccessful(Response $response, string $operation): void
    {
        if (! $response->successful()) {
            $reason = match (true) {
                in_array($response->status(), [401, 403], true) => 'dpd_authentication_failed',
                $response->serverError(), $response->status() === 429 => 'dpd_service_unavailable',
                default => 'dpd_request_rejected',
            };
            $message = $reason === 'dpd_authentication_failed'
                ? 'DPD rejected the delivery account credentials. Please contact us for delivery assistance.'
                : 'DPD could not '.$operation.'. Please try again or contact us for delivery assistance.';
            throw new ShippingQuoteException($reason, $message, 'dpd');
        }
    }

    private function shipments(Order $order): array
    {
        return array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []), fn (array $shipment) => ($shipment['provider'] ?? '') === 'dpd'));
    }

    private function saveShipments(Order $order, array $shipments): void
    {
        $others = array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []), fn (array $shipment) => ($shipment['provider'] ?? '') !== 'dpd'));
        $this->saveMetadata($order, ['shipments' => array_merge($others, $shipments)]);
    }

    private function saveMetadata(Order $order, array $metadata): void
    {
        $order->forceFill(['shipping_metadata' => array_merge((array) $order->shipping_metadata, $metadata)]);
        if ($order->exists) {
            $order->save();
        }
    }

    private function result(array $shipments, array $metadata = []): array
    {
        $first = $shipments[0];
        $statuses = array_column($shipments, 'status');
        $status = count(array_unique($statuses)) === 1 ? $statuses[0]
            : (count(array_diff($statuses, ['pre_transit'])) > 0 ? 'in_transit' : 'pre_transit');

        return [
            'shipping_provider' => 'dpd', 'shipping_carrier' => 'DPD', 'shipping_service' => $first['service'],
            'tracking_number' => $first['tracking_number'], 'shipping_shipment_id' => $first['shipment_id'], 'shipping_status' => $status,
            'shipping_label_url' => null, 'shipping_tracking_url' => null,
            'shipping_metadata' => array_merge($metadata, ['shipments' => $shipments, 'label_path' => $first['label_path'] ?? null, 'label_disk' => 'local']),
        ];
    }

    private function trackingStatus(string $status, string $previous): string
    {
        return match (strtolower($status)) {
            'delivered' => 'delivered',
            'out for delivery', 'with delivery driver' => 'out_for_delivery',
            'in transit', 'at depot', 'collected', 'at hub' => 'in_transit',
            'data only', 'customer data received' => 'pre_transit',
            default => $previous,
        };
    }
}
