# Midia Metal: SEO and GEO gap audit

5 December 2026 · read-only audit · no code or config was changed

**Method.** I fetched pages from the local dev site (localhost:3000, against the local Laravel API) and the live site at midiametal.com using plain GET requests. I parsed titles, descriptions, canonicals, Open Graph, JSON-LD, H1s and images, and I read the code that produces each item. Local data differs from live data in places, for example the local `site_name` is still "Midia M Metal" and the local logo points at test.midiametal.com. Where the two differ, the live site is the evidence.

**What is already in good shape.** Pages are server-rendered with real HTML (the shop links all products before JavaScript runs). Every public page has one canonical, a description and one H1. Numeric product aliases 301 to the slug. Product, BreadcrumbList, CollectionPage/ItemList, BlogPosting, Service, CreativeWork, FAQPage, ContactPage, WebSite and Organization nodes are present and share one `#organization` @id. Blog bylines are now Organization. The sitemap index has 13 static and 115 content URLs. HTML is served with Brotli (the live product page is 117 KB raw, 19 KB on the wire). hreflang is **not** needed: the site has one English locale.

This audit builds on `docs/midia-metal-seo-geo-engineering-brief.md`. Items that brief already tracks, such as catalogue fact conflicts, duplicate products and H1 cleanup, are left out unless they are still visibly open.

---

## P0: the gate in front of everything else

### 1. The whole site sends `noindex, nofollow`, from six places

Google, Bing, Google AI Overviews, ChatGPT search (which relies on Bing and OAI-SearchBot), Copilot and Perplexity all respect this. While it is on, none of the items below can produce search or AI visibility. This is intentional ("indexing not enabled for launch"), so whether to turn it off is the owner's decision. The engineering gap is that there is no single switch.

| Layer | Location |
|---|---|
| HTML meta, hard-coded | `src/layouts/BaseLayout.astro:62-63` |
| Astro middleware header | `src/middleware.ts:18-19` |
| Node server (repo root) | `server.mjs:54` |
| Live Node server | `.github/deploy/live/server.mjs:41` |
| Live Apache | `.github/deploy/live/web.htaccess.template:7` |
| Live PHP entry | `.github/deploy/live/php-entry.php:5` |

Also, `BaseLayout` no longer declares the `noindex` prop, but `404.astro`, `register.astro`, `forgot-password.astro` and `shop/[slug].astro` (the 503 state) still pass it. When indexing is switched on, those pages would silently become indexable.

**Fix (when approved):** one environment-driven policy per host that defaults to *off*, with a permanent `noindex` route class for 404, 503, auth, account, cart, checkout, payment and thank-you. Restore the `noindex` prop in `BaseLayout`. Remove the five duplicate header writers, or make them all read the same flag.

---

## P1: high impact once indexing is on

### 2. The local business entity is too thin for local packs and AI answers (biggest GEO gap)
`src/lib/seo.ts:74-102` (`buildOrganizationJsonLd`), called from `src/pages/index.astro` and `src/pages/about.astro`.

On live today, the node is a plain `Organization` with the address as a free-text string inside a `Place`. Missing:
- `@type: ["Organization","LocalBusiness"]`, or a closer subtype once the owner confirms what fits
- `address` as a `PostalAddress` (streetAddress, addressLocality Ilford, postalCode IG6 3UG, addressCountry GB), plus `geo` and `hasMap`
- `openingHoursSpecification`. The hours are already visible on /contact (Mon–Fri 9–6, Sat 9–4, Sun closed) but they are not in the markup.
- `legalName: "MIDIA M LTD"`, `identifier` (Companies House 09100126), and `alternateName` ["Midia M Ltd", "Midia M Metal"]. These tie the three name variants into one entity, and AI answers resolve entities by name.
- `sameAs`. The builder supports it but none are configured. Add Google Business Profile, Companies House, LinkedIn and any other profiles the company controls.
- `areaServed` (London and the South East, if accurate), `contactPoint`, `foundingDate`, `priceRange`

Off-site: claim and align a **Google Business Profile** and a **Bing Places** listing with the same name, address and phone. For AI assistants, this external consistency matters as much as on-site markup.

