type Combination = {
    attributes?: Record<string, string>;
    price?: string;
    stock?: string | number | null;
};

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
