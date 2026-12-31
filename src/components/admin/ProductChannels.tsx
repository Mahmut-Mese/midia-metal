import { useEffect, useRef, useState } from "react";
import { channelNames, destinations, money, type Destination } from "@/lib/adminChannels";
import { allocation, availableUnits, hundredths, inputValue, marketplaces, preparationChanges, sharesStock, type Edit, type PreparationEdits, type PreparedItem, type Stock } from "@/lib/channelPreparation";
import { channelDefaults, type ProductFacts, type SizeFacts } from "@/lib/channelDefaults";
import ChannelPreparation from "./ChannelPreparation";
import type { QuantityPriceTierDraft } from "./QuantityPricingEditor";

type Draft = { channel: Destination; price_override_pence: number | null };
export type ChannelItem = PreparedItem & {
    size: string; website_price_pence: number;
    issues: string[]; drafts: Draft[];
};
export type ChannelProduct = Stock & Omit<ProductFacts, "variants" | "channel_items"> & {
    id?: number; item_id?: string; sku?: string; product_code?: string; active?: boolean; price_on_request?: boolean;
    channel_items?: ChannelItem[]; price?: string;
    inventory_review?: string; inventory_version?: number;
    track_stock?: boolean; stock_quantity?: Stock["stock"];
    variants?: (Stock & SizeFacts & { price?: string })[]; quantity_price_tiers?: QuantityPriceTierDraft[];
};
// A new product has a single set of destinations until the server assigns size IDs.
type Change = { item_id?: string; channel: Destination; selected: boolean; price: string };
export type Changes = Record<string, Change>;

export function draftFor(changes: Changes, row: ChannelItem | undefined, channel: Destination): Change {
    const saved = row?.drafts.find(entry => entry.channel === channel);
    return changes[(row?.item_id ?? "") + channel] ?? {
        item_id: row?.item_id, channel, selected: Boolean(saved),
        price: saved?.price_override_pence ? (saved.price_override_pence / 100).toFixed(2) : "",
    };
}

export function websitePrice(product: ChannelProduct, variantPrice?: string, item?: ChannelItem) {
    const tier = product.quantity_price_tiers?.find(row => Number(row.min_quantity) === 1);
    const amount = Number(String(tier?.price ?? (variantPrice || product.price || "")).replace(/[£,]/g, ""));
    return Number.isFinite(amount) && amount > 0 ? Math.round(amount * 100) : item?.website_price_pence;
}

// Removing a dedicated allocation releases the plan. Shared limits reset to All.
export function updateChannel(changes: Changes, edits: PreparationEdits, items: (ChannelItem | undefined)[],
    channel: Destination, patch: Partial<Pick<Change, "price" | "selected">>) {
    const next = { ...changes };
    let prepared = edits;
    for (const item of items) {
        const current = draftFor(changes, item, channel);
        if (patch.selected === current.selected && patch.price === undefined) continue;
        next[(current.item_id ?? "") + channel] = { ...current, ...patch };
        if (item && patch.selected === false && (channel === "amazon-uk" || channel === "ebay-uk")) {
            const market = channel === "amazon-uk" ? "amazon" : "ebay";
            const edit = edits[item.item_id] ?? {};
            const shared = sharesStock(item, market);
            if (shared || allocation(item, edit, market) !== 0) {
                if (prepared === edits) prepared = { ...edits };
                prepared[item.item_id] = { ...edit, [`${market}_allocated`]: shared ? "all" : "0" };
            }
        }
    }
    return { changes: next, edits: prepared };
}

