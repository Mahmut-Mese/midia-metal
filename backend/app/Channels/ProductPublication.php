<?php

namespace App\Channels;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Explicit QA publication. A channel failure cannot undo a committed website save. */
final class ProductPublication
{
    public function __construct(private AmazonSandbox $amazon, private ChannelApproval $approval) {}

    public static function ebayReady(): bool
    {
        return AmazonSandbox::available() && EbayEnvironment::sandbox()
            && ChannelApproval::enabled('ebay-uk') && ChannelApproval::snapshotTime('ebay-uk') !== null;
    }

    public function publish(Product $product, array $items, int $actor): array
    {
        $outcome = ['website' => (bool) $product->active, 'amazon' => [], 'other' => []];
        if (! AmazonSandbox::available() || ! $product->active) {
            return $outcome;
        }

        $offers = [];
        $amazon = [];
        $others = [];
        foreach ($items as $item) {
            $id = $item['item_id'];
            foreach ($item['drafts'] as $draft) {
                $channel = $draft['channel'];
                $issues = $item['readiness'][$channel];
                if ($channel !== 'amazon-uk') {
                    $others[] = ['item_id' => $id, 'channel' => $channel, 'sku' => $item['sku'], 'issues' => $issues];

                    continue;
                }
                $amazon[$id] = ['sku' => $item['sku'], 'status' => 'blocked', 'issues' => $issues];
                if (! $issues) {
                    $offers[$id] = [
                        'sku' => $item['sku'], 'title' => trim($product->name.' '.$item['size']),
                        'price_pence' => $draft['price_override_pence'] ?? $item['website_price_pence'],
                        'quantity' => $item['preparation']['amazon_allocated'],
                        'category' => $item['preparation']['amazon_category'],
                    ];
                }
            }
        }

        // A successful eBay stock reservation increments the product revision.
        // Record Amazon receipts against that final revision, never a later edit.
        foreach ($others as $row) {
            $status = 'blocked';
            if (! $row['issues'] && $row['channel'] === 'ebay-uk') {
                try {
                    $status = $this->queueEbay($product, $row, $actor);
                } catch (Throwable) {
                    $status = 'failed';
                }
            }
            $outcome['other'][] = $row + ['status' => $status];
        }

        $revision = (int) $product->inventory_version;
        $results = $offers && Product::whereKey($product->id)->where('active', true)
            ->where('inventory_version', $revision)->exists() ? $this->amazon->submit($offers) : [];
        $events = [];
        foreach (array_keys($offers) as $id) {
            $status = ($results[$id] ?? false) ? 'accepted' : 'failed';
            $amazon[$id]['status'] = $status;
            $events[] = [
                'item_id' => $id, 'channel' => 'amazon-uk', 'action' => 'sandbox_'.$status,
                'revision' => $revision, 'admin_id' => $actor, 'created_at' => now(),
            ];
        }
        if ($events) {
            // Never promote a static acknowledgement to a real listing approval or reserve stock.
            DB::table('channel_events')->insert($events);
        }
        $outcome['amazon'] = array_values($amazon);

        return $outcome;
    }

    /** Keep the seller, snapshot, stock and order sync checks of the existing approval flow. */
    private function queueEbay(Product $product, array $row, int $actor): string
    {
        if (! self::ebayReady()) {
            return 'blocked';
        }
        $item = $product->catalogItems->firstWhere('id', $row['item_id']);
        $listing = $item->channelDrafts->firstWhere('channel', 'ebay-uk');
        if ($listing->approved_at) {
            return $listing->approved_account === ChannelApproval::account('ebay-uk')
                && ! $listing->sync_issue && in_array($listing->sync_state, ['ready', 'pending', 'synced'], true)
                ? 'approved' : 'blocked';
        }

        $token = ChannelApproval::reviewToken($listing, $product, 'approve');
        $this->approval->change('ebay-uk', $row['sku'], 'approve', $token, $actor);
        $product->inventory_version = (int) $product->inventory_version + 1;

        return 'approved';
    }

    public static function receipts(array $ids): array
    {
        return DB::table('channel_events')->whereIn('item_id', $ids)->where('channel', 'amazon-uk')
            ->whereIn('action', ['sandbox_accepted', 'sandbox_failed'])
            ->join('catalog_items as ci', 'ci.id', '=', 'channel_events.item_id')
            ->join('products as p', 'p.id', '=', 'ci.product_id')
            ->whereColumn('p.inventory_version', 'channel_events.revision')
            ->pluck('channel_events.action', 'channel_events.item_id')->all();
    }
}
