<?php

namespace App\Channels;

use App\Inventory\InventoryReservations;
use App\Models\MarketplaceDispatch;
use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\DpdGateway;
use App\Shipping\ShippingManager;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Single-parcel dispatch. A carrier booking and a seller acknowledgement
 * are different irreversible actions, each claimed durably before network I/O. */
final class MarketplaceShipping
{
    public function __construct(
        private MarketplaceParcel $parcel,
        private MarketplaceClient $client,
        private ShippingManager $shipping,
    ) {}

    public function summary(Order $order): array
    {
        $dispatch = MarketplaceDispatch::find($order->id);
        $state = $dispatch?->state ?? 'ready';
        $simulated = $this->parcel->simulated($order);
        $summary = ['state' => $state, 'simulated' => $simulated, 'tracking' => null, 'message' => null];
        try {
            if ($dispatch) {
                $this->sameAccount($order, $dispatch);
                $summary['tracking'] = $dispatch->tracking;
            }
            if ($state === 'ready' || $state === 'labelled') {
                $local = $this->parcel->local($order, (bool) $dispatch);
                if ($dispatch) {
                    $this->validLabel($dispatch, $local);
                }
                $summary['parcel'] = collect($local['plan']['parcels'][0])->only(['length', 'width', 'height', 'weight'])->all();
            }
            if ($state === 'booking' && $dispatch->updated_at->lt(now()->subMinutes(5))) {
                $summary['state'] = 'booking_review';
            }
        } catch (DispatchBlocked $e) {
            $summary['state'] = 'blocked';
            $summary['message'] = $e->getMessage();
        }

        return $summary;
    }

    private function sameAccount(Order $order, MarketplaceDispatch $dispatch): void
    {
        DispatchBlocked::unless($this->parcel->matches($order, $dispatch),
            'The order or seller account has changed. Check the seller portal.');
    }

    private function validLabel(MarketplaceDispatch $dispatch, array $local, bool $collected = false): void
    {
        $snapshot = collect($dispatch->lines)->keyBy('sku')->map(fn ($line) => collect($line)->except('id')->all())->all();
        DispatchBlocked::unless($dispatch->state === 'labelled' && $dispatch->parcel_hash === $local['hash']
            && ($collected || ($dispatch->label_expires_at?->isFuture() && filled($dispatch->getRawOriginal('label'))))
            && filled($dispatch->tracking) && filled($dispatch->shipment_id)
            && ($dispatch->simulated || ! preg_match('/^(TEST|MOCK)/i', $dispatch->tracking))
            && $snapshot == $local['lines'], 'Check the existing booking. The parcel has changed or the label has expired.');
    }

    public function book(Order $order, int $actor): void
    {
        Cache::lock('carrier-booking:'.$order->id, 300)->block(1, function () use ($order, $actor) {
            $local = $this->parcel->local($order->refresh());
            $verified = $this->parcel->verify($order, $local, true);
            try {
                $dispatch = DB::transaction(function () use ($order, $local, $verified, $actor) {
                    $locked = Order::lockForUpdate()->findOrFail($order->id);
                    DispatchBlocked::unless($this->parcel->local($locked) === $local && $order->external_order_ref === $locked->external_order_ref,
                        'Order changed. Refresh before booking.');

                    return MarketplaceDispatch::create([
                        'order_id' => $order->id, 'channel' => $order->order_channel, 'external_ref' => $order->external_order_ref,
                        'account_key' => $local['account'], 'simulated' => $local['simulated'], 'booked_by' => $actor,
                        'state' => 'booking', 'lines' => $verified['lines'], 'parcel_hash' => $local['hash'],
                        'destination_hash' => $verified['destination'],
                        'carrier_code' => $local['simulated'] ? 'TEST' : config('marketplaces.'.$order->order_channel.'.carrier_code'),
                    ]);
                });
            } catch (UniqueConstraintViolationException) {
                throw new DispatchBlocked('This order already has a booking. Refresh the order.');
            }

            try {
                $label = $dispatch->simulated ? $this->simulation($order, $local['plan']['parcels'][0])
                    : $this->shipping->createMarketplaceLabel($order, $local['plan'], $verified['address']);
                DispatchBlocked::unless(filled($label['label']) && filled($label['shipment_id'])
                    && preg_match('/^[A-Za-z0-9-]{5,96}$/D', $label['tracking'])
                    && ($dispatch->simulated || ! preg_match('/^(TEST|MOCK)/i', $label['tracking'])), 'Invalid label.');
                $dispatch->update($label + ['state' => 'labelled', 'label_expires_at' => now()->addDays(7)]);
            } catch (BookingNotCreated) {
                // Only a provable non-booking permits a new carrier request.
                $dispatch->delete();
                throw new DispatchBlocked('DPD could not book this parcel. Check recipient details and service eligibility in the seller portal.');
            } catch (Throwable) {
                MarketplaceDispatch::whereKey($order->id)->where('state', 'booking')->update(['state' => 'booking_review']);
                throw new DispatchBlocked('Check DPD for an existing booking. A second booking is blocked.');
            }
        });
    }

