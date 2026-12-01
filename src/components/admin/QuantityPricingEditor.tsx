import { useId } from "react";
import { Plus, Trash2 } from "lucide-react";
import type { QuantityPriceTier } from "@/types/product";

export type QuantityPriceTierDraft = {
    min_quantity: string;
    max_quantity: string;
    price: string;
};

export const toQuantityPriceTierDrafts = (tiers?: QuantityPriceTier[] | null): QuantityPriceTierDraft[] =>
    (tiers || []).map((tier) => ({
        min_quantity: String(tier.min_quantity),
        max_quantity: tier.max_quantity == null ? "" : String(tier.max_quantity),
        price: String(tier.price),
    }));

const isQuantity = (value: string) => /^\d+$/.test(value.trim()) && Number.isSafeInteger(Number(value)) && Number(value) >= 1 && Number(value) <= 999;
const isPrice = (value: string) => /^\d+(?:\.\d{1,2})?$/.test(value.trim()) && Number.isFinite(Number(value));

export function validateQuantityPriceTiers(rows: QuantityPriceTierDraft[]): string {
    if (rows.length > 100) return "Use no more than 100 quantity price rows.";
    for (const [index, row] of rows.entries()) {
        if (!isQuantity(row.min_quantity) || (row.max_quantity.trim() !== "" && !isQuantity(row.max_quantity))) {
            return `Quantity price row ${index + 1}: enter whole quantities from 1 to 999. Leave the maximum blank for no limit.`;
        }
        if (row.max_quantity.trim() !== "" && Number(row.max_quantity) < Number(row.min_quantity)) {
            return `Quantity price row ${index + 1}: the maximum must be equal to or greater than the minimum.`;
        }
        if (!isPrice(row.price)) {
            return `Quantity price row ${index + 1}: enter a price of £0.00 or more with no more than two decimal places.`;
        }
    }

    const sorted = rows.map((row, index) => ({ row, index })).sort((a, b) => Number(a.row.min_quantity) - Number(b.row.min_quantity));
    for (let index = 1; index < sorted.length; index++) {
        const previous = sorted[index - 1];
        const current = sorted[index];
        if (previous.row.max_quantity.trim() === "" || Number(current.row.min_quantity) <= Number(previous.row.max_quantity)) {
            return `Quantity price rows ${previous.index + 1} and ${current.index + 1} overlap. Each quantity can have only one price.`;
        }
    }
    return "";
}

export const quantityPriceTiersForStorage = (rows: QuantityPriceTierDraft[]): QuantityPriceTier[] => rows
    .map((row) => ({
        min_quantity: Number(row.min_quantity),
        max_quantity: row.max_quantity.trim() === "" ? null : Number(row.max_quantity),
        price: Number(row.price),
    }))
    .sort((a, b) => a.min_quantity - b.min_quantity);

function preview(row: QuantityPriceTierDraft): string | null {
    if (validateQuantityPriceTiers([row])) return null;
    const min = Number(row.min_quantity);
    const max = row.max_quantity.trim() === "" ? null : Number(row.max_quantity);
    const quantity = max === null ? `${min}+ pieces` : max === min ? `${min} ${min === 1 ? "piece" : "pieces"}` : `${min}–${max} pieces`;
    return `${quantity}: £${Number(row.price).toFixed(2)} each`;
}

export default function QuantityPricingEditor({ rows, onChange, error = "", priceOnRequest = false }: {
    rows: QuantityPriceTierDraft[];
    onChange: (rows: QuantityPriceTierDraft[]) => void;
    error?: string;
    priceOnRequest?: boolean;
}) {
    const id = useId();
    const change = (index: number, field: keyof QuantityPriceTierDraft, value: string) =>
        onChange(rows.map((row, rowIndex) => rowIndex === index ? { ...row, [field]: value } : row));

    return (
        <section className="rounded-lg border border-gray-200 bg-gray-50 p-4" aria-labelledby={`${id}-title`}>
            <h3 id={`${id}-title`} className="text-sm font-semibold text-[#10275c]">Quantity pricing (optional)</h3>
            <p className="mt-1 text-sm text-gray-600">Set a unit price for each quantity range. Use the same minimum and maximum for an exact quantity, or leave the maximum blank for no limit.</p>
            <p className="mt-2 text-xs text-gray-500">The matching price applies to every piece in the basket line. Each variant is counted separately and uses these prices. Quantities outside these ranges use the regular product or variant price.</p>
            {priceOnRequest && <p className="mt-2 text-sm text-amber-700">Quantity prices are saved but inactive while “Contact us for price” is enabled.</p>}
            <div className="mt-3 space-y-3">
                {rows.map((row, index) => (
                    <div key={index} className="rounded-md border border-gray-200 bg-white p-3">
                        <div className="grid grid-cols-2 items-end gap-3 sm:grid-cols-[1fr_1fr_1fr_auto]">
                            <label className="block text-xs font-medium text-gray-700">
                                Minimum pieces
                                <input type="text" inputMode="numeric" aria-label={`Quantity price ${index + 1} minimum pieces`} value={row.min_quantity} onChange={(event) => change(index, "min_quantity", event.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 p-2 text-sm" placeholder="1" />
                            </label>
                            <label className="block text-xs font-medium text-gray-700">
                                Maximum pieces
                                <input type="text" inputMode="numeric" aria-label={`Quantity price ${index + 1} maximum pieces`} value={row.max_quantity} onChange={(event) => change(index, "max_quantity", event.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 p-2 text-sm" placeholder="No limit" />
                            </label>
                            <label className="block text-xs font-medium text-gray-700">
                                Price per piece (£)
                                <input type="text" inputMode="decimal" aria-label={`Quantity price ${index + 1} price per piece`} value={row.price} onChange={(event) => change(index, "price", event.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 p-2 text-sm" placeholder="10.00" />
                            </label>
                            <button type="button" onClick={() => onChange(rows.filter((_, rowIndex) => rowIndex !== index))} aria-label={`Remove quantity price ${index + 1}`} className="justify-self-end rounded p-2 text-red-600 hover:bg-red-50"><Trash2 className="h-4 w-4" /></button>
                        </div>
                        {preview(row) && <p className="mt-2 text-xs font-medium text-gray-600">{preview(row)}</p>}
                    </div>
                ))}
            </div>
            {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
            <button type="button" disabled={rows.length >= 100} onClick={() => {
                const last = rows[rows.length - 1];
                const nextMinimum = last && isQuantity(last.max_quantity) && Number(last.max_quantity) < 999 ? String(Number(last.max_quantity) + 1) : rows.length ? "" : "1";
                onChange([...rows, { min_quantity: nextMinimum, max_quantity: "", price: "" }]);
            }} className="mt-3 inline-flex items-center gap-2 rounded-md border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 disabled:opacity-50"><Plus className="h-4 w-4" />Add quantity price</button>
        </section>
    );
}
