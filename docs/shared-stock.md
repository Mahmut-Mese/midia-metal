# Shared stock for Amazon UK and eBay UK

## Admin controls

In **Sizes & variants**, enable **Track Stock** and enter the price and physical count for each size or combination. Select eBay UK or Amazon UK under **Sales channels**. Each new offer uses its size's website price and available stock. Available units equal the count less active holds, safety stock and any dedicated reservations from older listings.

- Both channels can show eight when eight units are available. If one channel sells five, each can then show three.
- Previously saved marketplace price overrides and stock limits still apply. A limit of two displays two when three are available and one when one is available. A zero limit pauses that channel. Clones start with zero physical stock and use their own price and available stock.
- A private draft does not change an active offer. Confirm the publication step and channel approval separately. The QA Amazon sandbox uses static samples. It cannot receive real orders.
- Older approved listings retain their dedicated reservations. To move one to shared stock, withdraw it, reconcile outstanding orders, confirm closure and review the draft before approving again.

Independent checkouts can sell the same last units before an update arrives. Keep a safety buffer for fast-moving products and check exceptions in Orders. A shortage requires a count and review before raising quantities. Refunds alone never add sellable stock.

## Connecting the order events

Finish the [seller order setup](order-sync.md) and [offer reconciliation](seller-listings.md) first. Keep live credentials and subscriptions off QA. Use a separate secret per receiver and environment. All secrets belong in server configuration. Never log signed requests or order bodies.

1. **eBay.** Set `EBAY_UK_ORDER_VERIFICATION_TOKEN` to 32–80 random letters, digits, underscores or hyphens. Set the Notification API destination to the exact HTTPS `APP_URL` followed by `/api/webhooks/orders/ebay-uk` with the same token. The endpoint answers the GET challenge when the eBay import switch is on. Subscribe the verified seller to [ORDER_CONFIRMATION and ORDER_CANCELLATION_ACTIVITY](https://developer.ebay.com/develop/api/sell/notification_events) where available. The cancellation subscription needs the additional `sell.cancellation.read` scope, and the order subscription needs Sell Fulfillment read access. The receiver checks the eBay signature against the eBay public key, the topic and seller. A cancellation request only prompts a read. Only a confirmed cancellation releases eligible holds.
2. **Amazon.** Create a dedicated standard SQS queue with a restrictive delivery policy and dead-letter queue. Subscribe to [ORDER_CHANGE](https://developer-docs.amazon.com/sp-api/docs/notification-type-values) for the UK seller. Install [the relay](../scripts/amazon-order-events.mjs) as a Node.js Lambda, handler `amazon-order-events.handler`. Connect that queue as the trigger, enable `ReportBatchItemFailures`, use batch size one and no batching delay. Set `MIDIA_ORDER_ENDPOINT` to the HTTPS site origin followed by `/api/webhooks/orders/amazon-uk`. Configure the same `AMAZON_UK_SELLER_ID` and random `AMAZON_UK_ORDER_EVENT_SECRET` of at least 32 bytes on Lambda and Laravel. The relay sends only signed UK order references. The endpoint checks the seller, marketplace, signature and timestamp.
3. Refresh the active Laravel configuration cache. Check the delivery and retry logs with authorised test accounts before enabling any live offer. Verify the seller account, import status, listing permissions and approval for each SKU separately. Enabling notifications alone grants no publishing or dispatch access.

## Timing and recovery

Midia records the event before acknowledging it. After the response, it retrieves the order from the seller API. Orders, website holds, cancellations, count changes and limits update the local balance or offer cap in a transaction. The same transaction queues the latest absolute quantity for each approved managed offer. The fast update reads the exact offer before sending a quantity change. It cannot create or withdraw offers or set prices.

Run the Laravel scheduler every minute for retry processing. Keep the five-minute production import and catalogue schedules as a backup. The import has a three-minute lookback delay. Marketplace delivery and processing can add further delay. A failed task is retried with increasing delays up to 15 minutes. An uncertain write is read back before the next decision. Unexplained stock reductions or changes in listing identity require review.

Monitor counts by channel, kind, attempts and due time for rows in `stock_sync_events` with `completed_at IS NULL`. Check seller verification, the seller order window, outstanding stock exceptions and approval before retrying. Completed order receipts expire after 14 days. The order and hold ledger still guards against duplicate deductions. For rollback, stop subscriptions and external writes, reconcile outstanding sales and shared offers first, and preserve the event table and listing columns.
