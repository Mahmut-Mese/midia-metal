<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Direct FedEx REST integration. The router supplies only divider-bar parcels. */
class FedExGateway implements ShippingGateway
{
    // CheckoutCalculator treats every displayed price as inclusive of this store's 20% VAT.
    private const CHECKOUT_VAT_RATE = 20.0;

    public function provider(): string
    {
        return 'fedex';
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        $parcels = $this->parcels($context);
        $shipper = $this->shipper();
        $recipientAddress = $this->address($toAddress);
        $this->assertDomesticAddress($shipper['address']);
        $this->assertDomesticAddress($recipientAddress);
        $response = $this->request('post', '/rate/v1/rates/quotes', [
            'accountNumber' => ['value' => $this->setting('account_number')],
            'rateRequestControlParameters' => ['returnTransitTimes' => true],
            'requestedShipment' => [
                'shipper' => ['address' => $shipper['address']],
                'recipient' => ['address' => $recipientAddress],
                'shipDateStamp' => now('Europe/London')->toDateString(),
                'pickupType' => $this->setting('pickup_type', 'USE_SCHEDULED_PICKUP'),
                'packagingType' => 'YOUR_PACKAGING',
                'rateRequestType' => ['ACCOUNT'],
                'preferredCurrency' => 'GBP',
                'requestedPackageLineItems' => $this->packageItems($parcels),
            ],
        ]);

        $options = [];
        foreach (data_get($response, 'output.rateReplyDetails', []) as $reply) {
            $service = (string) ($reply['serviceType'] ?? '');
            foreach ($reply['ratedShipmentDetails'] ?? [] as $rated) {
                // Never substitute a retail list price for the account rate.
                if (! str_contains((string) ($rated['rateType'] ?? ''), 'ACCOUNT')) {
                    continue;
                }
                // FedEx defines this as freight plus surcharges, excluding transportation taxes.
                // Customs-inclusive totals are not a substitute for the store's VAT calculation.
                $amount = $rated['totalNetFedExCharge'] ?? null;
                $currency = (string) ($rated['currency'] ?? data_get($rated, 'shipmentRateDetail.currency', ''));
                if ($service === '' || ! is_numeric($amount) || ! is_finite((float) $amount) || (float) $amount < 0 || $currency !== 'GBP') {
                    continue;
                }
                $options[] = [
                    'provider' => $this->provider(), 'carrier' => 'FedEx',
                    'service' => (string) ($reply['serviceName'] ?? $service), 'service_code' => $service,
                    'rate' => round((float) $amount * (1 + self::CHECKOUT_VAT_RATE / 100), 2), 'currency' => $currency,
                    'carrier_net_rate' => round((float) $amount, 2), 'vat_rate' => self::CHECKOUT_VAT_RATE,
                    'vat_amount' => round((float) $amount * self::CHECKOUT_VAT_RATE / 100, 2),
                    'tax_basis' => 'carrier_net_freight_and_surcharges_plus_store_vat',
                    'rate_id' => $service,
                    'rate_ids' => array_map(fn ($parcel) => ['rate_id' => $service, 'parcel_reference' => $parcel['reference']], $parcels),
                    'parcels' => $parcels, 'parcel_summary' => $context['parcel_summary'] ?? ['parcel_count' => count($parcels)],
                    'delivery_days' => null,
                    'estimated_delivery_date' => data_get($reply, 'operationalDetail.deliveryDate'),
                    'estimated_delivery_window_start' => null, 'estimated_delivery_window_end' => null,
                    'is_premium' => false,
                ];
                break;
            }
        }
        if ($options === []) {
            throw new ShippingQuoteException('fedex_rates_unavailable', 'FedEx returned no GBP account rates for these divider bars and this address. Please contact us for a delivery quote.', 'fedex');
        }

        usort($options, fn ($a, $b) => $a['rate'] <=> $b['rate']);

        return $options;
    }

