<?php

namespace App\Channels;

use App\Inventory\CatalogInventory;
use App\Inventory\InventoryReservations;
use App\Models\CatalogItem;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/** One transaction per provider snapshot, including stock and local line snapshots. */
final class MarketplaceOrderImport
{
    public function __construct(private CatalogInventory $catalog, private InventoryReservations $reservations) {}

    private function mode(string $channel): string
    {
        return $channel === 'ebay-uk' && EbayEnvironment::sandbox() ? 'sandbox' : 'live';
    }

    private function sameSeller(Order $order, string $channel): bool
    {
        // The same seller and external order identifiers can occur in both eBay environments.
        return data_get($order->shipping_metadata, 'marketplace.seller') === config("marketplaces.$channel.seller")
            && ($channel !== 'ebay-uk' || data_get($order->shipping_metadata, 'mode') === $this->mode($channel));
    }

    private function existing(string $channel, string $ref): ?Order
    {
        $matches = Order::where('order_channel', $channel)->where('external_order_ref', $ref)->lockForUpdate()->limit(2)->get();
        $order = $matches->first();
        if ($matches->count() > 1 || ($order && ($order->payment_method !== 'marketplace'
            || ! $this->sameSeller($order, $channel)
            || ! data_get($order->shipping_metadata, 'sync.updated')))) {
            // A legacy or different seller order requires explicit reconciliation.
            throw new UnexpectedValueException;
        }

        return $order;
    }

    public function apply(array $data): void
    {
        DB::transaction(function () use ($data) {
            $channel = $data['channel'];
            $order = $this->existing($channel, $data['id']);
            $meta = $order?->shipping_metadata ?? [];
            $updated = $data['updated']->toISOString();
            if ($order && $updated < $meta['sync']['updated']) {
                return;
            }
            $owner = $data['seller'] ? 'seller' : 'marketplace';
            $state = $data['state'];
            $cancelled = $state === 'cancelled';
            $signature = collect($data['items'])->map(fn ($line) => [$line['sku'], $line['qty']])->sort()->values();
            $signature = hash('sha256', $signature->toJson());
            $isNew = ! $order;
            $shipped = in_array($order?->status, ['shipped', 'delivered'], true);
            $booked = $order && DB::table('marketplace_dispatches')->where('order_id', $order->id)->exists();
            $conflict = $order && ($owner !== $order->fulfilment_owner || (! $cancelled && $signature !== $meta['sync']['items'])
                || ($order->status === 'cancelled' && ! $cancelled) || ($cancelled && ($shipped || $booked))
                || ($booked && ! $shipped && $state === 'shipped')
                || ($state === 'pending' && $order->payment_status !== 'pending'));

            $meta['mode'] = $this->mode($channel);
            $prefix = match (true) {
                $channel === 'amazon-uk' => 'AMZ-',
                $meta['mode'] === 'sandbox' => 'EBY-SANDBOX-',
                default => 'EBY-',
            };
            $order ??= (new Order)->forceFill([
                // The unique order number prevents duplicate insertion even across workers.
                'order_number' => $prefix.$data['id'],
                'external_order_ref' => $data['id'], 'order_channel' => $channel,
                // The general revenue report also groups orders by created_at.
                'placed_at' => $data['created'], 'created_at' => $data['created'],
                'customer_name' => 'Marketplace', 'customer_email' => '', 'shipping_address' => '',
                'payment_method' => 'marketplace', 'fulfilment_owner' => $owner,
            ]);
            $meta['marketplace'] = ['seller' => config("marketplaces.$channel.seller"), 'service' => $data['service'],
                'programme' => $data['review'] ? 'review' : 'seller_standard'];
            $meta['sync']['updated'] = $updated;
            $meta['sync']['items'] ??= $signature;
            $meta['sync']['review'] = $data['review'];
            $order->shipping_metadata = $meta;
            $total = $data['total'] ?? (int) round((float) $order->total * 100);
            $order->total = $total / 100;
            $order->shipping = min($data['shipping'], $total) / 100;
            $order->subtotal = $order->total - $order->shipping;
            $order->ship_by = $data['deadline'];
            $order->channel_exception = $conflict ? 'order_changed' : ($data['review'] ? 'seller_review' : null);
            if (! $conflict && ! $cancelled) {
                if ($order->getOriginal('channel_exception') === 'allocation_required') {
                    $order->channel_exception = 'allocation_required';
                } elseif (! empty($meta['sync']['manual'])) {
                    $order->channel_exception = 'seller_portal';
                }
            }
            if (! $conflict && ! $shipped) {
                $order->status = $state;
            }
            if ($channel === 'amazon-uk') {
                $this->amazonRefunds($order);
            } else {
                $prior = (int) round((float) $order->refunded_amount * 100);
                $this->money($order, $data['refund'] === null ? null : max($data['refund'], $prior));
            }
            if ($order->payment_status === 'paid' && ! $data['paid']) {
                $order->payment_status = $cancelled ? 'cancelled' : 'pending';
            }
            $order->saveQuietly();

            if ($conflict) {
                return;
            }
            if ($isNew) {
                foreach ($data['items'] as $line) {
                    $order->items()->create([
                        'sku' => $line['sku'], 'quantity' => $line['qty'], 'product_name' => 'Marketplace item',
                        'product_price' => $line['unit'] === null ? 'Unavailable' : '£'.number_format($line['unit'] / 100, 2, '.', ''),
                    ]);
                }
            } elseif (! $cancelled) {
                $prices = collect($data['items'])->groupBy('sku');
                foreach ($order->items as $line) {
                    $matches = $prices->get($line->sku);
                    if ($matches?->count() === 1 && $matches->first()['unit'] !== null) {
                        $line->update(['product_price' => '£'.number_format($matches->first()['unit'] / 100, 2, '.', '')]);
                    }
                }
            }
            if (! $data['seller'] || ($meta['sync']['managed'] ?? null) === []) {
                return;
            }
            if ($cancelled) {
                $this->release($order);
            } elseif (! $shipped && ! DB::table('inventory_holds')->where('order_id', $order->id)->exists()) {
                $this->reserve($order);
            }
            if (! $shipped && $state === 'shipped') {
                $this->reservations->finishOrder($order);
            }
        }, 3);
    }

