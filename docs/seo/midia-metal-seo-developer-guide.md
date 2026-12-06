# Midia Metal SEO and GEO: developer guide

5 December 2026 · for the developer · based on a read-only audit of localhost:3000 and midiametal.com

## Scope and ground rules

- **Indexing stays off.** The site must keep sending `noindex, nofollow` in both the HTML and the HTTP header until the owner decides to launch. Do not change any of the six places that set it (`src/layouts/BaseLayout.astro:62`, `src/middleware.ts:19`, `server.mjs:54`, `.github/deploy/live/server.mjs:41`, `.github/deploy/live/web.htaccess.template:7`, `.github/deploy/live/php-entry.php:5`). Every task below must leave that output unchanged. Verify it after each change.
- Everything here prepares the site so that it is correct on the day indexing is switched on. That covers Google, Bing, AI Overviews, ChatGPT search, Perplexity and Copilot.
- Product facts such as brand, model numbers, GTINs, price tiers and shipping weights come from the product owner, through the companion *product owner guide* and its data sheet. Build fields and markup that read those facts. Do not invent values.
- Background detail and regression cases are in `docs/midia-metal-seo-geo-engineering-brief.md`.

## Task list in priority order

| # | Task | Main files | Size |
|---|---|---|---|
| 1 | Local business entity in JSON-LD | `src/lib/seo.ts`, `src/pages/index.astro`, `src/pages/about.astro`, `src/pages/contact.astro`, `src/lib/settings.ts`, `AdminSettings.tsx` | M |
| 2 | Complete Product / Offer markup | `src/lib/seo.ts`, `src/pages/shop/[slug].astro` | M |
| 3 | Clean descriptions and entities | `src/lib/seo.ts`, `src/pages/shop/[slug].astro`, Product model, `AdminProducts.tsx` | S–M |
| 4 | Stop serving media from test hosts | `src/lib/media.ts`, `src/islands/HeroCarousel.tsx` | S |
| 5 | AI crawler rules and generated llms.txt | `public/robots.txt`, new `src/pages/llms.txt.ts` | S |
| 6 | Service, article, project and quote schema | `src/lib/seo.ts`, `services/[slug].astro`, `blog/[slug].astro`, `portfolio/[slug].astro`, `get-a-quote.astro` | S |
| 7 | Head metadata (og:type, locale, lang) | `src/layouts/BaseLayout.astro` | S |
| 8 | Image and font performance (Core Web Vitals) | `ProductDetailIsland.tsx`, `HeroCarousel.tsx`, `BaseLayout.astro` | M |
| 9 | Per-route robots prop and launch switch, prepared but left off | `BaseLayout.astro`, middleware and server files | S |
| 10 | Retire the legacy Laravel bot renderer | `backend/app/Http/Controllers/SpaController.php`, `BotContentService.php`, `SeoMetaService.php`, `backend/routes/web.php` | S |
| 11 | Hygiene: sitemaps, icons, IndexNow hook | various | S |

---

## 1. Local business entity (the biggest GEO gain)

**Now.** `buildOrganizationJsonLd` (`src/lib/seo.ts:74-102`) outputs a plain `Organization`, with the address as a free-text string inside a `Place`. On live it has the name, URL, logo, email and telephone, and nothing else.

**Change.**
- Use `@type: ["Organization", "LocalBusiness"]`, keeping `@id` `https://midiametal.com/#organization`. Use a more specific subtype only if the owner confirms it.
- Add the following, each read from settings and each omitted when its setting is empty:
  - `legalName` (MIDIA M LTD)
  - `alternateName` (array)
  - `identifier`: a `PropertyValue` with propertyID "Companies House" and value 09100126
  - `address` as a `PostalAddress` (streetAddress, addressLocality, addressRegion, postalCode, addressCountry "GB")
  - `geo` (`GeoCoordinates`) and `hasMap`
  - `openingHoursSpecification`
  - `areaServed`, `foundingDate`, `priceRange`
  - `contactPoint` (telephone, email, contactType "sales", areaServed "GB", availableLanguage "en")
  - `sameAs`
