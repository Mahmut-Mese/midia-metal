# DPD checkout pricing

The owner reconfirmed the 4 November 2025 Midia M Limited proposal, including its 16.5% domestic fuel rate, on 8 December 2026. This approves a DPD pricebook alongside the API service check. The published DPD service API supplies eligible network codes, not a monetary checkout rate.

The versioned source is `backend/resources/shipping/dpd/midia-2025-11-04.json`. It records the proposal filename, SHA-256, page references and reconfirmation date. Checkout offers ordinary boxed weekday and Saturday delivery when DPD confirms each service for the consignment.

## Calculation

The agreed proposal supplies these amounts:

| Component | Weekday | Saturday |
| --- | --- | --- |
| Base carriage per consignment | £5.00 | £10.00 |
| Included packed weight | 20 kg | 10 kg |
| Additional weight | £0.30/kg | £0.55/kg |
| Domestic fuel | 16.5% | 16.5% |
| Carriage administration charge per parcel | £0.20 | £0.20 |

The calculation sums all packed DPD parcel weights, including packaging. It applies the selected service's weight allowance once per consignment, rounds excess weight up to whole kilograms, applies fuel to base carriage plus the excess-weight charge, then adds the per-parcel charge. Fuel is rounded to pence. Customers pay the resulting delivery charge with zero added VAT.

Whole-kilogram rounding and fuel on transport only are checkout conventions. Reconcile them against the first carrier invoice.

| Packed consignment | Checkout delivery charge |
| --- | --- |
| Weekday, one parcel up to 20 kg | £6.03 |
| Weekday, two parcels weighing 20 kg combined | £6.23 |
| Weekday, one 25 kg parcel | £7.77 |
| Weekday, four parcels weighing 36.60 kg combined | £12.57 |
| Saturday, one parcel up to 10 kg | £11.85 |

When packing several items, checkout starts another parcel if adding an item would take the padded box over 230 cm in length plus girth or exceed another DPD limit. Length plus girth is the longest side plus twice the sum of the two shorter sides. A single item that exceeds the girth limit on its own still needs a manual quote.

For example, 24 filters measuring 495 × 495 × 47 mm at 1.5 kg each fit into four parcels of 7, 7, 7 and 3 filters with the default padding. Packaging adds 0.15 kg per box, bringing the total to 36.60 kg. The weekday price includes £5.00 base carriage, £5.10 for 17 extra kilograms, £1.67 fuel and £0.80 for four parcels.

The saved quote includes weight, base charge, excess kilograms, fuel percentage and basis, per-parcel charge, net/VAT amounts, tariff version and pricing fingerprint. A tariff, fuel, enablement or service-selection change invalidates unpaid quotes. Existing account identity checks continue to protect paid orders and bookings without repricing them.

## Eligibility and manual quotes

Every quoted consignment must pass DPD authentication and an outbound-service lookup. The returned product must be `Parcel`, and both network and service descriptions must identify the selected untimed service. Booking checks the selected network code and tariff again.

On 8 December 2026 the local checkout verified sandbox network codes `2^12` for weekday and `2^71` for Saturday for an eligible parcel to IG6 3UG. Checkout uses the codes returned for the actual basket and address. Multiple matching networks for one service require an explicit account code for that service.

Checkout shows an expected arrival date or a short range. It calculates weekday dates from the possible collection days in UK local time. After the shop closes or the configured DPD cutoff passes, it calculates from the next collection day. A quote after closing on Tuesday 8 December 2026 reads “Expected Thursday 10 December”.

The Saturday service targets a specific weekend delivery. On Friday, before the cutoff, checkout gives both the upcoming Saturday and the alternative if the parcel misses collection. After the cutoff it shows the following Saturday. The DPD route lookup establishes service eligibility. Actual collection timing depends on the depot.

Ilford dispatch estimates skip weekends and England and Wales bank holidays. The bundled calendar in `backend/resources/shipping/dpd/bank-holidays.php` covers dates through 2029. Refresh it when new holidays are published. Outside calendar coverage checkout displays the available service and its price. [UK government bank holiday dates](https://www.gov.uk/bank-holidays.json)

The following require a manual quote:

- Destinations outside the supported UK mainland tariff, including Northern Ireland and offshore postcode areas.
- Potential London congestion districts (EC, WC, W1–W2, SW1, SE1, SE11, E1 and N1). A postcode alone cannot establish the exact zone or electric-vehicle exemption, so the £0.95 surcharge is not guessed.
- Non-compatible parcels, or parcels over 100 cm long or over 230 cm length plus girth. The proposal's special-handling charges are recorded for reference but are not silently added.
- Goods outside the configured packed parcel limits, or without usable measurements. Oversized goods may instead route to Palletways under the existing routing policy.

Timed services, Sunday delivery, bags, freight, Ireland and returns fall outside this pricebook. Account-wide parcel profile percentages are not enforced against individual parcels.

## Configuration and verification

```dotenv
DPD_BASE_URL=https://developers.api.customers.dpd.co.uk
DPD_API_KEY="your sandbox key"
DPD_API_SECRET="your sandbox secret"
DPD_SERVICE_CODE=2^12
DPD_SATURDAY_SERVICE_CODE=2^71
DPD_COLLECTION_CUTOFF=
DPD_PRICEBOOK_ENABLED=true
DPD_FUEL_PERCENT=16.5
SHIPPING_MOCK=false
```

`DPD_SERVICE_CODE` selects the weekday network and `DPD_SATURDAY_SERVICE_CODE` selects the Saturday network. Each is optional when DPD returns one matching network for that service. An unset `DPD_FUEL_PERCENT` uses the agreed rate recorded in the JSON. Malformed or empty values block pricing. Set `DPD_PRICEBOOK_ENABLED=false` to disable checkout pricing explicitly.

Set `DPD_COLLECTION_CUTOFF` to the depot-agreed weekday order cutoff in UK local time (`HH:MM`) when known. Checkout uses the earlier of this time and the shop's published closing time. With no depot cutoff configured, checkout uses the published closing time.

For production, the owner will supply live credentials manually and change the base URL to `https://api.customers.dpd.co.uk`. Confirm the live account's service code instead of assuming it matches the sandbox. Credentials belong in the backend's private environment file, never frontend settings or committed files. Refresh the Laravel configuration cache after applying environment changes.

From the backend directory, check an actual standard product and a supported postcode:

```sh
php artisan shipping:check-carrier dpd --postcode="IG6 3UG" --product=ACTUAL_DPD_PRODUCT_ID
```

This verifies authentication, service availability and the priced parcel plan without creating a shipment. HTTP-faked automated tests cover price arithmetic and failure behavior separately from actual carrier acceptance. Specific checkout failures include `dpd_credentials_missing`, `dpd_authentication_failed`, `dpd_service_unavailable`, `dpd_service_ambiguous`, `dpd_congestion_check_required` and `dpd_special_handling_required`. Raw carrier responses, keys and tokens are never included in checkout errors.
