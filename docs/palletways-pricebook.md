# Palletways checkout tariff

The owner confirmed on **4 December 2026** that the recently supplied V4 D72 D11 J25 prices remain current and approved using the pricebook. Palletways has explicitly confirmed that its API supplies no prices. FedEx retains its API-price requirement. The owner separately approved the [DPD pricebook](dpd-pricebook.md) on 8 December 2026.

`backend/resources/shipping/palletways/v4-j25.json` contains all 432 prices (36 zones × 6 pallet classes × 2 services) and 234 postcode rules extracted from the supplied tariff and zone PDFs. Source filenames and SHA-256 hashes identify the exact documents. Values are integer pence excluding VAT; the private backend resource is not a frontend asset.

## Checkout policy

- Offer standard Economy B/B and Premium A/A only when the Palletways availability API confirms that exact service group and surcharge code. Other timed, AM/PM, Saturday and book-in services need a manual quote; they are not silently substituted.
- Use the smallest class fitting the packed height, weight and base, allowing rotation of the base only. One product unit uses one pallet; there is no guessed pallet consolidation.
- Enforce the owner's 750 kg limit. Current API documentation calls this the tail-lift **consignment** limit, so the total across the Palletways group must also be at most 750 kg. The largest priced base is 120 × 120 cm and height 220 cm. XL loads require a quote.
- The supplied rate sheet says 120 cm for a half pallet, but the current API specifies 110 cm. Use the stricter 110 cm; a taller load moves to an eligible Euro Light or Light class.
- Add the configured pallet tare (default 20 kg) and pallet height (default 15 cm) to product measurements plus ordinary wrapping/padding. These are merchant packing allowances, not claimed carrier measurements. Configure them to match the warehouse's actual pallets. Missing product measurements prevent an online pallet quote.
- Include the supplied £5 tail-lift fee for **each pallet** in both standard services. Delivery is kerbside; checkout explains the hard-surface and access requirements.
- Customers pay one delivery price including fuel. On 8 December 2026 the owner requested an estimate because the depot's fuel tracker was unavailable. The local checkout uses a 10% Midia fuel allowance on base carriage only. A UK retailer serving IG postcodes includes 10% fuel in its published pallet prices. [Retail benchmark](https://animall.co.uk/pages/pallet-delivery-information)
- In `merchant_estimate` mode checkout calculates the allowance on the agreed tariff for the postcode, service and packed pallets. It rounds fuel to pence and adds £5 per pallet for tail-lift. The quote records the mode, rate, basis and amount. The depot's actual invoice may differ. Compare the allowance with invoiced fuel when available and adjust it for future quotes.
- The customer pays the sum of carriage, tail-lift and fuel. Checkout records zero VAT on delivery.
- CAZ postcode zones already contain their higher supplied rate; no second CAZ fee is added.
- Require a manual quote for ambiguous CB2/CB3, Scilly TR21–TR25, every zone marked POA (17, 18, 20–26), unmatched postcodes, non-GB destinations and excessive loads. Never choose the cheaper overlapping zone.
- Quotes remain bound to the address, server-side basket, account, tariff and pricing settings. Changing tariff/fuel/packing or reaching the fuel expiry date prevents a new payment intent using the old quote. An existing intent's authenticated server-issued shipping price remains available to complete that same checkout, with basket, address, account and Stripe amount/status validation still enforced. This prevents a payment completing across midnight from becoming an unrecorded order. Paid orders retain their selected price; booking, label retrieval and tracking are not blocked by later fuel expiry. Effective dates are inclusive calendar dates in Europe/London.

## Account configuration

Use the supplied test account in the private local and QA backend environments. The live backend uses its own credentials.

