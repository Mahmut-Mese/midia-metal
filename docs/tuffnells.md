# Tuffnells long parcels

Tuffnells handles eligible long parcels, including the 2.5 m divider bar (product 50). The shop uses the Standard service. Booking includes collection. Keep these shipments out of the DPD pickup queue.

**Tuffnells has no sandbox.** Quotes create no bookings. A paid card booking or an invoice booking can send a driver to the workshop. Use simulated responses for booking tests.

## Configure the backend

Start with both switches off. Keep the API key and webhook secret in the private backend environment and refresh Laravel's configuration cache after changes.

```dotenv
TUFFNELLS_ENABLED=false
TUFFNELLS_BOOKING_ENABLED=false
TUFFNELLS_API_KEY=
TUFFNELLS_WEBHOOK_SECRET=
TUFFNELLS_COLLECTION_OPTION=next_day
```

1. An account owner or admin creates a key under **Account → Settings → API**. Save it immediately. Tuffnells shows it once. The backend uses the fixed base URL `https://www.tuffnells.co.uk/api/v1`.
2. Check `SHIPPING_FROM_*` against the workshop address and contact. The example `SHIPPING_FROM_PHONE` is a placeholder. Set a number the driver can reach. Confirm the collection option and actual dispatch time with staff. The default requests next-day **collection**. Delivery estimates start from collection.
3. Measure the outside of a packed single bar and a full bundle. Record the gross weights, bars per bundle and how partial boxes are packed. The catalogue's 0.9 mm figure describes sheet thickness. Check the generated parcel plan against real packages, including protective ends and packaging weight. Avoid adding padding twice.
4. After deploying the production route, open **Account → Settings → Webhooks**. Enter `https://midiametal.com/api/v1/webhooks/tuffnells` and use the description `Midia Metal orders`. Select all 12 consignment events and clear **Claim updated**. The shop does not manage claims. Save the one-time signing secret privately as `TUFFNELLS_WEBHOOK_SECRET`. Enable `TUFFNELLS_ENABLED`, refresh the configuration cache and test a signed ping. Expect HTTP 200 within eight seconds. Booking can stay disabled during this check.
5. Run a supervised Laravel queue worker for the backend's default queue, for example `php artisan queue:work --timeout=75` with the default 90-second retry interval. Restart it after a release or configuration change. A ping checks the signature only. Verify the worker processes a real event and check failed jobs if payment stays pending. The worker checks the carrier's current consignment before updating the order.

## Divider bar cartons

Checkout quotes up to 147 of the 2.5 m bars per carton. It uses the catalogue or selected variant weight and reduces the count if the packed carton would exceed 150 kg. Products marked for separate shipping still travel individually. The order is balanced across the fewest cartons meeting both limits.

The 260 × 15 × 10 cm outer dimensions and 2 kg allowance for packaging, including end protection, are estimates. Verify the actual packed dimensions, weight, load rating and handling arrangements before dispatch. Keep other products out of these cartons.

| Bars | Bars per carton | Packed kg at 1 kg per bar |
| ---: | --- | --- |
| 1 | 1 | 3 |
| 5 | 5 | 7 |
| 10 | 10 | 12 |
| 30 | 30 | 32 |
| 50 | 50 | 52 |
| 147 | 147 | 149 |
| 148 | 74 + 74 | 76 + 76 |
| 149 | 75 + 74 | 77 + 76 |
| 294 | 147 + 147 | 149 + 149 |

Quote the cartons together as a single consignment for one delivery address. With the weights above, 986 bars in seven cartons reach the 1,000 kg consignment limit. Larger orders need a separate delivery quote. Protect both ends and attach a copy of each carton’s own label near each end.

## Verify pricing before booking

For a real quote in a controlled environment, set `SHIPPING_MOCK=false` and `TUFFNELLS_ENABLED=true`. Leave `TUFFNELLS_BOOKING_ENABLED=false`. In the backend directory, check the divider bar against a Birmingham destination.

```sh
php artisan shipping:check-carrier tuffnells --product=50 --postcode="B1 1BB"
```

To compare divider bar orders, run this in the backend directory. The overrides apply only to this command.

```sh
TUFFNELLS_ENABLED=true TUFFNELLS_BOOKING_ENABLED=false php artisan shipping:check-carrier tuffnells --product=50 --postcode="B1 1BB" --quantities=1,30,50,147,148,149,294
```

Each quantity uses the checkout packing rules and a separate price request. The packing column shows the parcel count, dimensions in cm and weight in kg per parcel. Check these against the boxes you actually dispatch. The per-bar delivery cost includes VAT. Savings compare the quoted order total with sending each bar in its own order using the new single-bar quote.