- The opening hours are already shown on /contact. Generate the markup and the visible text from **one** setting so they cannot drift apart.
- Add the missing settings fields to `AdminSettings.tsx` and `src/lib/settings.ts`. The owner supplies the values listed in section A of the owner guide.
- Emit the full node on `/`, `/about` and `/contact`. The /contact page currently emits only a `ContactPage` node that points to the `@id`. Every other page should keep referencing it by `@id` only.
- Set `hasMerchantReturnPolicy` here once, as an Organization-level `MerchantReturnPolicy`. Task 2 needs it.

**Done when:** the Rich Results Test and the Schema.org validator show one LocalBusiness with no errors, and the hours, phone and address in the JSON-LD match the /contact page exactly.

## 2. Product and Offer markup

**Now.** `buildProductJsonLd` (`src/lib/seo.ts:120-189`) is called from `src/pages/shop/[slug].astro:65-78`. It emits a single image, one Offer at the default price, and an `aggregateRating` even when there is only one review.

**Change.**
- `image`: an array of absolute URLs containing the main image followed by `product.gallery`. Use `new URL(normalizeMediaUrl(x), siteUrl)` for each.
- **Quantity tiers.** The data already exists as `product.quantity_price_tiers` (`{min_quantity, max_quantity, price}`, see `src/types/product.ts:15`). When tiers exist, add `priceSpecification` entries of type `UnitPriceSpecification` with `eligibleQuantity` (`QuantitativeValue` minValue/maxValue, unitCode "C62"). Keep the Offer `price` equal to the single-unit price that the page shows. Reuse the pricing helpers in `src/lib/pricing.ts` so the markup and the basket agree.
- **Shipping.** Add `offers.shippingDetails` (`OfferShippingDetails`) with `shippingDestination` GB, `deliveryTime` (handling and transit days) and `shippingRate`. Prices come from live DPD and Palletways quotes (`backend/app/Shipping/*`), so there is no single fixed rate. Use the representative rates and times the owner supplies (owner guide, section B) per `shipping_class` (standard or freight), stored as settings. Omit `shippingRate` when no rate is set, rather than guessing.
- **Returns.** Set `hasMerchantReturnPolicy` on each Offer, or reference the Organization-level policy from task 1. Use the values from the owner guide (return window, who pays return postage, refund type, non-returnable bespoke items). For quote-only and bespoke items, emit `MerchantReturnNotPermitted` if the owner confirms that.
- **Identifiers.** Add a `gtin` field (GTIN-8/12/13/14, digits only, validated) in `AdminProducts.tsx` and emit it as `gtin`. Keep `mpn` and `sku`. The admin product form already has "Merchant SKU", "MPN" and "Manufacturer" fields, but only 3 of 79 products have an MPN.
- **Ratings.** Emit the visible reviews as `review` nodes (author name as shown, `reviewRating`, `datePublished`). Only emit `aggregateRating` when at least one review is also emitted as a node.
- Optional: `itemCondition: NewCondition`, `priceValidUntil` when an old price or sale applies, `category`.
- Keep the current behaviour for quote-only products (`price_on_request`), which emit no Offer.

**Done when:** the Rich Results Test shows "Product snippets" and "Merchant listings" as valid, with no critical errors, for these four products: a tiered product (divider bar, id 50, once the owner enters its tiers), a Helios fan, a variant product and a quote-only product.

## 3. Clean product descriptions and HTML entities

**Now.** The live `/shop/divide-bar-srBX` page shows the problem. Its meta description and its JSON-LD description both start "MIDIA M LTD | COMMERCIAL KITCHEN EQUIPMENT…", and the JSON-LD contains a literal `&amp;`.
- `stripHtml` (`src/lib/seo.ts:16-23`) removes tags but does not decode entities.
- `pageDescription` (`src/pages/shop/[slug].astro:59`) takes the first 155 characters of the body.

**Change.**
- Decode HTML entities in `stripHtml`, covering named and numeric entities and `&nbsp;`. Add unit tests that cover `&amp;`, `&pound;`, `&#8211;` and `&nbsp;`.
- Add a nullable `summary` (or `meta_description`) column to products, with a migration, the model `$fillable`, the API resource and a field in `AdminProducts.tsx` with a 155-character counter. Use it for the meta description, `og:description` and the JSON-LD description. Fall back to the stripped body.
- Do the same for categories: `src/pages/shop/category/[slug].astro` currently uses a one-line category description.
- Render the summary as the first visible paragraph under the H1 on the product page. AI answers quote what is visible, and markup-only text earns no trust.

