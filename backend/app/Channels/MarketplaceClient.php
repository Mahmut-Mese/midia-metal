<?php

namespace App\Channels;

use App\Models\AdminUser;
use App\Models\MarketplaceDispatch;
use App\Models\Order;
use App\Security\AdminAudit;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** UK seller APIs only. No redirects, automatic POST retries or raw error logs. */
class MarketplaceClient
{
    public const AMAZON = 'https://sellingpartnerapi-eu.amazon.com';

    private const EBAY = 'https://api.ebay.com/sell/fulfillment/v1/order/';

    public const UK = 'A1F83G8C2ARO7P';

    public function accountKey(Order $order): ?string
    {
        $channel = $order->order_channel;
        $settings = config("marketplaces.$channel");
        if (! app()->environment('production') || ! in_array($channel, ChannelDrafts::MARKETPLACES, true)
            || ($settings['enabled'] ?? false) !== true || config('services.shipping.mock')
            || rtrim((string) config('services.shipping.carriers.dpd.base_url'), '/') !== 'https://api.customers.dpd.co.uk'
            || ! config('services.shipping.carriers.dpd.key') || ! config('services.shipping.carriers.dpd.secret')) {
            return null;
        }
        foreach (['seller', 'client_id', 'client_secret', 'refresh_token', 'service', 'carrier_code'] as $field) {
            if (blank($settings[$field] ?? null)) {
                return null;
            }
        }
        if (data_get($order->shipping_metadata, 'marketplace.seller') !== $settings['seller']
            || data_get($order->shipping_metadata, 'marketplace.service') !== $settings['service']
            || data_get($order->shipping_metadata, 'marketplace.programme') !== 'seller_standard'
            || ! preg_match('/^[a-z0-9 _-]{1,32}$/iD', $settings['carrier_code'])) {
            return null;
        }

        return hash('sha256', implode('|', [$channel, $settings['seller'], $settings['client_id'], $settings['service'], $settings['carrier_code'],
            trim((string) config('services.shipping.carriers.dpd.key'))]));
    }

    private function request(Order $order): PendingRequest
    {
        if (! $this->accountKey($order)) {
            throw new DispatchBlocked('Seller shipping is disabled for this order.');
        }

        return self::authorisedRequest($order->order_channel, config('marketplaces.'.$order->order_channel));
    }

