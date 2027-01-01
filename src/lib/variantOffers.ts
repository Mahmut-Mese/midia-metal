import { destinations } from "./adminChannels";
import type { SizeFacts } from "./channelDefaults";
import { inputValue, marketplaces, sharesStock, type Edit, type PreparationEdits } from "./channelPreparation";
import { channelChanges, productPreparationChanges } from "@/components/admin/ProductChannels";
import { channelItems, draftFor, websitePrice, type Changes, type ChannelItem, type ChannelProduct } from "./channelSelection";

// Stable while the form is open, even if other rows are inserted or removed.
// The API assigns the permanent item ID and SKU.
let nextKey = 0;
export const newVariantKey = () => "new:" + ++nextKey;

export function withPendingOffers(product: ChannelProduct, publication = false) {
    if (!product || product.price_on_request) return product;
    // An inventory review describes the published rows. QA prepares the rows in the editor.
    if (publication && product.inventory_review) product = { ...product, inventory_review: undefined };
    if (!publication && (!product.id || product.inventory_version === 0 || product.inventory_review)) return product;
    const pending: ChannelItem[] = [];
    product.variants?.forEach((row, index) => {
        if (!row.client_key || row.item_id) return;
        pending.push({
            item_id: row.client_key, sku: "Row " + (index + 1),
            size: Object.values(row.attributes ?? {}).join(" · ") || row.value || "",
            website_price_pence: websitePrice(product, row.price) ?? 0,
            issues: [], drafts: [], preparation: {}, stock_limits: { amazon: null, ebay: null },
        });
    });
    return pending.length ? { ...product, channel_items: [...(product.channel_items ?? []), ...pending] } : product;
}

// A new size follows product-wide selections. Start with its own website price
// and shared stock, without copying another item's caps, overrides or listing ID.
export function inheritOffers(product: ChannelProduct, key: string, changes: Changes, edits: PreparationEdits, publication = false) {
    if ((!publication && (!product.id || product.inventory_version === 0)) || product.price_on_request || product.inventory_review)
        return { changes, edits };
    const items = channelItems(product);
    const next = { ...changes };
    for (const channel of destinations) {
        // Before the first size, the product-level selection may already include a price.
        if (!items.length) {
            const initial = changes[channel];
            if (publication && initial?.selected) next[key + channel] = { ...initial, item_id: key };
        } else if (items.every(item => draftFor(changes, item, channel).selected))
            next[key + channel] = { item_id: key, channel, selected: true, price: "" };
    }
    return { changes: next, edits };
}

// Snapshot the displayed values, including edits made since opening the form.
// Keep the new item's listing identity, approvals and reservations independent.
export function copyOffers(source: ChannelItem, key: string, changes: Changes, edits: PreparationEdits) {
    const next = { ...changes };
    const edit = edits[source.item_id] ?? {};
    const copy: Edit = {};
    for (const channel of destinations) {
        const offer = draftFor(changes, source, channel);
        if (offer.selected) next[key + channel] = { ...offer, item_id: key };
    }
    for (const field of ["brand", "manufacturer", "amazon_category", "ebay_category"] as const) {
        const value = inputValue(source, edit, field);
        if (value || field in edit) copy[field] = value;
    }
    for (const market of marketplaces) {
        if (!next[key + market + "-uk"]) continue;
        const field = `${market}_allocated` as const;
        // Clones start with no stock. Cap previously limited offers at zero
        // until this size gets its own limit. Only uncapped offers follow All.
        const limit = edit[field] ?? String(source.stock_limits?.[market] ?? "all");
        copy[field] = sharesStock(source, market) && limit === "all" ? "all" : "0";
    }
    return { changes: next, edits: Object.keys(copy).length ? { ...edits, [key]: copy } : edits };
}

// Resolve positions only after the storage mapper has produced the final row order.
// Ignore pending edits from a removed size or the inactive variant layout.
export function offerChangesForSave(product: ChannelProduct, rows: SizeFacts[], changes: Changes, edits: PreparationEdits) {
    const indices = new Map<string, number>();
    if (!product.price_on_request && !product.inventory_review) {
        rows.forEach((row, index) => {
            if (row.client_key && !row.item_id) indices.set(row.client_key, index);
        });
    }
    const active = (key: string) => !key.startsWith("new:") || indices.has(key);
    const current = Object.fromEntries(Object.entries(changes).filter(([, change]) => change.item_id && active(change.item_id)));
    const preparation = Object.fromEntries(Object.entries(edits).filter(([key]) => active(key)));
    function target(patch: Record<string, unknown>) {
        const { item_id, ...fields } = patch;
        const index = indices.get(String(item_id));
        return index === undefined ? patch : { variant_index: index, ...fields };
    }
    return {
        channels: channelChanges(current).map(target),
        preparation: productPreparationChanges(product, current, preparation).map(target),
    };
}
