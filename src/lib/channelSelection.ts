import type { Destination } from "./adminChannels";
import type { ProductFacts, SizeFacts } from "./channelDefaults";
import { allocation, sharesStock, type PreparationEdits, type PreparedItem, type Stock } from "./channelPreparation";
import type { QuantityPriceTierDraft } from "@/components/admin/QuantityPricingEditor";

type Draft = { channel: Destination; price_override_pence: number | null };
export type ChannelItem = PreparedItem & {
    size: string; website_price_pence: number;
    issues: string[]; drafts: Draft[];
};
export type ChannelProduct = Stock & Omit<ProductFacts, "variants" | "channel_items"> & {
    id?: number; item_id?: string; sku?: string; product_code?: string; active?: boolean; price_on_request?: boolean;
    channel_items?: ChannelItem[]; price?: string;
    inventory_review?: string; inventory_version?: number;
    track_stock?: boolean; stock_quantity?: Stock["stock"];
    variants?: (Stock & SizeFacts & { price?: string })[]; quantity_price_tiers?: QuantityPriceTierDraft[];
};
// A new product has a single set of destinations until the server assigns size IDs.
export type Change = { item_id?: string; channel: Destination; selected: boolean; price: string };
export type Changes = Record<string, Change>;

export function draftFor(changes: Changes, row: ChannelItem | undefined, channel: Destination): Change {
    const saved = row?.drafts.find(entry => entry.channel === channel);
    return changes[(row?.item_id ?? "") + channel] ?? {
        item_id: row?.item_id, channel, selected: Boolean(saved),
        price: saved?.price_override_pence ? (saved.price_override_pence / 100).toFixed(2) : "",
    };
}

export function websitePrice(product: ChannelProduct, variantPrice?: string, item?: ChannelItem) {
    const tier = product.quantity_price_tiers?.find(row => Number(row.min_quantity) === 1);
    const amount = Number(String(tier?.price ?? (variantPrice || product.price || "")).replace(/[£,]/g, ""));
    return Number.isFinite(amount) && amount > 0 ? Math.round(amount * 100) : item?.website_price_pence;
}

// Removing a dedicated allocation releases the plan. Shared limits reset to All.
export function updateChannel(changes: Changes, edits: PreparationEdits, items: (ChannelItem | undefined)[],
    channel: Destination, patch: Partial<Pick<Change, "price" | "selected">>) {
    const next = { ...changes };
    let prepared = edits;
    for (const item of items) {
        const current = draftFor(changes, item, channel);
        if (patch.selected === current.selected && patch.price === undefined) continue;
        next[(current.item_id ?? "") + channel] = { ...current, ...patch };
        if (item && patch.selected === false && (channel === "amazon-uk" || channel === "ebay-uk")) {
            const market = channel === "amazon-uk" ? "amazon" : "ebay";
            const edit = edits[item.item_id] ?? {};
            const shared = sharesStock(item, market);
            if (shared || allocation(item, edit, market) !== 0) {
                if (prepared === edits) prepared = { ...edits };
                prepared[item.item_id] = { ...edit, [`${market}_allocated`]: shared ? "all" : "0" };
            }
        }
    }
    return { changes: next, edits: prepared };
}

// Only include items still present in the form. Unsaved variants use a stable client key.
export function channelItems(product: ChannelProduct) {
    const keys = product.variants?.length ? new Set(product.variants.map(row => row.item_id || row.client_key)) : null;
    return (product.channel_items ?? []).filter(item =>
        keys ? keys.has(item.item_id) : !product.item_id || item.item_id === product.item_id);
}
