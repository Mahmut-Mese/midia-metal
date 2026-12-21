<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Tuffnells API and webhooks, sections 1–4. All operations use the live API. */
class TuffnellsGateway implements ShippingGateway
{
    public const TAX_BASIS = 'tuffnells_subtotal_pence';

    public const MAX_PARCELS = 50 * 99;

    public const MAX_WEIGHT_KG = 1000;

    private const URL = 'https://www.tuffnells.co.uk/api/v1';

    private const CONFIG = 'services.shipping.carriers.tuffnells.';

    private const PO_BOX = '/\bP\.?\s*O\.?\s*BOX\b/i';

    private const EXTERNAL_REF_LENGTH = 120;

    private const LABEL_REF_LENGTH = 60;

    // choose_day requires a date picker; these are the four date-free API options.
    private const COLLECTIONS = ['next_day', 'area_day', 'same_day', 'within_2h'];

    public function provider(): string
    {
        return 'tuffnells';
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        $parcels = $context['parcels'] ?? [];
        $collection = config(self::CONFIG.'collection_option', 'next_day');
        $residential = $toAddress['residential'] ?? true;
        if (preg_match(self::PO_BOX, ($toAddress['street1'] ?? '').' '.($toAddress['street2'] ?? ''))) {
            throw new ShippingQuoteException('tuffnells_address_invalid', 'Enter a street address for Tuffnells delivery. PO boxes cannot receive a parcel.', 'tuffnells');
        }
        if (! in_array($collection, self::COLLECTIONS, true)) {
            throw new ShippingQuoteException('tuffnells_configuration_invalid', 'Tuffnells collection is unavailable. Please contact us for a delivery quote.', 'tuffnells');
        }
        $response = $this->request('POST', '/quotes', [
            'collectionPostcode' => $this->postcode(config('services.shipping.from_postcode'), config('services.shipping.from_country')),
            'deliveryPostcode' => $this->postcode($toAddress['postcode'] ?? '', $toAddress['country'] ?? 'GB'),
            'items' => $this->consignmentItems($parcels),
            'collection' => ['option' => $collection],
            'residential' => $residential,
        ]);
        if (! $response->ok() || $response->json('error') !== null || ($response->json('currency') ?? 'GBP') !== 'GBP') {
            $reason = match ($response->status()) {
                401, 403 => 'tuffnells_authentication_failed',
                422 => $response->json('error.code') === 'postcode_not_found' ? 'tuffnells_postcode_not_found' : 'tuffnells_request_rejected',
                default => 'tuffnells_rates_unavailable',
            };
            throw new ShippingQuoteException($reason, $reason === 'tuffnells_postcode_not_found'
                ? 'Tuffnells could not find this postcode. Check your address or contact us for a quote.'
                : 'Tuffnells could not provide a price. Please contact us for a delivery quote.', 'tuffnells');
        }

        // Standard is returned under its item category. Priority needs an explicit customer time window.
        foreach ((array) $response->json('quotes') as $quote) {
            if (! is_array($quote) || ($quote['available'] ?? false) !== true
                || ! in_array($quote['service'] ?? null, ['standard', 'smalls', 'idw', 'lengths'], true)
                || ($quote['currency'] ?? 'GBP') !== 'GBP') {
                continue;
            }
            $net = $quote['subtotalPence'] ?? null;
            $vat = $quote['vatPence'] ?? null;
            $gross = $quote['totalPence'] ?? null;
            if (! is_int($net) || $net <= 0 || ! is_int($vat) || $vat < 0 || ! is_int($gross) || $net + $vat !== $gross) {
                continue;
            }
            // The store charges net freight. The booking price guard must use the carrier's gross total.
            $rate = $net / 100.0;
            $from = $this->date(data_get($quote, 'delivery.from'));
            $to = $this->date(data_get($quote, 'delivery.to'));

            return [[
                'provider' => 'tuffnells', 'carrier' => 'Tuffnells',
                'service' => 'Tuffnells Standard', 'service_code' => 'standard',
                'collection_option' => $collection, 'item_service' => $quote['service'],
                'residential' => $residential,
                'subtotal_pence' => $net, 'vat_pence' => $vat, 'total_pence' => $gross,
                'tax_basis' => self::TAX_BASIS, 'currency' => 'GBP', 'rate' => $rate,
                'carrier_net_rate' => $rate, 'vat_rate' => 0.0, 'vat_amount' => 0.0,
                'parcels' => $parcels, 'parcel_summary' => $context['parcel_summary'] ?? ['parcel_count' => count($parcels)],
                'estimated_delivery_date' => $to ?? $from,
                'estimated_delivery_window_start' => $from, 'estimated_delivery_window_end' => $to,
                'is_premium' => false,
            ]];
        }

        throw new ShippingQuoteException('tuffnells_rates_unavailable', 'No Tuffnells Standard price is available for this delivery. Please contact us for a quote.', 'tuffnells');
    }

