import { useEffect, useId, useRef, useState } from "react";
import { ChevronDown, Copy, Plus, Trash2, Undo2 } from "lucide-react";
import { buildVariantValueFromDimensions, normalizeShippingNumber, normalizeVariantStock, stripCurrencyForAdmin } from "@/lib/adminProductUtils";
import { DIMENSION_FIELD_LABELS, DIMENSION_UNITS, fromCentimetres, getDimensionUnit, type DimensionUnit } from "@/lib/dimensions";
import { formatVariantDimensionValue } from "@/lib/variants";
import type { Stock } from "@/lib/channelPreparation";
import type { SizeFacts } from "@/lib/channelDefaults";
import type { VariantTableColumn } from "@/types/product";
import type { ChannelProduct } from "./ProductChannels";
import DimensionInput from "./DimensionInput";
import "./variant-editor.css";

type Shipping = {
    shipping_weight_kg?: string | number | null;
    shipping_length_cm?: string | number | null;
    shipping_width_cm?: string | number | null;
    shipping_height_cm?: string | number | null;
    shipping_class?: string;
    ships_separately?: boolean;
};
type Variant = SizeFacts & Stock & Shipping & {
    sku?: string;
    price?: string;
    dimension_unit?: DimensionUnit;
    size_group?: string;
};
type Entry = { variant: Variant; index: number };
type Props = {
    product: ChannelProduct & Shipping;
    onTracking: (tracking: boolean) => void;
    unit: DimensionUnit;
    onUnit: (unit: DimensionUnit) => void;
    entries: Entry[];
    options: string[];
    columns: VariantTableColumn[];
    draft: Variant;
    onField: (index: number | null, field: string, value: unknown) => void;
    onClone: (index: number) => void;
    onRemove: (index: number) => void;
    onAdd: () => boolean;
    onCancelAdd: () => void;
    onUndo?: () => void;
    combinationCount?: number;
    publishToAssign?: boolean;
};

const dimensions = ["shipping_length_cm", "shipping_width_cm", "shipping_height_cm"] as const;
const secondary = "rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50";
const primary = "inline-flex items-center justify-center gap-2 rounded-md bg-[#10275c] px-4 py-2 text-sm font-semibold text-white hover:bg-[#193975] disabled:opacity-50";

function SizeIcon() {
    return <svg aria-hidden="true" className="variant-size-icon" viewBox="0 0 86 68" fill="none" stroke="#345687" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
        <path d="m9 24 26-15 40 13-26 16z" fill="#e8f1ff" />
        <path d="m9 24 40 14v22L10 45z" fill="#d9e8ff" />
        <path d="m49 38 26-16-1 22-25 16z" fill="#bed6f5" />
        <path d="m15 23.5 20.5-11.3 33.5 10-20.5 12.3z" fill="#fff" />
        <path d="m15 23.5 20.5-11.3 33.5 10-9 5.4L35.5 20l-12 6.5z" fill="#ccdff6" />
        <path d="M35.5 12.2V20" />
        <ellipse cx="42" cy="26" rx="4.2" ry="1.8" fill="#8babd5" />
        <path stroke="#6283ac" strokeWidth="1.2" d="m10 17 22-13m-23 11 2 4M31 2l2 4m7-2 35 11m-34-13-1.5 4M76 13l-1.5 4M81 23v21M79 23h4m-4 21h4" />
    </svg>;
}

function rowLabel(row: Variant, options: string[], fallback: string) {
    const generated = buildVariantValueFromDimensions("Size", row.shipping_length_cm, row.shipping_width_cm, row.shipping_height_cm);
    // Older sizes may have a meaningful customer-facing label unrelated to the parcel.
    const values = row.attributes
        ? options.map(option => ({ option, value: row.attributes[option]?.trim() }))
        : [{ option: row.option, value: row.value?.trim() }];
    return values.filter(({ option, value }) => value && !(option?.toLowerCase() === "size" && generated &&
        formatVariantDimensionValue({ ...row, value }, "mm") === generated))
        .map(({ value }) => value).join(" · ") || fallback;
}