    public function createLabel(Order $order, array $context = []): array
    {
        $parcels = $this->parcels($context);
        $selected = $context['selected_delivery_option'] ?? data_get($order->shipping_metadata, 'selected_delivery_option', []);
        $service = (string) ($selected['service_code'] ?? '');
        if ($service === '' || ! preg_match('/^[A-Z0-9_]+$/', $service)) {
            throw new RuntimeException('Select a quoted FedEx service before creating its shipping labels.');
        }
        $to = [
            'street1' => $order->shipping_address_line1 ?: $order->shipping_address,
            'street2' => $order->shipping_address_line2, 'city' => $order->shipping_city,
            'postcode' => $order->shipping_postcode, 'country' => $order->shipping_country,
        ];
        $shipper = $this->shipper();
        $recipientAddress = $this->address($to);
        $this->assertDomesticAddress($shipper['address']);
        $this->assertDomesticAddress($recipientAddress);
        $response = $this->request('post', '/ship/v1/shipments', [
            'accountNumber' => ['value' => $this->setting('account_number')],
            'labelResponseOptions' => 'LABEL',
            'requestedShipment' => [
                'shipDatestamp' => now('Europe/London')->toDateString(),
                'shipper' => $shipper,
                'recipients' => [[
                    'contact' => array_filter(['personName' => $order->customer_name, 'phoneNumber' => $order->customer_phone, 'emailAddress' => $order->customer_email]),
                    'address' => $recipientAddress,
                ]],
                'pickupType' => $this->setting('pickup_type', 'USE_SCHEDULED_PICKUP'),
                'serviceType' => $service, 'packagingType' => 'YOUR_PACKAGING',
                'shippingChargesPayment' => ['paymentType' => 'SENDER'],
                'labelSpecification' => ['imageType' => 'PDF', 'labelStockType' => 'PAPER_4X6'],
                'totalPackageCount' => count($parcels),
                'requestedPackageLineItems' => $this->packageItems($parcels, (string) $order->order_number),
            ],
        ]);

        $shipments = [];
        foreach (data_get($response, 'output.transactionShipments', []) as $transaction) {
            $master = (string) ($transaction['masterTrackingNumber'] ?? '');
            foreach ($transaction['pieceResponses'] ?? [] as $piece) {
                $tracking = (string) ($piece['trackingNumber'] ?? '');
                if ($tracking === '') {
                    throw new RuntimeException('FedEx accepted the booking but omitted tracking information. Reconcile the booking before retrying.');
                }
                $index = isset($piece['packageSequenceNumber']) ? (int) $piece['packageSequenceNumber'] - 1 : count($shipments);
                $path = null;
                foreach ($piece['packageDocuments'] ?? [] as $document) {
                    if (($document['contentType'] ?? '') !== 'LABEL') {
                        continue;
                    }
                    $pdf = base64_decode((string) ($document['encodedLabel'] ?? ''), true);
                    if ($pdf === false || ! str_starts_with($pdf, '%PDF-')) {
                        continue;
                    }
                    $path = 'shipping-labels/fedex/'.hash('sha256', $this->setting('account_number').'|'.$tracking).'.pdf';
                    if (! Storage::disk('local')->put($path, $pdf)) {
                        $path = null;
                    }
                    break;
                }
                // Preserve confirmed bookings even if a label is missing; never silently rebook them.
                $shipments[] = [
                    'provider' => 'fedex', 'carrier' => 'FedEx', 'service' => $selected['service'] ?? $service,
                    'service_code' => $service, 'shipment_id' => $master ?: $tracking,
                    'parcel_reference' => $parcels[$index]['reference'] ?? null,
                    'tracking_number' => $tracking, 'status' => 'pre_transit',
                    'tracking_url' => $this->trackingUrl($tracking),
                    'label_url' => null, 'label_path' => $path, 'label_disk' => 'local',
                    'label_error' => $path === null ? 'FedEx booking created; label unavailable. Retrieve the label from FedEx before retrying.' : null,
                ];
            }
        }
        if ($shipments === []) {
            throw new RuntimeException('FedEx did not return a completed shipment. Reconcile the account before retrying this booking.');
        }

        return $this->shipmentPayload($order, $shipments, [
            'parcels' => $parcels, 'label_generated_at' => now()->toIso8601String(),
            'label_path' => $shipments[0]['label_path'], 'label_disk' => 'local',
            'booking_warning' => count($shipments) !== count($parcels)
                ? 'FedEx returned a different number of packages. Reconcile this booking with FedEx before dispatch.' : null,
        ]);
    }

