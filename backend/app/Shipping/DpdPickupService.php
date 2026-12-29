<?php

namespace App\Shipping;

use App\Channels\MarketplaceParcel;
use App\Models\DpdPickup;
use App\Models\DpdPickupOrder;
use App\Models\MarketplaceDispatch;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class DpdPickupService
{
    public function __construct(
        private DpdCollectionClient $carrier,
        private DpdCollectionHours $hours,
    ) {}

    public function bookReady(): ?DpdPickup
    {
        return Cache::lock('dpd-pickup-dispatch', 300)->block(1, function () {
            $this->flagInterruptedRequests();
            $ids = DpdPickupOrder::where('status', 'ready')->orderBy('id')->pluck('id');
            if ($ids->isEmpty()) {
                return null;
            }

            // A shared pickup can contain marketplace orders. Keep carrier exceptions and
            // their request context out of both the stored error and the application log.
            try {
                $dates = $this->carrier->availableDates();
            } catch (Throwable) {
                // Availability is a read. No collection has been requested at this point.
                $dates = null;
            }
            $window = $dates === null ? null : $this->nextWindow($dates);
            $error = $window ? null : ($dates === null
                ? 'DPD collection dates could not be retrieved. Check the account connection and try again.'
                : 'No available DPD pickup fits the workshop hours and existing bookings. Check availability before marking ready again.');

            // Re-read the marked orders under lock after the availability lookup. An admin
            // may have removed a ready mark while DPD was answering.
            $pickup = DB::transaction(function () use ($ids, $window, $error) {
                $marked = DpdPickupOrder::with(['order' => fn ($query) => $query->lockForUpdate()])
                    ->whereKey($ids)->where('status', 'ready')
                    ->orderBy('id')->lockForUpdate()->get();
                $eligibleIds = [];
                $count = 0;
                $grams = 0;
                $closes = $window ? CarbonImmutable::parse($window['date'].' '.$window['close'], 'Europe/London') : null;
                foreach ($marked as $entry) {
                    $summary = DpdPickupOrders::parcelSummary($entry->order, $closes);
                    if ($summary === null || ! DpdPickupOrders::paymentAllowsCollection($entry)) {
                        $entry->update(['status' => $entry->order->order_channel === 'website' ? 'cancelled' : 'failed', 'dpd_pickup_id' => null]);

                        continue;
                    }
                    $eligibleIds[] = $entry->id;
                    $count += $summary['parcel_count'];
                    $grams += (int) round($summary['weight_kg'] * 1000);
                }
                if ($eligibleIds === []) {
                    return null;
                }
                $pickup = DpdPickup::create([
                    'status' => $window ? 'booking' : 'failed',
                    'collection_date' => $window['date'] ?? null,
                    'parcel_count' => $count, 'weight_kg' => $grams / 1000,
                    'error' => $error,
                ]);
                DpdPickupOrder::whereKey($eligibleIds)->update(['dpd_pickup_id' => $pickup->id, 'status' => $pickup->status]);

                return $pickup;
            }, 3);

            if (! $pickup || ! $window) {
                return $pickup;
            }

            // Persist the claim before sending. A timeout, crash or failed local commit
            // must never cause a second POST for the same parcels.
            try {
                $receipt = $this->carrier->book($window['date'], $window['ready'], $window['close'], $pickup->parcel_count, (float) $pickup->weight_kg);
            } catch (BookingNotCreated) {
                return $this->setState($pickup, 'failed', ['error' => 'DPD pickup was not booked. Check the collection details and account settings before retrying.']);
            } catch (Throwable) {
                logger()->warning('DPD pickup booking could not be confirmed.', ['pickup_id' => (int) $pickup->id]);

                return $this->setState($pickup, 'needs_review', ['error' => 'DPD may have received this pickup request. Check MyDPD before arranging another collection.']);
            }

            return $this->setState($pickup, 'booked', [
                'reference' => $receipt['collectionReference'],
                'collection_code' => $receipt['collectionCode'],
                'contact' => array_intersect_key($receipt, array_flip(['contactName', 'email', 'sms', 'accountIdentity'])),
                'error' => null,
            ]);
        });
    }

    private function nextWindow(array $dates): ?array
    {
        $now = CarbonImmutable::now('Europe/London');
        $occupied = DpdPickup::whereIn('status', ['booking', 'booked', 'cancelling', 'needs_review'])
            ->where('collection_date', '>=', $now->toDateString())->get(['collection_date'])
            ->map(fn ($pickup) => $pickup->collection_date->toDateString())->all();

        foreach (collect($dates)->sortBy('date') as $slot) {
            $date = $slot['date'];
            if ($date < $now->toDateString() || in_array($date, $occupied, true)) {
                continue;
            }
            $today = $date === $now->toDateString();
            if ($today && $now->format('H:i') >= $slot['collectionCutOff']) {
                continue;
            }
            $day = CarbonImmutable::parse($date, 'Europe/London');
            foreach ($this->hours->openingWindows($day) ?? [] as [$open, $close]) {
                $ready = max($open, $slot['firstInArea'], $today ? $now->ceilMinute()->format('H:i') : '00:00');
                $end = min($close, $slot['lastInArea'], '23:59');
                if ($ready < $end) {
                    return ['date' => $date, 'ready' => $ready, 'close' => $end];
                }
            }
        }

        return null;
    }

    public function cancel(Order $order, string $expectedStatus, ?string $reference): void
    {
        $pickup = DB::transaction(function () use ($order, $expectedStatus, $reference) {
            $locked = Order::lockForUpdate()->findOrFail($order->id);
            $entry = DpdPickupOrder::where('order_id', $order->id)->lockForUpdate()->first();
            if (! $entry || $entry->status === 'cancelled') {
                return null;
            }
            if ($locked->order_channel !== ($order->order_channel ?? 'website')) {
                throw new ConflictHttpException('Order changed. Refresh to see its current status.');
            }
            if ($locked->order_channel !== 'website') {
                $record = MarketplaceDispatch::lockForUpdate()->find($locked->id);
                if ($locked->status !== 'processing' || $record?->state !== 'labelled' || $record->handed_over_at
                    || ! app(MarketplaceParcel::class)->matches($locked, $record)) {
                    throw new ConflictHttpException('This parcel has changed. Refresh to see its current status.');
                }
                if ($record->simulated) {
                    if ($entry->dpd_pickup_id || $reference || $entry->status !== 'practice_'.$expectedStatus) {
                        throw new ConflictHttpException('Practice pickup changed. Refresh the order.');
                    }
                    $entry->update(['status' => 'cancelled']);

                    return null;
                }
            }
            $pickup = $entry->pickup()->lockForUpdate()->first();
            if ($entry->status !== $expectedStatus || ($pickup?->reference ?: $pickup?->collection_code) !== $reference) {
                throw new ConflictHttpException('Pickup status changed. Refresh the order to see its current booking.');
            }
            if (in_array($entry->status, ['ready', 'failed'], true)) {
                $entry->update(['status' => 'cancelled', 'dpd_pickup_id' => null]);

                return null;
            }
            if ($entry->status !== 'booked' || $pickup?->status !== 'booked' || ! $pickup->collection_code) {
                throw new ConflictHttpException('This pickup is being processed or needs checking in MyDPD.');
            }
            if ($pickup->orders()->whereHas('order', fn ($query) => $query->whereIn('status', ['shipped', 'delivered']))->exists()) {
                throw new ConflictHttpException('DPD has already collected a parcel from this booking. Check the collection in MyDPD.');
            }
            $this->setState($pickup, 'cancelling');

            return $pickup;
        }, 3);
        if ($pickup === null) {
            return;
        }

        try {
            $this->carrier->cancel($pickup->collection_code, $pickup->contact);
        } catch (BookingNotCreated) {
            $message = 'DPD pickup was not cancelled. Check the original account and existing pickup in MyDPD.';
            $this->setState($pickup, 'booked', ['error' => $message]);
            throw new BookingNotCreated($message);
        } catch (Throwable) {
            logger()->warning('DPD pickup cancellation could not be confirmed.', ['pickup_id' => (int) $pickup->id]);
            $message = 'DPD has not confirmed the cancellation. Check the existing pickup in MyDPD before arranging another.';
            $this->setState($pickup, 'needs_review', ['error' => $message]);
            throw new RuntimeException($message);
        }

        DB::transaction(function () use ($order, $pickup) {
            $pickup->update(['status' => 'cancelled', 'error' => null]);
            foreach ($pickup->orders()->with('order')->orderBy('id')->lockForUpdate()->get() as $entry) {
                $keepReady = $entry->order_id != $order->id && DpdPickupOrders::paymentAllowsCollection($entry)
                    && DpdPickupOrders::parcelSummary($entry->order) !== null;
                $entry->update(['dpd_pickup_id' => $keepReady ? null : $pickup->id, 'status' => $keepReady ? 'ready' : 'cancelled']);
            }
        }, 3);
    }

    private function setState(DpdPickup $pickup, string $status, array $attributes = []): DpdPickup
    {
        return DB::transaction(function () use ($pickup, $status, $attributes) {
            $pickup->update(['status' => $status] + $attributes);
            $pickup->orders()->update(['status' => $status]);

            return $pickup;
        }, 3);
    }

    private function flagInterruptedRequests(): void
    {
        // A killed worker cannot know whether DPD accepted its last write.
        DB::transaction(function () {
            $stale = DpdPickup::whereIn('status', ['booking', 'cancelling'])
                ->where('updated_at', '<', now()->subMinutes(10))->lockForUpdate()->get();
            foreach ($stale as $pickup) {
                $this->setState($pickup, 'needs_review', ['error' => 'The last DPD request was interrupted. Check this collection in MyDPD.']);
            }
        }, 3);
    }
}
