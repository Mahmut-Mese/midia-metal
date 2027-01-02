import { useEffect, useRef, useState } from "react";
import { channelNames, destinations, type Destination } from "@/lib/adminChannels";
import { allocation, allocationTotal, availableUnits, hundredths, inputValue, marketplaces, preparationChanges, sharesStock, type Edit, type PreparationEdits } from "@/lib/channelPreparation";
import { channelDefaults } from "@/lib/channelDefaults";
import ChannelPreparation from "./ChannelPreparation";
import { channelItems, draftFor, updateChannel, type Change, type Changes, type ChannelItem, type ChannelProduct } from "@/lib/channelSelection";

export type { Changes, ChannelItem, ChannelProduct } from "@/lib/channelSelection";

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
    publication?: boolean; ebayReady?: boolean; editingDraft?: boolean;
};

// Show the next action from the current form. The server checks every requirement again on Publish.
function nextAction(product: ChannelProduct, item: ChannelItem | undefined, edit: Edit, channel: Destination) {
    const market = channel === "amazon-uk" ? "amazon" : channel === "ebay-uk" ? "ebay" : null;
    if (!item) return "Add a size to configure its marketplace details.";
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

function ChannelOverview({ product, changes, onChange, preparationEdits = {}, onPrepare, publication, ebayReady, items, blocked, showDetails }:
    Props & { items: ChannelItem[]; blocked: string; showDetails: (channel: Destination, changes: Changes) => void }) {
    const creating = !product.id && !items.length;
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
        const market = channel === "amazon-uk" ? "amazon" : channel === "ebay-uk" ? "ebay" : null;
        const editable = rows.filter(({ item, edit }) => !market || !item ||
            (!item.approved?.includes(market) && inputValue(item, edit, `${market}_match`) !== "external"));
        function toggle() {
            // A partial selection fills the remaining editable rows. Locked rows stay unchanged.
            const select = editable.some(row => !row.channels.includes(channel));
            const next = updateChannel(changes, preparationEdits, editable.map(row => row.item), channel, { selected: select });
            if (market && select) showDetails(channel, next.changes);
            if (next.edits !== preparationEdits) onPrepare?.(next.edits);
            onChange?.(next.changes);
        }
        return { channel, count, toggle,
            disabled: !onChange || !editable.length, protectedRows: editable.length < rows.length };
    });
    const selected = (channel: Destination) => overview.some(row => row.channel === channel && row.count);
    return <div role="status" id="product-channels-help" className="space-y-2 text-xs leading-5 text-slate-600">
        <ul aria-label="Channel selection by size" className="grid grid-cols-2 gap-px overflow-hidden rounded-md border border-gray-200 bg-gray-200 lg:grid-cols-4">
            {overview.map(({ channel, count, toggle, disabled }) =>
                <li key={channel} className="bg-white">
                    <label className={`flex h-full items-center gap-2 px-2 py-2.5 sm:px-3 ${disabled ? "cursor-default" : "cursor-pointer hover:bg-sky-50"}`}>
                        <input type="checkbox" className="h-4 w-4 shrink-0 rounded accent-[#10275c]"
                            aria-label={`${channelNames[channel]} for all sizes`}
                            checked={count === total} disabled={disabled} onChange={toggle}
                            ref={node => { if (node) node.indeterminate = count > 0 && count < total; }} />
                        <span className="font-semibold text-[#10275c]">{channelNames[channel]}</span>
                    </label>
                </li>)}
        </ul>
        {overview.some(row => row.protectedRows) && <p>Approved listings and seller portal listings stay unchanged when you select or clear all sizes.</p>}
        {unsaved && <p>Save and reopen this product to include the new sizes in channel selection.</p>}
        {blocked ? <p className={product.price_on_request || product.inventory_review ? "text-amber-900" : undefined}>{blocked}</p> : <>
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

// Older listings can still have dedicated reservations. Keep their stock checks
// when editing a physical count, without adding another set of stock inputs.
function StockWarnings({ product, items, edits }: { product: ChannelProduct; items: ChannelItem[]; edits: PreparationEdits }) {
    const variants = new Map(product.variants?.map(row => [row.item_id || row.client_key, row]));
    return items.map(item => {
        const edit = edits[item.item_id] ?? {};
        const released = marketplaces.some(market => !sharesStock(item, market)
            && Number(item.preparation?.[`${market}_allocated`]) > 0 && allocation(item, edit, market) === 0);
        const row = variants.get(item.item_id) ?? { ...product, stock: product.stock_quantity };
        const total = allocationTotal(item, edit);
        const balance = product.track_stock && row.stock != null && row.stock !== "" && total != null
            ? Number(row.stock) - Number(row.safety_stock || 0) - (row.held_stock ?? 0) - total : 0;
        if (!released && total != null && balance >= 0) return null;
        return <div key={item.item_id} className="text-xs">
            {released && <p className="text-amber-800">Withdraw approved listings to release previously allocated units.</p>}
            {total == null && <p role="alert" className="text-red-700">Enter whole, non-negative units.</p>}
            {balance < 0 && <p role="alert" className="text-red-700">
                {item.sku} · Short by {-balance} units. Check stock and allocations.
            </p>}
        </div>;
    });
}

function ItemDetails({ item, size, open, setOpen, focused, children }: {
    item: ChannelItem; size: string; open: boolean; setOpen: (open: boolean) => void; focused: boolean;
    children: React.ReactNode;
}) {
    const heading = useRef<HTMLElement>(null);
    useEffect(() => {
        if (!focused) return undefined;
        const frame = requestAnimationFrame(() => {
            heading.current?.focus({ preventScroll: true });
            heading.current?.scrollIntoView({ block: "nearest" });
        });
        return () => cancelAnimationFrame(frame);
    }, [focused]);

    return <details role="group" aria-label={`Marketplace details for ${item.sku}`} open={open}
        onToggle={event => setOpen(event.currentTarget.open)}
        className="min-w-0 rounded-md border border-gray-200 bg-white px-3">
        <summary ref={heading} className="cursor-pointer py-2 text-sm text-[#10275c] [overflow-wrap:anywhere]">
            <span className="font-medium">{item.sku}</span>{size && <span className="text-slate-600"> · {size}</span>}
        </summary>
        {open && children}
    </details>;
}

export default function ProductChannels({ product, focusItem, changes, onChange, preparationEdits = {}, onPrepare, publication = false, ebayReady, editingDraft }: Props) {
    const items = channelItems(product);
    const creating = !product.id && !items.length;
    const sizes = new Map(product.variants?.map(row => [
        row.item_id || row.client_key, Object.values(row.attributes ?? {}).join(" · ") || row.value,
    ]));
    const sizeOf = (item: ChannelItem) => sizes.get(item.item_id) || item.size;
    const [expanded, setExpanded] = useState(true);
    const [openRows, setOpenRows] = useState<Record<string, boolean>>({});
    const first = focusItem ?? items.find(item => draftFor(changes, item, "ebay-uk").selected)?.item_id ?? items[0]?.item_id;
    const isOpen = (item: ChannelItem) => openRows[item.item_id] ?? item.item_id === first;
    function setRowOpen(id: string, open: boolean) {
        setOpenRows(rows => rows[id] === open ? rows : { ...rows, [id]: open });
    }
    function showDetails(channel: Destination, next: Changes) {
        setExpanded(true);
        if (items.length < 2) return;
        const selected = items.filter(item => draftFor(next, item, channel).selected);
        if (selected.length && !selected.some(isOpen)) setRowOpen(selected[0].item_id, true);
    }
    const summary = useRef<HTMLElement>(null);
    const multiple = items.length > 1;
    useEffect(() => {
        if (!focusItem || multiple) return undefined;
        const frame = requestAnimationFrame(() => summary.current?.focus());
        return () => cancelAnimationFrame(frame);
    }, [focusItem, multiple]);

    const blocked = product.price_on_request
        ? publication ? "Set a fixed price to choose channels." : "Set a fixed price to choose channels. Enquiry products stay on the website."
        : !creating && product.inventory_review ? "Review the options in Sizes & variants before choosing channels."
        : !creating && !publication && (product.inventory_version === 0 || !items.length) ? "Save this product to assign SKUs and enable sales channels."
        : !creating && !items.length ? "Add a size to configure sales channels." : "";
    const saved = editingDraft || blocked ? [] : items.filter(item => !item.item_id.startsWith("new:"))
        .flatMap(item => selectedChannels(changes, item).map(channel => ({ item, channel })));

    function preparation(item: ChannelItem) {
        const edit = preparationEdits[item.item_id] ?? {};
        const selected = selectedChannels(changes, item);
        const details = channelDefaults(product, item, selected, edit);
        const fields = <ChannelPreparation expanded={expanded} item={item} edit={details.edit} suggestions={details.suggestions}
            update={patch => onPrepare?.({ ...preparationEdits, [item.item_id]: { ...edit, ...patch } })}
            selected={marketplaces.filter(market => selected.includes(`${market}-uk`))}
            pendingProduct={publication && item.item_id.startsWith("new:") ? product : undefined}
            productName={product.name ?? ""} google={selected.some(googleLabel)} />;
        if (!multiple) return fields;
        const focused = item.item_id === focusItem;
        return <ItemDetails key={item.item_id} item={item} size={sizeOf(item)}
            open={isOpen(item)} setOpen={open => setRowOpen(item.item_id, open)} focused={focused}>{fields}</ItemDetails>;
    }

    return (
        <section aria-labelledby="product-channels-title"
            className="col-span-2 min-w-0 scroll-mt-24 space-y-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-3 sm:px-4">
            <h3 id="product-channels-title" className="text-sm font-semibold text-[#10275c]">Sales channels</h3>
            <ChannelOverview product={product} items={items} changes={changes} blocked={blocked} publication={publication}
                ebayReady={ebayReady} preparationEdits={preparationEdits} onChange={onChange} onPrepare={onPrepare}
                showDetails={showDetails} />
            {!blocked && onPrepare && items.some(item => item.preparation) &&
                <details className="space-y-2 border-t border-gray-200 pb-1" open={expanded}
                    onToggle={event => setExpanded(event.currentTarget.open)}>
                    <summary ref={summary} className="cursor-pointer pt-2 text-sm font-medium text-[#10275c]">Marketplace details and listing matches</summary>
                    {multiple ? items.map(preparation) : preparation(items[0])}
                </details>}
            {!creating && !blocked && onChange && onPrepare &&
                <StockWarnings product={product} items={items} edits={preparationEdits} />}
            {saved.length > 0 &&
                <details className="rounded-md border border-gray-200 bg-white px-3 py-2 text-xs leading-5 text-gray-700">
                    <summary className="cursor-pointer font-semibold text-[#10275c]">Readiness · Last saved</summary>
                    {saved.map(({ item, channel }) => {
                        const issues = item.readiness?.[channel] ?? item.issues;
                        return <div key={item.item_id + channel} className="mt-2">
                            <strong>{multiple && item.sku + " · "}{channelNames[channel]}</strong>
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