    public function track(Order $order): array
    {
        $shipments = $this->shipmentRecords($order);
        foreach (array_chunk(array_keys($shipments), 30) as $indices) {
            $response = $this->request('post', '/track/v1/trackingnumbers', [
                'includeDetailedScans' => true,
                'trackingInfo' => array_map(fn ($index) => ['trackingNumberInfo' => ['trackingNumber' => $shipments[$index]['tracking_number']]], $indices),
            ]);
            $results = [];
            foreach (data_get($response, 'output.completeTrackResults', []) as $complete) {
                foreach ($complete['trackResults'] ?? [] as $result) {
                    $tracking = (string) data_get($result, 'trackingNumberInfo.trackingNumber', $complete['trackingNumber'] ?? '');
                    if ($tracking !== '' && empty($result['error'])) {
                        $results[$tracking] = $result;
                    }
                }
            }
            foreach ($indices as $index) {
                $result = $results[$shipments[$index]['tracking_number']] ?? null;
                if (! is_array($result)) {
                    throw new RuntimeException('FedEx tracking information is unavailable for one or more packages.');
                }
                $code = (string) data_get($result, 'latestStatusDetail.derivedCode', data_get($result, 'latestStatusDetail.code', ''));
                $shipments[$index]['status'] = match ($code) {
                    'DL' => 'delivered', 'OD' => 'out_for_delivery', 'OC' => 'pre_transit',
                    'CA' => 'voided', 'DE', 'SE' => 'failure',
                    'PU', 'IT', 'AR', 'DP', 'AF', 'FD', 'CC', 'CD', 'CP', 'SF' => 'in_transit',
                    default => $shipments[$index]['status'] ?? 'unknown',
                };
                $shipments[$index]['tracking_detail'] = data_get($result, 'latestStatusDetail.statusByLocale', data_get($result, 'latestStatusDetail.description'));
            }
        }

        return $this->shipmentPayload($order, $shipments, ['last_checked_at' => now()->toIso8601String()]);
    }

    public function voidShipment(Order $order): array
    {
        $shipments = $this->shipmentRecords($order);
        $results = [];
        foreach (array_unique(array_map(fn ($shipment) => $shipment['shipment_id'] ?? $shipment['tracking_number'], $shipments)) as $tracking) {
            $response = $this->request('put', '/ship/v1/shipments/cancel', [
                'accountNumber' => ['value' => $this->setting('account_number')],
                'trackingNumber' => $tracking, 'deletionControl' => 'DELETE_ALL_PACKAGES',
            ]);
            if (data_get($response, 'output.cancelledShipment') !== true) {
                throw new RuntimeException('FedEx did not confirm cancellation. The shipment remains active until cancellation is confirmed.');
            }
            $results[] = ['shipment_id' => $tracking, 'status' => 'cancelled'];
        }
        foreach ($shipments as &$shipment) {
            $shipment['status'] = 'voided';
        }
        unset($shipment);

        return $this->shipmentPayload($order, $shipments, ['void_results' => $results, 'voided_at' => now()->toIso8601String()]);
    }

    public function validateAddress(array $address): array
    {
        // Address verification is a separate FedEx entitlement. Required-field validation is explicit.
        $valid = trim((string) ($address['street1'] ?? '')) !== ''
            && trim((string) ($address['city'] ?? '')) !== ''
            && trim((string) ($address['postcode'] ?? '')) !== '';

        return ['valid' => $valid, 'messages' => $valid ? ['Address will be validated when FedEx processes the shipment.'] : ['A street address, city and postcode are required.'], 'verified_address' => null];
    }

    private function request(string $method, string $path, array $payload): array
    {
        try {
            $response = Http::acceptJson()->withToken($this->token())->connectTimeout(10)->timeout(45)
                ->send(strtoupper($method), $this->baseUrl().$path, ['json' => $payload]);
        } catch (ConnectionException) {
            // Transport errors can contain credentials, request URLs or account details.
            throw new ShippingQuoteException('fedex_connection_failed', 'FedEx could not be reached. Please try again later or contact us for a delivery quote.', 'fedex');
        }
        // Never automatically retry bookings: a timeout does not prove that no booking was created.
        if (in_array($response->status(), [401, 403], true)) {
            throw new ShippingQuoteException('fedex_authentication_failed', 'FedEx could not authorise the delivery account. Please contact us for delivery assistance.', 'fedex');
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new ShippingQuoteException('fedex_service_unavailable', 'FedEx is temporarily unable to process the delivery request. Please try again later or contact us for a delivery quote.', 'fedex');
        }
        if (! $response->successful() || $response->json('errors')) {
            throw new ShippingQuoteException('fedex_request_rejected', 'FedEx rejected the delivery request for this basket and address. Please contact us for a delivery quote.', 'fedex');
        }
        if (! is_array($response->json())) {
            throw new ShippingQuoteException('fedex_invalid_response', 'FedEx returned an unreadable delivery response. Please try again later or contact us for a delivery quote.', 'fedex');
        }

        return $response->json();
    }

