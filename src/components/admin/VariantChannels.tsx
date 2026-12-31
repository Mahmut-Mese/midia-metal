import { useState } from "react";
import { channelNames, destinations } from "@/lib/adminChannels";
import type { SizeFacts } from "@/lib/channelDefaults";
import {
    allocation, allocationTotal, availableUnits, hundredths, inputValue, marketplaces, sharesStock,
    type Edit, type Marketplace, type PreparationEdits, type Stock,
} from "@/lib/channelPreparation";
import {
    ChannelPrice, draftFor, updateChannel, websitePrice,
    type Changes, type ChannelItem, type ChannelProduct,
} from "./ProductChannels";

export type ChannelState = {
    changes: Changes;
    edits: PreparationEdits;
    onChange: (changes: Changes) => void;
    onPrepare: (edits: PreparationEdits) => void;
};
type Size = Stock & SizeFacts & { price?: string };
type OfferRow = { item: ChannelItem; price?: number; available: number | null; counted: boolean; balance: number | null };

// A clone uses its own form key until the server assigns its inventory ID.
// Never join by array position, display label or price.
export function offerRows(product: ChannelProduct, entries: { variant: Size }[], edits: PreparationEdits) {
    const rows = new Map<string, OfferRow>();
    if (!product.id || product.inventory_review || product.price_on_request) return rows;
    const items = new Map(product.channel_items?.map(item => [item.item_id, item]));
    for (const { variant } of entries) {
        const key = variant.item_id || variant.client_key;
        const item = key && items.get(key);
        if (!item) continue;
        const edit = edits[item.item_id] ?? {};
        const counted = Boolean(product.track_stock && variant.stock != null && variant.stock !== "");
        const total = allocationTotal(item, edit);
        rows.set(item.item_id, {
            item, counted, price: websitePrice(product, variant.price, item),
            available: availableUnits(item, edit, variant, Boolean(product.track_stock)),
            balance: counted && total != null ? Number(variant.stock) - Number(variant.safety_stock || 0) - (variant.held_stock ?? 0) - total : null,
        });
    }
    return rows;
}

const nameOf = (market: Marketplace) => channelNames[`${market}-uk`];
const label = "border-l border-gray-200 px-2 py-2 text-center font-semibold";
const link = "text-indigo-700 underline underline-offset-2 disabled:text-gray-400 disabled:no-underline";

const check = "h-4 w-4 rounded accent-[#10275c]";
const stockInput = "w-full min-w-[4rem] rounded-md border border-gray-300 bg-white px-2 py-1.5 text-right text-sm text-gray-900 disabled:bg-gray-100";

// First save assigns the inventory IDs. Initial channel choices apply once to every new size.
export function InitialOffers({ product, state }: { product: ChannelProduct; state: ChannelState }) {
    const perSize = (product.variants?.length ?? 0) > 1 && !product.quantity_price_tiers?.some(t => Number(t.min_quantity) === 1);
    const price = perSize ? null : websitePrice(product, product.variants?.[0]?.price);
    return <fieldset className="rounded-md border bg-slate-50 px-3 pb-2">
        <legend className="px-1 font-semibold text-[#10275c]">Channels for all new sizes</legend>
        <p>Choose defaults for the first save. You can edit each size once it has a SKU.</p>
        <div className="grid gap-x-4 sm:grid-cols-2">
            {destinations.map(channel => {
                const name = channelNames[channel];
                const initial = draftFor(state.changes, undefined, channel);
                const update = (patch: { selected?: boolean; price?: string }) => state.onChange(
                    updateChannel(state.changes, state.edits, [undefined], channel, patch).changes);
                return <div key={channel} className="flex flex-wrap items-start justify-between gap-2 py-1">
                    <label className="flex items-center gap-2 py-1 text-sm font-medium text-[#10275c]">
                        <input type="checkbox" className={check} disabled={Boolean(product.price_on_request)}
                            checked={initial.selected} onChange={event => update({ selected: event.target.checked })} />
                        {name}
                    </label>
                    {initial.selected && (channel === "amazon-uk" || channel === "ebay-uk") &&
                        <ChannelPrice name={name} price={price} perSize={perSize} override={initial.price} onChange={price => update({ price })} />}
                </div>;
            })}
        </div>
    </fieldset>;
}

export function GoogleCells({ row, state }: { row?: OfferRow; state: ChannelState }) {
    if (!row) return <td className="col-span-2 border-l text-center text-xs text-slate-500" colSpan={2}>Save first</td>;
    const { item } = row;
    return <>{(["google-shopping", "google-ads"] as const).map(channel =>
        <td key={channel} className={"border-t px-1 py-2 lg:w-14 lg:border-t-0" + (channel === "google-shopping" ? " lg:border-l" : "")}>
            <label className="flex cursor-pointer items-center gap-2 text-sm font-medium text-[#10275c] lg:mt-2 lg:justify-center">
                <input type="checkbox" className={check} checked={draftFor(state.changes, item, channel).selected}
                    title={channel === "google-shopping" ? "Free listings" : "Paid Shopping"}
                    aria-label={`Offer ${item.sku} on ${channelNames[channel]}`}
                    onChange={event => state.onChange(updateChannel(state.changes, state.edits, [item], channel,
                        { selected: event.target.checked }).changes)} />
                <span className="lg:hidden">{channelNames[channel]}</span>
            </label>
        </td>)}</>;
}

