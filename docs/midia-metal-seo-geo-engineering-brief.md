# Midia Metal SEO and GEO engineering brief

**Repository implementation guide · UK · 5 December 2026 · midiametal.com**

## Production results on 5 December 2026

**Midia Metal is live on its main domain with Google indexing disabled.** The final release is `live-20261205231120`. Every one of the 128 URLs in the two sitemap feeds returned HTTP 200, a matching canonical, one main heading, one non-empty description, valid JSON-LD where present and `noindex, nofollow` in both the HTTP header and HTML head. The 30 issues flagged by the original sitemap audit cleared. The test host also served its exclusion directive. [Live site](https://midiametal.com/) · [Sitemap index](https://midiametal.com/sitemap-index.xml)

| Change | Verified result |
|---|---|
| Navigation and URL identity | The homepage fabrication link opens the published service. A first-hop GET of `/shop/115` returns 301 to the original mixed-case product slug. Page two of the Woods category and blog each has its own canonical. |
| Product identity and purchasing | The Helios 400/4 T120 page identifies Helios, article 05772, and Midia Metal as seller. The Woods WJ353266 entry now gives the manufacturer's 355 mm diameter. At a 390 px viewport the selected £15 mesh-filter option agreed with the price in its Offer and could be opened from its option URL. The bespoke canopy linked to a quotation and emitted no fixed-price Offer. |
| Page templates and editing | Article bylines distinguish a company from a person. The homepage, service, article and seller data reference the same organisation. The workshop and telephone links match the Contact page. The quotation page uses the corrected trading name. Editors can select an existing service slug and enter catalogue identifiers in the product form. |
| Operational checks | Nineteen public checks passed across pages, redirects, an uploaded image, a generated product PDF, the public API, sign-in and a missing URL. Two intermittent catalogue/PDF failures traced to the local TCP database connection. The final release uses the hosting account's verified MySQL socket for its separate live database. The same concurrent checks passed after the switch. |
| Test evidence | 736 frontend unit tests, 596 backend tests, nine production routing tests and 17 runtime tests passed. Three browser tests exercised normal product, publishing and contact workflows in an isolated database. |

A second pass compared the structured data for all 79 published products against their live catalogue records. All 79 used their canonical product address. Thirty-six had an explicit manufacturer or brand, and all five quotation-only products omitted a fixed-price offer. The selected £15 mesh filter was also verified in an interactive mobile-width browser.

A separate external request using the Googlebot user-agent string received a 200 homepage and a 403 product response. Both carried the HTTP exclusion. These were synthetic requests from outside Google's network. Only Google's own Search Console reports can confirm the last time Google crawled a URL and its recorded index status. [Google's noindex and verification guidance](https://developers.google.com/search/docs/crawling-indexing/block-indexing)

The live catalogue reconciliation updated 47 products and ten categories. The two releases applied 81 catalogue and editorial updates altogether. Both reconciliations found zero source conflicts, and repeating the final preview reported zero outstanding changes. Production holds a private database backup and a copy of the preceding release. The reviewed values, original-value guards and supporting product references are recorded in the [catalogue change file](../backend/resources/data/search-catalogue-2026-12.json).

### Product details awaiting confirmation

| Records | Information needed to finish |
|---|---|
| Sheets 64, 65 and 66 | The stock or supplier sheet identifying the grade and nominal thickness of 64 and 65, and the nominal thickness of 66. |
| Sink bowls 71 and 151 | A dimensioned drawing identifying inside size, outside size and worktop cut-out for each bowl. |
| Fans 60, 106, 128 and 132 | The model plate, article number or supplier sheet that identifies the disputed casing, temperature designation, supplied configuration or replacement part. |

Each of those nine product pages carries a visible specification note and a link to request confirmation. The three baffle filters (58, 133 and 134) and two outer-lip bowls (113 and 158) have individual merchant references. They remain separate pending confirmation that the stock and options refer to identical items. The existing slugs continue to resolve.

## Original audit and implementation brief

The findings and reproduction steps below record the site before these repairs. Use them as regression cases. The production results above give the current state.

| First change | Reproduction | Passing result |
|---|---|---|
| Repair the homepage welding link | Follow the fabrication link in the homepage welding section. It returns 404. | It goes directly to the existing fabrication service with HTTP 200. |
| Give each product one preferred public address | Open `/shop/115`. It returns 200 and declares itself canonical, while the sitemap lists a different slug for the same Helios unit. | The numerical alias leads to the product’s real slug, where the canonical, breadcrumb and Product URL agree. |
| Separate product brand from seller | Parse Product JSON-LD on a Helios page and compare it to the H1. The same discrepancy affects 37 Helios/Woods pages in the crawl. | The published manufacturer brand is backed by the product record. Midia remains identifiable as the seller. |
| Keep the publication decision intact | Read the HTTP robots header and the HTML robots tag from any catalogued page. | Both still contain `noindex, nofollow` on the live site. |

SEO here means making pages understandable and discoverable to search engines. GEO means making their facts easy for AI search services to retrieve, attribute and cite accurately when the site eventually becomes eligible. The recommendations use Google, Bing and OpenAI guidance and verified UK business records. No search-volume estimates, AI citation forecasts or private analytics are used.

## How to use this brief

1. Start with the [production results](#production-results-on-5-december-2026) for current coverage. The original [first implementation task](#first-implementation-task) and examples below can be reused as regression scenarios in isolated fixtures.
2. Make one reviewable change at a time. Link each change to a page, an existing code path and an observable result. Record which catalogue facts still need the owner's or supplier's confirmation.
3. Work through navigation and response status first, followed by product data and metadata. Add improvements to the CMS when they prevent a recurring data error.
4. Re-run the [verification procedures](#verification-procedures). Opening the site to public search is a separate future decision. The code fixes in this guide require no change to indexing, DNS, database credentials or payment mode.

| Use this section for | Jump to |
|---|---|
| Measured technical and catalogue issues | [Live-site findings](#live-site-findings) |
| Entry points, runtimes and existing tests | [Repository map](#repository-map) |
| Protecting the live and test sites during repairs | [Indexing and release boundaries](#indexing-and-release-boundaries) |
| HTTP errors, numerical aliases, links, filters and XML | [Routing and discovery](#routing-and-discovery) |
| Brand, price, stock, variants and reviews | [Product data and structured markup](#product-data-and-structured-markup) |
| Specific parts with conflicting specifications | [Catalogue repair worksheets](#catalogue-repair-worksheets) |
| Metadata, rendering, pictures and speed | [HTML and page templates](#html-and-page-templates) |
| AI answers, projects, articles and local business identity | [GEO and local identity](#geo-and-local-identity) |
| Test commands and a reusable public verification script | [Verification procedures](#verification-procedures) |
| Release order, monitoring and handoff to another coding agent | [Delivery sequence](#delivery-sequence) |
| Primary research, manufacturer references and scope | [Research sources](#research-sources) |
| Every catalogued URL with a developer check | [URL register](#url-register) |

### Reading the evidence

**Measured** means a real HTTPS GET, parsed response HTML or public catalogue record on the date above. **Code review** describes a branch in the local repository. A branch can be wrong under a simulated outage without producing a current live failure. **Proposal** means a change or a test for the implementer. The live crawl covered the sitemap and a small set of named query/alias routes. It did not test placing orders, search-engine account reports, stock at the warehouse or every possible URL.

The two earlier ecommerce SEO workbooks in the repository provide useful QA prompts. The delivered HTML now contains product headings, browse links and structured data before client-side hydration. Treat old assumptions about a client-only shop as historical. The 79 current product cards are already linked from the delivered shop HTML. Keep that capability during any pagination or performance work.

## Live-site findings

The public sitemap led to 128 distinct page URLs. On 5 December 2026 a sequence of ordinary HTTPS GET requests returned HTTP 200 for all 128. Each response contained a robots meta tag, an HTTP robots header and a canonical link. The review used the delivered HTML, including embedded JSON-LD, alongside the public catalogue. This establishes what the site served at the time of the check. An owner-verified URL Inspection report is the appropriate source for Google’s index status for a particular page. [Live sitemap](https://midiametal.com/sitemap-index.xml) · [Google URL Inspection](https://support.google.com/webmasters/answer/9012289)

| Priority | Observed on the live site | Specific change and acceptance check |
|---|---|---|
| Preserve now | All 128 pages sent `noindex, nofollow` twice, once in HTTP and once in HTML. The public robots file permits the main paths. | Keep this combination for the current brief. After any deployment, make a fresh request to the homepage, product, service and policy pages and inspect both layers. [Live robots file](https://midiametal.com/robots.txt) |
| Fix broken navigation | The homepage’s fabrication and welding link points to a URL built from a display label. Following it returned HTTP 404. The service exists at the shorter path. | Store the service slug `custom-fabrication` in the link setting, or resolve the selected service to its slug when building the link. Click the resulting homepage link and check its final destination and HTTP 200. [Working service](https://midiametal.com/services/custom-fabrication) |
| Fix preferred product URLs | A direct GET to `/shop/115` and a direct GET to its named product slug both return 200 and declare different preferred URLs for the same Helios fan. | Resolve the item first. Permanently redirect its public numeric alias when a preferred slug exists. Keep slugless legacy records and API callers functional. |
| Correct editorial settings | The article index shows “Blog edit” as its heading and title. All ten article nodes identify the business as a Person. | Correct the saved heading and represent an approved business byline as an Organization. Test a real named person independently. |
| Fix product identities | 37 products whose main heading names Helios or Woods present Midia M Metal as the product brand in JSON-LD. That puts the seller in the manufacturer’s place. | Give each affected product an authoritative brand field and keep Midia in its seller role. Test one standard Helios fan, one T120 fan, one Woods fan, one controller and one Midia-made item across the visible page and structured data. |
| Resolve material conflicts | The 304 collection’s heading says 304 while its description says 430. Three circle-finish product records disagree across their headline, specification or URL. | Identify the physical stock lines against supplier documents. Correct title, visible table, variants and category together. Preserve or redirect the existing URL only after the underlying product is identified. [304 collection](https://midiametal.com/shop/category/stainless-steel-sheets) |
| Resolve potential duplicates | Two outer-lip sink pages have the same display name and product code. Three baffle records have near-identical names, one including “(Copy)”. Two pairs of product pages share their respective rendered titles. | Compare actual options, prices, stock linkage and photographs. Different products need a visible distinguishing fact. Consolidate only records the catalogue owner confirms are the same sellable item. |
| Support purchase claims | 74 product records emit an Offer with InStock. Five quote-only pages emit no Offer. The product template uses stock fields different from the stock-tracking names in the catalogue list. | Test available, unavailable, untracked, variant and quotation states in a safe environment against the same business logic the basket uses. Keep the quotation treatment. Exact availability needs independent stock or fulfilment evidence. |
| Improve page introductions | The mesh filter product and a rimless bowl record deliver an empty meta description. A service page and the cladding products collection both use the title “Wall Cladding” with the same brand suffix. | Give the mesh filter a useful first paragraph. Confirm the bowl dimensions before drafting its snippet. Distinguish fitted wall cladding from cladding materials in the other two titles. |
| Tidy the heading hierarchy | 112 pages have one H1, 15 have two and one has seven. The seven-heading example is the Helios GBW 450/4 T120 product. | Keep the product identity as the main heading. Convert repeated product names in rich text to genuine subheadings or remove them. Check the rendered accessibility outline and title source. This makes the product page easier to navigate. |
| Align site signals | Twelve static entries have a trailing slash in the sitemap and a canonical URL without it. All returned HTML with a canonical. | Select the existing preferred form and use it in the static sitemap, navigation and structured data. Test slash variants and redirects before editing rules used by checkout or assets. |
| Give empty collections a purpose | Wheels & Castors, Commercial Kitchen Fans and the model-specific Helios GBD category have zero products assigned in the catalogue. Populated sibling routes exist for fans. | Link buyers to a real product, related populated collection or relevant enquiry. Review whether each empty URL should be retained as a useful page, merged, or kept out of the future index. |
| Confirm the public business name | Header/title copy uses “Midia M Metal”, the brand is also presented as “Midia Metal”, and the public company record is MIDIA M LTD. | Use **Midia Metal** in the drafts in this file, following the requested spelling. Use the owner-approved public name consistently in site settings, listings and schema, with the legal identity in its own field. Use the legal name where required. [Companies House](https://find-and-update.company-information.service.gov.uk/company/09100126) |

### Which search intent belongs on which page

Treat these as research hypotheses grounded in the products and work the site shows. Validate demand with owner analytics once the site becomes eligible for search.

| What a buyer types or asks | Destination | First useful answer | Evidence that belongs beside it |
|---|---|---|---|
| bespoke stainless steel fabrication London | Custom fabrication | What the workshop can make to a drawing | One photographed item and the details needed for a quote |
| commercial kitchen canopy installation | Canopy installation | What happens at the canopy and its junctions | Cooking-line gallery and a clearly defined project scope |
| commercial kitchen ventilation enquiry | Ventilation systems | What to send for a whole-system discussion | Appliance layout, route and existing equipment details |
| stainless steel wall cladding installer | Wall cladding service | Where fitted panels meet corners and openings | Hatch or column photograph and measured elevation |
| stainless steel wall panel joiner | Wall cladding shop collection | Which part is sold separately | Profile detail and a visible length choice |
| single bowl sink 400 × 400 × 300 | Matched rimless product | Published bowl dimensions and edge type | Dimensioned drawing if available and a clear measurement convention |
| double bowl sink left hand drainer | Left-hand drainer product | Which side is the draining area | Front-view photograph or labelled drawing |
| 430 brushed stainless steel 0.8 mm | Matched sheet product | Grade, finish, sheet size and nominal thickness | Specification agreed against stock record |
| Helios GBW 400/4 T120 | Exact product | The complete model suffix and manufacturer identity | Current manufacturer article reference |
| Woods PK920190 controller | Exact controller | Controller identity and what the buyer should check | Manufacturer-approved pairing reviewed for the specific motor |
| cost of a made-to-measure worktop | Existing cost article | The details that change a quotation | An anonymised dimensional example if the workshop can provide one |
| where to send a drawing in Ilford | Contact or quote page | Workshop locality and enquiry route | Published contact details and a clear description of the request |

## Repository map

Paths below are relative to the repository root so the brief can travel with the code. The public output depends on both application templates and the Hostinger live package. Testing the local development server exercises only part of that path.

| Layer | Existing entry points | Behaviour to preserve or inspect |
|---|---|---|
| Public document head | [BaseLayout.astro](../src/layouts/BaseLayout.astro), [settings.ts](../src/lib/settings.ts), [seo.ts](../src/lib/seo.ts) | Server-side title, description, canonical link, robots directive, social preview and JSON-LD. The layout fetches shared settings. SEO helpers construct individual schema objects. |
| Request and deployment | [middleware.ts](../src/middleware.ts), [server.mjs](../server.mjs), [live server](../.github/deploy/live/server.mjs), [live Astro config](../.github/deploy/live/astro.config.mjs), [live webserver template](../.github/deploy/live/web.htaccess.template), [live PHP entry](../.github/deploy/live/php-entry.php) | The live configuration serves public Astro pages on request. The webserver and Node/PHP entry points also emit headers. A local layout assertion cannot detect an overriding edge or webserver header. |
| Homepage and menus | [homepage](../src/pages/index.astro), [settings editor](../src/pages-react/admin/AdminSettings.tsx), [header](../src/islands/HeaderIsland.tsx), [footer](../src/islands/FooterIsland.tsx) | Resolving a stored label into the wrong URL can break navigation even when the destination page is healthy. Preserve ordinary anchor links in server-rendered navigation. |
| Catalogue | [shop](../src/pages/shop/index.astro), [category route](../src/pages/shop/category/%5Bslug%5D.astro), [product route](../src/pages/shop/%5Bslug%5D.astro), [product detail island](../src/islands/ProductDetailIsland.tsx) | Astro renders the initial product and list. React handles option selection, quantities, rich text and cart interaction. Inspect both the raw response and the hydrated experience. |
| Product facts and authoring | [public product controller](../backend/app/Http/Controllers/Api/ProductController.php), [Product model](../backend/app/Models/Product.php), [product editor](../src/pages-react/admin/AdminProducts.tsx), [types](../src/types/product.ts) | Distinguish legacy free-text specifications, structured commercial fields, selectable combinations, local catalogue IDs and manufacturer part numbers. |
| Availability and pricing | [stock.ts](../src/lib/stock.ts), [pricing.ts](../src/lib/pricing.ts), [variants.ts](../src/lib/variants.ts) | Reuse the stock-selection and price-resolution behaviour used in the buying flow. Include untracked stock, variants, missing prices, quantity thresholds and quote-only products. |
| Content | [blog list](../src/pages/blog/index.astro), [article](../src/pages/blog/%5Bslug%5D.astro), [service](../src/pages/services/%5Bslug%5D.astro), [project](../src/pages/portfolio/%5Bslug%5D.astro), [FAQ](../src/pages/faq.astro) | Main resource, optional neighbouring resources, CMS body, authors, images, dates, related links and the response when an upstream request fails. |
| Discovery | [Astro config](../astro.config.mjs), [dynamic sitemap](../src/pages/sitemap-content.xml.ts), [Laravel sitemap controller](../backend/app/Http/Controllers/Api/SitemapController.php), [robots file](../public/robots.txt) | Static routes and active database records have different sitemap owners. The live build has its own sitemap integration and origin. |
| Media and CMS bodies | [media.ts](../src/lib/media.ts), [product-editorial.ts](../src/lib/product-editorial.ts), [public-html.ts](../src/lib/public-html.ts), [portfolio image descriptions](../src/data/portfolio-image-alt.json) | Resolve media against the intended public origin. Existing rich-text and table paths should work for old saved layouts and new ones. |
| Regression tests | [sitemap tests](../src/lib/sitemap.test.ts), [production response tests](../tests/production-not-found.test.mjs), [public API tests](../src/lib/public-api.test.ts), [live runtime tests](../.github/deploy/live/runtime.test.mjs), [Laravel sitemap tests](../backend/tests/Feature/SitemapTest.php) | Extend an existing test near the change whenever possible. Use a fixture with the actual mixed field shapes that triggered a failure. |

## Indexing and release boundaries

### Preserve the present live state

The public domain is live. Visitors can follow shared links and Google can technically discover a URL. On all 128 verified pages the browser-facing response header and HTML head both instruct compliant crawlers to exclude the page from search. Keep Google able to fetch those public pages and observe that instruction. Blocking the whole site in `robots.txt` can prevent Google from reading the page-level directive, and a known URL can still be presented without its contents. A robots rule is also separate from authentication. [Google on blocking indexing](https://developers.google.com/search/docs/crawling-indexing/block-indexing)

The live root .htaccess template applies the HTTP rule broadly. The live Node server covers frontend responses, PHP sets the header for its entry point, the Astro middleware applies it to rendered responses, and the layout has a hard-coded robots tag. The QA runtime has its own rule. The layout interface accepts a page-level `noindex` value but currently renders the global instruction unconditionally. Passing a different prop cannot turn the public installation on or off. Document that interaction before touching head templates.

Use this acceptance matrix for work performed now. “Current” describes observed behaviour only where stated. The remaining rows are test cases for the release package. Use synthetic local account/payment fixtures where a check would otherwise touch a real session.

| Surface | Expected now | How to exercise it |
|---|---|---|
| Homepage, service, product and policy HTML | HTTP and HTML both carry noindex. Real content renders for an ordinary visitor. | Fetch representative URLs with an anonymous GET and parse the head. All 128 sitemap pages satisfied both directives in the snapshot. |
| Test site | Its independent exclusion remains enabled. Local code changes must not couple the two hosts. | Test the QA package independently, then perform a read-only GET to its homepage when checking a deployment. |
| Canonical redirects and genuine missing pages | Existing redirect targets stay on the intended host. Missing content returns the correct final HTTP status and carries the protective header. | Examine the first response without following redirects, then verify the final destination and final status. |
| Images, public product PDFs and publicly reachable API data | The current broad protective HTTP policy remains in effect. A non-HTML resource cannot supply the HTML meta instruction. | Use an already-published image or PDF URL and inspect its actual HTTP headers. Preserve correct content type. |
| Cart, login, order confirmation and account | Keep these outside the public search plan, with the appropriate personal/session handling. | Examine the checked-in route, local test response and sitemap exclusions. Use synthetic sessions and empty baskets. |
| Outages and invalid records | A temporary outage is retryable. A permanently missing record is an actual missing response. | Stub the data source, then test the release runtime against it. Avoid simulating an outage on the public host. |

For any future owner-approved search launch, make one explicit policy decision per environment and route class. A global switch defaulting to allow would be a risky migration for the two existing noindex deployments. Prefer a default that reproduces the current output when configuration is absent or invalid. Match hosts by trusted deployment configuration. A request header or URL parameter must never select a production indexing policy. Maintain the permanently excluded class for account/checkout, private document routes and failures after any future switch.

### Shared headers and cached HTML

Record headers from a real GET. A CDN can answer HEAD differently or serve a cached document from a previous release. Inspect the HTML tag as well as the response headers. If different middleware or webserver layers repeat the same exclusion, a change at one layer cannot cancel it. During fixture tests, check errors and redirects as well as a normal 200 response. Preserve `Cache-Control: no-store` for product failures and the existing shop freshness policy.

When editing the shared layout, keep social preview fields, the canonical and the robots tag in the server-rendered head. Test an initial direct request and an Astro client-side navigation between two products. The second page should have one current title, one preferred canonical, and the right product schema after navigation. Look for stale nodes that survived the transition. Those checks can run in local Playwright fixtures without changing the live server. [Google robots meta guidance](https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag)

## Routing and discovery

### Fix the stored service link

The homepage uses the setting `home_welding_service_slug` to build a service URL. The stored value observed in the resulting link is the human-readable label “Custom Metal Fabrication & Welding Services”. Percent-encoding correctly encodes spaces and the ampersand, but it still points to a nonexistent slug. The published service record already has a durable route. [Homepage](https://midiametal.com/) · [Destination](https://midiametal.com/services/custom-fabrication)

Use the service record as the source for a selectable destination in the admin editor. The option label can change independently of its stored slug. Preserve existing valid selections and map the known legacy label to the correct record. For an invalid or removed choice, a link to the services directory is better than generating the same 404 again. The editorial sentence can remain visible even if the original service has been withdrawn. Keep the quote button beside it untouched.

For the regression fixture include the current broken label, an existing valid slug, an empty value, and a service with a changed display title. Assert the resulting anchor rather than only the setting value. Test an admin save and reload for the valid selection. A synthetic record is enough for this test. There is no reason to rewrite every service slug, or change links on unrelated sites.

### Canonical product identity and old URLs

A real GET of `/shop/115` returned HTTP 200 and a self-canonical `https://midiametal.com/shop/115`. The API looks up products by ID or slug. The Astro route currently uses the requested segment for the canonical path and for its Product URL. The sitemap links the long, case-sensitive published slug for the same Helios GBW 400/4 T120 record. Two preferred addresses therefore exist for a single product. This matters even when the title and content are identical. [Numeric alias](https://midiametal.com/shop/115) · [Google canonical guidance](https://developers.google.com/search/docs/crawling-indexing/consolidate-duplicate-urls)

Resolve the record, then determine its preferred storefront URL from the saved slug. If an old numerical public route resolves to a record with a slug, return a permanent redirect to that slug before rendering. When a legacy record genuinely has no slug, keep its already-supported ID fallback. Use the same preferred URL for the canonical, breadcrumb, Product entity, shared URL, and any Offer for that same item. Maintain the API’s supported lookup behaviour for other callers. Preserve the path’s original case. Normalising every storefront URL to lower case would damage existing catalogue routes with mixed-case suffixes.

Add fixtures for an existing numeric alias, a canonical mixed-case slug, a missing ID, a slugless record, a preserved supported variation parameter and a tracking query. Verify the alias first hop with redirect following disabled, then the final 200 and self-canonical. Prevent loops when numeric-looking strings can also be legitimate slugs. Use the stored resolved record to disambiguate those cases. Keep real changes of identity or merges in a reviewed redirect list rather than guessing a successor from text similarity.

### Missing records and upstream failures

A product detail route already uses `fetchPublicJson`, a typed `PublicApiError`, settlement of primary and related requests, and a retryable 503 branch. Use this pattern when improving the service, article and project routes. Several list and detail fetches map any non-OK API result to a null record or an empty array. In that form a temporary upstream failure can look like “no products” on a 200 page or a public 404 for a real article. This risk comes from code inspection. All 128 sitemap pages were healthy during the sample. [Google guidance on HTTP errors](https://developers.google.com/search/docs/crawling-indexing/http-network-errors)

| Simulated result | Public response contract | Body and cache behaviour |
|---|---|---|
| Primary detail succeeds and related list fails | 200 on the original URL | Render the item with its normal title and main facts. Omit or degrade the optional related block. |
| Primary API explicitly returns 404 for an unpublished or missing record | Final 404 with useful navigation | Return the missing-page experience. Exclude its URL from sitemap data and structured product offers. |
| Primary API consistently times out or returns 5xx | 503 with bounded retries for anonymous reads | Give the visitor a useful retry message. Use no-store and a sensible Retry-After. Suppress data dependent on the failed request. |
| A successful category query returns zero products | 200 for an intentionally retained empty category | State its current purpose. Provide a relevant onward path. Distinguish it from a failed category/product API. |
| Primary list works and optional badges or tags fail | 200 with the verified results | Keep the product links available. Drop the optional filters until they recover. |
| Product pricing or availability is unknown during a failing request | Render only confirmed information | Omit the unverified offer data. A transient failure must not manufacture a zero price or sellable unit. |

Use a bounded retry on anonymous GETs only. In particular, keep quotation, payment, account and order submissions out of this helper. Read the existing production tests for a product that fails once, a persistent outage and optional related-data failure. Add a matching example for each changed route type. Test the first public status and response body. Looking only at an eventual redirect destination can hide a failure in the original route.

### Sitemaps, last modification and preferred paths

The main sitemap index refers to a static URL list and a live catalogue/content feed. The API feed enumerates active products, categories, posts, services and projects. The Astro endpoint checks allowed path prefixes, escapes XML values and returns a non-cacheable 503 on failure. Preserve the XML escaping and temporary failure behaviour. The base configuration and live package instantiate the Astro sitemap integration separately, so test the generated live output as well as the route unit tests. [Public sitemap index](https://midiametal.com/sitemap-index.xml) · [Google sitemap guidance](https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap)

Normalise the twelve static trailing-slash entries to the preferred form the site already advertises, retaining the slash on the origin homepage. Test the result against actual canonical tags. Confirm that each sitemap child is XML, each `loc` is an absolute same-site preferred URL, no URL appears twice, and every included content route resolves successfully. Recheck after deactivate, republish and slug change using disposable records. Separate category inclusion decisions from the `active` flag if the owner needs an active navigation page that should stay out of a future index.

The dynamic feed currently uses the record’s `updated_at` for `lastmod`. Check what advances that timestamp. A real price, factual specification, primary picture or article change may alter the public page significantly. An internal note or daily regeneration with identical output should not make every URL appear new. If a feed cannot supply a reliable date for a page class, omit the optional field for that class. A sitemap helps discovery. Its presence while the owner keeps noindex is compatible with the current setup and is not evidence of inclusion in search.

### Pagination, filters and search paths

A GET of the Woods category’s second page returned 200 and a canonical containing `?page=2`. The first category page has a real next-page anchor. A GET of the blog’s second page also kept its own page parameter. Preserve this behaviour for sequential browse pages with distinct items. The main shop returned 79 distinct product links in raw HTML. It fetches up to 500 items, initially shows 18 cards, and progressively reveals more via a button. The shop ItemList currently includes the first 50 entries, by design in the template. That cap does not mean only 50 products are linked in HTML. [Google on ecommerce pagination](https://developers.google.com/search/docs/specialty/ecommerce/pagination-and-incremental-page-loading)

| URL family | Current evidence | Implementation decision |
|---|---|---|
| `/shop` | Server output includes all 79 current product card links. | Preserve an HTML route to every published product. If the catalogue grows past the single fetch cap, provide real linked pages and test the last item. |
| `/shop/category/flakt-woods-fans?page=2` | HTTP 200 and a page-two self-canonical. | Keep a crawlable next/previous path. Ensure page two retains its identity when page one changes. Use a page number in the title if it helps a buyer distinguish results. |
| `/blog?page=2` | HTTP 200 and a page-two self-canonical. | Preserve actual article links and the return to page one. Check that the last article remains reachable without using the search box. |
| `/blog?search=fabrication` | HTTP 200 and a canonical that includes the entered search term. | Define internal search as a utility route for a future launch. Keep the useful results view for buyers and make it ineligible for indexing through the route policy. |
| `/shop?sort=…`, price bounds, stock and tag combinations | The shop processes these parameters and supplies a base shop canonical. | Group equivalent sort/tracking views correctly. Distinct search/filter versions need deliberate treatment. Avoid generating every possible combination as a public landing page. |
| Quote links containing product and chosen options | A dedicated pricing helper builds the functional quote query. | Keep the form prefill and back navigation. Prefer the stable quote landing page in discovery. Avoid including variants of a customer request in a feed or sitemap. |

Separate navigation, indexing and filtering. A shopper can still use a filter when it is absent from the sitemap. A canonical expresses a preference. An internal-search result sometimes describes a distinctly different set of items from the shop homepage. Decide intended behaviour explicitly for each class. For genuinely useful permanent collections, publish a curated category with a stable URL, visible buying information and direct internal links. Free-text queries and arbitrary numeric ranges lack that editorial ownership. [Google on faceted navigation](https://developers.google.com/search/docs/crawling-indexing/crawling-managing-faceted-navigation)

Test `page=1`, page two, zero, a negative number, non-numeric input and a page past the end. Confirm a last-page redirect or a genuine unavailable response is consistent with the site’s chosen behaviour and never loops. Repeat with filters and tracking parameters in a different order. Keep fragment IDs for scrolling out of server-side canonical identity. Exercise back/forward navigation with JavaScript enabled and browse category page two with JavaScript disabled.

## Product data and structured markup

### Give each fact one owner

The catalogue stores stock, option, product code, dimension and price information in several shapes. The public PHP list deliberately omits longer descriptions and galleries. Use the detail endpoint or server-rendered product page to inspect those. A missing description in a list response does not establish that the detail record has none. The technical defect appears where the product template makes a stronger claim than its source supports.

| Fact | Source to use | Common local failure | Passing assertion |
|---|---|---|---|
| Product name | Visible, approved catalogue identity with the buyer-relevant model, type or size | Stars, repeated words, “(Copy)” or a default option get promoted into all metadata | Page heading identifies the item. Important suffixes and handedness survive formatting. Title and buying interface describe the same item. |
| Manufacturer brand | Explicit verified public brand, or reviewed legacy mapping | A generic Midia default fills every unknown brand. A free-text heading can hold a supplier name with an unrelated value. | The fan’s brand is its verified manufacturer brand. A missing brand stays unknown. The seller can still be presented consistently. |
| Seller and fabricator | Trading entity and documented responsibility | Project fabrication language gets applied to bought-in fans and controllers | Storefront identifies the seller. Only confirmed Midia-made items say the company fabricated them. |
| Manufacturer part number | Current manufacturer reference for the exact item | Size, a finish or prose is stored under `product_code` | Publish an MPN only where a genuine reference exists. Keep the full suffix and punctuation. |
| Store SKU | Stable merchant-managed identifier for the sellable product or option | Numeric product ID is silently used without a documented SKU policy | Use an intentional shop SKU or omit it. The internal ID can remain in application URLs and database references. |
| GTIN | Exact assigned GTIN for that pack/option, when available | Model digits used as a barcode | Validate the actual identifier before including it. Products without an assigned GTIN can omit it. |
| Price and currency | Price payable for the selected item at the displayed purchase quantity, in GBP | Cheapest variant read from a formatted label becomes the exact price of a differently selected configuration | Visible item, selectable configuration, Offer URL and metadata price agree for the same condition. |
| Stock and orderability | Existing stock helper plus the merchant’s actual fulfilment promise | Unknown stock produces InStock by default | Tracked zero, tracked positive, explicitly available, untracked and unavailable variants have tested outcomes. |
| Variant identity | Persisted combination or legacy option data with a reproducible selection | Frontend selects an option, server publishes the base item or a different minimum | An independent visitor opening the linked state sees the same product and option details. |
| Shipping, VAT and returns | Current displayed terms and applicable shipping class | Freight or bespoke terms get replaced with a blanket free-delivery or returns claim | Visible terms and any machine-readable policy agree for this item and destination. No fabricated policy fields. |
| Ratings and reviews | Published genuine customer reviews of this particular item | A site-wide testimonial or invented count appears as a product review | Visible count, scope and arithmetic agree with markup. A product with no qualifying reviews has no aggregate rating. |

### Repair manufacturer and seller markup

Every one of the 79 product pages returned parseable Product JSON-LD. Of these, 76 declared Midia M Metal as the brand, two declared Fläkt Woods and one declared LONGWELL. Within the 76 there were 37 pages whose main heading identified Helios or Woods. This is a measured misattribution. The template looks only for specification keys named exactly `Manufacturer` or `Brand`, then falls back to Midia. Several real records instead have a key such as “HELIOS Brand/ Germany” with a material in its value. Mapping every field that contains the word “brand” to its value would create another bad attribution.

Prefer an explicitly stored, optional brand value that editors can verify against a supplier record. Check whether an appropriate existing field and API contract can be reused before adding one. If an additive field is necessary, support missing values on old records, return it from the public product detail endpoint, and give it a clear label in the existing product editor. A verified legacy `Manufacturer` or `Brand` value is a useful fallback. Use free-text model titles to propose a value for editorial review. An editor can then confirm it against supplier evidence. Remove the implicit brand default from **both** the route and the builder. Otherwise removing it from one caller will still advertise the seller as manufacturer.

For live example 115, the “Helios GBW 400/4 T120” name matches Helios’s own article 05772. That match is specific to this version. Keep the normal GBW 400/4 as its own record and verify the exact document for that edition. A reference for one 400 model cannot substantiate every GBW entry. Test the schema object and visible specifications side by side. [Official Helios GBW 400/4 T120 record](https://www.heliosventilatoren.de/en/products/box-fans/gigabox-t120/gbw-4004-t120-en-05772)

**Implementation example for the builder.** Apply this fragment inside the existing builder. Supply the verified value from the data layer. Make the argument optional and remove the existing Midia default before using this fragment.

```ts
const verifiedBrand = brand?.trim()
const identity = {
  "@type": "Product",
  name,
  ...(verifiedBrand ? { brand: { "@type": "Brand", name: verifiedBrand } } : {}),
}
```

The seller remains eligible to appear on a real Offer. If adopting stable entity identifiers, use the same Midia organisation ID wherever it is referenced. Keep the manufacturer, seller, service provider, article author and publisher roles distinguishable. The JSON-LD should agree with the visible page even if the crawler never executes React. [Google product markup](https://developers.google.com/search/docs/appearance/structured-data/product) · [Google structured data policies](https://developers.google.com/search/docs/appearance/structured-data/sd-policies)

### Resolve availability from the buying flow

The public catalogue listed all 79 products with product-level `track_stock` set to false. Some records also contain option-level information. The rendered site showed 74 offers marked InStock and five quote-only records without an offer. The current route checks `product.stock` and `product.in_stock`. An absent `in_stock` is unequal to false. The helper then defaults availability to InStock if a caller omits it. Neither condition expresses inventory evidence. This check does not establish how many items are physically on a shelf.

Use `getAvailableStock` to resolve the selected variant and explicit stock limits. Its null result means the application lacks an authoritative quantity through this path. The shop may legitimately sell an untracked item. Establish what its actual fulfilment policy promises before representing that state as InStock, BackOrder, PreOrder or another status. A product being orderable is a different fact from immediate warehouse availability. For unknown availability, omit the property unless the business has an explicit reliable fulfilment state. The offer’s eligibility for a particular merchant feature is secondary to accuracy.

| Fixture in the isolated test store | Expected visible behaviour and machine-readable consequence |
|---|---|
| Tracked base item with quantity 4 and no options | Buying is allowed under the existing cap. Where immediate stock is confirmed, the corresponding Offer can say InStock. |
| Tracked item with quantity 0 and no available alternative | Buying interface communicates unavailable. A retained priced offer can say OutOfStock when that reflects the page. |
| Parent quantity unknown, explicitly selected combination has quantity 0 | The selected combination’s limit wins. Its Offer must not inherit a fictitious parent InStock state. |
| Selected combination has quantity 3, parent stock is untracked | Use the recorded variant data for that selection. Verify the same selection after direct navigation when a variant URL is supported. |
| Stock is untracked and option stocks are absent | Maintain existing orderability. If fulfilment is unknown, omit a specific stock claim in markup. Test the helper’s null path. |
| Quoted bespoke item with blank price or a stored legacy zero | Render the enquiry path and suppress a purchase Offer. The five measured quote-only records already did this correctly. |
| Only a related product or an optional photo fails | Keep the primary item and its independently verified availability. Optional content cannot turn an item into OutOfStock. |

Do not change cart validation or invent inventory quantities to satisfy a validation tool. For purchase eligibility, compare the chosen offer to the manufacturer code, displayed price, option, currency and checkout flow. Supplier lead time and a product’s current stock count are separate fields. Any new catalogue value should be editable and its default safe for existing data. [Google merchant listing requirements](https://developers.google.com/search/docs/appearance/structured-data/merchant-listing)

### Price, options and the link a buyer actually opens

The listing helper `getStandardizedDisplayPrice` can choose the lowest option price, while the detail island also resolves a selected combination and quantity. The current schema path parses the formatted display price into a single Offer. That can be accurate for some products. Test the counterexample with two real selectable combinations at different prices and a default selection that is not the lowest. This is a code-level risk to verify with fixtures before making a claim about any live price.

For a single fixed-price item, use the normalised numeric unit price and the GBP currency on the same item a purchaser sees. Keep threshold prices attached to the quantity that qualifies. A discounted bulk unit price should not represent a one-unit purchase. A quote-only item cannot acquire an exact Offer just because its database stores a numeric default. An old strikethrough price is not the current sale price. Check a variant-specific price, the minimum displayed on a list, the detail’s initial choice and the state after changing the selection. Use the existing pricing helpers rather than reverse-engineering a currency string for every channel.

The snapshot contains 75 products with non-empty variants. Across all records, 65 are labelled legacy mode and 14 combination mode. Support both formats, including unselected or partially selected options. A variant family may warrant ProductGroup markup when it has genuine variations, stable family identity and URLs that can open the specified selection. Treat separate manufacturer models, rim profiles and unrelated products as separate entities. A supplier’s replacement reference, a renamed record and a selectable colour mean different things. Verify the existing variation UI can reconstruct the selected option on a direct GET before advertising a variant URL. [Google product variants](https://developers.google.com/search/docs/appearance/structured-data/product-variants)

A practical first patch can correct the identity and existing single-offer logic without introducing a product-family schema. When variant URLs do exist, give each buyer-relevant option the exact link, price and availability that the page can reproduce. If all options share one URL and cannot be opened separately, document that limitation and use a representation supported by the chosen experience. Product snippets, merchant listings and a Merchant Center feed have different eligibility rules. Validate the particular experience the team actually wants. Keep a lightweight Product entity or ordinary HTML for quote-only work without forcing merchant-listing completeness.

### SKU, review and editorial fallbacks

The product route passes `product_code`, then `sku`, then the numeric product ID to the schema builder. Thirteen measured Product nodes had an all-numeric SKU that corresponded to an ID fallback. Known `product_code` examples include “Right Drainer”, “430 Grade” and a bowl measurement. Those are useful descriptions and poor substitutes for a supplier part number. Define whether a separate merchant SKU exists and who maintains it. An existing internal ID can be a valid merchant SKU only if the shop intentionally adopts and uses that identity consistently. Do not turn it into a GTIN or MPN.

The current builder can generate AggregateRating when a rating and review count are supplied. Preserve the absence of reviews on empty products. For a fixture with two published reviews and one pending review, check that the visitor can see the same approved count and average reflected in structured data. Do not move reviews between two potentially duplicated items until their identities and customer-facing history have been reconciled. A merged display name does not prove that two review histories belong together.

Use clean plain text for the Product description in metadata. The body can retain tables, images, drawings and headings. Check that removing markup preserves measurements, multiplication signs, fractional sizes, manufacturer suffixes and orientation. Avoid using the entire trading, returns and shipping boilerplate as a product description. A parser might extract a grammatically correct sentence that tells the buyer nothing about the item. For a controller, the first distinguishing fact is its full model reference. For a double sink unit, it is often the orientation or drainer arrangement.

## Catalogue repair worksheets

Use the IDs in this section to find records in a local copy of the catalogue. In each case, preserve the original record and review history while establishing what is actually sold. Change the structured field, visible table and page metadata together. The migration or backfill should be repeatable, recognise previously corrected records and skip unrelated edits made after the review. When a proposed mapping differs from a new editor correction, report the conflict for review.

### Stainless steel sheets and joiners

| Record | Conflicting or useful evidence | Required outcome |
|---|---|---|
| [64](https://midiametal.com/shop/stainless-steel-sheet-circle-304-09-1UWo) | Title describes 430 circle-finish sheet at 0.8 mm. Specification describes 304 circle-polished sheet at 0.9 mm. | Compare the supplier or stock-line reference and the actual selectable options. Withhold both disputed attributes from newly generated claims until matched. |
| [65](https://midiametal.com/shop/stainless-steel-sheet-circle-430-08-jqpe) | Title and code suggest 304 at 0.9 mm. Specification says 430 at 0.8 mm. | Check whether records 64 and 65 have exchanged descriptions, separate products or a different cause. Confirm both stock identities before applying that diagnosis. |
| [66](https://midiametal.com/shop/stainless-steel-sheet-circle-430-l-2500mm-w-1250mm-thickness-09mm-HEE2) | Title says 0.8 mm. The specification and descriptive part of the slug say 0.9 mm. | Resolve thickness against the actual sheet. Correct public fields first. If the slug changes later, redirect its complete old mixed-case URL. |
| [62](https://midiametal.com/shop/stainless-steel-sheet-brush-430-08-irnQ), [63](https://midiametal.com/shop/stainless-steel-sheet-brush-430-09-zMQC), [67](https://midiametal.com/shop/stainless-steel-sheet-brush-304-09-SJXm) | The brushed 430 listings have different nominal thicknesses. The brushed 304 listing provides a separate reference. | Use as regression examples for preserving grade, finish, unit and decimal precision. Do not combine records simply because the sheet format is similar. |
| [96](https://midiametal.com/shop/stainless-steel-QlMn), [101](https://midiametal.com/shop/stainless-steel-sheets-various-finishes-thicknesses-Y3z8) | One page names a particular circular-finish sheet. The other is an enquiry for multiple grades, finishes and thicknesses. | Keep an exact stock line distinct from an open specification request. The latter has no exact-price Offer. |
| [50](https://midiametal.com/shop/divide-bar-srBX) | The formed divider bar is a cladding joint component with a mirrored finish. | Use the component type and shown length variation. Link to the fitting service where appropriate, while keeping the scope of the component sale clear. |

The page labelled 304 currently says 430 in its description. Have the catalogue owner confirm the intended category membership, not just replace one number in a heading. Store grade, nominal thickness, sheet dimensions and surface finish as different attributes if the existing specification model can represent them. Treat the official supplier sheet as evidence for a particular item. A general metallurgical reference can explain terminology to editors, but cannot identify which stock is in Midia’s warehouse. [Current 304 collection](https://midiametal.com/shop/category/stainless-steel-sheets) · [British Stainless Steel Association guidance](https://bssa.org.uk/bssa_articles/selection-of-stainless-steels-for-the-food-processing-industries/)

### Rimless bowls, outer-lip bowls and full sink units

Two records, [113](https://midiametal.com/shop/stainless-steel-sink-bowl-9Z8y) and [158](https://midiametal.com/shop/stainless-steel-sink-bowl-copy-g225), share “Stainless Steel Sink Bowl”, the same outer-lip code and six listed variants each. The first displayed prices and size options overlap, while their main images differ. Compare all option identities, measurements, supplier/merchant SKUs, image provenance and historical order references. If they describe different items, give each the verified differentiator, drawing and dimensions. If they are one item, keep the appropriate durable URL, maintain old order-line identifiers internally, redirect the alternate page and update navigation and the sitemap after the merge decision. Distinct photographs alone cannot settle identity.

| Record | Reproduction | Data rule |
|---|---|---|
| [71](https://midiametal.com/shop/sink-bowl-stainless-steel-w76T) | Heading gives 200 × 300 mm. The product code describes a 30 × 35 cm inner bowl. | Obtain a drawing identifying outer rim, inside bowl and cut-out. Store the measurement reference alongside the value before making a comparison. |
| [151](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-copy-LUgc) | Heading gives 200 × 250 mm. The product code describes 20 × 30 cm and a height. The meta description is empty. | Hold the conflicting dimensions. Populate the introduction and snippet with verified rim style and measurements when confirmed. |
| [156](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-7500x500mm-xh400mm-6Vlk) | Heading gives 750 × 500 × 400 mm, while the existing slug contains 7500. | Confirm dimensions and preserve old links. If a corrected slug is chosen, add a specific permanent redirect and test the old URL before removing it from the sitemap. |
| [72](https://midiametal.com/shop/sink-bowl-stainless-steel-2-kTCb), [146](https://midiametal.com/shop/stainless-steel-sink-bowl-400-400-300-mm-copy-XmD6) | Two square rimless options list different plan dimensions and the same listed height. | Verify that a search result, selected option and dimension table describe the same size, with millimetres visible. |
| [73](https://midiametal.com/shop/stainless-steel-double-bowl-sink-in-the-middle-5v6y), [74](https://midiametal.com/shop/stainless-steel-double-bowl-sink-in-left-side-OKg0), [99](https://midiametal.com/shop/heavy-duty-double-bowl-stainless-steel-sink-4A5M) | The double-drainer unit has draining areas on both ends. The left- and right-drainer units are separate choices. | Add a labelled front-view diagram or description when supported. Changes in handedness must survive product title, filters and basket confirmation. |
| [69](https://midiametal.com/shop/sink-WMQU), [70](https://midiametal.com/shop/sink-with-sliding-doors-b6x3) | The round-bowl unit lists a rear upstand and lower shelf. The quote-only cabinet has sliding doors and a draining area. | Describe the actual configuration and preserve the correct purchase/enquiry action. Reuse verified attributes rather than copying dimensions between the two. |

For bowl records, distinguish internal dimensions, external dimensions and cut-out dimensions in the data entry UI. “400 × 400” cannot reliably answer all three questions. A shopper may compare 200 mm depth against 300 mm depth even when the plan size looks the same. Keep the storage unit explicit and convert through the repository’s existing dimension logic. Do not correct numbers by multiplying them by ten until both the unit and measurement reference are verified. Preserve older records where the reference is unknown. A safe fallback can say which measurement is published and invite the buyer to check the drawing.

### Filters, fans and controllers

The baffle family includes [54](https://midiametal.com/shop/baffle-grease-filters-36dW), [58](https://midiametal.com/shop/baffle-filters-zm0Y), [133](https://midiametal.com/shop/baffle-filters-copy-czpi) and [134](https://midiametal.com/shop/baffle-filters-copy-meBa). The last three have overlapping names and one uses “(Copy)”. Their public records include the same displayed base price and a matching image filename across those three in the snapshot. Record 54 exposes named material and nominal size options. Verify the actual filter construction, dimensions, orientation, material and stock identities. Rename or consolidate only after that review. The [mesh filter](https://midiametal.com/shop/mesh-filters-R630) is separately classified and is a distinct buyer intent. Correct its blank metadata through the template and editor.

For Helios, preserve model prefixes, slash notation, phase and T120 suffix as separate identity fields where verified. The site has standard and T120 versions for GBW 355, 400, 450 and 500. Check the [standard GBW 400/4](https://midiametal.com/shop/helios-gbw-4004-400mm-insulated-gigabox-centrifugal-extract-fan-single-phase-97ny) against its own documents and the [GBW 400/4 T120](https://midiametal.com/shop/helios-gbw-4004-t120-400mm-high-temperature-gigabox-centrifugal-fan-single-phase-120c-pPMC) against the matching Helios article. Record [106](https://midiametal.com/shop/helios-gbd-63043-630mm-insulated-gigabox-centrifugal-extract-fan-3-phase-MR8S) blends model and temperature wording across its fields. Confirm the exact GBD variant before mapping manufacturer article numbers or extending a range claim. An engineering range, model and specific orderable article should remain distinguishable in search snippets.

For Woods, [104](https://midiametal.com/shop/flakt-woods-450mm-long-cased-axial-flow-fan-wj461466-GvXT) displays EJ461466 while its slug contains WJ461466. The visible name and local product code on [122](https://midiametal.com/shop/flakt-woods-wj353266-355mm-maxfan-compac-high-pressure-axial-fan-inverter-sold-separately-Thva) disagree on diameter, 355 versus 315 mm. [60](https://midiametal.com/shop/flakt-woods-W7wt) describes a long-cased unit in its heading and a short cylindrical casing in its specs. [132](https://midiametal.com/shop/flakt-woods-dx571459-560mm-long-cased-axial-flow-extract-fan-1ph-13dX) references a replacement code also present on record 60. [128](https://midiametal.com/shop/flakt-woods-63-maxfan-compac-630mm-axial-fan-fan-only-W7b1) contains unusual separators in the stored part text. Preserve the original identifiers during review. Request the exact manufacturer or supplier sheet before mapping successor parts, case length or controller pairings. The official MaXfan Compac range helps establish nomenclature but does not prove the exact fit of every part. [Woods MaXfan Compac range](https://www.woodsairmovement.com/en-gb/products/product-overview/axial-fans/maxfan-compac/)

A controller can share a brand with a fan without being a suitable pairing. For the PK920188–PK920191 series and the ME1.3–ME1.16 entries, keep the precise model and order reference. If the catalogue later supports a compatibility relation, store a verified source and identify both exact items. A “related products” block based on matching categories can remain a browse aid. Label verified compatibility explicitly only when it has been established. Avoid auto-generating wiring instructions, electrical ratings, temperature ratings or regulatory claims from a family label.

### Empty categories and overlapping names

| Category in the current catalogue | Product count | Suggested technical handling |
|---|---:|---|
| Wheels & Castors | 0 | Remove its prominence as a product destination until items are available, or give the landing page a genuine enquiry/guide route. The castors article can still be useful. |
| Commercial Kitchen Fans | 0 | If retained as a parent, render actual subcollection links such as Helios and Woods. A parent with zero directly assigned products can still be a useful hub. |
| Model-specific Helios GBD category | 0 | Compare its intent with the actual model detail page. Use an explicit mapping if the owner confirms that the category exists only for this one item. |
| Wall Cladding products | 1 | Distinguish the materials/trim page title from the fitted cladding service. Give the buyer a relevant onward link in both directions. |
| Mesh Filters | 1 | Keep a real collection when it helps buyers choose the type. Put the purchasable option details on the actual product page. |
| Canopies and Worktables | 1 each | These are quote-led products alongside installation/fabrication services. Keep descriptions and CTAs aligned with whether the buyer wants an item or a project. |

A zero count should not automatically cause a redirect. Check whether the page has active child collections, a clear enquiry purpose or an existing replacement. For a category awaiting a temporary restock, preserve legitimate existing links and explain the current state. For a retired duplicate, use the owner-approved destination and update links. Put a test fixture behind each chosen behaviour, including the case where the upstream product list failed and the count is unknown.

### Model and migration acceptance

Prefer the current specification, variant and admin editing structures where they can store a fact without ambiguity. If new fields are required, introduce them as nullable, preserve reads of old records, and implement staff validation that distinguishes unknown values from definite “no”. Only backfill a field from a mapping with known provenance. Use a sample dry run that lists IDs and intended changes, then verify counts before and after on the isolated data copy. Record the pre-change values of disputed records so a mistaken match can be reversed.

A catalogue correction should appear in the public detail API, rendered product body, relevant category and search card, selected-option price or size summary if applicable, and serialized JSON-LD. If the public slug changes, check incoming navigation, the sitemap and the old link separately. It is legitimate for an old technical slug to remain untidy when it is the established address and the displayed information is accurate. A database-wide search and replace across words, email addresses, domains or order history is unsuitable for correcting a trading name or a single model.

## HTML and page templates

### Metadata should survive sparse and rich records

Two live pages returned an empty description despite a description fallback existing in the product route. The route checks whether the original HTML string is truthy and then strips markup. Content that consists of non-text nodes or whitespace can reduce to an empty string after that check. Inspect the saved inputs for records 98 and 151 when implementing. Put the fallback decision after text extraction and trimming. Use a verified specific characteristic or a simple truthful description based on the product identity. Do not fill every sparse item with the same advertisement. [Google on snippets](https://developers.google.com/search/docs/appearance/snippet)

```ts
const extracted = stripHtml(product?.description ?? "").trim()
const pageDescription = extracted
  ? truncateText(extracted, 155)
  : `View details for ${productName} from ${siteName}.`
```

Here `siteName` means the current resolved public trading name supplied to the route. The fallback is a last resort for a genuinely sparse record. Test a raw empty string, whitespace, markup containing only an image, a useful paragraph with punctuation and a description containing a measurement. If the HTML parser used for the visible body already produces structured text, reuse its output to avoid publishing markup artefacts. Titles and snippets can be rewritten by the search engine and vary by query. Word or character caps are house-style choices, with no guaranteed display length.

The blog index currently emits “Blog edit” as both the H1 and the start of the HTML title. The source reads `blog_hero_title` for both. Correct the stored label to an accurate editorial heading such as “Commercial kitchen fabrication guides”. If independent metadata is needed later, add a page-specific title setting with fallback to the current heading and then to a sensible default. Check admin preview, first-load HTML, browser history and page two. Re-running a broad database seeder to change one CMS setting would put independent site edits at risk. [Live blog index](https://midiametal.com/blog)

The shared layout suppresses the site suffix if the supplied title already contains the string ` | `. Some manufacturer titles use a pipe between product attributes even without a site name. Decide whether the template should append a suffix to a particular long item and test that policy explicitly against Helios and Woods examples. Keep the distinguishing engineering identity first. A site-name suffix is optional. Losing `T120`, the last digit of a controller code, “left-hand drainer” or a bowl depth is more consequential. [Google on title links](https://developers.google.com/search/docs/appearance/title-link)

| Page family | Example title direction | Example description direction |
|---|---|---|
| Product with confirmed supplier identity | Helios GBW 400/4 T120 GigaBox extract fan | Identify the exact model and link the matching manufacturer reference. Let the verified product data supply price and availability. |
| Two cladding routes | Stainless steel wall cladding installation / Stainless steel cladding trims and divider bars | The service discusses fitted returns and openings. The product collection helps a buyer identify the component they can order. |
| Enquiry-only worktable | Made-to-measure stainless steel worktables | Invite dimensions, worktop layout and access details for a quotation. Quote-only markup should match the CTA. |
| Filter with sparse description | Commercial kitchen mesh filters | Show the listed size choices and explain what dimensions to check against the existing frame. |
| Two outer-lip bowl records | Resolve the underlying identity before writing two distinct titles | A unique adjective cannot distinguish products if option dimensions and records point to the same item. |
| Fabrication and ventilation articles | Describe the subject of the actual article | The welded-joints article should introduce preparation or joint considerations rather than imply emergency repairs. |

### Heading structure, specification tables and initial HTML

The standard product template generates a primary heading, and rich descriptions can include another H1. The crawl found 16 pages with multiple main-content H1s. Fifteen had two and the GBW 450/4 T120 page had seven. Preserve the meaningful document title and turn secondary rich-text headings into a consistent hierarchy. Match titles, sections and rows structurally. Applying a CSS heading size to arbitrary text cannot communicate the hierarchy to an assistive reader or cleanly distinguish answer sections.

Use the repository’s existing rich-text parsing and sanitisation flow, and preserve table cells, captions, row/column roles, accented characters, dimensions and merchant text. If an editor pastes an H1 into an already titled product description, offer an H2 as the section-level heading. For saved legacy content, a tolerant render-time normalisation can protect the page before the next edit. Avoid rewriting arbitrary content stored across every page. Test at least one legacy formatted product, one article with nested subsections and one simple text description. Inspect the first HTTP response and the hydrated DOM.

A comparison table should answer one coherent question. For a replacement bowl, list measurement reference, width, length, depth and unit. For a fabricated panel, list material only when confirmed, finish, nominal thickness and panel size. For a fan, put complete model reference ahead of verified phase and dimensions. For a controller, separate the device's own part number from any documented compatible motor. Use captions when the table would otherwise lack context. Keep the same text legible when a table scrolls on a narrow device. The buyer needs the unit and its value together.

### Images, diagrams and project evidence

Across the 128 pages, the main content contained 1,046 image instances and 57 had blank or missing alt text. This count includes repeated assets across pages. A blank description can be appropriate for a decorative image, so classify by purpose before filing a defect. Start with primary product views, a rim or cut-out diagram, orientation of drainers and project photos that supply evidence for a service page. Write enough to tell the images apart. Avoid keyword lists and claims that cannot be seen in the picture. [Google Images guidance](https://developers.google.com/search/docs/appearance/google-images)

| Asset | Information a buyer may need | Correct implementation |
|---|---|---|
| Left- and right-drainer sink pictures | Orientation as seen from the front of the unit | Use a truthful description and a labelled view where the image can be ambiguous. Preserve distinct images in the gallery. |
| Bowl dimension drawing | Which arrows refer to inside size, outer rim or cut-out | Provide the key measurements in ordinary HTML next to the image so buyers can read and copy them. |
| Helios standard/T120 product shots | A visually similar enclosure may have a different full model code | Keep the precise code in surrounding text. A generic product photo does not establish technical ratings. |
| Cooking-line canopy project | The relationship between the canopy, wall panels and arched oven opening | Describe the observed view and link the corresponding installation service. Avoid made-up client, date and capacity. |
| Secondary decorative background | Styling or repetition of information already conveyed by adjacent text | Keep the decorative alternative empty where that produces the most useful reading experience. |
| Product social preview | Correct item and accessible public image | Check the actual image dimensions. The BaseLayout currently emits 1200 × 630 for every Open Graph image, even when the chosen file varies. Supply accurate values or omit unknown values. |

Use the existing media normalisation before converting CMS paths into canonical absolute image URLs for schema and social tags. Verify local `/storage` uploads, fixed `/images` assets, missing media and accepted existing absolute images. The snapshot’s 79 product schemas did not present relative primary image URLs, so this is a regression case, not a finding that they did. Avoid substituting the site logo as a product photograph when the item image is unknown. Preserve dimensions or aspect ratio in the layout to reduce shifts. Use responsive images when they genuinely reduce bytes.

### Performance and rendering work order

The initial shop HTML includes all 79 product links and the content is server-rendered. A proposal to migrate the site to SSR would duplicate an existing capability. Measure the actual cost of returning up to 500 records, hydrating product selections, serving the hero image and rendering the first viewport. Record the network condition, device class, route and dataset. Use a product with many selectable combinations as well as the comparatively small contact page. Identical scores across those pages are an unlikely baseline.

If the hero image is the Largest Contentful Paint element, examine its declared dimensions, source sizes, transfer size and request priority before preloading more assets. Avoid making every gallery image eager. If changing a variant is slow, measure time from input to paint and inspect repeated parsing or state updates in the island before moving catalogue facts into client-side fetches. If the page shifts, test image containers, font swap, hydration and banners. Every proposed performance change should retain the no-JavaScript product heading, visible summary, working product links and enquiry path.

For field data, the good thresholds are LCP at or below 2.5 seconds, INP at or below 200 milliseconds and CLS at or below 0.1 at the 75th percentile. Measure the site before comparing it with these thresholds. Lab traces are useful when a small site lacks enough field samples. Separate mobile and desktop and record which kind of data each figure represents. Optimise measured bottlenecks and keep before/after traces with the change. [Core Web Vitals](https://web.dev/articles/vitals)

### One test per distinct public state

For each changed template capture the initial HTML head, the first meaningful heading, the main user action, and the structured node or list. Then exercise the interaction a buyer expects. For an article, follow its reference or related service. For a product, change the selected combination and verify name/price/availability remain coherent. For a category, follow the normal next-page link. For the contact page, verify the phone and email destinations match the displayed details without submitting a message.

Test mobile viewport behaviour for the widest specification table, the longest complete manufacturer reference, the quote CTA and the pagination controls. Use a keyboard to reach the primary controls. A product that becomes hard to identify when its long code wraps badly has a discovery problem even if the head is technically valid. Use the existing Astro/React structure for these improvements. No extra client-side SEO widget is needed to read the underlying data.

## GEO and local identity

### What code can actually improve

Google’s generative search features use its search index and require a page to be eligible to show a snippet. Google does not use an `llms.txt` file to improve inclusion or ranking in these experiences. A page can be technically eligible without ever being selected or cited. Midia’s current noindex decision intentionally prevents eligibility through this route. Prepare accurate source pages and test their HTML now. Treat future AI appearances as an observed outcome. [Google’s generative AI optimisation guide](https://developers.google.com/search/docs/fundamentals/ai-optimization-guide)

What a system can read is often simpler than an SEO plugin suggests. On the Helios product page, it should find one identifiable model, its manufacturer, the seller, a useful description and correctly scoped purchase information. On a wall cladding service page, it should find the work offered, the workshop identity, a photographed example and a way to request a quote. On a project page, it should be able to tell which details the photographs actually establish. These facts also help the visitor choose a product or request a quote.

Use stable section headings and place a concise answer close to the question it answers. Preserve complete model numbers, units, dimensions and material qualifiers. Link the source, model or project that supports a factual statement. Keep those passages visible to every visitor. Hidden blocks addressed to AI systems, special text shown only to bots and hundreds of near-identical question or city pages are poor implementation targets. The Google guidance explicitly discourages producing a separate page for each imagined variation of an AI query. [Google spam policies](https://developers.google.com/search/docs/essentials/spam-policies)

### Bot controls and product choices

| Service | Relevant control or signal | Decision for this repository |
|---|---|---|
| Google Search and its AI features | Content must be indexable and snippet-eligible for the relevant search experience. Robots meta and HTTP directives matter. | Keep the existing live exclusion. Do not advertise a public AI launch while it remains active. |
| ChatGPT search | OpenAI documents `OAI-SearchBot` for search crawling and distinguishes it from model-training crawling. | If the owner later wants search visibility, review this as a separate crawler policy decision. A crawler allowance is not a citation guarantee. |
| OpenAI training crawler | `GPTBot` has its own purpose and its own robots controls. | A later decision about search does not imply permission to change training preferences. Record the chosen policy independently. |
| User-initiated retrieval | OpenAI separately documents `ChatGPT-User` for user-triggered interactions. | A public page may be retrievable by someone who supplies its address. Do not treat a search exclusion as access control. |
| Bing AI results | Bing Webmaster Tools has an AI Performance report for supported experiences. | Use actual reported citations and cited URLs after a future launch. Control discovery with ordinary, accurate site publishing decisions. |
| IndexNow | A URL notification mechanism for participating search engines. Receipt does not guarantee indexing. | No notification job is needed under the current noindex decision. If introduced later, queue genuine public changes and handle updates/removals without sending private URLs. |

OpenAI documents the three crawler/user-agent roles and their different purposes. Bing describes what its own report covers and the limits of the figures. Neither source establishes visibility across every assistant. A hand-maintained public model manifest would create a second copy of rapidly changing stock and engineering facts, so this brief assigns those facts to the catalogue and canonical pages. [OpenAI crawler documentation](https://developers.openai.com/api/docs/bots) · [Bing AI Performance](https://blogs.bing.com/webmaster/2026/2/Introducing-AI-Performance-in-Bing-Webmaster-Tools-Public-Preview/) · [IndexNow FAQ](https://www.indexnow.org/faq)

### Model the organisation and the Ilford workshop

The homepage and About page each emit an Organization JSON-LD node. The site also emits a WebSite node. The commercial site identifies a workshop at Unit 8A Cromwell Centre, Ilford IG6 3UG. The official company record for MIDIA M LTD, number 09100126, gives a registered office at Unit 8D The Cromwell Centre. A registered office serves a different purpose from the public workshop address. Preserve that distinction in data, contact copy, maps, any business profile and schema. Confirm the public wording of the business park and whether customers can visit or collect before putting more precise claims on new surfaces. [Midia contact](https://midiametal.com/contact) · [Companies House record](https://find-and-update.company-information.service.gov.uk/company/09100126)

| Field | Recommendation | Regression check |
|---|---|---|
| Public trading name | Use the owner’s requested spelling “Midia Metal” in proposed public names. Audit existing “Midia M Metal” defaults, settings and saved content. Use the verified company name where a legal entity is appropriate. | A product page, homepage, footer and Organization node show the intended trading name, with no compulsory substitution in legal text or model codes. |
| Organisation ID | A stable site-based identifier such as `https://midiametal.com/#organization` can be referenced by other nodes. | The About page, seller reference, service provider and publisher agree on the same organisation. |
| Legal name | Where useful and confirmed, the legal entity is MIDIA M LTD. | The registered-office record is never copied into collection instructions by a generic address fallback. |
| Workshop | Use one source for the published workshop address and contact channels. The public contact page lists 020 8149 4417 and info@midiametal.com. | Displayed details match the phone/email destinations and the workshop location shown on the contact page. |
| Opening and collection | Store hours separately from whether visits or collection are available by appointment. | Render published hours with the correct local weekday. Confirm appointment or walk-in status with the business before making a claim. |
| Geographic services | Present Ilford/London and specific genuine work areas according to company evidence. | A project with no published location receives no fabricated town, property or map pin. |
| External profiles | Include only official profiles the company controls and verifies. | Each sameAs destination identifies this business. A similarly named firm is excluded. |

If the business qualifies for a Google Business Profile and wants to align it in a future launch, follow the real-world naming and eligibility requirements. Google describes relevance, distance and prominence as local results factors. Publishing the same fabrication paragraph for every London borough cannot create a workshop in those boroughs. Where one service area needs better evidence, use a genuine project, its approved location and what the team did there. Keep a separate field for a private job address. Only an approved public location belongs in the public API or structured data. [Business Profile naming and eligibility](https://support.google.com/business/answer/3038177) · [Google local ranking](https://support.google.com/business/answer/7091) · [Organisation structured data](https://developers.google.com/search/docs/appearance/structured-data/organization)

### Service and project templates

| Existing page | First question its HTML should answer | Evidence to expose | Useful onward route |
|---|---|---|---|
| [Custom fabrication](https://midiametal.com/services/custom-fabrication) | What can the workshop make to a supplied layout or drawing? | Verified equipment types, material/finish choices where established, and the information needed for a quotation. | A made-to-measure worktable or preparation-pass example, followed by the quote form. |
| [Ventilation systems](https://midiametal.com/services/ventilation-systems) | What information is needed to discuss a commercial kitchen ventilation project? | Appliance layout, existing equipment references, proposed route and access details the buyer can provide. | The canopy service when the overhead assembly is the relevant scope. |
| [Canopy installation](https://midiametal.com/services/canopy-installation) | Which part of the job concerns the canopy and its junctions to the room? | Photographs, room layout and what is to be supplied or fitted. Keep project-specific performance calculations out of default copy. | The cooking-line project and a scoped quotation. |
| [Wall cladding](https://midiametal.com/services/wall-cladding) | How do panels fit around openings, columns and returns? | Measured wall elevations, trim requirements and a gallery showing the junctions. | Fitted cladding project or the separately sold cladding trim. |
| [Kitchen canopy and wall cladding](https://midiametal.com/portfolio/kitchen-canopy-and-wall-cladding) | What can be seen around the serving hatch and central column? | Canopy sections, wall panels, horizontal joints, formed edges and the returns around the opening. | Cladding or canopy installation, matched to the buyer’s interest. |
| [Cooking-line canopy installation](https://midiametal.com/portfolio/cooking-line-canopy-installation) | How is the canopy arranged along this cooking line? | The continuous hood, sloping filter bank and arched oven opening visible in the gallery. | Canopy installation and the relevant ventilation enquiry. |
| [Central kitchen pass and preparation island](https://midiametal.com/portfolio/central-kitchen-pass-and-preparation-island) | What is the relationship between the service pass and the preparation surface? | Square uprights, the illuminated overhead frame, worktop joints and the view along the island. | Fabrication services and made-to-measure tables. |

The three project records did not supply a public location or project year in the reviewed catalogue. Leave those fields absent, including in JSON-LD. If a project owner later provides consented location, completion date, work scope or dimensions, add them as verified structured fields and show them visibly. Retain the difference between “shown in this project” and “available from the business”. Link to HSE guidance for UK catering ventilation context where useful. That external guidance establishes neither compliance of a particular installed system nor a rating of a catalogue fan. [UK HSE catering ventilation guidance](https://www.hse.gov.uk/pubns/cais10.htm)

### Article, FAQ and answer extraction

All ten observed BlogPosting nodes identified “Midia M Metal” as a Person. The current builder always creates a Person, and the article template defaults a missing author name to Admin. If the byline is the business, represent the business as an Organization author. If there is a real named author, use a Person with the approved byline and, if available, a real profile. Render the same attribution on the page. Keep publisher and author roles explicit. Dates must refer to the particular article. An administrative edit or template regeneration should not automatically claim a new expert review date. [Google Article structured data](https://developers.google.com/search/docs/appearance/structured-data/article)

Use the existing article routes. For the metalwork cost article, show which concrete choices change a quotation. For the replacement parts article, clarify what a buyer can identify from a manufacturer plate, photo or drawing. For bracket and frame articles, give the relevant measurements and where the drawing should identify attachment points. For the worktop article, identify what is included when supplying a cut-out or upstand dimension. For castors, distinguish the wheel from its fixing. A question can be well answered in a section of a useful article without a new URL.

Google discontinued the FAQ rich result in May 2026. The comment above `buildFaqPageJsonLd` still promises Google FAQ rich results. Update that documentation when working on the builder. Keep question-and-answer content where it helps buyers. If retaining FAQPage markup for other consumers, generate it from the visible rendered questions and answers, in order, with the same wording. Ensure accordion content is accessible and present in the initial page when it forms the answer. Measure whether people reach the right service, product or form. [Google Search documentation change log](https://developers.google.com/search/updates)

### Eight retrieval tests with expected evidence

Run these as assertions against the rendered page or as a manual review of a local build. They test the quality of the source a future assistant could cite. They are not live, vendor-wide ranking benchmarks.

| A buyer’s question | Page that should answer it | Failure condition |
|---|---|---|
| Who sells the Helios GBW 400/4 T120 and who makes it? | Exact fan page, visible model facts and Product/Offer nodes | The answer identifies Midia as the fan’s manufacturer or cites the standard GBW 400/4. |
| Which sink has a draining board on the left? | Left-hand-drainer product with a front-view description | The page names the bowl location without clarifying the drainer orientation. |
| Is this rimless bowl dimension an inside size or a cut-out? | Bowl page and its labelled dimension reference | The page asserts a cut-out size from the product title without a drawing. |
| Is a bespoke table bought at a fixed price? | Made-to-order table with a quotation action | The page or machine-readable data invents a purchase price. |
| Do you sell a cladding joiner or fit the wall panels? | Separate component and fitted service pages, linked in context | Both results have the same title and either page leaves the scope unclear. |
| Which project shows a canopy running along a cooking line? | Cooking-line canopy gallery and its text | The answer invents a customer, performance result, postcode or completion date. |
| Where can I discuss a fabrication job? | Contact and quote pages with the verified workshop details | A legal registered office is presented as the workshop or a guaranteed walk-in collection point. |
| Which controller fits a specific Woods motor? | Exact controller and verified manufacturer reference where available | The answer asserts compatibility based only on diameter, a shared brand or a product recommendation block. |

For a manually observed citation after a future search launch, record the exact question, service, date, country/language, linked URL and what the answer asserted. Repeat only when it helps distinguish a real change from normal answer variation. If an answer misattributes the manufacturer, start by checking the visible product page, schema and linked reference. Counting brand mentions without checking the claim or source can hide a serious product error.

## Verification procedures

### Checks to run during implementation

The following six existing Vitest suites ran against this working copy during research. All 96 tests passed. This baseline establishes that current pricing, stock, sitemap, public API, shop pagination and settings tests are green. The live defects described above still existed with that baseline, which is why targeted regression cases matter.

```sh
npm test -- src/lib/sitemap.test.ts src/lib/stock.test.ts src/lib/pricing.test.ts src/lib/public-api.test.ts src/lib/shop-pagination.test.ts src/lib/settings.test.ts
```

Use the repository root for frontend commands. Use the existing dedicated test database configuration for Laravel feature tests. The `backend` path is the Laravel application. Run the following checks when the changes touch the relevant code.

```sh
npm test -- src/islands/ProductDetailIsland.test.tsx src/islands/ProductDetailIsland.quantity-pricing.test.tsx src/islands/ProductDetailIsland.units.test.tsx
npm test -- src/lib/variants.test.ts src/lib/product-editorial.test.ts src/islands/ProductDescriptionLayout.test.tsx
npm run test:production
node --test .github/deploy/live/runtime.test.mjs
node --test .github/deploy/qa/runtime.test.mjs
npm run check
```

For changes to public catalogue fields or the feed, run the appropriate Laravel feature tests from the backend directory in the configured test environment.

```sh
php artisan test --filter=PublicProductResponseTest
php artisan test --filter=SitemapTest
php artisan test --filter=AdminProductValidationTest
php artisan test --filter=CheckoutStockBoundaryTest
```

For integration coverage, [product detail](../tests/product-detail.spec.ts), [shop publishing](../tests/shop-publishing.spec.ts) and [contact phone numbers](../tests/contact-phone-numbers.spec.ts) exercise genuine UI paths. Use the repository’s isolated Playwright fixtures for tests that write data or run admin publishing flows. For a production-like check of headers and canonicals, use a host configured with the live release wrapper. The development server is sufficient for local template work, but does not reproduce Hostinger’s outer HTTP rules.

### Regression scenarios by change

| Test | Arrange | Act and assert |
|---|---|---|
| Navigation | Legacy welding setting contains a label and a real service exists | Render home. The visible service anchor points to the canonical service slug and loads the intended service. Changing the displayed service name retains the destination. |
| Numeric product alias | Known product has ID 115 and a nonnumeric saved slug | Request the ID route with automatic redirects off. Then open its location. Assert a permanent redirect followed by one canonical slug, one Product URL and the expected model. |
| Slugless legacy product | Fixture has a legitimate product ID and an empty slug | Open the supported numeric fallback. Assert no loop, valid head and a consistent address across schema and links. |
| Brand | Third-party fan, verified own-brand item and an unknown brand | Assert the supplier and seller roles for each. The unknown brand must not acquire a Midia manufacturing claim. |
| Offer | Two options with different prices and stock states, plus a quote-only item | Load the page in its initial state and open the reproducible option state if supported. Compare visible price, option stock and structured offer. Verify the quote CTA and lack of exact-price Offer. |
| API degradation | Make the primary resource unavailable and then fail only a secondary request | Check 503/no-store for the failed primary and 200 with the primary content for the optional failure. A genuine missing fixture returns 404. |
| Rich-text fallback | One body contains only an image. Another includes useful text, dimensions and headings | Assert a useful nonempty description for each. Preserve units and text. The product title is the only intended main H1. |
| Blog identity | Organisation-authored post and genuine named individual author | Visible byline agrees with author name and type. Blog index heading does not contain the editorial placeholder. |
| Browse paths | Nineteen or more items in a category, two article list pages, and a filter query | Follow real HTML links. Confirm different page contents and self-canonicals on page two as appropriate. Filters retain the expected user experience. |
| Indexing | Same route shapes rendered by the live and test packages | Check HTTP and HTML noindex on the present deployment. Changing a slug, brand or title cannot lift either site’s protection. |
| Media and projects | A photo with approved descriptive text, decorative artwork and an unconfirmed project location | Render the correct image alternatives and omit unknown location data. Confirm visible captions do not overstate what the photo shows. |
| URL feed | Deactivate, republish and rename a disposable record in an isolated database | Read the API sitemap and final XML. Current active URL appears once, old alias is absent, XML parses, and the old public address follows its chosen redirect or retirement policy. |

### Example of a regression test that fails on the current builder

Place this example next to the SEO helper when implementing the brand fix. It calls the existing function and tests both unknown third-party attribution and a known brand. The first assertion is expected to fail on the audited implementation because of its default. The two cases separate a data correction from a blanket removal of every brand.

```ts
import { describe, expect, it } from "vitest"
import { buildProductJsonLd } from "./seo"

describe("product brand attribution", () => {
  const item = {
    name: "Fixture extract fan",
    url: "https://midiametal.com/shop/fixture-extract-fan",
    price: 120,
  }

  it("omits an unknown manufacturer and retains the seller", () => {
    const data = buildProductJsonLd(item)
    expect(data).not.toHaveProperty("brand")
    expect(data.offers.seller["@type"]).toBe("Organization")
  })

  it("publishes the explicitly verified manufacturer", () => {
    const data = buildProductJsonLd({ ...item, brand: "Helios" })
    expect(data.brand).toMatchObject({ "@type": "Brand", name: "Helios" })
  })
})
```

Pair this helper test with a rendered-product test. The template currently supplies its own fallback value, so a passing builder test alone will miss a route that still passes “Midia M Metal” for every unknown manufacturer. Seed the page fixture with the actual shape of an older specification object. Verify that a key named “HELIOS Brand/ Germany” with a material as its value does not make the material a brand. For an approved own-brand item, assert the explicit name survives the same path.

### Check the active rendering path before fixing a fallback

The repository also contains a [Laravel SPA fallback](../backend/app/Http/Controllers/SpaController.php), a [PHP metadata service](../backend/app/Services/SeoMetaService.php) and a [bot-content service](../backend/app/Services/BotContentService.php). The [Laravel web routes](../backend/routes/web.php) include a separate robots endpoint and sitemap route. The live webserver sends API and Sanctum routes through PHP and the storefront through the Astro/Node package. The live robots file points to `/sitemap-index.xml`. The fallback PHP robots route constructs `/sitemap.xml`. Editing only the PHP metadata service would miss the live product canonical observed in this audit.

Use the deployed request path as the deciding evidence if two source files appear to implement the same feature. For a reused Laravel fallback in a different environment, test its own outputs independently, including whether ordinary visitors and crawlers receive materially equivalent facts. The live Astro storefront already makes its principal content available to anonymous readers. Adding a user-agent-specific content injection layer to it would introduce another version of the same facts to maintain.

### Reusable read-only public verifier

The following standard-library Python program checks the **current noindex stage**. Save the block as `/tmp/midia-seo-check.py` when you want to run it. Use `python3 /tmp/midia-seo-check.py --sample 3` for a quick check or omit `--sample` to walk the public sitemaps slowly. A same-origin sitemap is required. `--origin` supports an isolated site that serves its own complete sitemap. The verifier sends only GET requests. It never signs in, submits a form or requests indexing.

**Recorded full run on 5 December 2026.** The embedded checker completed all 128 URLs with zero failures. It emitted 30 review notices covering 16 pages with multiple main H1s, two blank descriptions and twelve sitemap/canonical slash differences. The dedicated numeric-alias and broken-link probes are additional checks outside the sitemap walk.

A FAIL denotes a missing launch protection, broken page, invalid structured payload or malformed feed. REVIEW denotes an editorial or canonical discrepancy to inspect, for example the twelve trailing-slash entries. The script checks syntax and consistency. It cannot determine whether a fan’s casing is the right length or whether Google has selected a page for its index.

```python
import argparse
import json
import sys
import time
from collections import Counter
from html.parser import HTMLParser
from urllib.error import HTTPError
from urllib.parse import urljoin, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener
from xml.etree import ElementTree


class PageHead(HTMLParser):
    def __init__(self):
        super().__init__()
        self.head = False
        self.collect_title = False
        self.ld = None
        self.title_parts = []
        self.canonicals = []
        self.descriptions = []
        self.robots = []
        self.bad_json = 0
        self.inside_main = False
        self.h1 = 0

    def handle_starttag(self, tag, attrs):
        attributes = {key: value or "" for key, value in attrs}
        if tag == "head":
            self.head = True
        if tag == "main":
            self.inside_main = True
        if tag == "h1" and self.inside_main:
            self.h1 += 1
        if tag == "script" and attributes.get("type", "").lower() == "application/ld+json":
            self.ld = []
        if self.head and tag == "title":
            self.collect_title = True
        if self.head and tag == "link" and "canonical" in attributes.get("rel", "").lower().split():
            self.canonicals.append(attributes.get("href", ""))
        if self.head and tag == "meta":
            name = attributes.get("name", "").lower()
            if name == "robots":
                self.robots.append(attributes.get("content", ""))
            if name == "description":
                self.descriptions.append(attributes.get("content", ""))

    def handle_endtag(self, tag):
        if tag == "script" and self.ld is not None:
            try:
                json.loads("".join(self.ld))
            except ValueError:
                self.bad_json += 1
            self.ld = None
        if tag == "title":
            self.collect_title = False
        if tag == "head":
            self.head = False
        if tag == "main":
            self.inside_main = False

    def handle_data(self, data):
        if self.collect_title:
            self.title_parts.append(data)
        if self.ld is not None:
            self.ld.append(data)


def site_key(url):
    parts = urlsplit(url)
    return (parts.scheme.lower(), parts.netloc.lower())


class SameOrigin(HTTPRedirectHandler):
    def __init__(self, origin):
        super().__init__()
        self.site = site_key(origin)

    def redirect_request(self, request, fp, code, message, headers, newurl):
        if site_key(urljoin(request.full_url, newurl)) != self.site:
            raise ValueError("Unexpected cross-origin redirect")
        return super().redirect_request(request, fp, code, message, headers, newurl)


def robots_tokens(values):
    return {word.strip().lower() for value in values for word in value.split(",")}


def run(origin, sample):
    opener = build_opener(SameOrigin(origin))

    def get(url):
        if site_key(url) != site_key(origin):
            raise ValueError("Unexpected origin in sitemap")
        request = Request(url, headers={"User-Agent": "Midia-SEO-maintenance/1.0"})
        try:
            response = opener.open(request, timeout=20)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.geturl(), response.headers, response.read()

    seen_maps = set()
    urls = []
    pending = [urljoin(origin, "/sitemap-index.xml")]
    while pending:
        sitemap = pending.pop(0)
        if sitemap in seen_maps:
            raise ValueError("Repeated sitemap " + sitemap)
        seen_maps.add(sitemap)
        status, _, _, body = get(sitemap)
        if status != 200:
            raise ValueError(f"Sitemap {status}: {sitemap}")
        root = ElementTree.fromstring(body)
        locations = [(n.text or "").strip() for n in root.findall("./*/{*}loc")]
        for loc in locations:
            if site_key(loc) != site_key(origin):
                raise ValueError("Unexpected sitemap location " + loc)
        kind = root.tag.split("}")[-1]
        if kind == "sitemapindex":
            pending.extend(locations)
        elif kind == "urlset":
            urls.extend(locations)
        else:
            raise ValueError("Unknown sitemap document " + root.tag)

    if not urls:
        raise ValueError("Empty sitemap index")
    duplicates = [url for url, n in Counter(urls).items() if n > 1]
    failures = len(duplicates)
    for url in duplicates:
        print("FAIL duplicate sitemap URL", url)
    required = {"noindex", "nofollow"}
    unique = list(dict.fromkeys(urls))
    selected = unique[:sample] if sample else unique
    for url in selected:
        issues, notes = [], []
        try:
            status, final, headers, body = get(url)
            page = PageHead()
            page.feed(body.decode(headers.get_content_charset() or "utf-8", errors="replace"))
            page.close()
            if status != 200:
                issues.append(f"HTTP {status}")
            if final != url:
                notes.append("sitemap URL redirects")
            if not required <= robots_tokens(headers.get_all("X-Robots-Tag") or []):
                issues.append("HTTP robots protection missing")
            if not required <= robots_tokens(page.robots):
                issues.append("HTML robots protection missing")
            if len(page.canonicals) != 1 or not page.canonicals[0]:
                issues.append("expected one canonical")
            elif page.canonicals[0] != url:
                notes.append("sitemap and canonical differ")
            if not "".join(page.title_parts).strip():
                issues.append("empty title")
            if len(page.descriptions) != 1 or not page.descriptions[0].strip():
                notes.append("missing or duplicate description")
            if page.bad_json:
                issues.append("invalid JSON-LD")
            if page.h1 != 1:
                notes.append(f"{page.h1} main H1 elements")
        except (OSError, ValueError) as error:
            issues.append(str(error))
        if issues:
            failures += 1
            print("FAIL", url, " | ".join(issues))
        if notes:
            print("REVIEW", url, " | ".join(notes))
        time.sleep(0.35)
    print(f"Checked {len(selected)} of {len(unique)} URLs; {failures} failure(s).")
    return int(bool(failures))


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--origin", default="https://midiametal.com")
    parser.add_argument("--sample", type=int, default=0, help="First N URLs; zero checks the entire sitemap")
    options = parser.parse_args()
    if options.sample < 0:
        parser.error("--sample must be zero or greater")
    try:
        sys.exit(run(options.origin, options.sample))
    except (OSError, ValueError, ElementTree.ParseError) as error:
        sys.exit(f"FAIL {error}")
```

For a single production URL, compare the first and final response separately. These examples issue GET rather than relying on HEAD behaviour. Printing only the selected headers avoids mixing in session-related headers. Both examples are appropriate for read-only diagnosis.

```sh
curl --silent --show-error --dump-header - --output /dev/null 'https://midiametal.com/shop/115' | rg -i '^(HTTP/|location:|x-robots-tag:)'
curl --silent --show-error --location --output /dev/null --write-out '%{http_code} %{url_effective}\n' 'https://midiametal.com/services/custom-fabrication'
```

### Structured data, accessibility and manual review

1. Inspect the HTML delivered on a direct visit. Parse every JSON-LD script. Compare the main Product or Article to the corresponding visible heading and byline. Check the URL, brand, model, price, currency, availability and offer link where applicable.
2. After changing a selection in the browser, verify the buying interface displays a coherent option. If a shareable option URL is promised, paste it into a fresh tab without prior session state. It must recreate the expected selection.
3. Use Google’s Rich Results Test in **code input** mode on representative rendered markup while launch remains blocked. Compare supported product, merchant, article or breadcrumb diagnostics only for the features being targeted. Unknown or ineligible catalogue facts should remain absent. Google's tool tests eligibility, not appearance. [Google Rich Results Test](https://search.google.com/test/rich-results)
4. Walk through one quote-led item and one fixed-price item with JavaScript disabled for reading and with it enabled for interaction. It should be possible to identify the product and reach a sensible next step in both reading contexts. Exercise order and payment side effects only in the isolated test system.
5. On mobile, test the case with the longest title, units, model code and comparison table. A buyer must be able to distinguish the exact item and reach its useful links without using a desktop viewport.
6. Capture a small before/after example per defect. Include status, relevant head fields and the visible fact. A single passing aggregate “SEO score” cannot prove that 304 and 430 are correctly distinguished.

## Delivery sequence

### First implementation task

The following brief can be given directly to the coding agent working on the repository.

> Fix the homepage welding service link in the Midia Metal repository. Reproduce the live label-derived 404. Trace `home_welding_service_slug` from the settings UI to the anchor in `src/pages/index.astro`. Use the existing service record’s slug, support the known legacy value and preserve valid custom selections. Add a targeted regression assertion for the rendered href. Verify the service and quote links separately. Report the files changed and results. Preserve the current HTTP and HTML `noindex, nofollow` policy on both hosts. Work in the repository and isolated fixtures. Production deployment is outside this implementation task.

### Next changes in reviewable order

| Work unit | Main output | Dependency | Evidence required to close |
|---|---|---|---|
| 1. Repair service navigation and blog placeholder | Functional link resolution and the intended blog directory label | Existing settings and route inspection | Live-equivalent fixture shows correct href, heading and title. Existing valid selections still work. |
| 2. Correct numerical canonical aliases and sitemap paths | One public identity per confirmed item and consistent slash policy | Active record identity and deliberate slugless fallback | URL matrix passes for alias, current slug, page two, missing route and sitemap. |
| 3. Separate primary data failure from missing content | Correct 404/503 behaviour across affected catalogue/content templates | Existing retry helper and production-response pattern | Fixtures pass for primary fail, related fail, empty collection and real missing record. |
| 4. Correct brand and author roles | Reliable Product brand/seller and BlogPosting author/publisher | Explicit approved attribution plus compatible handling of legacy data | Representative HTML and JSON-LD agree. Known third-party products no longer default to Midia as manufacturer. |
| 5. Reconcile offer pricing, variant state and stock | One tested representation of the actual choice | Existing pricing/stock helpers and stated fulfilment rules | Fixed, varied, untracked, unavailable and quote-only fixtures pass. |
| 6. Correct records requiring proof | Reviewed sheet, bowl, filter and fan fixes with old URL handling | Supplier/owner identity confirmation | Changed IDs, original and verified values, visible result and any redirect are recorded. |
| 7. Improve content templates, authorship and image semantics | Useful main heading, snippet, evidence and navigation for each page type | Current CMS fields, figure provenance and public copy | Sparse product, long product, service, article and project page tests pass. |
| 8. Recheck the deployed output when a deployment is authorised | Independent external GETs of real release output | Code reviewed, tests passed, intended release target | Canonicals and product facts match. The current locked-site robots matrix passes. |

When handing off work unit 4, use one known misattributed Helios, one Woods, one known LONGWELL, one own-brand fabrication and one unknown-brand fixture. When handing off work unit 5, include a product whose cheapest option is different from its default. When handing off work unit 6, pass the explicit list of conflicting product IDs rather than instructions to “fix all model names”. This makes the result reviewable and avoids accidental mass changes to authoritative data.

### Future search launch, only if requested

Before any later change to indexability, decide which content classes are ready. An example scope is the canonical homepage, real services, verified catalogue, published articles and approved projects. Account, checkout, payment, order confirmations, internal search, API endpoints and private information need independent policies. Public PDFs and images have their own headers and may need separate decisions. Check where the header is set in the outer webserver, PHP, Node and Astro before designing that future release. Review Google’s current rules again on the actual launch date.

In an isolated launch-mode build, test public success, private routes, redirects, errors, printable documents and the test host. Check that cache invalidation cannot pair new HTML with the wrong header. After an expressly authorised launch, a domain owner can inspect a representative canonical URL in Search Console, check crawl and snippet eligibility, and submit the canonical sitemap if desired. Use this dated crawl as the comparison baseline. Track actual index status separately. [Google URL Inspection](https://support.google.com/webmasters/answer/9012289)

### Measuring after a future launch

| Question | Evidence | How to interpret it |
|---|---|---|
| Can search engines fetch the right page? | Server response, crawl logs, sitemap and Search Console URL Inspection | Separate discovery, fetch, chosen canonical and indexed state. A successful GET is only the fetch step. |
| Which pages earn ordinary organic visits? | Search Console page, query, click, impression and CTR data when available | Compare matched date windows and page families. Segment product-model searches from service enquiries and company-name searches. |
| Are pages included in Google generative search? | Search Console’s generative AI reports and available grouped-query insights | Use the actual report scope and dates. Group impressions and impression share are specific measures and cannot be treated as product sales or universal AI citations. |
| Which pages does Bing cite? | Bing Webmaster Tools AI Performance for the supported experiences | Track cited URLs and reported grounding-query samples. A citation is not an organic rank or a click. |
| Are visitors finding the right next action? | Consented, first-party aggregate events for product view, quote start/completion, phone-link use and checkout completion as appropriate | Distinguish fixed-price sales from enquiries. Deduplicate completions. Do not send customer names, quote drawings, email addresses or order details as event dimensions. |
| Are errors returning? | Scheduled operational checks owned by the site team or deployment acceptance output | Count broken main-content links, duplicate preferred URLs, empty descriptions, unsupported product fact mappings and failed canonical routes. |
| Has a content change improved useful outcomes? | Before/after sample from the same product or service cluster, annotated with release date | Record data availability, seasonality and other site changes. A change in a group’s reported impressions alone cannot prove cause. |

The December 2026 Search Console update describes grouped query reporting for generative AI, including impression share for a query group. Bing separately defines its AI citation figures. The denominators, services and reporting coverage differ. Keep them in separate reporting columns and preserve time ranges and property scope. At this writing, no connected owner metrics were used as evidence for traffic, rankings or citations. [Google’s December reporting update](https://developers.google.com/search/blog/2026/12/search-generative-ai-insights) · [Bing AI Performance](https://blogs.bing.com/webmaster/2026/2/Introducing-AI-Performance-in-Bing-Webmaster-Tools-Public-Preview/)

### Definition of done for the engineering work

A closed ticket should say which public discrepancy it fixed, where it was reproduced, which source owns the fact, which tests cover it and which related behaviour was preserved. For catalogue changes include the affected IDs, the authoritative data source and any legacy URL. For search infrastructure include the exact HTTP status, canonical and directives from a normal GET. For a data conflict that still needs human confirmation, leave an explicit open item instead of filling the gap with a plausible grade, size, lead time or compatibility claim.

The current end state for these repairs is a useful public website that continues to send `noindex, nofollow`. A verified supplier mapping, correct published URL, healthy status handling and coherent markup are measurable improvements before any crawler chooses to index the content. Publish readiness and actual search performance can then be assessed as distinct decisions.

## Research sources

Public sources and live responses were checked on 5 December 2026. Use the vendor documentation applicable when implementing a future search launch. The source column identifies who controls the claim. The “use at Midia” column identifies the engineering recommendation drawn from it.

| Topic and primary source | Use at Midia |
|---|---|
| [Google on preventing indexing](https://developers.google.com/search/docs/crawling-indexing/block-indexing) and [robots meta and HTTP controls](https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag) | Maintain the explicit noindex response while allowing crawlers to see it. Use response headers for files without an HTML head. |
| [Google on choosing canonical URLs](https://developers.google.com/search/docs/crawling-indexing/consolidate-duplicate-urls) | Align numeric aliases, canonical tags, preferred links and the sitemap. Test the existing mixed-case slug paths. |
| [Google on sitemap construction](https://developers.google.com/search/docs/crawling-indexing/sitemaps/build-sitemap) | Keep intended canonical URLs and meaningful lastmod values. Validate the static and dynamic XML independently. |
| [Google on HTTP and network errors](https://developers.google.com/search/docs/crawling-indexing/http-network-errors) | Distinguish missing records from temporary data-source failures. Exercise both in the release runtime. |
| [Google on ecommerce URL structure](https://developers.google.com/search/docs/specialty/ecommerce/designing-a-url-structure-for-ecommerce-sites) and [shop navigation](https://developers.google.com/search/docs/specialty/ecommerce/help-google-understand-your-ecommerce-site-structure) | Give real products and categories stable URLs and ordinary HTML links. Keep query-driven shopping utilities functional. |
| [Google on pagination and incremental loading](https://developers.google.com/search/docs/specialty/ecommerce/pagination-and-incremental-page-loading) and [faceted navigation](https://developers.google.com/search/docs/crawling-indexing/crawling-managing-faceted-navigation) | Preserve linked browse pages and define a specific policy for filters, internal search and very large catalogues. |
| [Google title links](https://developers.google.com/search/docs/appearance/title-link) and [snippets](https://developers.google.com/search/docs/appearance/snippet) | Correct the blog heading, empty descriptions and overlapping cladding titles. Keep model suffixes visible and stable. |
| [Google product structured data](https://developers.google.com/search/docs/appearance/structured-data/product), [merchant listings](https://developers.google.com/search/docs/appearance/structured-data/merchant-listing) and [product variants](https://developers.google.com/search/docs/appearance/structured-data/product-variants) | Map confirmed product identities, options and real offers. Preserve quote-only behaviour and validate the experience actually being targeted. |
| [Google structured data policies](https://developers.google.com/search/docs/appearance/structured-data/sd-policies) and [Rich Results Test](https://search.google.com/test/rich-results) | Compare markup against the actual page and test supported features. Schema validity alone does not verify an industrial specification. |
| [Google organisation markup](https://developers.google.com/search/docs/appearance/structured-data/organization), [local business markup](https://developers.google.com/search/docs/appearance/structured-data/local-business) and [article markup](https://developers.google.com/search/docs/appearance/structured-data/article) | Distinguish seller, manufacturer, workshop, registered company, article author and publisher. |
| [Google image search practices](https://developers.google.com/search/docs/appearance/google-images) and [Core Web Vitals](https://web.dev/articles/vitals) | Prioritise identifiable product photography, real dimension diagrams, accessible descriptions and measured frontend performance. |
| [Google’s generative AI guide](https://developers.google.com/search/docs/fundamentals/ai-optimization-guide), [helpful content guidance](https://developers.google.com/search/docs/fundamentals/creating-helpful-content) and [spam policies](https://developers.google.com/search/docs/essentials/spam-policies) | Put verifiable answers on the existing pages a buyer needs. Avoid manufacturing near-duplicates or treating file length as a search signal. |
| [Google documentation change log](https://developers.google.com/search/updates) | Correct the old FAQ rich-result assumption in the codebase. Check changes again when the marketing team considers a public search launch. |
| [Google Search Console generative AI insights](https://developers.google.com/search/blog/2026/12/search-generative-ai-insights) and [URL Inspection](https://support.google.com/webmasters/answer/9012289) | Distinguish an external fetch test from owner-visible indexing and reporting. Use grouped query metrics within their stated scope. |
| [Bing AI Performance](https://blogs.bing.com/webmaster/2026/2/Introducing-AI-Performance-in-Bing-Webmaster-Tools-Public-Preview/) and [IndexNow documentation](https://www.indexnow.org/faq) | Report Bing citations separately from search clicks. A change notification is an eventual publishing action, never a ranking guarantee. |
| [OpenAI crawler documentation](https://developers.openai.com/api/docs/bots) | Keep search, training and user-triggered retrieval policies distinct. |
| [Google Business Profile eligibility and naming](https://support.google.com/business/answer/3038177) and [local results factors](https://support.google.com/business/answer/7091) | Use the verified public trading identity and actual customer-facing locations. |
| [MIDIA M LTD at Companies House](https://find-and-update.company-information.service.gov.uk/company/09100126) and [Midia’s workshop contact page](https://midiametal.com/contact) | Keep the registered-office unit and the workshop unit correctly attributed. |
| [HSE catering ventilation guidance](https://www.hse.gov.uk/pubns/cais10.htm) and [British Stainless Steel Association material guidance](https://bssa.org.uk/bssa_articles/selection-of-stainless-steels-for-the-food-processing-industries/) | Explain the topic or link readers to authoritative context. Confirm actual equipment and sheet specifications independently. |
| [Helios GBW 400/4 T120 article 05772](https://www.heliosventilatoren.de/en/products/box-fans/gigabox-t120/gbw-4004-t120-en-05772) and [Woods MaXfan Compac range](https://www.woodsairmovement.com/en-gb/products/product-overview/axial-fans/maxfan-compac/) | The Helios reference is exact-model evidence. The Woods reference is range-level evidence. Maintain that distinction when populating the catalogue. |
| [Astro on on-demand rendering](https://docs.astro.build/en/guides/on-demand-rendering/) | Verify actual HTML from the live-specific Astro configuration and preserve the current server-rendered entry points. |
| [Midia sitemap](https://midiametal.com/sitemap-index.xml), [public shop](https://midiametal.com/shop), [services](https://midiametal.com/services), [articles](https://midiametal.com/blog), [projects](https://midiametal.com/portfolio) and [contact](https://midiametal.com/contact) | The page counts, product conflicts, headings, canonical differences and schema findings come from this site and the matching repository. Search-engine documentation supplies the platform guidance. |

## URL register

This register covers every page in the two sitemap files at the review date. Links use each page’s preferred canonical form. The 13 fixed pages, 19 categories, four services, three projects, ten articles and 79 product details account for all 128 URLs. Product IDs identify records in the catalogue. Counts are a snapshot of active assignments. The last column gives the implementer a concrete check to perform.

### Fixed pages

| Public page | Developer check |
|---|---|
| [Homepage](https://midiametal.com/) | Repair the welding link, check category destinations and stabilise the organisation and website identifiers. |
| [About the workshop](https://midiametal.com/about) | Use the same organisation identity and confirmed trading name as the homepage, distinguishing workshop and registered-office details. |
| [Article directory](https://midiametal.com/blog) | Replace “Blog edit”, preserve linked page two and qualify filtered internal searches in the future launch policy. |
| [Contact](https://midiametal.com/contact) | Keep workshop address, contact links and visible hours aligned. Verify unit 8A in customer directions. |
| [Cookie policy](https://midiametal.com/cookies) | Keep the page readable and the canonical stable. Maintain accurate statements about the implemented consent and measurement behaviour. |
| [Frequently asked questions](https://midiametal.com/faq) | Match the visible answers with any retained FAQ markup. Remove the outdated Google FAQ rich-result promise from code comments. |
| [Quote form](https://midiametal.com/get-a-quote) | Preserve product and option prefills while retaining one stable base landing page for discovery. Test submissions locally. |
| [Project directory](https://midiametal.com/portfolio) | Expose all three published project links in source HTML and make image captions meaningful without inventing client locations. |
| [Privacy policy](https://midiametal.com/privacy-policy) | Use the policy’s own title and canonical. Check the legal entity separately from trading-name edits. |
| [Returns and refunds](https://midiametal.com/returns-policy) | Validate policy links shown beside real offers. Do not export a blanket returns promise for bespoke products. |
| [Service directory](https://midiametal.com/services) | Link four real service slugs and keep product enquiries distinguishable from installation jobs. |
| [Shop directory](https://midiametal.com/shop) | Keep all current product hrefs discoverable. Exercise the 500-item fetch cap before relying on this pattern at larger catalogue sizes. |
| [Terms and conditions](https://midiametal.com/terms-of-service) | Retain the legal-page identity and stable links from the footer and checkout. Review legal naming separately. |

### Product categories

| Public page | Assigned products | Developer check |
|---|---:|---|
| [Wheels & Castors](https://midiametal.com/shop/category/equipment-parts) | 0 | Empty in the snapshot. Decide whether it is an enquiry or editorial destination before linking from a prominent homepage card. |
| [430 grade stainless steel sheets](https://midiametal.com/shop/category/stainless-steel-sheet-430-grade) | 5 | Reconcile mixed circle-finish records and preserve distinct thicknesses of the brushed sheets. |
| [Rimless single bowls](https://midiametal.com/shop/category/rimless-single-bowl-stainless-steel-sink) | 14 | Keep size filters and option descriptions consistent with the underlying dimension definitions. |
| [Model-named Helios GBD category](https://midiametal.com/shop/category/helios-gbd-63043-630mm-insulated-gigabox-centrifugal-extract-fan-3-phase) | 0 | Empty collection. Determine whether the exact product should be the preferred destination before redirecting. |
| [Helios extractor fans](https://midiametal.com/shop/category/helios-fan) | 11 | Link standard and T120 family members individually and avoid a category-wide technical rating. |
| [Fläkt Woods extractor fans](https://midiametal.com/shop/category/flakt-woods-fans) | 19 | Preserve the crawlable page-two path and distinctive EJ, EQ, DX and WJ model codes. |
| [Cladding products](https://midiametal.com/shop/category/wall-cladding) | 1 | Distinguish a component sale from the fitted service in metadata and contextual links. |
| [Inset sinks with outer lip](https://midiametal.com/shop/category/heavy-duty-stainless-steel-inset-sink-with-outer-lip) | 3 | Resolve potentially duplicated outer-lip products and ambiguous bowl versus rim dimensions. |
| [Inverter speed controllers](https://midiametal.com/shop/category/inverter-speed-controller-only) | 4 | Keep controllers separate from fan bundles and ground model-specific pairings in verified data. |
| [Woods electronic fan speed controllers](https://midiametal.com/shop/category/fan-speed-controller-by-woods) | 5 | Distinguish ME models by verified part reference and avoid treating the numerical suffix as evidence by itself. |
| [Mesh filter collection](https://midiametal.com/shop/category/mesh-filters) | 1 | Replace imported formatting debris with readable collection text where present. Link the mesh-filter product with a relevant description. |
| [Baffle filter collection](https://midiametal.com/shop/category/baffle-filters) | 4 | Audit the three overlapping copy records against the more detailed baffle grease-filter entry. |
| [Commercial kitchen fans](https://midiametal.com/shop/category/commercial-kitchen-fans) | 0 | Empty in the snapshot. If a hub is intended, render links to populated fan families. |
| [Stainless steel worktables](https://midiametal.com/shop/category/kitchen-worktables) | 1 | Lead the buyer to made-to-measure options and the quotation workflow. |
| [Extraction canopies](https://midiametal.com/shop/category/canopies) | 1 | Explain whether the buyer is choosing the fabricated canopy or requesting installation, with separate links. |
| [Commercial barbecue grills](https://midiametal.com/shop/category/commercial-grills) | 1 | Use the actual Mangal grill as the relevant product and keep its quotation terms intact. |
| [Commercial sinks and wash stations](https://midiametal.com/shop/category/sinks-wash-stations) | 5 | Separate complete units, left/right orientation, double drainers and cabinets from individual bowl inserts. |
| [Ventilation fans and components](https://midiametal.com/shop/category/ventilation-components) | 1 | Use the actual LONGWELL item as evidence for the present collection. Link other populated families deliberately. |
| [304-labelled stainless steel sheets](https://midiametal.com/shop/category/stainless-steel-sheets) | 3 | Fix the 304 heading and 430 body mismatch after confirming intended membership. |

### Service pages

| Public page | Developer check |
|---|---|
| [Ventilation systems](https://midiametal.com/services/ventilation-systems) | Separate the entire system enquiry from an individual replacement fan. Test a primary API outage. |
| [Canopy installation](https://midiametal.com/services/canopy-installation) | Link the cooking-line project, preserve measurement/installation scope and avoid unverified extraction performance. |
| [Wall cladding installation](https://midiametal.com/services/wall-cladding) | Distinguish the service title from the shop category. Use real images of panel returns and openings. |
| [Custom fabrication](https://midiametal.com/services/custom-fabrication) | Use this canonical destination for the homepage welding link. Expose the quote route and relevant project links. |

### Project pages

| Public page | Developer check |
|---|---|
| [Kitchen canopy and wall cladding](https://midiametal.com/portfolio/kitchen-canopy-and-wall-cladding) | Use gallery evidence about the hatch and column returns. Omit unpublished location and year. |
| [Cooking-line canopy installation](https://midiametal.com/portfolio/cooking-line-canopy-installation) | Keep the continuous canopy and arched oven view connected to the correct service. Avoid fabricated commissioning results. |
| [Central kitchen pass and preparation island](https://midiametal.com/portfolio/central-kitchen-pass-and-preparation-island) | Use the actual illuminated frame and work surface details. Link the relevant made-to-measure fabrication service. |

### Articles

| Public page | Developer check |
|---|---|
| [Bespoke stainless steel fabrication](https://midiametal.com/blog/bespoke-metal-fabrication) | Show the actual corporate or individual author and link exact workshop services. |
| [Identifying replacement parts](https://midiametal.com/blog/custom-replacement-metal-parts) | Present part number, image and measurement requirements. Link to actual products only where the identity matches. |
| [Made-to-measure worktops and sink units](https://midiametal.com/blog/made-to-measure-stainless-steel-worktops) | Distinguish cut-out, outer and internal dimensions before linking bowl options. |
| [Tables, supports and work surfaces](https://midiametal.com/blog/custom-metal-frames-shelves-table-legs) | Keep measurement and support facts in accessible HTML. Link the quotation-only table page. |
| [Castors and equipment feet](https://midiametal.com/blog/replacement-castors-equipment-legs) | Give the reader the fixing and dimension information needed for an enquiry. Avoid linking a zero-item category as if stock were available. |
| [Welded joints in kitchen fabrication](https://midiametal.com/blog/metal-welding-repairs) | Align the snippet with the published welded-joints article rather than promising an emergency repair service. |
| [Connections in stainless steel equipment](https://midiametal.com/blog/custom-metal-brackets-fixings) | Identify what members, fixing points and measurements a project brief should show. Preserve unit labels. |
| [What determines fabrication cost](https://midiametal.com/blog/bespoke-metalwork-cost) | Identify cost inputs and route the reader to a quotation. Avoid programmatic typical prices without evidence. |
| [Planning canopies and ductwork](https://midiametal.com/blog/commercial-kitchen-canopies-ductwork) | Link ventilation and canopy services with precise anchor text. Distinguish general guidance from an approved design. |
| [Preparing a fabrication brief](https://midiametal.com/blog/custom-metalwork-quote) | Use a short, usable drawing/enquiry checklist. Connect it directly to the quote page with a normal HTML anchor. |

### Cladding, sheet metal and fabrication

| ID | Product page | Developer check |
|---:|---|---|
| 50 | [Formed cladding divider bar](https://midiametal.com/shop/divide-bar-srBX) | Check the selectable length, visible profile and mirror-finish description. Link to fitting separately from the individual component. |
| 52 | [Bespoke Mangal barbecue grill](https://midiametal.com/shop/barbeque-mangal-grill-mFkd) | Preserve the quote CTA. Confirm which visible parts are supplied as one assembly before describing the canopy as a separate offer. |
| 62 | [430 brushed sheet, 0.8 mm](https://midiametal.com/shop/stainless-steel-sheet-brush-430-08-irnQ) | Keep nominal 0.8 mm distinct from ID 63. Check option text, table, units and the numeric precision in metadata. |
| 63 | [430 brushed sheet, 0.9 mm](https://midiametal.com/shop/stainless-steel-sheet-brush-430-09-zMQC) | Verify grade, finish and the 0.9 mm thickness agree across cards and product. Use ID 62 as a near-neighbour regression fixture. |
| 64 | [Circle-finish sheet, ID 64](https://midiametal.com/shop/stainless-steel-sheet-circle-304-09-1UWo) | Hold grade and thickness pending supplier proof. Heading and structured specification disagree on both. |
| 65 | [Circle-finish sheet, ID 65](https://midiametal.com/shop/stainless-steel-sheet-circle-430-08-jqpe) | Resolve the opposite 304/430 and 0.9/0.8 disagreement. Confirm physical stock before changing the paired record. |
| 66 | [Circle-finish sheet, ID 66](https://midiametal.com/shop/stainless-steel-sheet-circle-430-l-2500mm-w-1250mm-thickness-09mm-HEE2) | Compare the 0.8 mm title with the 0.9 mm specification/slug. Make any later URL correction reversible. |
| 67 | [304 brushed sheet](https://midiametal.com/shop/stainless-steel-sheet-brush-304-09-SJXm) | Keep the 304 grade and listed dimensions with the correct brushed item. Check that the category introduction no longer describes 430. |
| 96 | [430 circle-finish sheet](https://midiametal.com/shop/stainless-steel-QlMn) | Check grade, format and nominal thickness against stock before surfacing attributes in collection filters. |
| 97 | [Restaurant extraction canopy](https://midiametal.com/shop/extraction-canopie-STCK) | Exercise the quote-only path. Keep the component enquiry distinct from the installation service and a system design. |
| 101 | [Stainless steel sheets to quotation](https://midiametal.com/shop/stainless-steel-sheets-various-finishes-thicknesses-Y3z8) | Expose grade/finish/thickness as choices requiring confirmation. Maintain the enquiry path and suppress an exact Offer. |
| 127 | [Made-to-measure stainless steel tables](https://midiametal.com/shop/stainless-steel-tables-iY9C) | Quote-only fixture. Show the drawing/measurement enquiry and distinguish a custom table from a complete preparation island. |

### Sink units, inset and rimless bowls

| ID | Product page | Developer check |
|---:|---|---|
| 69 | [Round-bowl sink unit](https://midiametal.com/shop/sink-WMQU) | Expose the rear upstand and lower shelf as structured visible facts. Distinguish the complete unit from a bowl insert. |
| 70 | [Sink cabinet with sliding doors](https://midiametal.com/shop/sink-with-sliding-doors-b6x3) | Quote-only case. Cabinet doors and draining area belong to this record. No placeholder purchase price. |
| 71 | [Outer-lip bowl, ID 71](https://midiametal.com/shop/sink-bowl-stainless-steel-w76T) | Obtain the drawing for the 200 × 300 mm versus 30 × 35 cm discrepancy. Capture whether the measurement is inside or outside. |
| 72 | [Rimless bowl, 400 × 400 × 300 mm](https://midiametal.com/shop/sink-bowl-stainless-steel-2-kTCb) | Preserve the three axes and units as listed. Verify that the table does not relabel the nominal size as a cut-out. |
| 73 | [Double bowl, drainers at both ends](https://midiametal.com/shop/stainless-steel-double-bowl-sink-in-the-middle-5v6y) | Check the central bowl position and both draining areas. Neither left-only nor right-only is an equivalent variant. |
| 74 | [Double bowl, left-hand drainer](https://midiametal.com/shop/stainless-steel-double-bowl-sink-in-left-side-OKg0) | Compare the left drainer and right-side bowls with a front-view image. Verify the choice survives cart and quote links. |
| 99 | [Double bowl, right-hand drainer](https://midiametal.com/shop/heavy-duty-double-bowl-stainless-steel-sink-4A5M) | Check orientation against ID 74 and against the product picture. The words “Right Drainer” are descriptive rather than a supplier MPN. |
| 102 | [Rimless single bowl, 200 × 200 mm](https://midiametal.com/shop/rimless-single-bowl-stainless-steel-sink-QJZ2) | The title supplies two axes. Avoid deriving an unlisted depth from another square bowl. |
| 113 | [Outer-lip inset bowl, ID 113](https://midiametal.com/shop/stainless-steel-sink-bowl-9Z8y) | Compare all six options with ID 158. Establish whether one or two orderable products exist before assigning different SEO titles. |
| 146 | [Rimless bowl, 450 × 450 × 300 mm](https://midiametal.com/shop/stainless-steel-sink-bowl-400-400-300-mm-copy-XmD6) | Distinguish from the 400 square option with the same listed height. Check the width/depth labels in unit conversions. |
| 147 | [Rimless bowl, 300 × 300 × 200 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-copy-iZmU) | Confirm the square plan and listed depth. Distinguish it from the 350 square alternative without implying a cut-out. |
| 148 | [Rimless bowl, 350 × 350 × 200 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-copy-l68e) | Keep all three dimensions when shortening the title. Check against the 300 square product in comparison views. |
| 149 | [Rimless bowl, 200 × 300 × 200 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-copy-nWoM) | Check axis order on a rectangular bowl. Do not conflate it with the unresolved 200 × 250 listing. |
| 150 | [Rimless bowl, 250 × 250 × 200 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-copy-sVQo) | Retain the listed depth and square format. Compare with the two-axis 200 square record without inventing its depth. |
| 151 | [Rimless bowl, ID 151](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-copy-LUgc) | Hold size claims, reconcile heading and code, and fix the verified empty snippet. Retest rich-text fallback separately. |
| 152 | [Rimless bowl, 500 × 500 × 350 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-500x500mmx350mmh-EXPo) | Keep square dimensions distinct from the 600 × 500 option. State the measurement basis only after verification. |
| 153 | [Rimless bowl, 600 × 450 × 300 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-600x450mm-x-h300mm-vl45) | Preserve the 450 dimension and 300 listed depth. Compare against ID 154 when constructing related-item labels. |
| 154 | [Rimless bowl, 600 × 500 × 350 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-600x500mm-x-h350-mm-YA43) | Use both differing dimensions to distinguish it from the 600 × 450 bowl. Confirm the visible table and product choice. |
| 155 | [Rimless bowl, 700 × 500 × 350 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-700x500mm-x-h350mm-mSXI) | Check 700 mm remains distinguishable from the 750 mm entry. Keep the original unit alongside each displayed measurement. |
| 156 | [Rimless bowl, ID 156](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-7500x500mm-xh400mm-6Vlk) | Resolve the extra zero in the slug against the 750 mm title and drawings. Preserve the previous path if renamed. |
| 157 | [Rimless bowl, 900 × 500 × 400 mm](https://midiametal.com/shop/stainless-steel-sink-rimless-single-bowl-900x500mm-xh400mm-NX3V) | Test long rectangular sizing and 400 listed depth in a narrow viewport. Avoid implying the listed size is a fabrication cut-out. |
| 158 | [Outer-lip inset bowl, ID 158](https://midiametal.com/shop/stainless-steel-sink-bowl-copy-g225) | Compare options, images, SKU and historical order references with ID 113 before consolidating or adding a differentiating fact. |

### Filters and centrifugal fans

| ID | Product page | Developer check |
|---:|---|---|
| 54 | [Baffle grease filters](https://midiametal.com/shop/baffle-grease-filters-36dW) | Exercise nominal size and material combinations. Compare combinations with IDs 58, 133 and 134 before consolidating any product. |
| 58 | [Baffle filters](https://midiametal.com/shop/baffle-filters-zm0Y) | Audit the exact size, finish and order reference against IDs 133 and 134. The duplicate-looking title cannot establish a distinct product. |
| 98 | [Mesh filters](https://midiametal.com/shop/mesh-filters-R630) | Fill the empty meta after extracting text. Describe how to compare the listed sizes with the frame and keep mesh distinct from baffle. |
| 133 | [Baffle filters, ID 133](https://midiametal.com/shop/baffle-filters-copy-czpi) | Remove the editorial “(Copy)” only after reviewing identity. Compare the option record and image with IDs 58 and 134. |
| 134 | [Baffle filters, ID 134](https://midiametal.com/shop/baffle-filters-copy-meBa) | Resolve whether the same name, image and initial price describe another orderable option. Keep historic references if merging. |
| 59 | [LONGWELL DD7-5 EC](https://midiametal.com/shop/centrifugal-fan-d-7-J3VG) | Preserve the verified LONGWELL manufacturer field and LWDD7-5-EC model. Use as a passing brand-control fixture. |
| 100 | [Helios GBD 560/4](https://midiametal.com/shop/helios-motor-fan-sX4v) | Preserve GBD and the verified electrical variant. Correct supplier brand without copying GBW specifications. |
| 106 | [Helios GBD 630/4/3](https://midiametal.com/shop/helios-gbd-63043-630mm-insulated-gigabox-centrifugal-extract-fan-3-phase-MR8S) | Confirm the exact GBD/T120 article before attaching temperature or supplier document fields. Reconcile the empty model-named category. |
| 107 | [Helios GBW560/4](https://midiametal.com/shop/helios-gbw5604-560mm-insulated-gigabox-centrifugal-extract-fan-single-phase-AH3P) | Check single-phase identity and GBW prefix. Keep the GBD 560 listing as a different model. |
| 108 | [Helios GBW 500/4](https://midiametal.com/shop/helios-gbw-5004-500mm-insulated-gigabox-centrifugal-extract-fan-single-phase-VLya) | Do not transfer the T120 designation from ID 117. Compare the two canonical URLs and manufacturer references. |
| 109 | [Helios GBW 355/4](https://midiametal.com/shop/helios-gbw-3554-355mm-insulated-gigabox-centrifugal-extract-fan-single-phase-wj9i) | Preserve the standard model identity and distinguish from ID 114. Verify the code remains readable after title cleanup. |
| 110 | [Helios GBW 400/4](https://midiametal.com/shop/helios-gbw-4004-400mm-insulated-gigabox-centrifugal-extract-fan-single-phase-97ny) | Use the standard version as the counterexample to ID 115. Its evidence and document must match the standard model. |
| 111 | [Helios GBW 450/4](https://midiametal.com/shop/helios-gbw-4504-gigabox-centrifugal-extract-fan-single-phase-1ph-wyST) | Keep the base 450/4 separate from the T120 page with repeated headings. Inspect seller and brand in both outputs. |
| 114 | [Helios GBW355/4 T120](https://midiametal.com/shop/helios-gbw3554-t120-high-temperature-gigabox-centrifugal-fan-single-phase-uxtB) | Preserve the T120 suffix in page heading and brand metadata. Use a variant-specific confirmation for temperature claims. |
| 115 | [Helios GBW 400/4 T120](https://midiametal.com/shop/helios-gbw-4004-t120-400mm-high-temperature-gigabox-centrifugal-fan-single-phase-120c-pPMC) | Core fixture for the numeric canonical alias, Helios manufacturer and exact reference 05772. Keep separate from ID 110. |
| 116 | [Helios GBW 450/4 T120](https://midiametal.com/shop/helios-gbw-4504-t120-450mm-single-phase-high-temperature-insulated-gigabox-centrifugal-fan-SqoV) | Reduce the seven main H1 elements to a clear product heading and proper subsections while retaining genuine technical content. |
| 117 | [Helios GBW 500/4 T120](https://midiametal.com/shop/helios-gbw-5004-t120-500mm-single-phase-high-temperature-insulated-gigabox-centrifugal-fan-dus1) | Compare the full model designation with the standard 500/4. Check that a shared family image does not imply identical ratings. |

### Woods axial fans

| ID | Product page | Developer check |
|---:|---|---|
| 60 | [Woods WX571459](https://midiametal.com/shop/flakt-woods-W7wt) | Hold long/short casing text until checked against the exact model. Reconcile the successor-code claim on ID 132. |
| 61 | [Woods DX641453](https://midiametal.com/shop/flakt-woods-maxfan-high-pressure-long-cased-2-C4zg) | Preserve the DX suffix and the separately listed 630 mm identity. Avoid aggregating with the EQ-series product of similar size. |
| 103 | [Woods EJ511466](https://midiametal.com/shop/flakt-woods-500mm-heavy-duty-long-cased-axial-extract-fan-bXgc) | Use the full EJ reference and long-cased family. Keep distinct from EQ511467 even when nominal diameter is alike. |
| 104 | [Woods EJ461466](https://midiametal.com/shop/flakt-woods-450mm-long-cased-axial-flow-fan-wj461466-GvXT) | Resolve the EJ/WJ difference between visible identity and slug. Keep an old address working after a confirmed change. |
| 105 | [Woods EJ411452](https://midiametal.com/shop/flakt-woods-400mm-long-cased-axial-extract-fan-single-phase-r4A9) | Check the complete part number in a long title and readable single-phase wording. Preserve the EJ prefix in any normalised display. |
| 118 | [Woods EQ511467](https://midiametal.com/shop/flakt-woods-50jm-maxfan-500mm-high-pressure-long-cased-axial-fan-single-phase-2e2J) | Keep EQ511467 separate from EJ511466. Verify full suffix, brand and any pressure claims against the exact supplier record. |
| 119 | [Woods EQ571460](https://midiametal.com/shop/flakt-woods-maxfan-560mm-high-pressure-long-cased-axial-extract-fan-single-phase-eq571460-Yigs) | Ensure the EQ model can be found by its exact reference. Cross-links to similar 560 mm items must not claim interchangeability. |
| 120 | [Woods EQ641406](https://midiametal.com/shop/flakt-woods-eq641406-630mm-maxfan-high-pressure-long-cased-axial-extract-fan-single-phase-CIbs) | Remove duplicated model text in the title only after preserving a complete reference. Distinguish from DX641453. |
| 121 | [Woods WJ313266](https://midiametal.com/shop/flakt-woods-wj313266-315mm-maxfan-compac-high-pressure-axial-extract-fan-fan-only-bMJ3) | Keep the fan-only sale explicit where supported. A controller link is an enquiry/browse path unless exact compatibility is verified. |
| 122 | [Woods WJ353266](https://midiametal.com/shop/flakt-woods-wj353266-355mm-maxfan-compac-high-pressure-axial-fan-inverter-sold-separately-Thva) | Hold diameter pending clarification of 355 versus 315 mm. Retain the WJ353266 reference for customer enquiries. |
| 123 | [Woods WJ413456 F](https://midiametal.com/shop/flakt-woods-wj413456-f-400mm-maxfan-compac-high-pressure-axial-extract-fan-wj413456-Bfpr) | Confirm whether the suffix F is part of the exact orderable reference. Preserve it alongside the series model where appropriate. |
| 124 | [Woods WJ463266](https://midiametal.com/shop/flakt-woods-wj463266-45-maxfan-compac-450mm-high-pressure-axial-fan-fan-only-wj463266-4EvI) | Keep WJ and casing terminology in the product identity. Confirm what is included before advertising any controller bundle. |
| 125 | [Woods WJ513255 F](https://midiametal.com/shop/lakt-woods-maxfan-compac-500mm-short-cased-axial-fan-wj513255-f-fan-only-TsF5) | Short-cased entry. Compare with the long-cased WJ513266 listing and confirm controller pairing from a specific source. |
| 126 | [Woods WJ563236F](https://midiametal.com/shop/flakt-woods-wj563236f-560mm-maxfan-compac-high-pressure-axial-extract-fan-fan-only-4FiM) | Preserve the terminal F where verified. Compare model-specific details before reusing text from another 560 mm fan. |
| 128 | [Woods 63 MaXfan Compac](https://midiametal.com/shop/flakt-woods-63-maxfan-compac-630mm-axial-fan-fan-only-W7b1) | Check the original supplier reference behind the malformed separators. Avoid publishing the whole free-text code as an MPN. |
| 129 | [Woods WJ513266](https://midiametal.com/shop/flakt-woods-50-maxfan-compac-500mm-long-cased-fan-only-wj513266-a40p) | Keep the long casing distinct from the WJ513255 F short casing. Remove formatting debris in the public title. |
| 130 | [Woods EJ321460](https://midiametal.com/shop/flakt-woods-31jm-315mm-long-cased-axial-flow-extract-fan-1ph-ej321460-tUQp) | Keep 31JM and the exact EJ reference together. Verify the electrical description on this model before reusing it in filters. |
| 131 | [Woods EJ361460](https://midiametal.com/shop/flakt-woods-ej361460-35jm1645221ph-long-cased-axial-flow-extract-fan-DyHr) | Preserve legible model segments, including the slash-separated designation. Do not strip meaningful separators with marketing punctuation. |
| 132 | [Woods DX571459](https://midiametal.com/shop/flakt-woods-dx571459-560mm-long-cased-axial-flow-extract-fan-1ph-13dX) | Validate any claimed successor WX571459 and the casing data on ID 60. Link successor records only with supporting evidence. |

### Woods speed controllers

| ID | Product page | Developer check |
|---:|---|---|
| 137 | [Woods PK920188 inverter controller](https://midiametal.com/shop/pk920188-inverter-fan-speed-controller-1ph-to-3ph-flakt-woods-Gj11) | Identify this as a controller sold separately where supported. Make its own reference searchable and keep motor pairing evidence separate. |
| 138 | [Woods PK920189 inverter controller](https://midiametal.com/shop/pk920189-flakt-woods-inverter-speed-controller-1phase-to-3phase-pZwK) | Distinguish the 189 reference from the 188 and 190 alternatives. Check the exact rating before displaying electrical attributes. |
| 139 | [Woods PK920190 inverter controller](https://midiametal.com/shop/pk920190-flakt-woods-inverter-speed-controller-1ph-to-3ph-wj513255-ej513255-TfJN) | Verify any WJ513255/EJ513255 compatibility text against exact model documentation. A family association is insufficient. |
| 140 | [Woods PK920191 inverter controller](https://midiametal.com/shop/pk920191-flakt-woods-inverter-speed-controller-1ph-to-3ph-wj-ej-maxfan-series-ddh8) | Confirm which WJ and EJ items are supported. Keep family-level enquiry language until a specific pairing is documented. |
| 141 | [Woods ME1.3 EA901158](https://midiametal.com/shop/flakt-woods-me13-fan-speed-controller-ea901158-GNFK) | Check the electronic controller series and article reference. Avoid deriving a current rating solely from the model string. |
| 142 | [Woods ME1.6 EA901159](https://midiametal.com/shop/flakt-woods-me16-electronic-fan-speed-controller-6-amp-ea901159-6PiK) | Keep the part number linked to the published rated variant. Use distinct visual and textual identification from the ME1.3. |
| 143 | [Woods ME1.10 EA901160](https://midiametal.com/shop/flakt-woods-me110-electronic-fan-speed-controller-10a-ea901160-da410323-wbVd) | Review whether DA410323 is an alternative, historical or equivalent number. Present the relationship accurately if confirmed. |
| 144 | [Woods ME1.12 EA901161](https://midiametal.com/shop/flakt-woods-me112-electronic-fan-speed-controller-12a-ea901161-sSLO) | Keep the correct article reference and distinguish its rating from the neighbouring 10 and 16 entries. |
| 145 | [Woods ME1.16 EA901162](https://midiametal.com/shop/flakt-woods-me116-electronic-fan-speed-controller-16a-240v-imev) | Confirm the public rating and supply specifications for the exact part. Do not infer the correct fan pairing from the rating. |