    private function simulation(Order $order, array $parcel): array
    {
        $tracking = 'TEST-DPD-'.strtoupper(Str::random(10));
        $number = e($order->order_number);
        $channel = $order->order_channel === 'amazon-uk' ? 'Amazon UK' : 'eBay UK';
        $items = $order->items->map(fn ($line) => '<li>'.(int) $line->quantity.' × '.e($line->sku).'</li>')->implode('');

        return [
            'tracking' => $tracking, 'shipment_id' => 'simulation-'.Str::uuid(),
            'label' => <<<HTML
            <!doctype html><html lang="en"><meta charset="utf-8"><title>Test parcel $number</title>
            <style>
            @page {size: 100mm 150mm; margin: 5mm} body{max-width:90mm;font:14px Arial,sans-serif;margin:0 auto}
            main{border:2px solid;padding:5mm} strong{display:block;text-align:center;border:3px solid;padding:3mm}
            h1{font-size:22px} h2{font: bold 20px monospace} footer{border-top:2px dashed;padding-top:4mm}
            </style><main><strong>SIMULATION ONLY<br>NOT VALID FOR SHIPPING</strong>
            <h1>Midia Metal · $channel</h1><p>$number</p><hr>
            <p>DPD test parcel · 1 of 1</p><p>{$parcel['length']} × {$parcel['width']} × {$parcel['height']} cm · {$parcel['weight']} kg</p>
            <ul>$items</ul><h2>$tracking</h2><footer>Training copy. No courier booked. Do not dispatch.</footer></main></html>
            HTML,
        ];
    }

    public function download(Order $order): MarketplaceDispatch
    {
        $dispatch = MarketplaceDispatch::findOrFail($order->id);
        $this->sameAccount($order, $dispatch);
        $this->validLabel($dispatch, $this->parcel->local($order, true));
        DispatchBlocked::unless(filled($dispatch->label), 'This label is no longer available.');

        return $dispatch;
    }

    /** A local check for the order screen and the shared collection transaction. */
    public function pickupSummary(Order $order, bool $includePractice, ?CarbonInterface $closes = null): ?array
    {
        if ($order->status !== 'processing' || $order->fulfilment_owner !== 'seller') {
            return null;
        }
        $dispatch = MarketplaceDispatch::find($order->id);
        if (! $dispatch || $dispatch->state !== 'labelled' || ($dispatch->simulated && ! $includePractice)) {
            return null;
        }
        try {
            $this->sameAccount($order, $dispatch);
            $local = $this->parcel->local($order, true);
            $this->validLabel($dispatch, $local);
            if ($closes && ($order->ship_by->lt($closes) || $dispatch->label_expires_at->lt($closes))) {
                return null;
            }

            return ['parcel_count' => 1, 'weight_kg' => $local['plan']['parcels'][0]['weight']];
        } catch (DispatchBlocked) {
            return null;
        }
    }

    /** Recheck upstream instructions outside the collection transaction. */
    public function verifyPickup(Order $order): void
    {
        $record = MarketplaceDispatch::findOrFail($order->id);
        $this->sameAccount($order, $record);
        DispatchBlocked::unless(filled($record->label), 'This label is no longer available.');
        $this->verifyRecipient($order, $record, false);
    }

    private function verifyRecipient(Order $order, MarketplaceDispatch $record, bool $collected): void
    {
        $local = $this->parcel->local($order, true, $collected);
        $this->validLabel($record, $local, $collected);
        $verified = $this->parcel->verify($order, $local, true, $collected);
        DispatchBlocked::unless($record->lines == $verified['lines'] && $record->destination_hash === $verified['destination'],
            'The marketplace order or delivery address changed. Check the seller portal.');
    }

