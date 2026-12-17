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
 * Palletways consignment API with the owner's separately approved pricebook.
 * https://palletways.freshservice.com/support/solutions/articles/26000059775
 */
class PalletwaysGateway implements ShippingGateway
{
    // https://palletways.freshservice.com/support/solutions/articles/26000063515
    private const UK_STATUS_MAP = [
        100 => 'pre_transit',
        300 => 'in_transit',
        350 => 'in_transit',
        500 => 'in_transit',
        525 => 'in_transit',
        530 => 'in_transit',
        550 => 'in_transit',
        675 => 'on_hold',
        700 => 'in_transit',
        800 => 'out_for_delivery',
        900 => 'delivered',
    ];

    public function provider(): string
    {
        return 'palletways';
    }

    /** Existing documents remain retrievable after a refund or cancellation. */
    public static function canBook(Order $order): bool
    {
        $paid = $order->payment_status === 'paid'
            || ($order->payment_status === 'partially_refunded'
                && (float) $order->refunded_amount > 0 && (float) $order->refunded_amount < (float) $order->total);

        return $paid && in_array($order->status, ['pending', 'processing'], true) && ! $order->isClickAndCollect();
    }

    public function quote(array $toAddress, array $items = [], array $context = []): array
    {
        $options = app(PalletwaysPricebook::class)->quote($toAddress, $context['parcels'] ?? []);
        $services = $this->serviceRecords($this->availableServices($toAddress));
        $options = array_values(array_filter($options, fn ($option) => isset($services[$option['service_code'].':'.$option['surcharge_code']])));
        if ($options === []) {
            throw new ShippingQuoteException('palletways_service_unavailable', 'No standard Palletways service is available for this address. Please contact us for a delivery quote.', 'palletways');
        }

        return $options;
    }