**Done when:** no product meta description starts with "MIDIA M LTD", no JSON-LD string contains `&amp;`, `&nbsp;` or `&#`, and the admin can edit the summary.

## 4. Stop serving media from test hosts

**Now.** On live, the homepage hero slides come from `https://api-test.midiawork.com/storage/...`, including the LCP image marked `fetchpriority="high"`. That host serves `robots.txt: Disallow: /` and `noindex`, so Google cannot fetch the images. The page also pays for an extra DNS and TLS connection before its main image appears. Locally, the default logo and Open Graph image point to `test.midiametal.com`.

**Change.**
- In `normalizeMediaUrl` (`src/lib/media.ts`), rewrite `/storage/...` URLs whose host is a known non-production host (`api-test.midiawork.com`, `staging-api.midiawork.com`, `test.midiametal.com`, `127.0.0.1`, `localhost`) to the current site origin, but only when the file exists on production. Otherwise log a warning. Make sure `HeroCarousel.tsx` goes through this function.
- Add an admin warning when a saved setting or media URL points to a non-production host.
- One-time data fix, which needs owner approval because it touches live content: copy the hero images to production storage and update the slide settings.

**Done when:** the live homepage HTML contains no `midiawork.com` or `test.` hosts.

## 5. AI crawler rules and llms.txt

**Change `public/robots.txt`.** Keep everything that is there now and add explicit groups. Proposed defaults are below; the owner confirms them in section D of the owner guide.

```
# Search and answer engines: allowed (pages remain noindex until launch)
User-agent: Googlebot
User-agent: Bingbot
User-agent: OAI-SearchBot
User-agent: ChatGPT-User
User-agent: PerplexityBot
User-agent: Perplexity-User
User-agent: Claude-SearchBot
User-agent: Claude-User
User-agent: Applebot
User-agent: DuckDuckBot
Allow: /
Disallow: /admin/
Disallow: /api/
Disallow: /cart
Disallow: /checkout
Disallow: /payment
Disallow: /thank-you
Disallow: /account
Disallow: /login
Disallow: /register
Disallow: /forgot-password
Disallow: /reset-password

# Model-training crawlers: owner decision (allow or Disallow: /)
User-agent: GPTBot
User-agent: ClaudeBot
User-agent: Google-Extended
User-agent: Applebot-Extended
User-agent: CCBot
Allow: /
Disallow: /admin/
Disallow: /api/
```

A bot follows only the most specific group that names it, so **every** group must repeat the private paths. `/cart` and `/api/` are missing from the current file.

**Add `src/pages/llms.txt.ts`.** Generate the file at request time, in the same way as `src/pages/sitemap-content.xml.ts`. Do not maintain a static file, because it would drift from the catalogue. Content:
- H1 with the site name, then a one-paragraph blockquote: what the business does, where it is (Ilford, London) and who it serves.
- `## Services`, `## Shop categories`, `## Guides` and `## Projects` sections. Each is a list of `- [Title](absolute URL): one-line summary`, taken from the API. Use the new product and category `summary` fields from task 3.
- `## Contact` with the phone, email, address and hours from settings.
- Return `text/plain; charset=utf-8`. On API failure, return 503 with `no-store`, matching the sitemap's behaviour.

Google says it does not use llms.txt. Some assistants and agent tools do read it, and it costs little. Do not add a separate `llms-full.txt`.

## 6. Service, article, project and quote schema

- `src/pages/services/[slug].astro:56` and `src/pages/blog/[slug].astro:64` pass a **relative** `image` (for example `/images/services/...webp`). Make it absolute in the same way as products.
- `buildServiceJsonLd` should add:
  - `@id` (`<url>#service`)
  - `serviceType`
  - `areaServed`, from settings
  - `provider` referencing `#organization`
  - `potentialAction` (a `QuoteAction` or `ContactAction` targeting `/get-a-quote`)
  - `subjectOf` and `isRelatedTo` links to the portfolio projects that show the service