export function ChannelPrice({ name, price, override, onChange, sku, perSize }: {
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

function selectedChannels(changes: Changes, row?: ChannelItem) {
    return destinations.filter(channel => draftFor(changes, row, channel).selected);
}

export function productPreparationChanges(product: ChannelProduct, changes: Changes, edits: PreparationEdits) {
    const items = product.channel_items ?? [];
    const patches = { ...edits };
    if (!product.price_on_request && !product.inventory_review) {
        for (const item of items) {
            const { edit } = channelDefaults(product, item, selectedChannels(changes, item), edits[item.item_id] ?? {});
            if (Object.keys(edit).length) patches[item.item_id] = edit;
        }
    }
    return preparationChanges(items, patches);
}

const googleLabel = (channel: Destination) =>
    channel === "google-shopping" ? "Free listings" : channel === "google-ads" ? "Paid Shopping" : "";

export function ProductDraftSummary({ product, publication }: { product: ChannelProduct; publication?: boolean }) {
    const selected = destinations.filter(channel =>
        product.channel_items?.some(row => row.drafts.some(draft => draft.channel === channel)));
    if (!selected.length) return null;

    return <p className="mt-1 text-xs font-medium text-indigo-700">
        {publication ? "Channels" : "Drafts"} · {selected.map(channel => channelNames[channel]).join(", ")}
    </p>;
}

function draftFields({ channel, selected, price }: Change) {
    if (!selected || googleLabel(channel)) return { channel };
    const pence = hundredths(price);
    if (price && !pence) {
        throw new Error("Enter a positive marketplace price with up to two decimal places, or leave it blank.");
    }
    return { channel, price_override_pence: price ? pence : null };
}

export function channelChanges(changes: Changes) {
    return Object.values(changes).map(change => ({
        item_id: change.item_id, selected: change.selected, ...draftFields(change),
    }));
}

export function initialChannels(changes: Changes) {
    return Object.values(changes).filter(change => change.selected).map(draftFields);
}

export function createdDraftSummary(product: ChannelProduct) {
    const checks = (product.channel_items ?? []).flatMap(row =>
        row.drafts.map(draft => row.readiness?.[draft.channel] ?? row.issues));
    if (!checks.length) return undefined;
    const issues = checks.filter(list => list.length);
    const saved = checks.length + (checks.length === 1 ? " draft saved." : " drafts saved.");
    return issues.length
        ? saved + " " + issues.length + (issues.length === 1 ? " needs review. " : " need review. ") + issues[0][0]
        : saved + " Local checks passed.";
}

type Props = {
    product: ChannelProduct; focusItem?: string; changes: Changes; onChange?: (changes: Changes) => void;
    preparationEdits?: PreparationEdits; onPrepare?: (edits: PreparationEdits) => void;
    publication?: boolean; ebayReady?: boolean; onEditSizes?: () => void;
};

// Show the next action from the current form. The server checks every requirement again on Publish.
function nextAction(product: ChannelProduct, item: ChannelItem | undefined, edit: Edit, channel: Destination) {
    const market = channel === "amazon-uk" ? "amazon" : channel === "ebay-uk" ? "ebay" : null;
    if (!item) return "Save a draft and reopen it to review each size.";
    const value = (key: keyof Edit) => inputValue(item, edit, key).trim();
    const decision = market && value(`${market}_match`);
    if (decision === "external") return "This listing is managed outside Midia.";
    if (market && !value(`${market}_category`)) return "Category missing. Choose one in Marketplace details.";
    if (!product.track_stock) return "Enable Track Stock and enter a stock count.";
    const variant = product.variants?.find(row => (row.item_id || row.client_key) === item.item_id);
    const stock = variant ?? (product.variants?.length ? {} : { ...product, stock: product.stock_quantity });
    if (market && !sharesStock(item, market)) {
        if (!allocation(item, edit, market)) return "Assign stock to this size.";
    } else {
        const available = availableUnits(item, edit, stock, Boolean(product.track_stock));
        const cap = market && (edit[`${market}_allocated`] ?? item.stock_limits?.[market] ?? "all");
        if (available == null || available <= 0 || (market && cap !== "all" && !Number(cap)))
            return "Check the available stock for this size.";
    }
    if (market && (!decision || decision === "unreviewed")) return "Choose a listing decision in Marketplace details.";
    if (market && decision === "new" && item.matches?.[`${market}-uk`]?.length) return "Review possible matches in Marketplace details.";
    if (!value("brand")) return "Add a brand in Marketplace details.";
    if (market && !value("manufacturer")) return "Add a manufacturer in Marketplace details.";
    if (!value("gtin")) {
        if (market === "amazon" && decision === "new") return "Enter a GTIN for a new Amazon listing.";
        if (!value("gtin_exemption")) return "Enter a GTIN or an exemption in Marketplace details.";
        if (market === "ebay" && decision === "new" && !value("mpn")) return "Add the MPN in Marketplace details.";
    }
    return "";
}

function ChannelOverview({ product, changes, onChange, preparationEdits = {}, onPrepare, publication, ebayReady, items, blocked }:
    Props & { items: ChannelItem[]; blocked: string }) {
    const creating = !product.id;
    const total = creating || blocked ? Math.max(product.variants?.length ?? 0, 1) : items.length;
    const unsaved = !creating && !blocked && (product.variants?.length ?? 0) > items.length;
    const sizes: (ChannelItem | undefined)[] = blocked ? [] : creating ? [undefined] : items;
    const rows = sizes.map(item => {
        const channels = selectedChannels(changes, item);
        const edit = item ? channelDefaults(product, item, channels, preparationEdits[item.item_id] ?? {}).edit : {};
        return { item, channels, edit };
    });
    const issues = new Map<string, Set<string>>();
    const overview = destinations.map(channel => {
        const selected = rows.filter(row => row.channels.includes(channel));
        const reasons = new Map<string, string[]>();
        for (const { item, edit } of selected) {
            const reason = nextAction(product, item, edit, channel);
            if (!reason) continue;
            const skus = reasons.get(reason) ?? [];
            if (item?.sku) skus.push(item.sku);
            reasons.set(reason, skus);
        }
        const unavailable = publication && channel === "ebay-uk" && !ebayReady && selected.length > 0;
        if (unavailable) reasons.set("Sandbox publishing is unavailable. Check Sales Channels.", []);
        for (const [reason, skus] of reasons) {
            const who = !creating && skus.length && skus.length < total ? skus.join(", ") : "";
            const detail = who ? who + " · " + reason : reason;
            issues.set(detail, (issues.get(detail) ?? new Set<string>()).add(channelNames[channel]));
        }
        const count = creating && selected.length ? total : selected.length;
        const status = blocked ? "Unavailable" : !count ? "Not selected" : reasons.size ? "Needs review"
            : !product.active ? "Inactive" : !publication ? "Draft" : googleLabel(channel) ? "QA only" : "Checks on publish";
        const market = channel === "amazon-uk" ? "amazon" : channel === "ebay-uk" ? "ebay" : null;
        const editable = rows.filter(({ item, edit }) => !market || !item ||
            (!item.approved?.includes(market) && inputValue(item, edit, `${market}_match`) !== "external"));
        function toggle() {
            // A partial selection fills the remaining editable rows. Locked rows stay unchanged.
            const select = editable.some(row => !row.channels.includes(channel));
            const next = updateChannel(changes, preparationEdits, editable.map(row => row.item), channel, { selected: select });
            if (next.edits !== preparationEdits) onPrepare?.(next.edits);
            onChange?.(next.changes);
        }
        return { channel, count, status, warning: reasons.size > 0, toggle,
            disabled: !onChange || !editable.length, protectedRows: editable.length < rows.length };
    });
    const selected = (channel: Destination) => overview.some(row => row.channel === channel && row.count);
    return <div role="status" id="product-channels-help" className="space-y-2 text-xs leading-5 text-slate-600">
        <ul aria-label="Channel selection by size" className="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-gray-200 bg-gray-200 lg:grid-cols-4">
            {overview.map(({ channel, count, status, warning, toggle, disabled }) =>
                <li key={channel} className="bg-white">
                    <label className={`flex h-full items-start gap-2 px-2 py-2 sm:px-3 ${disabled ? "cursor-default" : "cursor-pointer hover:bg-sky-50"}`}>
                        <input type="checkbox" className="mt-0.5 h-4 w-4 shrink-0 rounded accent-[#10275c]"
                            aria-label={`${channelNames[channel]} for all sizes`} aria-describedby={`sizes-${channel}`}
                            checked={count === total} disabled={disabled} onChange={toggle}
                            ref={node => { if (node) node.indeterminate = count > 0 && count < total; }} />
                        <span className="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-1">
                            <strong className="col-span-2 font-semibold text-[#10275c] sm:col-span-1">{channelNames[channel]}</strong>
                            <span id={`sizes-${channel}`} className="col-start-2 row-start-2 tabular-nums sm:row-start-1"
                                aria-label={`${count} of ${total} sizes selected`}>{count}/{total}</span>
                            <span className={"row-start-2 sm:col-span-2 " + (warning ? "font-medium text-amber-800" : count ? "text-sky-800" : "")}>{status}</span>
                        </span>
                    </label>
                </li>)}
        </ul>
        {overview.some(row => row.protectedRows) && <p>Approved listings and seller portal listings stay unchanged when you select or clear all sizes.</p>}
        {unsaved && <p>Save new rows marked “Save first” to include them in channel selection.</p>}
        {blocked ? <p className="text-amber-900">{blocked}</p> : <>
            {publication ? <p>Save draft keeps your changes private. {product.active
                ? "Publish shows this product on the QA website."
                : "Turn on Active to publish to the QA website or submit to channels."}
                {selected("amazon-uk") && " Amazon UK uses the sandbox only."}
                {selected("ebay-uk") && (ebayReady ? " Publish approves eligible eBay sizes for sandbox sync." : " eBay sandbox publishing is off.")}
                {(selected("google-shopping") || selected("google-ads")) && " Google publishing is off on QA."}
            </p> : <p>{creating ? "Save Product creates drafts for every size you add. No listings go live and no ads run."
                    : "New drafts require approval in Sales Channels. Approved listings sync when enabled."}</p>}
            {issues.size > 0 && <details className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-amber-950">
                <summary className="cursor-pointer font-semibold">Issues to resolve ({issues.size})</summary>
                <ul className="mt-1 space-y-1">
                    {Array.from(issues, ([detail, names]) =>
                        <li key={detail} className="[overflow-wrap:anywhere]"><strong>{[...names].join(" and ")}</strong> · {detail}</li>)}
                </ul>
            </details>}
        </>}
    </div>;
}

export default function ProductChannels({ product, focusItem, changes, onChange, preparationEdits = {}, onPrepare, publication = false, ebayReady, onEditSizes }: Props) {
    const creating = !product.id;
    // Match the price table by inventory ID, including unsaved copies and collapsed groups.
    const keys = product.variants?.length ? new Set(product.variants.map(row => row.item_id || row.client_key)) : null;
    const items = creating ? [] : (product.channel_items ?? []).filter(item =>
        keys ? keys.has(item.item_id) : !product.item_id || item.item_id === product.item_id);
    const [selection, setSelection] = useState(focusItem);
    const item = items.find(row => row.item_id === selection) ?? items[0];
    const picker = useRef<HTMLSelectElement>(null);
    const section = useRef<HTMLElement>(null);

    useEffect(() => {
        if (!focusItem) return undefined;
        const frame = requestAnimationFrame(() => {
            picker.current?.focus({ preventScroll: true });
            section.current?.scrollIntoView({ block: "nearest" });
        });
        return () => cancelAnimationFrame(frame);
    }, [focusItem]);

    const website = creating ? "Unsaved" : !product.active ? "Inactive" : product.price_on_request ? "Enquiry" : "Active";
    const blocked = product.price_on_request
        ? publication ? "Set a fixed price to choose channels." : "Set a fixed price to choose channels. Enquiry products stay on the website."
        : !creating && (product.inventory_review || !item) ? "Review the options and save each sellable size before choosing channels." : "";
    const edit = preparationEdits[item?.item_id] ?? {};
    const prepare = (patch: Edit) => onPrepare?.({ ...preparationEdits, [item.item_id]: { ...edit, ...patch } });
    const selected = blocked ? [] : selectedChannels(changes, item);
    const details = item && channelDefaults(product, item, selected, edit);
    const needsReview = creating ? 0 : selected.filter(channel => (item.readiness?.[channel] ?? item.issues).length).length;
    const selectedMarkets = marketplaces.filter(market => selected.includes(`${market}-uk`));

    return (
        <section ref={section} aria-labelledby="product-channels-title"
            className="col-span-2 min-w-0 scroll-mt-24 space-y-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-3 sm:px-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 id="product-channels-title" className="text-sm font-semibold text-[#10275c]">Sales channels</h3>
                <span className={"rounded-full px-2 py-0.5 text-xs font-medium " + (website === "Active" ?
                    "bg-green-100 text-green-800" : "bg-gray-200 text-gray-700")}>Website · {website}</span>
                <span className="text-xs text-slate-600">Select all sizes or edit individual rows below.</span>
                {onEditSizes && <button type="button" onClick={onEditSizes}
                    className="text-xs font-medium text-indigo-700 underline underline-offset-2 sm:ml-auto">
                    Edit prices, stock and shipping
                </button>}
            </div>
            <ChannelOverview product={product} items={items} changes={changes} blocked={blocked} publication={publication}
                ebayReady={ebayReady} preparationEdits={preparationEdits} onChange={onChange} onPrepare={onPrepare} />
            {!blocked && !creating &&
                <label className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs font-medium text-gray-700">
                    Product or size
                    <select ref={picker} value={item.item_id} onChange={event => setSelection(event.target.value)}
                        className="min-w-0 max-w-full flex-auto rounded-md border border-gray-300 bg-white p-2 text-sm font-normal">
                        {items.map(row => <option key={row.item_id} value={row.item_id}>
                            {row.sku}{row.size && " · " + row.size}
                        </option>)}
                    </select>
                </label>}
            {!creating && !blocked && onPrepare && item.preparation && <ChannelPreparation key={item.item_id}
                item={item} edit={details.edit} suggestions={details.suggestions} update={prepare} selected={selectedMarkets}
                productName={product.name ?? ""} google={selected.some(googleLabel)} />}
            {!creating && selected.length > 0 && !item.item_id.startsWith("new:") &&
                <details className="rounded-md border border-gray-200 bg-white px-3 py-2 text-xs leading-5 text-gray-700">
                    <summary className="cursor-pointer font-semibold text-[#10275c]">Readiness · Last saved
                        <span className="ml-2 font-normal">{needsReview
                            ? `${needsReview} of ${selected.length} to review` : "Local checks passed"}</span>
                    </summary>
                    {selected.map(channel => {
                        const issues = item.readiness?.[channel] ?? item.issues;
                        return <div key={channel} className="mt-2">
                            <strong>{channelNames[channel]}</strong>
                            {issues.length ? <ul className="list-disc pl-4 text-amber-900">
                                {issues.map(issue => <li key={issue}>{issue}</li>)}
                            </ul> : <span> · Local checks passed</span>}
                        </div>;
                    })}
                    <p className="mt-2">{publication ? "Publish checks each size again using your latest changes."
                        : "Save and reopen for updated checks. Account, listing and delivery approval are still required."}</p>
                </details>}
        </section>
    );
}
