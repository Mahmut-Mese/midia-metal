<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Documented Palletways read operations. Account rating and booking remain gated
 * until the depot supplies its rating API and complete consignment schema.
 * https://api.palletways.com/documentation/en/index-en.html
 */
class PalletwaysGateway implements ShippingGateway
{
    public function provider(): string
    {
        return 'palletways';
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        $this->assertPallets($context['parcels'] ?? []);

        // availableServices provides service availability, never a monetary rate.
        // Do not substitute the old per-product freight price or invent a £0 rate.
        throw new RuntimeException('Palletways live prices are not configured. Your depot must provide its account pricing API before pallet delivery can be quoted online.');
    }

    public function createLabel(Order $order, array $context = []): array
    {
        $this->assertPallets($context['parcels'] ?? []);
        $shipments = $this->shipments($order);
        if ($shipments === []) {
            throw new BookingNotCreated('Palletways booking is not configured. A verified account API quote and depot-approved consignment schema are required before a live booking can be created.');
        }
        $expected = array_column($context['parcels'], 'reference');
        $actual = array_column($shipments, 'parcel_reference');
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new RuntimeException('Existing Palletways consignments do not match this pallet plan. Reconcile the booking before retrieving labels.');
        }

        return $this->retrieveLabels($order);
    }

    /** Recover documents for confirmed consignments without creating another booking. */
    public function retrieveLabels(Order $order): array
    {
        $shipments = $this->shipments($order);
        if ($shipments === []) {
            throw new RuntimeException('No confirmed Palletways consignments are stored for this order.');
        }
        // Validate the whole set before making any requests. Tracking IDs and
        // Pallet Connect IDs are distinct and must never be substituted.
        foreach ($shipments as $shipment) {
            $this->assertIdentifier((string) ($shipment['shipment_id'] ?? ''));
        }
        $labels = [];
        foreach ($shipments as $index => $shipment) {
            $path = (string) ($shipment['label_path'] ?? '');
            if (($shipment['label_disk'] ?? '') === 'local' && str_starts_with($path, 'shipping-labels/palletways/') && Storage::disk('local')->exists($path)) {
                $labels[$shipment['shipment_id']] = array_intersect_key($shipment, array_flip(['label_path', 'label_disk', 'label_review_required']));

                continue;
            }
            $labels[$shipment['shipment_id']] ??= $this->downloadLabelById((string) $shipment['shipment_id']);
            $shipments[$index] = array_merge($shipment, $labels[$shipment['shipment_id']]);
            $others = array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []),
                fn ($record) => is_array($record) && strtolower((string) ($record['provider'] ?? $record['carrier'] ?? '')) !== $this->provider()));
            $order->update(['shipping_metadata' => array_merge((array) $order->shipping_metadata, ['shipments' => array_merge($others, $shipments)])]);
        }

        return $this->result($order, $shipments);
    }

    /** Validate a depot-provided JSON manifest; never commit or book a collection. */
    public function validateManifest(array $manifest): array
    {
        if (empty($manifest['Manifest']) || ! is_array($manifest['Manifest'])) {
            throw new RuntimeException('A depot-provided Palletways Manifest object is required.');
        }
        $data = $this->decode($this->request('createconsignment', true, [
            'inputformat' => 'json', 'data' => json_encode($manifest, JSON_THROW_ON_ERROR), 'commit' => 'false',
        ]));
        $code = data_get($data, 'Status.Code', data_get($data, 'Response.Status.Code'));
        if (strtoupper((string) $code) !== 'OK') {
            throw new RuntimeException('Palletways did not confirm manifest validation. Check the response format with your depot.');
        }

        return ['validated' => true, 'committed' => false];
    }

    /** Service availability is intentionally returned as carrier data, not prices. */
    public function availableServices(array $toAddress, string $type = 'D'): array
    {
        if (! in_array($type, ['D', 'C', '3'], true)) {
            throw new RuntimeException('Invalid Palletways consignment type.');
        }
        $fromCountry = strtoupper((string) config('services.shipping.from_country', 'GB'));
        $toCountry = strtoupper((string) ($toAddress['country'] ?? 'GB'));
        $fromPostcode = trim((string) config('services.shipping.from_postcode', ''));
        $toPostcode = trim((string) ($toAddress['postcode'] ?? ''));
        if (! preg_match('/^[A-Z]{2}$/', $fromCountry) || ! preg_match('/^[A-Z]{2}$/', $toCountry) || $fromPostcode === '' || $toPostcode === '') {
            throw new RuntimeException('Origin and destination country codes and postcodes are required for Palletways services.');
        }

        return $this->json('availableServices/'.implode('/', array_map('rawurlencode', [$type, $fromCountry, $fromPostcode, $toCountry, $toPostcode])));
    }

    public function getConsignment(string $trackingId): array
    {
        $this->assertIdentifier($trackingId);

        return $this->json('getconsignment/'.rawurlencode($trackingId));
    }

    /**
     * Fetch an existing consignment label; this operation never creates a booking.
     * Palletways may return an error inside a PDF, so a fetched document must be
     * reviewed before printing. The file is never placed on the public disk.
     */
    public function downloadLabelById(string $palletConnectId): array
    {
        $this->assertIdentifier($palletConnectId);
        $response = $this->request('getLabelsById/'.rawurlencode($palletConnectId), false);
        $pdf = $response->body();
        if (! str_starts_with($pdf, '%PDF-')) {
            throw new RuntimeException('Palletways did not return a PDF label. Check the consignment in the carrier portal.');
        }
        $path = 'shipping-labels/palletways/'.Str::uuid().'.pdf';
        if (! Storage::disk('local')->put($path, $pdf)) {
            throw new RuntimeException('The Palletways label could not be saved. The existing carrier booking has not been changed.');
        }

        return ['label_path' => $path, 'label_disk' => 'local', 'label_review_required' => true];
    }

    public function track(Order $order): array
    {
        $shipments = $this->shipments($order);
        if ($shipments === [] && $order->shipping_provider === $this->provider() && $order->tracking_number) {
            $shipments = [[
                'provider' => $this->provider(), 'carrier' => 'Palletways', 'service' => $order->shipping_service ?: 'Pallet delivery',
                'shipment_id' => $order->shipping_shipment_id, 'tracking_number' => $order->tracking_number,
                'status' => $order->shipping_status ?: 'unknown',
            ]];
        }
        if ($shipments === []) {
            throw new RuntimeException('No Palletways tracking IDs are stored for this order.');
        }

        $responses = [];
        $map = (array) config('services.shipping.carriers.palletways.status_map', []);
        foreach ($shipments as &$shipment) {
            $trackingId = (string) ($shipment['tracking_number'] ?? '');
            $responses[$trackingId] ??= $this->getConsignment($trackingId);
            $events = $this->trackingEvents($responses[$trackingId]);
            usort($events, fn ($a, $b) => strcmp(($a['Note_Date'] ?? '').' '.($a['Note_Time'] ?? ''), ($b['Note_Date'] ?? '').' '.($b['Note_Time'] ?? '')));
            $latest = $events === [] ? [] : $events[array_key_last($events)];
            $shipment['tracking_events'] = $events;
            $shipment['carrier_status_code'] = $latest['Status_Code'] ?? null;
            $shipment['tracking_detail'] = $latest['NoteText'] ?? null;
            $shipment['status'] ??= 'unknown';
            $mapped = $map[(string) ($shipment['carrier_status_code'] ?? '')] ?? null;
            if (in_array($mapped, ['pre_transit', 'in_transit', 'out_for_delivery', 'delivered', 'failure', 'return_to_sender'], true)
                && ! in_array($shipment['status'], ['voided', 'delivered'], true)) {
                $shipment['status'] = $mapped;
            }
            $shipment['carrier'] ??= 'Palletways';
            $shipment['service'] ??= $order->shipping_service ?: 'Pallet delivery';
            $shipment['last_checked_at'] = now()->toIso8601String();
        }
        unset($shipment);

        return $this->result($order, $shipments);
    }

    private function result(Order $order, array $shipments): array
    {
        $statuses = array_map(fn ($shipment) => $shipment['status'] ?? $order->shipping_status ?: 'unknown', $shipments);
        $status = count($statuses) === count($shipments) && count(array_unique($statuses)) === 1 ? $statuses[0] : 'in_transit';
        if (array_intersect($statuses, ['unknown', 'failure', 'return_to_sender'])) {
            $status = 'failure';
        } elseif (in_array('pre_transit', $statuses, true)) {
            $status = 'pre_transit';
        }

        return [
            'shipping_provider' => $this->provider(), 'shipping_carrier' => 'Palletways',
            'shipping_status' => $status,
            'shipping_metadata' => [
                'shipments' => $shipments, 'last_checked_at' => now()->toIso8601String(),
                'tracking_detail' => $shipments[0]['tracking_detail'] ?? null,
            ],
        ];
    }

    public function voidShipment(Order $order): array
    {
        throw new RuntimeException('Contact your Palletways depot to cancel this consignment. The documented API does not support cancellation; its booking and status have not been changed.');
    }

    public function validateAddress(array $address): array
    {
        return ['valid' => false, 'messages' => ['Palletways address verification is not available through the documented API.'], 'verified_address' => null];
    }

    private function json(string $path): array
    {
        return $this->decode($this->request($path));
    }

    private function decode(Response $response): array
    {
        try {
            $data = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new RuntimeException('Palletways returned an invalid response.');
        }
        if (! is_array($data) || $data === []) {
            throw new RuntimeException('Palletways returned an invalid response.');
        }
        $code = data_get($data, 'Status.Code', data_get($data, 'Response.Status.Code'));
        if (($code !== null && strtoupper((string) $code) !== 'OK') || isset($data['Error']) || isset($data['error'])) {
            throw new RuntimeException('Palletways rejected the request. Check the account access and consignment details.');
        }

        return $data;
    }

    private function request(string $path, bool $json = true, ?array $form = null): Response
    {
        $apiKey = trim((string) config('services.shipping.carriers.palletways.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('The Palletways account API key is not configured.');
        }
        $base = rtrim((string) config('services.shipping.carriers.palletways.base_url', 'https://api.palletways.com'), '/');
        $url = parse_url($base);
        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['query']) || isset($url['fragment']) || isset($url['user']) || isset($url['pass'])) {
            throw new RuntimeException('Palletways requires a valid HTTPS API base URL.');
        }
        try {
            $params = [
                'apikey' => $apiKey,
                ...($json ? ['outputformat' => 'json'] : []),
            ];
            $client = Http::withoutRedirecting()->connectTimeout(10)->timeout(30);
            $response = $form === null ? $client->get($base.'/'.$path, $params)
                : $client->asForm()->post($base.'/'.$path, array_merge($form, $params));
        } catch (Throwable) {
            // The API key is a query parameter. Never propagate a request URL or
            // chained transport exception into application logs or user errors.
            throw new RuntimeException('Palletways could not be reached. Please try again later.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('Palletways rejected the request (HTTP '.$response->status().').');
        }

        return $response;
    }

    private function assertIdentifier(string $id): void
    {
        if (! preg_match('/^[0-9]+$/', $id)) {
            throw new RuntimeException('A valid Palletways tracking or Pallet Connect ID is required.');
        }
    }

    private function trackingEvents(array $data): array
    {
        $events = [];
        $normalized = [];
        $keys = ['statuscode' => 'Status_Code', 'notetext' => 'NoteText', 'notedate' => 'Note_Date', 'notetime' => 'Note_Time', 'poddate' => 'Pod_Date', 'podtime' => 'Pod_Time'];
        foreach ($data as $key => $value) {
            $canonical = $keys[str_replace('_', '', strtolower((string) $key))] ?? null;
            if ($canonical !== null && is_scalar($value)) {
                $normalized[$canonical] = (string) $value;
            }
        }
        if (isset($normalized['Status_Code']) || isset($normalized['NoteText'])) {
            $events[] = $normalized;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $events = array_merge($events, $this->trackingEvents($value));
            }
        }

        return $events;
    }

    private function shipments(Order $order): array
    {
        return array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []), fn ($shipment) => is_array($shipment)
            && strtolower((string) ($shipment['provider'] ?? $shipment['carrier'] ?? '')) === $this->provider()));
    }

    private function assertPallets(array $parcels): void
    {
        if ($parcels === []) {
            throw new RuntimeException('A packed pallet plan is required for Palletways.');
        }
        $limits = array_replace(['max_weight_kg' => 1200, 'max_length_cm' => 160, 'max_width_cm' => 120, 'max_height_cm' => 220], (array) config('services.shipping.carriers.palletways.limits', []));
        foreach ($parcels as $parcel) {
            if (($parcel['carrier'] ?? '') !== $this->provider() || ($parcel['distance_unit'] ?? 'cm') !== 'cm' || ($parcel['mass_unit'] ?? 'kg') !== 'kg') {
                throw new RuntimeException('Palletways requires its own pallet plan in centimetres and kilograms.');
            }
            $base = [(float) ($parcel['length'] ?? 0), (float) ($parcel['width'] ?? 0)];
            rsort($base, SORT_NUMERIC);
            $measurements = ['max_length_cm' => $base[0], 'max_width_cm' => $base[1], 'max_height_cm' => (float) ($parcel['height'] ?? 0), 'max_weight_kg' => (float) ($parcel['weight'] ?? 0)];
            foreach ($measurements as $key => $measurement) {
                if (! is_finite($measurement) || $measurement <= 0 || $measurement > (float) $limits[$key]) {
                    throw new RuntimeException('This item exceeds the Palletways standard pallet limits. Contact us for a depot delivery quote.');
                }
            }
        }
    }
}
