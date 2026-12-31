import type { Product } from "@/types/product";
import { normalizeMediaUrl } from "./media";
import { productIdentifiers, type productOfferDetails } from "./product-discovery";
import { buildProductJsonLd, buildServiceJsonLd, productSearchMetadata, stripHtml } from "./seo";

type PublicListing = Partial<Pick<Product,
  "name" | "description" | "meta_description" | "image" | "gallery" | "reviews" | "price_on_request" | "specifications"
>> & {
  category?: { slug: string } | null;
  variants?: readonly unknown[] | null;
};

// One path for the initial HTML, subsequent option selections and browser history.
export function shopListingJsonLd(
  product: PublicListing,
  offer: ReturnType<typeof productOfferDetails>,
  url: string,
  sellerName?: string,
  returnDays?: number,
): Record<string, unknown> {
  const name = product.name || "Product";
  const facts = product.specifications || {};
  const description = !facts["Specification review"] && product.description
    ? product.description : productSearchMetadata(product, sellerName).description;
  const images = [product.image, ...(Array.isArray(product.gallery) ? product.gallery : [])]
    .filter((image): image is string => typeof image === "string" && !!image.trim())
    .map(image => new URL(normalizeMediaUrl(image), url).href);
  const details = { name, url, description, image: images[0] };
  if (product.price_on_request && product.category?.slug === "fire-rated-ductwork-coating-services") {
    return buildServiceJsonLd({ ...details, providerName: sellerName });
  }
  const reviews = (product.reviews || []).map(row => ({
    rating: Number(row.rating), author: row.customer?.name, body: row.comment, datePublished: row.created_at,
  })).filter(row => Number.isInteger(row.rating) && row.rating >= 1 && row.rating <= 5);

  // An enquiry or incomplete selection has no purchasable offer. Keep the
  // page and breadcrumbs discoverable without claiming a zero-price product.
  if (product.price_on_request || (!offer.price && reviews.length === 0)) {
    return {
      "@context": "https://schema.org", "@type": "WebPage", "@id": url + "#webpage",
      name, url, description: stripHtml(productSearchMetadata(product, sellerName).description),
      ...(images.length ? { image: images[0] } : {}),
    };
  }
  const ids = productIdentifiers(facts, name);
  // A single catalogue barcode cannot identify several different sizes.
  if ((product.variants?.length ?? 0) > 1) delete ids.gtin;
  return buildProductJsonLd({
    ...details, images, reviews, sellerName, returnDays,
    ...ids, ...offer,
  });
}
