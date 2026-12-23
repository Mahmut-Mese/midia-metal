# Direct carrier integration

Tuffnells supplies live prices. Palletways and DPD use tariffs with API service availability. The owner approved the [Palletways pricebook](palletways-pricebook.md) on 4 December 2026 and the [DPD pricebook](dpd-pricebook.md) on 8 December 2026. Checkout ignores old fixed product freight prices.

## Routing

- The 2.5 m divider bar uses [dedicated Tuffnells cartons](tuffnells.md#divider-bar-cartons) with a maximum of 147 bars and 150 kg including packaging per carton. Other items can share a parcel when they use the same carrier, fit within its limits and allow shared packing.
- Standard products use DPD within the configured limits. The DPD Local defaults are **30 kg and 100 × 70 × 60 cm**, allowing box rotation. Padding and packaging weight count towards the limits. A quantity of small items splits into additional eligible DPD parcels rather than automatically becoming pallet freight.
- Standard products whose longest packed side exceeds the DPD limit (normally 100 cm) go to [Tuffnells](tuffnells.md) when the packed item fits **650 × 300 × 300 cm and 150 kg**. This includes the 2.5 m divider bar. When Tuffnells pricing is disabled or unavailable, the order needs a manual delivery quote.
- Other products exceeding DPD limits, and products explicitly requiring pallet delivery, route to Palletways. Online Palletways delivery is limited to **120 × 120 cm base, 220 cm height and 750 kg total per tail-lift consignment**, including packaging. Larger goods need a depot quote; the supplied tariff has no XL rate. Product measurements are mandatory, and each product unit gets its own pallet. A configurable 20 kg pallet tare and 15 cm pallet height are added to the ordinary wrapping/padding allowance.
- Base product pallet class and separate-packing settings are mandatory; variants can also require pallet delivery or separate packing. Saved variant dimensions override base dimensions. Customer-submitted weights/dimensions are not trusted.

The emailed domestic **35% at 100 × 60 × 70 cm / 65% at 60 cm cube** split is an account trading profile. It is not enforceable as an individual parcel limit. The public DPD Local terms confirm the maximum weight/envelope but do not establish that domestic percentage mix. No account-wide proportion enforcement has been added.

## Current API coverage

| Carrier | Implemented | Still required |
| --- | --- | --- |
| DPD UK / DPD Local | Weekday and Saturday parcel tariffs, authentication, service lookup, shipment booking, private labels, tracking, and daily booking and cancellation of driver pickups for labelled parcels | Confirm Collections API access for the account and verify the deployed scheduler. Shipment cancellation is handled through the DPD account. |
| Palletways | Approved postcode and pallet class prices, API service availability, delivery consignments, draft checks, confirmation and deletion, thermal labels, UK tracking events and duplicate protection | Verify the account, label format and status codes with the depot. Keep QA in draft mode. Contact the depot to change or cancel a sent consignment. |
| Tuffnells | Standard quotes, booking with collection, staff card payment or booking on approved invoice terms, PDF labels, tracking, signed webhooks and cancellation | Verify packed measurements, pricing and the account payment flow. No sandbox is available. See [Tuffnells activation](tuffnells.md). |

Product prices include VAT. Checkout adds the quoted delivery amount with no further VAT. For new orders, the invoice shows the VAT already included in the discounted product subtotal. Tuffnells quotes include a separate carrier VAT amount. The customer delivery charge uses the net subtotal and the booking request checks the gross carrier total.

Mixed baskets need a valid price from every required carrier. Checkout combines the cheapest available option from each group and blocks payment if any group lacks a quote. Review existing orders with retired carrier selections individually before dispatch. Never rebook an old shipment automatically.

## Configuration and acceptance

Copy the carrier variable names from `backend/.env.example` into the deployment secret/configuration store. Keep credentials out of frontend code and source control.

- DPD: `DPD_API_KEY`, `DPD_API_SECRET`, `DPD_BASE_URL`, optional account-approved `DPD_SERVICE_CODE`, `DPD_PRICEBOOK_ENABLED`, `DPD_FUEL_PERCENT`. Default base is `https://developers.api.customers.dpd.co.uk`; production is `https://api.customers.dpd.co.uk`. The [approved pricebook](dpd-pricebook.md) supplies the checkout price; the API must confirm an eligible standard parcel service.
- Set `PALLETWAYS_API_KEY`, `PALLETWAYS_DEPOT_NUMBER` and `PALLETWAYS_ACCOUNT_NUMBER` for the active account. `PALLETWAYS_STATUS_MAP` is a JSON object of depot-specific overrides to the [standard UK events](https://palletways.freshservice.com/support/solutions/articles/26000063515). Leave `{}` to use the defaults. Valid targets are `pre_transit`, `in_transit`, `on_hold`, `out_for_delivery`, `delivered`, `failure` and `return_to_sender`. Unknown codes, attachments and note text alone cannot mark a delivery complete. `availableServices` checks availability. The [approved pricebook](palletways-pricebook.md) provides the rates, packing rules and fuel policy.
- Keep `TUFFNELLS_ENABLED=false` and `TUFFNELLS_BOOKING_ENABLED=false` until the relevant [Tuffnells checks](tuffnells.md) are complete. The API uses a live account even during testing.
- Set real `SHIPPING_FROM_*` contact/address values and accurate product/variant packing measurements. Confirm pallet packaging, tare and dimensions with the depot before enabling bookings.
- `SHIPPING_MOCK=false` is the default. Simulated rates/labels are only permitted when explicitly enabled in `local` or `testing`; production ignores the mock flag. The PHPUnit and Playwright fixtures enable simulation independently of the local app.

Use the normal migration process. Verify each account before switching to production. DPD still requires persistent backend credentials and booking/label acceptance. Palletways acceptance must cover the exact enabled account and draft/confirmed booking mode. Tuffnells supports live quote checks without creating a shipment. Simulated responses alone cannot establish carrier acceptance.

After supplying credentials, run the account checks from the backend directory:

```sh
php artisan shipping:check-carrier dpd --postcode="IG6 3UG" --product=ACTUAL_DPD_PRODUCT_ID
php artisan shipping:check-carrier tuffnells --product=50 --postcode="B1 1BB"
php artisan shipping:check-carrier palletways --postcode="SW1A 1AA"
php artisan shipping:check-carrier palletways --postcode="SW1A 1AA" --manifest=/private/path/depot-approved-manifest.json
```

These checks never create a shipment. The manifest check sends a form POST to the documented `createconsignment` endpoint with `commit=false`, even when the manifest contains `Confirm=true`. It requires explicit validation acknowledgement and never prints the manifest or credentials. Add `--product=ID` to check an eligible product against the Palletways pricebook and available standard services.

## Booking and quote integrity

Quotes are cached for 45 minutes and bound to the parcel plan, address and participating carrier account/environment identities. DPD and Palletways quotes also bind their tariff and fuel settings; DPD includes service selection and Palletways includes pallet packaging settings. A change invalidates unpaid quotes without preventing tracking of already booked orders. Old EasyPost cache tokens are invalidated. Payment rejects a changed basket/address/environment and requires a fresh quote.

Each order action is serialized by a lock. Completed carrier groups are saved before moving to the next group. An ambiguous booking response remains pending and cannot be automatically retried, preventing duplicate charges. Reconcile it with the carrier and correct the stored booking record before retrying. An explicitly rejected request, or a DPD service/address/account failure before any booking request, remains retryable. Confirmed DPD bookings can retry label retrieval without creating a second shipment.

Each new Palletways booking requires a paid, active delivery order. **Create Palletways draft** is limited to orders shipped entirely by Palletways. It forces `Confirm=no`. **Delete draft** and **Confirm and send to depot** check the saved ID and reference in Pallet Connect before acting. See [testing a portal draft](palletways-pricebook.md#testing-a-portal-draft).

Shipment labels are stored on the private disk and downloaded through authenticated admin endpoints, including `?shipment=INDEX` for individual packages. **Retrieve Palletways labels** uses saved Pallet Connect consignment IDs and reuses existing files. If the PDF contains an error, **Refresh Palletways labels** sends `force_refresh=true` to the labels endpoint. It replaces each saved file reference only after the new PDF has been stored. Both actions remain available after a refund and cannot create another job.

Cancel a [Tuffnells consignment](tuffnells.md#cancellation) separately from other shipments and the customer payment. Cancelling a mixed shipment as a whole is blocked when it includes active DPD or Palletways consignments. Handle DPD cancellations through the DPD account and contact the Palletways depot about submitted consignments.

Cancelling or refunding an order leaves its carrier bookings unchanged. Use **Delete draft** for an unsent draft. Admin Orders checks an uncertain result automatically and checks again when you reopen an unresolved order. These checks never repeat a deletion or dispatch. Contact the depot for a dispatched consignment or if the outcome remains unclear.

Delivery completes only when every required shipment is delivered. Admin can refresh tracking on demand. To verify Palletways events in QA, compare a known shipment in Pallet Connect with `php artisan shipping:refresh-tracking --palletways-only --limit=50`. This command can update shop order statuses. It never creates, confirms or cancels a consignment. For a mixed order it refreshes only the Palletways records.

### Scheduled tracking

Both flags default to off. Enable `PALLETWAYS_TRACKING_POLL_ENABLED=true` and leave `SHIPPING_TRACKING_POLL_ENABLED=false` for Palletways alone after checking account events. Setting the global flag enables every carrier and takes priority, so there is still just one scheduled run. Refresh the Laravel configuration cache after an environment change.

Verify `php artisan schedule:list` shows one tracking task every 30 minutes. A single host cron running `php artisan schedule:run` each minute covers it. If the host only has a dedicated 13:55 DPD pickup job, add the same scheduler command at `0,30 * * * *` in the active backend directory. This avoids duplicating the pickup job. Tracking runs inside the PHP process, including on hosting with `proc_open` disabled. Verify `tracking_polled_at` advances for eligible orders and check the application log for failures. Revert the Palletways flag to stop scoped polling.

The job checks the least recently polled active orders first, advances failures so they cannot starve other orders, and skips unbooked, terminal and fully refunded orders. It uses the same per-order lock as admin. Tracking never books or cancels shipments. Status transitions use the existing customer notification service.

## Daily DPD pickups

In **Admin → Orders → Shipping**, staff select **Mark ready for pickup** once a paid delivery order's DPD parcels are packed and labelled. At **1:55 pm Europe/London** each day, the scheduler groups the ready orders into one collection and submits the parcel count and total packed weight for the workshop. It chooses the earliest date DPD offers with an available window during workshop opening hours. If the queue is empty, the job makes no DPD request. Orders marked after the run wait for the next daily run. The order displays the confirmed collection date and reference.

**Cancel pickup** clears the ready mark before submission. For a confirmed booking, admin shows how many orders share the visit and asks for confirmation. When DPD confirms cancellation, the selected order leaves the queue and the other eligible orders return to it for the next daily run. Pickup cancellation applies to the driver visit. The parcel labels can still be used.

When DPD explicitly rejects a booking, staff can correct the reported problem and mark the order ready again. If a booking or cancellation is interrupted and its outcome is unknown, the order shows **Needs review**. Check the collection with DPD before reconciling the record. The scheduler skips these orders to prevent duplicate visits.

Deploy the two pickup migrations with the backend and run the Laravel scheduler every minute using the host's existing cron or scheduler worker. For a cron installation, the command is `cd /path/to/backend && php artisan schedule:run`. Verify that `php artisan schedule:list` includes `shipping:book-dpd-pickups` and that the host actually invokes the scheduler. The application sets the London timezone on the job, including British Summer Time.

## Primary documentation checked

- [DPD UK developer portal](https://developers.api.dpd.co.uk/)
- [DPD authentication OpenAPI schema](https://developers.api.dpd.co.uk/docs/apigee-customer-shipping-apis/1.0.0/schema.json)
- [DPD shipping OpenAPI schema](https://developers.api.dpd.co.uk/docs/customer-shipping-apis/1.0.0/schema.json)
- [DPD tracking OpenAPI schema](https://developers.api.dpd.co.uk/docs/apigee-customer-tracking-apis/1.0.0/schema.json)
- [DPD UK Collections API](https://developers.api.dpd.co.uk/docs/customer-collections-apis/1.0.0/schema.json)
- [DPD Local current conditions](https://www.dpdlocal.co.uk/pdf/dpdlocal-stcc.pdf), definition 1.1(ee), parcel weight/dimensions. Its international 35% clause is separate from the merchant's domestic trading profile.
- [Palletways consignment fields and JSON examples](https://palletways.freshservice.com/support/solutions/articles/26000059775-integration-requirements-and-data-types) and [API methods](https://palletways.freshservice.com/support/solutions/articles/26000060769-API-Methods). The published service-code workbook confirms standard Premium A/A and Economy B/B. A postcode must offer the exact standard code before it can be quoted or booked.
- [Palletways pallet sizes](https://www.palletways.com/faqs/)
- Tuffnells, *Tuffnells API and webhooks*, supplied by the account team. See [long parcels](https://www.tuffnells.co.uk/services/long-parcel-delivery), [packing and labelling](https://www.tuffnells.co.uk/help/packing-and-labelling) and [terms and refunds](https://www.tuffnells.co.uk/terms).
