<?php

namespace App\Channels;

use App\Models\CatalogItem;
use App\Models\MarketplaceDispatch;
use App\Models\Order;
use App\Shipping\ParcelBuilder;
use App\Shipping\ShippingManager;
use App\Support\ProductVariantResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MarketplaceParcel
{
    public function __construct(private MarketplaceClient $client, private ParcelBuilder $builder) {}

    public function simulated(Order $order): bool
    {
        return $this->practiceOrder($order) && data_get($order->shipping_metadata, 'mode') === 'marketplace_simulation';
    }

    /** Older practice orders predate the opt-in shipping simulation marker. */
    public function practiceOrder(Order $order): bool
    {
        return app()->environment('local', 'qa', 'testing') && $order->payment_method === 'mock'
            && in_array(data_get($order->shipping_metadata, 'mode'), [null, 'marketplace_simulation'], true)
            && str_starts_with((string) $order->order_number, 'MOCK-')
            && str_starts_with((string) $order->external_order_ref, 'MOCK-')
            && str_ends_with((string) $order->customer_email, '@example.invalid');
    }

    public function account(Order $order): ?string
    {
        if (! in_array($order->order_channel, ChannelDrafts::MARKETPLACES, true)
            || $order->fulfilment_owner !== 'seller' || blank($order->external_order_ref)) {
            return null;
        }
        if ($this->simulated($order)) {
            return 'simulation-'.app()->environment();
        }
        if ($order->payment_method !== 'marketplace' || data_get($order->shipping_metadata, 'mode') !== 'live'
            || str_starts_with($order->order_number, 'MOCK-')
            || ! preg_match($order->order_channel === 'amazon-uk' ? '/^\d{3}-\d{7}-\d{7}$/D' : '/^\d{2}-\d{5}-\d{5}$/D', $order->external_order_ref)) {
            return null;
        }

        return $this->client->accountKey($order);
    }

    public function matches(Order $order, MarketplaceDispatch $record): bool
    {
        return $record->channel === $order->order_channel && $record->external_ref === $order->external_order_ref
            && $record->simulated === $this->simulated($order) && $record->account_key === $this->account($order);
    }

    /** No network calls. The product, physical size and stock holds must agree. */
    public function local(Order $order, bool $booked = false, bool $collected = false): array
    {
        DispatchBlocked::unless(in_array($order->order_channel, ChannelDrafts::MARKETPLACES, true)
            && $order->fulfilment_owner === 'seller', 'The marketplace manages delivery. No Midia shipment is required.');
        DispatchBlocked::unless($order->status === 'processing', 'Only orders in Processing can be dispatched.');
        DispatchBlocked::unless($order->payment_status === 'paid' && $order->refunded_amount !== null
            && (float) $order->refunded_amount === 0.0 && ! $order->stripe_payment_intent_id && ! $order->customer_id
            && ! $order->bank_transfer_details && ! $order->channel_exception && ! $order->isClickAndCollect(),
            'Check payment, cancellation requests and fulfilment holds in the seller portal.');
        DispatchBlocked::unless($collected || $order->ship_by?->isFuture() === true, 'Check the dispatch deadline in the seller portal.');
        DispatchBlocked::unless(! $order->tracking_acknowledgement && ! $order->shipping_provider && ! $order->shipping_shipment_id
            && ! $order->tracking_number && ! $order->shipping_status && ! $order->shipping_label_url
            && ! array_intersect(['shipments', 'booking_attempts', 'dpd_booking', 'selected_delivery_option', 'label_path'], array_keys($order->shipping_metadata ?? [])),
            'Check the existing shipment before taking any further action.');
        $account = $this->account($order);
        DispatchBlocked::unless((bool) $account, 'This seller account or shipping service is not enabled. Use the seller portal.');
        $simulated = $this->simulated($order);
        $order->loadMissing('items.product');
        $items = CatalogItem::whereIn('id', $order->items->pluck('catalog_item_id'))->whereNull('retired_at')->get()->keyBy('id');
        $lines = $quantities = $packing = [];
        foreach ($order->items as $row) {
            $item = $items->get($row->catalog_item_id);
            $quantity = (int) $row->quantity;
            DispatchBlocked::unless($item && $item->product_id === $row->product_id && $row->product?->active
                && filled($row->sku) && $row->sku === $item->sku && ! isset($lines[$row->sku])
                && $quantity > 0 && $quantity <= 100,
                'Check the product codes, quantities and selected sizes before booking.');
            // Catalogue selections store plain strings. The packing service
            // resolves each size from the checkout-style {value} shape.
            $selection = array_map(fn ($value) => ['value' => $value], $item->selection);
            $variant = ProductVariantResolver::resolveSelectedVariant($row->product, $selection);
            $snapshot = array_map(fn ($value) => is_array($value) ? $value['value'] ?? null : $value, $row->variant_details ?? []);
            DispatchBlocked::unless(! $row->product->variants || (($variant['item_id'] ?? null) === $item->id && $snapshot == $item->selection),
                'The selected size has changed. Check the order and product code.');
            foreach (['shipping_weight_kg', 'shipping_length_cm', 'shipping_width_cm', 'shipping_height_cm'] as $field) {
                $measurement = $variant[$field] ?? $row->product->$field;
                DispatchBlocked::unless(is_numeric($measurement) && (float) $measurement > 0, 'Check the product measurements before booking.');
            }
            $packing[] = ['product_id' => $item->product_id, 'quantity' => $quantity, 'selected_variants' => $selection];
            $lines[$row->sku] = ['sku' => $row->sku, 'quantity' => $quantity, 'item' => $item->id];
            $quantities[$item->id] = $quantity;
        }
        $holds = DB::table('inventory_holds')->where('order_id', $order->id)->where('status', 'ordered')->pluck('quantity', 'item_id')->all();
        DispatchBlocked::unless($lines && ($simulated ? ! $holds : $holds == $quantities), 'Stock reservations need review before dispatch.');
        if (! $booked) {
            DispatchBlocked::unless(! DB::table('marketplace_dispatches')->where(['channel' => $order->order_channel, 'external_ref' => $order->external_order_ref])->exists(),
                'This marketplace order already has a booking record.');
        }
        try {
            $plan = $this->builder->buildForCheckoutItems($packing);
        } catch (Throwable) {
            throw new DispatchBlocked('Check packed dimensions and weight for every size.');
        }
        DispatchBlocked::unless(count($plan['parcels']) === 1 && $plan['parcels'][0]['carrier'] === 'dpd',
            'Use the seller portal for freight, long items or multiple parcels.');
        ksort($lines);

        return compact('account', 'simulated', 'plan', 'lines') + ['hash' => ShippingManager::parcelSignature($plan['parcels'])];
    }

    /** Resolve provider line IDs and ephemeral recipient fields only on an authorised action. */
    public function verify(Order $order, array $local, bool $recipient, bool $collected = false): array
    {
        if ($local['simulated']) {
            $lines = array_map(fn ($line) => $line + ['id' => $line['item']], $local['lines']);

            return ['lines' => array_values($lines), 'address' => [], 'destination' => null];
        }
        $data = $this->client->read($order, $recipient);
        $amazon = $order->order_channel === 'amazon-uk';
        if ($amazon) {
            DispatchBlocked::unless(data_get($data, 'fulfillment.fulfilledBy') === 'MERCHANT'
                && data_get($data, 'fulfillment.fulfillmentStatus') === 'UNSHIPPED'
                && data_get($data, 'fulfillment.fulfillmentServiceLevel') === 'STANDARD'
                && empty($data['programs']) && empty($data['packages']) && empty($data['associatedOrders'])
                && empty($data['recipient']['deliveryPreference']),
                'Check Amazon fulfilment, delivery instructions and existing shipments in Seller Central.');
            if (! $collected) {
                $this->deadline(data_get($data, 'fulfillment.shipByWindow.latestDateTime'));
            }
            $remote = $data['orderItems'] ?? [];
        } else {
            $instructions = $data['fulfillmentStartInstructions'] ?? [];
            $step = $instructions[0] ?? [];
            DispatchBlocked::unless(($data['orderPaymentStatus'] ?? null) === 'PAID' && ($data['orderFulfillmentStatus'] ?? null) === 'NOT_STARTED'
                && data_get($data, 'cancelStatus.cancelState') === 'NONE_REQUESTED' && empty($data['cancelStatus']['cancelRequests'])
                && empty($data['paymentSummary']['refunds']) && empty($data['fulfillmentHrefs']) && empty($data['program'])
                && empty($data['buyerCheckoutNotes']) && count($instructions) === 1 && empty($step['ebaySupportedFulfillment'])
                && ($step['fulfillmentInstructionsType'] ?? null) === 'SHIP_TO' && empty($step['shippingStep']['shipToReferenceId'])
                && data_get($step, 'shippingStep.shippingServiceCode') === config('marketplaces.ebay-uk.service'),
                'Check eBay payment, delivery instructions, cancellations and existing shipments in Seller Hub.');
            $remote = $data['lineItems'] ?? [];
        }
        $lines = [];
        foreach ($remote as $row) {
            if ($amazon) {
                DispatchBlocked::unless(empty($row['cancellation']) && empty($row['programs']) && empty($row['fulfillment']['shipping'])
                    && data_get($row, 'fulfillment.quantityFulfilled', 0) === 0, 'Check Amazon cancellations and special shipping instructions.');
            } else {
                DispatchBlocked::unless(($row['purchaseMarketplaceId'] ?? null) === 'EBAY_GB'
                    && ($row['lineItemFulfillmentStatus'] ?? null) === 'NOT_STARTED' && empty($row['refunds'])
                    && empty($row['lineItemFulfillmentInstructions']['guaranteedDelivery']), 'Check the eBay delivery service and remaining quantities.');
                if (! $collected) {
                    $this->deadline(data_get($row, 'lineItemFulfillmentInstructions.shipByDate'));
                }
            }
            $sku = $amazon ? data_get($row, 'product.sellerSku') : ($row['sku'] ?? null);
            $id = $row[$amazon ? 'orderItemId' : 'lineItemId'] ?? null;
            $quantity = $row[$amazon ? 'quantityOrdered' : 'quantity'] ?? null;
            DispatchBlocked::unless(is_string($id) && filled($id) && ! in_array($id, array_column($lines, 'id'), true)
                && isset($local['lines'][$sku]) && ! isset($lines[$sku]) && $quantity === $local['lines'][$sku]['quantity'],
                'The marketplace items no longer match this order.');
            $lines[$sku] = $local['lines'][$sku] + ['id' => $id];
        }
        DispatchBlocked::unless(count($lines) === count($local['lines']), 'The marketplace has a different number of lines.');
        ksort($lines);
        $address = $recipient ? $this->address($data, $amazon) : [];
        $destination = $recipient ? hash_hmac('sha256', json_encode($address, JSON_THROW_ON_ERROR), config('app.key')) : null;

        return ['lines' => array_values($lines), 'address' => $address, 'destination' => $destination];
    }

    private function deadline(?string $deadline): void
    {
        DispatchBlocked::unless(filled($deadline) && CarbonImmutable::parse($deadline)->isFuture(), 'Check the current ship-by date in the seller portal.');
    }

    private function address(array $data, bool $amazon): array
    {
        $target = $amazon ? data_get($data, 'recipient.deliveryAddress') : data_get($data, 'fulfillmentStartInstructions.0.shippingStep.shipTo');
        $address = $amazon ? $target : ($target['contactAddress'] ?? null);
        $name = $target[$amazon ? 'name' : 'fullName'] ?? null;
        DispatchBlocked::unless(filled($name) && ($address['countryCode'] ?? null) === 'GB' && filled($address['postalCode'] ?? null)
            && filled($address['addressLine1'] ?? null) && filled($address['city'] ?? null) && empty($address['addressLine3']),
            'A complete UK delivery address is unavailable. Use the seller portal.');

        return [
            'customer_name' => $name, 'shipping_country' => 'GB',
            'shipping_address_line1' => $address['addressLine1'], 'shipping_address_line2' => $address['addressLine2'] ?? '',
            'shipping_city' => $address['city'], 'shipping_postcode' => $address['postalCode'],
            'shipping_county' => $address[$amazon ? 'districtOrCounty' : 'county'] ?? '',
            'customer_phone' => $amazon ? ($address['phone'] ?? null) : data_get($target, 'primaryPhone.phoneNumber'),
            'customer_email' => $amazon ? null : ($target['email'] ?? null),
        ];
    }
}