### 3. Product markup is incomplete for Google merchant listings
`src/pages/shop/[slug].astro:65-78`, `src/lib/seo.ts:120-189` (`buildProductJsonLd`)
- No `shippingDetails` (`OfferShippingDetails`) and no `hasMerchantReturnPolicy`, even though a /returns-policy page exists. Both can be set once at Organization level and referenced from each Offer.
- Only one `image`. Product galleries have 2–6 photos, and the full array should be emitted.
- Quantity tiers are only in prose. For example, the divider bar shows "1–49 £10 / 50 £8 / 51–99 £7 / 100+ £6", but the Offer says £10 only. These tiers can be modelled with `priceSpecification` and `UnitPriceSpecification` plus `eligibleQuantity`.
- `aggregateRating` is emitted from a single review with no `review` nodes. Emit the reviews themselves, or set a minimum count before the rating appears.
- No `gtin` field. Helios and Woods products have manufacturer EANs that buyers and AI answers match on, so a GTIN field should be added in `AdminProducts.tsx`.
- `og:type` is always `website` (`BaseLayout.astro:73`). Products should be `product` (with `product:price:*`), and articles should be `article`.

### 4. Product descriptions are polluted with boilerplate and double-encoded entities
Live example: on `/shop/divide-bar-srBX`, both the meta description and the JSON-LD description begin "MIDIA M LTD | COMMERCIAL KITCHEN EQUIPMENT Premium Stainless Steel Wall Cladding…", and the JSON-LD contains a literal `&amp;`.
- `stripHtml` (`src/lib/seo.ts:16-23`) removes tags but does not decode entities.
- `pageDescription` (`src/pages/shop/[slug].astro:59`) uses the first 155 characters of the body, which is a pasted banner.
- **Fix:** decode entities in `stripHtml`, and add an editable `meta_description` or short-summary field to Product (Laravel model and `AdminProducts.tsx`) that falls back to the body. For GEO, open each product, service and category page with one plain answer sentence (what it is, size or grade, who makes it, who sells it) before any marketing copy.

### 5. Live homepage hero images load from the test API host, which blocks crawlers
On live, the hero slides (including the `fetchpriority="high"` LCP image) come from `https://api-test.midiawork.com/storage/...`. That host's robots.txt is `Disallow: /` and it sends `noindex`. As a result, Google cannot fetch or index those images, the LCP needs an extra DNS and TLS connection to a third-party origin, and production depends on test infrastructure.
- The URLs are saved in the hero slide settings and rendered by `src/islands/HeroCarousel.tsx`.
- **Fix:** re-upload the slides to production storage. Make `normalizeMediaUrl` (`src/lib/media.ts`) rewrite or reject non-production storage hosts, so this cannot recur from saved content.

### 6. There are no AI crawler rules and no llms.txt
`public/robots.txt` has only `User-agent: *`. `/llms.txt` returns 404 locally and on live.
- Add explicit, owner-chosen groups to robots.txt. A sensible default is to **allow** AI search and retrieval bots (`OAI-SearchBot`, `ChatGPT-User`, `PerplexityBot`, `Perplexity-User`, `Claude-SearchBot`, `Claude-User`, `Bingbot`, `Googlebot`) and to treat training bots as a separate choice (`GPTBot`, `ClaudeBot`, `Google-Extended`, `Applebot-Extended`, `CCBot`).
- Add `Disallow: /cart` and `Disallow: /api/`. Both are reachable today and are missing from robots.txt.
- `llms.txt`: Google says it does not use the file. Some assistants and agent tools do read it, and it costs little. Generate it from the catalogue as an Astro endpoint (like `src/pages/sitemap-content.xml.ts`): the company summary, then services, categories, key products and guides, each with a URL. A hand-maintained file would drift from the catalogue.
- Legacy Laravel bot-rendering (`backend/app/Services/BotContentService.php`, `SeoMetaService.php`, `SpaController.php`, `backend/routes/web.php`) still has its own robots.txt (`Allow: /`), its own `/sitemap.xml` and a bot list without AI agents. Retire it, or confirm it is unreachable on public hosts, so it cannot serve competing metadata.

---

## P2: medium

