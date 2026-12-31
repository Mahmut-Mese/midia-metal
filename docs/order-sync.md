# UK marketplace order imports

The Laravel command `channels:sync-orders` imports Amazon UK and eBay UK order changes into the existing admin Orders view. It updates local orders, inventory and revenue. It sends no listings, shipping confirmations, refunds, customer messages or payment requests. Seller dispatch and listing writes have their own switches.

## Set up one seller at a time

1. Apply the channel migrations and configure a persistent database, application key, shared cache with locking and the Laravel scheduler. Run `php artisan schedule:run` every minute. Production schedules this command every five minutes, before the seller listings task.
2. Configure the seller credentials privately in Laravel and enable `CHANNEL_ACCOUNT_CHECKS_ENABLED`. Order imports require a verified account in production. QA, local and testing environments skip imports. Keep live credentials out of QA.
3. For Amazon, set `AMAZON_UK_SELLER_ID`, `AMAZON_UK_LWA_CLIENT_ID`, `AMAZON_UK_LWA_CLIENT_SECRET` and `AMAZON_UK_REFRESH_TOKEN`. Authorize the UK merchant account for Sellers and Listings Items reads, Orders 2026-01-01 with proceeds, and Finances 2024-06-19 transactions. The initial account check only confirms participation and listing access.
4. For eBay, set `EBAY_UK_SELLER_ID` to the seller identifier returned on orders, plus `EBAY_UK_CLIENT_ID`, `EBAY_UK_CLIENT_SECRET`, `EBAY_UK_REFRESH_TOKEN` and the exact `EBAY_UK_STANDARD_SERVICE` code. The token must allow identity, account and Sell Fulfillment order reads. Use the same seller for all operations.
5. Check the target account, then enable only its import switch and refresh cached configuration. Use `AMAZON_UK_ORDER_SYNC_ENABLED=true` or `EBAY_UK_ORDER_SYNC_ENABLED=true`. Both default to false. Leave marketplace dispatch and listing writes off while reconciling the first import.

Run these commands from `backend`, replacing `amazon-uk` with `ebay-uk` for the other seller.

```sh
php artisan channels:check-accounts amazon-uk
php artisan channels:sync-orders amazon-uk
```

Review the seller portal alongside Admin → Orders. Check seller, SKU, order count, payment, dispatch deadline and reserved units. A successful account check alone cannot establish access to order or financial data. Live provider contracts still need verification with authorized accounts. Keep existing seller-managed orders in the seller portal until reconciled.

## Order notifications

The [shared stock setup](shared-stock.md) explains how to receive individual order changes between scheduled checks. Keep the polling jobs running for reconciliation.

## Processing and recovery

- The first order window covers approximately the last 24 hours of **changes**, ending three minutes behind UTC. The importer has no automatic historical backfill. Reconcile older open orders separately at cutover.
- Later windows resume from the last completed time, with five minutes of overlap. Each run processes up to one 100-order page per seller. The command reports when further pages are pending. The next scheduled run resumes the same window. Amazon financial transactions have their own checkpoint and a three-day overlap for delayed posting.
- Each order commits with its inventory changes in one transaction. Retrying a page reuses the same order and stock holds. A malformed order, wrong seller, non-GBP amount or failed API call stops that page. Inspect the seller account and permissions, resolve the cause and rerun. A seller account change requires reconciliation of the existing checkpoints and reservations first.
- Stock increases require a complete order window ending within 15 minutes and no unresolved shortage or conflicting order. An incomplete Amazon finance page can be retried separately by the next normal run. Its checkpoint is independent of stock freshness.
- Orders on approved shared listings hold units from the same balance as website orders. Earlier dedicated listings consume their reserved units. A pending payment can hold units without triggering shipment. Shortages block increases and are retried after restocking. Orders created before approval, external lines and marketplace-fulfilled orders stay outside automatic stock handling.
- For mixed baskets, only managed lines reserve stock. Handle mixed baskets, split lines, special programmes, ambiguous changes and unsupported shipping services in the seller portal. A confirmed cancellation releases an unbooked hold. A cancellation after booking or a conflicting shipment leaves stock on hold for review. A confirmed shipment consumes held physical stock once.
- eBay uses completed refund amounts or its full-refund status. Amazon uses distinct released refund transactions with a recognised gross refunded-sales breakdown for imported orders. Unknown amounts remain unreconciled. Verify partial, deferred and exceptional refunds in the seller portal. Refunds never automatically restock returned goods.
- The importer keeps order references, SKU, timing, financial and fulfilment data. It discards raw responses, buyer details, addresses, notes and vendor titles. Continuation tokens are encrypted. Logs and command errors omit provider bodies and credentials.

Disable the affected import switch and refresh cached configuration to stop processing. Preserve the checkpoints and inventory ledger. This leaves previously imported orders and existing stock holds in place.

## Local test

```sh
cd backend
php vendor/bin/phpunit tests/Feature/MarketplaceOrderSyncTest.php
```

The test suite uses an in-memory database, fabricated credentials and strict HTTP fakes.
