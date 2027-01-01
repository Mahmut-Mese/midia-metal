import { useEffect, useState } from "react";
import { apiFetch } from "@/lib/api";
import type { ChannelProduct } from "@/lib/channelSelection";
import { channelNames } from "@/lib/adminChannels";
import EbayCategoryField from "./EbayCategoryField";
import { AmazonCategoryField } from "./MarketplaceCategoryField";
import type { Suggestions } from "@/lib/channelDefaults";
import {
    inputValue, marketplaces, sharesStock,
    type Edit, type Marketplace, type PreparedItem,
} from "@/lib/channelPreparation";

type Props = {
    item: PreparedItem;
    productName: string;
    pendingProduct?: ChannelProduct;
    edit: Edit;
    suggestions: Suggestions;
    update: (patch: Edit) => void;
    google: boolean;
    selected: Marketplace[];
};

const field = "mt-1 block w-full rounded-md border border-gray-300 bg-white px-2 py-1.5 text-sm text-gray-900 disabled:bg-gray-100";
const summary = "cursor-pointer py-2 text-sm font-medium text-[#10275c]";
const grid = "grid gap-3 sm:grid-cols-2";

// A pending row has no catalog item. Preview imported offers with the same
// selection the API will use for its SKU, without reserving or linking it.
function useListingPreview(product: ChannelProduct | undefined, key: string, gtin: string, open: boolean) {
    const [result, setResult] = useState<{ query: string; matches?: PreparedItem["matches"] }>();
    const row = product?.variants?.find(variant => variant.client_key === key);
    const code = product?.product_code?.trim().toUpperCase();
    let query = "";
    if (open && row && code && /^[A-Z0-9][A-Z0-9._-]{0,39}$/.test(code)) {
        const selection = row.attributes ?? { [row.option]: row.value };
        const params = new URLSearchParams({
            code, selection: JSON.stringify(selection), multiple: product.variants.length > 1 ? "1" : "0",
        });
        if (gtin.trim()) params.set("gtin", gtin.trim());
        query = params.toString();
    }
    useEffect(() => {
        if (!query) return undefined;
        const request = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const { matches } = await apiFetch<Pick<PreparedItem, "matches">>(
                    "/admin/product-listing-matches?" + query, { signal: request.signal });
                if (!request.signal.aborted) setResult({ query, matches });
            } catch {
                if (!request.signal.aborted) setResult({ query });
            }
        }, 300);
        return () => { window.clearTimeout(timer); request.abort(); };
    }, [query]);
    if (!product || !open) return {};
    if (!query) return { notice: "Enter a valid product code to check imported offers." };
    if (result?.query !== query) return { notice: "Checking imported offers…" };
    if (!result.matches) return { notice: "Couldn’t check imported offers. Reopen this section to retry." };
    return { matches: result.matches };
}

export default function ChannelPreparation({ item, productName, pendingProduct, edit, suggestions, update, google, selected }: Props) {
    const [expanded, setExpanded] = useState(false);
    const value = (key: keyof Edit) => inputValue(item, edit, key);
    const amazonNew = selected.includes("amazon") && value("amazon_match") === "new";
    const ebayNew = selected.includes("ebay") && value("ebay_match") === "new";
    const active = google || selected.length > 0;
    const barcode = Boolean(value("gtin").trim());
    const exempt = Boolean(value("gtin_exemption").trim());
    // A saved local link is independent of a draft. Keep it accessible when
    // the draft is removed, including while an unlink is pending.
    const listings = marketplaces.filter(market => selected.includes(market)
        || item.preparation?.[`${market}_match`] === "link" || value(`${market}_match`) === "link");
    const preview = useListingPreview(pendingProduct, item.item_id, value("gtin"), expanded && listings.length > 0);

    function input(key: keyof Edit, label: string, { maxLength = 128, optional = false }:
        { maxLength?: number; optional?: boolean | string } = {}) {
        const mode = key === "gtin" ? "numeric" : "text";
        const suggestion = suggestions[key];
        return <div className="min-w-0">
            <label className="block">
                {label}{optional && <span className="text-gray-600"> ({optional === true ? "optional" : optional})</span>}
                <input type="text" className={field} inputMode={mode} maxLength={maxLength}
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
        const candidates = (preview.matches ?? item.matches)?.[channel] ?? [];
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
            {stale && !preview.notice && <p className="text-amber-800">Choose another listing or review later.</p>}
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
            </> : !preview.notice && <p>No local match. Check the seller portal for existing listings.</p>}
        </div>;
    }

    return <div className="divide-y divide-gray-200 border-t border-gray-200 text-xs leading-5 text-gray-700">
        <details className="pb-1" onToggle={event => setExpanded(event.currentTarget.open)}>
            <summary className={summary}>Marketplace details and listing matches</summary>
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
                {preview.notice && <p role="status" className="mb-2">{preview.notice}</p>}
                <div className={grid}>{listings.map(listing)}</div>
            </>}
            {google && <p className="py-2">Google automatically assigns a category for Google Shopping and Google Ads.</p>}
        </details>
    </div>;
}
