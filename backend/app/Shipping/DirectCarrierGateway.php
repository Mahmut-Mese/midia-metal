<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** Combines prices and fulfilment without sending one carrier another's goods. */
class DirectCarrierGateway implements ShippingGateway
{
    private const CARRIERS = ['dpd' => 'DPD', 'tuffnells' => 'Tuffnells', 'palletways' => 'Palletways'];

    public function provider(): string
    {
        return 'direct_carriers';
    }

    public function matchesEnvironment(array $option): bool
    {
        if (! $this->matchesAccountEnvironment($option)) {
            return false;
        }
        if ($this->isMock()) {
            return true;
        }
        $tuffnells = $option['carrier_options']['tuffnells'] ?? null;
        if ($tuffnells !== null && (! config('services.shipping.carriers.tuffnells.enabled')
            || ($tuffnells['tax_basis'] ?? null) !== TuffnellsGateway::TAX_BASIS
            || ($tuffnells['collection_option'] ?? null) !== config('services.shipping.carriers.tuffnells.collection_option'))) {
            return false;
        }
        try {
            foreach (['dpd' => DpdPricebook::class, 'palletways' => PalletwaysPricebook::class] as $carrier => $pricebook) {
                if (isset($option['carrier_options'][$carrier])
                    && ! hash_equals(app($pricebook)->fingerprint(), $option['carrier_options'][$carrier]['pricing_fingerprint'] ?? '')) {
                    return false;
                }
            }

            return true;
        } catch (RuntimeException) {
            // Expired/unconfirmed fuel terms invalidate payment quotes cleanly.
            return false;
        }
    }

    public function matchesAccountEnvironment(array $option): bool
    {
        $carriers = array_keys($option['carrier_options'] ?? []);

        return $carriers !== [] && ! array_diff($carriers, array_keys(self::CARRIERS))
            && hash_equals($this->environment($carriers), $option['environment'] ?? '');
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        $groups = $this->groups($context['parcels'] ?? []);
        $choices = [];
        foreach ($groups as $carrier => $parcels) {
            $options = $this->gateway($carrier)->quote($toAddress, $items, [
                'parcels' => $parcels,
                'parcel_summary' => $this->summary($parcels),
            ]);
            $options = array_values(array_filter($options, static fn ($option) => isset($option['rate'], $option['service_code'])
                && is_numeric($option['rate']) && is_finite((float) $option['rate'])
                && (float) $option['rate'] >= 0 && ($option['currency'] ?? '') === 'GBP'));
            if ($options === []) {
                $name = self::CARRIERS[$carrier];
                throw new ShippingQuoteException($carrier.'_rates_unavailable', 'No delivery price is available from '.$name.' for this basket and address. Please contact us for a delivery quote.', $carrier);
            }
            usort($options, static fn ($a, $b) => $a['rate'] <=> $b['rate']);
            $choices[$carrier] = $options;
        }

        // A mixed basket uses the cheapest available service from each required carrier.
        $combinations = count($choices) === 1
            ? array_map(fn ($option) => [array_key_first($choices) => $option], reset($choices))
            : [array_map(static fn ($options) => $options[0], $choices)];

        return array_map(function ($selection) use ($context) {
            $dates = array_filter(array_column($selection, 'estimated_delivery_date'));

            return [
                'provider' => $this->provider(),
                'carrier' => implode(' + ', array_column($selection, 'carrier')),
                'service' => implode(' + ', array_column($selection, 'service')),
                'service_code' => implode('+', array_keys($selection)),
                'rate' => round(array_sum(array_column($selection, 'rate')), 2),
                'currency' => 'GBP',
                'delivery_vat_rate' => 0,
                'mode' => $this->isMock() ? 'mock' : 'live',
                'environment' => $this->environment(array_keys($selection)),
                'estimated_delivery_date' => $dates ? max($dates) : null,
                'parcels' => $context['parcels'],
                'parcel_summary' => $context['parcel_summary'] ?? $this->summary($context['parcels']),
                'carrier_options' => $selection,
                'delivery_notes' => implode(' ', array_unique(array_filter(array_column($selection, 'delivery_notes')))),
            ];
        }, $combinations);
    }

