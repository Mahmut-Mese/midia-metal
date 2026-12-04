# Direct carrier integration

The application no longer calls EasyPost. Carrier routing and the admin product/order controls are implemented. **Live delivery is not fully enabled:** credentials are still required, and neither the published DPD UK schemas nor Palletways documentation exposes a monetary rating endpoint. Checkout must receive API prices; the merchant's emailed tariff and the old fixed freight prices are not used as substitutes.

## Routing

- Products marked **Divider bar — ship with FedEx** go exclusively to FedEx, in separate packages from all other products. The existing `divide-bar-srBX` catalogue entry is marked by migration. Other divider products must be marked in admin.
- Other packaged products use DPD within the configured limits. The DPD Local defaults are **30 kg and 100 × 70 × 60 cm**, allowing box rotation. Padding and packaging weight count towards the limits. A quantity of small items splits into additional eligible DPD parcels rather than automatically becoming pallet freight.
- Products exceeding those DPD limits, or explicitly requiring pallet delivery, route to Palletways. Its standard XL envelope is **160 × 120 cm base, 220 cm height, 1,200 kg**. Larger goods need a depot quote; routing to Palletways is not a guarantee of acceptance.
- Divider bars exceeding the configured FedEx parcel limits require a quote; they never fall back to DPD or Palletways. Current FedEx defaults are 68 kg, 274 cm longest side and 330 cm length plus girth.
- Base product pallet class and separate-packing settings are mandatory; variants can also require pallet delivery or separate packing. Saved variant dimensions override base dimensions. Customer-submitted weights/dimensions are not trusted.

The emailed domestic **35% at 100 × 60 × 70 cm / 65% at 60 cm cube** split is an account trading profile. It is not enforceable as an individual parcel limit. The public DPD Local terms confirm the maximum weight/envelope but do not establish that domestic percentage mix. No account-wide proportion enforcement has been added.

## Current API coverage

| Carrier | Implemented | Still required |
| --- | --- | --- |
| DPD UK / DPD Local | Key/secret authentication, eligible service lookup before booking, domestic booking, private labels, tracking, rejected-request recovery and ambiguous-request protection; HTTP-faked tests | Account credentials, accepted service/network code, a documented account pricing endpoint. Published API has no monetary rates or cancellation endpoint. |
| Palletways | Service availability, validation-only JSON manifest submission, existing consignment tracking, configurable depot status mapping, authenticated admin label recovery with PDF review notices; HTTP-faked tests | Depot API access, complete booking request/response examples, monetary pricing endpoint and approved status mapping. Automatic new bookings and rates remain unavailable. Cancellation requires the depot. |
| FedEx | OAuth, GBP account rate lookup, domestic multi-piece booking, private PDF labels, tracking and confirmed cancellation; HTTP-faked tests | Project credentials, shipping account, pickup arrangement and account acceptance testing. |

FedEx uses the API's explicit tax-exclusive freight/surcharge amount and applies the storefront's existing 20% VAT once, recording the net amount and VAT breakdown. It does not calculate a weight-based tariff. Quotes without an explicit GBP account net amount are rejected. International and Northern Ireland destinations are not enabled in the FedEx adapter because customs data is not implemented.

DPD/Palletways pricing failure prevents quoting an incomplete mixed basket. Customers cannot pay only the FedEx portion of an order that also needs another carrier. The old EasyPost webhook route, API client and simulation have been removed; old EasyPost labels are not rebooked through another carrier automatically.

## Configuration and acceptance

Copy the carrier variable names from `backend/.env.example` into the deployment secret/configuration store. Keep credentials out of frontend code and source control.

- DPD: `DPD_API_KEY`, `DPD_API_SECRET`, `DPD_BASE_URL`, account-approved `DPD_SERVICE_CODE`. Default base is `https://developers.api.customers.dpd.co.uk`; production is `https://api.customers.dpd.co.uk`. Obtain the pricing API specification from DPD rather than filling in an invented URL or rate.
- Palletways: `PALLETWAYS_API_KEY`, `PALLETWAYS_DEPOT_NUMBER`, `PALLETWAYS_ACCOUNT_NUMBER`, `PALLETWAYS_STATUS_MAP`. The last value is a JSON object mapping exact depot-approved status codes to `pre_transit`, `in_transit`, `out_for_delivery`, `delivered`, `failure`, or `return_to_sender`; leave it `{}` until the depot supplies its codes. Unknown codes preserve the saved status, and note text never implies delivery. Request complete current JSON consignment examples and a pricing API. `availableServices` returns service availability, not prices. The old CSV integration PDF is a different protocol and cannot supply missing JSON schemas.
- FedEx: `FEDEX_CLIENT_ID`, `FEDEX_CLIENT_SECRET`, `FEDEX_ACCOUNT_NUMBER`, `FEDEX_PICKUP_TYPE`. Default base is `https://apis-sandbox.fedex.com`; production is `https://apis.fedex.com`.
- Set real `SHIPPING_FROM_*` contact/address values and accurate product/variant packing measurements. Confirm pallet packaging, tare and dimensions with the depot before enabling bookings.
- `SHIPPING_MOCK=false` is the default. Simulated rates/labels are only permitted when explicitly enabled in `local` or `testing`; production ignores the mock flag. The PHPUnit and Playwright fixtures enable simulation independently of the local app.

