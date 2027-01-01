import type { SizeFacts } from "@/lib/channelDefaults";

type Row = SizeFacts & { sku?: string; stock?: number | string | null };
type ReviewProduct = {
    variant_mode?: string; variant_options?: string[]; variants?: Row[];
    track_stock?: boolean; price_on_request?: boolean; inventory_version?: number; inventory_review?: string;
};

// The API review is for the published rows. An active product can have a
// completely different private draft while still awaiting inventory IDs.
export function currentInventoryReview(product: ReviewProduct | null, includeStock = true): string {
    if (!product || product.price_on_request || (product.inventory_version !== 0 && !product.inventory_review)) return "";
    const rows = product.variants ?? [];
    const combined = product.variant_mode === "combination";
    const options = product.variant_options ?? [];
    if (!rows.length) return "Add a size before assigning SKUs.";
    if (!combined && new Set(rows.map(row => row.option?.trim())).size > 1)
        return "Use a complete combination for each sellable item before assigning SKUs.";

    const seen = new Map<string, number>();
    for (const [i, row] of rows.entries()) {
        if (row.item_id || row.sku) return "Review existing item identifiers before assigning SKUs.";
        const values = combined ? options.map(name => row.attributes?.[name]?.trim()) : [row.option?.trim(), row.value?.trim()];
        if (values.some(value => !value)) return "Complete the options for row " + (i + 1) + ".";
        const key = JSON.stringify(values);
        const first = seen.get(key);
        if (first) return "Rows " + first + " and " + (i + 1) + " have identical options. Change the size or options, or remove the duplicate.";
        seen.set(key, i + 1);
    }
    if (combined && !options.length) return "Add a size or define options for this combination.";
    if (includeStock && product.track_stock && rows.some(row => row.stock == null || row.stock === "" || !Number.isInteger(Number(row.stock)) || Number(row.stock) < 0))
        return "Enter a stock count for every size. Use 0 for sold out.";
    return "";
}

// Compare the original data too. Normalising sizes and prices for the editor
// can hide a real difference in the imported rows.
export function repeatedRowCount(rows?: Row[] | null) {
    if (!rows || rows.length < 2 || !rows[0] || rows[0].item_id || rows[0].sku) return 0;
    // Local draft keys distinguish rows in React, not physical items.
    const comparable = (row: Row) => JSON.stringify({ ...row, client_key: undefined });
    const first = comparable(rows[0]);
    return rows.every(row => comparable(row) === first) ? rows.length : 0;
}

type Props = {
    review: string;
    originalCount: number;
    rows: Row[];
    keepOne: () => void;
};

export default function RepeatedOptions({ review, originalCount, rows, keepOne }: Props) {
    const canCombine = originalCount > 1 && repeatedRowCount(rows) === originalCount;
    return <div className="col-span-2 space-y-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900">
        <p role="status">{review}</p>
        {canCombine && <>
            <p>All {originalCount} rows match. If they describe one physical item, keep the first row.
                {" "}Stock stays {rows[0].stock == null || rows[0].stock === "" ? "uncounted" : "at " + rows[0].stock}.
                {" "}You can cancel the edit before saving.</p>
            <button type="button" className="rounded-md border border-amber-600 bg-white px-3 py-1.5 font-medium"
                onClick={keepOne}>Confirm one item and keep one row</button>
        </>}
    </div>;
}