    /** Tracking is always read from the carrier using the privately booked number. */
    public function refresh(Order $order): void
    {
        Cache::lock('carrier-booking:'.$order->id, 300)->block(1, function () use ($order) {
            $order->refresh();
            $dispatch = MarketplaceDispatch::find($order->id);
            DispatchBlocked::unless($dispatch && filled($dispatch->tracking) && filled($dispatch->shipment_id)
                && ($dispatch->state === 'labelled' || $dispatch->handed_over_at), 'Create a DPD label before checking tracking.');
            $this->sameAccount($order, $dispatch);
            if ($order->status === 'delivered') {
                return;
            }
            DispatchBlocked::unless($order->status === ($dispatch->handed_over_at ? 'shipped' : 'processing'),
                'The order status has changed. Check the seller portal.');
            if ($dispatch->simulated) {
                $status = $this->practiceStatus($order);
            } else {
                DispatchBlocked::unless(! preg_match('/^(TEST|MOCK)/i', $dispatch->tracking), 'Check the DPD tracking number.');
                // Use the same matched parcel and scan interpretation as website tracking.
                // Keep buyer data and the website shipment fields out of this request.
                $parcel = new Order(['shipping_metadata' => ['shipments' => [[
                    'provider' => 'dpd', 'service' => 'DPD', 'tracking_number' => $dispatch->tracking,
                    'shipment_id' => $dispatch->shipment_id, 'status' => 'pre_transit',
                ]]]]);
                $status = app(DpdGateway::class)->track($parcel)['shipping_status'];
            }
            if (! in_array($status, ['in_transit', 'out_for_delivery', 'delivered'], true)) {
                return;
            }
            if ($dispatch->handed_over_at) {
                if ($status === 'delivered') {
                    DB::table('orders')->where(['id' => $order->id, 'status' => 'shipped', 'order_channel' => $dispatch->channel,
                        'external_order_ref' => $dispatch->external_ref, 'fulfilment_owner' => 'seller'])
                        ->update(['status' => 'delivered', 'updated_at' => now()]);
                }

                return;
            }
            $this->verifyRecipient($order, $dispatch, true);
            DB::transaction(function () use ($order, $dispatch, $status) {
                $locked = Order::lockForUpdate()->findOrFail($order->id);
                $record = MarketplaceDispatch::lockForUpdate()->findOrFail($order->id);
                $this->sameAccount($locked, $record);
                $this->validLabel($record, $this->parcel->local($locked, true, true), true);
                DispatchBlocked::unless($record->tracking === $dispatch->tracking && $record->destination_hash === $dispatch->destination_hash
                    && $record->lines === $dispatch->lines, 'This parcel has changed.');
                $entry = $locked->dpdPickupOrder()->lockForUpdate()->first();
                if ($record->simulated) {
                    DispatchBlocked::unless($entry?->status === 'practice_booked' && ! $entry->dpd_pickup_id
                        && $entry->updated_at->lte(now()->subMinute()), 'Refresh the practice pickup.');
                } elseif ($entry?->status === 'ready') {
                    // A parcel collected early must not join a later pickup.
                    $entry->update(['status' => 'cancelled']);
                }
                $record->update([
                    'state' => 'queued', 'handed_over_at' => now(), 'label' => null, 'destination_hash' => null,
                ]);
                $locked->status = $status === 'delivered' ? 'delivered' : 'shipped';
                // Bypass website mail, payments and tracking workers.
                DB::table('orders')->where('id', $locked->id)->update([
                    'status' => $locked->status, 'tracking_acknowledgement' => 'pending', 'updated_at' => now(),
                ]);
                if (! $record->simulated) {
                    app(InventoryReservations::class)->finishOrder($locked);
                }
            }, 3);
            $this->sync($order->id);
        });
    }

    private function practiceStatus(Order $order): string
    {
        // These states can never be selected by DpdPickupService::bookReady().
        // Preserve the mark time across refreshes so a delayed poll catches up.
        $entry = $order->dpdPickupOrder()->whereNull('dpd_pickup_id')->whereIn('status', ['practice_ready', 'practice_booked'])->first();
        if (! $entry || $entry->updated_at->gt(now()->subSeconds(30))) {
            return 'pre_transit';
        }
        if ($entry->status === 'practice_ready') {
            DB::table('dpd_pickup_orders')->where('id', $entry->id)->where('status', 'practice_ready')
                ->where('updated_at', $entry->updated_at)->update(['status' => 'practice_booked']);
        }

        return match (true) {
            $entry->updated_at->lte(now()->subMinutes(2)) => 'delivered',
            $entry->updated_at->lte(now()->subMinute()) => 'in_transit',
            default => 'pre_transit',
        };
    }

