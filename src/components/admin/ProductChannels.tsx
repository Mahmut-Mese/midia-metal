import { useEffect, useRef, useState } from "react";
import { channelNames, destinations, money, type Destination } from "@/lib/adminChannels";
import type { QuantityPriceTierDraft } from "./QuantityPricingEditor";

type Draft = { channel: Destination; price_override_pence: number | null };
type Item = {
    item_id: string; sku: string; size: string; website_price_pence: number;
    issues: string[]; drafts: Draft[];
};
type Product = {
    id?: number; price_on_request?: boolean; channel_items?: Item[]; price?: string;
    variants?: {item_id?: string; price?: string}[]; quantity_price_tiers?: QuantityPriceTierDraft[];
};
type Change = { item_id: string; channel: Destination; selected: boolean; price: string };
export type Changes = Record<string, Change>;

export function channelChanges(changes: Changes) {
    return Object.values(changes).map(({ item_id, channel, selected, price }) => {
        if (!selected || channel === "google-shopping") return { item_id, channel, selected };
        const pence = Math.round(Number(price) * 100);
        if (price && (!/^\d+(?:\.\d{1,2})?$/.test(price) || pence <= 0 || pence > 99999999)) {
            throw new Error("Enter a positive marketplace price with up to two decimal places, or leave it blank.");
        }
        return { item_id, channel, selected, price_override_pence: price ? pence : null };
    });
}

type Props = {
    product: Product; focusItem?: string; changes: Changes; onChange: (changes: Changes) => void;
};

export default function ProductChannels({ product, focusItem, changes, onChange }: Props) {
    const items = product.channel_items ?? [];
    const [selection, setSelection] = useState(focusItem);
    const item = items.find(row => row.item_id === selection) ?? items[0];
    const picker = useRef<HTMLSelectElement>(null);
    const section = useRef<HTMLDetailsElement>(null);

    useEffect(() => {
        if (!focusItem) return undefined;
        const frame = requestAnimationFrame(() => {
            if (section.current) {
                section.current.open = true;
                picker.current?.focus({ preventScroll: true });
                section.current.scrollIntoView({ block: "nearest" });
            }
        });
        return () => cancelAnimationFrame(frame);
    }, [focusItem]);

    function draft(row: Item, channel: Destination): Change {
        const saved = row.drafts.find(entry => entry.channel === channel);
        return changes[row.item_id + channel] ?? {
            item_id: row.item_id, channel, selected: Boolean(saved),
            price: saved?.price_override_pence ? (saved.price_override_pence / 100).toFixed(2) : "",
        };
    }

    const count = items.reduce((n, row) => n + destinations.filter(channel => draft(row, channel).selected).length, 0);
    const tier = product.quantity_price_tiers?.find(tier => Number(tier.min_quantity) === 1);
    const variant = product.variants?.find(row => row.item_id === item?.item_id);
    const amount = Number(String(tier?.price ?? (variant?.price || product.price || "")).replace(/[£,]/g, ""));
    const price = Number.isFinite(amount) && amount > 0 ? Math.round(amount * 100) : item?.website_price_pence;

    return (
        <details ref={section} className="col-span-2 min-w-0 scroll-mt-24 rounded-lg border border-gray-200 bg-gray-50 px-4">
            <summary className="cursor-pointer py-3 text-sm font-semibold text-[#10275c]">
                Sales channels
                <span className="ml-3 font-normal text-gray-600">
                    {count ? count + (count === 1 ? " draft" : " drafts") : "No drafts"}
                </span>
            </summary>
            {product.price_on_request || !item ? (
                <p className="mb-4 text-sm text-gray-600">{product.price_on_request ? "Enquiry products need a fixed price before they can be listed."
                    : product.id ? "Review the product options and save each sellable size before choosing a channel."
                        : "Save this product first. All marketplace and Shopping options start off."}</p>
            ) : (
                <div className="space-y-3 border-t border-gray-200 py-4">
                    <label className="block text-sm font-medium text-gray-700">Product or size
                        <select ref={picker} value={item.item_id} onChange={event => setSelection(event.target.value)}
                            className="mt-1 block w-full rounded-md border border-gray-300 bg-white p-2 text-sm font-normal">
                            {items.map(row => <option key={row.item_id} value={row.item_id}>
                                {row.sku}{row.size && " · " + row.size}
                            </option>)}
                        </select>
                    </label>
                    <p className="text-xs leading-5 text-gray-600">Saving creates drafts only. Leave a marketplace price blank to use the website price of {money(price)}.</p>
                    <div className="divide-y divide-gray-200">
                        {destinations.map(channel => {
                            const current = draft(item, channel);
                            const update = (patch: Partial<Change>) => onChange({ ...changes, [item.item_id + channel]: { ...current, ...patch } });
                            return <div key={channel} className="flex min-h-12 flex-wrap items-center justify-between gap-2 py-2">
                                <label className="flex cursor-pointer items-center gap-2 text-sm font-medium text-[#10275c]">
                                    <input type="checkbox" className="h-4 w-4 rounded accent-[#10275c]" checked={current.selected}
                                        onChange={event => update({ selected: event.target.checked })} />
                                    {channel === "google-shopping" ? "Google Merchant Center" : channelNames[channel]}
                                </label>
                                {channel === "google-shopping"
                                    ? <span className="text-xs text-gray-600">Free listings · {money(price)}</span>
                                    : current.selected && <label className="flex items-center gap-2 text-xs text-gray-600">
                                        Price (£)
                                        <input type="text" inputMode="decimal" aria-label={channelNames[channel] + " price in pounds"}
                                            className="w-28 rounded-md border border-gray-300 bg-white p-2 text-right text-sm text-gray-900"
                                            placeholder={(price / 100).toFixed(2)} value={current.price}
                                            onChange={event => update({ price: event.target.value })} />
                                    </label>}
                            </div>;
                        })}
                    </div>
                    {destinations.some(channel => draft(item, channel).selected) && <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-900">
                        <strong>Before publishing</strong>
                        <p>{item.issues.join(" ")} Connect the account and verify the listing, identifiers and delivery settings.</p>
                    </div>}
                </div>
            )}
        </details>
    );
}
