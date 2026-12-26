<?php

namespace App\Channels;

use App\Models\Order;

/** A read-only projection for one open admin order. Never persist the seller response. */
final class MarketplaceCustomer
{
    public function __construct(private MarketplaceParcel $parcel, private MarketplaceClient $client) {}

    public function detail(Order $order): array
    {
        $practice = in_array($order->order_channel, ChannelDrafts::MARKETPLACES, true)
            && $this->parcel->practiceOrder($order);

        return [
            'can_load_marketplace_customer' => $this->canLoad($order),
            'marketplace_customer' => $practice ? [
                'name' => $this->text($order->customer_name),
                'email' => $this->text($order->customer_email),
                'phone' => $this->text($order->customer_phone),
                'shipping_address' => $this->text($order->shipping_address),
                'notes' => $this->text($order->notes),
            ] : null,
        ];
    }

    public function canLoad(Order $order): bool
    {
        return app()->environment('production') && $order->status === 'processing'
            && $order->payment_status === 'paid' && $order->refunded_amount !== null
            && (float) $order->refunded_amount === 0.0 && ! $order->channel_exception
            && ! $order->customer_id && ! $order->stripe_payment_intent_id && ! $order->bank_transfer_details
            && ! $order->isClickAndCollect() && ! $order->tracking_acknowledgement
            && $this->parcel->account($order) !== null;
    }

    public function fetch(Order $order): array
    {
        DispatchBlocked::unless($this->canLoad($order), 'Customer details are unavailable.');
        $data = $this->client->read($order, recipient: true, buyer: true);
        $current = $order->fresh();
        DispatchBlocked::unless($current && $this->canLoad($current)
            && $current->order_channel === $order->order_channel && $current->external_order_ref === $order->external_order_ref,
            'This order has changed.');

        if ($order->order_channel === 'amazon-uk') {
            DispatchBlocked::unless(data_get($data, 'fulfillment.fulfilledBy') === 'MERCHANT'
                && data_get($data, 'fulfillment.fulfillmentStatus') === 'UNSHIPPED'
                && ! collect($data['orderItems'] ?? [])->contains(fn ($line) => filled(data_get($line, 'cancellation'))),
                'Check this order in Seller Central.');
            $address = data_get($data, 'recipient.deliveryAddress', []);
            $recipient = $this->text($address['name'] ?? null);
            $name = $this->text(data_get($data, 'buyer.buyerName')) ?? $recipient;

            return [
                'name' => $name,
                'email' => $this->text(data_get($data, 'buyer.buyerEmail')),
                'phone' => $this->text($address['phone'] ?? null),
                'shipping_address' => $this->address($address, $recipient !== $name ? $recipient : null),
                'notes' => null,
            ];
        }

        $steps = $data['fulfillmentStartInstructions'] ?? [];
        $lines = collect($data['lineItems'] ?? []);
        DispatchBlocked::unless(($data['orderPaymentStatus'] ?? null) === 'PAID'
            && ($data['orderFulfillmentStatus'] ?? null) === 'NOT_STARTED'
            && data_get($data, 'cancelStatus.cancelState') === 'NONE_REQUESTED'
            && empty($data['cancelStatus']['cancelRequests']) && empty($data['paymentSummary']['refunds'])
            && $lines->isNotEmpty() && $lines->every(fn ($line) => data_get($line, 'purchaseMarketplaceId') === 'EBAY_GB')
            && count($steps) === 1 && data_get($steps, '0.fulfillmentInstructionsType') === 'SHIP_TO'
            && empty($steps[0]['ebaySupportedFulfillment']), 'Check this order in Seller Hub.');
        $contact = data_get($steps, '0.shippingStep.shipTo', []);

        return [
            'name' => $this->text($contact['fullName'] ?? null),
            'email' => $this->text($contact['email'] ?? null),
            'phone' => $this->text(data_get($contact, 'primaryPhone.phoneNumber')),
            'shipping_address' => $this->address($contact['contactAddress'] ?? []),
            'notes' => $this->text($data['buyerCheckoutNotes'] ?? null),
        ];
    }

    private function address(?array $address, ?string $recipient = null): ?string
    {
        if (! $this->text($address['addressLine1'] ?? null)) {
            return null;
        }
        $parts = [$recipient];
        foreach (['addressLine1', 'addressLine2', 'addressLine3', 'city', 'districtOrCounty', 'county',
            'stateOrProvince', 'postalCode', 'countryCode'] as $key) {
            $parts[] = $this->text($address[$key] ?? null);
        }

        return implode(', ', array_filter($parts, fn ($value) => $value !== null));
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
