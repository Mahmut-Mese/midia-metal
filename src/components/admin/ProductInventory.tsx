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

export default function ProductInventory({ product, sizeStockVisible, search, editStock, onChange }: Props) {
    const simple = !product.variants?.length;
    const rows = simple ? [product] : product.variants!;
    const tracked = product.track_stock;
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
                Inventory &amp; SKUs
                <span className="ml-3 text-xs font-normal text-gray-600">
                    {tracked ? "Tracking enabled" : "Tracking off"}
                </span>
            </summary>
            <p className="mb-3 text-xs text-gray-600">
                {tracked
                    ? "Stock is the physical count. Available stock excludes safety stock and reserved units."
                    : "To reserve units at checkout, enable Track Stock and check the physical count for every item."}
                {rows.some(row => !row.sku) && " Leave new SKUs blank to generate them on save."}
            </p>
            {usePicker && (
                <label className="mb-3 block text-xs text-gray-600">
                    Inventory item
                    <select aria-label="Inventory item" className={field} value={itemKey(rows[current], current)}
                        onChange={event => setSelection(event.target.value)}>
                        {rows.map((row, index) => (
                            <option key={itemKey(row, index)} value={itemKey(row, index)}>
                                {row.sku || "New"} · {label(row, index)}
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
                const reserved = (row.held_stock ?? 0) + (row.allocated_stock ?? 0);
                const available = count == null ? null : count - (number(row.safety_stock) ?? 0) - reserved;
                const existingInput = !simple && (product.variant_mode === "combination" ||
                    (sizeStockVisible && row.option?.toLowerCase() === "size"));
                return (
                    <div key={row.item_id || index} className="border-t border-gray-200 py-3">
                        <p className="mb-2 break-words text-sm font-medium text-gray-800">{name}</p>
                        <div className="grid grid-cols-2 items-end gap-3 md:flex md:flex-wrap">
                            <label className="col-span-2 text-xs text-gray-600 md:min-w-44 md:flex-1">
                                SKU
                                <input type="text" maxLength={40} value={row.sku ?? ""} placeholder="Generate on save"
                                    aria-label={`SKU for ${name}`} className={field}
                                    onChange={e => update({ sku: e.target.value.toUpperCase() })} />
                            </label>
                            {tracked && <>
                                {!existingInput && <label className="text-xs text-gray-600 md:w-24">
                                    Stock
                                    <input type="number" min="0" step="1" value={count ?? ""} className={field}
                                        aria-label={`Stock for ${name}`}
                                        onChange={e => update(simple ? { stock_quantity: e.target.value } : { stock: e.target.value })} />
                                </label>}
                                <label className="text-xs text-gray-600 md:w-24">
                                    Safety stock
                                    <input type="number" min="0" step="1" value={row.safety_stock ?? 0} className={field}
                                        aria-label={`Safety stock for ${name}`}
                                        onChange={e => update({ safety_stock: e.target.value })} />
                                </label>
                                <div className="text-xs leading-5 text-gray-600 md:min-w-40" aria-live="polite">
                                    {existingInput && <button type="button" onClick={() => editStock(index)}
                                        className="mr-2 text-[#10275c] underline underline-offset-2" aria-label={`Edit stock for ${name}`}>Stock {count ?? "–"}</button>}
                                    <span className="inline-block">Reserved {reserved}</span>
                                    <div className={available == null || available < 0 ? "text-amber-800" : "font-semibold text-[#10275c]"}>
                                        {available == null ? "Enter a stock count" : available < 0 ? "Check stock and reserves" : `Available ${available}`}
                                    </div>
                                </div>
                            </>}
                        </div>
                    </div>
                );
            })}
        </details>
    );
}