    public function createLabel(Order $order, array $context = []): array
    {
        $shipments = $this->shipments($order);
        if ($shipments === []) {
            $this->book($order, $context);
            $shipments = $this->shipments($order);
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

    /** Build delivery-only data. Calling this method does not submit a job. */
    public function buildManifest(Order $order, array $context, string $reference): array
    {
        $pallets = app(PalletwaysPricebook::class)->classify($context['parcels'] ?? []);
        $selected = $context['selected_delivery_option'] ?? [];
        if (($selected['price_source'] ?? '') !== 'approved_pricebook'
            || ! in_array($selected['service_code'] ?? '', ['A', 'B'], true)
            || ($selected['surcharge_code'] ?? '') !== $selected['service_code']
            || ! $this->matchingPallets($selected['pallets'] ?? [], $pallets) || ($selected['tail_lift'] ?? false) !== true) {
            throw new RuntimeException('A matching Palletways pricebook quote is required before booking.');
        }
        $address = [
            'Type' => 'Delivery', 'ContactName' => trim((string) $order->customer_name),
            'Telephone' => PalletwaysDeliveryDetails::phoneDigits($order->customer_phone),
            'CompanyName' => trim((string) ($order->company_name ?: $order->customer_name)),
            'Line' => trim(implode(', ', array_filter([$order->shipping_address_line1 ?: $order->shipping_address, $order->shipping_address_line2]))),
            'Town' => trim((string) $order->shipping_city), 'County' => trim((string) $order->shipping_county),
            'PostCode' => strtoupper(trim((string) $order->shipping_postcode)), 'Country' => 'GB',
        ];
        app(PalletwaysPricebook::class)->zone(['postcode' => $address['PostCode'], 'country' => $order->shipping_country ?: 'GB']);
        foreach (['ContactName', 'Telephone', 'CompanyName', 'Line', 'Town', 'County', 'PostCode'] as $field) {
            if ($address[$field] === '') {
                throw new RuntimeException('Palletways requires a delivery contact, valid phone number and complete address including town and county.');
            }
        }
        $billUnits = [];
        foreach (array_count_values(array_column($pallets, 'type')) as $type => $count) {
            $billUnits[] = ['Type' => $type, 'Amount' => (string) $count];
        }

        return ['Manifest' => [
            'Date' => now('Europe/London')->toDateString(), 'Time' => now('Europe/London')->format('H:i:s'),
            'Confirm' => config('services.shipping.carriers.palletways.confirm_bookings', false)
                && empty($context['palletways_draft']) ? 'yes' : 'no',
            'Depot' => ['Account' => [['Consignment' => [[
                'Type' => 'D', 'ImportID' => $reference, 'Number' => $reference,
                'Reference' => (string) $order->order_number,
                'Lifts' => (string) count($pallets), 'Weight' => (string) (int) ceil(array_sum(array_column($pallets, 'weight_kg'))),
                'TailLift' => 'true', 'Handball' => 'false', 'BookInRequest' => 'false',
                'Service' => ['Type' => 'Delivery', 'Code' => $selected['service_code'], 'Surcharge' => $selected['surcharge_code']],
                'Address' => [$address], 'BillUnit' => $billUnits,
            ]]]]],
        ]];
    }

    private function matchingPallets(array $selected, array $actual): bool
    {
        // MySQL JSON storage reorders object keys. Compare canonical objects,
        // preserving the pallet sequence and every quoted field/value.
        $canonical = static fn (array $plan) => array_map(static function (array $pallet) {
            ksort($pallet);

            return $pallet;
        }, $plan);

        return json_encode($canonical($selected)) === json_encode($canonical($actual));
    }

    private function book(Order $order, array $context): void
    {
        try {
            if (! config('services.shipping.carriers.palletways.booking_enabled', false)) {
                throw new RuntimeException('Palletways booking is not enabled for this account.');
            }
            $reference = 'MM'.substr(str_replace('-', '', (string) Str::uuid()), 0, 20);
            $manifest = $this->buildManifest($order, $context, $reference);
            $selected = $context['selected_delivery_option'];
            $services = $this->serviceRecords($this->availableServices(['postcode' => $order->shipping_postcode, 'country' => 'GB']));
            if (! isset($services[$selected['service_code'].':'.$selected['surcharge_code']])) {
                throw new RuntimeException('The selected Palletways service is no longer available. Contact the depot before booking.');
            }
            // A refund can arrive while waiting for the service lookup.
            if (! self::canBook($order->refresh())) {
                throw new RuntimeException('Palletways booking requires a paid, active delivery order.');
            }
        } catch (Throwable $e) {
            throw new BookingNotCreated($e instanceof RuntimeException ? $e->getMessage() : 'Palletways booking details need review.');
        }

        $metadata = (array) $order->shipping_metadata;
        $metadata['palletways_booking'] = ['reference' => $reference, 'state' => 'pending'];
        $order->update(['shipping_metadata' => $metadata]);
        // Never retry a timed-out POST: it can have created a consignment.
        $response = $this->request('createconsignment', true, [
            'inputformat' => 'json', 'data' => json_encode($manifest, JSON_THROW_ON_ERROR), 'commit' => 'true',
        ]);
        $raw = json_decode($response->body(), true, 512, JSON_BIGINT_AS_STRING);
        $status = data_get($raw, 'Status.Code', data_get($raw, 'Response.Status.Code'));
        if (in_array($status, ['ERROR_VALIDATION', 'ERROR_FORMAT_INVALID'], true)) {
            throw new BookingNotCreated('Palletways rejected the consignment data; no booking was created. Check the address and pallet details.');
        }
        $data = $this->decode($response);
        $imports = data_get($data, 'Detail.ImportDetail', data_get($data, 'Response.Detail.ImportDetail', []));
        $imports = isset($imports['ResponseID']) ? [$imports] : $imports;
        if ($status !== 'OK' || ! is_array($imports) || count($imports) !== 1) {
            throw new RuntimeException('Palletways did not confirm one consignment. Reconcile the saved reference before retrying.');
        }
        $import = array_values($imports)[0];
        $id = (string) ($import['ResponseID'] ?? '');
        if (! preg_match('/^[0-9]+$/', $id) || (string) ($import['ImportID'] ?? '') !== $reference) {
            throw new RuntimeException('Palletways returned an unmatched booking acknowledgement. Reconcile the saved reference before retrying.');
        }
        $draft = $manifest['Manifest']['Confirm'] === 'no';
        $metadata['palletways_booking'] = ['reference' => $reference, 'state' => $draft ? 'draft' : 'confirmed', 'shipment_id' => $id];
        $others = array_values(array_filter($metadata['shipments'] ?? [], fn ($shipment) => ($shipment['provider'] ?? '') !== 'palletways'));
        $shipments = array_map(fn ($pallet) => [
            'provider' => 'palletways', 'carrier' => 'Palletways', 'service' => $selected['service'],
            'service_code' => $selected['service_code'], 'parcel_reference' => $pallet['parcel_reference'],
            'shipment_id' => $id, 'consignment_reference' => $reference, 'tracking_number' => null,
            'status' => 'pre_transit', 'requires_confirmation' => $draft,
        ], $selected['pallets']);
        $metadata['shipments'] = array_merge($others, $shipments);
        // Persist IDs before fetching documents, so a label failure cannot rebook.
        $order->update(['shipping_metadata' => $metadata]);
    }

    private function serviceRecords(array $data): array
    {
        $records = [];
        if (isset($data['ServiceGroupCode'], $data['ServiceCode'])) {
            $records[$data['ServiceGroupCode'].':'.$data['ServiceCode']] = $data;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $records = array_replace($records, $this->serviceRecords($value));
            }
        }

        return $records;
    }

    /** Recover documents for confirmed consignments without creating another booking. */
    public function retrieveLabels(Order $order, bool $forceRefresh = false): array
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
        // Each consignment has one PDF covering all its pallets. Replace the
        // saved document only after the new PDF has been fetched and stored.
        $others = array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []),
            fn ($record) => is_array($record) && strtolower((string) ($record['provider'] ?? $record['carrier'] ?? '')) !== $this->provider()));
        foreach (collect($shipments)->groupBy('shipment_id', true) as $id => $records) {
            $cached = $forceRefresh ? null : $records->first(function ($record) {
                $path = (string) ($record['label_path'] ?? '');

                return ($record['label_disk'] ?? '') === 'local' && str_starts_with($path, 'shipping-labels/palletways/') && Storage::disk('local')->exists($path);
            });
            $label = $cached ? array_intersect_key($cached, array_flip(['label_path', 'label_disk', 'label_review_required']))
                : $this->downloadLabelById((string) $id);
            foreach ($records as $index => $record) {
                $shipments[$index] = array_merge($record, $label);
            }
            if (! $cached) {
                $order->update(['shipping_metadata' => array_merge((array) $order->shipping_metadata, ['shipments' => array_merge($others, $shipments)])]);
            }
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
        if (! preg_match('/^[A-Z]{2}$/', $fromCountry) || $fromPostcode === '') {
            throw new ShippingQuoteException('palletways_origin_missing', 'The Palletways collection address is not fully configured. Please contact us for a delivery quote.', 'palletways');
        }
        if (! preg_match('/^[A-Z]{2}$/', $toCountry) || $toPostcode === '') {
            throw new ShippingQuoteException('palletways_destination_invalid', 'Palletways needs a valid destination country and postcode. Please check your delivery address.', 'palletways');
        }

        return $this->json('availableServices/'.implode('/', array_map('rawurlencode', [$type, $fromCountry, $fromPostcode, $toCountry, $toPostcode])));
    }

    /** Verify the account's saved Pallet Connect ID and the order's references. */
    public function draftStatus(string $id, string $reference, string $orderNumber): array
    {
        $this->assertIdentifier($id);
        $response = $this->json('constatusbyid/'.$id);
        $body = $response['Response'] ?? $response;
        $rows = data_get($body, 'Detail.Data', []);
        if (data_get($body, 'Status.Code') !== 'OK' || ! is_array($rows)
            || isset($body['Error']) || isset($body['error']) || data_get($body, 'Detail.Error') !== null) {
            throw new RuntimeException('Palletways could not verify the draft. Check Outstanding Consignments.');
        }
        if (! $rows && (string) data_get($body, 'Status.Count') === '0') {
            return ['state' => 'missing'];
        }
        $row = array_is_list($rows) && count($rows) === 1 ? $rows[0] : $rows;
        if (! is_array($row) || (string) ($row['id'] ?? '') !== $id
            || ($row['type'] ?? '') !== 'D' || (string) data_get($body, 'Status.Count', '1') !== '1') {
            throw new RuntimeException('Palletways returned a different consignment. Check the saved reference in the portal.');
        }
        $status = strtolower(trim((string) ($row['status'] ?? '')));
        $deleted = in_array($status, ['deleted', 'deleted by customer'], true);
        // Pallet Connect clears con_no on customer deletion but retains the order
        // reference. Never relax the identity check on an actionable draft.
        $customerRef = $row['cust_ref'] ?? '';
        $cleared = $this->isClearedDeletion($row, $id, $orderNumber);
        if ((! $cleared && ($row['con_no'] ?? null) !== $reference)
            || ($customerRef !== '' && $customerRef !== $orderNumber)) {
            throw new RuntimeException('Palletways returned a different consignment. Check the saved reference in the portal.');
        }
        $tracking = $this->trackingId($row);
        if (in_array($status, ['cancelled', 'voided'], true)
            || (($status === 'not sent' || $deleted) && ! empty(array_change_key_case($row)['dc_syscon']))) {
            throw new RuntimeException('The carrier status needs review. Check the consignment in Pallet Connect.');
        }
        if ($tracking !== '' || in_array($status, ['sent', 'manifested'], true)) {
            return ['state' => 'confirmed', 'tracking' => $tracking];
        }
        if ($deleted) {
            return ['state' => 'deleted'];
        }
        if ($status !== 'not sent') {
            throw new RuntimeException('The consignment is not marked NOT SENT. Check its status with the depot.');
        }

        return ['state' => 'draft', 'lifts' => $row['lifts'] ?? null, 'weight' => $row['weight'] ?? null, 'units' => $row['bunits'] ?? null];
    }

    private function isClearedDeletion(array $row, string $id, string $orderNumber): bool
    {
        return ($row['con_no'] ?? null) === '' && (string) ($row['id'] ?? '') === $id
            && ($row['type'] ?? '') === 'D' && $orderNumber !== '' && ($row['cust_ref'] ?? null) === $orderNumber
            && in_array(strtolower(trim((string) ($row['status'] ?? ''))), ['deleted', 'deleted by customer'], true)
            && empty(array_change_key_case($row)['dc_syscon']);
    }

    /** Invoke exactly once. A successful envelope alone cannot prove deletion or dispatch. */
    public function changeDraft(string $id, string $action): array
    {
        $this->assertIdentifier($id);
        $method = match ($action) {
            'confirm' => 'manifestconsignment',
            'delete' => 'deletepcconsignment',
            default => throw new RuntimeException('Unknown draft action.'),
        };
        // Test Depot returns OK with "No data has been changed" if commit is omitted.
        // Only deletion has been tested with this parameter. Keep dispatch separate.
        $response = $this->request($method.'/'.$id, commitDeletion: $action === 'delete');
        $data = $response->json();
        $body = $data['Response'] ?? $data;
        $code = data_get($body, 'Status.Code');
        $description = data_get($body, 'Status.Description');
        $message = data_get($body, 'Detail.Message');
        $resultId = data_get($body, 'Detail.Data.ID');
        $idMismatch = $action === 'delete' && $resultId !== null
            && ((! is_string($resultId) && ! is_int($resultId)) || (string) $resultId !== $id);
        $count = data_get($body, 'Status.Count');
        $error = ! is_array($body) || $idMismatch || isset($data['Error']) || isset($data['error'])
            || isset($body['Error']) || isset($body['error']) || data_get($body, 'Detail.Error') !== null;

        // The upstream response can echo request data. Keep only recognised
        // values in the staff history, never the URL, credentials or raw body.
        return [
            'http_status' => $response->status(),
            'code' => is_string($code) && preg_match('/^(OK|ERROR(?:_[A-Z_]+)?)$/D', $code) ? $code : null,
            'description' => in_array($description, ['Successful', 'Successful (No data has been imported)'], true) ? $description : null,
            'detail_message' => $message === 'No data has been changed as it was not requested.' ? $message : null,
            'detail_id' => $action === 'delete' && $resultId !== null && ! $idMismatch ? $id : null,
            'id_mismatch' => $idMismatch,
            'count' => is_numeric($count) ? (int) $count : null,
            'error' => $error,
            'acknowledged' => $code === 'OK' && ! $error,
        ];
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

    public static function hasTrackableShipment(Order $order): bool
    {
        if ($order->isClickAndCollect() || ! in_array($order->status, ['pending', 'processing', 'shipped'], true)
            || ! in_array($order->payment_status, ['paid', 'partially_refunded'], true)) {
            return false;
        }

        foreach ($order->shipping_metadata['shipments'] ?? [] as $shipment) {
            if (($shipment['provider'] ?? '') === 'palletways'
                && (! empty($shipment['shipment_id']) || ! empty($shipment['tracking_number']))
                && ! in_array($shipment['status'] ?? '', ['delivered', 'voided', 'return_to_sender'], true)) {
                return true;
            }
        }

        return false;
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
        $consignments = [];
        // Array union retains numeric keys and gives depot-specific codes priority.
        $map = (array) config('services.shipping.carriers.palletways.status_map', []) + self::UK_STATUS_MAP;
        foreach ($shipments as &$shipment) {
            if (in_array($shipment['status'] ?? '', ['voided', 'return_to_sender'], true)) {
                continue;
            }
            $trackingId = (string) ($shipment['tracking_number'] ?? '');
            if ($trackingId === '' && ! empty($shipment['shipment_id'])) {
                $id = (string) $shipment['shipment_id'];
                $this->assertIdentifier($id);
                $consignments[$id] ??= $this->json('constatusbyid/'.rawurlencode($id));
                $trackingId = $this->trackingIdForShipment($consignments[$id], $shipment, (string) $order->order_number);
                if ($trackingId === '') {
                    $shipment['last_checked_at'] = now()->toIso8601String();

                    continue; // Draft / asynchronous processing has no tracking ID yet.
                }
                $shipment['tracking_number'] = $trackingId;
                $shipment['requires_confirmation'] = false;
            }
            $this->assertIdentifier($trackingId);
            $responses[$trackingId] ??= $this->json('getNotes/trackingid/'.rawurlencode($trackingId));
            $events = $this->trackingEvents($responses[$trackingId], $trackingId);
            usort($events, fn ($a, $b) => strcmp(($a['Note_Date'] ?? '').' '.($a['Note_Time'] ?? ''), ($b['Note_Date'] ?? '').' '.($b['Note_Time'] ?? '')));
            $shipment['tracking_events'] = $events;
            $shipment['status'] ??= 'unknown';
            // GetNotes may append a paperwork image immediately after a POD.
            // Keep the history but use only mapped codes for status transitions.
            $latestNote = $statusEvent = null;
            foreach ($events as $event) {
                if (in_array(strtoupper(trim($event['NoteType'] ?? '')), ['IMG', 'IMAGE', 'IMAGE SCANNED', 'ATTACHMENT'], true)) {
                    continue;
                }
                $latestNote = $event;
                $code = $event['Status_Code'] ?? '';
                $mapped = $code === '' ? null : ($map[$code] ?? null);
                if (! in_array($mapped, ['pre_transit', 'in_transit', 'out_for_delivery', 'on_hold', 'delivered', 'failure', 'return_to_sender'], true)) {
                    continue;
                }
                if ($mapped === 'pre_transit' && in_array($shipment['status'], ['in_transit', 'out_for_delivery', 'on_hold'], true)) {
                    continue;
                }
                if (in_array($shipment['status'], ['delivered', 'voided'], true) && $shipment['status'] !== $mapped) {
                    continue;
                }
                $shipment['status'] = $mapped;
                $statusEvent = $event;
            }
            $display = $statusEvent ?? $latestNote;
            if ($display && ($statusEvent || ! in_array($shipment['status'], ['delivered', 'voided'], true))) {
                $shipment['carrier_status_code'] = $display['Status_Code'] ?? null;
                $shipment['tracking_detail'] = $display['NoteText'] ?? null;
            }
            $shipment['carrier'] ??= 'Palletways';
            $shipment['service'] ??= $order->shipping_service ?: 'Pallet delivery';
            $shipment['last_checked_at'] = now()->toIso8601String();
        }
        unset($shipment);

        return $this->result($order, $shipments);
    }

    private function trackingIdForShipment(array $response, array $shipment, string $orderNumber): string
    {
        $body = $response['Response'] ?? $response;
        $rows = data_get($body, 'Detail.Data', []);
        if (empty($rows)) {
            return '';
        }
        $row = is_array($rows) && array_is_list($rows) && count($rows) === 1 ? $rows[0] : $rows;
        if (! is_array($row) || array_is_list($row) || (string) data_get($body, 'Status.Count', '1') !== '1'
            || (isset($row['id']) && (string) $row['id'] !== (string) $shipment['shipment_id'])
            || (isset($row['con_no'], $shipment['consignment_reference']) && $row['con_no'] !== $shipment['consignment_reference']
                && ! $this->isClearedDeletion($row, (string) $shipment['shipment_id'], $orderNumber))) {
            throw new RuntimeException('Palletways returned a different consignment. Check the saved reference in the portal.');
        }
        if (in_array(strtolower(trim((string) ($row['status'] ?? ''))), ['not sent', 'deleted', 'deleted by customer', 'voided', 'cancelled'], true)) {
            return '';
        }

        return $this->trackingId($row);
    }

    private function trackingId(array $row): string
    {
        $id = array_change_key_case($row)['dc_syscon'] ?? null;

        return (is_string($id) || is_int($id)) && ctype_digit((string) $id) && trim((string) $id, '0') !== '' ? (string) $id : '';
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
        throw new RuntimeException('Contact your Palletways depot to cancel a confirmed consignment. Use Delete draft for an outstanding Palletways draft.');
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
            throw new ShippingQuoteException('palletways_response_invalid', 'Palletways returned an invalid response. Please try again or contact us for a delivery quote.', 'palletways');
        }
        if (! is_array($data) || $data === []) {
            throw new ShippingQuoteException('palletways_response_invalid', 'Palletways returned an invalid response. Please try again or contact us for a delivery quote.', 'palletways');
        }
        $code = data_get($data, 'Status.Code', data_get($data, 'Response.Status.Code'));
        if (($code !== null && strtoupper((string) $code) !== 'OK') || isset($data['Error']) || isset($data['error'])) {
            throw new ShippingQuoteException('palletways_request_rejected', 'Palletways rejected the delivery request. Please contact us to check the carrier account and delivery details.', 'palletways');
        }

        return $data;
    }

    private function request(string $path, bool $json = true, ?array $form = null, bool $commitDeletion = false): Response
    {
        $apiKey = trim((string) config('services.shipping.carriers.palletways.api_key', ''));
        if ($apiKey === '') {
            throw new ShippingQuoteException('palletways_credentials_missing', 'The Palletways carrier account connection is not configured. Please contact us for a delivery quote.', 'palletways');
        }
        $base = rtrim((string) config('services.shipping.carriers.palletways.base_url', 'https://api.palletways.com'), '/');
        $url = parse_url($base);
        if (! is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || isset($url['query']) || isset($url['fragment']) || isset($url['user']) || isset($url['pass'])) {
            throw new ShippingQuoteException('palletways_connection_invalid', 'The Palletways carrier connection settings need correcting. Please contact us for a delivery quote.', 'palletways');
        }
        try {
            $params = [
                'apikey' => $apiKey,
                ...($json ? ['outputformat' => 'json'] : []),
                ...($commitDeletion ? ['commit' => 'true'] : []),
            ];
            $client = Http::withoutRedirecting()->connectTimeout(10)->timeout(30);
            $response = $form === null ? $client->get($base.'/'.$path, $params)
                : $client->asForm()->post($base.'/'.$path, array_merge($form, $params));
        } catch (Throwable) {
            // The API key is a query parameter. Never propagate a request URL or
            // chained transport exception into application logs or user errors.
            throw new ShippingQuoteException('palletways_connection_failed', 'Palletways could not be reached. Please try again later or contact us for a delivery quote.', 'palletways');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new ShippingQuoteException('palletways_authentication_failed', 'Palletways could not authorise the carrier account. Please contact us for a delivery quote.', 'palletways');
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new ShippingQuoteException('palletways_service_unreachable', 'Palletways is temporarily unable to check delivery availability. Please try again later or contact us for a delivery quote.', 'palletways');
        }
        if (! $response->successful()) {
            throw new ShippingQuoteException('palletways_request_rejected', 'Palletways rejected the delivery request. Please contact us to check the carrier account and delivery details.', 'palletways');
        }

        return $response;
    }

    private function assertIdentifier(string $id): void
    {
        if (! preg_match('/^[0-9]+$/', $id)) {
            throw new RuntimeException('A valid Palletways tracking or Pallet Connect ID is required.');
        }
    }

    private function trackingEvents(array $data, string $trackingId): array
    {
        $events = [];
        $normalized = [];
        $keys = ['statuscode' => 'Status_Code', 'notetext' => 'NoteText', 'notedate' => 'Note_Date', 'notetime' => 'Note_Time', 'poddate' => 'Pod_Date', 'podtime' => 'Pod_Time', 'notetype' => 'NoteType', 'trackingid' => 'TrackingID'];
        foreach ($data as $key => $value) {
            $canonical = $keys[str_replace('_', '', strtolower((string) $key))] ?? null;
            if ($canonical !== null && is_scalar($value)) {
                $normalized[$canonical] = (string) $value;
            }
        }
        if (isset($normalized['TrackingID']) && $normalized['TrackingID'] !== $trackingId) {
            return [];
        }
        if (isset($normalized['Status_Code']) || isset($normalized['NoteText'])) {
            $events[] = $normalized;
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $events = array_merge($events, $this->trackingEvents($value, $trackingId));
            }
        }

        return $events;
    }

    private function shipments(Order $order): array
    {
        return array_values(array_filter((array) data_get($order->shipping_metadata, 'shipments', []), fn ($shipment) => is_array($shipment)
            && strtolower((string) ($shipment['provider'] ?? $shipment['carrier'] ?? '')) === $this->provider()));
    }
}
