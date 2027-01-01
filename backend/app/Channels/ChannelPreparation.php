<?php

namespace App\Channels;

use App\Models\CatalogItem;
use App\Models\ChannelListing;
use App\Models\Product;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Local item details and seller decisions. No provider access or publication. */
class ChannelPreparation
{
    public const FIELDS = [
        'brand', 'manufacturer', 'gtin', 'mpn', 'gtin_exemption', 'amazon_category', 'ebay_category',
        'unit_cost_pence', 'packaging_pence', 'shipping_cost_pence', 'amazon_fee_bps', 'ebay_fee_bps',
        'amazon_match', 'ebay_match', 'amazon_listing_id', 'ebay_listing_id',
    ];

    private const MARKETS = ['amazon' => 'amazon-uk', 'ebay' => 'ebay-uk'];

    public static function validGtin(string $gtin): bool
    {
        if (! in_array(strlen($gtin), [8, 12, 13, 14], true) || ! ctype_digit($gtin) || trim($gtin, '0') === '') {
            return false;
        }
        $sum = 0;
        foreach (str_split(strrev($gtin)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 ? 3 : 1);
        }

        return $sum % 10 === 0;
    }

    public function forItems(iterable $items): array
    {
        $items = collect($items)->keyBy('id');
        if ($items->isEmpty()) {
            return [];
        }
        $profiles = $this->profiles($items->keys()->all());
        $matches = $this->candidates($items->pluck('sku')->all(), array_column($profiles, 'gtin'));
        $drafts = DB::table('channel_listings')->whereIn('item_id', $items->keys())
            ->whereIn('channel', array_values(self::MARKETS))->get()->groupBy('item_id');
        $result = [];
        foreach ($items as $id => $item) {
            $balances = $item->only('amazon_allocated', 'ebay_allocated');
            $planned = $balances;
            $approved = [];
            $limits = [];
            $selected = collect($drafts->get($id, []))->keyBy('channel');
            foreach (self::MARKETS as $market => $channel) {
                $draft = $selected->get($channel);
                $field = $market.'_allocated';
                if (ChannelListing::shares($draft, $item->$field)) {
                    $limits[$market] = $draft?->planned_units === null ? null : (int) $draft->planned_units;
                    if ($draft && $profiles[$id][$market.'_match'] !== 'external') {
                        $planned[$field] = ChannelListing::offered($item, $limits[$market]);
                    }
                }
                if (! $draft) {
                    continue;
                }
                if ($draft->approved_at) {
                    $approved[] = $market;
                } elseif (! array_key_exists($market, $limits) && $draft->planned_units !== null) {
                    $planned[$market.'_allocated'] = (int) $draft->planned_units;
                }
            }
            $result[$id] = [
                'preparation' => $profiles[$id] + $planned,
                'reserved' => $balances, 'approved' => $approved, 'stock_limits' => $limits,
                'matches' => $matches($item->sku, $profiles[$id]['gtin']),
            ];
        }

        return $result;
    }

    private function profiles(array $ids): array
    {
        $defaults = ['amazon_match' => 'unreviewed', 'ebay_match' => 'unreviewed'] + array_fill_keys(self::FIELDS, null);
        $profiles = array_fill_keys($ids, $defaults);
        foreach (DB::table('channel_item_profiles')->whereIn('item_id', $ids)->get() as $row) {
            $profiles[$row->item_id] = Arr::only((array) $row, self::FIELDS);
        }

        return $profiles;
    }

    /** Look up imported offers before the draft row has an inventory ID. Saving rechecks the match. */
    public function previewMatches(string $sku, ?string $gtin): array
    {
        if ($gtin !== null && ! self::validGtin($gtin)) {
            $gtin = null;
        }

        return $this->candidates([$sku], [$gtin])($sku, $gtin);
    }