export function StockWarnings({ row, edit }: { row: OfferRow; edit: Edit }) {
    const released = marketplaces.some(market => !sharesStock(row.item, market)
        && Number(row.item.preparation?.[`${market}_allocated`]) > 0 && allocation(row.item, edit, market) === 0);
    return <>
        {released && <p className="text-xs text-amber-800">Withdraw approved listings to release previously allocated units.</p>}
        {allocationTotal(row.item, edit) == null && <p role="alert" className="text-xs text-red-700">Enter whole, non-negative units.</p>}
        {row.balance != null && row.balance < 0 && <p role="alert" className="text-xs text-red-700">
            Short by {-row.balance} units. Check stock and allocations.
        </p>}
    </>;
}

function StockField({ row, market, edit, update }: { row: OfferRow; market: Marketplace; edit: Edit; update: (patch: Edit) => void }) {
    const { item, available, counted } = row;
    const key = `${market}_allocated` as const;
    const name = nameOf(market);
    const sku = item.sku || item.item_id;
    const label = `${name} stock for ${sku}`;
    if (!sharesStock(item, market)) return <>
        <input type="text" inputMode="numeric" maxLength={10} aria-label={label} className={stockInput}
            disabled={!counted && allocation(item, edit, market) === 0} value={inputValue(item, edit, key)}
            onChange={event => update({ [key]: event.target.value })} />
        <span className="mt-1 block text-slate-600">Dedicated</span>
    </>;
    const disabled = available == null || available < 0;
    const max = Math.max(0, available ?? 0);
    const limit = edit[key] ?? String(item.stock_limits?.[market] ?? "all");
    const all = limit === "all";
    const invalid = !disabled && !all && (!/^\d+$/.test(limit) || (edit[key] != null && Number(limit) > max));
    return <>
        <input type="number" inputMode="numeric" aria-label={label} className={stockInput} min={0} max={max} step={1}
            required disabled={disabled} aria-invalid={invalid}
            value={disabled || limit === "" ? "" : all ? max : Math.min(max, Number(limit))}
            onChange={event => {
                const raw = event.target.value;
                if (raw === "" || /^\d+$/.test(raw)) update({ [key]: raw === "" ? "" : String(Math.min(max, Number(raw))) });
            }} />
        <div className="mt-1 flex flex-wrap gap-x-2 text-slate-600">
            <button type="button" disabled={disabled} aria-label={`Use all available stock for ${name} · ${sku}`}
                className="font-medium text-indigo-700 underline underline-offset-2 disabled:text-gray-500"
                onClick={() => update({ [key]: "all" })}>All</button>
            {!disabled && !all && limit && <span>Cap {limit}</span>}
        </div>
        {invalid && <p role="alert" className="mt-1 text-red-700">Enter 0 to {max} or choose All.</p>}
    </>;
}

export function MarketHeading({ market, count, total }: { market: Marketplace; count: number; total: number }) {
    return <th scope="colgroup" className={label + " bg-sky-50 text-[#10275c]"} colSpan={count ? 3 : 1}>
        {nameOf(market)} <span className="whitespace-nowrap text-xs font-normal text-slate-600">{count}/{total}</span>
    </th>;
}

export function OfferCells({ market, expanded, row, state }: {
    market: Marketplace; expanded: boolean; row?: OfferRow; state: ChannelState;
}) {
    const cell = "col-span-2 border-t border-gray-200 bg-sky-50 px-2 py-2 text-left lg:border-l lg:border-t-0 lg:bg-transparent lg:text-center";
    if (!row) return <td colSpan={expanded ? 3 : 1} className={cell + " text-xs text-gray-500"}><span className="lg:hidden">{nameOf(market)} · </span>Save first</td>;
    const { item, price } = row;
    const { changes, edits, onChange, onPrepare } = state;
    const channel = `${market}-uk` as const;
    const current = draftFor(changes, item, channel);
    const edit = edits[item.item_id] ?? {};
    const name = nameOf(market);
    const sku = item.sku || item.item_id;
    const locked = current.selected && item.approved?.includes(market);
    const external = inputValue(item, edit, `${market}_match`) === "external";
    const update = (patch: { selected?: boolean; price?: string }) => {
        const next = updateChannel(changes, edits, [item], channel, patch);
        if (next.edits !== edits) onPrepare(next.edits);
        onChange(next.changes);
    };
    return <>
        <td className={cell}>
            <label className="flex cursor-pointer items-center gap-2 text-sm font-medium text-[#10275c] lg:mt-2 lg:justify-center">
                <input type="checkbox" aria-label={`Offer ${sku} on ${name}`} className={check}
                    disabled={locked} title={locked ? "Withdraw this approved listing in Sales Channels first" : undefined}
                    checked={current.selected} onChange={event => update({ selected: event.target.checked })} />
                <span className="lg:hidden">{name}</span>
            </label>
        </td>
        {expanded && (!current.selected || external ?
            <td colSpan={2} className={"col-span-2 px-2 py-4 text-center text-xs text-gray-500 lg:table-cell" + (external ? "" : " hidden")}>{external ? "Seller portal" : "—"}</td>
            : <>
                <td className="min-w-0 px-1.5 py-2 lg:w-28">
                    <span className="mb-1 block text-xs text-slate-600 lg:hidden">Price (£) (optional)</span>
                    <ChannelPrice name={name} sku={sku} price={price} override={current.price}
                        onChange={price => update({ price })} />
                </td>
                <td className="min-w-0 px-1.5 py-2 text-xs lg:w-24">
                    <span className="mb-1 block text-slate-600 lg:hidden">Stock</span>
                    <StockField row={row} market={market} edit={edit} update={patch =>
                        onPrepare({ ...edits, [item.item_id]: { ...edit, ...patch } })} />
                </td>
            </>)}
    </>;
}