    /** Claim once. A crash after claiming can only be reconciled by reading. */
    public function sync(int $id): void
    {
        if (! MarketplaceDispatch::whereKey($id)->where('state', 'queued')->update(['state' => 'sending'])) {
            return;
        }
        $record = MarketplaceDispatch::findOrFail($id);
        $order = Order::findOrFail($id);
        $receipt = null;
        try {
            $this->sameAccount($order, $record);
            if (in_array($order->status, ['shipped', 'delivered'], true) && $order->payment_status === 'paid' && ! $order->channel_exception
                && $order->refunded_amount !== null && (float) $order->refunded_amount === 0.0
                && $record->handed_over_at?->gt(now()->subMinutes(5))
                && $record->tracking && $order->tracking_acknowledgement === 'pending') {
                $receipt = $record->simulated ? 'simulation' : $this->client->send($order, $record);
            }
        } catch (Throwable) {
            // Do not leak provider errors or resend a potentially accepted shipment.
        }
        $this->outcome($record, $receipt);
    }

    public function reconcile(Order $order): void
    {
        $record = MarketplaceDispatch::findOrFail($order->id);
        $this->sameAccount($order, $record);
        DispatchBlocked::unless($record->handed_over_at && in_array($record->state, ['sending', 'review'], true),
            'Only an unconfirmed tracking update can be checked.');
        $this->outcome($record, $record->simulated ? 'simulation' : $this->client->receipt($order, $record));
    }

    private function outcome(MarketplaceDispatch $record, ?string $receipt): void
    {
        DB::transaction(function () use ($record, $receipt) {
            $order = Order::lockForUpdate()->findOrFail($record->order_id);
            if (MarketplaceDispatch::whereKey($order->id)->whereIn('state', ['sending', 'review'])
                ->update(['state' => $receipt ? 'confirmed' : 'review', 'receipt' => $receipt])) {
                DB::table('orders')->where('id', $order->id)->update([
                    'tracking_acknowledgement' => $receipt ? ($record->simulated ? 'simulated' : 'confirmed') : 'action_required',
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function maintain(): void
    {
        MarketplaceDispatch::whereNotNull('label')->where('label_expires_at', '<=', now())
            ->update(['label' => null]);
        MarketplaceDispatch::where('state', 'queued')->oldest()->limit(10)->pluck('order_id')
            ->each(fn ($id) => $this->sync($id));
        foreach (MarketplaceDispatch::where('state', 'sending')->where('updated_at', '<', now()->subMinutes(3))->limit(10)->get() as $record) {
            try {
                $this->reconcile(Order::findOrFail($record->order_id));
            } catch (Throwable) {
                $this->outcome($record, null);
            }
        }
        $this->pollTracking();
    }

    private function pollTracking(): void
    {
        $practice = app()->environment('qa', 'local', 'testing');
        if (! $practice && ! config('services.shipping.tracking_poll_enabled')) {
            return;
        }
        $cursor = 'marketplace:tracking:cursor';
        $batch = MarketplaceDispatch::join('orders', 'orders.id', '=', 'marketplace_dispatches.order_id')
            ->where('simulated', $practice)->where('orders.id', '>', Cache::get($cursor, 0))
            ->where(function ($query) {
                $query->where(fn ($q) => $q->where('state', 'labelled')->where('orders.status', 'processing'))
                    ->orWhere(fn ($q) => $q->whereNotNull('handed_over_at')->where('orders.status', 'shipped'));
            })
            ->when($practice, fn ($q) => $q->whereIn('orders.id', DB::table('dpd_pickup_orders')
                ->whereIn('status', ['practice_ready', 'practice_booked'])->select('order_id')))
            ->orderBy('orders.id')->limit(10)->pluck('orders.id');
        Cache::put($cursor, $batch->count() === 10 ? $batch->last() : 0, now()->addDay());
        foreach ($batch as $id) {
            if (! $practice && ! Cache::add('marketplace:tracking:'.$id, true, now()->addMinutes(5))) {
                continue;
            }
            try {
                $this->refresh(Order::findOrFail($id));
            } catch (Throwable) {
                // Never log carrier responses, credentials or recipient details.
                logger()->warning('Marketplace tracking check failed.', ['order_id' => $id]);
            }
        }
    }
}