    /** Batched exact matches only. A SKU and a GTIN can point to the same offer. */
    private function candidates(array $skus, array $gtins, bool $lock = false): \Closure
    {
        $offers = DB::table('channel_candidate_offers')->whereIn('channel', array_values(self::MARKETS))
            ->where(fn ($query) => $query->whereIn('sku', $skus)->orWhereIn('gtin', array_filter($gtins)))
            ->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->get();
        $bySku = $byGtin = [];
        foreach ($offers as $offer) {
            if ($offer->sku) {
                $bySku[$offer->sku][$offer->id] = $offer;
            }
            if ($offer->gtin && self::validGtin($offer->gtin)) {
                $byGtin[$offer->gtin][$offer->id] = $offer;
            }
        }

        return static function (string $sku, ?string $gtin) use ($bySku, $byGtin): array {
            $matches = array_fill_keys(array_values(self::MARKETS), []);
            foreach (($bySku[$sku] ?? []) + ($byGtin[$gtin] ?? []) as $offer) {
                $match = Arr::only((array) $offer, ['listing_id', 'sku', 'title']);
                if ($offer->created_at && (! $offer->manageable || ($offer->channel === 'ebay-uk' && ! $offer->live))) {
                    $match['read_only'] = true;
                }
                if ($offer->sku !== $sku) {
                    $match['conflict'] = true;
                    $match['sku_mismatch'] = true;
                }
                if ($gtin !== null && filled($offer->gtin) && $offer->gtin !== $gtin) {
                    // A matching SKU is still a duplicate risk, but a conflicting
                    // barcode must be resolved before attaching that listing.
                    $match['conflict'] = true;
                }
                $matches[$offer->channel][] = $match;
            }

            return $matches;
        };
    }

    public function assertUnlinked(CatalogItem $item): void
    {
        if ($item->channelDrafts()->whereNotNull('approved_at')->exists()
            || DB::table('channel_item_profiles')->where('item_id', $item->id)
                ->where(fn ($query) => $query->whereNotNull('amazon_listing_id')->orWhereNotNull('ebay_listing_id'))->exists()) {
            throw ValidationException::withMessages(['preparation_changes' => "Remove the listing link for {$item->sku} before changing or retiring this item."]);
        }
    }

    /** Called before recording a single combined, locked stock adjustment. */
    public function allocate(CatalogItem $item, array $patch): void
    {
        foreach (self::MARKETS as $market => $channel) {
            $field = $market.'_allocated';
            if (! array_key_exists($field, $patch)) {
                continue;
            }
            $units = (int) $patch[$field];
            $draft = $item->channelDrafts->firstWhere('channel', $channel);
            if (ChannelListing::shares($draft, $item->$field)) {
                // The draft may be created later in this transaction. Validate caps there.
                continue;
            }
            if ($patch[$field] === null) {
                throw ValidationException::withMessages(['preparation_changes' => 'Release reserved stock before switching to shared stock.']);
            }
            if ($draft?->approved_at) {
                if ($units < $item->$field || ($units !== $item->$field && ! in_array($draft->sync_state, ['synced', 'pending'], true))) {
                    throw ValidationException::withMessages(['preparation_changes' => 'Withdraw the listing and confirm closure before releasing reserved units. Only active or pending listings can be restocked.']);
                }
                $item->$field = $units;
            } elseif ($units === 0) {
                // Pre-sync reservations remain protected until explicitly released.
                $item->$field = 0;
            } elseif ($item->$field && $units !== $item->$field) {
                throw ValidationException::withMessages(['preparation_changes' => 'Release the existing reservation before changing the draft quantity.']);
            }
        }
        if ($item->amazon_allocated < 0 || $item->ebay_allocated < 0 ||
            ($item->allocated() && ($item->available() === null || $item->available() < 0))) {
            throw ValidationException::withMessages(['preparation_changes' => "Check tracking and allocations for {$item->sku}. Leave enough physical stock for held units and safety stock."]);
        }
    }

