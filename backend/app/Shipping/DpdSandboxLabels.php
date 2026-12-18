<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Support\Facades\Storage;

/** The DPD sandbox can repeat a test parcel number and return one HTML document for the entire shipment. */
final class DpdSandboxLabels
{
    public static function canRetrieve(array $metadata): bool
    {
        $quote = $metadata['selected_delivery_option'] ?? [];

        return ($metadata['booking_attempts']['dpd'] ?? null) === 'pending'
            && empty($metadata['shipments'])
            && array_keys($quote['carrier_options'] ?? []) === ['dpd']
            && self::matchesBooking($metadata, $quote['parcels'] ?? []);
    }

    public static function matchesBooking(array $metadata, array $parcels): bool
    {
        $count = count($parcels);
        if ($count < 2 || $count > 99 || ! app()->environment('qa', 'local', 'testing')
            || rtrim((string) config('services.shipping.carriers.dpd.base_url'), '/') !== 'https://developers.api.customers.dpd.co.uk'
            || ($metadata['dpd_booking_attempt']['status'] ?? null) !== 'created') {
            return false;
        }

        $quote = $metadata['selected_delivery_option'] ?? [];
        $booking = $metadata['dpd_booking'] ?? [];
        $numbers = $booking['tracking_numbers'] ?? [];
        $references = array_column($parcels, 'reference');

        return ($quote['provider'] ?? '') === 'direct_carriers'
            && ($quote['mode'] ?? '') === 'live'
            && ($metadata['environment'] ?? null) === ($quote['environment'] ?? null)
            && app(DirectCarrierGateway::class)->matchesAccountEnvironment($quote)
            && ! empty($booking['service_code'])
            && $booking['service_code'] === ($quote['carrier_options']['dpd']['service_code'] ?? null)
            && is_string($booking['shipment_id'] ?? null) && preg_match('/^[a-zA-Z0-9-]{1,40}$/D', $booking['shipment_id'])
            && array_column($parcels, 'carrier') === array_fill(0, $count, 'dpd')
            && count(array_unique(array_filter($references))) === $count
            && ($booking['parcel_references'] ?? null) === $references
            // Only the masked sandbox placeholder may repeat. Numeric duplicates remain invalid.
            && is_string($numbers[0] ?? null) && preg_match('/^\d{4}X{10}$/D', $numbers[0])
            && $numbers === array_fill(0, $count, $numbers[0]);
    }

    /** Recheck the shared test document both when marking ready and when processing the pickup queue. */
    public static function hasPickupLabels(Order $order, array $parcels, array $shipments): bool
    {
        $metadata = $order->shipping_metadata ?? [];
        if (($metadata['booking_attempts']['dpd'] ?? null) !== 'complete'
            || count($shipments) !== count($parcels) || ! self::matchesBooking($metadata, $parcels)) {
            return false;
        }

        $booking = $metadata['dpd_booking'];
        $path = $shipments[0]['label_path'] ?? '';
        foreach ($shipments as $index => $shipment) {
            if (($shipment['dpd_test_label'] ?? false) !== true
                || ($shipment['shipment_id'] ?? null) !== $booking['shipment_id']
                || ($shipment['parcel_reference'] ?? null) !== $booking['parcel_references'][$index]
                || ($shipment['tracking_number'] ?? null) !== $booking['tracking_numbers'][$index]
                || ($shipment['service_code'] ?? null) !== $booking['service_code']
                || ($shipment['label_path'] ?? null) !== $path) {
                return false;
            }
        }

        $html = Storage::disk('local')->get($path);

        return is_string($html) && self::coversAllParcels($html, mb_substr((string) $order->order_number, 0, 25),
            $booking['tracking_numbers'][0], count($parcels));
    }

    public static function coversAllParcels(string $html, string $reference, string $tracking, int $count): bool
    {
        // DPD splits the printed number across spans and the position across lines.
        $body = preg_replace('/<(?:script|style)\b[^>]*>.*?<\/(?:script|style)>/is', ' ', $html);
        $text = html_entity_decode(strip_tags(str_replace('>', '> ', $body ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = preg_replace('/\s+/u', '', $text) ?? '';
        if ($reference === '' || ! preg_match('/<(?:div|span|table)\b/i', $html) || substr_count($text, $reference) !== $count
            || substr_count($compact, $tracking) !== $count
            || preg_match_all('/\b(\d+)\s+of\s+(\d+)\b/iu', $text, $positions) !== $count) {
            return false;
        }

        return array_map('intval', $positions[1]) === range(1, $count)
            && array_map('intval', $positions[2]) === array_fill(0, $count, $count);
    }
}
