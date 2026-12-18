<?php

namespace App\Shipping;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Only manage the outstanding consignment already attached to this order. */
final class PalletwaysDraft
{
    public function __construct(private DirectCarrierGateway $router, private PalletwaysGateway $carrier) {}

    public function details(Order $order): ?array
    {
        $meta = $order->shipping_metadata ?? [];
        $booking = $meta['palletways_booking'] ?? [];
        $quote = $meta['selected_delivery_option'] ?? [];
        if (($booking['state'] ?? '') !== 'draft' || $order->isClickAndCollect()
            || ($meta['mode'] ?? '') !== 'live' || ($quote['mode'] ?? '') !== 'live'
            || ($quote['provider'] ?? '') !== $this->router->provider()
            || ($meta['environment'] ?? '') !== ($quote['environment'] ?? null)
            || ! $this->router->matchesAccountEnvironment($quote)
            || ! $this->router->hasSavedPalletwaysBooking($meta)) {
            return null;
        }
        $records = collect($meta['shipments'])->where('provider', 'palletways');
        if (! $records->every(fn ($row) => ($row['requires_confirmation'] ?? false) === true
            && empty($row['tracking_number']) && ($row['status'] ?? '') === 'pre_transit')) {
            return null;
        }
        $pending = $booking['pending_action'] ?? null;
        $missing = ! empty($booking['missing']);
        $enabled = config('services.shipping.carriers.palletways.booking_enabled', false) && ! $missing;
        $outstanding = $pending === 'delete' && ($booking['delete_verification'] ?? null) === 'outstanding';
        $pallets = $quote['carrier_options']['palletways']['pallets'] ?? [];

        return [
            'reference' => $booking['reference'],
            'pending_action' => $pending,
            'delete_verification' => $pending === 'delete'
                ? ($missing ? 'missing' : ($booking['delete_verification'] ?? 'unverified')) : null,
            'missing' => $missing,
            'can_confirm' => $enabled && ! $pending && config('services.shipping.carriers.palletways.confirm_bookings', false)
                && PalletwaysGateway::canBook($order),
            'can_delete' => $enabled && (! $pending || $outstanding),
            // Each request appends to the history. A stale click cannot delete again
            // even if Palletways immediately reports the same draft as outstanding.
            'delete_version' => $enabled && $outstanding ? count($meta['palletways_history'] ?? []) : null,
            'weight_kg' => (int) ceil(array_sum(array_column($pallets, 'weight_kg'))),
            'lifts' => $records->count(),
            'units' => array_count_values(array_column($pallets, 'type')),
        ];
    }

    public function run(Order $order, string $reference, string $action, int $actor, ?int $deleteVersion = null): string
    {
        return Cache::lock('carrier-booking:'.$order->id, 180)->block(1, function () use ($order, $reference, $action, $actor, $deleteVersion) {
            $draft = $this->check($order, $reference, $action, $deleteVersion);
            $booking = $order->shipping_metadata['palletways_booking'];
            $id = (string) $booking['shipment_id'];
            try {
                $status = $this->carrier->draftStatus($id, $reference, $order->order_number);
            } catch (RuntimeException $exception) {
                // A failed lookup supersedes any earlier NOT SENT verification.
                if ($draft['delete_version'] !== null) {
                    $meta = $order->refresh()->shipping_metadata;
                    unset($meta['palletways_booking']['delete_verification']);
                    $order->update(['shipping_metadata' => $meta]);
                }
                throw $exception;
            }
            if ($action === 'check' || $status['state'] !== 'draft') {
                return $this->reconcile($order, $status, $actor);
            }

            if ($action === 'confirm') {
                $this->verifyLoad($status, $draft);
            }
            // Re-read payment and order state after the network lookup. Persist the
            // intent first so timeouts and repeat clicks cannot submit twice.
            $this->check($order, $reference, $action, $deleteVersion);
            $meta = $order->shipping_metadata;
            if ((string) $meta['palletways_booking']['shipment_id'] !== $id) {
                throw new ConflictHttpException('The Palletways consignment has changed. Reload this order.');
            }
            unset($meta['palletways_booking']['acknowledged'], $meta['palletways_booking']['delete_verification']);
            $meta['palletways_booking']['pending_action'] = $action;
            $meta['palletways_history'][] = $this->event($booking, $action.'_requested', $actor);
            $requestIndex = array_key_last($meta['palletways_history']);
            $order->update(['shipping_metadata' => $meta]);

            try {
                $receipt = $this->carrier->changeDraft($id, $action);
            } catch (ShippingQuoteException $exception) {
                $receipt = ['acknowledged' => false, 'failure' => $exception->reason];
            }
            $meta = $order->refresh()->shipping_metadata;
            $meta['palletways_history'][$requestIndex]['response'] = $receipt;
            $meta['palletways_booking']['acknowledged'] = $receipt['acknowledged'];
            $order->update(['shipping_metadata' => $meta]);
            if (! $receipt['acknowledged']) {
                return 'pending';
            }
            try {
                $status = $this->carrier->draftStatus($id, $reference, $order->order_number);
            } catch (RuntimeException) {
                return 'pending';
            }

            return $this->reconcile($order, $status, $actor);
        });
    }