Compare the result with **Get a price** on the same account using matching postcodes, parcel measurements, destination type, collection option and service. Check a single bar, a partial and full bundle, multiple boxes and a mixed basket in checkout. If any required service is unavailable, the customer needs a delivery quote for the order.

- Tuffnells uses the greater of actual kg and packed length × width × height in cm divided by 5,000, rounded up to whole kg per item. The QA trial carton has a volumetric weight of 7.8 kg, giving a minimum chargeable weight of 8 kg per carton.
- The shop charges the account's net `subtotalPence` in GBP. The carrier bills Midia the gross `totalPence`, including VAT. Check both amounts and any regional or collection fees. Standard prices include fuel.
- Checkout uses residential pricing when the delivery company is blank. Entering a company requests business delivery. Confirm this matches the delivery location.
- The shop caches a quote for 45 minutes. Booking supplies the gross `expectedTotalPence`. A `409 price_changed` response stops the Tuffnells booking. Other carriers may already be booked. Check their status separately and keep the customer's payment unchanged.

## Book and recover shipments

Enable `TUFFNELLS_BOOKING_ENABLED` only when ready for real consignments. Check the paid, active delivery order and its packed boxes in **Admin → Orders → Shipping**. A mixed order may book more than one carrier.

| Carrier response | Staff action |
| --- | --- |
| `402 payment_required` | Pay Tuffnells through the secure Stripe link in admin. Keep this link private. The customer's shop payment is separate. Tuffnells books the collection when the carrier payment completes. |
| `201 Created` | Verified invoice terms allow immediate booking. Check the tracking number, collection and labels. |
| `409 price_changed` | Review the cost in the Tuffnells account. If approved, book there with the same order reference. Enter the tracking number in admin and select **Link booking**. The shop blocks retries at the old price. |
| Timeout or unclear result | Use **Find and link booking**. Sending another booking request can create a duplicate, even with the same order number. |

### Find an existing booking

The shop sends the full Midia order number as `externalRef` (up to 120 characters). The printed `reference` is limited to 60 characters. Neither field prevents a duplicate booking. Signed updates and tracking checks use the full reference when available.

1. If the booking request timed out or you already paid Tuffnells, select **Find and link booking**. The shop searches the account's consignments for an exact `externalRef` match and verifies a single match by its TN tracking number. This action cannot book or pay for a shipment.
2. With no match, several matches or an incomplete search, check the Tuffnells account. Unpaid card checkouts do not appear as consignments. Use the original payment link only if you know payment is still due. Contact Tuffnells if the result is unclear. An empty search does not make a repeat booking safe.
3. If you know the correct TN, enter it and select **Link booking**. The shop checks the account and order number before linking. Manual bookings without an `externalRef` need an exact order number in the label reference. Once linked, missing labels can be retrieved without creating a new booking.

The search requests up to 10 pages of 50 records, with a 12-second limit for the list. The guide documents the `cursor` request parameter but omits the list response example. Before relying on this search, check the list format and `nextCursor` against the live account using read-only requests. If the account exceeds the search limit, use the verified TN directly.

Download the private PDF from admin. It contains one 6 × 4 inch page per item. For a long box, print **that box's page twice** and attach one copy at each end. Check the parcel numbers on multi-box orders.

## Cancellation

The account team described cancellation as available until collection. The API guide (page 8) and [published terms](https://www.tuffnells.co.uk/terms) give an earlier online deadline. **Cancel before midnight UK time on the night before collection.** Same-day collections cannot be cancelled online. A successful cancellation refunds the carrier card payment or removes the invoice charge. Check the carrier response before assuming a cancellation succeeded. Contact Tuffnells if the deadline has passed. Handle any customer refund separately.

## Collection charges and account terms

The account team confirmed that app bookings to different delivery addresses each incur a collection charge, even with the same collection address and date. Business rates include collection per consignment. Use the quoted cost for each order and assume no saving for a shared collection.

There is no minimum spend for API use. Minimum invoice charges, spending commitments and additional fees for credit accounts remain unconfirmed. The account team expects to provide more information in 2027. Review the written terms before switching from payment by card.

The account team supplied *Tuffnells API and webhooks* (pp. 1–9). See also [packing](https://www.tuffnells.co.uk/help/packing-and-labelling), [volumetric weight](https://www.tuffnells.co.uk/help/volumetric-weight), [terms and refunds](https://www.tuffnells.co.uk/terms) and [shop carrier routing](carrier-api-integration.md).
