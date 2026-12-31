import { describe, expect, it } from "vitest";
import { productIdentifiers, productOfferDetails } from "./product-discovery";
import { buildBusinessJsonLdFromSettings, stripHtml } from "./seo";
import { shopListingJsonLd } from "./shop-listing";
import { standardReturnDays, standardReturnsApply } from "./shop-policies";

const site = "https://test.midiametal.com";
const url = site + "/shop/example";
const item = { name: "Sink", price: "£75.00", image: "/images/bowl.webp" };
const offer = productOfferDetails(item, {}, url);
const policy = "We accept returns of standard non-custom products within <strong>14 days</strong> of delivery, provided they are unused and in original condition. For standard returns, customers are responsible for return shipping unless the item was defective or incorrectly sent.";

describe("merchant listings on the public storefront", () => {
  it("matches the published policy, including the customer's return fee and the current site", () => {
    const days = standardReturnDays(stripHtml(policy));
    expect(days).toBe(14);
    expect(standardReturnDays(stripHtml(policy.replace("14", "28")))).toBe(28);
    expect(standardReturnDays(stripHtml(policy.replace("customers", "we")))).toBeUndefined();
    expect(standardReturnDays("Damages within 48 hours. Refunds within 10 days.")).toBeUndefined();
    const data = shopListingJsonLd(item, offer, url, "Shop", days);
    expect(data).toMatchObject({
      "@type": "Product", image: site + item.image,
      offers: {
        price: "75.00", priceCurrency: "GBP",
        hasMerchantReturnPolicy: {
          returnPolicyCategory: "https://schema.org/MerchantReturnFiniteReturnWindow",
          applicableCountry: "GB", merchantReturnDays: 14, merchantReturnLink: site + "/returns-policy",
          returnFees: "https://schema.org/ReturnFeesCustomerResponsibility",
        },
      },
    });
    expect(data).not.toHaveProperty("review");
    expect(data).not.toHaveProperty("aggregateRating");
    expect(shopListingJsonLd(item, offer, url)).not.toHaveProperty("offers.hasMerchantReturnPolicy");
  });

  it("describes postcode-dependent UK delivery without claiming a rate, global coverage or a delivery date", () => {
    const org = buildBusinessJsonLdFromSettings({ returns_refunds_content: policy }, site);
    expect(org.hasMerchantReturnPolicy?.merchantReturnLink).toBe(site + "/returns-policy");
    expect(org.hasShippingService.shippingConditions.shippingDestination.addressCountry).toBe("GB");
    const node = shopListingJsonLd(item, offer, url);
    expect(node).toHaveProperty("offers.seller.hasShippingService", org.hasShippingService);
    expect(JSON.stringify(node)).not.toMatch(/shippingRate|transitTime|deliveryTime|shippingDetails/);
  });

  it("keeps bespoke and special orders out of the standard return window", () => {
    expect(standardReturnsApply(item)).toBe(true);
    expect(standardReturnsApply({ ...item, price_on_request: true })).toBe(false);
    expect(standardReturnsApply({ name: "Made-to-measure worktop" })).toBe(false);
    expect(standardReturnsApply({ specifications: { Supply: "Special order" } })).toBe(false);
    expect(standardReturnsApply({ specifications: { Returns: "Contact us" } })).toBe(false);
  });

  it("withholds Product markup on enquiries or incomplete selections, and describes an actual service accurately", () => {
    const quote = { ...item, price_on_request: true };
    const data = shopListingJsonLd(quote, offer, url, "Shop", 14);
    expect(data["@type"]).toBe("WebPage");
    expect(data).not.toHaveProperty("offers");
    const blank = productOfferDetails({ price: null }, {}, url);
    expect(shopListingJsonLd(item, blank, url)["@type"]).toBe("WebPage");
    expect(shopListingJsonLd(item, offer, url)["@type"]).toBe("Product");
    const service = shopListingJsonLd({ ...quote, category: {
      slug: "fire-rated-ductwork-coating-services",
    } }, blank, url, "Shop");
    expect(service).toMatchObject({ "@type": "Service", provider: { name: "Shop" } });
    expect(service).not.toHaveProperty("offers");
  });

  it("only counts visible valid product reviews", () => {
    const row = { id: 1, rating: 4, customer: { name: "Ada" }, comment: "Fits the counter", created_at: "2026-12-22" };
    const node = shopListingJsonLd({ ...item, reviews: [row, { ...row, id: 2, rating: 0 }] }, offer, url);
    expect(node.review).toHaveLength(1);
    expect(node.aggregateRating).toMatchObject({ ratingValue: 4, reviewCount: 1 });
  });
});

describe("public product identifiers", () => {
  it("uses verified brand prefixes with the item's own reference and preserves explicit data", () => {
    expect(productIdentifiers({ "Woods part": "PK920188" }, "Fläkt Woods PK920188 inverter")).toMatchObject({ mpn: "PK920188", brand: "Fläkt Woods" });
    expect(productIdentifiers({ "Part reference": "WX571459" }, "Fläkt Woods WX571459 fan")).toMatchObject({ mpn: "WX571459", brand: "Fläkt Woods" });
    expect(productIdentifiers({ "Part reference": "ABC123" }, "Replacement for Fläkt Woods WX571459")).toMatchObject({ mpn: undefined, brand: undefined });
    expect(productIdentifiers({ "Separate inverter reference": "PK920188" }, "Fläkt Woods WJ313266")).toMatchObject({ mpn: undefined });
    expect(productIdentifiers({}, "Helios GigaBox GBD 355/4 – Three-Phase Centrifugal Extractor Fan")).toMatchObject({ brand: "Helios" });
    expect(productIdentifiers({}, "Bracket for Helios GigaBox GBD 355/4").brand).toBeUndefined();
    expect(productIdentifiers({ Brand: "Supplier", "Woods part": "PK920188" }, "Fläkt Woods PK920188")).toMatchObject({ brand: "Supplier", mpn: undefined });
  });

  it("uses explicit, valid barcodes without replacing missing identifiers with store IDs", () => {
    const node = shopListingJsonLd({ ...item, specifications: { GTIN: "00012345600012" } }, offer, url);
    expect(node.gtin14).toBe("00012345600012");
    const multi = { ...item, specifications: { GTIN: "00012345600012" }, variants: [
      { option: "Size", value: "Small" }, { option: "Size", value: "Large" },
    ] };
    expect(shopListingJsonLd(multi, offer, url)).not.toHaveProperty("gtin14");
    expect(productIdentifiers({ EAN: "4006381333931" }).gtin).toBe("4006381333931");
    for (const invalid of ["00012345600013", "00000000", "123456", "AB12345678", 12345678]) {
      expect(productIdentifiers({ GTIN: invalid, Reference: "1234" }).gtin).toBeUndefined();
    }
  });
});