    private function check(Order $order, string $reference, string $action, ?int $deleteVersion): array
    {
        $draft = $this->details($order->refresh());
        if (! $draft || ! hash_equals($draft['reference'], $reference)) {
            throw new ConflictHttpException('The draft or carrier account has changed. Reload this order.');
        }
        if ($action !== 'check' && empty($draft['can_'.$action])) {
            throw new ConflictHttpException('This draft action is unavailable. Check the payment and current Palletways status.');
        }
        if ($action === 'delete' && $draft['delete_version'] !== $deleteVersion) {
            throw new ConflictHttpException('This deletion request is out of date. Check the current Palletways status.');
        }

        return $draft;
    }

    private function verifyLoad(array $status, array $draft): void
    {
        $units = [];
        foreach (explode('|', (string) $status['units']) as $entry) {
            if (! preg_match('/^([A-Z]+)-([1-9]\d*)$/', trim($entry), $parts)) {
                throw new RuntimeException('Check the pallet types in Pallet Connect before dispatch.');
            }
            $units[$parts[1]] = ($units[$parts[1]] ?? 0) + (int) $parts[2];
        }
        if (! $units || $units != $draft['units'] || ! is_numeric($status['weight'])
            || (float) $status['weight'] !== (float) $draft['weight_kg']
            || (string) $status['lifts'] !== (string) $draft['lifts']) {
            throw new RuntimeException('Pallet count, type or weight differs from the order. Review the draft in Pallet Connect before dispatch.');
        }
    }

    private function event(array $booking, string $event, int $actor): array
    {
        return ['reference' => $booking['reference'], 'shipment_id' => $booking['shipment_id'],
            'event' => $event, 'admin_id' => $actor, 'at' => now()->toIso8601String()];
    }

    private function reconcile(Order $order, array $status, int $actor): string
    {
        $meta = $order->refresh()->shipping_metadata;
        $booking = $meta['palletways_booking'];
        $state = $status['state'];
        // Even a successful delete request plus an empty lookup is inconclusive.
        // Only a verified deletion of this order can release its booking lock.
        if ($state === 'draft' || $state === 'missing') {
            $missing = $state === 'missing';
            $meta['palletways_booking']['missing'] = $missing;
            if (($booking['pending_action'] ?? null) === 'delete') {
                $meta['palletways_booking']['delete_verification'] = $missing ? 'missing' : 'outstanding';
            }
            if ($booking !== $meta['palletways_booking']) {
                $order->update(['shipping_metadata' => $meta]);
            }

            return isset($booking['pending_action']) ? 'pending' : $state;
        }

        if ($state === 'confirmed') {
            $meta['palletways_history'][] = $this->event($booking, $state, $actor);
            $meta['palletways_booking']['state'] = 'confirmed';
            unset($meta['palletways_booking']['pending_action'], $meta['palletways_booking']['acknowledged'],
                $meta['palletways_booking']['missing'], $meta['palletways_booking']['delete_verification']);
            foreach ($meta['shipments'] as &$record) {
                if (($record['provider'] ?? '') === 'palletways') {
                    $record['requires_confirmation'] = false;
                    if (! empty($status['tracking'])) {
                        $record['tracking_number'] = $status['tracking'];
                    }
                }
            }
            unset($record);
            $order->update(['shipping_metadata' => $meta, 'tracking_number' => $meta['shipments'][0]['tracking_number'] ?? null]);

            return $state;
        }
        if ($state !== 'deleted') {
            throw new RuntimeException('Check the consignment in Pallet Connect.');
        }

        // Keep other carriers, the paid quote and the order intact. A replacement
        // requires a new explicit booking action after this verified deletion.
        $meta['palletways_history'][] = $this->event($booking, $state, $actor) + ['verified' => true];
        $meta['shipments'] = array_values(array_filter($meta['shipments'], fn ($r) => $r['provider'] !== 'palletways'));
        unset($meta['palletways_booking'], $meta['booking_attempts']['palletways'], $meta['carrier_metadata']['palletways'],
            $meta['label_path'], $meta['label_disk'], $meta['tracking_detail']);
        $first = $meta['shipments'][0] ?? [];
        $order->update([
            'shipping_metadata' => $meta,
            'shipping_shipment_id' => $first['shipment_id'] ?? null,
            'tracking_number' => $first['tracking_number'] ?? null,
            'shipping_tracking_url' => $first['tracking_url'] ?? null,
            'shipping_label_url' => $first['label_url'] ?? null,
            'shipping_status' => $first ? 'pre_transit' : 'voided',
        ]);

        return $state;
    }
}