    public function createLabel(Order $order, array $context = []): array
    {
        $order->refresh();
        $metadata = $order->shipping_metadata ?? [];
        $selected = $metadata['selected_delivery_option'] ?? [];
        $groups = $this->groups($context['parcels'] ?? []);
        $draft = ($context['palletways_draft'] ?? false) === true;
        $recoverTestLabels = DpdSandboxLabels::canRetrieve($metadata);
        if (($context['dpd_test_labels_only'] ?? false) && (! $recoverTestLabels || array_keys($groups) !== ['dpd'])) {
            throw new RuntimeException('No matching DPD test shipment is awaiting labels. Refresh the order.');
        }
        if ($draft && (array_keys($groups) !== ['palletways'] || array_keys($selected['carrier_options'] ?? []) !== ['palletways'])) {
            throw new RuntimeException('A portal draft is only available for Palletways-only orders.');
        }
        if (($selected['provider'] ?? null) !== $this->provider()) {
            throw new RuntimeException('This order needs a new carrier quote before labels can be created.');
        }
        if (($selected['environment'] ?? '') !== $this->environment(array_keys($groups))
            || (isset($metadata['environment']) && $metadata['environment'] !== $selected['environment'])) {
            throw new RuntimeException('This quote belongs to a different shipping environment. Obtain a new quote.');
        }
        $newBookings = [];
        foreach ($groups as $carrier => $parcels) {
            if (! isset($selected['carrier_options'][$carrier])) {
                throw new RuntimeException('The selected delivery option is missing a required carrier quote.');
            }
            $attempt = $metadata['booking_attempts'][$carrier] ?? '';
            if ($carrier === 'tuffnells' && $attempt === 'price_changed') {
                throw new TuffnellsPriceChanged($metadata['tuffnells_booking']['new_total_pence'] ?? null);
            }
            if ($attempt === 'complete' || ($carrier === 'tuffnells' && $attempt === 'awaiting_payment')) {
                continue;
            }
            $confirmedBooking = $carrier === 'palletways' ? $this->hasSavedPalletwaysBooking($metadata)
                : $carrier === 'dpd' && ! empty($metadata['dpd_booking']['shipment_id'])
                    && count(array_filter($metadata['shipments'] ?? [], fn ($shipment) => ($shipment['provider'] ?? '') === $carrier && ! empty($shipment['shipment_id']))) === count($parcels);
            if ($carrier === 'tuffnells') {
                $confirmedBooking = TuffnellsBooking::hasTrackingNumber($metadata);
                if (! $confirmedBooking && ! $this->isMock() && $attempt !== 'pending') {
                    if (! TuffnellsBooking::enabled()) {
                        throw new BookingNotCreated('Tuffnells booking is not enabled for this account.');
                    }
                    if (! TuffnellsGateway::canBook($order)) {
                        throw new BookingNotCreated('Tuffnells booking requires a paid, active delivery order.');
                    }
                }
            }
            if ($attempt === 'pending' && ! $confirmedBooking && ! ($carrier === 'dpd' && $recoverTestLabels)) {
                throw new RuntimeException('A previous '.$carrier.' booking needs reconciliation with the carrier before retrying.');
            }
            if (isset($groups['palletways']) && ! $confirmedBooking) {
                $newBookings[$carrier] = true;
            }
            if ($carrier === 'palletways' && ! $confirmedBooking && ! $this->isMock()
                && ! config('services.shipping.carriers.palletways.booking_enabled', false)) {
                throw new BookingNotCreated('Palletways booking is not enabled for this account.');
            }
        }

        $shipments = $metadata['shipments'] ?? [];
        // The booking and its ID can be saved before the first label is available.
        $metadata['mode'] = $this->isMock() ? 'mock' : 'live';
        $metadata['environment'] = $selected['environment'];
        foreach ($groups as $carrier => $parcels) {
            $attempt = $metadata['booking_attempts'][$carrier] ?? '';
            if ($carrier === 'tuffnells' && $attempt === 'awaiting_payment') {
                // A card payment is outstanding. Never create a second payment link.
                continue;
            }
            if ($attempt === 'complete' && ! match ($carrier) {
                'dpd' => $this->needsDpdLabel($metadata),
                'tuffnells' => ! $this->isMock() && TuffnellsBooking::needsLabel($metadata),
                default => false,
            }) {
                continue;
            }
            // A refund can arrive during an earlier carrier's request. Check
            // before each new charge, leaving saved booking IDs recoverable.
            if (isset($newBookings[$carrier]) && ! PalletwaysGateway::canBook($order->refresh())) {
                throw new BookingNotCreated('Palletways booking requires a paid, active delivery order.');
            }
            // Persist before the request: an ambiguous timeout must never buy duplicate labels.
            $metadata['booking_attempts'][$carrier] = 'pending';
            $order->update(['shipping_metadata' => $metadata]);
            try {
                $payload = $this->gateway($carrier)->createLabel($order, [
                    'parcels' => $parcels,
                    'parcel_summary' => $this->summary($parcels),
                    'selected_delivery_option' => $selected['carrier_options'][$carrier],
                    ...($draft ? ['palletways_draft' => true] : []),
                ]);
            } catch (BookingNotCreated $exception) {
                $metadata = $order->fresh()->shipping_metadata ?? $metadata;
                $metadata['booking_attempts'][$carrier] = 'rejected';
                if ($exception instanceof TuffnellsPriceChanged) {
                    $metadata['booking_attempts']['tuffnells'] = 'price_changed';
                    $metadata['tuffnells_booking'] = [
                        'reference' => $order->order_number, 'state' => 'price_changed',
                        'new_total_pence' => $exception->newTotalPence,
                    ];
                }
                $order->update(['shipping_metadata' => $metadata]);
                throw $exception;
            }
            $records = data_get($payload, 'shipping_metadata.shipments', []);
            if ($carrier === 'tuffnells' && ! $records) {
                $metadata = $order->refresh()->shipping_metadata;
                if (($metadata['tuffnells_booking']['state'] ?? null) === 'awaiting_payment') {
                    $metadata['booking_attempts'][$carrier] = 'awaiting_payment';
                    $order->update(['shipping_metadata' => $metadata]);

                    continue;
                }
            }
            if ($records === []) {
                throw new RuntimeException('Carrier booking returned no shipment records. Reconcile the booking before retrying.');
            }
            $shipments = array_merge(array_values(array_filter($shipments, fn ($record) => ($record['provider'] ?? '') !== $carrier)), $records);
            // Keep a cancellation received during the carrier call on the
            // model used to map shipping status back to the order.
            $metadata = array_merge($metadata, $order->refresh()->shipping_metadata ?? []);
            $metadata['carrier_metadata'][$carrier] = array_diff_key($payload['shipping_metadata'] ?? [], array_flip(['shipments', 'selected_delivery_option', 'parcels', 'parcel_summary', 'carrier_metadata', 'booking_attempts', 'environment']));
            $metadata['shipments'] = $shipments;
            $expectedReferences = array_column($parcels, 'reference');
            $confirmedReferences = array_column($records, 'parcel_reference');
            sort($expectedReferences);
            sort($confirmedReferences);
            $complete = $expectedReferences === $confirmedReferences;
            $metadata['booking_attempts'][$carrier] = $complete ? 'complete' : 'pending';
            $order->update(['shipping_metadata' => $metadata]);
            if (! $complete) {
                throw new RuntimeException('The carrier confirmed only part of the expected parcel plan. Reconcile the saved booking before retrying.');
            }
        }

        return $this->payload($shipments, $metadata);
    }

