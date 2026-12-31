import { useEffect, useRef, useState } from "react";
import { channelNames, destinations, money, type Destination } from "@/lib/adminChannels";
import { allocation, hundredths, inputValue, marketplaces, preparationChanges, reservedUnits, sharesStock, type Edit, type PreparationEdits, type PreparedItem, type Stock } from "@/lib/channelPreparation";
import { channelDefaults, type ProductFacts, type SizeFacts } from "@/lib/channelDefaults";
import ChannelPreparation from "./ChannelPreparation";
import type { QuantityPriceTierDraft } from "./QuantityPricingEditor";

type Draft = { channel: Destination; price_override_pence: number | null };
export type ChannelItem = PreparedItem & {
    size: string; website_price_pence: number;
    issues: string[]; drafts: Draft[];
};
export type ChannelProduct = Stock & Omit<ProductFacts, "variants" | "channel_items"> & {
    id?: number; active?: boolean; price_on_request?: boolean; channel_items?: ChannelItem[]; price?: string;
    inventory_review?: string;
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

// Both views edit the very same draft. Keep removal semantics identical, including
// the distinction between an old dedicated reservation and a shared stock limit.
export function updateChannel(changes: Changes, edits: PreparationEdits, item: ChannelItem | undefined,
    channel: Destination, patch: Partial<Pick<Change, "price" | "selected">>) {
    const current = draftFor(changes, item, channel);
    const next = { ...changes, [(current.item_id ?? "") + channel]: { ...current, ...patch } };
    if (item && patch.selected === false && (channel === "amazon-uk" || channel === "ebay-uk")) {
        const market = channel === "amazon-uk" ? "amazon" : "ebay";
        const edit = edits[item.item_id] ?? {};
        const shared = sharesStock(item, market);
        if (shared || allocation(item, edit, market) !== 0) {
            edits = { ...edits, [item.item_id]: { ...edit, [`${market}_allocated`]: shared ? "all" : "0" } };
        }
    }
    return { changes: next, edits };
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
    product: ChannelProduct; focusItem?: string; changes: Changes; onChange: (changes: Changes) => void;
    preparationEdits?: PreparationEdits; onPrepare?: (edits: PreparationEdits) => void;
    publication?: boolean; ebayReady?: boolean; onEditSizes?: () => void;
};

// Show the next action from the current form. The server checks every requirement again on Publish.
function nextAction(product: ChannelProduct, item: ChannelItem | undefined, edit: Edit, channel: Destination) {
    const market = channel === "amazon-uk" ? "amazon" : channel === "ebay-uk" ? "ebay" : null;
    if (!item) return market ? "Save a draft and reopen it to choose a category and review shared stock." : "";
    const value = (key: keyof Edit) => inputValue(item, edit, key).trim();
    const decision = market && value(`${market}_match`);
    if (decision === "external") return "This listing is managed outside Midia.";
    if (market && !value(`${market}_category`)) return "Category missing. Choose one in Marketplace details.";
    if (!product.track_stock) return "Enable Track Stock and enter a stock count.";
    if (market && sharesStock(item, market)) {
        const variant = product.variants?.find(row => row.item_id === item.item_id);
        const stock = variant ?? { ...product, stock: product.stock_quantity };
        const available = Number(stock.stock || 0) - Number(stock.safety_stock || 0) - (stock.held_stock ?? 0) - (reservedUnits(item, edit) ?? 0);
        const cap = edit[`${market}_allocated`] ?? item.stock_limits?.[market] ?? "all";
        if (available <= 0 || (cap !== "all" && !Number(cap))) return "Check available units and the limit in Shared stock.";
    } else if (market && !allocation(item, edit, market)) return "Assign units in Stock allocation.";
    if (market && (!decision || decision === "unreviewed")) return "Choose a listing decision in Marketplace details.";
    if (market && decision === "new" && item.matches?.[`${market}-uk`]?.length) return "Review possible matches in Marketplace details.";
    if (!value("brand")) return "Add a brand in Marketplace details.";
    if (market && !value("manufacturer")) return "Add a manufacturer in Marketplace details.";
    if (!value("gtin")) {
        if (market === "amazon" && decision === "new") return "Enter a GTIN for a new Amazon listing.";
        if (!value("gtin_exemption")) return "Enter a GTIN or an exemption in Marketplace details.";
    }
    return "";
}

function PublicationNotice({ product, changes, preparationEdits = {}, current, blocked, ebayReady }: Pick<Props, "product" | "changes" | "preparationEdits" | "ebayReady"> & {
    current?: ChannelItem; blocked: string;
}) {
    const sizes = blocked ? [] : product.id ? product.channel_items ?? [] : [undefined];
    const rows = sizes.map(item => {
        const channels = selectedChannels(changes, item);
        const edit = item && channelDefaults(product, item, channels, preparationEdits[item.item_id] ?? {}).edit;
        return { item, channels, edit };
    });
    return <div id="product-channels-help" role="status" className="space-y-1 text-xs leading-5 text-gray-700">
        <p>Save draft keeps your changes private. {product.active
            ? "Publish shows this product on the QA website."
            : "Turn on Active to publish to the QA website or submit to channels."}</p>
        {destinations.map(channel => {
            const selected = rows.filter(row => row.channels.includes(channel));
            if (!selected.length) return null;
            const problems = selected.map(({ item, edit }) => ({ item, reason: nextAction(product, item, edit, channel) }))
                .filter(row => row.reason);
            const first = problems.find(row => row.item === current) ?? problems[0];
            if (!first && !product.active) return null;
            const amazon = channel === "amazon-uk";
            return <p key={channel} className={"rounded-md px-3 py-2 " + (first ? "bg-amber-100 text-amber-950" : "bg-blue-50 text-[#10275c]")}>
                <strong>{channelNames[channel]}{amazon && " · Sandbox only"}</strong>{" "}
                {first ? <>
                    {sizes.length > 1 && first.item ? first.item.sku : "This product"}
                    {amazon ? " won’t be submitted." : " needs review."} {first.reason}
                    {problems.length > 1 && ` ${problems.length - 1} more ${problems.length === 2 ? "size needs" : "sizes need"} review.`}
                </> : amazon ? "Publish sends only sizes that pass final checks. No public listing is created."
                    : channel === "ebay-uk" ? "" : "Google publishing is off on QA."}
                {channel === "ebay-uk" && (ebayReady
                    ? " Publish approves eligible sizes for eBay sandbox sync using the selected stock settings."
                    : " eBay sandbox publishing is unavailable. Check Sales Channels.")}
            </p>;
        })}
    </div>;
}

export default function ProductChannels({ product, focusItem, changes, onChange, preparationEdits = {}, onPrepare, publication = false, ebayReady, onEditSizes }: Props) {
    const creating = !product.id;
    const items = creating ? [] : product.channel_items ?? [];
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

    const count = items.reduce((n, row) => n + selectedChannels(changes, row).length, 0);
    const website = creating ? "Unsaved" : !product.active ? "Inactive" : product.price_on_request ? "Enquiry" : "Active";
    const blocked = product.price_on_request
        ? publication ? "Set a fixed price to choose channels." : "Set a fixed price to choose channels. Enquiry products stay on the website."
        : !creating && (product.inventory_review || !item) ? "Review the options and save each sellable size before choosing channels." : "";
    const tier = product.quantity_price_tiers?.find(tier => Number(tier.min_quantity) === 1);
    const variant = creating ? product.variants?.[0] : product.variants?.find(row => row.item_id === item?.item_id);
    const perSize = creating && !tier && (product.variants?.length ?? 0) > 1;
    const price = perSize ? null : websitePrice(product, variant?.price, item);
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
                <span className="text-xs text-gray-600 sm:ml-auto" aria-live="polite">
                    {creating || publication ? (creating ? selected.length : count) + " selected"
                        : count ? count + (count === 1 ? " draft" : " drafts") : "No drafts"}
                </span>
            </div>
            {onEditSizes && <button type="button" onClick={onEditSizes}
                className="text-sm font-medium text-indigo-700 underline underline-offset-2">
                Edit prices and stock by size
            </button>}
            {blocked ? <p id={publication ? "product-channels-blocked" : "product-channels-help"} className="text-xs leading-5 text-amber-900">{blocked}</p> : !creating &&
                <label className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-xs font-medium text-gray-700">
                    Product or size
                    <select ref={picker} value={item.item_id} onChange={event => setSelection(event.target.value)}
                        className="min-w-0 max-w-full flex-auto rounded-md border border-gray-300 bg-white p-2 text-sm font-normal">
                        {items.map(row => <option key={row.item_id} value={row.item_id}>
                            {row.sku}{row.size && " · " + row.size}
                        </option>)}
                    </select>
                </label>}
            <div className="grid gap-x-6 sm:grid-cols-2">
                {destinations.map(channel => {
                    const current = draftFor(changes, item, channel);
                    const label = googleLabel(channel);
                    const name = channelNames[channel];
                    const locked = current.selected && marketplaces.some(market =>
                        channel === `${market}-uk` && item?.approved?.includes(market));
                    const update = (patch: Partial<Change>) => {
                        if (blocked) return;
                        const next = updateChannel(changes, preparationEdits, item, channel, patch);
                        if (next.edits !== preparationEdits) onPrepare?.(next.edits);
                        onChange(next.changes);
                    };
                    return <div key={channel} className="flex min-w-0 flex-wrap items-center justify-between gap-2 border-t border-gray-200 py-2">
                        <label className={"flex items-center gap-2 text-sm font-medium " +
                            (blocked ? "cursor-not-allowed text-gray-500" : "cursor-pointer text-[#10275c]")}>
                            <input type="checkbox" disabled={Boolean(blocked) || locked} className="h-4 w-4 rounded accent-[#10275c]"
                                title={locked ? "Withdraw this approved listing in Sales Channels first" : undefined}
                                aria-label={label ? name + " – " + label : name}
                                aria-describedby={blocked && publication ? "product-channels-blocked product-channels-help" : "product-channels-help"}
                                checked={current.selected} onChange={event => update({ selected: event.target.checked })} />
                            {name}
                        </label>
                        {label ? <span className="text-xs text-gray-600">{label}{!blocked && price ? " · " + money(price) : ""}</span>
                            : !blocked && current.selected && <ChannelPrice key={current.item_id ?? "new"} name={name}
                                price={price} perSize={perSize} override={current.price} onChange={price => update({ price })} />}
                    </div>;
                })}
            </div>
            {publication ? <PublicationNotice product={product} changes={changes} ebayReady={ebayReady}
                preparationEdits={preparationEdits} current={item} blocked={blocked} /> : !blocked && <p id="product-channels-help" className="text-xs leading-5 text-gray-600">
                {creating ? <>Save Product creates drafts for every size you add. No listings go live and no ads run.
                    {selectedMarkets.length > 0 &&
                        " Prices follow each size’s website price. An override applies to every size on that channel."}</> :
                    <>New drafts require approval in Sales Channels. Changes to approved listings sync automatically.
                        {" "}Clear a price to follow the website price again.</>}
            </p>}
            {!creating && !blocked && onPrepare && item.preparation && <ChannelPreparation key={item.item_id}
                item={item} edit={details.edit} suggestions={details.suggestions} update={prepare} selected={selectedMarkets} tracking={Boolean(product.track_stock)}
                productName={product.name ?? ""} google={selected.some(googleLabel)}
                stock={variant ?? (product.variants?.length ? {} : { ...product, stock: product.stock_quantity })} />}
            {!creating && selected.length > 0 &&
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
