import type { Destination } from "./adminChannels";

export const marketplaces = ["amazon", "ebay"] as const;
export type Marketplace = typeof marketplaces[number];
type TextField = "brand" | "manufacturer" | "gtin" | "gtin_exemption" | "mpn" |
    `${Marketplace}_category` | `${Marketplace}_listing_id`;
type CostField = "unit_cost_pence" | "packaging_pence" | "shipping_cost_pence" | `${Marketplace}_fee_bps`;
type Allocation = `${Marketplace}_allocated`;
export type Preparation = Partial<Record<TextField, string | null> &
    Record<Allocation | CostField, number | null> &
    Record<`${Marketplace}_match`, "unreviewed" | "link" | "new" | "external">>;
export type PreparedItem = {
    item_id: string;
    sku: string;
    preparation?: Preparation;
    reserved?: Record<Allocation, number>;
    // A missing key preserves a dedicated reservation. A null limit follows all available stock.
    stock_limits?: Partial<Record<Marketplace, number | null>>;
    approved?: Marketplace[];
    has_approved_listing?: boolean;
    matches?: Partial<Record<`${Marketplace}-uk`, { listing_id: string; sku: string; title: string; conflict?: boolean; sku_mismatch?: boolean }[]>>;
    readiness?: Partial<Record<Destination, string[]>>;
};
export type Edit = Partial<Record<keyof Preparation, string>>;
export type PreparationEdits = Record<string, Edit>;

const decimal = (key: string) => key.endsWith("_pence") || key.endsWith("_bps");
export function inputValue(item: PreparedItem, edit: Edit, key: keyof Preparation) {
    if (edit[key] != null) return edit[key];
    const saved = item.preparation?.[key];
    if (saved == null) return "";
    return decimal(key) ? (Number(saved) / 100).toFixed(2) : String(saved);
}

// Keep partial decimal input as text until saving. An explicit zero is a known
// cost, whereas a blank cost should never produce a profit projection.
export function hundredths(value: string, max = 99999999) {
    if (!/^\d+(?:\.\d{1,2})?$/.test(value)) return null;
    const scaled = Math.round(Number(value) * 100);
    return scaled <= max ? scaled : null;
}

export function allocation(item: PreparedItem, edit: Edit, marketplace: Marketplace) {
    const input = inputValue(item, edit, `${marketplace}_allocated`) || "0";
    return /^\d+$/.test(input) && Number(input) <= 2147483647 ? Number(input) : null;
}

export function allocationTotal(item: PreparedItem, edit: Edit) {
    const amazon = sharesStock(item, "amazon") ? 0 : allocation(item, edit, "amazon");
    const ebay = sharesStock(item, "ebay") ? 0 : allocation(item, edit, "ebay");
    return amazon == null || ebay == null ? null : amazon + ebay;
}

export function sharesStock(item: PreparedItem, market: Marketplace) {
    return item.stock_limits?.[market] !== undefined;
}

export function reservedUnits(item: PreparedItem, edit: Edit) {
    if (!item.reserved) return allocationTotal(item, edit);
    let total = 0;
    for (const market of marketplaces) {
        if (sharesStock(item, market)) continue;
        const units = allocation(item, edit, market);
        if (units == null) return null;
        const held = item.reserved[`${market}_allocated`];
        total += item.approved?.includes(market) ? Math.max(held, units) : units ? held : 0;
    }
    return total;
}

export function preparationChanges(items: PreparedItem[], edits: PreparationEdits) {
    return Object.entries(edits).map(([item_id, edit]) => {
        const item = items.find(row => row.item_id === item_id);
        if (!item) throw new Error("Reopen this product to check its sizes before saving.");
        const patch: Record<string, string | number | null> = { item_id };
        for (const [key, input] of Object.entries(edit)) {
            if (key === "amazon_allocated" || key === "ebay_allocated") {
                const market = key === "amazon_allocated" ? "amazon" : "ebay";
                if (sharesStock(item, market)) {
                    if (input === "all") {
                        patch[key] = null;
                        continue;
                    }
                    if (!input) throw new Error(`Enter a stock limit or choose All for ${item.sku}.`);
                }
                const count = allocation(item, edit, market);
                if (count == null) throw new Error(`Enter whole, non-negative stock allocations for ${item.sku}.`);
                patch[key] = count;
            } else if (decimal(key) && input !== "") {
                const fee = key.endsWith("_bps");
                const value = hundredths(input, fee ? 10000 : undefined);
                if (value == null) throw new Error(`Check costs and fees for ${item.sku}. Use up to two decimal places and fees from 0 to 100%.`);
                patch[key] = value;
            } else {
                patch[key] = input.trim() || null;
            }
        }
        return patch;
    });
}

export function estimateProfit(gross: number, marketplace: Marketplace, item: PreparedItem, edit: Edit) {
    const cost = hundredths(inputValue(item, edit, "unit_cost_pence"));
    const packaging = hundredths(inputValue(item, edit, "packaging_pence"));
    const shipping = hundredths(inputValue(item, edit, "shipping_cost_pence"));
    const feeRate = hundredths(inputValue(item, edit, `${marketplace}_fee_bps`), 10000);
    if (!gross || cost == null || packaging == null || shipping == null || feeRate == null) return null;
    const net = Math.round(gross / 1.2);
    const fee = Math.round(gross * feeRate / 10000);
    const profit = net - cost - packaging - shipping - fee;
    return { net, fee, profit, margin: (100 * profit / net).toFixed(1) };
}
