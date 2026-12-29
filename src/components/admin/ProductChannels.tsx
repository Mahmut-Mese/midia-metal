import { useEffect, useRef, useState } from "react";
import { channelNames, destinations, money, type Destination } from "@/lib/adminChannels";
import { allocation, hundredths, marketplaces, type Edit, type PreparationEdits, type PreparedItem } from "@/lib/channelPreparation";
import ChannelPreparation, { type Stock } from "./ChannelPreparation";
import type { QuantityPriceTierDraft } from "./QuantityPricingEditor";

type Draft = { channel: Destination; price_override_pence: number | null };
type Item = PreparedItem & {
    size: string; website_price_pence: number;
    issues: string[]; drafts: Draft[];
};
export type ChannelProduct = Stock & {
    id?: number; active?: boolean; price_on_request?: boolean; channel_items?: Item[]; price?: string;
    inventory_review?: string;
    track_stock?: boolean; stock_quantity?: Stock["stock"];
    variants?: (Stock & { item_id?: string; price?: string })[]; quantity_price_tiers?: QuantityPriceTierDraft[];
};
// A new product has a single set of destinations until the server assigns size IDs.
type Change = { item_id?: string; channel: Destination; selected: boolean; price: string };
export type Changes = Record<string, Change>;

const googleLabel = (channel: Destination) =>
    channel === "google-shopping" ? "Free listings" : channel === "google-ads" ? "Paid Shopping" : "";

export function ProductDraftSummary({ product }: { product: ChannelProduct }) {
    const selected = destinations.filter(channel =>
        product.channel_items?.some(row => row.drafts.some(draft => draft.channel === channel)));
    if (!selected.length) return null;

    return <p className="mt-1 text-xs font-medium text-indigo-700">
        Drafts · {selected.map(channel => channelNames[channel]).join(", ")}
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
};

export default function ProductChannels({ product, focusItem, changes, onChange, preparationEdits = {}, onPrepare }: Props) {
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

    function draft(row: Item | undefined, channel: Destination): Change {
        const saved = row?.drafts.find(entry => entry.channel === channel);
        return changes[(row?.item_id ?? "") + channel] ?? {
            item_id: row?.item_id, channel, selected: Boolean(saved),
            price: saved?.price_override_pence ? (saved.price_override_pence / 100).toFixed(2) : "",
        };
    }

    const count = items.reduce((n, row) => n + destinations.filter(channel => draft(row, channel).selected).length, 0);
    const website = creating ? "Unsaved" : !product.active ? "Inactive" : product.price_on_request ? "Enquiry" : "Active";
    const blocked = product.price_on_request
        ? "Set a fixed price to choose channels. Enquiry products stay on the website."
        : !creating && (product.inventory_review || !item) ? "Review the options and save each sellable size before choosing channels." : "";
    const tier = product.quantity_price_tiers?.find(tier => Number(tier.min_quantity) === 1);
    const variant = creating ? product.variants?.[0] : product.variants?.find(row => row.item_id === item?.item_id);
    const amount = Number(String(tier?.price ?? (variant?.price || product.price || "")).replace(/[£,]/g, ""));
    const perSize = creating && !tier && (product.variants?.length ?? 0) > 1;
    const price = perSize ? null : Number.isFinite(amount) && amount > 0 ? Math.round(amount * 100) : item?.website_price_pence;
    const edit = preparationEdits[item?.item_id] ?? {};
    const prepare = (patch: Edit) => onPrepare?.({ ...preparationEdits, [item.item_id]: { ...edit, ...patch } });
    const selected = blocked ? [] : destinations.filter(channel => draft(item, channel).selected);
    const needsReview = creating ? 0 : selected.filter(channel => (item.readiness?.[channel] ?? item.issues).length).length;
    const prices = Object.fromEntries(marketplaces.flatMap(market => {
        const channel = `${market}-uk` as const;
        if (!selected.includes(channel)) return [];
        const override = draft(item, channel).price;
        return [[market, override ? hundredths(override) : price]];
    }));

    return (
        <section ref={section} aria-labelledby="product-channels-title"
            className="col-span-2 min-w-0 scroll-mt-24 space-y-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-3 sm:px-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 id="product-channels-title" className="text-sm font-semibold text-[#10275c]">Sales channels</h3>
                <span className={"rounded-full px-2 py-0.5 text-xs font-medium " + (website === "Active" ?
                    "bg-green-100 text-green-800" : "bg-gray-200 text-gray-700")}>Website · {website}</span>
                <span className="text-xs text-gray-600 sm:ml-auto" aria-live="polite">
                    {creating ? selected.length + " selected" : count ? count + (count === 1 ? " draft" : " drafts") : "No drafts"}
                </span>
            </div>
            {blocked ? <p id="product-channels-help" className="text-xs leading-5 text-amber-900">{blocked}</p> : !creating &&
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
                    const current = draft(item, channel);
                    const label = googleLabel(channel);
                    const name = channelNames[channel];
                    const update = (patch: Partial<Change>) => {
                        if (blocked) return;
                        if (!creating && patch.selected === false && (channel === "amazon-uk" || channel === "ebay-uk")) {
                            const market = channel === "amazon-uk" ? "amazon" : "ebay";
                            if (allocation(item, edit, market) !== 0) prepare({ [`${market}_allocated`]: "0" });
                        }
                        onChange({ ...changes, [(current.item_id ?? "") + channel]: { ...current, ...patch } });
                    };
                    return <div key={channel} className="flex min-w-0 flex-wrap items-center justify-between gap-2 border-t border-gray-200 py-2">
                        <label className={"flex items-center gap-2 text-sm font-medium " +
                            (blocked ? "cursor-not-allowed text-gray-500" : "cursor-pointer text-[#10275c]")}>
                            <input type="checkbox" disabled={Boolean(blocked)} className="h-4 w-4 rounded accent-[#10275c]"
                                aria-label={label ? name + " – " + label : name} aria-describedby="product-channels-help"
                                checked={current.selected} onChange={event => update({ selected: event.target.checked })} />
                            {name}
                        </label>
                        {label ? <span className="text-xs text-gray-600">{label}{!blocked && price ? " · " + money(price) : ""}</span>
                            : !blocked && current.selected && <label className="flex items-center gap-2 text-xs text-gray-600">
                                Price (£)
                                <input type="text" inputMode="decimal" aria-label={name + " price in pounds"}
                                    className="w-24 rounded-md border border-gray-300 bg-white px-2 py-1 text-right text-sm text-gray-900"
                                    placeholder={price ? (price / 100).toFixed(2) : "Website"} value={current.price}
                                    onChange={event => update({ price: event.target.value })} />
                            </label>}
                    </div>;
                })}
            </div>
            {!blocked && <p id="product-channels-help" className="text-xs leading-5 text-gray-600">
                {creating ? <>Save Product creates drafts for every size you add. No listings go live and no ads run.
                    {marketplaces.some(market => selected.includes(`${market}-uk`)) &&
                        " Leave prices blank to use each size’s website price. An override applies to every size on that channel."}</> :
                    <>New drafts require approval in Sales Channels. Changes to approved listings sync automatically.
                        {" "}Blank marketplace prices use the website price{price ? " of " + money(price) : ""}.</>}
            </p>}
            {!creating && !blocked && onPrepare && item.preparation && <ChannelPreparation key={item.item_id}
                item={item} edit={edit} update={prepare} prices={prices} tracking={Boolean(product.track_stock)}
                google={selected.some(googleLabel)}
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
                    <p className="mt-2">Save and reopen for updated checks. Account, listing and delivery approval are still required.</p>
                </details>}
        </section>
    );
}