type BulkAction = "select" | "increase" | "reset" | "all";
export function BulkChannelEdits({ rows, state }: { rows: OfferRow[]; state: ChannelState }) {
    const [market, setMarket] = useState<Marketplace>("amazon");
    const [percent, setPercent] = useState("");
    const [message, setMessage] = useState("");
    const channel = `${market}-uk` as const;
    const managed = rows.filter(({ item }) => inputValue(item, state.edits[item.item_id] ?? {}, `${market}_match`) !== "external");
    const selected = managed.filter(({ item }) => draftFor(state.changes, item, channel).selected);
    const shared = selected.filter(({ item, available }) => available != null && available >= 0 && sharesStock(item, market));
    const unselected = managed.filter(({ item }) => !draftFor(state.changes, item, channel).selected);

    function apply(action: BulkAction) {
        const targets = action === "select" ? unselected : action === "all" ? shared : selected;
        const bps = hundredths(percent) ?? 0;
        if (action === "increase" && !bps) {
            setMessage("Enter a positive percentage with up to two decimal places.");
            return;
        }
        const changes = { ...state.changes };
        const edits = { ...state.edits };
        for (const { item, price } of targets) {
            const id = item.item_id;
            if (action === "all") {
                edits[id] = { ...edits[id], [`${market}_allocated`]: "all" };
                continue;
            }
            const draft = draftFor(changes, item, channel);
            let override = "";
            if (action === "increase") {
                const pence = Math.round((price ?? 0) * (10000 + bps) / 10000);
                if (pence < 1 || pence > 99999999) {
                    setMessage(`Check the price for ${item.sku}. No prices were changed.`);
                    return;
                }
                override = (pence / 100).toFixed(2);
            }
            changes[id + channel] = { ...draft, selected: true, price: action === "select" ? draft.price : override };
        }
        if (action === "all") state.onPrepare(edits);
        else state.onChange(changes);
        setMessage(`Updated ${targets.length} ${targets.length === 1 ? "size" : "sizes"} for ${nameOf(market)} in this form.`);
    }

    return <details className="rounded-md border border-gray-200 bg-gray-50 text-sm" onToggle={() => setMessage("")}>
        <summary className="cursor-pointer px-3 py-2 font-medium text-[#10275c]">Bulk edits by marketplace</summary>
        <div className="space-y-2 px-3 pb-3">
            <div className="flex flex-wrap items-center gap-3">
                <select aria-label="Marketplace for bulk edits" value={market} onChange={event => {
                    setMarket(event.target.value as Marketplace);
                    setPercent("");
                    setMessage("");
                }} className="rounded-md border border-gray-300 bg-white px-2 py-1.5">
                    {marketplaces.map(key => <option key={key} value={key}>{nameOf(key)}</option>)}
                </select>
                <span className="text-xs">{selected.length} of {managed.length} sizes selected</span>
                <button type="button" disabled={!unselected.length} className={link} onClick={() => apply("select")}>Select all sizes</button>
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <label>Increase on website price (%)
                    <input inputMode="decimal" type="text" value={percent} placeholder="10" disabled={!selected.length}
                        onChange={event => { setPercent(event.target.value); setMessage(""); }}
                        onKeyDown={event => { if (event.key === "Enter") { event.preventDefault(); apply("increase"); } }}
                        className="ml-2 w-20 rounded-md border border-gray-300 px-2 py-1.5 disabled:bg-gray-100" />
                </label>
                <button type="button" disabled={!selected.length || !percent} onClick={() => apply("increase")}
                    className="rounded-md bg-[#10275c] px-3 py-1.5 font-medium text-white disabled:opacity-50">Apply increase</button>
                <button type="button" disabled={!selected.length} className={link} onClick={() => apply("reset")}>Use website prices</button>
                <button type="button" disabled={!shared.length} className={link} onClick={() => apply("all")}>Use all available stock</button>
            </div>
            <p className="text-xs text-gray-600">Edits apply to the selected sizes on {nameOf(market)}, including collapsed groups.
                An increase sets fixed prices using each size’s current website price. Seller portal listings are excluded.</p>
            {message && <p role="status" className="text-xs font-medium">{message}</p>}
        </div>
    </details>;
}