    /** Reconcile an existing carrier booking only. No new consignment, even in a mixed order. */
    public function confirmTuffnells(Order $order, ?string $trackingNumber): array
    {
        $metadata = $order->shipping_metadata ?? [];
        $selected = $metadata['selected_delivery_option'] ?? [];
        if ($this->isMock() || ! $this->matchesAccountEnvironment($selected)
            || ! isset($selected['carrier_options']['tuffnells'])
            || ($metadata['environment'] ?? null) !== $selected['environment']) {
            throw new RuntimeException('This order has no matching live Tuffnells quote.');
        }
        $updated = app(TuffnellsBooking::class)->reconcile($order, $trackingNumber);

        return $this->payload($updated['shipments'], $updated);
    }

    /** A pending POST is recoverable only if the whole consignment was acknowledged. */
    public function hasSavedPalletwaysBooking(array $metadata): bool
    {
        $quote = $metadata['selected_delivery_option'] ?? [];
        $booking = $metadata['palletways_booking'] ?? [];
        $id = (string) ($booking['shipment_id'] ?? '');
        if (! isset($quote['carrier_options']['palletways']) || ! ctype_digit($id)
            || ! in_array($booking['state'] ?? '', ['draft', 'confirmed'], true) || empty($booking['reference'])) {
            return false;
        }
        $expected = collect($quote['parcels'] ?? [])->where('carrier', 'palletways')->pluck('reference')->sort()->values();
        $records = collect($metadata['shipments'] ?? [])->where('provider', 'palletways');

        return $expected->isNotEmpty() && $expected->filter()->unique()->count() === $expected->count()
            && $expected->all() === $records->pluck('parcel_reference')->sort()->values()->all()
            && $records->every(fn ($record) => (string) ($record['shipment_id'] ?? '') === $id
                && ($record['consignment_reference'] ?? null) === $booking['reference']);
    }