Apply the divider flag migration with the normal deployment migration process. Test with each carrier's account before switching to production. FedEx has separately passed the QA sandbox acceptance flow; DPD and Palletways still require account acceptance. HTTP-faked tests do not prove carrier acceptance.

After supplying credentials, run the account checks from the backend directory:

```sh
php artisan shipping:check-carrier dpd --postcode="SW1A 1AA" --product=ACTUAL_DPD_PRODUCT_ID
php artisan shipping:check-carrier palletways --postcode="SW1A 1AA"
php artisan shipping:check-carrier palletways --postcode="SW1A 1AA" --manifest=/private/path/depot-approved-manifest.json
```

These checks never create a shipment. The manifest check sends a form POST to the documented `createconsignment` endpoint with `commit=false`, even when the manifest contains `Confirm=true`. It requires explicit validation acknowledgement, never prints the manifest or credentials, and does not claim checkout pricing or booking is ready.

## Booking and quote integrity

Quotes are cached for 45 minutes and bound to the parcel plan, address and participating carrier account/environment identities. Old EasyPost cache tokens are invalidated. Payment rejects a changed basket/address/environment and requires a fresh quote.

Each order action is serialized by a lock. Completed carrier groups are saved before moving to the next group. An ambiguous booking response remains pending and cannot be automatically retried, preventing duplicate charges. Reconcile it with the carrier and correct the stored booking record before retrying. An explicitly rejected request, or a DPD service/address/account failure before any booking request, remains retryable. Confirmed DPD bookings can retry label retrieval without creating a second shipment.

Shipment labels are stored on the private disk and downloaded through authenticated admin endpoints, including `?shipment=INDEX` for individual packages. The **Retrieve Palletways labels** action uses only saved Pallet Connect consignment IDs, never tracking IDs or client-supplied IDs. Successful downloads are persisted before moving to the next consignment, and repeated requests reuse existing files. Palletways can put an error inside a PDF, so admin must review the file before printing.

Admin offers a separate **Cancel FedEx shipments** action and manual cancellation instructions for DPD and Palletways. A request to cancel a mixed order is rejected before contacting any carrier if it contains an active DPD/Palletways consignment. Cancelling FedEx explicitly leaves other carriers unchanged and does not refund the customer payment.

Delivery completes only when every required carrier shipment is delivered. Tracking is available through admin and `php artisan shipping:refresh-tracking --limit=50`. The scheduled job runs every 30 minutes only when `SHIPPING_TRACKING_POLL_ENABLED=true` and Laravel's scheduler is running. It processes the least recently polled active orders, advances failures so they cannot starve other orders, skips terminal/unbooked orders, and uses the same per-order lock as admin. It never books or cancels shipments. Keep the setting off until account acceptance; status transitions use the existing customer notification service. No carrier webhook endpoint has been invented.

## Primary documentation checked

- [DPD UK developer portal](https://developers.api.dpd.co.uk/)
- [DPD authentication OpenAPI schema](https://developers.api.dpd.co.uk/docs/apigee-customer-shipping-apis/1.0.0/schema.json)
- [DPD shipping OpenAPI schema](https://developers.api.dpd.co.uk/docs/customer-shipping-apis/1.0.0/schema.json)
- [DPD tracking OpenAPI schema](https://developers.api.dpd.co.uk/docs/apigee-customer-tracking-apis/1.0.0/schema.json)
- [DPD Local current conditions](https://www.dpdlocal.co.uk/pdf/dpdlocal-stcc.pdf), definition 1.1(ee), parcel weight/dimensions. Its international 35% clause is separate from the merchant's domestic trading profile.
- [Palletways API documentation](https://api.palletways.com/documentation/en/index-en.html). Direct retrieval currently loops through redirects; indexed excerpts verify the implemented read endpoints but do not provide a complete current booking schema.
- [Palletways pallet sizes](https://www.palletways.com/faqs/)
- [FedEx authorization](https://developer.fedex.com/api/en-na/catalog/authorization/docs.html), [rates](https://developer.fedex.com/api/en-gb/catalog/rate/docs.html), [shipping](https://developer.fedex.com/api/en-gb/catalog/ship/v1/docs.html), [tracking](https://developer.fedex.com/api/en-gb/catalog/track/v1/docs.html)
- [FedEx UK domestic parcel limits](https://www.fedex.com/en-gb/shipping/domestic.html)
