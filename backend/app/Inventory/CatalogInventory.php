<?php

namespace App\Inventory;

use App\Models\CatalogItem;
use App\Models\Product;
use App\Support\ProductVariantResolver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * One catalogue ID per physical size or complete combination. The public
 * stock fields are projections. Only the admin form edits the on-hand count.
 */
class CatalogInventory
{
    private const INPUTS = ['item_id', 'sku', 'safety_stock'];

    public function adminPayload(Product $product): array
    {
        $payload = $product->toArray();
        $payload['inventory_version'] = (int) $product->inventory_version;
        if (! $product->inventory_version && ! $product->price_on_request) {
            try {
                $this->checkExistingRows($product);
            } catch (ValidationException $error) {
                $payload['inventory_review'] = $error->getMessage();
            }
        }
        $items = $product->catalogItems->keyBy('id');
        $attributes = static function (array $row, CatalogItem $item): array {
            $row['item_id'] = $item->id;
            $row['sku'] = $item->sku;
            $row['safety_stock'] = $item->safety_stock;
            $row['held_stock'] = $item->held;
            $row['allocated_stock'] = $item->allocated();
            $row['available_stock'] = $item->available();

            return $row;
        };

        if (! $product->variants && $items->count() === 1) {
            $payload = $attributes($payload, $items->first());
            $payload['stock_quantity'] = $items->first()->on_hand ?? $product->stock_quantity;
        }
        foreach ($product->variants ?? [] as $index => $variant) {
            if ($item = $items->get($variant['item_id'] ?? '')) {
                $variant['stock'] = $item->on_hand ?? ($variant['stock'] ?? null);
                $payload['variants'][$index] = $attributes($variant, $item);
            }
        }

        return $payload;
    }

    /** Called after normalisation, before the editable projection is persisted. */
    public function save(Product $product, array $fields, ?int $actor): Product
    {
        try {
            return DB::transaction(function () use ($product, $fields, $actor) {
                if ($product->exists) {
                    $product = Product::lockForUpdate()->findOrFail($product->id);
                    if (isset($fields['inventory_version']) && (int) $fields['inventory_version'] !== (int) $product->inventory_version) {
                        throw new ConflictHttpException('This product or its stock changed. Reopen the product before saving.');
                    }
                }
                $previouslyTracked = $product->track_stock;
                $product->fill(Arr::except($fields, [...self::INPUTS, 'inventory_version']));
                if (! $product->exists) {
                    $product->save();
                }

                $this->synchronise($product, $fields, $actor, (bool) $previouslyTracked);

                return $product;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'sku')) {
                throw $e;
            }
            throw ValidationException::withMessages(['sku' => 'This SKU has already been assigned. Choose a unique SKU.']);
        }
    }

    /** Existing rows are enrolled only by an explicit command or an admin save. */
    public function initialise(int $id, bool $apply): bool
    {
        return DB::transaction(function () use ($id, $apply) {
            $product = Product::lockForUpdate()->findOrFail($id);
            if ($product->price_on_request || $product->inventory_version) {
                return false;
            }
            $this->checkExistingRows($product);
            if ($apply) {
                Product::withoutTimestamps(fn () => $this->synchronise($product, [], null, false));
            }

            return true;
        });
    }

    private function checkExistingRows(Product $product): void
    {
        foreach ($product->variants ?? [] as $variant) {
            if (! is_array($variant) || ! empty($variant['item_id']) || ! empty($variant['sku'])) {
                throw ValidationException::withMessages(['variants' => 'Review existing item identifiers or invalid rows before enrolment.']);
            }
        }
        $this->rows($product, []);
    }

