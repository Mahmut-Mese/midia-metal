<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcileTuffnellsConsignment;
use App\Shipping\TuffnellsGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class TuffnellsWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('services.shipping.carriers.tuffnells.webhook_secret');
        if ($secret === '' || ! config('services.shipping.carriers.tuffnells.enabled')) {
            return response()->json(['message' => 'Webhook not configured.'], 503);
        }

        $body = $request->getContent();
        $signature = (string) $request->header('Tuffnells-Signature');
        if (! hash_equals(hash_hmac('sha256', $body, $secret), strtolower($signature))) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }
        $event = (string) $request->header('Tuffnells-Event');
        if ($event === 'ping' || $event === 'claim.updated') {
            return response()->json(['received' => true]);
        }
        if (! str_starts_with($event, 'consignment.')) {
            return response()->json(['message' => 'Missing consignment event.'], 400);
        }

        // Only identifiers enter the queue. Status, labels and payment are checked against the live account.
        $payload = json_decode($body, true);
        $consignment = $payload['consignment'] ?? $payload['data']['consignment'] ?? $payload['data'] ?? $payload;
        $number = $consignment['trackingNumber'] ?? $consignment['id'] ?? null;
        if (! is_array($consignment) || ! is_string($number) || ! TuffnellsGateway::validTrackingNumber($number)) {
            return response()->json(['message' => 'Missing or invalid consignment details.'], 422);
        }

        try {
            $reference = TuffnellsGateway::orderReference($consignment);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        try {
            ReconcileTuffnellsConsignment::dispatch($number, $reference);
        } catch (Throwable) {
            return response()->json(['message' => 'Please retry this event.'], 503);
        }

        return response()->json(['received' => true], 202);
    }
}
