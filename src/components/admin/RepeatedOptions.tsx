type Row = { item_id?: string; sku?: string; stock?: number | string | null };

// Compare the original data too. Normalising sizes and prices for the editor
// can hide a real difference in the imported rows.
export function repeatedRowCount(rows?: Row[] | null) {
    if (!rows || rows.length < 2 || !rows[0] || rows[0].item_id || rows[0].sku) return 0;
    const first = JSON.stringify(rows[0]);
    return rows.every(row => JSON.stringify(row) === first) ? rows.length : 0;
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
        <p role="status">{originalCount > 1 && rows.length === 1
            ? "One row remains in this edit. Check its details and save the product to finish the review."
            : review}</p>
        {canCombine && <>
            <p>All {originalCount} rows match. If they describe one physical item, keep the first row.
                {" "}Stock stays {rows[0].stock == null || rows[0].stock === "" ? "uncounted" : "at " + rows[0].stock}.
                {" "}You can cancel the edit before saving.</p>
            <button type="button" className="rounded-md border border-amber-600 bg-white px-3 py-1.5 font-medium"
                onClick={keepOne}>Confirm one item and keep one row</button>
        </>}
    </div>;
}