    private function rows(Product $product, array $fields): array
    {
        if ($product->price_on_request) {
            return [];
        }
        $variants = $product->variants ?: [Arr::only($fields, self::INPUTS) + ['stock' => $product->stock_quantity]];
        $combination = ProductVariantResolver::usesCombinationMode($product);
        $options = ProductVariantResolver::optionNames($product);
        if (! $combination && count($options) > 1) {
            throw ValidationException::withMessages(['variants' => 'Use a complete combination for each sellable item before assigning SKUs.']);
        }

        $rows = [];
        foreach ($variants as $index => $variant) {
            $selection = [];
            if ($product->variants) {
                $selection = $combination ? ProductVariantResolver::attributesForVariant($variant)
                    : [trim((string) ($variant['option'] ?? '')) => trim((string) ($variant['value'] ?? ''))];
                ksort($selection);
                if (isset($selection['']) || in_array('', $selection, true) || array_diff($options, array_keys($selection))) {
                    throw ValidationException::withMessages(['variants' => 'Complete the options for each inventory item.']);
                }
            }
            $key = json_encode($selection, JSON_THROW_ON_ERROR);
            if (isset($rows[$key])) {
                $first = $rows[$key][0] + 1;
                $second = $index + 1;
                throw ValidationException::withMessages(['variants' => "Rows $first and $second have identical options. Check the physical items and correct the rows before assigning SKUs."]);
            }
            if ($product->track_stock && filter_var($variant['stock'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => 2147483647],
            ]) === false) {
                throw ValidationException::withMessages(['stock' => 'Enter a physical stock count for every size before enabling tracking. Use 0 for sold out.']);
            }
            $rows[$key] = [$index, $variant, $selection];
        }

