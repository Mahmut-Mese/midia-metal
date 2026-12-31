import { describe, expect, it } from "vitest";
import {
  buildBlogPostingJsonLd,
  buildItemListJsonLd,
  buildBusinessJsonLdFromSettings,
  buildProductJsonLd,
  buildServiceJsonLd,
  decodeHtmlEntities,
  parseOpeningHours,
  parseUkPostalAddress,
  stripHtml,
} from "./seo";
import { normalizeMediaUrl } from "./media";

const site = "https://midiametal.com";
const url = `${site}/shop/fixture`;

describe("plain text for structured data", () => {
  it("decodes named and numeric entities after removing tags", () => {
    expect(stripHtml("<p>Prices &amp; Bulk&nbsp;Discounts &pound;10 &#8211; &#x2014;</p>")).toBe("Prices & Bulk Discounts £10 – —");
    expect(decodeHtmlEntities("&unknown; &#0;")).toBe("&unknown; &#0;");
  });
});

it("describes only the items shown on the current page, in display order", () => {
  const items = [{ url, name: "Sheet" }, { url: url + "-2", name: "Filter" }];
  const list = buildItemListJsonLd({ items }).mainEntity;
  expect(list.numberOfItems).toBe(2);
  expect(list.itemListElement).toMatchObject(items.map((item, i) => ({ ...item, position: i + 1 })));
});