    private function token(): string
    {
        foreach (['client_id', 'client_secret', 'account_number'] as $key) {
            if ($this->setting($key) === '') {
                throw new ShippingQuoteException('fedex_credentials_missing', 'The FedEx delivery account is not configured. Please contact us for a delivery quote or choose click & collect.', 'fedex');
            }
        }
        $key = 'shipping:fedex:oauth:'.hash('sha256', $this->baseUrl().'|'.$this->setting('client_id').'|'.$this->setting('client_secret').'|'.$this->setting('account_number'));
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        try {
            $response = Http::asForm()->acceptJson()->connectTimeout(10)->timeout(20)->post($this->baseUrl().'/oauth/token', [
                'grant_type' => 'client_credentials', 'client_id' => $this->setting('client_id'), 'client_secret' => $this->setting('client_secret'),
            ]);
        } catch (ConnectionException) {
            throw new ShippingQuoteException('fedex_connection_failed', 'FedEx could not be reached. Please try again later or contact us for a delivery quote.', 'fedex');
        }
        if ($response->serverError() || $response->status() === 429) {
            throw new ShippingQuoteException('fedex_service_unavailable', 'FedEx is temporarily unable to authorise the delivery account. Please try again later or contact us for a delivery quote.', 'fedex');
        }
        $token = $response->json('access_token');
        $expiry = (int) $response->json('expires_in', 0);
        if (! $response->successful() || ! is_string($token) || $token === '' || $expiry <= 0) {
            throw new ShippingQuoteException('fedex_authentication_failed', 'FedEx could not authorise the delivery account. Please contact us for delivery assistance.', 'fedex');
        }
        Cache::put($key, $token, max(1, $expiry - 60));

        return $token;
    }

    private function baseUrl(): string
    {
        $url = rtrim($this->setting('base_url', 'https://apis-sandbox.fedex.com'), '/');
        if (! in_array($url, ['https://apis-sandbox.fedex.com', 'https://apis.fedex.com'], true)) {
            throw new ShippingQuoteException('fedex_configuration_invalid', 'The FedEx delivery connection is incorrectly configured. Please contact us for delivery assistance.', 'fedex');
        }

        return $url;
    }

    private function setting(string $key, string $default = ''): string
    {
        return trim((string) config('services.shipping.carriers.fedex.'.$key, $default));
    }

    private function parcels(array $context): array
    {
        $parcels = $context['parcels'] ?? [];
        if (! is_array($parcels) || $parcels === []) {
            throw new ShippingQuoteException('fedex_measurements_missing', 'FedEx requires the packaged divider-bar dimensions and weights. Please contact us for a delivery quote.', 'fedex');
        }
        // The synchronous Ship API returns labels for at most 40 packages. Do not quote an unbookable group.
        if (count($parcels) > 40) {
            throw new ShippingQuoteException('fedex_package_limit_exceeded', 'FedEx delivery supports at most 40 packages per shipment. Please reduce the basket quantity or contact us for a delivery quote.', 'fedex');
        }
        foreach ($parcels as $index => &$parcel) {
            if (isset($parcel['carrier']) && strtolower((string) $parcel['carrier']) !== 'fedex') {
                throw new ShippingQuoteException('fedex_parcel_assignment_invalid', 'A parcel in this basket cannot be sent with FedEx. Please contact us for delivery assistance.', 'fedex');
            }
            foreach (['length', 'width', 'height', 'weight'] as $field) {
                if (! is_numeric($parcel[$field] ?? null) || (float) $parcel[$field] <= 0 || ! is_finite((float) $parcel[$field])) {
                    throw new ShippingQuoteException('fedex_measurements_invalid', 'The packaged dimensions or weight of a divider bar are invalid for FedEx. Please contact us for a delivery quote.', 'fedex');
                }
            }
            // Check the measurements sent to FedEx, where dimensions are whole centimetres.
            // Rounding can push an otherwise eligible parcel beyond the length/girth limits.
            $ratedParcel = $parcel;
            foreach (['length', 'width', 'height'] as $field) {
                $ratedParcel[$field] = ceil((float) $parcel[$field]);
            }
            $ratedParcel['weight'] = ceil((float) $parcel['weight'] * 1000) / 1000;
            if (! app(CarrierRoutingPolicy::class)->accepts('fedex', $ratedParcel)) {
                throw new ShippingQuoteException('fedex_parcel_limits_exceeded', 'A divider bar exceeds the FedEx parcel limits after rounding its packaged measurements. Please contact us for a delivery quote.', 'fedex');
            }
            $parcel['reference'] ??= 'parcel_'.($index + 1);
        }
        unset($parcel);

        return array_values($parcels);
    }