    private function date(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T|$)/', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return substr($value, 0, 10);
        }

        return null;
    }

    /** One item per physical package, grouped into up to 50 rows of up to 99 identical items. */
    public function consignmentItems(array $parcels): array
    {
        if ($parcels === [] || count($parcels) > self::MAX_PARCELS) {
            throw new ShippingQuoteException('tuffnells_parcel_count', 'Please contact us for a Tuffnells delivery quote for this quantity.', 'tuffnells');
        }
        $groups = [];
        $grams = $volume = 0;
        $policy = app(CarrierRoutingPolicy::class);
        foreach ($parcels as $parcel) {
            if (($parcel['carrier'] ?? '') !== 'tuffnells' || ($parcel['mass_unit'] ?? 'kg') !== 'kg'
                || ($parcel['distance_unit'] ?? 'cm') !== 'cm' || ! is_numeric($parcel['weight'] ?? null)
                || ! is_numeric($parcel['length'] ?? null) || ! is_numeric($parcel['width'] ?? null)
                || ! is_numeric($parcel['height'] ?? null) || ! $policy->accepts('tuffnells', $parcel)) {
                throw new ShippingQuoteException('tuffnells_measurements_invalid', 'A parcel cannot be sent with Tuffnells. Please contact us for a delivery quote.', 'tuffnells');
            }
            $dimensions = array_map(fn ($field) => (int) ceil((float) $parcel[$field]), ['length', 'width', 'height']);
            rsort($dimensions);
            [$lengthCm, $widthCm, $heightCm] = $dimensions;
            $mass = max(1, (int) ceil(round((float) $parcel['weight'] * 1000, 6)));
            $weightKg = $mass / 1000;
            $grams += $mass;
            $volume += $lengthCm * $widthCm * $heightCm;
            $key = implode('-', [...$dimensions, $mass]);
            $groups[$key] ??= compact('lengthCm', 'widthCm', 'heightCm', 'weightKg') + ['quantity' => 0];
            $groups[$key]['quantity']++;
        }
        $lines = [];
        foreach ($groups as $group) {
            for ($n = $group['quantity']; $n > 0; $n -= 99) {
                $lines[] = ['quantity' => min(99, $n)] + $group;
            }
        }
        if ($grams > self::MAX_WEIGHT_KG * 1000 || $volume > 15000000 || count($lines) > 50) {
            throw new ShippingQuoteException('tuffnells_consignment_limit', 'The packed order exceeds the Tuffnells consignment limits. Please contact us for a quote.', 'tuffnells');
        }

        return $lines;
    }

    private function postcode(?string $postcode, ?string $country): string
    {
        $code = strtoupper(preg_replace('/\s+/', '', (string) $postcode));
        if (! in_array(strtoupper(trim((string) $country)), ['UK', 'UNITED KINGDOM', 'GB'], true)
            || ! preg_match('/^(?:[A-Z]{1,2}\d[\dA-Z]?|GIR)\d[A-Z]{2}$/D', $code)) {
            throw new ShippingQuoteException('tuffnells_postcode_invalid', 'A valid UK postcode is required for Tuffnells delivery.', 'tuffnells');
        }

        return substr($code, 0, -3).' '.substr($code, -3);
    }

    public static function checkoutRules(): array
    {
        return [
            'shipping_address_line1' => 'required|string|max:255',
            'shipping_city' => 'required|string|max:255',
            'customer_phone' => 'required|string|max:255',
        ];
    }

    public static function canBook(Order $order): bool
    {
        $paid = $order->payment_status === 'paid'
            || ($order->payment_status === 'partially_refunded'
                && (float) $order->refunded_amount > 0 && (float) $order->refunded_amount < (float) $order->total);

        return $paid && in_array($order->status, ['pending', 'processing'], true) && ! $order->isClickAndCollect();
    }

    public static function validTrackingNumber(string $tracking): bool
    {
        return preg_match('/^TN[A-Z0-9]{1,48}$/D', $tracking) === 1;
    }

    /** A short label reference is only a fallback for older or manually entered bookings. */
    public static function orderReference(array $consignment): ?string
    {
        $external = $consignment['externalRef'] ?? null;
        $hasExternal = $external !== null && $external !== '';
        $value = $hasExternal ? $external : ($consignment['reference'] ?? null);
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || blank($value)
            || mb_strlen($value) > ($hasExternal ? self::EXTERNAL_REF_LENGTH : self::LABEL_REF_LENGTH)) {
            throw new RuntimeException('Invalid Tuffnells order reference.');
        }

        return $value;
    }

    public static function validCheckoutUrl(string $url): bool
    {
        return str_starts_with($url, 'https://checkout.stripe.com/')
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    public function createLabel(Order $order, array $context = []): array
    {
        if ($order->exists) {
            $order->refresh();
        }
        $parcels = $context['parcels'] ?? [];
        $booking = $order->shipping_metadata['tuffnells_booking'] ?? null;
        if ($booking === null) {
            if ($this->records($order) !== []) {
                throw new RuntimeException('Existing Tuffnells shipment found. Check the booking before continuing.');
            }
            try {
                $payload = $this->bookingRequest($order, $parcels, $context['selected_delivery_option'] ?? []);
                $this->key();
            } catch (ShippingQuoteException $exception) {
                throw new BookingNotCreated($exception->getMessage());
            }
            // Never retry this POST. DirectCarrierGateway keeps an ambiguous attempt pending.
            $response = $this->request('POST', '/consignments', $payload);
            $booking = $this->bookingResponse($response, $payload);
            // Save the carrier result before fetching any labels. A failed label must not create a second consignment.
            if ($order->exists) {
                $order->refresh();
            }
            $metadata = (array) $order->shipping_metadata;
            $metadata['tuffnells_booking'] = $booking;
            $order->shipping_metadata = $metadata;
            if ($order->exists && ! $order->save()) {
                throw new RuntimeException('Check the Tuffnells account before continuing. The booking could not be saved.');
            }
        }
        if (($booking['state'] ?? null) === 'awaiting_payment') {
            return ['shipping_metadata' => ['shipments' => []]];
        }

        return $this->retrieveLabels($order, $context);
    }

    /** GET-only, also used to complete an existing card payment. */
    public function retrieveLabels(Order $order, array $context): array
    {
        $records = $this->confirmedRecords($order, $context['parcels'] ?? []);
        $saved = $this->records($order);
        $tracking = $records[0]['tracking_number'];
        // The API supplies one multi-page PDF, even for several items. Offer the download once.
        $path = 'shipping-labels/tuffnells/'.hash('sha256', $order->order_number.'|'.$tracking).'.pdf';
        try {
            $disk = Storage::disk('local');
            if (($saved[0]['label_path'] ?? '') !== $path || ! $disk->exists($path)) {
                $pdf = $this->request('GET', '/consignments/'.$tracking.'/label', [], true);
                if (! $pdf->ok() || ! str_starts_with($pdf->body(), '%PDF-') || ! $disk->put($path, $pdf->body())) {
                    throw new RuntimeException;
                }
            }
            $records[0]['label_path'] = $path;
        } catch (Throwable) {
            $records[0]['label_error'] = 'Tuffnells booked this consignment. Retrieve the labels again without rebooking.';
        }

        return $this->result($records);
    }

    private function bookingRequest(Order $order, array $parcels, array $option): array
    {
        if (! config(self::CONFIG.'booking_enabled', false) || ! self::canBook($order)) {
            throw new BookingNotCreated('Enable Tuffnells booking and confirm this is a paid, active delivery order.');
        }
        if (blank($order->order_number) || mb_strlen($order->order_number) > self::EXTERNAL_REF_LENGTH) {
            throw new BookingNotCreated('Tuffnells requires a unique order number of up to 120 characters.');
        }
        if (($option['service_code'] ?? null) !== 'standard' || ($option['tax_basis'] ?? null) !== self::TAX_BASIS
            || ($option['residential'] ?? true) !== blank($order->company_name)
            || ! is_int($option['total_pence'] ?? null) || $option['total_pence'] <= 0
            || ! in_array($option['collection_option'] ?? null, self::COLLECTIONS, true)) {
            throw new BookingNotCreated('Obtain a valid Tuffnells Standard quote before booking.');
        }
        $collection = [
            'name' => config('services.shipping.from_name'), 'company' => config('services.shipping.from_company'),
            'phone' => config('services.shipping.from_phone'),
            'address' => [
                'line1' => implode(', ', array_filter([config('services.shipping.from_address_line1'), config('services.shipping.from_address_line2')])),
                'city' => config('services.shipping.from_city'),
                'postcode' => $this->postcode(config('services.shipping.from_postcode'), config('services.shipping.from_country')),
            ],
        ];
        $delivery = [
            'name' => $order->customer_name, 'phone' => $order->customer_phone, 'email' => $order->customer_email,
            'address' => [
                'line1' => implode(', ', array_filter([$order->shipping_address_line1 ?: $order->shipping_address, $order->shipping_address_line2])),
                'city' => $order->shipping_city,
                'postcode' => $this->postcode($order->shipping_postcode, $order->shipping_country),
            ],
        ];
        if (filled($order->company_name)) {
            $delivery['company'] = trim($order->company_name);
        }
        foreach ([$collection, $delivery] as $party) {
            if (blank($party['name']) || blank($party['phone']) || blank($party['address']['line1'])
                || blank($party['address']['city'])
                || preg_match(self::PO_BOX, $party['address']['line1'])) {
                throw new BookingNotCreated('Check the order reference, contact names, phone numbers and street addresses before booking with Tuffnells.');
            }
        }

        return [
            'service' => 'standard', 'collectionOption' => $option['collection_option'],
            'externalRef' => $order->order_number,
            'reference' => mb_substr($order->order_number, 0, self::LABEL_REF_LENGTH),
            'collection' => $collection, 'delivery' => $delivery,
            'items' => $this->consignmentItems($parcels), 'notifyRecipient' => true, 'residential' => blank($order->company_name),
            'expectedTotalPence' => $option['total_pence'],
        ];
    }

    private function bookingResponse(Response $response, array $payload): array
    {
        // The shop always stores its full order number, including while card payment is pending.
        $reference = $payload['externalRef'];
        $code = $response->json('error.code');
        if (in_array($response->status(), [201, 402], true)
            && (($response->json('externalRef') ?? $reference) !== $reference
                || ($response->json('consignment.externalRef') ?? $reference) !== $reference)) {
            throw new RuntimeException('The Tuffnells order number does not match. Check the carrier account before continuing.');
        }
        if ($response->status() === 402 && $code === 'payment_required') {
            $url = $response->json('checkoutUrl');
            if (! is_string($url) || ! self::validCheckoutUrl($url)) {
                throw new RuntimeException('The Tuffnells payment link could not be verified. Check the carrier account before retrying.');
            }

            return ['state' => 'awaiting_payment', 'reference' => $reference, 'checkout_url' => Crypt::encryptString($url)];
        }
        if ($response->status() === 409 && $code === 'price_changed') {
            $total = $response->json('quote.totalPence') ?? $response->json('error.quote.totalPence');
            throw new TuffnellsPriceChanged(is_int($total) && $total > 0 ? $total : null);
        }
        if (in_array($response->status(), [400, 401, 403, 422, 429], true)) {
            throw new BookingNotCreated('Tuffnells rejected the booking. Check the account, service and address before retrying.');
        }
        $tracking = $response->json('trackingNumber');
        if ($response->status() !== 201 || $response->json('error') !== null || $response->json('status') !== 'booked'
            || ! is_string($tracking) || ! self::validTrackingNumber($tracking)
            || ($response->json('consignment.id') ?? $tracking) !== $tracking
            || ($response->json('consignment.externalRef') === null && $response->json('externalRef') === null
                && ($response->json('consignment.reference') ?? $payload['reference']) !== $payload['reference'])
            || $response->json('totalPence') !== $payload['expectedTotalPence']) {
            throw new RuntimeException('Tuffnells booking could not be verified. Check the carrier account before retrying.');
        }

        return [
            'state' => 'booked', 'reference' => $reference, 'tracking_number' => $tracking,
            'tracking_url' => $this->trackingUrl($response->json('consignment.trackingUrl'), $tracking),
        ];
    }

    public function confirmedRecords(Order $order, array $parcels): array
    {
        $booking = $order->shipping_metadata['tuffnells_booking'] ?? [];
        if (($booking['reference'] ?? null) !== $order->order_number) {
            throw new RuntimeException('Check the Tuffnells booking reference before retrieving labels.');
        }
        $tracking = $booking['tracking_number'] ?? '';
        if (($booking['state'] ?? null) !== 'booked' || ! self::validTrackingNumber($tracking) || ! $parcels) {
            throw new RuntimeException('A confirmed Tuffnells booking is required before retrieving labels.');
        }

        $saved = $this->records($order);
        if ($saved && count($saved) !== count($parcels)) {
            throw new RuntimeException('The saved Tuffnells package count differs from this order.');
        }
        $records = [];
        foreach (array_values($parcels) as $i => $parcel) {
            if (($parcel['carrier'] ?? null) !== 'tuffnells' || empty($parcel['reference'])) {
                throw new RuntimeException('Check the Tuffnells parcel plan before retrieving labels.');
            }
            $prior = $saved[$i] ?? [];
            if ($prior && (($prior['tracking_number'] ?? null) !== $tracking
                || ($prior['parcel_reference'] ?? '') !== $parcel['reference'] || ($prior['status'] ?? '') === 'voided')) {
                throw new RuntimeException('The Tuffnells shipment is cancelled or differs from the saved parcel plan.');
            }
            $records[] = [
                'provider' => 'tuffnells', 'carrier' => 'Tuffnells', 'service' => 'Tuffnells Standard', 'service_code' => 'standard',
                'shipment_id' => $tracking, 'tracking_number' => $tracking, 'parcel_reference' => $parcel['reference'],
                'tracking_url' => $this->trackingUrl($booking['tracking_url'] ?? null, $tracking),
                'status' => $prior['status'] ?? 'pre_transit', 'label_path' => null, 'label_disk' => 'local',
            ];
        }

        return $records;
    }

    /**
     * Tuffnells cannot search by externalRef or prevent duplicate submissions.
     * Only an explicit staff action scans the list. Never treat a missed match
     * as evidence that a timed-out POST can be repeated.
     */
    public function findTrackingNumber(string $orderNumber): string
    {
        $incomplete = 'Could not complete the Tuffnells search. Check your account and link the tracking number manually. Do not book again.';
        $deadline = microtime(true) + 12;
        $cursor = null;
        $seen = [];
        $match = null;
        for ($page = 0; $page < 10; $page++) {
            $remaining = (int) ceil($deadline - microtime(true));
            if ($remaining < 1) {
                throw new RuntimeException($incomplete);
            }
            $query = http_build_query(['limit' => 50, 'cursor' => $cursor], '', '&', PHP_QUERY_RFC3986);
            $response = $this->request('GET', '/consignments?'.$query, timeout: $remaining);
            $data = $response->json();
            $rows = $data['consignments'] ?? $data['items'] ?? $data['data'] ?? null;
            if (! $response->ok() || isset($data['error']) || ! is_array($rows) || ! array_is_list($rows)) {
                throw new RuntimeException($incomplete);
            }
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new RuntimeException($incomplete);
                }
                // Printed references can be abbreviated or reused by a manual booking.
                if (($row['externalRef'] ?? null) !== $orderNumber) {
                    continue;
                }
                $number = $row['trackingNumber'] ?? $row['id'] ?? null;
                if (! is_string($number) || ! self::validTrackingNumber($number) || ($row['id'] ?? $number) !== $number) {
                    throw new RuntimeException($incomplete);
                }
                if ($match !== null && $match !== $number) {
                    throw new RuntimeException('Several Tuffnells consignments have this order number. Check them in your account and link the correct tracking number manually. Do not book again.');
                }
                $match = $number;
            }

            $cursor = $data['nextCursor'] ?? null;
            if ($cursor === null || $cursor === '') {
                if (($data['hasMore'] ?? false) || (count($rows) >= 50 && ! array_key_exists('nextCursor', $data))) {
                    throw new RuntimeException($incomplete);
                }
                if ($match === null) {
                    throw new RuntimeException('No matching Tuffnells consignment found yet. Unpaid card checkouts do not appear here. Check your account before taking any further action.');
                }

                return $match;
            }
            if (! is_string($cursor) || strlen($cursor) > 2048 || isset($seen[$cursor])) {
                throw new RuntimeException($incomplete);
            }
            $seen[$cursor] = true;
        }

        throw new RuntimeException($incomplete);
    }

    /** Read a single consignment by carrier-issued tracking number and verify the response identity. */
    public function lookup(string $trackingNumber): array
    {
        if (! self::validTrackingNumber($trackingNumber)) {
            throw new RuntimeException('Check the Tuffnells tracking number.');
        }
        $response = $this->request('GET', '/consignments/'.$trackingNumber);
        $data = $response->json('consignment') ?? $response->json();
        if (! $response->ok() || $response->json('error') !== null || ! is_array($data)
            || ($data['id'] ?? $data['trackingNumber'] ?? null) !== $trackingNumber
            || ($data['trackingNumber'] ?? $trackingNumber) !== $trackingNumber
            || ! is_string($data['status'] ?? null)) {
            throw new RuntimeException('Could not confirm this Tuffnells consignment. Check its tracking number and account.');
        }

        return ['id' => $trackingNumber] + $data;
    }

    public static function mapStatus(string $status): ?string
    {
        return match ($status) {
            'booked' => 'pre_transit',
            'collected', 'at_depot', 'in_transit' => 'in_transit',
            'out_for_delivery' => 'out_for_delivery',
            'delivered' => 'delivered',
            'reschedule', 'rescheduled' => 'on_hold',
            'failed_attempt', 'exception', 'lost', 'damaged', 'returned' => 'failure',
            'cancelled' => 'voided',
            default => null,
        };
    }

    public function track(Order $order): array
    {
        $records = $this->records($order);
        $tracking = $this->consignmentId($records);
        $result = $this->lookup($tracking);
        $reference = self::orderReference($result);
        if ($reference !== null && $reference !== $order->order_number) {
            throw new RuntimeException('The Tuffnells tracking reference does not match this order.');
        }
        $status = self::mapStatus($result['status']);
        foreach ($records as &$record) {
            if (in_array($record['status'] ?? null, ['voided', 'delivered'], true)) {
                continue;
            }
            if ($status !== null) {
                $record['status'] = $status;
                $record['tracking_detail'] = $result['status'];
            }
            $record['tracking_url'] = $this->trackingUrl($result['trackingUrl'] ?? $record['tracking_url'] ?? null, $tracking);
        }
        unset($record);

        return $this->result($records);
    }

    public function voidShipment(Order $order): array
    {
        $records = $this->records($order);
        $tracking = $this->consignmentId($records);
        if (array_unique(array_column($records, 'status')) === ['voided']) {
            return $this->result($records);
        }
        if (! config(self::CONFIG.'booking_enabled', false)) {
            throw new RuntimeException('Tuffnells booking and cancellation are disabled.');
        }
        $response = $this->request('POST', '/consignments/'.$tracking.'/cancel');
        if ($response->status() === 409 && $response->json('error.code') === 'not_cancellable') {
            throw new RuntimeException('Tuffnells can no longer cancel this collection online. Contact Tuffnells support.');
        }
        if (! $response->ok() || $response->json('error') !== null || $response->json('ok') !== true || $response->json('status') !== 'cancelled') {
            throw new RuntimeException('Tuffnells cancellation is unconfirmed. Check the carrier account before retrying.');
        }
        foreach ($records as &$record) {
            $record['status'] = 'voided';
        }
        unset($record);

        return $this->result($records);
    }

    public function validateAddress(array $address): array
    {
        $valid = filled($address['street1'] ?? null) && filled($address['city'] ?? null) && filled($address['postcode'] ?? null);

        return ['valid' => $valid, 'messages' => [$valid ? 'Tuffnells checks the postcode at quotation.' : 'A street address, city and postcode are required.'], 'verified_address' => null];
    }

    private function records(Order $order): array
    {
        return array_values(array_filter($order->shipping_metadata['shipments'] ?? [],
            static fn ($record) => ($record['provider'] ?? null) === 'tuffnells'));
    }

    private function consignmentId(array $records): string
    {
        $tracking = $records[0]['tracking_number'] ?? '';
        if (! self::validTrackingNumber($tracking)) {
            throw new RuntimeException('No confirmed Tuffnells shipment was found.');
        }
        foreach ($records as $record) {
            if (($record['tracking_number'] ?? null) !== $tracking || ($record['shipment_id'] ?? $tracking) !== $tracking) {
                throw new RuntimeException('Check the Tuffnells tracking numbers before continuing.');
            }
        }

        return $tracking;
    }

    private function trackingUrl(mixed $url, string $tracking): string
    {
        $base = 'https://www.tuffnells.co.uk/track/'.$tracking;

        return is_string($url) && str_starts_with($url, $base.'?') && filter_var($url, FILTER_VALIDATE_URL) ? $url : $base;
    }

    private function result(array $records): array
    {
        $primary = $records[0];

        return [
            'shipping_provider' => 'tuffnells', 'shipping_carrier' => 'Tuffnells',
            'shipping_service' => 'Tuffnells Standard', 'shipping_status' => $primary['status'],
            'shipping_shipment_id' => $primary['shipment_id'] ?? $primary['tracking_number'],
            'tracking_number' => $primary['tracking_number'], 'shipping_tracking_url' => $primary['tracking_url'] ?? null,
            'shipping_label_url' => null, 'shipping_metadata' => ['shipments' => $records],
        ];
    }

    private function key(): string
    {
        if (! config(self::CONFIG.'enabled', false)) {
            throw new ShippingQuoteException('tuffnells_disabled', 'Tuffnells delivery is not enabled. Please contact us for a quote.', 'tuffnells');
        }
        if (rtrim((string) config(self::CONFIG.'base_url', self::URL), '/') !== self::URL) {
            throw new ShippingQuoteException('tuffnells_configuration_invalid', 'The Tuffnells connection needs review. Please contact us for a quote.', 'tuffnells');
        }
        $key = trim((string) config(self::CONFIG.'api_key'));
        if ($key === '' || preg_match('/\s/', $key)) {
            throw new ShippingQuoteException('tuffnells_credentials_missing', 'Tuffnells delivery is not configured. Please contact us for a quote.', 'tuffnells');
        }

        return $key;
    }

    private function request(string $method, string $path, array $payload = [], bool $pdf = false, int $timeout = 20): Response
    {
        $key = $this->key();
        try {
            // The carrier has no sandbox. Never follow redirects or automatically retry a booking.
            return Http::withoutRedirecting()->withToken($key)->connectTimeout(min(5, $timeout))->timeout($timeout)
                ->contentType('application/json')->accept($pdf ? 'application/pdf' : 'application/json')
                ->send($method, self::URL.$path, $payload ? ['json' => $payload] : []);
        } catch (Throwable) {
            // Provider errors can contain secrets, addresses or checkout URLs.
            throw new ShippingQuoteException('tuffnells_connection_failed', 'Tuffnells could not be reached. Check your account and avoid making a second booking.', 'tuffnells');
        }
    }
}
