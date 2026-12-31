import { useState } from "react";
import { channelNames, money } from "@/lib/adminChannels";
import EbayCategoryField from "./EbayCategoryField";
import { AmazonCategoryField } from "./MarketplaceCategoryField";
import type { Suggestions } from "@/lib/channelDefaults";
import {
    allocation, allocationTotal, reservedUnits, estimateProfit, inputValue, marketplaces, sharesStock,
    type Edit, type Marketplace, type PreparedItem,
} from "@/lib/channelPreparation";

type Count = string | number | null;
export type Stock = { stock?: Count; safety_stock?: Count; held_stock?: number };
type Props = {
    item: PreparedItem;
    productName: string;
    edit: Edit;
    suggestions: Suggestions;
    update: (patch: Edit) => void;
    stock: Stock;
    tracking: boolean;
    google: boolean;
    prices: Partial<Record<Marketplace, number | null>>;
};

const field = "mt-1 block w-full rounded-md border border-gray-300 bg-white px-2 py-1.5 text-sm text-gray-900 disabled:bg-gray-100";
const summary = "cursor-pointer py-2 text-sm font-medium text-[#10275c]";
const grid = "grid gap-3 sm:grid-cols-2";

export default function ChannelPreparation({ item, productName, edit, suggestions, update, stock, tracking, google, prices }: Props) {
    const [expanded, setExpanded] = useState(false);
    const value = (key: keyof Edit) => inputValue(item, edit, key);
    const selected = marketplaces.filter(market => prices[market] !== undefined);
    const amazonNew = selected.includes("amazon") && value("amazon_match") === "new";
    const ebayNew = selected.includes("ebay") && value("ebay_match") === "new";
    const active = google || selected.length > 0;
    const barcode = Boolean(value("gtin").trim());
    const exempt = Boolean(value("gtin_exemption").trim());
    // A saved local link is independent of a draft. Keep it accessible when
    // the draft is removed, including while an unlink is pending.
    const listings = marketplaces.filter(market => selected.includes(market)
        || item.preparation?.[`${market}_match`] === "link" || value(`${market}_match`) === "link");
    const total = allocationTotal(item, edit);
    const reserved = reservedUnits(item, edit);
    const counted = tracking && stock.stock != null && stock.stock !== "";
    const safety = Number(stock.safety_stock || 0);
    const held = stock.held_stock ?? 0;
    const balance = counted && total != null ? Number(stock.stock) - safety - held - total : null;
    const available = counted && reserved != null ? Number(stock.stock) - safety - held - reserved : null;
    const shared = selected.some(market => sharesStock(item, market));
    const released = marketplaces.some(market => !sharesStock(item, market) && Number(item.preparation?.[`${market}_allocated`]) > 0 &&
        allocation(item, edit, market) === 0);

    function stockLimit(market: Marketplace) {
        const key = `${market}_allocated` as const;
        const name = channelNames[`${market}-uk`];
        const external = value(`${market}_match`) === "external";
        const disabled = external || available == null || available < 0;
        const max = Math.max(0, available ?? 0);
        const limit = edit[key] ?? String(item.stock_limits?.[market] ?? "all");
        const all = limit === "all";
        const invalid = !disabled && !all && (!/^\d+$/.test(limit) || (edit[key] != null && Number(limit) > max));
        const displayed = disabled ? "" : all ? max : limit === "" ? "" : Math.min(max, Number(limit));
        return <>
            <label className="block">
                {name} units
                <input type="number" inputMode="numeric" className={field} min={0} max={max} step={1}
                    required disabled={disabled} aria-invalid={invalid}
                    value={displayed} onChange={event => {
                        const raw = event.target.value;
                        if (raw === "" || /^\d+$/.test(raw)) update({ [key]: raw === "" ? "" : String(Math.min(max, Number(raw))) });
                    }} />
            </label>
            {external ? <p>Managed in seller portal</p> : <div className="mt-1 flex flex-wrap items-baseline gap-x-2">
                <button type="button" disabled={disabled} aria-label={`Use all available stock for ${name}`}
                    className="font-medium text-indigo-700 underline underline-offset-2 disabled:text-gray-500"
                    onClick={() => update({ [key]: "all" })}>All</button>
                {!disabled && <span className="text-xs text-gray-600">{all ? "Automatic" : limit && `Limit ${limit}`}</span>}
            </div>}
            {invalid && <p role="alert" className="text-red-700">Enter 0 to {max} or choose All.</p>}
        </>;
    }

    function input(key: keyof Edit, label: string, { maxLength = 128, disabled = false, optional = false }:
        { maxLength?: number; disabled?: boolean; optional?: boolean | string } = {}) {
        const mode = key.endsWith("_allocated") || key === "gtin" ? "numeric" :
            key.endsWith("_pence") || key.endsWith("_bps") ? "decimal" : "text";
        const suggestion = suggestions[key];
        return <div className="min-w-0">
            <label className="block">
                {label}{optional && <span className="text-gray-600"> ({optional === true ? "optional" : optional})</span>}
                <input type="text" className={field} inputMode={mode} maxLength={maxLength} disabled={disabled}
                    value={value(key)} onChange={event => update({ [key]: event.target.value })} />
            </label>
            {suggestion && (value(key) === suggestion.value ?
                <span className="text-gray-600">From {suggestion.source}{key === "brand" && suggestion.source === "manufacturer" && " · check brand"}</span>
                : <button type="button" className="text-left text-indigo-700 underline underline-offset-2 [overflow-wrap:anywhere]"
                    onClick={() => update({ [key]: suggestion.value })}>
                    Use {suggestion.value} from {suggestion.source}
                </button>)}
        </div>;
    }

    function listing(market: Marketplace) {
        const channel = `${market}-uk` as const;
        const candidates = item.matches?.[channel] ?? [];
        const decision = value(`${market}_match`) || "unreviewed";
        const id = value(`${market}_listing_id`);
        const stale = decision === "link" && !candidates.some(row => row.listing_id === id);
        const removed = !selected.includes(market);
        const wasLinked = item.preparation?.[`${market}_match`] === "link";
        function choose(choice: string) {
            const link = choice.startsWith("link:");
            update({
                [`${market}_match`]: link ? "link" : choice,
                [`${market}_listing_id`]: link ? choice.slice(5) : "",
                ...(choice === "external" ? { [`${market}_allocated`]: sharesStock(item, market) ? "all" : "0" } : {}),
            });
        }
        return <div key={market} className="min-w-0 space-y-2">
            {!removed && (market === "ebay"
                ? <EbayCategoryField enabled={expanded} productName={productName} optional={decision === "external"}
                    value={value("ebay_category")} suggestion={suggestions.ebay_category}
                    onChange={ebay_category => update({ ebay_category })} />
                : <AmazonCategoryField productName={productName} optional={decision === "external"}
                    value={value("amazon_category")} suggestion={suggestions.amazon_category}
                    onChange={amazon_category => update({ amazon_category })} />)}
            <label className="block">
                {channelNames[channel]} listing decision
                <select className={field} value={decision === "link" ? "link:" + id : decision}
                    onChange={event => choose(event.target.value)}>
                    <option value="unreviewed">{wasLinked ? "Unlink locally and review later" : "Review later"}</option>
                    <option value="new" disabled={removed || Boolean(candidates.length)}>Prepare a new listing</option>
                    <option value="external">Manage in seller portal</option>
                    {stale && <option disabled value={"link:" + id}>Review missing listing {id}</option>}
                    {candidates.map(row => <option key={row.listing_id} disabled={row.conflict} value={"link:" + row.listing_id}>
                        {row.sku_mismatch ? "SKU mismatch" : row.conflict ? "GTIN conflict" : "Link"} {row.listing_id} · {row.sku} · {row.title}
                    </option>)}
                </select>
            </label>
            {removed && decision === "link" && <p>This link stays on file without a draft. Choose review later to remove it.</p>}
            {wasLinked && decision !== "link" && <p className="font-medium text-amber-800">Saving removes the local link only.</p>}
            {decision === "external" && <p>Managed separately. No stock allocated here.</p>}
            {stale && <p className="text-amber-800">Choose another listing or review later.</p>}
            {candidates.length ? <>
                <p>Review these saved suggestions before linking. A possible match blocks a new listing.</p>
                <ul className="space-y-1">
                    {candidates.map(row => <li key={row.listing_id} className="rounded bg-white p-2 [overflow-wrap:anywhere]">
                        <strong>{row.sku_mismatch ? "Check SKU" : row.conflict ? "Check GTIN" : decision === "link" && id === row.listing_id
                            ? edit[`${market}_match`] ? "Link on save" : "Linked locally"
                            : "Suggested"} · {row.listing_id}</strong>
                        <div>{row.sku} · {row.title}</div>
                        {row.conflict && <p className="font-medium text-red-700">{row.sku_mismatch ? "Seller and website SKUs must match for dispatch." : "SKU matches but the GTIN differs. Verify the barcode before linking."}</p>}
                    </li>)}
                </ul>
            </> : <p>No local match. Check the seller portal for existing listings.</p>}
        </div>;
    }

    return <div className="divide-y divide-gray-200 border-t border-gray-200 text-xs leading-5 text-gray-700">
        <details className="pb-1" onToggle={event => setExpanded(event.currentTarget.open)}>
            <summary className={summary}>Marketplace details {listings.length > 0 && "and listing matches"}</summary>
            <div className={grid}>
                {input("brand", "Brand", { optional: !active })}
                {input("manufacturer", "Manufacturer", { optional: !selected.length })}
                {input("gtin", "GTIN (barcode number)", { maxLength: 14,
                    optional: !active || (!amazonNew && (exempt || "optional with an exemption")) })}
                {input("mpn", "Manufacturer part number (MPN)", {
                    optional: !ebayNew || amazonNew || barcode || (!exempt && "optional with a barcode") })}
                {input("gtin_exemption", "GTIN exemption reference", { maxLength: 255,
                    optional: !active || amazonNew || barcode || "optional with a GTIN" })}
            </div>
            <p className="my-2">Check these details before saving. They apply to this size across channels. Editing them leaves the website specifications unchanged.</p>
            {amazonNew && <p className="mb-2">New Amazon UK listings require a valid GTIN.</p>}
            {ebayNew && <p className="mb-2">For eBay UK, use an EAN or UPC{amazonNew ? "." : " or enter both the exemption reference and MPN."}</p>}
            {listings.length > 0 && <>
                <p className="mb-2 font-medium text-[#10275c]">Review the last imported offers. Approved listings sync automatically when enabled.</p>
                <div className={grid}>{listings.map(listing)}</div>
            </>}
        </details>
        {google && <p className="py-2">Google automatically assigns a category for Google Shopping and Google Ads.</p>}
        {google && !selected.length && <p className="py-2">
            {available != null && available >= 0 ? `Website and Google share ${available} available units.`
                : "Google shares website stock. Check Track Stock and the physical count in Stock details."}
        </p>}
        {selected.length > 0 && <>
            <details>
                <summary className={summary}>{shared ? "Shared stock" : "Stock allocation"}
                    {available != null && available >= 0 && <span className="ml-2 text-xs font-normal">{shared ? `${available} available` : `Website & Google · ${available}`}</span>}
                </summary>
                <p className="mb-2">{counted
                    ? `Physical count ${stock.stock} · Held ${held} · Safety stock ${safety}${reserved ? " · Reserved " + reserved : ""}`
                    : "Enable Track Stock and confirm the physical count in Stock details before allocating units."}</p>
                <div className={grid + " mb-2"}>
                    {selected.map(market => <div key={market}>
                        {sharesStock(item, market) ? stockLimit(market) : input(`${market}_allocated`, channelNames[`${market}-uk`] + " units", {
                            maxLength: 10, disabled: value(`${market}_match`) === "external" || (!counted && allocation(item, edit, market) === 0),
                        })}
                    </div>)}
                </div>
                {shared && <p className="mb-2">All follows available website stock as orders and restocks change it. Enter a limit to show fewer units, or 0 to pause sales. Marketplace updates can take time.</p>}
                {selected.some(market => !sharesStock(item, market)) &&
                    <p className="mb-2">Channels without All have dedicated stock. Withdraw an approved listing before releasing its units.</p>}
            </details>
            <details>
                <summary className={summary}>Costs and estimated profit</summary>
                <p className="mb-2">These fields are only for profit estimates. Enter costs per unit excluding VAT. Prices include 20% VAT. Fees use the full selling price.
                    Margin uses sales excluding VAT. Enter 0 for a known zero cost.</p>
                <div className="grid gap-3 sm:grid-cols-3">
                    {input("unit_cost_pence", "Unit cost (£)", { optional: true })}
                    {input("packaging_pence", "Packaging (£)", { optional: true })}
                    {input("shipping_cost_pence", "Shipping cost (£)", { optional: true })}
                </div>
                <div className={grid + " my-3"}>
                    {selected.map(market => {
                        const name = channelNames[`${market}-uk`];
                        const gross = prices[market];
                        const estimate = estimateProfit(gross, market, item, edit);
                        return <div key={market} className="min-w-0">
                            {input(`${market}_fee_bps`, name + " fee (%)", { optional: true })}
                            <div className="mt-2 rounded border border-gray-200 bg-white p-2 tabular-nums" aria-live="polite">
                                {gross ? <strong>{name} · {money(gross)}</strong> : "Check the sale price."}
                                {estimate ? <>
                                    <p>Net sale {money(estimate.net)} · Fee {money(estimate.fee)}</p>
                                    <p className={estimate.profit <= 0 ? "font-semibold text-red-700" : "font-semibold text-[#10275c]"}>
                                        Estimated profit {money(estimate.profit)} · Margin {estimate.margin}%
                                    </p>
                                </> : <p>Enter all three costs and the fee to estimate profit.</p>}
                            </div>
                        </div>;
                    })}
                </div>
            </details>
        </>}
        {released && <p className="py-1 font-medium text-amber-800">This clears the plan. To release previously allocated units, withdraw any approved listing first.</p>}
        {total == null && <p role="alert" className="py-1 text-red-700">Enter whole, non-negative units for each allocation.</p>}
        {balance != null && balance < 0 && <p role="alert" className="py-1 text-red-700">
            Short by {-balance} units. Check the physical count, safety stock and allocations.
        </p>}
    </div>;
}
