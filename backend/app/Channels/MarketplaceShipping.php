<?php

namespace App\Channels;

use App\Inventory\InventoryReservations;
use App\Models\MarketplaceDispatch;
use App\Models\Order;
use App\Shipping\BookingNotCreated;
use App\Shipping\ShippingManager;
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
        DispatchBlocked::unless($dispatch->account_key === $this->parcel->account($order)
            && $dispatch->channel === $order->order_channel && $dispatch->external_ref === $order->external_order_ref
            && $dispatch->simulated === $this->parcel->simulated($order),
            'The order or seller account has changed. Check the seller portal.');
    }

    private function validLabel(MarketplaceDispatch $dispatch, array $local): void
    {
        $snapshot = collect($dispatch->lines)->keyBy('sku')->map(fn ($line) => collect($line)->except('id')->all())->all();
        DispatchBlocked::unless($dispatch->state === 'labelled' && $dispatch->parcel_hash === $local['hash']
            && $dispatch->label_expires_at?->isFuture() && filled($dispatch->tracking)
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

    public function handover(Order $order, int $actor, string $tracking): void
    {
        Cache::lock('carrier-booking:'.$order->id, 300)->block(1, function () use ($order, $actor, $tracking) {
            $order->refresh();
            $dispatch = $this->download($order);
            DispatchBlocked::unless($dispatch->tracking === $tracking, 'Refresh the order and verify the parcel number.');
            $local = $this->parcel->local($order, true);
            $verified = $this->parcel->verify($order, $local, true);
            DispatchBlocked::unless($dispatch->lines == $verified['lines'] && $dispatch->destination_hash === $verified['destination'],
                'The marketplace order or delivery address changed. Check the seller portal.');
            DB::transaction(function () use ($order, $actor, $tracking) {
                $locked = Order::lockForUpdate()->findOrFail($order->id);
                $record = MarketplaceDispatch::lockForUpdate()->findOrFail($order->id);
                $this->sameAccount($locked, $record);
                $this->validLabel($record, $this->parcel->local($locked, true));
                DispatchBlocked::unless($record->tracking === $tracking, 'This parcel has changed.');
                $record->update([
                    'state' => 'queued', 'handed_over_at' => now(), 'dispatched_by' => $actor,
                    'label' => null, 'destination_hash' => null,
                ]);
                // The private ledger is the audit trail. Avoid website model events,
                // customer notifications and carrier tracking workers.
                DB::table('orders')->where('id', $locked->id)->update([
                    'status' => 'shipped', 'tracking_acknowledgement' => 'pending', 'updated_at' => now(),
                ]);
                if (! $record->simulated) {
                    $locked->status = 'shipped';
                    app(InventoryReservations::class)->finishOrder($locked);
                }
            });
        });
        $this->sync($order->id);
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
            if ($order->status === 'shipped' && $order->payment_status === 'paid' && ! $order->channel_exception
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
            ->update(['label' => null, 'destination_hash' => null]);
        MarketplaceDispatch::where('state', 'queued')->oldest()->limit(10)->pluck('order_id')
            ->each(fn ($id) => $this->sync($id));
        foreach (MarketplaceDispatch::where('state', 'sending')->where('updated_at', '<', now()->subMinutes(3))->limit(10)->get() as $record) {
            try {
                $this->reconcile(Order::findOrFail($record->order_id));
            } catch (Throwable) {
                $this->outcome($record, null);
            }
        }
    }
}