describe("local business entity", () => {
  it("uses a saved public Google listing for hasMap and otherwise falls back to the address", () => {
    const listing = "https://www.google.com/maps?cid=123456";
    const settings = { business_profile_urls: "https://example.org/page\n" + listing, contact_address: "Ilford" };
    expect(buildBusinessJsonLdFromSettings(settings, site).hasMap).toBe(listing);
    expect(buildBusinessJsonLdFromSettings({ ...settings, business_profile_urls: listing + "&key=secret" }, site).hasMap)
      .toMatch(/maps\/search/);
  });

  it("splits a one-line UK address into a PostalAddress", () => {
    expect(parseUkPostalAddress("Unit 8A Cromwell Centre, Hainaut Business Park, ILFORD, IG6 3UG")).toEqual({
      "@type": "PostalAddress",
      streetAddress: "Unit 8A Cromwell Centre, Hainaut Business Park",
      addressLocality: "Ilford",
      postalCode: "IG6 3UG",
      addressCountry: "GB",
    });
    expect(parseUkPostalAddress("Somewhere without a postcode")).toBeNull();
  });

  it("reads the footer hours and skips closed or unreadable days", () => {
    expect(parseOpeningHours("Mon-Fri: 9 AM — 6 PM\nSaturday: 9 AM — 4 PM\nSunday: Closed\nBank holidays: ask")).toEqual([
      { "@type": "OpeningHoursSpecification", dayOfWeek: ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"].map((d) => `https://schema.org/${d}`), opens: "09:00", closes: "18:00" },
      { "@type": "OpeningHoursSpecification", dayOfWeek: ["https://schema.org/Saturday"], opens: "09:00", closes: "16:00" },
    ]);
    expect(parseOpeningHours("Monday: 13pm - 2pm\nThursday: 9:00 - 24:30\nMonsoon: 9am - 6pm")).toEqual([]);
  });

  it("builds one LocalBusiness from settings and leaves out empty or placeholder values", () => {
    const node = buildBusinessJsonLdFromSettings({
      site_name: "Midia Metal",
      site_logo: "https://api-test.midiawork.com/storage/uploads/logo.png",
      contact_phone: "020 8149 4417",
      contact_email: "info@midiametal.com",
      contact_address: "Unit 8A Cromwell Centre, Hainaut Business Park, ILFORD, IG6 3UG",
      footer_working_hours: "Mon-Fri: 9 AM — 6 PM",
      business_legal_name: "MIDIA M LTD",
      business_alternate_names: "Midia M Ltd, Midia Metal",
      business_company_number: "09100126",
      social_facebook: "#",
      social_instagram: "https://www.instagram.com/",
      business_profile_urls: "https://www.linkedin.com/company/example\nnot-a-url",
    }, site);
    expect(node).toMatchObject({
      "@type": "LocalBusiness",
      "@id": `${site}/#organization`,
      legalName: "MIDIA M LTD",
      alternateName: ["Midia M Ltd"],
      logo: `${site}/storage/uploads/logo.png`,
      address: { "@type": "PostalAddress", postalCode: "IG6 3UG" },
      identifier: { value: "09100126" },
      sameAs: ["https://www.linkedin.com/company/example"],
    });
    expect(node.hasMap).toContain("google.com/maps/search");
    expect(node.openingHoursSpecification).toHaveLength(1);
    expect(buildBusinessJsonLdFromSettings({}, site)).not.toHaveProperty("legalName");
  });
});

describe("product offers", () => {
  it("lists every photo, bulk unit prices and the visible reviews", () => {
    const product = buildProductJsonLd({
      name: "Divider bar",
      url,
      price: 10,
      image: `${site}/a.jpg`,
      images: [`${site}/a.jpg`, `${site}/b.jpg`],
      quantityPrices: [{ minQuantity: 100, maxQuantity: null, price: 6 }, { minQuantity: 50, maxQuantity: 99, price: 8 }],
      reviews: [{ rating: 4, author: "Sam", body: "Good &amp; solid", datePublished: "2026-10-26" }, { rating: 9 }],
    });
    expect(product.image).toEqual([`${site}/a.jpg`, `${site}/b.jpg`]);
    expect(product.offers.priceSpecification.map((tier: any) => [tier.eligibleQuantity.minValue, tier.price])).toEqual([[50, "8.00"], [100, "6.00"]]);
    expect(product.offers.priceSpecification[1].eligibleQuantity).not.toHaveProperty("maxValue");
    expect(product.review).toHaveLength(1);
    expect(product.review[0]).toMatchObject({ author: { name: "Sam" }, reviewBody: "Good & solid" });
    expect(product.aggregateRating).toMatchObject({ ratingValue: 4, reviewCount: 1 });
  });

  it("adds no tiers or offer when the price is on request", () => {
    const product = buildProductJsonLd({ name: "Bespoke", url, price: null, quantityPrices: [{ minQuantity: 5, price: 1 }] });
    expect(product.offers).toBeUndefined();
  });

  it("counts an anonymous rating without inventing an individual reviewer", () => {
    const product = buildProductJsonLd({ name: "Fan", url, price: 10, reviews: [{ rating: 4 }] });
    expect(product.aggregateRating).toMatchObject({ ratingValue: 4, reviewCount: 1 });
    expect(product).not.toHaveProperty("review");
  });
});

describe("articles and services", () => {
  it("makes images absolute and gives each node a stable @id", () => {
    const article = buildBlogPostingJsonLd({ headline: "Guide", url: `${site}/blog/guide`, image: "/images/blog/guide.webp" });
    expect(article).toMatchObject({ "@id": `${site}/blog/guide#article`, image: `${site}/images/blog/guide.webp`, mainEntityOfPage: { "@id": `${site}/blog/guide` } });
    const service = buildServiceJsonLd({ name: "Wall Cladding", url: `${site}/services/wall-cladding`, image: "/images/x.webp", areaServed: "London" });
    expect(service).toMatchObject({ "@id": `${site}/services/wall-cladding#service`, image: `${site}/images/x.webp`, areaServed: "London" });
  });
});

describe("media hosts", () => {
  it("serves uploads saved on test hosts from the current site", () => {
    expect(normalizeMediaUrl("https://api-test.midiawork.com/storage/uploads/hero.jpeg")).toBe("/storage/uploads/hero.jpeg");
    expect(normalizeMediaUrl("https://test.midiametal.com/storage/uploads/logo.png")).toBe("/storage/uploads/logo.png");
    for (const origin of ["https://test.midiametal.com", "https://midiametal.com"]) {
      const image = normalizeMediaUrl("https://midiametal.com/storage/uploads/fan.jpg?v=2");
      expect(new URL(image, origin).href).toBe(origin + "/storage/uploads/fan.jpg?v=2");
    }
    expect(normalizeMediaUrl("https://[", "")).toBe("");
    expect(normalizeMediaUrl("https://cdn.example.com/storage/uploads/x.png")).toBe("https://cdn.example.com/storage/uploads/x.png");
    expect(normalizeMediaUrl("https://api-test.midiawork.com/other/x.png")).toBe("https://api-test.midiawork.com/other/x.png");
  });
});
