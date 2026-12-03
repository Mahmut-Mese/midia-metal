<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        throw new RuntimeException('Palletways booking is not configured. A verified account API quote and depot-approved consignment schema are required before a live booking can be created.');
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
        $shipments = array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []), fn ($shipment) => is_array($shipment)
            && strtolower((string) ($shipment['provider'] ?? $shipment['carrier'] ?? '')) === $this->provider()));
        if ($shipments === [] && $order->shipping_provider === $this->provider() && $order->tracking_number) {
            $shipments = [[
                'provider' => $this->provider(), 'carrier' => 'Palletways',
                'shipment_id' => $order->shipping_shipment_id, 'tracking_number' => $order->tracking_number,
                'status' => $order->shipping_status ?: 'unknown',
            ]];
        }
        if ($shipments === []) {
            throw new RuntimeException('No Palletways tracking IDs are stored for this order.');
        }

        foreach ($shipments as &$shipment) {
            $trackingId = (string) ($shipment['tracking_number'] ?? '');
            $events = $this->trackingEvents($this->getConsignment($trackingId));
            usort($events, fn ($a, $b) => strcmp(($a['Note_Date'] ?? '').' '.($a['Note_Time'] ?? ''), ($b['Note_Date'] ?? '').' '.($b['Note_Time'] ?? '')));
            $latest = $events === [] ? [] : $events[array_key_last($events)];
            $shipment['tracking_events'] = $events;
            $shipment['carrier_status_code'] = $latest['Status_Code'] ?? null;
            $shipment['tracking_detail'] = $latest['NoteText'] ?? null;
            // The public documentation lists Status_Code but provides no complete
            // mapping. Preserve status; never infer delivery from free text.
            $shipment['status'] ??= 'unknown';
        }
        unset($shipment);

        return [
            'shipping_provider' => $this->provider(), 'shipping_carrier' => 'Palletways',
            'shipping_status' => $order->shipping_status ?: 'unknown',
            'shipping_metadata' => [
                'shipments' => $shipments, 'last_checked_at' => now()->toIso8601String(),
                'tracking_detail' => $shipments[0]['tracking_detail'],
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
        $data = $this->request($path)->json();
        if (! is_array($data) || $data === []) {
            throw new RuntimeException('Palletways returned an invalid response.');
        }
        $code = data_get($data, 'Status.Code', data_get($data, 'Response.Status.Code'));
        if (($code !== null && strtoupper((string) $code) !== 'OK') || isset($data['Error']) || isset($data['error'])) {
            throw new RuntimeException('Palletways rejected the request. Check the account access and consignment details.');
        }

        return $data;
    }

    private function request(string $path, bool $json = true): Response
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
            $response = Http::withoutRedirecting()->connectTimeout(10)->timeout(30)->get($base.'/'.$path, [
                'apikey' => $apiKey,
                ...($json ? ['outputformat' => 'json'] : []),
            ]);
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
        if (isset($data['Status_Code']) || isset($data['NoteText'])) {
            $events[] = array_filter(array_intersect_key($data, array_flip(['Status_Code', 'NoteText', 'Note_Date', 'Note_Time', 'Pod_Date', 'Pod_Time'])), 'is_scalar');
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $events = array_merge($events, $this->trackingEvents($value));
            }
        }

        return $events;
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