function measurements(row: Variant, unit: DimensionUnit) {
    const values = dimensions.map(key => fromCentimetres(row[key], unit));
    const size = values.every(value => value !== null) ? values.join(" × ") + " " + unit : "";
    const weight = row.shipping_weight_kg ? row.shipping_weight_kg + " kg" : "";
    return [size, weight].filter(Boolean).join(" · ") || "Size & weight";
}

function VariantRow({ editor, variant, index, saveDraft, discardDraft, cloneRow }: {
    editor: Props;
    variant: Variant;
    index: number | null;
    saveDraft?: () => void;
    discardDraft?: () => void;
    cloneRow?: () => void;
}) {
    const { product, entries, onField, onRemove, options, columns, combinationCount = 1 } = editor;
    const [expanded, setExpanded] = useState(true);
    const [confirm, setConfirm] = useState(false);
    const panelId = useId();
    const cancelRef = useRef<HTMLButtonElement>(null);
    const deleteRef = useRef<HTMLButtonElement>(null);
    const adding = index === null;
    const single = !adding && Boolean(product.item_id && !product.variants?.length);
    const hasSize = variant.attributes
        ? options.some(option => option.toLowerCase() === "size")
        : variant.option?.toLowerCase() === "size";
    const multiple = adding && combinationCount > 1;
    const showStock = (product.track_stock ?? true) && !multiple;
    const sku = variant.sku || (variant.item_id && product.channel_items?.find(item => item.item_id === variant.item_id)?.sku)
        || (single && product.product_code);
    const name = adding ? "new size" : sku || (!variant.client_key && variant.value) || `Row ${index + 1}`;
    const label = adding ? "New size" : rowLabel(variant, options, entries.length > 1 ? `Size ${index + 1}` : "Product size");
    const unit = single ? editor.unit : variant.dimension_unit ?? editor.unit;
    const summary = measurements(variant, unit);
    const custom = columns.filter(column => column.key.startsWith("custom:"));
    const update = (field: string, value: unknown) => {
        setConfirm(false);
        onField(index, field, value);
    };

    useEffect(() => {
        if (confirm) cancelRef.current?.focus();
    }, [confirm]);

    return <section className="variant-card" aria-label={label} data-variant-index={adding ? "draft" : index}>
        <div className="variant-card-title">
            <SizeIcon />
            <h4>{label}</h4>
            {!adding && <span className="variant-sku">{sku ? <>SKU <code>{sku}</code></> : editor.publishToAssign ? "SKU assigned on publish" : "SKU assigned on save"}</span>}
            {!single && !adding && hasSize && <button type="button" className="variant-copy" aria-label="Clone" onClick={cloneRow}>
                <Copy aria-hidden size={15} /><span>Duplicate</span>
            </button>}
            <button type="button" className="variant-size" aria-expanded={expanded} aria-controls={panelId}
                onClick={() => { setConfirm(false); setExpanded(!expanded); }}>
                {summary !== "Size & weight" && <span className="sr-only">Size &amp; weight </span>}
                {summary}<ChevronDown className={expanded ? "rotate-180" : ""} size={17} aria-hidden />
            </button>
        </div>
        <div id={panelId} hidden={!expanded}
            onInvalidCapture={event => {
                if (!expanded) {
                    setExpanded(true);
                    const input = event.target as HTMLInputElement;
                    requestAnimationFrame(() => input.focus());
                }
            }}
            onKeyDown={event => {
                if (adding && event.key === "Enter" && event.target instanceof HTMLInputElement) {
                    event.preventDefault();
                    saveDraft();
                }
            }}>
            <div className="variant-scroll">
                <div role="group" aria-label={"Shipping for " + name} className="variant-fields" data-stock={showStock ? "yes" : "no"}>
                    {dimensions.map(field => <label key={field}>
                        {DIMENSION_FIELD_LABELS[field]}
                        <DimensionInput valueCm={variant[field]} fallbackCm={product[field]} unit={unit}
                            label={DIMENSION_FIELD_LABELS[field]}
                            onChangeCm={value => update(field, adding ? String(value ?? "") : value)} />
                    </label>)}
                    <label>Unit
                        <select aria-label="Measurement unit" value={unit} onChange={event => {
                            const next = getDimensionUnit(event.target.value);
                            if (single) editor.onUnit(next);
                            else update("dimension_unit", next);
                        }}>
                            {DIMENSION_UNITS.map(value => <option key={value} value={value}>{value}</option>)}
                        </select>
                    </label>
                    <label>Weight <span className="font-normal text-slate-600">(kg)</span>
                        <input type="number" min={0.01} step="0.001" aria-label="Weight (kg)"
                            value={variant.shipping_weight_kg ?? ""} placeholder={String(product.shipping_weight_kg ?? "")}
                            onChange={event => update("shipping_weight_kg", adding ? event.target.value : normalizeShippingNumber(event.target.value))} />
                    </label>
                    <label>Price
                        <span className="variant-price">
                            <span aria-hidden>£</span>
                            <input type="text" inputMode="decimal" aria-label={`Website price in pounds for ${name}`}
                                value={stripCurrencyForAdmin(variant.price)} disabled={Boolean(product.price_on_request)} required={single && !product.price_on_request}
                                onChange={event => update("price", event.target.value)} placeholder={stripCurrencyForAdmin(product.price) || "0.00"} />
                        </span>
                    </label>
                    {showStock && <label>Stock
                        <input id={adding ? undefined : `variant-stock-${index}`} type="number" min={0} step={1}
                            aria-label={`Physical stock for ${name}`} value={variant.stock ?? ""}
                            onChange={event => update("stock", adding ? event.target.value : normalizeVariantStock(event.target.value))}
                            placeholder={adding ? "0" : undefined} />
                    </label>}
                    <label className="variant-parcel">Ship separately
                        <span><input type="checkbox" aria-label={`Own parcel for ${name}`}
                            checked={Boolean(variant.ships_separately)} onChange={event => update("ships_separately", event.target.checked)} /></span>
                    </label>
                    {!single && <button type="button" ref={deleteRef} className="variant-trash"
                        aria-label={adding ? "Discard new size" : "Delete " + name}
                        onClick={adding ? discardDraft : () => setConfirm(true)}>
                        <Trash2 aria-hidden size={17} /><span>{adding ? "Discard" : "Delete"}</span>
                    </button>}
                </div>
            </div>
            {custom.length > 0 && <div className="variant-custom">
                {custom.map(column => {
                    const key = column.key.slice("custom:".length);
                    return <label key={column.key}>{column.label}
                        <input type="text" aria-label={column.label + " for " + name} value={variant.custom_fields?.[key] ?? ""}
                            onChange={event => update("custom_fields", { ...variant.custom_fields, [key]: event.target.value })} />
                    </label>;
                })}
            </div>}
            {variant.shipping_class === "freight" && <p className="mx-4 mb-3 text-xs text-amber-800">Saved freight rule applies.</p>}
            {confirm && <div role="group" aria-label="Confirm deletion" className="mx-3 mb-3 flex flex-wrap items-center gap-2 rounded-md bg-orange-50 p-3 text-sm text-amber-950">
                <p className="mr-auto min-w-0 [overflow-wrap:anywhere]">Delete <strong>{label}</strong>{sku && ` (${sku})`}?
                    {Number(variant.stock) > 0 && ` This row has ${variant.stock} ${Number(variant.stock) === 1 ? "unit" : "units"} of stock.`}</p>
                <button type="button" ref={cancelRef} className={secondary}
                    onClick={() => { setConfirm(false); deleteRef.current?.focus(); }}>Cancel</button>
                <button type="button" className="rounded-md bg-red-700 px-3 py-2 text-sm font-semibold text-white hover:bg-red-800"
                    onClick={() => { setConfirm(false); onRemove(index); }}>Delete</button>
            </div>}
            {adding && <>
                {multiple && <p className="mx-4 mb-3 text-xs text-slate-600">Creates {combinationCount} combinations. Edit each row separately after saving the size.</p>}
                <div className="flex justify-end gap-2 border-t border-slate-200 px-4 py-3">
                    <button type="button" className={secondary} onClick={discardDraft}>Cancel</button>
                    <button type="button" className={primary} onClick={saveDraft}>Save size</button>
                </div>
            </>}
        </div>
    </section>;
}