    /** @internal Share only the OAuth exchange. Dispatch still requires accountKey() above. */
    public static function authorisedRequest(string $channel, #[\SensitiveParameter] array $settings, bool $probe = false): PendingRequest
    {
        DispatchBlocked::unless(in_array($channel, ChannelDrafts::MARKETPLACES, true), 'Unsupported marketplace.');
        $amazon = $channel === 'amazon-uk';
        $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(12);
        $auth = (clone $http)->asForm();
        $body = ['grant_type' => 'refresh_token', 'refresh_token' => $settings['refresh_token']];
        if ($amazon) {
            $response = $auth->post('https://api.amazon.com/auth/o2/token', $body + [
                'client_id' => $settings['client_id'], 'client_secret' => $settings['client_secret'],
            ]);
        } else {
            if ($probe) {
                $body['scope'] = 'https://api.ebay.com/oauth/api_scope/commerce.identity.readonly https://api.ebay.com/oauth/api_scope/sell.account.readonly';
            }
            $response = $auth->withBasicAuth($settings['client_id'], $settings['client_secret'])
                ->post('https://api.ebay.com/identity/v1/oauth2/token', $body);
        }
        $token = $response->json('access_token');
        if (! $response->ok() || ! is_string($token) || blank($token)) {
            throw new DispatchBlocked('Seller authorisation failed. Check the connected account.');
        }

        return $amazon
            ? $http->withHeaders(['x-amz-access-token' => $token, 'x-amz-date' => now('UTC')->format('Ymd\THis\Z'), 'User-Agent' => 'MidiaMetal/1.0 (Language=PHP/8.3)'])
            : $http->withToken($token)->withHeaders(['X-EBAY-C-MARKETPLACE-ID' => 'EBAY_GB']);
    }

    public function read(Order $order, bool $recipient, bool $buyer = false): array
    {
        $id = rawurlencode($order->external_order_ref);
        $amazon = $order->order_channel === 'amazon-uk';
        $response = $amazon
            ? $this->request($order)->get(self::AMAZON.'/orders/2026-01-01/orders/'.$id, [
                'includedData' => 'FULFILLMENT,CANCELLATION,PACKAGES'.($recipient ? ',RECIPIENT' : '').($buyer ? ',BUYER' : ''),
            ])
            : $this->request($order)->get(self::EBAY.$id);
        $data = $amazon ? $response->json('order') : $response->json();
        DispatchBlocked::unless($response->ok() && ($data['orderId'] ?? null) === $order->external_order_ref
            && ($amazon ? data_get($data, 'salesChannel.marketplaceId') === self::UK
                : ($data['sellerId'] ?? null) === config('marketplaces.ebay-uk.seller')),
            'Unable to verify the UK seller order. Check the seller portal.');

        if ($amazon && ($recipient || $buyer)) {
            // Scheduled recipient checks have no staff actor. Never include a seller reference or response.
            $actor = Auth::user();
            $event = match (true) {
                $buyer && $recipient => 'amazon.buyer_recipient_read',
                $buyer => 'amazon.buyer_read',
                default => 'amazon.recipient_read',
            };
            AdminAudit::record($event, $actor instanceof AdminUser ? (int) $actor->getKey() : null, [
                'order_id' => (int) $order->getKey(),
            ]);
        }

        return $data;
    }

    public function send(Order $order, MarketplaceDispatch $dispatch): string
    {
        $id = rawurlencode($order->external_order_ref);
        $date = $dispatch->handed_over_at->copy()->utc()->format('Y-m-d\TH:i:s\Z');
        if ($order->order_channel === 'amazon-uk') {
            $response = $this->request($order)->post(self::AMAZON.'/orders/v0/orders/'.$id.'/shipmentConfirmation', [
                'marketplaceId' => self::UK,
                'packageDetail' => [
                    'packageReferenceId' => (string) $order->id,
                    'carrierCode' => $dispatch->carrier_code, 'shippingMethod' => 'DPD weekday delivery',
                    'trackingNumber' => $dispatch->tracking, 'shipDate' => $date,
                    'orderItems' => $this->providerLines($dispatch, 'orderItemId'),
                ],
            ]);
            if ($response->status() === 204) {
                return (string) $order->id;
            }
        } else {
            $url = self::EBAY.$id.'/shipping_fulfillment';
            $response = $this->request($order)->post($url, [
                'lineItems' => $this->providerLines($dispatch, 'lineItemId'), 'shippedDate' => $date,
                'shippingCarrierCode' => $dispatch->carrier_code, 'trackingNumber' => $dispatch->tracking,
            ]);
            if ($response->status() === 201 && preg_match('~^'.preg_quote($url, '~').'/([a-zA-Z0-9_-]{1,128})$~D', (string) $response->header('Location'), $match)) {
                return $match[1];
            }
        }
        throw new RuntimeException('Tracking has not been acknowledged.');
    }

    private function providerLines(MarketplaceDispatch $dispatch, string $key): array
    {
        return array_map(fn ($line) => [$key => $line['id'], 'quantity' => $line['quantity']], $dispatch->lines);
    }

    /** Reconcile an ambiguous POST with a read. Never post again automatically. */
    public function receipt(Order $order, MarketplaceDispatch $dispatch): ?string
    {
        $amazon = $order->order_channel === 'amazon-uk';
        if ($amazon) {
            $packages = $this->read($order, false)['packages'] ?? [];
        } else {
            $response = $this->request($order)->get(self::EBAY.rawurlencode($order->external_order_ref).'/shipping_fulfillment');
            $packages = $response->ok() ? $response->json('fulfillments', []) : [];
        }
        if (count($packages) !== 1) {
            return null;
        }
        $pkg = $packages[0];
        $key = $amazon ? 'orderItemId' : 'lineItemId';
        $tracking = $pkg[$amazon ? 'trackingNumber' : 'shipmentTrackingNumber'] ?? null;
        $items = $pkg[$amazon ? 'packageItems' : 'lineItems'] ?? [];
        $receipt = (string) ($pkg[$amazon ? 'packageReferenceId' : 'fulfillmentId'] ?? '');
        if ($tracking !== $dispatch->tracking || ! preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $receipt)
            || ($amazon && ($receipt !== (string) $order->id || ! in_array(data_get($pkg, 'packageStatus.status'), ['SHIPPED', 'IN_TRANSIT', 'DELIVERED'], true)))
            || (! $amazon && ($pkg['shippingCarrierCode'] ?? null) !== $dispatch->carrier_code)
            || count($items) !== count($dispatch->lines)) {
            return null;
        }
        $quantities = fn ($rows) => collect($rows)->pluck('quantity', $key)->sortKeys()->all();

        return $quantities($items) === $quantities($this->providerLines($dispatch, $key)) ? $receipt : null;
    }
}
