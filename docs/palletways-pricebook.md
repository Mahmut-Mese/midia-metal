# Palletways checkout tariff

The owner confirmed on **4 December 2026** that the recently supplied V4 D72 D11 J25 prices remain current and approved using the pricebook. Palletways has explicitly confirmed that its API supplies no prices. FedEx and DPD retain their API-price requirement.

`backend/resources/shipping/palletways/v4-j25.json` contains all 432 prices (36 zones × 6 pallet classes × 2 services) and 234 postcode rules extracted from the supplied tariff and zone PDFs. Source filenames and SHA-256 hashes identify the exact documents. Values are integer pence excluding VAT; the private backend resource is not a frontend asset.

## Checkout policy

- Offer standard Economy B/B and Premium A/A only when the Palletways availability API confirms that exact service group and surcharge code. Other timed, AM/PM, Saturday and book-in services need a manual quote; they are not silently substituted.
- Use the smallest class fitting the packed height, weight and base, allowing rotation of the base only. One product unit uses one pallet; there is no guessed pallet consolidation.
- Enforce the owner's 750 kg limit. Current API documentation calls this the tail-lift **consignment** limit, so the total across the Palletways group must also be at most 750 kg. The largest priced base is 120 × 120 cm and height 220 cm. XL loads require a quote.
- The supplied rate sheet says 120 cm for a half pallet, but the current API specifies 110 cm. Use the stricter 110 cm; a taller load moves to an eligible Euro Light or Light class.
- Add the configured pallet tare (default 20 kg) and pallet height (default 15 cm) to product measurements plus ordinary wrapping/padding. These are merchant packing allowances, not claimed carrier measurements. Configure them to match the warehouse's actual pallets. Missing product measurements prevent an online pallet quote.
- Include the supplied £5 tail-lift fee for **each pallet** in both standard services. Delivery is kerbside; checkout explains the hard-surface and access requirements.
- **Use the approved tariff for eligible orders.** With no fuel terms configured, checkout charges the applicable postcode, pallet and service rate plus the tail-lift fee and VAT. The separate customer fuel charge is £0.
- The supplied surcharge sheet describes an AA-based fuel tracker available on request. The documents leave open whether the depot will invoice an additional amount. The £0 above describes Midia’s customer price.
- To apply a confirmed fuel percentage, select the base specified by the depot. `base_carriage` applies to the tariff alone. `carriage_and_tail_lift` also includes the tail-lift fee. Both bases include any CAZ amount already in the selected tariff. Round the fuel adjustment to pence before adding VAT. If an explicitly configured policy is incomplete, invalid, future-dated or expired, checkout offers **Request a delivery quote** until the configuration is reviewed.
- Apply the storefront's existing 20% VAT exactly once to carriage plus fees. Quote metadata retains base carriage, tail-lift, fuel, net amount and VAT.
- CAZ postcode zones already contain their higher supplied rate; no second CAZ fee is added.
- Require a manual quote for ambiguous CB2/CB3, Scilly TR21–TR25, every zone marked POA (17, 18, 20–26), unmatched postcodes, non-GB destinations and excessive loads. Never choose the cheaper overlapping zone.
- Quotes remain bound to the address, server-side basket, account, tariff and pricing settings. Changing tariff/fuel/packing or reaching the fuel expiry date prevents a new payment intent using the old quote. An existing intent's authenticated server-issued shipping price remains available to complete that same checkout, with basket, address, account and Stripe amount/status validation still enforced. This prevents a payment completing across midnight from becoming an unrecorded order. Paid orders retain their selected price; booking, label retrieval and tracking are not blocked by later fuel expiry. Effective dates are inclusive calendar dates in Europe/London.

## Account configuration

Keep API keys in the private QA environment only. Use the supplied **test account** on `test.midiametal.com`; never put the live key there or in Git/browser code.

```dotenv
PALLETWAYS_BASE_URL=https://api.palletways.com
PALLETWAYS_PRICEBOOK_ENABLED=true
# Leave the fuel settings blank to use the approved tariff with £0 additional fuel.
PALLETWAYS_FUEL_MODE=
PALLETWAYS_FUEL_PERCENT=
PALLETWAYS_FUEL_BASIS=
PALLETWAYS_FUEL_VALID_FROM=
PALLETWAYS_FUEL_VALID_UNTIL=
PALLETWAYS_FUEL_SOURCE=
PALLETWAYS_PALLET_TARE_KG=20
PALLETWAYS_PALLET_HEIGHT_CM=15
PALLETWAYS_BOOKING_ENABLED=true
PALLETWAYS_CONFIRM_BOOKINGS=false
```

`PALLETWAYS_API_KEY` and the account identity must be set separately. Pricing requires successful service availability, so wrong/missing credentials cannot leave a payable but unavailable option. DPD failure still blocks an incomplete mixed basket.

Leaving all six fuel fields blank uses the approved tariff. A legacy `PALLETWAYS_FUEL_PERCENT=0` with the other five fields blank gives the same customer price.

To add an agreed fuel adjustment, set `percentage`, the numeric percentage, the applicable base, the inclusive date range in `YYYY-MM-DD` format and a private reference to the depot’s terms. Use `included` with percentage `0`, dates and a reference if the depot explicitly confirms fuel is included. Quotes retain the effective pricing settings and a fingerprint. The source text stays private. After changing the environment on QA, rebuild Laravel’s config cache using the guarded QA procedure.

An existing Stripe checkout retains its authenticated shipping price for the payment context’s seven-day lifetime, including accepted bank-transfer orders. New payment intents use the current customer pricing policy. Product pricing, stock, address, parcel plan, carrier account and Stripe amount/status checks remain in force.

## Booking and acceptance

Only delivery consignments (`Type=D`) are generated. Admin booking sends the documented form POST with JSON in `data` and `commit=true`. With the QA confirmation flag false, `Confirm=no` creates a **portal draft**, not a job sent to the depot. Admin displays this distinction. No carrier notification subscriptions or collections are created implicitly.

Before submission, validate the selected billing units and service against the stored parcel plan, and recheck service availability. Persist a unique reference before the POST and the returned Pallet Connect response ID before label retrieval. Explicit format/validation rejection permits a corrected retry; a timeout, malformed response or unmatched acknowledgement requires reconciliation and cannot automatically create a duplicate job. Retrying a confirmed booking only retrieves documents.

Labels use the Pallet Connect response ID and are saved privately. Palletways must enable thermal printing on the account; the API supports its thermal media, not arbitrary A4 labels. The admin PDF review notice remains because the carrier can return an error inside a PDF. Tracking resolves the separate tracking ID via `constatusbyid`, then fetches `getNotes/trackingid`; IDs remain strings to preserve precision. Unknown status codes retain the existing state until a depot-approved status map is configured.

Validation-only checks use `commit=false`, regardless of the manifest's confirmation flag:

```sh
php artisan shipping:check-carrier palletways --postcode="IG6 3UG" --product=PRODUCT_ID
php artisan shipping:check-carrier palletways --postcode="IG6 3UG" --manifest=/private/path/test-manifest.json
```

Automated backend tests cover source amounts, postcode edge cases, class boundaries, combined weight, both fuel bases, VAT rounding, explicit included/zero terms, expiry and London date boundaries, unavailable services, missing dimensions, persisted booking IDs, label recovery and duplicate prevention. Browser tests cover Economy/Premium totals, delivery notices, the manual-quote link and free collection on desktop and mobile. All example percentages in tests are fixtures, not approved account rates. HTTP-faked tests establish application behavior; separate test-account acceptance establishes carrier behavior.
