# Amazon UK and eBay UK listings

Product saves prepare drafts. Publishing requires a production account check, complete offer and order reads, a channel switch, and approval for the individual SKU. Start with one seller and one SKU. Never use live grants in QA.

## Read the catalogue

1. Apply the Laravel migrations. Configure a shared lock-capable cache and run the Laravel scheduler every minute. The production scheduler imports orders before running the listing sync every five minutes. Refresh the configuration cache after changing settings.
2. Follow [UK order import setup](order-sync.md) for the private seller settings, account checks, stock and order reconciliation. Listing access is independent of dispatch.
3. For Amazon, grant the application access to the UK seller's Listings Items and Catalog Items APIs. Set `AMAZON_UK_OFFERS_ENABLED=true`. Keep `AMAZON_UK_PUBLISH_ENABLED=false` during review.
4. For eBay, the seller's OAuth grant needs Trading API access (`api_scope`) and Sell Inventory reads, in addition to the account and order grants. Set `EBAY_UK_OFFERS_ENABLED=true` and keep `EBAY_UK_PUBLISH_ENABLED=false`. Use a supported Trading API compatibility level in `EBAY_UK_TRADING_VERSION`.
5. Run these commands from `backend`. Substitute `ebay-uk` for eBay.

```sh
php artisan channels:check-accounts amazon-uk
php artisan channels:sync-orders amazon-uk
php artisan channels:sync-listings amazon-uk --read-only
```

Compare item counts, exact seller SKUs, GTINs, available units and GBP prices with the seller portal. Check legacy listings without usable identifiers manually. A failed page leaves the previous database snapshot in place. Duplicate or conflicting listings require review. Keep externally managed offers under the seller's control.

## Prepare offers

**Amazon UK** uses the seller SKU as the stable listing ID. A new merchant-fulfilled offer requires one UK catalogue ASIN matching the check-digit-valid GTIN and brand. Create or correct a missing, ambiguous or exempt catalogue entry in Seller Central first. The integration submits an offer against that ASIN and leaves the catalogue content intact. Only simple new-condition GBP consumer offers with one default fulfilment channel qualify for updates. Keep FBA, promotional schedules, business pricing and additional fulfilment channels under manual management. Amazon search supports at most 1,000 results per query. A reported larger or incomplete catalogue stops the sync.

**eBay UK** uses the Inventory API offer ID. The Trading API active list supplies read-only legacy matches, including variation SKUs. The inventory reader checks offers per SKU, so allow sufficient API quota. Multiple offers sharing stock, grouped items, auctions, pickup and distributed stock require seller review. Reconcile or migrate these items in Seller Hub before approving managed offers.

For new eBay offers, configure the seller's enabled `EBAY_UK_LOCATION_KEY` and the exact `EBAY_UK_PAYMENT_POLICY_ID`, `EBAY_UK_RETURN_POLICY_ID` and `EBAY_UK_FULFILLMENT_POLICY_ID`. Check UK fulfilment promises, returns, VAT and the account's out-of-stock setting before approving. Select **eBay UK** under **Sales channels**, then search or browse **eBay UK category** in **Marketplace details and listing matches** for each size. The editor saves the numeric category ID. Use a title of at most 80 characters including size, a public HTTPS image, a description, accurate dimensions and weight, brand and an EAN or UPC. Where permitted, document the exemption and provide an MPN. Supply any category-specific item details by exact SKU in the backend environment. For example, a steel filter could use the following settings.

```dotenv
EBAY_UK_ITEM_ASPECTS='{"SKU-1":{"Material":["Steel"],"Type":["Filter"]}}'
```

Brand, MPN and barcode fields come from the product. Additional aspects apply on creation only. Update category-specific content in Seller Hub for pre-existing offers.

## Publish, check and withdraw

Once the read-only results match, enable the relevant write switch and grant write access to Listings Items or Sell Inventory. Check available units, outstanding sales and the final selling price. An existing offer must match the approved seller SKU and quantity. New approvals use [shared stock and optional channel limits](shared-stock.md). The first command below authorises publishing and future stock and price changes for that SKU. The second processes all approved items on this seller account.

```sh
php artisan channels:listing approve amazon-uk SKU-1 --confirm
php artisan channels:sync-listings amazon-uk
```

Check the next snapshot and seller portal. Amazon accepts submissions asynchronously. Check both SKU and offer ID on eBay. An API acknowledgement does not guarantee that shoppers can buy the item. Reconcile a change in remote stock before attempting to raise it. Turning off the write switch pauses writes while existing offers can remain on sale.

To remove a listing, use `channels:listing withdraw amazon-uk SKU-1 --confirm`. This requests deletion of the Amazon seller listing or withdrawal of the eBay offer. Wait for a later sync to verify closure and a later order import to complete. After reviewing outstanding sales, use `channels:listing release amazon-uk SKU-1 --confirm` to confirm closure. This also releases any dedicated stock on older listings.

After an interrupted request, refresh with `--read-only` and inspect the seller portal before taking further action. An eBay failure may have left an inventory item or unpublished offer. Resolve partial records in Seller Hub first. Use the `adopt` action for a single matching confirmed creation, or `retry` only after confirming the previous change did not take effect. Both actions use the same SKU, seller and `--confirm` syntax as approval. Avoid repeating a create request after a timeout.

## Tests

From `backend`, run `php vendor/bin/phpunit tests/Feature/SellerListingsTest.php tests/Feature/SellerCatalogueTest.php`. These tests use simulated provider responses. Confirm current API grants, policy IDs, item requirements and response formats with the authorised seller before rollout.
