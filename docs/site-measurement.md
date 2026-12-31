# Public site measurement

This QA change prepares a GA4 event bridge. **Collection is off.** The code contains no provider account, script loader, direct network transport or backlog. Tests use a local spy. No dashboard, attributed traffic, paid purchase or revenue data is available from this change.

## Before enabling a future live build

1. Confirm the destination property, the consent wording and the current site notices. Leave `PUBLIC_SITE_ANALYTICS` and `PUBLIC_GA4_MEASUREMENT_ID` unset until an approved integration is ready. Never put credentials or API secrets in public variables.
2. Connect a separately reviewed, consent-aware Google tag. Require the same public page and consent gates for loading, revocation and any cross-tab storage changes. Handle the provider's own storage on withdrawal. Review the actual browser requests for automatic identifiers and URL leakage across Astro transitions. A global script loaded on every route would bypass these safeguards.
3. Configure manual page views using `send_page_view: false` and disable Enhanced Measurement history, form and other automatic collection for this integration. See [GA4 page views](https://developers.google.com/analytics/devguides/collection/ga4/views) and [Google tag commands](https://developers.google.com/tag-platform/gtagjs/reference). Expose the configured `window.gtag` only when ready. If ready after hydration, dispatch `window.dispatchEvent(new Event("midia:analytics-ready"))` for the current public page. Earlier actions are discarded.
4. Use `PUBLIC_SITE_ANALYTICS=enabled` and the verified public GA4 measurement ID in `PUBLIC_GA4_MEASUREMENT_ID` at production build time. Both are required along with a production build and the exact origin `https://midiametal.com`. Removing the flag and rebuilding disables this bridge. Keep any separate tag loader behind the same switch.
5. Check the network with a mock destination first. Cover decline, a return visit with Shopping consent only, consent to analytics only, withdrawal, direct loads, Astro navigation and a public-to-private transition. Confirm a single event per tested action and no private page requests. Never submit a real order for this test.

## What the events mean

| Event | Trigger | Reporting use |
| --- | --- | --- |
| `page_view` | First eligible view of each Astro main element | Split by `page_type` and public canonical path. Product views use `page_type=product`. |
| `lead_start` | First input on each marked form after consent | Compare form starts with accepted requests by `lead_type`. |
| `generate_lead` | Quote or contact API returns success | Count accepted requests by `lead_type` of quote or contact. Reconcile qualified enquiries separately. |
| `phone_click` | Tap or click on a telephone link | Report as intent. Call completion is unknown. |
| `select_item` | Product link in the sheet or baffle filter guide | Compare `sheet_guide` and `filter_guide` by product ID. |
| `add_to_cart` | Successful product detail basket addition | Numeric product ID and quantity only. Includes a successful Buy now addition. |

The bridge checks a separate `midia_analytics_v1` choice on each dispatch. Existing Shopping preferences keep their original scope. Existing visitors can opt in from Cookie settings. The bridge supplies a matching public canonical path, fixed page type as the title and an empty referrer. It excludes free text, form values, upload details, contact numbers, query strings, fragments, click IDs, checkout, private pages and order references. Cross-channel attribution is limited. Compare search landing pages with Search Console independently.

Do not treat a thank-you page view as payment evidence. Paid purchases and refunds require a separate server-side reconciliation design with consent, an authoritative transaction state and duplicate protection. Check the existing Shopping purchase import before introducing another sales conversion.
