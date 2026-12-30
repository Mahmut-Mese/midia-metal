import { describe, expect, it } from "vitest";
import { initialProductSelection, productIdentifiers, selectedOffer, selectedProductUrl } from "./product-discovery";
import { buildBlogPostingJsonLd, buildProductJsonLd, publicByline } from "./seo";
import { resolveServiceSlug } from "./service-destination";
import { preparePublicHtml, publicProductDescription, publicServiceExcerpt } from "./public-html";

const url = "https://midiametal.com/shop/fixture";

describe("storefront search facts", () => {
  it("repairs the label-derived welding link and retains editable real service selections", () => {
    const services = [{ slug: "custom-fabrication", title: "Fabrication" }, { slug: "changed", title: "New title" }];
    expect(resolveServiceSlug("Custom Metal Fabrication & Welding Services", services)).toBe("custom-fabrication");
    expect(resolveServiceSlug("changed", services)).toBe("changed");
    expect(resolveServiceSlug("New title", services)).toBe("changed");
    expect(resolveServiceSlug("deleted", services)).toBe("");
  });

  it("keeps the seller, manufacturer and item identifiers independent", () => {
    const base = { name: "Fan", url, price: 120 };
    const unknown = buildProductJsonLd(base);
    expect(unknown).toMatchObject({ url, "@id": url + "#product" });
    expect(unknown.brand).toBeUndefined();
    expect(unknown.sku).toBeUndefined();
    expect(unknown.offers.availability).toBeUndefined();
    expect(unknown.offers.seller).toMatchObject({ "@id": "https://midiametal.com/#organization", name: "Midia Metal" });
    expect(buildProductJsonLd({ ...base, brand: "Helios", mpn: "05772" })).toMatchObject({ brand: { name: "Helios" }, mpn: "05772" });
  });

  it("round-trips a legacy selection and the price and quantity for that exact choice", () => {
    const item = { price: "50", variants: [
      { option: "Size", value: "Small", price: "12", stock: 0 },
      { option: "Size", value: "Large", price: "45", stock: 3 },
    ] };
    expect(selectedOffer(item, initialProductSelection(item))).toEqual({ price: 12, availability: "https://schema.org/OutOfStock" });
    const selection = initialProductSelection(item, "?option.Size=Large");
    expect(selectedProductUrl(url, selection)).toBe(url + "?option.Size=Large");
    expect(selectedOffer(item, selection)).toEqual({ price: 45, availability: "https://schema.org/InStock" });
    const missing = initialProductSelection(item, "?option.Size=absent");
    expect(missing.Size).toBeUndefined();
    expect(selectedOffer(item, missing)).toEqual({ price: null });
    expect(selectedProductUrl(url + "?option.Size=old&ref=post&option.Finish=old#spec", selection))
      .toBe(url + "?ref=post&option.Size=Large#spec");
  });

  it("withholds incomplete or quote-only offers and distinguishes unknown from zero stock", () => {
    const item = { price: "75", variant_mode: "combination", variant_options: ["Size"], variants: [
      { attributes: { Size: "200" }, price: 45, stock: 3 },
      { attributes: { Size: "300" }, price: 60, stock: 0 },
    ] };
    expect(selectedOffer(item, initialProductSelection(item))).toEqual({ price: null });
    expect(selectedOffer(item, initialProductSelection(item, "?option.Size=300"))).toMatchObject({ price: 60, availability: "https://schema.org/OutOfStock" });
    expect(selectedOffer({ price: 40, track_stock: false }, {})).toEqual({ price: 40, availability: undefined });
    expect(selectedOffer({ price: 40, track_stock: true, stock_quantity: 0 }, {}).availability).toContain("OutOfStock");
    expect(buildProductJsonLd({ name: "Bespoke table", url, ...selectedOffer({ price: 0, price_on_request: true }, {}) }).offers).toBeUndefined();
  });

  it("publishes the approved business byline or named person and keeps the page heading unique", () => {
    const article = buildBlogPostingJsonLd({ headline: "Worktop guide", url, authorName: "Midia M Metal" });
    expect(article.author).toMatchObject({ "@type": "Organization", "@id": "https://midiametal.com/#organization" });
    expect(publicByline("Alex Smith", "Midia Metal")).toEqual({ "@type": "Person", name: "Alex Smith" });
    const rich = preparePublicHtml('<h1 class="model">GBW 400/4 T120</h1><table><tbody><tr><td>250 mm</td></tr></tbody></table>');
    expect(rich).toContain('<h2 class="model">GBW 400/4 T120</h2>');
    expect(rich).toContain("<td>250 mm</td>");
  });

  it("serves imported description photos from the current site's uploads", () => {
    const original = '<p><a href="https://midiametal.com/contact">Contact</a></p>'
      + '<img src="https://api-test.midiawork.com/storage/uploads/fan.jpg?v=2" alt="Fan">'
      + '<img src="https://cdn.example.com/photo.jpg" alt="Supplier">';
    const html = preparePublicHtml(original);
    expect(html).toContain('src="/storage/uploads/fan.jpg?v=2"');
    expect(html).toContain('href="https://midiametal.com/contact"');
    expect(html).toContain('src="https://cdn.example.com/photo.jpg"');
    expect(preparePublicHtml(html)).toBe(html);
  });
});

it("only publishes explicit identifiers, including leading zeros", () => {
  const facts = { "Merchant SKU": " 00048 ", MPN: "05513", Manufacturer: "Helios" };
  expect(productIdentifiers(facts)).toEqual({ sku: "00048", mpn: "05513", brand: "Helios" });
  expect(productIdentifiers({ id: 48, "Merchant SKU": "  ", MPN: null, Brand: "" }))
    .toEqual({ sku: undefined, mpn: undefined, brand: undefined });
  const quote = buildProductJsonLd({
    url, name: "Extract fan", ...productIdentifiers(facts), ...selectedOffer({ price: "0", price_on_request: true }, {}),
  });
  expect(quote.mpn).toBe("05513");
  expect(quote.offers).toBeUndefined();
});

it("removes isolated import prompts and leaves useful sentences in place", () => {
  expect(publicServiceExcerpt("3. Excerpt\r\nSpecialist coating")).toBe("Specialist coating");
  expect(publicServiceExcerpt("3. Excerpt from the manual")).toBe("3. Excerpt from the manual");
  const markup = '<div class="layout-copy"><p><strong>Description section 1 Text</strong></p><h3>Extractor fan</h3></div>';
  expect(publicProductDescription(markup)).toBe('<div class="layout-copy"><h3>Extractor fan</h3></div>');
  expect(publicProductDescription("<p>Description section 1 Text appears here.</p>")).toContain("appears here.");
});
