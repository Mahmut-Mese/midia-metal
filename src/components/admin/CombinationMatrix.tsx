import { useState } from "react";
import { Plus } from "lucide-react";
import { extendMatrix, pairKey, validCombinationPrice, type Matrix } from "@/lib/combinationMatrix";
import { normalizeVariantStock } from "@/lib/adminProductUtils";

type Props = {
    matrix: Matrix;
    variants: { price?: string; stock?: number | string | null; sku?: string }[];
    tracking: boolean;
    hasTiers: boolean;
    add: (pairs: [string, string][]) => void;
    update: (index: number, field: "price" | "stock", value: string | number | null) => void;
};

const input = "min-w-0 w-full rounded-md border border-gray-300 bg-white px-2 py-1.5 text-sm text-gray-900 focus:border-[#eb5c10] focus:ring-1 focus:ring-[#eb5c10]";
const link = "inline-flex items-center gap-1 text-sm font-medium text-indigo-700 underline underline-offset-2";

export function ExistingSizes({ onAssign }: { onAssign: (colour: string) => void }) {
    const [colour, setColour] = useState("");
    return <div className="mx-4 mt-4 rounded-md border border-gray-200 bg-white p-4 text-sm">
        <div className="flex flex-wrap items-end gap-3">
            <label className="min-w-0 flex-auto font-medium text-[#10275c]">Colour for existing sizes
                <input className={input + " mt-1 block font-normal"} value={colour} placeholder="e.g. Red"
                    onChange={e => setColour(e.target.value)}
                    onKeyDown={e => { if (e.key === "Enter") e.preventDefault(); }} />
            </label>
            <button type="button" className={link + " pb-2"} disabled={!colour.trim() || colour.includes(",")}
                onClick={() => onAssign(colour.trim())}>Create colour matrix</button>
        </div>
        <p className="mt-2 text-xs text-gray-600">Choose one colour to keep the existing SKUs, prices and stock. Then use Add values for more colours.</p>
    </div>;
}