    private function needsDpdLabel(array $metadata): bool
    {
        $records = collect($metadata['shipments'] ?? [])->where('provider', 'dpd');
        if ($records->isEmpty()) {
            return false;
        }
        if ($records->every(fn ($record) => ($record['status'] ?? '') === 'voided')) {
            if (! $this->isMock()) {
                throw new RuntimeException('This DPD shipment was cancelled. Contact DPD to arrange a replacement label.');
            }

            return true;
        }
        // Live retries retrieve labels against the confirmed booking.
        if (! $this->isMock() && empty($metadata['dpd_booking']['shipment_id'])) {
            return false;
        }

        return $records->every(fn ($record) => ($record['status'] ?? '') === 'pre_transit' && ! empty($record['shipment_id']) && ! empty($record['tracking_number']))
            && $records->contains(fn ($record) => empty($record['label_path']) || ! Storage::disk('local')->exists($record['label_path']));
    }

    public function track(Order $order, ?string $carrier = null): array
    {
        return $this->updateShipments($order, 'track', $carrier);
    }

    public function voidShipment(Order $order, ?string $carrier = null): array
    {
        return $this->updateShipments($order, 'voidShipment', $carrier);
    }

    public function retrievePalletwaysLabels(Order $order, bool $forceRefresh = false): array
    {
        if ($this->isMock()) {
            throw new RuntimeException('Carrier label retrieval is unavailable for simulated shipments.');
        }

        return $this->updateShipments($order, 'retrieveLabels', 'palletways', $forceRefresh);
    }

    public function validateAddress(array $address): array
    {
        return ['valid' => false, 'messages' => ['Carrier address verification is unavailable.'], 'verified_address' => null];
    }

    protected function gateway(string $carrier): ShippingGateway
    {
        if ($this->isMock()) {
            return new MockCarrierGateway($carrier);
        }

        return match ($carrier) {
            'dpd' => app(DpdGateway::class),
            'palletways' => app(PalletwaysGateway::class),
            'tuffnells' => app(TuffnellsGateway::class),
            default => throw new RuntimeException('Unsupported carrier.'),
        };
    }

