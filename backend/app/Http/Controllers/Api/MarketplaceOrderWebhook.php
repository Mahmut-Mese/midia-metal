<?php

namespace App\Http\Controllers\Api;

use App\Channels\EbayOrderSignature;
use App\Channels\MarketplaceClient;
use App\Channels\MarketplaceOrderSync;
use App\Channels\StockSync;
use Illuminate\Http\Request;
use Throwable;

final class MarketplaceOrderWebhook
{
    public function __construct(private MarketplaceOrderSync $sync) {}

    private function ebayToken(): string
    {
        $token = (string) config('order_sync.ebay_verification_token');
        abort_unless($this->sync->enabled('ebay-uk') && preg_match('/^[\w-]{32,80}$/D', $token)
            && filled(config('marketplaces.ebay-uk.seller')), 404);

        return $token;
    }

    public function challenge(Request $request)
    {
        $token = $this->ebayToken();
        $code = $request->query('challenge_code');
        abort_unless(is_string($code) && filled($code) && strlen($code) <= 512, 400);
        $endpoint = rtrim(config('app.url'), '/').'/api/webhooks/orders/ebay-uk';

        return response()->json(['challengeResponse' => hash('sha256', $code.$token.$endpoint)]);
    }

    public function ebay(Request $request, EbayOrderSignature $signature)
    {
        $this->ebayToken();
        $body = $request->getContent();
        abort_if(strlen($body) > 262144, 413);
        try {
            $valid = $signature->valid($body, (string) $request->header('X-EBAY-SIGNATURE'));
        } catch (Throwable) {
            abort(503);
        }
        abort_unless($valid, 401);
        $message = json_decode($body, true, 32);
        $topic = data_get($message, 'metadata.topic');
        $event = data_get($message, 'notification.notificationId');
        $data = data_get($message, 'notification.data');
        if ($topic === 'ORDER_CONFIRMATION') {
            $user = data_get($data, 'user');
            $ids = [data_get($data, 'order.orderId')];
        } elseif ($topic === 'ORDER_CANCELLATION_ACTIVITY') {
            $user = data_get($data, 'orderCancellation.seller');
            $ids = data_get($data, 'orderCancellation.cancellationLineItems.*.orderId');
        } else {
            abort(400);
        }
        abort_unless(in_array(config('marketplaces.ebay-uk.seller'), [$user['userId'] ?? null, $user['username'] ?? null], true), 403);
        abort_unless(is_string($event) && filled($event) && strlen($event) <= 255 && is_array($ids) && count($ids), 400);
        foreach ($ids as $id) {
            abort_unless(is_string($id) && preg_match('/^\d{2}-\d{5}-\d{5}$/D', $id), 400);
        }
        foreach (array_unique($ids) as $id) {
            StockSync::receive('ebay-uk', $event.'|'.$id, $id);
        }

        return response()->noContent(200);
    }

    public function amazon(Request $request)
    {
        $secret = (string) config('order_sync.amazon_event_secret');
        abort_unless($this->sync->enabled('amazon-uk') && strlen($secret) >= 32 && filled(config('marketplaces.amazon-uk.seller')), 404);
        $body = $request->getContent();
        abort_if(strlen($body) > 4096, 413);
        $timestamp = (string) $request->header('X-Midia-Timestamp');
        abort_unless(ctype_digit($timestamp) && abs(now()->timestamp - (int) $timestamp) <= 300
            && hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), (string) $request->header('X-Midia-Signature')), 401);
        $data = json_decode($body, true, 4);
        abort_unless(($data['seller'] ?? null) === config('marketplaces.amazon-uk.seller')
            && ($data['market'] ?? null) === MarketplaceClient::UK, 403);
        abort_unless(is_string($data['order'] ?? null) && preg_match('/^\d{3}-\d{7}-\d{7}$/D', $data['order'])
            && is_string($data['notification'] ?? null) && filled($data['notification']) && strlen($data['notification']) <= 255, 400);
        StockSync::receive('amazon-uk', $data['notification'], $data['order']);

        return response()->noContent();
    }
}
