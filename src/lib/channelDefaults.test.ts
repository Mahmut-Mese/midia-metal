import { expect, it } from "vitest";
import { channelDefaults } from "./channelDefaults";
import { preparationChanges } from "./channelPreparation";

const item = { item_id: "A", sku: "FAN-A", preparation: {} };
const product = {
    specifications: {
        Brand: "Website brand", Manufacturer: "Maker", UPC: "036000291452", MPN: "0011",
        "Amazon UK category": "Fans", "eBay category ID": "1234", "Unit cost (£)": "£40.50",
        "Packaging (£)": "0", "Shipping cost (£)": "5", "eBay UK fee (%)": "12.45%", "Amazon fee (%)": "10",
    },
};

it("copies only selected marketplace fields and preserves saved values, cleared fields and known zeroes", () => {
    const row = { ...item, preparation: { brand: "Other", unit_cost_pence: 0, ebay_category: "9999" } };
    const { edit, suggestions } = channelDefaults(product, row, ["ebay-uk"], { manufacturer: "Correction", mpn: "" });
    expect(suggestions.brand.value).toBe("Website brand");
    expect(preparationChanges([row], { A: edit })).toEqual([{
        item_id: "A", manufacturer: "Correction", mpn: null, gtin: "036000291452",
    }]);
    expect(channelDefaults(product, item, ["google-shopping"], {}).edit).toEqual({
        brand: "Website brand", manufacturer: "Maker", gtin: "036000291452", mpn: "0011",
    });
    expect(channelDefaults(product, item, [], {}).edit).toEqual({});
});

it("ignores costs and marketplace fees in the catalogue when preparing offers", () => {
    const { suggestions, edit } = channelDefaults(product, item, ["amazon-uk", "ebay-uk"], {});
    for (const field of ["unit_cost_pence", "packaging_pence", "shipping_cost_pence", "amazon_fee_bps", "ebay_fee_bps"]) {
        expect(suggestions).not.toHaveProperty(field);
        expect(edit).not.toHaveProperty(field);
    }
});

it("uses size fields by item ID, leaving shared identifiers for explicit confirmation", () => {
    const other = { ...item, item_id: "B", sku: "FAN-B" };
    const sizes = {
        ...product,
        variants: [
            { item_id: "B", custom_fields: { part_number: "007", EAN: "4006381333931" }, attributes: { Brand: "Size B" } },
            { item_id: "A" },
        ],
    };
    const first = channelDefaults(sizes, item, ["google-ads"], {});
    expect(first.edit).toEqual({ brand: "Website brand", manufacturer: "Maker" });
    expect(first.suggestions.mpn.value).toBe("0011");
    const second = channelDefaults(sizes, other, ["amazon-uk"], {});
    expect(second.edit).toMatchObject({ brand: "Size B", gtin: "4006381333931", mpn: "007", amazon_category: "Fans" });
    expect(second.suggestions.mpn.source).toBe("size");
});

it("never silently patches shared details of an approved listing or substitutes a barcode for a saved exemption", () => {
    const approved = { ...item, has_approved_listing: true };
    const result = channelDefaults(product, approved, ["google-shopping", "ebay-uk"], { shipping_cost_pence: "0" });
    expect(result.edit).toEqual({ shipping_cost_pence: "0" });
    expect(result.suggestions.gtin.value).toBe("036000291452");
    const exempt = { ...item, preparation: { gtin_exemption: "Confirmed" } };
    expect(channelDefaults(product, exempt, ["ebay-uk"], {}).edit.gtin).toBeUndefined();
});

it("rejects ambiguous identifiers, URLs, invalid check digits, unrelated codes and impossible amounts", () => {
    const specs = { "Merchant SKU": "X", Model: "D123", "Manufacturer reference": "https://example.org",
        Category: "112", "eBay UK category": "Fans", "eBay UK fee (%)": "120", "eBay fee (£)": "3", "Unit cost": "-10", "Packaging ($)": "8",
        "Shipping cost": "free", Brand: "Unknown", "Stock count": "35", "eBay UK units": "12", "GTIN": "036000291451" };
    for (const extra of [{}, { EAN: "4006381333931", UPC: "036000291452" }, { MPN: "https://example.org" }]) {
        expect(channelDefaults({ specifications: { ...specs, ...extra } }, item, ["ebay-uk"], {}).edit).toEqual({});
    }
});