        return $rows;
    }

    private function synchronise(Product $product, array $fields, ?int $actor, bool $previouslyTracked): void
    {
        $rows = $this->rows($product, $fields);
        $existing = $product->catalogItems()->lockForUpdate()->get()->keyBy('id');
        $version = (int) $product->inventory_version;
        $key = 'product:'.$product->id.':'.($version + 1);
        $variants = $product->variants;
        $used = [];
        $items = [];

        foreach ($rows as [$index, $row, $selector]) {
            $id = $row['item_id'] ?? null;
            // Old forms can still save an unchanged selection. Never infer a rename
            // or reuse an ID for a different option by position or price.
            if (! $id) {
                $match = $existing->first(fn ($candidate) => $candidate->selection == $selector);
                if ($match && isset($fields['inventory_version'])) {
                    throw ValidationException::withMessages(['item_id' => 'This size already has an inventory item. Reopen the product to keep its SKU.']);
                }
                $id = $match?->id;
            }
            if ($id && (! isset($existing[$id]) || isset($used[$id]))) {
                throw ValidationException::withMessages(['item_id' => 'Invalid or repeated inventory item. Reopen this product.']);
            }
            $item = $id ? $existing[$id] : new CatalogItem;
            $before = $item->exists ? $item->balance() : [];
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            if ($sku === '') {
                $sku = $item->sku ?? 'MM-'.$product->id.'-'.strtoupper(Str::random(8));
            }
            if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,39}$/D', $sku)) {
                throw ValidationException::withMessages(['sku' => 'Use up to 40 letters, numbers, dots, underscores or hyphens for the SKU.']);
            }

            $item->product_id = $product->id;
            $item->selection = $selector;
            $item->sku = $sku;
            $item->on_hand = $product->track_stock ? $row['stock'] : null;
            $item->safety_stock = $product->track_stock ? (int) ($row['safety_stock'] ?? $item->safety_stock) : 0;
            $identityChanged = $id && ($item->getOriginal('selection') != $selector || $item->isDirty('sku'));
            if ((! $product->track_stock || $identityChanged) && ($item->held || $item->allocated())) {
                throw ValidationException::withMessages(['stock' => 'This item has reservations or allocations. Keep its SKU, options and tracking unchanged.']);
            }
            if ($identityChanged && $this->hasOpenOrder($item)) {
                throw ValidationException::withMessages(['sku' => 'An open order uses this SKU. Keep the SKU and options unchanged.']);
            }
            if ($version && ! isset($fields['inventory_version']) && (! $id || $before !== $item->balance() || $item->getOriginal('selection') != $selector)) {
                throw new ConflictHttpException('Load the current inventory version before changing stock or SKUs.');
            }
            $item->record($id ? 'admin_adjustment' : 'initialise', $key, $before, $actor);
            if (($before['sku'] ?? null) !== $sku) {
                DB::table('inventory_skus')->insert(['sku' => $sku, 'item_id' => $item->id]);
            }
            $used[$item->id] = true;
            $items[$item->id] = $item;
            if ($variants) {
                $variants[$index] = Arr::except($row, self::INPUTS) + ['item_id' => $item->id];
                if (! $product->track_stock && $previouslyTracked) {
                    $variants[$index]['stock'] = null;
                }
            }
        }
        foreach ($existing as $item) {
            if (! isset($used[$item->id])) {
                if (! isset($fields['inventory_version'])) {
                    throw new ConflictHttpException('Reload the product before removing a stock item.');
                }
                $this->retire($item, $key, $actor);
            }
        }
        if (! $rows) {
            $product->variants = $variants ? array_map(fn ($v) => Arr::except($v, self::INPUTS), $variants) : null;
        } else {
            $product->variants = $variants;
        }
        if (! $product->track_stock && $previouslyTracked) {
            $product->stock_quantity = null;
        }
        $this->project($product, $items);
    }

    /** Project the locked balances for the existing storefront, basket and feeds. */
    public function project(Product $product, array $items): void
    {
        if ($items && $product->track_stock) {
            if ($product->variants) {
                $variants = $product->variants;
                foreach ($variants as &$variant) {
                    $variant['stock'] = $items[$variant['item_id']]->available();
                }
                $product->variants = $variants;
            }
            $product->stock_quantity = array_sum(array_map(fn ($item) => $item->available(), $items));
            if ($product->stock_quantity > 2147483647) {
                throw ValidationException::withMessages(['stock' => 'The combined stock count is too large.']);
            }
        }
        $product->inventory_version = (int) $product->inventory_version + 1;
        $product->save();
    }

    private function retire(CatalogItem $item, string $key, ?int $actor): void
    {
        if ($item->held || $item->allocated() || $item->on_hand > 0 || $this->hasOpenOrder($item)) {
            throw ValidationException::withMessages(['stock' => "Clear stock, open orders and outstanding reservations for {$item->sku} before removal."]);
        }
        $before = $item->balance();
        $item->retired_at = now();
        $item->record('retired', $key, $before, $actor);
    }

    private function hasOpenOrder(CatalogItem $item): bool
    {
        return DB::table('order_items')->join('orders', 'order_items.order_id', '=', 'orders.id')
            ->where('order_items.catalog_item_id', $item->id)
            ->whereNotIn('orders.status', ['cancelled', 'collected', 'delivered', 'shipped'])->exists();
    }

    public function remove(Product $product, ?int $actor): void
    {
        DB::transaction(function () use ($product, $actor) {
            $product = Product::lockForUpdate()->findOrFail($product->id);
            foreach ($product->catalogItems()->lockForUpdate()->get() as $item) {
                $this->retire($item, 'delete:'.$product->id, $actor);
            }
            $product->delete();
        });
    }

    public function duplicate(Product $product, ?int $actor): Product
    {
        return DB::transaction(function () use ($product, $actor) {
            $copy = $product->replicate(['inventory_version']);
            $copy->name .= ' (Copy)';
            $copy->slug = Str::slug($copy->name).'-'.Str::random(4);
            $copy->active = false;
            $copy->stock_quantity = $copy->track_stock ? 0 : null;
            $copy->variants = $copy->variants ? array_map(function ($variant) use ($copy) {
                $variant = Arr::except($variant, self::INPUTS);
                $variant['stock'] = $copy->track_stock ? 0 : null;

                return $variant;
            }, $copy->variants) : null;
            $copy->save();
            $this->synchronise($copy, [], $actor, false);

            return $copy;
        });
    }
}
