import { selectedOffer, selectedProductUrl } from "./product-discovery";
import { getProductVariantMode, getVariantOptionNames, selectedOptionLabel } from "./variants";
import type { Product } from "@/types/product";

type Listing = Pick<Product, "id" | "name" | "slug"> & Partial<Pick<Product, "active" | "specifications">>
  & Parameters<typeof selectedOffer>[0];

// Read the published size label in mm. Keep the original option key, including
// any historic imperial suffix, so product selection and basket keys agree.
function sizes(product: Listing, base: URL) {
  if (!product.slug || product.active === false || !Array.isArray(product.variants)
    || getProductVariantMode(product) !== "legacy" || getVariantOptionNames(product).join() !== "Size") return [];

  const seen = new Set<string>();
  return product.variants.flatMap(row => {
    if (row?.option !== "Size" || !row.value || seen.has(row.value)) return [];
    seen.add(row.value);
    const match = /^H (\d+) x W (\d+) x D (\d+(?:\.\d+)?)\s*mm(?: \([\d." x]+\))?$/i.exec(selectedOptionLabel("Size", row));
    if (!match) return [];
    const [height, width, depth] = match.slice(1).map(Number);
    const selection = { Size: row };
    const { price } = selectedOffer(product, selection);
    if (!height || !width || !depth || !price || price <= 0) return [];
    const path = new URL('/shop/' + encodeURIComponent(product.slug), base);
    const url = new URL(selectedProductUrl(path.href, selection));
    return [{ height, width, depth, price, id: product.id, href: url.pathname + url.search }];
  });
}

export function categoryBuyingGuide(slug: string, products: Listing[], base: URL) {
  if (slug === "stainless-steel-sheet-430-grade") {
    const rows = products.flatMap(product => {
      const spec = product.specifications;
      if (spec?.Grade !== "430 stainless steel" || spec.Finish !== "Brushed" || spec["Specification review"]) return [];
      return sizes(product, base).filter(({ width, height, depth }) =>
        spec["Sheet dimensions"] === `${width} × ${height} mm` && spec["Nominal thickness"] === `${depth} mm`
        && product.name?.includes(`${width} × ${height} × ${depth} mm`));
    }).sort((a, b) => a.depth - b.depth);

    const first = rows[0];
    if (!first || rows.length < 2 || new Set(rows.map(row => row.depth)).size !== rows.length
      || !rows.every(row => row.width === first.width && row.height === first.height)) return null;
    const area = first.height * first.width / 1_000_000;
    return { kind: "sheet" as const, rows, area, width: first.width, height: first.height };
  }

  if (slug === "baffle-filters") {
    const filters = products.filter(product => product.specifications?.Type === "Stainless steel baffle grease filter");
    const product = filters[0];
    if (!product || filters.length !== 1) return null;
    const rows = sizes(product, base)
      .filter(row => product.specifications?.["Frame depth"] === `${row.depth} mm`)
      .sort((a, b) => a.height - b.height || a.width - b.width);
    if (rows.length < 2) return null;
    return { kind: "filter" as const, rows };
  }

  return null;
}