    private function isMock(): bool
    {
        return (bool) config('services.shipping.mock', false) && app()->environment('local', 'testing');
    }

    private function environment(array $carriers): string
    {
        $identity = ['mock' => $this->isMock()];
        sort($carriers);
        foreach ($carriers as $carrier) {
            foreach (['base_url', 'key', 'client_id', 'account_number', 'api_key'] as $key) {
                $identity[$carrier][$key] = config("services.shipping.carriers.$carrier.$key");
            }
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    private function groups(array $parcels): array
    {
        $groups = [];
        foreach ($parcels as $parcel) {
            $carrier = $parcel['carrier'] ?? '';
            if (! isset(self::CARRIERS[$carrier])) {
                throw new RuntimeException('A parcel has no valid carrier assignment. Obtain a new quote.');
            }
            $groups[$carrier][] = $parcel;
        }
        if ($groups === []) {
            throw new RuntimeException('No parcels are available for shipping.');
        }

        return $groups;
    }

    private function summary(array $parcels): array
    {
        return ['parcel_count' => count($parcels), 'total_weight_kg' => round(array_sum(array_column($parcels, 'weight')), 3)];
    }

    private function updateShipments(Order $order, string $action, ?string $onlyCarrier = null, bool $forceRefresh = false): array
    {
        $metadata = $order->shipping_metadata ?? [];
        $pendingPalletways = ($metadata['booking_attempts']['palletways'] ?? '') === 'pending';
        // Older bookings can have the environment only on their quote if the
        // first label failed. Never replace an existing account fingerprint.
        if ($pendingPalletways && ($action === 'retrieveLabels' || ($action === 'track' && ! isset($metadata['environment'])))) {
            if (! $this->hasSavedPalletwaysBooking($metadata) || ! $this->matchesAccountEnvironment($metadata['selected_delivery_option'])) {
                throw new RuntimeException('Reconcile the saved Palletways booking against the pallet plan and account before retrying.');
            }
            $metadata['environment'] ??= $metadata['selected_delivery_option']['environment'];
        }
        if (($metadata['environment'] ?? '') !== $this->environment(array_keys($metadata['selected_delivery_option']['carrier_options'] ?? []))) {
            throw new RuntimeException('These shipments belong to a different shipping account or environment.');
        }
        $shipments = $metadata['shipments'] ?? [];
        if (! $shipments) {
            throw new RuntimeException('No carrier shipments are available.');
        }
        foreach ($shipments as $shipment) {
            if (! isset(self::CARRIERS[$shipment['provider'] ?? ''])) {
                throw new RuntimeException('This shipment belongs to a retired or unsupported integration.');
            }
        }
        $carriers = array_values(array_unique(array_column($shipments, 'provider')));
        if ($onlyCarrier !== null) {
            if (! in_array($onlyCarrier, $carriers, true)) {
                throw new RuntimeException('This order has no shipments with the selected carrier.');
            }
            $carriers = [$onlyCarrier];
        }
        // Preflight every group before a mixed cancellation can affect Tuffnells.
        if ($action === 'voidShipment' && ! $this->isMock()) {
            foreach ($carriers as $carrier) {
                $active = array_filter($shipments, fn ($record) => $record['provider'] === $carrier && ($record['status'] ?? '') !== 'voided');
                if ($active !== [] && in_array($carrier, ['dpd', 'palletways'], true)) {
                    throw new RuntimeException($carrier === 'dpd'
                        ? 'Cancel DPD shipments through your DPD account or account representative. Other carrier shipments have not been changed.'
                        : 'Contact your Palletways depot to cancel its consignments. Other carrier shipments have not been changed.');
                }
            }
        }
        foreach ($carriers as $carrier) {
            $carrierRecords = array_filter($shipments, fn ($record) => $record['provider'] === $carrier);
            if ($action === 'voidShipment' && count(array_filter($carrierRecords, fn ($record) => ($record['status'] ?? '') !== 'voided')) === 0) {
                continue;
            }
            $payload = $action === 'retrieveLabels'
                ? app(PalletwaysGateway::class)->retrieveLabels($order, $forceRefresh)
                : $this->gateway($carrier)->{$action}($order);
            $records = data_get($payload, 'shipping_metadata.shipments', []);
            if ($records === []) {
                throw new RuntimeException('The carrier returned no shipment updates.');
            }
            if ($action === 'track' && $onlyCarrier !== null) {
                // The first record supplies the customer's primary tracking number.
                if (count($carrierRecords) !== count($records)) {
                    throw new RuntimeException('Tracking returned a different number of shipments.');
                }
                $shipments = array_replace($shipments, array_combine(array_keys($carrierRecords), $records));
            } else {
                $shipments = array_merge(array_values(array_filter($shipments, fn ($record) => ($record['provider'] ?? '') !== $carrier)), $records);
            }
            $metadata['shipments'] = $shipments;
            if ($carrier === 'tuffnells' && isset($metadata['tuffnells_booking'])
                && collect($records)->every(fn ($record) => ($record['status'] ?? '') === 'voided')) {
                $metadata['tuffnells_booking']['state'] = 'voided';
                unset($metadata['tuffnells_booking']['checkout_url']);
            }
            if ($action === 'retrieveLabels' && $pendingPalletways) {
                $metadata['booking_attempts']['palletways'] = 'complete';
            }
            if ($action === 'track') {
                $metadata['last_checked_at'] = now()->toIso8601String();
                // A portal operator may have sent the draft outside the shop.
                if ($carrier === 'palletways' && ($metadata['palletways_booking']['state'] ?? '') === 'draft'
                    && $this->hasSavedPalletwaysBooking($metadata)
                    && collect($records)->every(fn ($record) => ! empty($record['tracking_number']))) {
                    $metadata['palletways_booking']['state'] = 'confirmed';
                    unset($metadata['palletways_booking']['pending_action'], $metadata['palletways_booking']['acknowledged'], $metadata['palletways_booking']['missing']);
                }
            }
            $order->update(['shipping_metadata' => $metadata]);
        }

        return $this->payload($shipments, $metadata);
    }

    private function payload(array $shipments, array $metadata): array
    {
        $primary = $shipments[0] ?? [];
        $statuses = array_column($shipments, 'status');
        // Delivery is complete only when every carrier has delivered its packages.
        $status = $statuses === [] ? 'pre_transit' : (count(array_unique($statuses)) === 1 ? $statuses[0] : 'in_transit');
        if (array_intersect($statuses, ['failure', 'unknown', 'return_to_sender'])
            || (in_array('voided', $statuses, true) && $status !== 'voided')) {
            $status = 'failure';
        } elseif (in_array('pre_transit', $statuses, true)) {
            $status = 'pre_transit';
        }

        if (array_diff(array_keys($metadata['selected_delivery_option']['carrier_options'] ?? []), array_unique(array_column($shipments, 'provider')))) {
            $status = 'pre_transit';
        }
        if (array_intersect(['pending', 'awaiting_payment', 'price_changed'], $metadata['booking_attempts'] ?? [])) {
            $status = 'pre_transit';
        }

        return [
            'shipping_provider' => $this->provider(),
            'shipping_carrier' => implode(' + ', array_unique(array_column($shipments, 'carrier'))) ?: $metadata['selected_delivery_option']['carrier'],
            'shipping_service' => implode(' + ', array_unique(array_column($shipments, 'service'))) ?: $metadata['selected_delivery_option']['service'],
            'shipping_status' => $status,
            'shipping_shipment_id' => $primary['shipment_id'] ?? null,
            'tracking_number' => $primary['tracking_number'] ?? null,
            'shipping_label_url' => $primary['label_url'] ?? null,
            'shipping_tracking_url' => $primary['tracking_url'] ?? null,
            'shipping_metadata' => $metadata,
        ];
    }
}