    /** Compare absolute provider amounts. No Stripe calls or automatic restocking on refunds. */
    private function money(Order $order, ?int $refund): void
    {
        $total = (int) round((float) $order->total * 100);
        if ($refund === null || $refund > $total) {
            $order->channel_exception ??= 'refund_review';
            $order->payment_status = 'partially_refunded';
            $order->refunded_amount = null;

            return;
        }
        $order->payment_status = $refund ? ($refund === $total ? 'refunded' : 'partially_refunded') : 'paid';
        $order->refunded_amount = $refund / 100;
        if ($refund && $order->status === 'processing') {
            $order->channel_exception ??= 'refund_review';
        }
    }

    private function amazonRefunds(Order $order): void
    {
        $entries = data_get($order->shipping_metadata, 'sync.refunds', []);
        $this->money($order, in_array(null, $entries, true) ? null : array_sum($entries));
    }

    public function refund(array $data): void
    {
        DB::transaction(function () use ($data) {
            $order = $this->existing('amazon-uk', $data['id']);
            if (! $order) {
                return;
            }
            $meta = $order->shipping_metadata;
            $key = $data['key'];
            if (isset($meta['sync']['refunds'][$key])) {
                if ($data['amount'] !== null && $meta['sync']['refunds'][$key] !== $data['amount']) {
                    throw new UnexpectedValueException;
                }

                return;
            }
            $meta['sync']['refunds'][$key] = $data['amount'];
            $order->shipping_metadata = $meta;
            if ($order->channel_exception === 'refund_review') {
                $order->channel_exception = null;
            }
            $this->amazonRefunds($order);
            $order->saveQuietly();
        }, 3);
    }

