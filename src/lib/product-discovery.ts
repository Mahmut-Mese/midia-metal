import { parseMoneyValue, resolveSelectedVariantUnitPrice } from "./pricing";
import { getAvailableStock } from "./stock";
import { getProductVariantMode, getVariantOptionNames, getVariantOptionValues, isCompleteVariantSelection, type VariantRecord } from "./variants";

interface PurchaseData {
  price?: string | number | null;
  price_on_request?: boolean;
  track_stock?: boolean | null;
  stock_quantity?: unknown;
  variant_mode?: unknown;
  variant_options?: unknown;
  quantity_price_tiers?: import("@/types/product").QuantityPriceTier[] | null;
  variants?: VariantRecord[] | null;
}

export function initialProductSelection(product?: PurchaseData | null, query = ""): Record<string, VariantRecord> {
  const rows = product?.variants;
  if (!rows?.length) return {};
  const names = getVariantOptionNames(product);
  const requested = new URLSearchParams(query);
  const selection: Record<string, VariantRecord> = {};
  if (getProductVariantMode(product) === "combination") {
    for (const option of names) {
      const values = getVariantOptionValues(product, option, selection);
      const value = requested.get("option." + option);
      if (value && values.includes(value)) selection[option] = { option, value };
      else if (values.length === 1) selection[option] = { option, value: values[0] };
    }
    return selection;
  }

  const priced = rows.filter(row => parseMoneyValue(row.price) !== null);
  const cheapest = priced.reduce<VariantRecord | undefined>((best, row) =>
    !best || parseMoneyValue(row.price)! < parseMoneyValue(best.price)! ? row : best, undefined);
  for (const option of names) {
    const options = rows.filter(row => row.option === option);
    const chosen = options.find(row => row.value === requested.get("option." + option))
      ?? (cheapest?.option === option ? cheapest : options[0]);
    if (chosen) selection[option] = chosen;
  }
  return selection;
}

export function selectedProductUrl(base: string, selection: Record<string, VariantRecord>): string {
  const url = new URL(base);
  for (const [option, row] of Object.entries(selection)) {
    if (row.value) url.searchParams.set("option." + option, String(row.value));
  }
  return url.href;
}

export function selectedOffer(product: PurchaseData, selection: Record<string, VariantRecord>) {
  if (product.price_on_request || !isCompleteVariantSelection(product, selection)) return { price: null };
  const price = resolveSelectedVariantUnitPrice(product.price, selection, product, 1);
  const quantity = getAvailableStock({ ...product, selected_variants: selection });
  return {
    price: price !== null && price >= 0 ? price : null,
    availability: quantity === null ? undefined : quantity > 0 ? "https://schema.org/InStock" : "https://schema.org/OutOfStock",
  };
}
