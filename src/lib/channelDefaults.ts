import type { Destination } from "./adminChannels";
import { marketplaces, type Edit, type PreparedItem } from "./channelPreparation";
import { productIdentifiers } from "./product-discovery";
import type { VariantTableColumns } from "@/types/product";

export type SizeFacts = {
    item_id?: string; client_key?: string; option?: string; value?: string;
    attributes?: Record<string, string>; custom_fields?: Record<string, string>;
};
export type ProductFacts = {
    name?: string; specifications?: Record<string, string>; variant_table_columns?: VariantTableColumns;
    variants?: SizeFacts[]; channel_items?: PreparedItem[];
};

type Fact = { value: string; source: string };
export type Suggestions = Partial<Record<keyof Edit, Fact>>;
const normalise = (key: string) => key.toLowerCase().replace(/£/g, "gbp").replace(/%/g, "percent")
    .replace(/[^a-z0-9$€]/g, "");

const barcodeKeys = ["gtin", "gtin8", "gtin12", "gtin13", "gtin14", "gtinbarcodenumber",
    "ean", "ean8", "ean13", "upc", "upca", "barcode", "barcodenumber"];
const partKeys = ["mpn", "manufacturerpartnumber", "manufacturerpartnumbermpn", "partnumber"];
const identifiers = new Set([...barcodeKeys, ...partKeys, "gtinexemption", "gtinexemptionreference", "sku", "asin"]);

function sizeColumns(product: ProductFacts, row: SizeFacts) {
    const table = product.variant_table_columns;
    return row?.attributes ? table?.combination : row?.option?.toLowerCase() === "size" ? table?.size : table?.general;
}

export function cloneCustomFields(product: ProductFacts, row: SizeFacts) {
    const columns = sizeColumns(product, row);
    return Object.fromEntries(Object.entries(row.custom_fields ?? {}).filter(([key]) => {
        const column = columns?.find(column => column.key === "custom:" + key);
        return !identifiers.has(normalise(column?.label ?? key));
    }));
}

// Custom columns keep their original key when an admin renames the label.
function sizeFacts(product: ProductFacts, row: SizeFacts | undefined) {
    const columns = sizeColumns(product, row);
    const facts = Object.entries(row?.attributes ?? {});
    if (row?.option && row.value) facts.push([row.option, row.value]);
    for (const [key, value] of Object.entries(row?.custom_fields ?? {})) {
        const column = columns?.find(column => column.key === "custom:" + key);
        facts.push([column?.label ?? key, value]);
    }
    return facts;
}

// Limit copying to fields with the same meaning. A website category, selling
// price, merchant SKU or stock count cannot identify a seller category, cost,
// part number or allocation.
export function channelDefaults(product: ProductFacts, item: PreparedItem, selected: Destination[], edits: Edit) {
    const suggestions: Suggestions = {};
    const inherited: Edit = {};
    if (!selected.length || !item.preparation) return { suggestions, edit: edits };
    const variant = product.variants?.find(row => (row.item_id || row.client_key) === item.item_id);
    const multiple = (product.channel_items?.length ?? 0) > 1 || (product.variants?.length ?? 0) > 1;
    const size = sizeFacts(product, variant);
    const specs = Object.entries(product.specifications ?? {});
    function read(keys: string[]): Fact | undefined {
        for (const facts of [size, specs]) {
            const matches = facts.filter(([label]) => keys.includes(normalise(label)))
                .map(([, value]) => String(value ?? "").trim()).filter(Boolean);
            if (matches.length) {
                const value = matches[0];
                if (new Set(matches).size > 1 || /^(?:n\/?a|unknown|none|does not apply|tbc|[-–—])$|^https?:\/\//i.test(value)) return undefined;
                return { value, source: facts === size ? "size" : "specifications" };
            }
        }
        return undefined;
    }
    const saved = item.preparation;
    const approved = item.has_approved_listing || item.approved?.length;
    function add(key: keyof Edit, fact?: Fact, max = 128) {
        if (!fact || fact.value.length > max) return;
        suggestions[key] = fact;
        // Shared identifiers can be offered for confirmation, never copied to every size.
        const confirm = (variant?.client_key || (multiple && fact.source !== "size")) &&
            (key === "gtin" || key === "gtin_exemption" || key === "mpn");
        if (!approved && !confirm && saved[key] == null) inherited[key] = fact.value;
    }
    const manufacturer = read(["manufacturer", "manufacturername"]);
    const brand = read(["brand", "brandname"]);
    const barcode = read(barcodeKeys);
    const mpn = read(partKeys);
    const ids = productIdentifiers({
        ...(!multiple ? product.specifications : {}), Manufacturer: manufacturer?.value, Brand: brand?.value,
        GTIN: barcode?.value.replace(/[ -]/g, ""), EAN: undefined, UPC: undefined, MPN: mpn?.value,
    }, multiple ? "" : product.name);
    add("manufacturer", manufacturer);
    add("brand", brand ?? (ids.brand ? { value: ids.brand, source: manufacturer ? "manufacturer" : "catalogue" } : undefined));
    add("mpn", mpn ?? (ids.mpn ? { value: ids.mpn, source: "catalogue" } : undefined));
    if (barcode && ids.gtin && !saved.gtin_exemption && !edits.gtin_exemption) {
        add("gtin", { ...barcode, value: ids.gtin });
    }
    if (!(edits.gtin ?? saved.gtin ?? inherited.gtin)) {
        add("gtin_exemption", read(["gtinexemption", "gtinexemptionreference"]), 255);
    }

    const markets = marketplaces.filter(market => selected.includes(`${market}-uk`));
    for (const market of markets) {
        const category = read([market + "category", market + "categoryid", market + "ukcategory", market + "ukcategoryid"]);
        if (category && (market !== "ebay" || /^\d+$/.test(category.value))) add(`${market}_category`, category, 255);
    }
    return { suggestions, edit: { ...inherited, ...edits } };
}
