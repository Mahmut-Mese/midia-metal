import { useState } from "react";
import { channelNames, destinations, money } from "@/lib/adminChannels";
import {
    allocation, allocationTotal, availableUnits, hundredths, inputValue, marketplaces, sharesStock,
    type Edit, type Marketplace, type PreparationEdits,
} from "@/lib/channelPreparation";
import {
    draftFor, updateChannel, websitePrice,
    type Changes, type ChannelItem, type ChannelProduct,
} from "@/lib/channelSelection";

function ChannelPrice({ name, price, override, onChange, sku, perSize }: {
    name: string; price?: number | null; override: string; onChange: (price: string) => void; sku?: string; perSize?: boolean;
}) {
    const [clearing, setClearing] = useState(false);
    return <div className="text-right text-xs text-gray-600">
        <label className="flex flex-wrap items-center justify-end gap-2">
            {!sku && "Price (£) (optional)"}
            <input type="text" inputMode="decimal" aria-label={name + " price in pounds" + (sku ? " for " + sku : "")}
                className={(sku ? "w-full min-w-[5rem] py-1.5" : "w-24 py-1") + " rounded-md border border-gray-300 bg-white px-2 text-right text-sm text-gray-900"}
                placeholder={perSize ? "Per size" : "Website"}
                value={override || (!clearing && price ? (price / 100).toFixed(2) : "")}
                onBlur={() => setClearing(false)}
                onChange={event => {
                    setClearing(!event.target.value);
                    onChange(event.target.value);
                }} />
        </label>
        {override ? <button type="button" className="mt-1 text-indigo-700 underline underline-offset-2"
            aria-label={`Use website price for ${name}${sku ? " · " + sku : ""}`} onClick={() => onChange("")}>
            {sku ? "Reset" : <>Use website price{price ? " · " + money(price) : ""}</>}
        </button> : <span className="mt-1 block">{sku ? "Website" : "Uses website price"}{perSize && " per size"}</span>}
    </div>;
}

type ChannelState = {
    changes: Changes;
    edits: PreparationEdits;
    onChange: (changes: Changes) => void;
    onPrepare: (edits: PreparationEdits) => void;
};
type OfferRow = { item: ChannelItem; price?: number; available: number | null; counted: boolean; balance: number | null };

// Resolve a pending item by its stable form key, even when the list is reordered.
function offerRows(product: ChannelProduct, items: ChannelItem[], edits: PreparationEdits): OfferRow[] {
    const variants = new Map(product.variants?.map(row => [row.item_id || row.client_key, row]));
    return items.map(item => {
        const variant = variants.get(item.item_id) ?? { ...product, stock: product.stock_quantity };
        const edit = edits[item.item_id] ?? {};
        const counted = Boolean(product.track_stock && variant.stock != null && variant.stock !== "");
        const total = allocationTotal(item, edit);
        return {
            item, counted, price: websitePrice(product, variant.price, item),
            available: availableUnits(item, edit, variant, Boolean(product.track_stock)),
            balance: counted && total != null ? Number(variant.stock) - Number(variant.safety_stock || 0) - (variant.held_stock ?? 0) - total : null,
        };
    });
}

const nameOf = (market: Marketplace) => channelNames[`${market}-uk`];
const link = "text-indigo-700 underline underline-offset-2 disabled:text-gray-400 disabled:no-underline";

const stockInput = "w-full min-w-[4rem] rounded-md border border-gray-300 bg-white px-2 py-1.5 text-right text-sm text-gray-900 disabled:bg-gray-100";

// First save assigns the inventory IDs. Initial channel choices apply once to every new size.
export function InitialOffers({ product, changes, onChange }: { product: ChannelProduct } & Pick<ChannelState, "changes" | "onChange">) {
    const perSize = (product.variants?.length ?? 0) > 1 && !product.quantity_price_tiers?.some(t => Number(t.min_quantity) === 1);
    const price = perSize ? null : websitePrice(product, product.variants?.[0]?.price);
    return <div className="grid gap-3 sm:grid-cols-2">
        {marketplaces.map(market => {
            const channel = `${market}-uk` as const;
            const initial = draftFor(changes, undefined, channel);
            if (!initial.selected) return null;
            return <div key={market} className="flex flex-wrap items-start justify-between gap-2 rounded-md border bg-white px-3 py-2">
                <span className="mt-1 text-sm font-medium text-[#10275c]">{nameOf(market)}</span>
                <ChannelPrice name={nameOf(market)} price={price} perSize={perSize} override={initial.price}
                    onChange={price => onChange(updateChannel(changes, {}, [undefined], channel, { price }).changes)} />
            </div>;
        })}
    </div>;
}

