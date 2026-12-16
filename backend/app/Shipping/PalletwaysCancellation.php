<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PalletwaysCancellation
{
    /**
     * Derive the warning from the current order, including cancellations that
     * arrive through customer requests, bank refunds or Stripe webhooks.
     */
    public static function forOrder(Order $order): ?array
    {
        if ($order->status !== 'cancelled' && ! in_array($order->payment_status, ['manual_refund_pending', 'refunded'], true)) {
            return null;
        }
        $metadata = $order->shipping_metadata ?? [];
        if (($metadata['mode'] ?? $metadata['selected_delivery_option']['mode'] ?? '') === 'mock' || $order->isClickAndCollect()) {
            return null;
        }

        $booking = $metadata['palletways_booking'] ?? [];
        $shipments = array_filter((array) ($metadata['shipments'] ?? []), static fn ($shipment) => strtolower((string) ($shipment['provider'] ?? $shipment['carrier'] ?? '')) === 'palletways');
        // An interrupted submission may only have a customer reference. A
        // rejected submission has no job to cancel even if its reference remains.
        if (! $shipments && ($metadata['booking_attempts']['palletways'] ?? '') !== 'rejected') {
            if (in_array($booking['state'] ?? '', ['draft', 'confirmed', 'pending'], true)) {
                $shipments[] = [
                    'shipment_id' => $booking['shipment_id'] ?? null,
                    'consignment_reference' => $booking['reference'] ?? null,
                    'status' => $order->shipping_provider === 'palletways' ? $order->shipping_status : null,
                    'requires_confirmation' => $booking['state'] === 'draft',
                    'uncertain' => $booking['state'] === 'pending',
                ];
            } elseif ($order->shipping_provider === 'palletways' && $order->shipping_shipment_id) {
                $shipments[] = ['shipment_id' => $order->shipping_shipment_id, 'status' => $order->shipping_status];
            }
        }

        $consignments = [];
        foreach ($shipments as $shipment) {
            if (in_array($shipment['status'] ?? $order->shipping_status, ['voided', 'delivered', 'return_to_sender'], true)) {
                continue;
            }
            $id = (string) ($shipment['shipment_id'] ?? '');
            $matchingBooking = $id !== '' && $id === (string) ($booking['shipment_id'] ?? '') ? $booking : [];
            $reference = (string) ($shipment['consignment_reference'] ?? $matchingBooking['reference'] ?? $id);
            if ($reference === '') {
                continue;
            }
            // One consignment can contain several pallets sharing the same ID.
            $consignments[$id ?: $reference] = [
                'reference' => $reference,
                'draft' => empty($matchingBooking['pending_action']) && ($shipment['requires_confirmation'] ?? (($matchingBooking['state'] ?? '') === 'draft')) && empty($shipment['tracking_number']),
                'uncertain' => ! empty($shipment['uncertain']) || ! empty($matchingBooking['pending_action']),
            ];
        }
        if (! $consignments) {
            return null;
        }

        ksort($consignments);
        $token = hash('sha256', json_encode([$order->id, $consignments], JSON_THROW_ON_ERROR));
        $record = $metadata['palletways_cancellation'] ?? [];
        $required = ($record['token'] ?? null) !== $token;

        return [
            'required' => $required,
            'token' => $token,
            'consignments' => array_values($consignments),
            'response' => $required ? null : $record['response'],
            'recorded_at' => $required ? null : $record['recorded_at'],
        ];
    }

    /** Save evidence of external cancellation without changing carrier or refund state. */
    public function record(Order $order, string $token, string $response, int $adminId): Order
    {
        return Cache::lock('carrier-booking:'.$order->id, 60)->block(1, function () use ($order, $token, $response, $adminId) {
            return DB::transaction(function () use ($order, $token, $response, $adminId) {
                $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
                $task = self::forOrder($locked);
                if (! $task || ! $task['required'] || ! hash_equals($task['token'], $token)) {
                    throw new ConflictHttpException('The Palletways cancellation has changed. Refresh the order before recording a response.');
                }

                $metadata = $locked->shipping_metadata;
                $metadata['palletways_cancellation'] = [
                    'token' => $token,
                    'response' => $response,
                    'recorded_at' => now()->toIso8601String(),
                    'admin_id' => $adminId,
                ];
                $locked->update(['shipping_metadata' => $metadata]);

                return $locked;
            }, 3);
        });
    }
}
