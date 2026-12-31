import { useState } from "react";

type Count = string | number | null;

type Item = {
    item_id?: string;
    sku?: string;
    value?: string;
    option?: string;
    attributes?: Record<string, string>;
    stock?: Count;
    safety_stock?: Count;
    held_stock?: number;
    allocated_stock?: number;
};

type Product = Item & {
    variants?: Item[];
    stock_quantity?: Count;
    track_stock: boolean;
    variant_mode?: string;
};

type Props = {
    product: Product;
    allocations?: Record<string, number | null>;
    sizeStockVisible: boolean;
    search: string;
    editStock: (index: number) => void;
    onChange: (index: number | null, fields: Partial<Item> & { stock_quantity?: Count }) => void;
};

const field = "mt-1 block w-full rounded-md border border-gray-300 bg-white px-2 py-1.5 text-sm text-gray-800";
const number = (value: Count | undefined) => value === "" || value == null ? null : Number(value);

function label(row: Item, index: number) {
    return Object.values(row.attributes ?? {}).filter(Boolean).join(" · ") || row.value || `Item ${index + 1}`;
}

export default function ProductInventory({ product, allocations = {}, sizeStockVisible, search, editStock, onChange }: Props) {
    const simple = !product.variants?.length;
    const rows = simple ? [product] : product.variants!;
    const [selection, setSelection] = useState<string>();
    const usePicker = rows.length > 3;
    const itemKey = (row: Item, index: number) => row.item_id ?? "new-" + index;
    const selectedIndex = rows.findIndex((row, index) => itemKey(row, index) === selection);
    const query = search.trim().toLowerCase();
    const match = query ? rows.findIndex(row => row.sku?.toLowerCase().includes(query)) : 0;
    const current = selectedIndex >= 0 ? selectedIndex : Math.max(0, match);
    return (
        <details className="col-span-2 min-w-0 scroll-mt-24 rounded-lg border border-gray-200 bg-gray-50 px-4">
            <summary className="cursor-pointer py-3 text-sm font-semibold text-[#10275c]">
                Stock details
            </summary>
            <p className="mb-3 text-xs text-gray-600">Website and Google share available stock after safety stock, holds and marketplace allocations.</p>
            {usePicker && (
                <label className="mb-3 block text-xs text-gray-600">
                    Inventory item
                    <select aria-label="Inventory item" className={field} value={itemKey(rows[current], current)}
                        onChange={event => setSelection(event.target.value)}>
                        {rows.map((row, index) => (
                            <option key={itemKey(row, index)} value={itemKey(row, index)}>
                                {label(row, index)}
                            </option>
                        ))}
                    </select>
                </label>
            )}
            {rows.map((row, index) => {
                if (usePicker && index !== current) return null;
                const name = simple ? "Product" : label(row, index);
                const update = (patch: Parameters<Props["onChange"]>[1]) => onChange(simple ? null : index, patch);
                const count = number(simple ? product.stock_quantity : row.stock);
                const allocated = allocations[row.item_id] === undefined ? (row.allocated_stock ?? 0) : allocations[row.item_id];
                const reserved = (row.held_stock ?? 0) + allocated;
                const available = count == null || allocated == null ? null : count - (number(row.safety_stock) ?? 0) - reserved;
                const existingInput = !simple && (product.variant_mode === "combination" ||
                    (sizeStockVisible && row.option?.toLowerCase() === "size"));
                return (
                    <div key={row.item_id || index} className="border-t border-gray-200 py-3">
                        <p className="mb-2 break-words text-sm font-medium text-gray-800">{name}</p>
                        <div className="grid grid-cols-2 items-end gap-3 md:flex md:flex-wrap">
                            {!existingInput && <label className="text-xs text-gray-600 md:w-24">
                                Stock
                                <input type="number" min="0" step="1" value={count ?? ""} className={field}
                                    aria-label={`Stock for ${name}`}
                                    onChange={e => update(simple ? { stock_quantity: e.target.value } : { stock: e.target.value })} />
                            </label>}
                            <label className="text-xs text-gray-600 md:w-24">
                                Safety stock (optional)
                                <input type="number" min="0" step="1" value={row.safety_stock ?? 0} className={field}
                                    aria-label={`Safety stock for ${name}`}
                                    onChange={e => update({ safety_stock: e.target.value })} />
                            </label>
                            <div className="text-xs leading-5 text-gray-600 md:min-w-40" aria-live="polite">
                                {existingInput && <button type="button" onClick={() => editStock(index)}
                                    className="mr-2 text-[#10275c] underline underline-offset-2" aria-label={`Edit stock for ${name}`}>Stock {count ?? "–"}</button>}
                                <span className="inline-block">Reserved {allocated == null ? "–" : reserved}</span>
                                <div className={available == null || available < 0 ? "text-amber-800" : "font-semibold text-[#10275c]"}>
                                    {allocated == null ? "Check marketplace allocations" : available == null ? "Enter a stock count"
                                        : available < 0 ? "Check stock and reserves" : `Available ${available}`}
                                </div>
                            </div>
                        </div>
                    </div>
                );
            })}
        </details>
    );
}
