type Combination = {
    attributes?: Record<string, string>;
    price?: string;
    stock?: string | number | null;
};
export type Axes = [string, string];
export type Matrix = {
    axes: Axes;
    rows: string[];
    columns: string[];
    indices: Map<string, number>;
};

// Use the complete pair as the key. A price, a size or a position alone isn't unique.
export const pairKey = (row: string, column: string) => JSON.stringify([row, column]);

export function combinationMatrix(options: string[], variants: Combination[]): Matrix | null {
    const names = options.length || variants.length ? options : ["Colour", "Size"];
    if (names.length !== 2 || names.some(name => name.toLowerCase() === "tab")) return null;
    const [a, b] = names;
    const rows = new Set<string>();
    const columns = new Set<string>();
    const indices = new Map<string, number>();
    for (const [index, variant] of variants.entries()) {
        const row = variant.attributes?.[a]?.trim();
        const column = variant.attributes?.[b]?.trim();
        // Incomplete and duplicate rows must remain individually editable in the list.
        if (!row || !column || indices.has(pairKey(row, column))) return null;
        rows.add(row);
        columns.add(column);
        indices.set(pairKey(row, column), index);
    }
    // A sparse catalogue can have thousands of empty intersections. Keep the row editor for these.
    if (rows.size * columns.size > 1000) return null;
    return { axes: [a, b], rows: [...rows], columns: [...columns], indices };
}

function additions(text: string, current: string[]) {
    const known = new Set(current.map(value => value.toLowerCase()));
    return text.split(/[,\n]/).map(value => value.trim()).filter(value => {
        if (!value || known.has(value.toLowerCase())) return false;
        known.add(value.toLowerCase());
        return true;
    });
}

export function extendMatrix(matrix: Matrix, rowInput: string, columnInput: string) {
    const rows = additions(rowInput, matrix.rows);
    const columns = additions(columnInput, matrix.columns);
    const count = rows.length * (matrix.columns.length + columns.length) + matrix.rows.length * columns.length;
    // Only cross newly entered values. Leave deliberate gaps in the existing range alone.
    const pairs = (): [string, string][] => [
        ...matrix.rows.flatMap(row => columns.map(column => [row, column] as [string, string])),
        ...rows.flatMap(row => [...matrix.columns, ...columns].map(column => [row, column] as [string, string])),
    ];
    return { count, pairs };
}

export function validCombinationPrice(value?: string) {
    const raw = String(value ?? "").trim();
    const amount = Number(raw.replace(/[£,\s]/g, ""));
    return /^£?\s*(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/.test(raw) && Number.isFinite(amount) && amount > 0;
}

export function combinationError(options: string[], variants: Combination[], enquiry: boolean, tracked: boolean) {
    if (!variants.length) return enquiry ? "" : "Add at least one sellable combination before saving.";
    if (!options.length) return "Choose the attributes for your combinations before saving.";
    const keys = new Map<string, number>();
    for (const [i, row] of variants.entries()) {
        const values = options.map(option => row.attributes?.[option]?.trim() ?? "");
        const missing = values.indexOf("");
        if (missing >= 0) return "Enter " + options[missing] + " for row " + (i + 1) + " or remove the incomplete row.";
        const label = values.join(" / ");
        const key = JSON.stringify(values);
        if (keys.has(key)) return label + " appears in rows " + keys.get(key) + " and " + (i + 1) + ". Keep one row per combination.";
        keys.set(key, i + 1);
        if (!enquiry && !validCombinationPrice(row.price)) {
            return "Enter a price above £0 with up to two decimal places for " + label + ".";
        }
        if (!enquiry && tracked && (row.stock == null || row.stock === "" || !Number.isInteger(Number(row.stock)) || Number(row.stock) < 0)) {
            return "Enter a stock count for " + label + ". Use 0 if sold out.";
        }
    }
    return "";
}