    private function packageItems(array $parcels, string $reference = ''): array
    {
        return array_map(function ($parcel, $index) use ($reference) {
            $item = [
                'sequenceNumber' => $index + 1, 'groupPackageCount' => 1,
                'weight' => ['units' => 'KG', 'value' => ceil((float) $parcel['weight'] * 1000) / 1000],
                'dimensions' => ['units' => 'CM', 'length' => (int) ceil($parcel['length']), 'width' => (int) ceil($parcel['width']), 'height' => (int) ceil($parcel['height'])],
            ];
            if ($reference !== '') {
                $item['customerReferences'] = [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => substr($reference, 0, 40)]];
            }

            return $item;
        }, $parcels, array_keys($parcels));
    }

    private function address(array $address): array
    {
        $country = strtoupper(trim((string) ($address['country'] ?? 'GB')));
        $country = in_array($country, ['', 'UK', 'UNITED KINGDOM', 'GREAT BRITAIN'], true) ? 'GB' : $country;
        if (! preg_match('/^[A-Z]{2}$/', $country)) {
            throw new ShippingQuoteException('fedex_country_invalid', 'FedEx could not recognise the delivery country. Please check the address or contact us for a delivery quote.', 'fedex');
        }

        return [
            'streetLines' => array_values(array_filter([$address['street1'] ?? '', $address['street2'] ?? ''])),
            'city' => (string) ($address['city'] ?? ''), 'postalCode' => (string) ($address['postcode'] ?? ''), 'countryCode' => $country,
        ];
    }

    private function shipper(): array
    {
        return [
            'contact' => [
                'personName' => (string) config('services.shipping.from_name'), 'companyName' => (string) config('services.shipping.from_company'),
                'phoneNumber' => (string) config('services.shipping.from_phone'), 'emailAddress' => (string) config('services.shipping.from_email'),
            ],
            'address' => $this->address([
                'street1' => config('services.shipping.from_address_line1'), 'street2' => config('services.shipping.from_address_line2'),
                'city' => config('services.shipping.from_city'), 'postcode' => config('services.shipping.from_postcode'), 'country' => config('services.shipping.from_country', 'GB'),
            ]),
        ];
    }

    private function assertDomesticAddress(array $address): void
    {
        if (($address['countryCode'] ?? '') !== 'GB'
            || str_starts_with(strtoupper(trim((string) ($address['postalCode'] ?? ''))), 'BT')) {
            throw new ShippingQuoteException('fedex_destination_unsupported', 'FedEx checkout currently supports Great Britain domestic shipments only. Please contact us for a delivery quote to other destinations.', 'fedex');
        }
    }

    private function shipmentRecords(Order $order): array
    {
        $records = array_values(array_filter(data_get($order->shipping_metadata, 'shipments', []), fn ($shipment) => ($shipment['provider'] ?? '') === 'fedex' && ! empty($shipment['tracking_number'])));
        if ($records === [] && $order->shipping_provider === 'fedex' && $order->tracking_number) {
            $records = [['provider' => 'fedex', 'carrier' => 'FedEx', 'tracking_number' => $order->tracking_number, 'shipment_id' => $order->shipping_shipment_id ?: $order->tracking_number]];
        }
        if ($records === []) {
            throw new RuntimeException('No FedEx shipment is recorded for this order.');
        }

        return $records;
    }

    private function shipmentPayload(Order $order, array $shipments, array $metadata = []): array
    {
        $primary = $shipments[0];
        $statuses = array_unique(array_column($shipments, 'status'));
        $status = count($statuses) === 1 ? reset($statuses) : 'in_transit';
        foreach (['failure', 'unknown', 'pre_transit', 'out_for_delivery'] as $candidate) {
            if (count($statuses) > 1 && in_array($candidate, $statuses, true)) {
                $status = $candidate;
                break;
            }
        }

        return [
            'tracking_number' => $primary['tracking_number'], 'shipping_provider' => 'fedex', 'shipping_carrier' => 'FedEx',
            'shipping_service' => $primary['service'] ?? $order->shipping_service, 'shipping_status' => $status,
            'shipping_shipment_id' => $primary['shipment_id'] ?? $primary['tracking_number'],
            'shipping_label_url' => null, 'shipping_tracking_url' => $this->trackingUrl($primary['tracking_number']),
            'shipping_metadata' => array_merge($order->shipping_metadata ?? [], ['mode' => 'live', 'gateway' => 'fedex', 'shipments' => $shipments], $metadata),
        ];
    }

    private function trackingUrl(string $tracking): string
    {
        return 'https://www.fedex.com/fedextrack/?trknbr='.rawurlencode($tracking);
    }
}