    /** Called after draft changes, inside the same product and stock transaction. */
    public function save(Product $product, array $changes, array $drafts, ?int $actor): void
    {
        if (! $changes && ! $drafts) {
            return;
        }
        $patches = array_column($changes, null, 'item_id');
        $ids = array_unique([...array_keys($patches), ...array_column($drafts, 'item_id')]);
        $items = $product->catalogItems()->whereIn('id', $ids)->with('channelDrafts')->get()->keyBy('id');
        if (count($patches) !== count($changes) || array_diff($ids, $items->keys()->all())) {
            throw ValidationException::withMessages(['preparation_changes' => 'Edit each existing item on this product once.']);
        }
        foreach ($items as $item) {
            $patch = $patches[$item->id] ?? [];
            foreach (self::MARKETS as $market => $channel) {
                $draft = $item->channelDrafts->firstWhere('channel', $channel);
                $field = $market.'_allocated';
                if (($item->$field || ($patch[$field] ?? 0)) && ! $draft) {
                    throw ValidationException::withMessages(['preparation_changes' => "Select the $channel draft or release its allocation for {$item->sku}."]);
                }
                if (! $draft || ! array_key_exists($field, $patch)) {
                    continue;
                }
                if (ChannelListing::shares($draft, $item->$field)) {
                    $limit = $patch[$field] === null ? null : (int) $patch[$field];
                    if ($limit > max(0, (int) $item->available())) {
                        throw ValidationException::withMessages(['preparation_changes' => "The $channel limit exceeds available stock for {$item->sku}."]);
                    }
                    $oldLimit = $draft->planned_units;
                    $draft->planned_units = $limit;
                    if ($draft->isDirty('planned_units')) {
                        $draft->save();
                        DB::table('channel_events')->insert([
                            'item_id' => $item->id, 'channel' => $channel, 'action' => 'stock_limit', 'admin_id' => $actor,
                            'revision' => $product->inventory_version, 'created_at' => now(),
                            'before' => json_encode(['limit' => $oldLimit]), 'after' => json_encode(['limit' => $limit]),
                        ]);
                        if ($draft->approved_at) {
                            StockSync::changed($item, $channel);
                        }
                    }
                } elseif (! $draft->approved_at) {
                    $draft->planned_units = (int) $patch[$field];
                    $draft->save();
                }
            }
        }
        if (! $patches) {
            return;
        }
        $profiles = $this->profiles(array_keys($patches));
        $candidates = $this->candidates($items->pluck('sku')->all(), [...array_column($profiles, 'gtin'), ...array_column($patches, 'gtin')], true);
        foreach ($patches as $id => $patch) {
            $item = $items[$id];
            $before = $profiles[$id];
            $after = array_replace($before, Arr::only($patch, self::FIELDS));
            foreach (['unit_cost_pence', 'packaging_pence', 'shipping_cost_pence', 'amazon_fee_bps', 'ebay_fee_bps'] as $field) {
                if (isset($after[$field])) {
                    $after[$field] = (int) $after[$field];
                }
            }
            $matches = $candidates($item->sku, $after['gtin']);
            foreach (self::MARKETS as $market => $channel) {
                $decision = $after[$market.'_match'];
                $listing = $market.'_listing_id';
                $offers = $matches[$channel];
                $draft = $item->channelDrafts->firstWhere('channel', $channel);
                if ($draft?->approved_at && ($decision !== $before[$market.'_match'] || $before[$listing] !== $after[$listing]
                    || $before['gtin'] !== $after['gtin'])) {
                    throw ValidationException::withMessages(['preparation_changes' => 'Withdraw this listing before changing its identity.']);
                }
                if ($decision === 'external' && ($item->{$market.'_allocated'} || $draft?->planned_units)) {
                    throw ValidationException::withMessages(['preparation_changes' => "Release the $channel allocation before leaving {$item->sku} externally managed."]);
                }
                // A changed snapshot must never trap allocated units. Allow
                // release and unrelated edits while the decision needs review.
                $review = array_key_exists($market.'_match', $patch) || array_key_exists($listing, $patch)
                    || $before['gtin'] !== $after['gtin'] || (array_key_exists($market.'_allocated', $patch)
                        && ($patch[$market.'_allocated'] === null || $patch[$market.'_allocated'] > 0));
                if ($review && $decision === 'new' && $offers) {
                    throw ValidationException::withMessages(['preparation_changes' => "Review existing $channel offers for {$item->sku} before creating a new listing."]);
                }
                if ($decision === 'link') {
                    if (! $review) {
                        continue;
                    }
                    $candidate = collect($offers)->first(fn ($offer) => $offer['listing_id'] === $after[$listing]);
                    if (! $candidate) {
                        throw ValidationException::withMessages(['preparation_changes' => "Select an existing $channel offer matching {$item->sku} or its GTIN."]);
                    }
                    if (! empty($candidate['conflict'])) {
                        throw ValidationException::withMessages(['preparation_changes' => "The $channel listing for {$item->sku} has a different SKU or GTIN. Check both identifiers before linking."]);
                    }
                } elseif (isset($patch[$listing])) {
                    throw ValidationException::withMessages(['preparation_changes' => 'A listing ID is only valid when linking an existing offer.']);
                } else {
                    $after[$listing] = null;
                }
            }
            if ($before === $after) {
                continue;
            }
            $key = ['item_id' => $id];
            try {
                // Do not use a multi-key upsert here. A conflicting seller ID
                // must fail, never update a different item's existing link.
                DB::table('channel_item_profiles')->updateOrInsert($key, fn ($exists) => $after + ['updated_at' => now()] + ($exists ? [] : ['created_at' => now()]));
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['preparation_changes' => 'This listing is already linked to another item. Review the existing link.']);
            }
            DB::table('channel_events')->insert($key + [
                'channel' => 'catalogue', 'action' => 'save_preparation', 'admin_id' => $actor,
                'revision' => $product->inventory_version, 'created_at' => now(),
                'before' => json_encode($before, JSON_THROW_ON_ERROR), 'after' => json_encode($after, JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