export default function CombinationMatrix({ matrix, variants, add, update, tracking, hasTiers }: Props) {
    const { axes: [a, b], rows, columns, indices } = matrix;
    const [rowValues, setRows] = useState("");
    const [columnValues, setColumns] = useState("");
    const [adding, setAdding] = useState(false);
    const empty = rows.length === 0;
    const next = extendMatrix(matrix, rowValues, columnValues);
    const tooMany = next.count > 500;
    const reset = () => {
        setRows("");
        setColumns("");
        setAdding(false);
    };
    function axis(name: string, value: string, set: (text: string) => void, example: string) {
        return <label className="min-w-0 text-sm font-medium text-[#10275c]">
            {name} values
            <input type="text" value={value} placeholder={example} className={input + " mt-1 font-normal"}
                onChange={event => set(event.target.value)} onKeyDown={event => {
                    if (event.key === "Enter") event.preventDefault();
                }} />
        </label>;
    }

    return <div className="min-w-0 text-sm text-gray-700">
        <div className="space-y-3 p-3 sm:p-4">
            {!empty && <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="font-semibold text-[#10275c]">{variants.length} {variants.length === 1 ? "combination" : "combinations"}</p>
                {!adding && <button type="button" className={link} onClick={() => setAdding(true)}>
                    <Plus className="h-4 w-4" aria-hidden />Add values
                </button>}
            </div>}
            {(empty || adding) && <>
                <p className="text-xs text-gray-600">{empty
                    ? "Separate values with commas. Each pair gets its own website price."
                    : "Enter new values on either side to combine them with existing values. Existing combinations stay unchanged."}</p>
                <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_auto]">
                    {axis(a, rowValues, setRows, /colou?r/i.test(a) ? "Red, Blue" : "Separate with commas")}
                    {axis(b, columnValues, setColumns, /size/i.test(b) ? "10X20X100, 10X20X150" : "Separate with commas")}
                    <div className="flex flex-wrap items-center gap-3 sm:col-span-2 lg:col-span-1">
                        <button type="button" disabled={!next.count || tooMany}
                            onClick={() => { add(next.pairs()); reset(); }}
                            className="rounded-md bg-[#10275c] px-4 py-2 text-sm font-medium text-white hover:bg-blue-950 disabled:opacity-50">
                            {empty ? "Create" : "Add"} {next.count || ""} {next.count === 1 ? "combination" : "combinations"}
                        </button>
                        {!empty && <button type="button" className={link} onClick={reset}>Cancel</button>}
                    </div>
                </div>
                {tooMany && <p role="alert">Add up to 500 combinations at a time.</p>}
                {!empty && (rowValues || columnValues) && !next.count && <p role="status">These values already exist.</p>}
            </>}
            <p className="text-xs leading-5 text-gray-600">
                {!empty && "Enter a price for each pair. "}{tracking && "New pairs start with 0 stock. "}
                Use Prices &amp; stock to edit individual rows and marketplace offers.
            </p>
            {hasTiers && <p className="text-xs text-amber-800">Quantity pricing overrides these prices for quantities covered by a tier.</p>}
        </div>
        {!empty && <div className="max-w-full overflow-x-auto border-t border-gray-200">
            <table aria-label={a + " by " + b + " prices"} className="block w-full text-left sm:table">
                <thead className="hidden bg-slate-50 text-xs text-[#10275c] sm:table-header-group">
                    <tr>
                        <th scope="col" className="sticky left-0 z-10 bg-slate-50 px-4 py-3">{a} / {b}</th>
                        {columns.map(column => <th key={column} scope="col" className="border-l border-gray-200 px-3 py-3 [overflow-wrap:anywhere]">{column}</th>)}
                    </tr>
                </thead>
                <tbody className="block sm:table-row-group">
                    {rows.map(row => <tr key={row} className="block border-t border-gray-200 sm:table-row">
                        <th scope="row" className="sticky left-0 z-10 block bg-slate-50 sm:max-w-40 px-4 py-3 font-semibold text-[#10275c] [overflow-wrap:anywhere] sm:table-cell">
                            {row}
                        </th>
                        {columns.map(column => {
                            const index = indices.get(pairKey(row, column));
                            const label = row + " / " + column;
                            const variant = index == null ? undefined : variants[index];
                            return <td key={column} className="block border-t border-gray-100 p-3 align-top sm:table-cell sm:border-l sm:border-t-0 sm:border-gray-200">
                                <span className="mb-2 block font-medium text-[#10275c] [overflow-wrap:anywhere] sm:hidden">{column}</span>
                                {index == null || !variant ? <button type="button" aria-label={"Add " + label} className={link}
                                    onClick={() => add([[row, column]])}>+ Add</button> : <>
                                    <div className="flex items-end gap-2 text-xs text-gray-600">
                                        <label className="min-w-[6rem] flex-1">Price (£)
                                            <input type="text" inputMode="decimal" aria-label={"Price for " + label}
                                                className={input + " mt-1 tabular-nums"} value={variant.price ?? ""} placeholder="Required"
                                                aria-invalid={Boolean(variant.price && !validCombinationPrice(variant.price))}
                                                onChange={event => update(index, "price", event.target.value)} />
                                        </label>
                                        {tracking && <label className="w-20 shrink-0 sm:w-1/3 sm:min-w-20">Stock
                                            <input type="number" min={0} step={1} aria-label={"Stock for " + label}
                                                className={input + " mt-1 tabular-nums"} value={variant.stock ?? ""}
                                                onChange={event => update(index, "stock", normalizeVariantStock(event.target.value))} />
                                        </label>}
                                    </div>
                                    {variant.sku && <span className="mt-1 block font-mono text-xs text-gray-500 [overflow-wrap:anywhere]">{variant.sku}</span>}
                                </>}
                            </td>;
                        })}
                    </tr>)}
                </tbody>
            </table>
        </div>}
    </div>;
}
