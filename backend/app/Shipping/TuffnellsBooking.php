<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** The merchant's carrier payment is separate from the customer's shop payment. */
class TuffnellsBooking
{
    public function __construct(private TuffnellsGateway $gateway) {}

    public static function enabled(): bool
    {
        $account = config('services.shipping.carriers.tuffnells');

        return ($account['enabled'] ?? false) && ($account['booking_enabled'] ?? false) && filled($account['api_key'] ?? null);
    }

    public static function hasTrackingNumber(array $meta): bool
    {
        $booking = $meta['tuffnells_booking'] ?? [];

        return ($booking['state'] ?? null) === 'booked'
            && TuffnellsGateway::validTrackingNumber($booking['tracking_number'] ?? '');
    }

    public static function needsLabel(array $meta): bool
    {
        if (! self::hasTrackingNumber($meta)) {
            return false;
        }
        // A single PDF covers the entire consignment.
        $first = collect($meta['shipments'] ?? [])->firstWhere('provider', 'tuffnells');

        return ($first['status'] ?? null) === 'pre_transit'
            && (empty($first['label_path']) || ! Storage::disk('local')->exists($first['label_path']));
    }

    /** Only the authenticated admin representation can reveal a card checkout URL. */
    public static function adminDetails(Order $order): ?array
    {
        $meta = $order->shipping_metadata ?? [];
        $selected = $meta['selected_delivery_option'] ?? [];
        $booking = $meta['tuffnells_booking'] ?? [];
        $state = $booking['state'] ?? null;
        if (! $state && ($meta['booking_attempts']['tuffnells'] ?? '') === 'pending') {
            $state = 'needs_review';
        }
        if (! $state || ! isset($selected['carrier_options']['tuffnells'])) {
            return null;
        }
        $url = null;
        if ($state === 'awaiting_payment' && self::enabled() && TuffnellsGateway::canBook($order)
            && app(DirectCarrierGateway::class)->matchesAccountEnvironment($selected)
            && ($booking['reference'] ?? '') === $order->order_number) {
            try {
                $decrypted = Crypt::decryptString($booking['checkout_url'] ?? '');
                if (TuffnellsGateway::validCheckoutUrl($decrypted)) {
                    $url = $decrypted;
                }
            } catch (DecryptException) {
                // A rotated encryption key must not cause another consignment POST.
            }
        }

        return [
            'state' => $state, 'reference' => $order->order_number,
            'tracking_number' => $booking['tracking_number'] ?? null, 'checkout_url' => $url,
            'total_pence' => $selected['carrier_options']['tuffnells']['total_pence'] ?? null,
            'new_total_pence' => $booking['new_total_pence'] ?? null,
            'needs_label' => $state === 'booked' && self::needsLabel($meta),
        ];
    }

    /**
     * Never trust a browser return or webhook alone as proof of carrier payment.
     * Called under the same order lock as booking and cancellation. GET requests only.
     */
    public function reconcile(Order $order, ?string $trackingNumber): array
    {
        $meta = $order->shipping_metadata;
        $selected = $meta['selected_delivery_option'];
        $attempt = $meta['booking_attempts']['tuffnells'] ?? '';
        $prior = $meta['tuffnells_booking'] ?? [];
        if (! in_array($attempt, ['pending', 'awaiting_payment', 'complete', 'price_changed'], true)
            || ($prior['reference'] ?? $order->order_number) !== $order->order_number
            || ($trackingNumber !== null && ($prior['tracking_number'] ?? $trackingNumber) !== $trackingNumber)
            || ($attempt === 'complete' && empty($prior['tracking_number']))) {
            throw new RuntimeException('No matching Tuffnells booking attempt was found. Check the order and tracking number.');
        }

        $parcels = array_values(array_filter($selected['parcels'] ?? [], fn ($p) => $p['carrier'] === 'tuffnells'));
        if (! $parcels) {
            throw new RuntimeException('The saved order has no Tuffnells parcels.');
        }
        // A webhook may already have linked a tracking number while the staff
        // request was waiting for the order lock. Always reuse that number.
        $trackingNumber ??= $prior['tracking_number'] ?? null;
        $search = $trackingNumber === null;
        if ($search) {
            if (! in_array($attempt, ['pending', 'awaiting_payment'], true) || ! TuffnellsGateway::canBook($order)) {
                throw new RuntimeException('Only an unresolved Tuffnells booking on an active, paid order can be searched.');
            }
            $trackingNumber = $this->gateway->findTrackingNumber($order->order_number);
        }
        $remote = $this->gateway->lookup($trackingNumber);
        $status = TuffnellsGateway::mapStatus($remote['status']);
        $gross = $remote['quote']['totalPence'] ?? $remote['totalPence'] ?? null;
        // Only staff can link a manually accepted price change. Subsequent events
        // must continue matching the confirmed amount, without altering checkout.
        $expected = $prior['new_total_pence'] ?? ($attempt === 'price_changed' ? $gross : ($selected['carrier_options']['tuffnells']['total_pence'] ?? null));
        if (! $status || TuffnellsGateway::orderReference($remote) !== $order->order_number
            || ($search && ($remote['externalRef'] ?? null) !== $order->order_number)
            || ($gross !== null && (! is_int($gross) || $gross <= 0 || $gross !== $expected))) {
            throw new RuntimeException('Tuffnells has not confirmed a matching booking, price and order reference.');
        }

        $existing = collect($meta['shipments'] ?? [])->where('provider', 'tuffnells')->values();
        if ($existing->isNotEmpty()) {
            if ($existing->contains(fn ($item) => ($item['tracking_number'] ?? null) !== $trackingNumber)) {
                throw new RuntimeException('Tuffnells tracking does not match the saved shipments.');
            }
            // A delayed or repeated event cannot undo a terminal state.
            if ($existing->every(fn ($item) => in_array($item['status'], ['delivered', 'voided'], true))) {
                return $meta;
            }
        }

        $meta['tuffnells_booking'] = [
            'reference' => $order->order_number, 'state' => 'booked',
            'tracking_number' => $trackingNumber,
            'tracking_url' => $remote['trackingUrl'] ?? $prior['tracking_url'] ?? null,
        ];
        if ($attempt === 'price_changed' || isset($prior['new_total_pence'])) {
            $meta['tuffnells_booking']['new_total_pence'] = $expected;
        }
        if ($existing->isEmpty()) {
            $meta['booking_attempts']['tuffnells'] = 'pending';
        }
        // Bind the verified ID and discard the payment link before fetching a label.
        $order->update(['shipping_metadata' => $meta]);
        if ($existing->isEmpty() || self::needsLabel($meta)) {
            if ($status === 'pre_transit' && TuffnellsGateway::canBook($order)) {
                $records = $this->gateway->retrieveLabels($order, ['parcels' => $parcels])['shipping_metadata']['shipments'];
            } else {
                $records = $this->gateway->confirmedRecords($order, $parcels);
            }
            $meta['shipments'] = array_merge(
                array_values(array_filter($meta['shipments'] ?? [], fn ($record) => $record['provider'] !== 'tuffnells')),
                $records
            );
        }
        foreach ($meta['shipments'] as &$record) {
            if ($record['provider'] === 'tuffnells') {
                $record['status'] = $status;
                $record['tracking_detail'] = $remote['status'];
            }
        }
        unset($record);
        if ($status === 'voided') {
            $meta['tuffnells_booking']['state'] = 'voided';
        }
        $meta['booking_attempts']['tuffnells'] = 'complete';

        return $meta;
    }
}
