import { Fragment, useEffect, useRef, useState, type ReactNode } from "react";
import { ChevronDown, ChevronRight, Copy, Trash2 } from "lucide-react";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { buildVariantValueFromDimensions, normalizeShippingNumber, normalizeVariantStock, stripCurrencyForAdmin } from "@/lib/adminProductUtils";
import { DIMENSION_FIELD_LABELS, DIMENSION_UNITS, dimensionColumnLabel, getDimensionUnit, type DimensionUnit } from "@/lib/dimensions";
import { marketplaces, type Stock } from "@/lib/channelPreparation";
import type { SizeFacts } from "@/lib/channelDefaults";
import type { VariantTableColumn } from "@/types/product";
import DimensionInput from "./DimensionInput";
import { draftFor, type ChannelProduct } from "./ProductChannels";
import { BulkChannelEdits, GoogleCells, InitialOffers, MarketHeading, OfferCells, offerRows, StockWarnings, type ChannelState } from "./VariantChannels";

export type VariantTab = "prices" | "shipping" | "matrix";
type Shipping = {
    shipping_weight_kg?: string | number | null;
    shipping_length_cm?: string | number | null;
    shipping_width_cm?: string | number | null;
    shipping_height_cm?: string | number | null;
    shipping_class?: string;
    ships_separately?: boolean;
};
type Variant = SizeFacts & Stock & Shipping & { sku?: string; price?: string };
type Entry = { variant: Variant; index: number };
type Props = {
    product: ChannelProduct & Shipping;
    channelState: ChannelState;
    tab: VariantTab;
    matrix?: ReactNode;
    onTab: (value: VariantTab) => void;
    onTracking: (tracking: boolean) => void;
    unit: DimensionUnit;
    onUnit: (unit: DimensionUnit) => void;
    entries: Entry[];
    groups?: { key: string; label: string; items: Entry[] }[];
    options: string[];
    collapsed: Record<string, boolean>;
    onCollapse: (key: string) => void;
    columns: VariantTableColumn[];
    draft: Variant;
    onField: (index: number | null, field: string, value: unknown) => void;
    onClone: (index: number) => void;
    onRemove: (index: number) => void;
    onAdd: () => void;
};

const input = "rounded-md border border-gray-300 bg-white px-2 py-1.5 text-sm text-gray-900 focus:border-[#eb5c10] focus:ring-1 focus:ring-[#eb5c10] disabled:bg-gray-100";
const numeric = input + " w-full min-w-[4.75rem] text-right tabular-nums";
const cell = "min-w-0 px-1.5 py-2 text-xs text-slate-600 before:mb-1 before:block before:content-[attr(data-label)] lg:before:hidden";
const heading = "px-2 py-2 text-left text-xs font-medium text-slate-600";
const tabStyle = "self-stretch flex-1 whitespace-normal rounded-none border-b-2 border-transparent px-3 py-3 text-sm data-[state=active]:border-[#eb5c10] data-[state=active]:text-[#10275c] data-[state=active]:shadow-none sm:flex-none";
const shippingKeys = ["shipping_length_cm", "shipping_width_cm", "shipping_height_cm"] as const;

// Commit on blur so changing a group name doesn't move the row mid-keystroke.
function Attribute({ value, name, commit }: { value: string; name: string; commit: (value: string) => void }) {
    const [draft, setDraft] = useState(value);
    useEffect(() => { setDraft(value); }, [value]);
    return <input type="text" value={draft} aria-label={name} placeholder={name} className={input + " w-full lg:w-28"}
        onChange={event => setDraft(event.target.value)}
        onBlur={() => { if (draft !== value) commit(draft); }}
        onKeyDown={event => {
            if (event.key === "Enter") { event.preventDefault(); event.currentTarget.blur(); }
        }} />;
}