### 7. Service and article schema use relative images and lack key fields
- `image` is a relative path in Service (`src/pages/services/[slug].astro:56`) and in BlogPosting (`src/pages/blog/[slug].astro:64`), for example `"/images/services/…webp"`. Schema needs absolute URLs, which the product route already builds with `new URL(normalizeMediaUrl(...), siteUrl)`.
- Service (`seo.ts` `buildServiceJsonLd`) has no `@id`, `serviceType`, `areaServed`, or `potentialAction`/`offers` pointing at /get-a-quote.
- BlogPosting has no `@id` and no `mainEntityOfPage`.
- Portfolio `CreativeWork` should link to the Service it demonstrates (`about` or `isRelatedTo`), so an assistant can connect "canopy installation" to evidence.
- `/get-a-quote` emits no JSON-LD. Add a `ContactPage`/`WebPage` node referencing the organization.

### 8. Core Web Vitals risks (from code review, not field data)
- Product gallery `<img>` tags have no `width`/`height` (`src/islands/ProductDetailIsland.tsx`), which risks layout shift (CLS). There is also no `srcset`/`sizes`, and the main product image is not `fetchpriority="high"`.
- Hero slides are 1367×599 PNG/JPEG. WebP is only used when the optimizer finds a sibling file.
- Google Fonts are loaded from fonts.googleapis.com (DM Sans and Playfair Display, 4 weights each). Self-hosting and subsetting would remove two third-party connections.
- The product page hydrates a large React island with `client:load`. Measure INP when variants change.
- No field data exists yet. Run PageSpeed Insights or Lighthouse on home, a product with many variants, and /contact, then check CrUX after launch.

### 9. The business name is still inconsistent
- Live titles say "Midia Metal", while the WebSite description, the homepage meta and the About page say "Midia M Ltd manufactures…". Local settings still use "Midia M Metal" and a test.midiametal.com logo.
- This is settings data rather than code, except for the `buildOrganizationJsonLd` fields in item 2. Settle on one public name, put the legal name in `legalName`, and list the variants in `alternateName`.

### 10. Pages are thin on facts that AI answers cite
- About is about 1,600 characters of visible text and Contact about 1,000. Neither has years trading, team, workshop capabilities (machines, materials, thicknesses), accreditations or insurance (only real ones), or delivery and installation areas.
- Category intros are one line (for example, Stainless Steel Sheets says only "Grades 430 stainless steel sheets").
- The three portfolio projects have no location, year or scope facts.
- AI answers favour pages that state checkable facts near the top. These are content tasks for the CMS (`about.astro`, category description fields, portfolio fields), not template work.

### 11. Head and social metadata
- `og:type` is static (see item 3), and `og:locale` (`en_GB`) is missing.
- `<html lang="en">` should be `en-GB` for a UK and GBP business (`BaseLayout.astro:55`).
- `twitter:site` is hard-coded to `@midiametal` (`BaseLayout.astro:80`). Confirm the account exists, or remove the tag.
- Articles have no `article:published_time` or `article:modified_time` meta.

---

## P3: low and hygiene

12. **Sitemaps:** the static `sitemap-0.xml` has no `lastmod`. The content sitemap only dates blog posts, which is deliberate (`SitemapController.php:22-26`). An image sitemap extension for product photos is optional.
13. **IndexNow** (Bing, Yandex, and Copilot/ChatGPT search via Bing): after launch, ping on product, service or post publish and unpublish from the Laravel save hooks.
14. **Icons and manifest:** only `favicon.ico` exists, and the apple-touch-icon is the full logo PNG. Add sized icons and a `site.webmanifest`.
15. **FAQ:** the `buildFaqPageJsonLd` comment (`seo.ts`) still promises rich results, which Google retired. The markup is harmless, but the comment should be updated.
16. **Measurement once live:** Google Search Console (including its generative AI query reports), Bing Webmaster Tools (AI Performance), and a short manual prompt set across ChatGPT, Perplexity and Google, using the eight retrieval tests in the existing brief.

---

## Suggested order
1. Owner decision on item 1. Build the single indexing switch now, defaulting to off.
2. Items 2, 3, 4 and 7, all in `src/lib/seo.ts` and the three detail routes. This is one coherent schema PR.
3. Item 5 (hero media) and item 6 (robots, llms.txt).
4. Item 8 (images and fonts), with before and after Lighthouse traces.
5. Items 9 and 10 are content and settings work for the owner.
