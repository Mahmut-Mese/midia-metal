import { buildVariantValueFromDimensions } from "./adminProductUtils";
import { cloneCustomFields, type ProductFacts, type SizeFacts } from "./channelDefaults";
import type { Stock } from "./channelPreparation";
import type { DimensionUnit } from "./dimensions";

type Measure = number | string | null;
export type VariantRow = SizeFacts & Stock & {
    sku?: string;
    price?: string;
    size_group?: string;
    dimension_unit?: DimensionUnit;
    shipping_length_cm?: Measure;
    shipping_width_cm?: Measure;
    shipping_height_cm?: Measure;
    shipping_weight_kg?: Measure;
    shipping_class?: string;
    ships_separately?: boolean;
};
export type Attribute = { name: string; values: string[] };
export type AttributeEdit = {
    previous?: string;
    name: string;
    values: { original?: string; value: string }[];
    remove?: boolean;
};
export type VariantRange = {
    rows: VariantRow[];
    options: string[];
    pending: string[];
};
type Context = ProductFacts & { track_stock?: boolean };
const isSize = (key: string) => key.toLowerCase() === "size";
const unique = (values: string[]) => [...new Set(values.filter(Boolean))];
const maxNewRows = 1000;

export function sizeValue(row: VariantRow) {
    return buildVariantValueFromDimensions("Size", row.shipping_length_cm, row.shipping_width_cm, row.shipping_height_cm);
}

export function attributesFor({ rows, options, pending }: VariantRange): Attribute[] {
    return unique([...options, ...pending]).filter(key => !isSize(key)).map(name => ({
        name, values: unique(rows.map(row => row.attributes?.[name] ?? "")),
    }));
}

// Only copy physical and pricing defaults. Stock, identifiers and marketplace
// approvals belong to one sellable item, even when the dimensions match.
export function freshRow(product: Context, source: VariantRow): VariantRow {
    const { shipping_length_cm, shipping_width_cm, shipping_height_cm, shipping_weight_kg, shipping_class,
        ships_separately, dimension_unit, price, size_group, option, value } = source;
    return {
        shipping_length_cm, shipping_width_cm, shipping_height_cm, shipping_weight_kg, shipping_class,
        ships_separately, dimension_unit, price, size_group, option, value,
        stock: product.track_stock ? 0 : null, safety_stock: 0,
        custom_fields: cloneCustomFields(product, source),
        ...(source.attributes && { attributes: { ...source.attributes } }),
    };
}

export function nextGroup(rows: VariantRow[]) {
    const used = new Set(rows.map(row => row.size_group));
    let n = 1;
    return () => {
        while (used.has("size-" + n)) n++;
        return "size-" + n++;
    };
}

// A stable group survives an individual combination changing its dimensions.
// For older records only, infer the group once from the original Size option.
export function groupSizes(range: VariantRange) {
    const size = range.options.find(isSize) ?? "Size";
    const groups = new Map<string, string>();
    const allocate = nextGroup(range.rows);
    return range.rows.map(row => {
        if (!range.options.length && row.option && !isSize(row.option))
            throw new Error("This product has separate option lists. Review those options before adding combinations.");
        const label = range.options.length ? row.attributes?.[size] ?? "" : row.value || sizeValue(row);
        if (!range.options.length && !label) throw new Error("Enter the length, width and height for each size first.");
        if (!groups.has(label)) groups.set(label, allocate());
        const result = { ...row, size_group: row.size_group || groups.get(label)!,
            attributes: range.options.length ? { ...row.attributes } : { [size]: label } };
        delete result.option;
        delete result.value;
        return result;
    });
}

export function addSize(range: VariantRange, row: VariantRow): VariantRange {
    const value = sizeValue(row);
    if (!value) throw new Error("Enter the length, width and height for this size.");
    if (!range.options.length) {
        if (range.rows.some(other => other.value === value)) throw new Error("This size already exists.");
        return { ...range, rows: [...range.rows, { ...row, option: "Size", value }] };
    }
    const size = range.options.find(isSize) ?? "Size";
    const rows = groupSizes(range);
    for (const existing of rows) {
        existing.attributes[size] ||= sizeValue(existing);
        if (!existing.attributes[size]) throw new Error("Enter the dimensions of the existing variants first.");
        if (existing.attributes[size] === value) throw new Error("This size already exists.");
    }
    const options = range.options.some(isSize) ? range.options : [size, ...range.options];
    let pairs: Record<string, string>[] = [{ [size]: value }];
    for (const attribute of attributesFor(range)) {
        if (!attribute.values.length) continue;
        if (pairs.length * attribute.values.length > maxNewRows) throw new Error("Add fewer than 1,001 combinations at a time.");
        pairs = pairs.flatMap(pair => attribute.values.map(v => ({ ...pair, [attribute.name]: v })));
    }
    const size_group = nextGroup(rows)();
    const additions = pairs.map(attributes => ({ ...row, attributes, size_group, stock: pairs.length > 1 && row.stock != null ? 0 : row.stock }));
    return { ...range, options, rows: [...rows, ...additions] };
}