export default function VariantEditor({ product, channelState, tab: requestedTab, matrix, onTab, onTracking, unit, onUnit, entries, groups, options,
    collapsed, onCollapse, columns, draft, onField, onClone, onRemove, onAdd }: Props) {
    const focusClone = useRef<number | null>(null);
    const tab = requestedTab === "matrix" && !matrix ? "prices" : requestedTab;
    const prices = tab === "prices";
    const offers = offerRows(product, entries, channelState.edits);
    const rows = Array.from(offers.values());
    const markets = !prices || !rows.length ? [] : marketplaces.map(market => ({
        market, count: rows.filter(({ item }) => draftFor(channelState.changes, item, `${market}-uk`).selected).length,
    }));
    const custom = columns.filter(column => column.key.startsWith("custom:"));
    const shipping = columns.filter(column => column.key === "shipping_weight_kg" ||
        column.key === "ships_separately" || column.key in DIMENSION_FIELD_LABELS);
    const attributes = groups ? options.filter(name => name.toLowerCase() !== "tab") : [];
    const identitySpan = 1 + attributes.length + custom.length;
    const marketSpan = markets.reduce((n, { count }) => n + (count ? 3 : 1), markets.length ? 2 : 0);
    const totalSpan = identitySpan + (prices ? 2 + marketSpan : shipping.length) + 1;
    const hasFreight = product.shipping_class === "freight" || entries.some(({ variant }) => variant.shipping_class === "freight");

    function row(variant: Variant, index: number | null) {
        const adding = index === null;
        const key = variant.item_id || variant.client_key;
        const offer = key ? offers.get(key) : undefined;
        const single = !adding && !groups && !product.variants?.length && Boolean(product.item_id);
        const sku = offer?.item.sku || variant.sku || (single && product.product_code) || (variant.client_key && `Row ${index + 1}`);
        const name = adding ? "new size" : sku || variant.value || `row ${index + 1}`;
        const update = (field: string, value: unknown) => onField(index, field, value);
        const generated = !groups && adding && buildVariantValueFromDimensions("Size", variant.shipping_length_cm,
            variant.shipping_width_cm, variant.shipping_height_cm);
        const size = single ? "Standard" : String(variant.value || "").replace(/^Size\s*:\s*/i, "");
        const duplicate = variant.client_key && entries.some(({ variant: other, index: otherIndex }) => otherIndex !== index &&
            (groups ? options.every(option => other.attributes?.[option]?.trim() === variant.attributes?.[option]?.trim())
                : other.option === variant.option && other.value?.trim() === variant.value?.trim()));
        return <tr key={key || (adding ? "draft" : index)} ref={variant.client_key ? node => {
            if (!node || index === null || focusClone.current !== index) return;
            focusClone.current = null;
            const field = node.querySelector<HTMLInputElement>("input");
            field?.focus();
            field?.select();
        } : undefined} className="grid grid-cols-2 items-start px-1 py-2 align-top hover:bg-slate-50 lg:table-row">
            <th scope="row" className="col-span-2 col-start-1 row-start-1 px-1.5 py-2 pr-24 text-left font-medium text-[#10275c] lg:min-w-[9.5rem] lg:max-w-[15rem] lg:px-3">
                {adding ? (!groups && !generated
                    ? <input type="text" aria-label="New size label" placeholder="Size label (optional)" value={variant.value ?? ""}
                        onChange={event => update("value", event.target.value)} className={input + " w-full min-w-[9rem]"} />
                    : generated || "New combination") : <>
                    {!groups && (variant.client_key ?
                        <input type="text" aria-label={`Size label for Row ${index + 1}`} required value={variant.value ?? ""}
                            onChange={event => update("value", event.target.value)} className={input + " w-full min-w-[9rem]"} />
                        : <span className="block">{size}</span>)}
                    <span className="block break-words font-mono text-xs font-normal text-slate-600 [overflow-wrap:anywhere]">
                        {sku || (groups ? `Row ${index + 1}` : "New size")}
                    </span>
                    {duplicate && <span className="block text-xs font-normal text-amber-800">
                        {groups ? "Change an option before saving." : "Change the size label before saving."}
                    </span>}
                </>}
                {prices && offer && <StockWarnings row={offer} edit={channelState.edits[offer.item.item_id] ?? {}} />}
                {!prices && variant.shipping_class === "freight" &&
                    <span className="block text-xs font-normal text-amber-800">Saved freight rule</span>}
            </th>
            {attributes.map(option => {
                const value = variant.attributes?.[option] ?? "";
                const commit = (value: string) => update("attributes", { ...variant.attributes, [option]: value });
                return <td key={option} data-label={option} className={cell}>{adding ?
                    <input type="text" aria-label={option} placeholder={option} value={value} className={input + " w-full lg:w-28"}
                        onChange={event => commit(event.target.value)} />
                    : <Attribute name={option} value={value} commit={commit} />}</td>;
            })}
            {custom.map(column => {
                const key = column.key.slice("custom:".length);
                return <td key={column.key} data-label={column.label} className={cell}>
                    <input type="text" aria-label={column.label + " for " + name} placeholder="Value" className={input + " w-full lg:w-24"}
                        value={variant.custom_fields?.[key] ?? ""}
                        onChange={event => update("custom_fields", { ...variant.custom_fields, [key]: event.target.value })} />
                </td>;
            })}
            {prices ? <>
                <td data-label="Website price (£)" className={cell + " border-gray-200 lg:w-28 lg:border-l"}>
                    <input type="text" inputMode="decimal" aria-label={`Website price in pounds for ${name}`} className={numeric}
                        value={stripCurrencyForAdmin(variant.price)} disabled={Boolean(product.price_on_request)} required={single && !product.price_on_request}
                        onChange={event => update("price", event.target.value)} placeholder={single ? "£0.00" : product.price || "£0.00"} />
                </td>
                <td data-label="Physical stock" className={cell + " lg:w-24"}>
                    <input id={adding ? undefined : `variant-stock-${index}`} type="number" min={0} step={1}
                        aria-label={`Physical stock for ${name}`} className={numeric} value={variant.stock ?? ""}
                        onChange={event => update("stock", adding ? event.target.value : normalizeVariantStock(event.target.value))}
                        placeholder={adding && product.track_stock ? "0" : undefined} />
                    {offer && product.track_stock && !offer.counted && <span className="mt-1 block text-amber-800">Enter count</span>}
                    {offer && offer.available != null && <span className={"mt-1 block text-right text-xs " +
                        (offer.available < 0 ? "text-red-700" : "text-slate-600")}>{offer.available} available</span>}
                </td>
                {marketSpan > 0 && adding ? <td colSpan={marketSpan} className="col-span-2 px-3 py-3 text-xs text-gray-600 lg:border-l">
                    Clone a row to copy its channel settings.
                </td> : <>
                    {markets.map(({ market, count }) =>
                        <OfferCells key={market} market={market} expanded={count > 0} row={offer} state={channelState} />)}
                    {marketSpan > 0 && <GoogleCells row={offer} state={channelState} />}
                </>}
            </> : shipping.map(column => {
                const field = column.key;
                const dimension = shippingKeys.find(key => key === field);
                return <td key={field} data-label={dimensionColumnLabel(field, column.label, unit)} className={cell + " lg:w-32"}>{dimension ?
                    <DimensionInput valueCm={variant[dimension]} fallbackCm={product[dimension]} unit={unit}
                        label={DIMENSION_FIELD_LABELS[dimension]} className={numeric}
                        onChangeCm={value => update(dimension, adding ? String(value ?? "") : value)} />
                    : field === "shipping_weight_kg" ?
                        <input type="number" min={0.01} step="0.001" aria-label="Weight (kg)" className={numeric}
                            value={variant.shipping_weight_kg ?? ""} placeholder={String(product.shipping_weight_kg ?? "")}
                            onChange={event => update(field, adding ? event.target.value : normalizeShippingNumber(event.target.value))} />
                        : <label className="flex cursor-pointer items-center gap-2 py-2">
                            <input type="checkbox" aria-label={`Own parcel for ${name}`} className="h-4 w-4 rounded accent-[#10275c]"
                                checked={Boolean(variant.ships_separately)} onChange={event => update(field, event.target.checked)} />
                            Yes
                        </label>}</td>;
            })}
            <td className="col-start-2 row-start-1 justify-self-end px-1.5 py-2 text-right lg:w-24">
                {adding ? <button type="button" onClick={onAdd}
                    className="rounded-md bg-orange px-4 py-2 text-xs font-bold text-white shadow-sm hover:bg-orange-hover">Add</button>
                    : !single && <div className="flex justify-end gap-1">
                        <button type="button" title="Clone" aria-label="Clone" onClick={() => {
                            focusClone.current = index + 1;
                            onClone(index);
                        }}
                            className="rounded-md p-2 text-slate-600 hover:bg-slate-100"><Copy className="h-4 w-4" /></button>
                        <button type="button" title="Remove" aria-label="Remove" onClick={() => onRemove(index)}
                            className="rounded-md p-2 text-red-600 hover:bg-red-50"><Trash2 className="h-4 w-4" /></button>
                    </div>}
            </td>
        </tr>;
    }

    return <Tabs id="product-variants" value={tab} onValueChange={value => onTab(value as VariantTab)}
        className="mt-5 min-w-0 rounded-lg border border-gray-200 bg-white text-gray-800">
        <div className="flex flex-wrap items-center justify-between gap-x-2 border-b">
            <TabsList aria-label="Product variants" className="flex h-auto min-w-0 justify-start rounded-none bg-transparent p-0">
                {matrix && <TabsTrigger value="matrix" className={tabStyle}>Price matrix</TabsTrigger>}
                <TabsTrigger data-variant-prices="" value="prices" className={tabStyle + " scroll-mt-24"}>Prices &amp; stock</TabsTrigger>
                <TabsTrigger value="shipping" className={tabStyle}>Shipping &amp; packaging</TabsTrigger>
            </TabsList>
            {!product.price_on_request && <label className="mx-3 flex cursor-pointer items-center gap-2 py-2 text-sm font-medium text-[#10275c]">
                <input type="checkbox" id="track-product-stock" checked={Boolean(product.track_stock)} className="h-4 w-4 rounded accent-[#10275c]"
                    onChange={event => onTracking(event.target.checked)} /> Track Stock
            </label>}
        </div>
        {matrix && <TabsContent value="matrix" className="mt-0 rounded-none">{matrix}</TabsContent>}
        {tab !== "matrix" && <TabsContent key={tab} value={tab} className="mt-0 rounded-none">
            <div className="space-y-2 px-3 py-3 text-xs leading-5 text-slate-600">
                {prices ? <>
                    {!product.price_on_request && <>
                        {!entries.length && !groups && <p>Enter a price and click <strong>Add</strong>. Leave the size blank for a single standard product.</p>}
                        <p>Enter the physical count once per size. {product.track_stock && "New rows without a count start at 0. "}Google Shopping and Google Ads follow the website price and availability.</p>
                        {rows.length > 0 && <>
                            <p>Choose a channel to use the website price or enter an override.
                                {" "}<strong>All</strong> follows available stock. Enter a lower limit or 0 to pause sales.</p>
                            {!product.track_stock && <p className="text-amber-800">Tick Track Stock above, then enter a physical count to set marketplace limits.</p>}
                            <BulkChannelEdits rows={rows} state={channelState} />
                        </>}
                    </>}
                    {!product.id && <InitialOffers product={product} state={channelState} />}
                </> : <>
                    <div className="flex flex-wrap items-center gap-3">
                        <label htmlFor="product-dimension-unit" className="text-sm font-medium">Measurement unit</label>
                        <select id="product-dimension-unit" value={unit} onChange={event => onUnit(getDimensionUnit(event.target.value))}
                            className={input} aria-describedby="product-dimension-unit-help">
                            {DIMENSION_UNITS.map(unit => <option key={unit} value={unit}>{unit}</option>)}
                        </select>
                        <p id="product-dimension-unit-help">Lengths convert automatically when you change the unit.</p>
                    </div>
                    <p>Delivery is calculated from weight and dimensions at checkout. Tick <strong>Own parcel</strong> to pack a unit separately.</p>
                    {hasFreight && <p className="text-amber-800">Existing freight rules still apply to {product.shipping_class === "freight" ? "this product" : "the marked sizes"}.</p>}
                </>}
            </div>
            <div className="overflow-x-auto rounded-b-lg border-t border-gray-200">
                <table className="block w-full text-sm lg:table" aria-label={prices ? "Prices and stock by size" : "Shipping and packaging by size"}>
                    <thead className="sr-only border-b border-gray-200 bg-gray-50 lg:not-sr-only">
                        <tr>
                            <th scope="col" className={heading + " pl-3"} rowSpan={prices ? 2 : 1}>{groups ? "SKU" : "Size / SKU"}</th>
                            {attributes.map(option => <th key={option} scope="col" className={heading} rowSpan={prices ? 2 : 1}>{option}</th>)}
                            {custom.map(column => <th key={column.key} scope="col" className={heading} rowSpan={prices ? 2 : 1}>{column.label}</th>)}
                            {prices ? <>
                                <th scope="colgroup" colSpan={2} className="border-l border-gray-200 bg-slate-100 py-2 font-semibold text-[#10275c]">Website</th>
                                {markets.map(({ market, count }) =>
                                    <MarketHeading key={market} market={market} count={count} total={entries.length} />)}
                                {marketSpan > 0 && <th scope="colgroup" colSpan={2} className="border-l bg-slate-100 px-2 py-2 font-semibold text-[#10275c]">Google</th>}
                            </> : shipping.map(column => <th key={column.key} scope="col" className={heading}>
                                {dimensionColumnLabel(column.key, column.label, unit)}
                            </th>)}
                            <th scope="col" className={heading + " text-right"} rowSpan={prices ? 2 : 1}>Actions</th>
                        </tr>
                        {prices && <tr>
                            <th scope="col" className={heading + " border-l"}>Price (£)</th>
                            <th scope="col" className={heading}>Stock</th>
                            {markets.map(({ market, count }) => <Fragment key={market}>
                                <th scope="col" className={heading + " border-l text-center"}>Use</th>
                                {count > 0 && <>
                                    <th scope="col" className={heading}>Price (£) <span className="block font-normal">(optional)</span></th>
                                    <th scope="col" className={heading}>Stock</th>
                                </>}
                            </Fragment>)}
                            {marketSpan > 0 && <>
                                <th scope="col" className={heading + " border-l text-center"}>Shopping</th>
                                <th scope="col" className={heading + " text-center"}>Ads</th>
                            </>}
                        </tr>}
                    </thead>
                    {groups ? groups.map(group => <tbody key={group.key} className="block divide-y divide-gray-200 lg:table-row-group">
                        <tr className="block lg:table-row"><th colSpan={totalSpan} scope="rowgroup" className="block bg-gray-50 lg:table-cell">
                            <button type="button" onClick={() => onCollapse(group.key)} aria-expanded={!collapsed[group.key]}
                                className="flex w-full items-center gap-2 px-3 py-2 text-left font-medium">
                                {collapsed[group.key] ? <ChevronRight className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
                                <span>{group.label}</span>
                                <span className="text-xs text-gray-500">{group.items.length} row{group.items.length === 1 ? "" : "s"}</span>
                            </button>
                        </th></tr>
                        {!collapsed[group.key] && group.items.map(entry => row(entry.variant, entry.index))}
                    </tbody>) : <tbody className="block divide-y divide-gray-200 lg:table-row-group">{entries.map(entry => row(entry.variant, entry.index))}</tbody>}
                    <tfoot className="block border-t-2 border-gray-200 bg-gray-50 lg:table-footer-group">{row(draft, null)}</tfoot>
                </table>
            </div>
        </TabsContent>}
    </Tabs>;
}