    /** Retry unresolved SKU and allocation failures without depending on a seller-side edit. */
    public function retry(string $channel): void
    {
        $ids = Order::where('order_channel', $channel)->where('channel_exception', 'allocation_required')
            ->orderBy('updated_at')->limit(50)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $channel) {
                $order = Order::lockForUpdate()->findOrFail($id);
                if ($order->channel_exception !== 'allocation_required'
                    || ! $this->sameSeller($order, $channel)
                    || DB::table('inventory_holds')->where('order_id', $id)->exists()) {
                    return;
                }
                $order->channel_exception = data_get($order->shipping_metadata, 'sync.review') ? 'seller_review' : null;
                $this->reserve($order);
                if ($order->status === 'shipped') {
                    $this->reservations->finishOrder($order);
                }
                $order->touchQuietly();
            }, 3);
        }
    }

    private function reserve(Order $order): void
    {
        $field = $order->order_channel === 'amazon-uk' ? 'amazon_allocated' : 'ebay_allocated';
        $lines = $order->items;
        $ids = CatalogItem::whereIn('sku', $lines->pluck('sku'))->whereNull('retired_at')->pluck('product_id');
        $products = Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $balances = CatalogItem::whereIn('product_id', $products->keys())->whereNull('retired_at')
            ->orderBy('id')->lockForUpdate()->get()->keyBy('sku');
        $meta = $order->shipping_metadata;
        $managed = $meta['sync']['managed'] ?? null;
        if ($managed === null) {
            // Freeze ownership at first sight. Changing a listing later cannot adopt historical orders.
            $managed = [];
            foreach ($lines->pluck('sku')->unique() as $sku) {
                $item = $balances->get($sku);
                $draft = $item?->channelDrafts()->where('channel', $order->order_channel)->first();
                if ($draft?->approved_at && $draft->approved_account !== ChannelApproval::account($order->order_channel)) {
                    throw new UnexpectedValueException;
                }
                if ($item && ($draft?->approved_at ? $order->placed_at->gte($draft->approved_at) : $item->$field > 0)) {
                    $managed[] = $sku;
                }
            }
            $meta['sync']['managed'] = $managed;
            // Mixed and split-line orders must be dispatched in the seller portal.
            $meta['sync']['manual'] = count($managed) !== $lines->count();
            $order->shipping_metadata = $meta;
        }
        if (! $managed) {
            $order->channel_exception = 'seller_portal';
            $order->saveQuietly();

            return;
        }
        $lines = $lines->filter(fn ($line) => in_array($line->sku, $managed, true));
        $needed = $lines->groupBy('sku')->map(fn ($rows) => $rows->sum('quantity'));
        $shared = [];
        foreach ($needed as $sku => $quantity) {
            $item = $balances->get($sku);
            $shared[$sku] = $item && $item->channelDrafts()->where('channel', $order->order_channel)
                ->where('approved_account', ChannelApproval::account($order->order_channel))
                ->whereNotNull('approved_at')->where('shared_stock', true)->exists();
            if (! $item || (string) $sku !== $item->sku || ! $products[$item->product_id]->track_stock
                || $item->on_hand === null || $quantity > ($shared[$sku] ? $item->available() : $item->$field)) {
                $order->channel_exception = 'allocation_required';
                $order->saveQuietly();

                return;
            }
        }
        if ($order->channel_exception === 'allocation_required') {
            $order->channel_exception = data_get($order->shipping_metadata, 'sync.review') ? 'seller_review' : null;
        }
        if ($meta['sync']['manual']) {
            $order->channel_exception = 'seller_portal';
        }
        foreach ($lines as $line) {
            $item = $balances[$line->sku];
            $line->update(['catalog_item_id' => $item->id, 'product_id' => $item->product_id,
                'product_name' => $products[$item->product_id]->name, 'variant_details' => $item->selection]);
        }
        foreach ($needed as $sku => $quantity) {
            $item = $balances[$sku];
            $before = $item->balance();
            if (! $shared[$sku]) {
                $item->$field -= $quantity;
            } else {
                $item->channelDrafts()->where('channel', $order->order_channel)->increment('sold_since_sync', $quantity);
            }
            $item->held += $quantity;
            $item->record('marketplace_hold', 'seller:'.$order->id, $before);
            DB::table('inventory_holds')->insert(['order_id' => $order->id, 'item_id' => $item->id,
                'reference' => 'seller:'.$order->id, 'quantity' => $quantity, 'status' => 'ordered',
                'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($products->only($lines->pluck('product_id')->all()) as $product) {
            $this->catalog->project($product, $balances->where('product_id', $product->id)->keyBy('id')->all());
        }
        $order->saveQuietly();
    }

    /** A late cancellation cannot recreate a reservation after withdrawal. */
    private function release(Order $order): void
    {
        $holds = DB::table('inventory_holds')->where('order_id', $order->id)->where('status', 'ordered')->get()->keyBy('item_id');
        if ($holds->isEmpty()) {
            return;
        }
        $field = $order->order_channel === 'amazon-uk' ? 'amazon_allocated' : 'ebay_allocated';
        $ids = CatalogItem::whereIn('id', $holds->keys())->pluck('product_id');
        foreach (Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get() as $product) {
            $items = $product->catalogItems()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($items as $item) {
                if (! ($hold = $holds->get($item->id))) {
                    continue;
                }
                $before = $item->balance();
                $item->held -= $hold->quantity;
                if ($item->channelDrafts()->where('channel', $order->order_channel)
                    ->where('approved_account', ChannelApproval::account($order->order_channel))
                    ->whereNotNull('approved_at')->where('shared_stock', false)->exists()) {
                    $item->$field += $hold->quantity;
                }
                $item->record('seller_cancelled', 'seller_cancel:'.$hold->id, $before);
                DB::table('inventory_holds')->where('id', $hold->id)->update(['status' => 'released', 'updated_at' => now()]);
            }
            $this->catalog->project($product, $items->all());
        }
    }
}