export function changeAttribute(range: VariantRange, edit: AttributeEdit, product: Context): VariantRange {
    const { previous, remove } = edit;
    const name = edit.name.trim();
    const values = remove ? [] : edit.values.map(v => ({ ...v, value: v.value.trim() }));
    if (!remove) {
        if (!name || name.length > 255 || /^(size|__proto__|constructor|prototype|\d+)$/i.test(name))
            throw new Error("Enter a unique attribute name. Size is generated from the dimensions.");
        if ([...range.options, ...range.pending].some(key => key !== previous && key.toLowerCase() === name.toLowerCase()))
            throw new Error("That attribute name is already in use.");
        if (values.some(v => !v.value) || new Set(values.map(v => v.value.toLowerCase())).size !== values.length)
            throw new Error("Enter a different value for each option.");
    }
    const active = previous && range.options.includes(previous);
    const pending = range.pending.filter(key => key !== previous);
    if (!remove && !values.length) pending.push(name);
    if (!active && !values.length) return { ...range, pending };
    if (!range.rows.length) throw new Error("Save a size before adding options.");
    const keys = range.options.length ? range.options : ["Size"];
    const others = keys.filter(key => key !== previous);
    const options = !values.length ? others : active ? keys.map(key => key === previous ? name : key) : [...keys, name];
    const sets = new Map<string, VariantRow[]>();
    for (const row of groupSizes(range)) {
        const key = JSON.stringify([row.size_group, ...others.filter(k => !isSize(k)).map(k => row.attributes[k])]);
        if (!sets.has(key)) sets.set(key, []);
        sets.get(key)!.push(row);
    }
    const additions = values.filter(v => v.original === undefined);
    if (sets.size * additions.length > maxNewRows) throw new Error("Add fewer than 1,001 combinations at a time.");
    const renamed = new Map(values.filter(v => v.original !== undefined).map(v => [v.original, v.value]));
    const rows: VariantRow[] = [];
    for (const set of sets.values()) {
        if (!active && set.length !== 1)
            throw new Error("Give duplicate rows different dimensions before adding an attribute.");
        const source = set[0];
        const push = (row: VariantRow, value?: string) => {
            const attributes = { ...row.attributes };
            if (previous) delete attributes[previous];
            if (value) attributes[name] = value;
            if (!options.length || (options.length === 1 && isSize(options[0]))) {
                const result = { ...row, option: "Size", value: attributes[options[0]] || sizeValue(row) };
                if (!result.value) throw new Error("Enter dimensions before removing the last attribute.");
                delete result.attributes;
                delete result.size_group;
                rows.push(result);
            } else rows.push({ ...row, attributes });
        };
        if (!values.length) {
            push(set.find(row => Number(row.stock) > 0) ?? source);
            continue;
        }
        // Match options by their previous name, never by array position.
        // A rename preserves item identity and a deleted intersection stays deleted.
        for (const row of set) {
            if (!active) continue;
            const value = renamed.get(row.attributes?.[previous] ?? "");
            if (value) push(row, value);
        }
        for (const [i, addition] of additions.entries()) {
            push(!active && i === 0 ? source : freshRow(product, source), addition.value);
        }
    }
    if (!rows.length) throw new Error("Add at least one option or remove the attribute.");
    const seen = new Set<string>();
    for (const row of rows) {
        const key = JSON.stringify(row.attributes ? options.map(k => row.attributes?.[k]) : [row.value]);
        if (seen.has(key)) throw new Error("These options would create duplicate combinations. Check the size of each row.");
        seen.add(key);
    }
    return { pending, rows, options: options.length === 1 && isSize(options[0]) ? [] : options };
}