- `buildBlogPostingJsonLd` should add `@id` (`<url>#article`), `mainEntityOfPage` and an absolute `image`. Also add `article:published_time` and `article:modified_time` meta in the head.
- The portfolio `CreativeWork` should add `about` pointing to the related Service `@id`, plus `locationCreated` and `dateCreated` only when the owner supplies verified values.
- `/get-a-quote` emits no JSON-LD. Add a `WebPage` node whose `about` and `provider` point to `#organization`.
- Update the comment on `buildFaqPageJsonLd`, which still promises FAQ rich results that Google has retired. Keep the markup.

## 7. Head metadata (`src/layouts/BaseLayout.astro`)

- Add an `ogType` prop with the default `website`. Pass `product` from product pages (with `product:price:amount` and `product:price:currency`) and `article` from blog posts.
- Add `<meta property="og:locale" content="en_GB">` and change `<html lang="en">` to `en-GB` (line 55).
- `twitter:site` is hard-coded to `@midiametal` (line 80). Read it from a setting and omit the tag when it is empty. The owner confirms whether the account exists.
- Add `og:image:alt`.

## 8. Core Web Vitals: images and fonts

These risks come from code review, not field data. Measure before and after with Lighthouse on mobile for `/`, one product with many variants, and `/contact`.

- Product gallery `<img>` tags in `src/islands/ProductDetailIsland.tsx` have no `width` and `height`, which risks layout shift (CLS). Add intrinsic sizes or a fixed `aspect-ratio` box. Also add `srcset`/`sizes` for the gallery, and `fetchpriority="high"` plus `loading="eager"` on the first product image only.
- The hero slides are 1367×599 PNG/JPEG files, and `HeroCarousel.tsx` uses WebP only when the optimiser finds a sibling file. Generate WebP or AVIF on upload, and serve responsive widths for mobile.
- Self-host DM Sans and Playfair Display (`BaseLayout.astro:91-110`), cutting them to the weights actually used, with `font-display: swap` and a preload of the main text font. This removes two third-party connections.
- The product page hydrates a large island with `client:load`. Profile INP when changing variants, and keep the server-rendered heading, price and summary readable without JavaScript.

## 9. Prepare the launch switch, but leave it off

- `BaseLayout` no longer declares a `noindex` prop, yet `404.astro`, `register.astro`, `forgot-password.astro` and the product 503 state still pass one. Restore the prop so that these routes stay `noindex` after launch.
- Optional: replace the six hard-coded writers with one environment flag (for example `SITE_INDEXING=off|on`, default `off` when missing or invalid), read by the layout, middleware, the Node servers and the PHP entry. The `.htaccess` template must follow the same flag at deploy time. Ship it with the flag **off**, and verify that the live output is byte-for-byte unchanged.

## 10. Retire the legacy Laravel bot renderer

`backend/routes/web.php` still serves its own `robots.txt` (`Allow: /`), its own `/sitemap.xml`, and an SPA fallback (`SpaController`) that injects bot-specific HTML through `BotContentService` and `SeoMetaService`. Its bot list has no AI agents. Confirm whether any public host routes to it. If none does, remove it. If one does, add the `noindex` header there and drop the separate robots and sitemap, so that no host can serve competing metadata.

## 11. Hygiene

- The static `sitemap-0.xml` has no `lastmod`. Product and category `lastmod` are deliberately absent (`SitemapController.php:22-26`). Keep that, unless only public-facing edits update a timestamp.
- Optional: an image sitemap extension for product photos in `sitemap-content.xml`.
- Add sized PNG icons (32, 180, 192, 512) and a `site.webmanifest`. Today there is only `favicon.ico`, and the apple-touch-icon is the full logo.
- Prepare, but do not enable, an IndexNow ping from the Laravel product, service and post save hooks, behind the same indexing flag.

## Checks after every task

1. A GET on `/`, a product, a service, an article and `/contact` still returns `x-robots-tag: noindex, nofollow` and `<meta name="robots" content="noindex, nofollow">`.
2. Each page has one canonical, one H1 and valid JSON-LD (no parse errors).
3. Existing tests pass: `npm test`, `php artisan test`, `tests/production-not-found.test.mjs` and `.github/deploy/live/runtime.test.mjs`.
4. Before the eventual launch, run the Rich Results Test and validator.schema.org on one page of each type. Then, after launch, use Search Console URL Inspection and Bing Webmaster Tools, including Bing's AI Performance report.
