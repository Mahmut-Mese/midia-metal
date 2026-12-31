import { describe, expect, it } from "vitest";
import { categoryBuyingGuide } from "./category-buying-guide";
import { initialProductSelection, selectedOffer } from "./product-discovery";

const page = new URL("https://example.test/shop/category/test");
const sheets = "stainless-steel-sheet-430-grade";
const filters = "baffle-filters";
const size = (value: string, price: number) => ({ option: "Size", value, price });
const sheet = (depth: number) => ({
  id: 1, slug: "brushed-" + depth, name: `Grade 430 brushed stainless steel sheet, 2500 × 1250 × ${depth} mm`,
  specifications: {
    Grade: "430 stainless steel", Finish: "Brushed",
    "Sheet dimensions": "2500 × 1250 mm", "Nominal thickness": `${depth} mm`,
  },
  variants: [size(`Size : H 1250 x W 2500 x D ${depth}mm`, 62.5)],
});
const filter = {
  id: 2, slug: "filter", name: "Baffle filter",
  specifications: { Type: "Stainless steel baffle grease filter", "Frame depth": "47 mm" },
  variants: [
    size('Size : H 495 x W 395 x D 47mm (20" x 16" x 2")', 25),
    size('Size : H 395 x W 395 x D 47mm (16" x 16" x 2")', 18),
  ],
};

describe("category buying guides", () => {
  it("compares only matching published sheet specifications, using the current price of a whole sheet", () => {
    const thin = sheet(0.8);
    thin.variants.push(...thin.variants);
    const thick = { ...sheet(0.9), quantity_price_tiers: [{ min_quantity: 1, max_quantity: null, price: 75 }] };
    const guide = categoryBuyingGuide(sheets, [thick, thin, { ...sheet(2), specifications: null }], page);
    expect(guide?.kind).toBe("sheet");
    if (guide?.kind !== "sheet") return;
    expect(guide.rows.map(row => [row.depth, row.price / guide.area])).toEqual([[0.8, 20], [0.9, 24]]);
  });

  it("retains the exact option link and matching price even when the visible size omits inches", () => {
    const guide = categoryBuyingGuide(filters, [filter], page);
    expect(guide?.rows).toHaveLength(2);
    const row = guide!.rows[1]!;
    expect(row).toMatchObject({ height: 495, width: 395, depth: 47 });
    const url = new URL(row.href, page);
    expect(url.pathname).toBe("/shop/filter");
    const selection = initialProductSelection(filter, url.search);
    expect(selection.Size).toEqual(filter.variants[0]);
    expect(selectedOffer(filter, selection).price).toBe(row.price);
  });

  it("hides incomplete, unrelated or ambiguous comparisons", () => {
    expect(categoryBuyingGuide(filters, [], page)).toBeNull();
    expect(categoryBuyingGuide("other", [filter], page)).toBeNull();
    expect(categoryBuyingGuide(filters, [{ ...filter, price_on_request: true }], page)).toBeNull();
    expect(categoryBuyingGuide(filters, [{ ...filter, variant_mode: "combination" }], page)).toBeNull();
    expect(categoryBuyingGuide(filters, [{ ...filter, variants: [filter.variants[0]!, size("Standard", 12)] }], page)).toBeNull();
    expect(categoryBuyingGuide(sheets, [sheet(0.8), { ...sheet(0.9), specifications: sheet(1).specifications }], page)).toBeNull();
  });
});
