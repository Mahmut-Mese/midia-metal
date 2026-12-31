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
      else if (value === null && values.length === 1) selection[option] = { option, value: values[0] };
    }
    return selection;
  }

  const priced = rows.filter(row => parseMoneyValue(row.price) !== null);
  const cheapest = priced.reduce<VariantRecord | undefined>((best, row) =>
    !best || parseMoneyValue(row.price)! < parseMoneyValue(best.price)! ? row : best, undefined);
  for (const option of names) {
    const options = rows.filter(row => row.option === option);
    const key = "option." + option;
    const chosen = requested.has(key)
      ? options.find(row => row.value === requested.get(key))
      : cheapest?.option === option ? cheapest : options[0];
    if (chosen) selection[option] = chosen;
  }
  return selection;
}

export function selectedProductUrl(base: string, selection: Record<string, VariantRecord>): string {
  const url = new URL(base);
  // Remove deselected options while keeping unrelated query parameters and anchors.
  for (const key of Array.from(url.searchParams.keys())) {
    if (key.startsWith("option.")) url.searchParams.delete(key);
  }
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

/** Shared by the SSR page and the active offer after a customer changes size. */
export function productOfferDetails(product: PurchaseData, selection: Record<string, VariantRecord>, url: string) {
  const offer = selectedOffer(product, selection);
  const quantityPrices = offer.price === null || !Array.isArray(product.quantity_price_tiers) ? [] : product.quantity_price_tiers
    .map(tier => ({
      minQuantity: Number(tier.min_quantity),
      maxQuantity: tier.max_quantity == null ? null : Number(tier.max_quantity),
      price: resolveSelectedVariantUnitPrice(product.price, selection, product, Number(tier.min_quantity)),
    }))
    .filter((tier): tier is typeof tier & { price: number } => tier.price !== null);
  return { ...offer, quantityPrices, offerUrl: selectedProductUrl(url, selection) };
}

// Only publish a supplier-provided GTIN, preserving significant leading zeroes.
function validGtin(code: string) {
  if (!/^(?:\d{8}|\d{12,14})$/.test(code) || /^0+$/.test(code)) return false;
  return [...code].reverse().reduce((sum, digit, index) =>
    sum + Number(digit) * (index % 2 ? 3 : 1), 0) % 10 === 0;
}

// A store record ID, compatible motor or accessory is not the item's part number.
export function productIdentifiers(facts: Record<string, unknown> | null | undefined, name = "") {
  const code = (key: string) => {
    const value = facts?.[key];
    return typeof value === "string" ? value.trim() || undefined : undefined;
  };
  const title = name.trim();
  const woods = title.match(/^Fl[äa]kt Woods\s+([A-Z]{2}\d{6}F?)\b/i);
  const part = code("Woods part") || code("Part reference") || code("Fan reference");
  const matchedPart = part && woods && part.toUpperCase() === woods[1].toUpperCase() ? part : undefined;
  const namedBrand = matchedPart ? "Fläkt Woods" :
    /^Helios GigaBox GB[DW] \d{3}\/\d(?:\/\d)?\s+[–-]\s+(?:Three|Single)-Phase Centrifugal Extractor Fan$/i.test(title) ? "Helios" : undefined;
  const brand = code("Brand") || code("Manufacturer") || namedBrand;
  const gtin = code("GTIN") || code("EAN") || code("UPC");
  return {
    sku: code("Merchant SKU"),
    brand,
    mpn: code("MPN") || (brand === "Fläkt Woods" ? matchedPart : undefined),
    ...(gtin && validGtin(gtin) ? { gtin } : {}),
  };
}