```dotenv
PALLETWAYS_BASE_URL=https://api.palletways.com
PALLETWAYS_PRICEBOOK_ENABLED=true
PALLETWAYS_FUEL_MODE=merchant_estimate
PALLETWAYS_FUEL_PERCENT=10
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

The estimate requires an explicit mode and percentage. For a depot-confirmed rate, select `percentage`, set the numeric rate, the agreed basis (`base_carriage` or `carriage_and_tail_lift`), inclusive UK dates and a private source reference. Use `included` with zero and the dated reference if the depot confirms fuel is included. An incomplete or expired depot policy routes customers to a manual quote.

The source text stays private; quotes retain the effective terms and a pricing fingerprint. After changing the private environment, rebuild Laravel's config cache using the guarded QA procedure. A confirmed rate must cover the intended shipping period; orders dispatched later may need a separately agreed price because carrier costs can change after checkout.

An existing Stripe checkout retains its authenticated shipping price for the payment context's existing seven-day lifetime, including accepted bank-transfer orders. This is a customer price commitment; later carrier-cost changes are not passed on silently. New intents require current fuel terms. Product pricing, stock, address, parcel plan, carrier account and Stripe amount/status checks remain in force. Reconcile the first carrier invoice against the tariff, eligible fuel base and rounding before widening live use.

For the 300 mm LONGWELL fan to IG6 3UG, one mini quarter pallet on Economy costs £64.50 carriage, £6.45 estimated fuel and £5 tail-lift. Checkout shows £75.95. Premium for the same pallet costs £78.15.

The supplied surcharge sheet refers to an AA fuel tracker available on request. It gives no percentage, effective period or basis. In Admin Orders, expand **Compare with depot invoice** and enter the fuel amount before VAT for that consignment. The difference is temporary and leaves the saved quote and payment unchanged. Changing the pricing policy requires separate evidence of the applicable terms.

## Booking and acceptance

Checkout requires a delivery contact, a valid phone number, street, town, county and postcode before starting payment on any order that includes Palletways. A new booking requires a paid delivery order in pending or processing status. A partially refunded order remains eligible only while some of the payment is retained.

Admin creates delivery consignments (`Type=D`) with JSON in `data` and `commit=true`. A portal draft saves a real record with `Confirm=no`. **Book and send to depot** uses `Confirm=yes` and may incur charges. Neither action requests a separate collection.

The optional delivery company supplies `CompanyName`. The contact stays in `ContactName`, and supplies both fields when the company is blank. For a business delivery, check both names on the label. Compare the actual packed weight and dimensions with the saved pallet details. The supplied V4 J25 rate card and [UK billing unit table](https://palletways.freshservice.com/support/solutions/articles/26000059775-integration-requirements-and-data-types) allow 120 × 120 cm standard UK bases. The lifecycle overview uses 120 × 100 cm. Check a wider base with the depot before dispatch.

### Testing a portal draft

1. Keep `PALLETWAYS_CONFIRM_BOOKINGS=false` for QA. Use a dedicated paid test order containing only Palletways items. A mixed order can book other carriers.
2. Choose **Create Palletways draft** in Admin Orders. This action forces `Confirm=no` even on accounts set to send jobs directly to the depot.
3. Open **Pallet Connect → Outstanding Cons.** on the intended depot account. Match the saved consignment reference, service, address, pallet count, weight and labels. A test must stay **NOT SENT**. Never select **Confirm all selected** for a test.
4. Use **Delete draft** for the specific test order and verify it disappears from Outstanding Consignments. If someone deleted it in the portal already, use **Check status**. If the depot received it instead, contact the depot immediately.
5. The shop sends `commit=true` on the delete call. In the Test Depot, omitting it returned `OK` and left the draft outstanding. The shop verifies the result with a separate status lookup. It requires `deleted` or `deleted by customer` for the saved ID, with no tracking number. If Palletways clears the consignment number, the saved order number must match the carrier's customer reference.
6. For a pending deletion, select **Check status**. This only reads the carrier record. If Palletways still reports **NOT SENT**, **Delete draft** becomes available again. It checks the same consignment before submitting a new request. An empty result requires manual verification, even if Palletways returned `OK`. Only confirmed deletion shows **Draft deleted**.
7. For a cancelled or refunded order with one matching, deletable draft, use **Delete draft** under Shipping. The manual cancellation form remains available for dispatched, uncertain or additional consignments. A refund alone does not delete a draft.

For a real dispatch, **Confirm and send to depot** uses the saved response ID through [ManifestConsignment](https://palletways.freshservice.com/support/solutions/articles/26000060769-API-Methods). The shop checks the carrier account, exact draft reference, unsent status, lifts, billing units, whole kilograms, order and payment before sending. Both booking and confirmation flags must be enabled. Deleting a verified draft releases its labels and booking ID without refunding the payment. The original reference stays in the order history. A new booking always requires a separate staff action.

### Booking recovery

Before submission, validate the selected billing units and service against the stored parcel plan, and recheck service availability. Persist a unique reference before the POST and the returned Pallet Connect response ID before label retrieval. Explicit format/validation rejection permits a corrected retry; a timeout, malformed response or unmatched acknowledgement requires reconciliation and cannot automatically create a duplicate job. Retrying a confirmed booking only retrieves documents.

Labels use the Pallet Connect response ID and are saved privately. Palletways must enable thermal printing on the account. Use **Retrieve Palletways labels** if a download failed. Inspect each PDF before printing because it can contain a carrier error. Use **Refresh Palletways labels** to replace an error PDF using the same saved consignment ID.

Tracking resolves the separate tracking ID via `constatusbyid`, then fetches `getNotes/trackingid`. IDs remain strings to preserve precision. Standard UK codes include 675 for a hold, 800 for out for delivery and 900 for delivery complete. Images and unmapped notes cannot override delivery evidence. See [scheduled tracking](carrier-api-integration.md#scheduled-tracking) for activation and verification.

Validation-only checks use `commit=false`, regardless of the manifest's confirmation flag:

```sh
php artisan shipping:check-carrier palletways --postcode="IG6 3UG" --product=PRODUCT_ID
php artisan shipping:check-carrier palletways --postcode="IG6 3UG" --manifest=/private/path/test-manifest.json
```

Automated backend tests cover source amounts, postcode edge cases, class boundaries, combined weight, both fuel bases, zero delivery VAT, explicit included/zero terms, expiry and London date boundaries, unavailable services, missing dimensions, persisted booking IDs, label recovery and duplicate prevention. Browser tests cover Economy/Premium totals, delivery notices, the manual-quote link and free collection on desktop and mobile. All example percentages in tests are fixtures, not approved account rates. HTTP-faked tests establish application behavior; separate test-account acceptance establishes carrier behavior.
