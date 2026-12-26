<?php

namespace App\Inventory;

use App\Models\Order;
use App\Models\Product;
use App\Support\ProductVariantResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryReservations
{
    public function __construct(private CatalogInventory $catalog) {}

    /** Only credit holds for a server-bound attempt on a retry of its own basket. */
    public function credits(?string $attempt = null, ?string $intent = null): array
    {
        if (! $attempt && ! $intent) {
            return [];
        }

        return DB::table('inventory_holds')
            ->join('catalog_items', 'inventory_holds.item_id', '=', 'catalog_items.id')
            ->where('status', 'held')
            ->when($intent, fn ($query) => $query->where('intent_id', $intent),
                fn ($query) => $query->where('reference', $attempt))
            ->get(['product_id', 'item_id', 'quantity'])
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->pluck('quantity', 'item_id')->all())->all();
    }

    public function reserveCard(array $lines, string $attempt, string $intent): bool
    {
        return DB::transaction(fn () => $this->reserve($lines, $attempt, $intent, null) !== [], 3);
    }

    /** Called inside the transaction which creates the order and its line snapshots. */
    public function reserveOrder(Order $order, array $lines): array
    {
        return $this->reserve($lines, 'order:'.$order->id, $order->stripe_payment_intent_id, $order);
    }

    private function reserve(array $lines, string $reference, ?string $intent, ?Order $order): array
    {
        $products = Product::whereIn('id', array_column($lines, 'product_id'))->orderBy('id')
            ->lockForUpdate()->get()->keyBy('id');
        $snapshots = [];
        $quantities = [];
        $items = [];
        foreach ($lines as $index => $line) {
            $product = $products->get($line['product_id']);
            if (! $product?->active || $product->price_on_request) {
                throw ValidationException::withMessages(['items' => 'A product is unavailable. Please review your basket.']);
            }
            if (! $product->inventory_version) {
                // Not enrolled. OrderService keeps its original stock behaviour.
                continue;
            }
            $items[$product->id] ??= $product->catalogItems()->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
            $variant = ProductVariantResolver::resolveSelectedVariant($product, $line['variant_details']);
            $id = $variant['item_id'] ?? null;
            if (! $product->variants) {
                $id = array_key_first($items[$product->id]);
            }
            $item = $items[$product->id][$id] ?? null;
            if (! $item || ($line['inventory_item_id'] ?? null) !== $id) {
                throw ValidationException::withMessages(['items' => 'A size changed. Please review the selected product.']);
            }
            $snapshots[$index] = ['catalog_item_id' => $id, 'sku' => $item->sku];
            if ($product->track_stock) {
                $quantities[$id] = ($quantities[$id] ?? 0) + $line['quantity'];
            }
        }

        $byIntent = $intent && $order;
        $prior = DB::table('inventory_holds')->where($byIntent ? 'intent_id' : 'reference', $byIntent ? $intent : $reference)
            ->orderBy('item_id')->lockForUpdate()->get()->keyBy('item_id');
        if ($prior->isNotEmpty() && $prior->pluck('quantity', 'item_id')->all() != $quantities) {
            throw ValidationException::withMessages(['items' => 'The reserved basket has changed. Restart checkout.']);
        }
        foreach ($items as $productId => $balances) {
            $changed = false;
            foreach ($balances as $item) {
                $qty = $quantities[$item->id] ?? 0;
                if (! $qty) {
                    continue;
                }
                $hold = $prior->get($item->id);
                if ($hold) {
                    if ($hold->status !== 'held' || $hold->intent_id !== $intent) {
                        throw ValidationException::withMessages(['items' => 'This reservation has closed. Restart checkout.']);
                    }
                    if ($order) {
                        DB::table('inventory_holds')->where('id', $hold->id)->update([
                            'status' => 'ordered', 'order_id' => $order->id, 'expires_at' => null, 'updated_at' => now(),
                        ]);
                    }

                    continue;
                }
                if ($item->available() === null || $qty > $item->available()) {
                    throw ValidationException::withMessages(['items' => 'Insufficient stock. Please review your basket.']);
                }
                $before = $item->balance();
                $item->held += $qty;
                $item->record('reserve', 'reserve:'.$reference, $before);
                DB::table('inventory_holds')->insert([
                    'item_id' => $item->id, 'reference' => $reference, 'quantity' => $qty,
                    'intent_id' => $intent, 'order_id' => $order?->id, 'status' => $order ? 'ordered' : 'held',
                    'expires_at' => $order ? null : now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $changed = true;
            }
            if ($changed) {
                $this->catalog->project($products[$productId], $balances);
            }
        }

        return $order ? $snapshots : $quantities;
    }

    public function finishOrder(Order $order): void
    {
        $this->finish('order_id', $order->id, 'ordered', $order->status === 'cancelled' ? 'released' : 'dispatched');
    }

    public function releaseCancelledIntent(string $intent): void
    {
        $this->finish('intent_id', $intent, 'held', 'released');
    }

    private function finish(string $column, string|int $key, string $from, string $to): void
    {
        DB::transaction(function () use ($column, $key, $from, $to) {
            $query = DB::table('inventory_holds')->where($column, $key)->where('status', $from);
            $ids = (clone $query)->join('catalog_items', 'inventory_holds.item_id', '=', 'catalog_items.id')
                ->pluck('product_id');
            $products = Product::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            foreach ($products as $product) {
                $items = $product->catalogItems()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $holds = (clone $query)->whereIn('item_id', $items->keys())->lockForUpdate()->get();
                foreach ($holds as $hold) {
                    $item = $items[$hold->item_id];
                    $before = $item->balance();
                    $item->held -= $hold->quantity;
                    if ($to === 'dispatched') {
                        $item->on_hand -= $hold->quantity;
                    }
                    $item->record($to, $to.':'.$hold->id, $before);
                    DB::table('inventory_holds')->where('id', $hold->id)->update([
                        'status' => $to, 'expires_at' => null, 'updated_at' => now(),
                    ]);
                }
                if ($holds->isNotEmpty()) {
                    $this->catalog->project($product, $items->all());
                }
            }
        }, 3);
    }
}
