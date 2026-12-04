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
- Initial customer fuel surcharge is **0%: Midia absorbs the carrier's unconfirmed fuel cost**. This does not claim that the carrier charges no fuel. `PALLETWAYS_FUEL_PERCENT` can pass a confirmed percentage on to customers; it applies to base carriage only and is rounded to pence before VAT. No provisional fuel rate is invented.
- Apply the storefront's existing 20% VAT exactly once to carriage plus fees. Quote metadata retains base carriage, tail-lift, fuel, net amount and VAT.
- CAZ postcode zones already contain their higher supplied rate; no second CAZ fee is added.
- Require a manual quote for ambiguous CB2/CB3, Scilly TR21–TR25, every zone marked POA (17, 18, 20–26), unmatched postcodes, non-GB destinations and excessive loads. Never choose the cheaper overlapping zone.
- Quotes remain bound to the address, server-side basket, account, tariff and pricing settings. Changing tariff/fuel/packing invalidates unpaid quotes. Paid orders retain their selected price; tracking is not tied to the current tariff.

## Account configuration

Keep API keys in the private QA environment only. Use the supplied **test account** on `test.midiametal.com`; never put the live key there or in Git/browser code.

```dotenv
PALLETWAYS_BASE_URL=https://api.palletways.com
PALLETWAYS_PRICEBOOK_ENABLED=true
PALLETWAYS_FUEL_PERCENT=0
PALLETWAYS_PALLET_TARE_KG=20
PALLETWAYS_PALLET_HEIGHT_CM=15
PALLETWAYS_BOOKING_ENABLED=true
PALLETWAYS_CONFIRM_BOOKINGS=false
```

`PALLETWAYS_API_KEY` and the account identity must be set separately. Pricing requires successful service availability, so wrong/missing credentials cannot leave a payable but unavailable option. DPD failure still blocks an incomplete mixed basket.

## Booking and acceptance

Only delivery consignments (`Type=D`) are generated. Admin booking sends the documented form POST with JSON in `data` and `commit=true`. With the QA confirmation flag false, `Confirm=no` creates a **portal draft**, not a job sent to the depot. Admin displays this distinction. No carrier notification subscriptions or collections are created implicitly.

Before submission, validate the selected billing units and service against the stored parcel plan, and recheck service availability. Persist a unique reference before the POST and the returned Pallet Connect response ID before label retrieval. Explicit format/validation rejection permits a corrected retry; a timeout, malformed response or unmatched acknowledgement requires reconciliation and cannot automatically create a duplicate job. Retrying a confirmed booking only retrieves documents.

Labels use the Pallet Connect response ID and are saved privately. Palletways must enable thermal printing on the account; the API supports its thermal media, not arbitrary A4 labels. The admin PDF review notice remains because the carrier can return an error inside a PDF. Tracking resolves the separate tracking ID via `constatusbyid`, then fetches `getNotes/trackingid`; IDs remain strings to preserve precision. Unknown status codes retain the existing state until a depot-approved status map is configured.

Validation-only checks use `commit=false`, regardless of the manifest's confirmation flag:

```sh
php artisan shipping:check-carrier palletways --postcode="IG6 3UG" --product=PRODUCT_ID
php artisan shipping:check-carrier palletways --postcode="IG6 3UG" --manifest=/private/path/test-manifest.json
```

Automated backend tests cover source amounts, postcode edge cases, class boundaries, combined weight, VAT/fuel arithmetic, unavailable services, missing dimensions, persisted booking IDs, label recovery and duplicate prevention. Browser tests cover Economy/Premium totals, delivery notices, manual-quote failure and free collection on desktop and mobile. HTTP-faked tests establish application behavior; separate test-account acceptance establishes carrier behavior.
