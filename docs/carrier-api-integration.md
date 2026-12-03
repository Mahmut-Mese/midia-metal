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
| DPD UK / DPD Local | Current key/secret authentication, domestic booking, private labels, tracking; HTTP-faked tests | Account credentials, accepted service/network code, a documented account pricing endpoint. Published API has no monetary rates or cancellation endpoint. |
| Palletways | Service availability, existing consignment reads/tracking notes, private existing-label retrieval; HTTP-faked tests | Depot API access, complete current booking request/response examples, monetary pricing endpoint and status mapping. New bookings and rates remain explicitly unavailable. Cancellation requires the depot. |
| FedEx | OAuth, GBP account rate lookup, domestic multi-piece booking, private PDF labels, tracking and confirmed cancellation; HTTP-faked tests | Project credentials, shipping account, pickup arrangement and account acceptance testing. |

FedEx uses the API's explicit tax-exclusive freight/surcharge amount and applies the storefront's existing 20% VAT once, recording the net amount and VAT breakdown. It does not calculate a weight-based tariff. Quotes without an explicit GBP account net amount are rejected. International and Northern Ireland destinations are not enabled in the FedEx adapter because customs data is not implemented.

DPD/Palletways pricing failure prevents quoting an incomplete mixed basket. Customers cannot pay only the FedEx portion of an order that also needs another carrier. The old EasyPost webhook route, API client and simulation have been removed; old EasyPost labels are not rebooked through another carrier automatically.

## Configuration and acceptance

Copy the carrier variable names from `backend/.env.example` into the deployment secret/configuration store. Keep credentials out of frontend code and source control.

- DPD: `DPD_API_KEY`, `DPD_API_SECRET`, `DPD_BASE_URL`, account-approved `DPD_SERVICE_CODE`. Default base is `https://developers.api.customers.dpd.co.uk`; production is `https://api.customers.dpd.co.uk`. Obtain the pricing API specification from DPD rather than filling in an invented URL or rate.
- Palletways: `PALLETWAYS_API_KEY`, `PALLETWAYS_DEPOT_NUMBER`, `PALLETWAYS_ACCOUNT_NUMBER`. Request complete current JSON consignment examples, carrier status mapping and a pricing API. `availableServices` returns service availability, not prices. The old CSV integration PDF is a different protocol and cannot supply missing JSON schemas.
- FedEx: `FEDEX_CLIENT_ID`, `FEDEX_CLIENT_SECRET`, `FEDEX_ACCOUNT_NUMBER`, `FEDEX_PICKUP_TYPE`. Default base is `https://apis-sandbox.fedex.com`; production is `https://apis.fedex.com`.
- Set real `SHIPPING_FROM_*` contact/address values and accurate product/variant packing measurements. Confirm pallet packaging, tare and dimensions with the depot before enabling bookings.
- `SHIPPING_MOCK=false` is the default. Simulated rates/labels are only permitted when explicitly enabled in `local` or `testing`; production ignores the mock flag. The PHPUnit and Playwright fixtures enable simulation independently of the local app.

Apply the divider flag migration with the normal deployment migration process. Test with each carrier's account before switching to production; no live carrier requests or paid bookings were made during implementation.

## Booking and quote integrity

Quotes are cached for 45 minutes and bound to the parcel plan, address and participating carrier account/environment identities. Old EasyPost cache tokens are invalidated. Payment rejects a changed basket/address/environment and requires a fresh quote.

Each order action is serialized by a lock. Completed carrier groups are saved before moving to the next group. An ambiguous booking response remains pending and cannot be automatically retried, preventing duplicate charges. Reconcile it with the carrier and correct the stored booking record before retrying. Confirmed DPD bookings can retry label retrieval without creating a second shipment.

Shipment labels are stored on the private disk and downloaded through authenticated admin endpoints, including `?shipment=INDEX` for individual packages. Carrier notes and partial booking warnings remain in shipping metadata. Delivery completes only when every required carrier shipment is delivered. Tracking currently refreshes through the admin action; carrier webhooks or scheduled polling have not been added.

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