export default function VariantEditor(props: Props) {
    const { product, entries, draft, options, onTracking, onAdd, onCancelAdd, onUndo } = props;
    const [adding, setAdding] = useState(false);
    const editor = useRef<HTMLElement>(null);
    const addButton = useRef<HTMLButtonElement>(null);
    const focusIndex = useRef<string | number | null>(null);
    const groups = new Map<string, Entry[]>();
    entries.forEach(entry => {
        const group = entry.variant.size_group || "";
        if (!groups.has(group)) groups.set(group, []);
        groups.get(group).push(entry);
    });
    const combinations = options.some(name => !["size", "tab"].includes(name.toLowerCase()));
    const count = entries.length;

    useEffect(() => {
        if (focusIndex.current == null) return;
        const row = editor.current?.querySelector<HTMLElement>(`[data-variant-index="${focusIndex.current}"]`);
        focusIndex.current = null;
        const field = row?.querySelector<HTMLInputElement>("input");
        field?.focus();
        field?.select();
    }, [adding, entries]);

    function discardDraft() {
        setAdding(false);
        onCancelAdd();
        requestAnimationFrame(() => addButton.current?.focus());
    }

    function saveDraft() {
        const invalid = editor.current?.querySelector<HTMLInputElement>('[data-variant-index="draft"] :invalid');
        if (invalid) {
            invalid.reportValidity();
            return;
        }
        if (onAdd()) {
            focusIndex.current = entries.length;
            setAdding(false);
        }
    }

    return <section id="product-variants" ref={editor} aria-labelledby="variant-editor-heading" tabIndex={-1}
        className="variant-editor min-w-0 space-y-3 text-gray-800 focus:outline-none">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap items-baseline gap-2">
                <h3 id="variant-editor-heading" className="text-lg font-bold text-[#10275c]">Sizes &amp; variants</h3>
                {count > 1 && <span aria-live="polite" className="text-xs text-slate-600">{count} {combinations ? "combinations" : "sizes"}</span>}
            </div>
            <div className="flex flex-wrap items-center gap-4">
                {onUndo && <button type="button" className="flex items-center gap-1 text-sm text-[#10275c]" onClick={onUndo}>
                    <Undo2 size={16} aria-hidden /> Undo
                </button>}
                {!product.price_on_request && <label className="flex cursor-pointer items-center gap-2 text-sm font-medium">
                    <input type="checkbox" id="track-product-stock" checked={product.track_stock ?? true} className="h-4 w-4 rounded accent-[#10275c]"
                        onChange={event => onTracking(event.target.checked)} /> Track Stock
                </label>}
                <button ref={addButton} type="button" className={primary} disabled={adding} aria-expanded={adding}
                    onClick={() => { focusIndex.current = "draft"; setAdding(true); }}>
                    <Plus size={17} aria-hidden /> Add size
                </button>
            </div>
        </div>
        {adding && <VariantRow key="draft" editor={props} variant={draft} index={null} saveDraft={saveDraft} discardDraft={discardDraft} />}
        {Array.from(groups, ([group, items], groupIndex) => {
            const rows = items.map(({ index, variant }) => <VariantRow key={variant.item_id || variant.client_key || index}
                editor={props} variant={variant} index={index}
                cloneRow={() => { focusIndex.current = index + 1; props.onClone(index); }} />);
            if (!combinations || groups.size === 1) return <div key={group} className="min-w-0 space-y-3">{rows}</div>;
            return <details key={group} open className="group min-w-0 space-y-3"
                onInvalidCapture={event => { event.currentTarget.open = true; }}>
                <summary className="flex cursor-pointer list-none items-center gap-2 py-2 text-sm text-[#10275c] [&::-webkit-details-marker]:hidden">
                    <strong>Size {groupIndex + 1}</strong>
                    <span className="text-xs text-slate-600">{items.length} {items.length === 1 ? "combination" : "combinations"}</span>
                    <ChevronDown aria-hidden size={17} className="ml-auto group-open:rotate-180" />
                </summary>
                {rows}
            </details>;
        })}
    </section>;
}
