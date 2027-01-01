<?php

namespace App\Inventory;

use App\Channels\AmazonSandbox;
use App\Channels\ChannelDrafts;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Drafting changes to a visible product must never change inventory or the storefront. */
final class ProductEditDrafts
{
    public function __construct(private CatalogInventory $inventory) {}

    public function forProducts(array $ids): array
    {
        if (! AmazonSandbox::available() || ! $ids) {
            return [];
        }

        return DB::table('product_edit_drafts')->whereIn('product_id', $ids)->get()
            ->mapWithKeys(fn ($row) => [$row->product_id => [
                'token' => $row->token, 'inventory_version' => (int) $row->inventory_version,
                'fields' => json_decode($row->fields, true, 512, JSON_THROW_ON_ERROR),
            ]])->all();
    }

    public function save(Product $product, array $fields, ?int $actor): Product
    {
        $action = $fields['publication_action'] ?? null;
        $token = $fields['draft_token'] ?? null;
        unset($fields['publication_action'], $fields['draft_token']);

        if (! AmazonSandbox::available()) {
            return $this->inventory->save($product, $fields, $actor);
        }

        return DB::transaction(function () use ($product, $fields, $actor, $action, $token) {
            if ($product->exists) {
                $product = Product::lockForUpdate()->findOrFail($product->id);
                $draft = DB::table('product_edit_drafts')->where('product_id', $product->id)->lockForUpdate()->first();
                if ($draft?->token !== $token || ($draft && ! $action)) {
                    throw new ConflictHttpException('The draft changed. Reopen this product before saving.');
                }
                if (($draft && (int) $draft->inventory_version !== (int) $product->inventory_version)
                    || ($action && (int) $fields['inventory_version'] !== (int) $product->inventory_version)) {
                    throw new ConflictHttpException('The product or stock changed. Reopen the product to review the current version.');
                }
            }

            if ($action === 'draft') {
                // An approved offer can still trigger stock sync while its product is hidden.
                $published = $product->exists && ($product->active || $product->catalogItems()
                    ->whereHas('channelDrafts', fn ($query) => $query->whereNotNull('approved_at'))->exists());
                if (! $published) {
                    // Hidden products can receive real size IDs without appearing on the site.
                    $fields['active'] = false;
                    $product = $this->inventory->save($product, $fields, $actor, allowInitialOffers: true);
                    $fields = [];
                } else {
                    $this->assertPrivateTargets($product, $fields);
                }
                DB::table('product_edit_drafts')->updateOrInsert(['product_id' => $product->id], [
                    'fields' => json_encode($fields, JSON_THROW_ON_ERROR),
                    'inventory_version' => (int) $product->inventory_version,
                    'token' => (string) Str::uuid(), 'updated_at' => now(),
                ]);

                return $product;
            }

            // Publish and Make inactive both commit the editor's local settings.
            // Only ProductController's explicit publish path may submit an offer.
            $saved = $this->inventory->save($product, $fields, $actor, allowInitialOffers: in_array($action, ['publish', 'deactivate'], true));
            if ($token !== null) {
                DB::table('product_edit_drafts')->where('product_id', $saved->id)->delete();
            }

            return $saved;
        }, 3);
    }

    /** Validate references without enrolling unpublished sizes or changing the live inventory. */
    private function assertPrivateTargets(Product $product, array $fields): void
    {
        $changes = $fields['channel_changes'] ?? [];
        ChannelDrafts::assertSelections($changes);
        $offers = [...$changes, ...($fields['preparation_changes'] ?? [])];
        $rows = $fields['variants'] ?? [$fields];
        $ids = array_filter(array_column($rows, 'item_id'));
        $targets = array_column($offers, 'item_id');
        $indices = array_unique(array_column($offers, 'variant_index'));
        if (! $ids && ! $targets && (! $indices || ! $product->inventory_version)) {
            return;
        }

        $existing = $product->catalogItems()->get(['id', 'selection'])->keyBy('id');
        if (array_diff($targets, $ids) || array_diff($ids, $existing->keys()->all())) {
            throw ValidationException::withMessages(['item_id' => 'Choose an existing size of this product or add a new size.']);
        }
        foreach ($indices as $index) {
            $row = $rows[$index];
            $selection = $row['attributes'] ?? [$row['option'] => $row['value']];
            if ($existing->contains(fn ($item) => $item->selection == $selection)) {
                throw ValidationException::withMessages(['item_id' => 'This size already has an inventory item. Reopen the product to keep its SKU.']);
            }
        }
    }

    public function discard(Product $product, string $token): void
    {
        abort_unless(AmazonSandbox::available(), 404);
        $removed = DB::table('product_edit_drafts')->where(['product_id' => $product->id, 'token' => $token])->delete();
        abort_unless($removed === 1, 409, 'The draft changed. Reopen the product.');
    }
}