function StockWarnings({ row, edit }: { row: OfferRow; edit: Edit }) {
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

// Item-specific exceptions and overrides share the marketplace details picker.
// The main variant editor only contains measurements, website price and stock.
export function MarketplaceOffers({ product, item, items, state }: {
    product: ChannelProduct; item: ChannelItem; items: ChannelItem[]; state: ChannelState;
}) {
    const { changes, edits, onChange, onPrepare } = state;
    const rows = offerRows(product, items, edits);
    const row = rows.find(row => row.item.item_id === item.item_id)!;
    const multiple = items.length > 1;
    const sku = item.sku || item.item_id;
    const edit = edits[item.item_id] ?? {};
    const channels = multiple ? destinations : destinations.filter(channel =>
        channel.endsWith("-uk") && draftFor(changes, item, channel).selected);
    return <>
        {channels.length > 0 && <details className="rounded-md border border-gray-200 bg-white px-3 py-2 text-xs text-slate-700">
            <summary className="cursor-pointer font-semibold text-[#10275c]">Marketplace prices and stock</summary>
            <div className="mt-2 grid gap-2 md:grid-cols-2">
                {channels.map(channel => {
                    const market = channel === "amazon-uk" ? "amazon" : channel === "ebay-uk" ? "ebay" : null;
                    const name = channelNames[channel];
                    const current = draftFor(changes, item, channel);
                    const external = market && inputValue(item, edit, `${market}_match`) === "external";
                    const locked = market && item.approved?.includes(market);
                    const update = (patch: { selected?: boolean; price?: string }) => {
                        const next = updateChannel(changes, edits, [item], channel, patch);
                        if (next.edits !== edits) onPrepare(next.edits);
                        onChange(next.changes);
                    };
                    return <div key={channel} className="rounded-md border border-gray-200 bg-slate-50 px-3 py-2">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <strong className="font-semibold text-[#10275c]">{name}</strong>
                            {multiple && <button type="button" aria-label={`Offer ${sku} on ${name}`}
                                aria-pressed={current.selected} className={link} disabled={Boolean(locked || external)}
                                onClick={() => update({ selected: !current.selected })}>
                                {current.selected ? "Exclude this size" : "Include this size"}
                            </button>}
                        </div>
                        {external && <p className="mt-1">Seller portal</p>}
                        {market && current.selected && !external &&
                            <div className="mt-2 grid max-w-sm grid-cols-2 gap-3" key={item.item_id}>
                                <div>
                                    <span className="mb-1 block">Price (£)</span>
                                    <ChannelPrice name={name} sku={sku} price={row.price} override={current.price}
                                        onChange={price => update({ price })} />
                                </div>
                                <div>
                                    <span className="mb-1 block">Stock</span>
                                    <StockField row={row} market={market} edit={edit} update={patch =>
                                        onPrepare({ ...edits, [item.item_id]: { ...edit, ...patch } })} />
                                </div>
                            </div>}
                    </div>;
                })}
            </div>
            {multiple && <BulkChannelEdits rows={rows} state={state} />}
        </details>}
        <StockWarnings row={row} edit={edit} />
    </>;
}

type BulkAction = "increase" | "reset" | "all";
function BulkChannelEdits({ rows, state }: { rows: OfferRow[]; state: ChannelState }) {
    const [market, setMarket] = useState<Marketplace>("amazon");
    const [percent, setPercent] = useState("");
    const [message, setMessage] = useState("");
    const channel = `${market}-uk` as const;
    const managed = rows.filter(({ item }) => inputValue(item, state.edits[item.item_id] ?? {}, `${market}_match`) !== "external");
    const selected = managed.filter(({ item }) => draftFor(state.changes, item, channel).selected);
    const shared = selected.filter(({ item, available }) => available != null && available >= 0 && sharesStock(item, market));

    function apply(action: BulkAction) {
        const targets = action === "all" ? shared : selected;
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
            changes[id + channel] = { ...draft, selected: true, price: override };
        }
        if (action === "all") state.onPrepare(edits);
        else state.onChange(changes);
        setMessage(`Updated ${targets.length} ${targets.length === 1 ? "size" : "sizes"} for ${nameOf(market)} in this form.`);
    }

    return <details className="mt-2 rounded-md border border-gray-200 bg-gray-50 text-sm" onToggle={() => setMessage("")}>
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
            <p className="text-xs text-gray-600">Edits apply to the selected sizes on {nameOf(market)}, including other sizes in the picker.
                An increase sets fixed prices using each size’s current website price. Seller portal listings are excluded.</p>
            {message && <p role="status" className="text-xs font-medium">{message}</p>}
        </div>
    </details>;
}
