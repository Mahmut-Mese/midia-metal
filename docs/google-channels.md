# Google Shopping and Google Ads

All switches default to off. Use the production Laravel backend for live integrations. The tests run against local HTTP fakes. Leave QA and development disconnected from the provider accounts.

## Before enabling

1. Apply the channel migrations and run the Laravel scheduler every minute with a shared lock-capable cache. Refresh the configuration cache after changing backend settings.
2. Configure Merchant Center account access and, separately, Google Ads access using the existing backend settings in `backend/.env.example`. Use a private credential file or OAuth for Merchant Center. Confirm Merchant API access, Google Ads developer access, account roles and any manager customer ID. Keep secrets out of the browser and repository.
3. Set `CHANNEL_ACCOUNT_CHECKS_ENABLED=true` and use `php artisan channels:check-accounts google-shopping` and, if applicable, `php artisan channels:check-accounts google-ads`. Check cached results with `php artisan channels:check-accounts --status`. A verified result lasts 24 hours. The scheduler refreshes account access.
4. Use an HTTPS `FRONTEND_URL` pointing to the verified UK shop. Confirm the store and product images are crawlable, prices include VAT, and shipping and returns are set in Merchant Center.

## Publish the UK catalogue

Set `GOOGLE_MERCHANT_SYNC_ENABLED=true` and provide a dedicated random `GOOGLE_MERCHANT_FEED_PASSWORD` of at least 32 characters. Create a separate scheduled full XML data source in Merchant Center for English, country GB and feed label GB. Use the exact HTTPS URL of the backend followed by `/api/google/merchant.xml`. Enter username `merchant` and the feed password in the fetch credentials fields. Never put credentials in the URL. Verify that the web server forwards Basic authorization and reports HTTPS to Laravel without a redirect. Disable intermediary caching. Keep the source separate from externally managed offers.

Select the desired drafts in Admin, supply each item's brand and GTIN or documented exemption, then inspect the price, delivery data and available quantity. Approve a single SKU first, replacing the placeholders below. Approve paid Shopping separately only after reviewing linked Merchant Center and Ads accounts and existing campaigns. Adding eligible inventory to an active campaign can incur spend.

```sh
php artisan channels:listing approve google-shopping SKU --confirm
php artisan channels:listing approve google-ads SKU --confirm
```

Each request builds one row per approved item, with a stable offer ID, current unit price and current website availability after reservations and marketplace allocations. The link preselects product options. Free listings use `utm_source=google&utm_medium=organic&utm_campaign=free_listings`. Paid redirects use `utm_source=google&utm_medium=cpc&utm_campaign=shopping`. Enable Ads auto-tagging and preserve these parameters and the appended click ID across redirects. Configure matching account-level delivery and return policies.

Fetch the source in Merchant Center and compare one variant's image, selected size, price, availability and destinations with checkout. The feed refreshes when Google fetches it. The five-minute scheduler polls processed offers in batches of 20, refreshing results after six hours. Admin shows GB approval and issue codes by destination. “Live” indicates Merchant Center approval, which does not establish ad impressions. Results older than one day expire.

To remove an item, use `php artisan channels:listing withdraw google-shopping SKU --confirm` and withdraw its `google-ads` draft separately if needed. Fetch the source again and verify removal in Merchant Center. A disabled feed or an unavailable account returns an error and can leave prior offers visible until expiry. For urgent changes, remove the offer or pause the campaign directly in Google.

## Ads reporting and conversions

| Backend setting | Effect |
| --- | --- |
| `GOOGLE_ADS_REPORTS_ENABLED=true` | Refreshes 90 days of Standard Shopping spend hourly for a GBP account on Europe/London time. Calendar days without spend count as zero after a complete response. Incomplete, stale or out-of-range periods show unavailable. |
| `GOOGLE_ADS_CONVERSIONS_ENABLED=true` and `GOOGLE_ADS_CONVERSION_ACTION_ID` | Uploads consented, paid website purchases with an encrypted-at-rest Google click ID to an existing import-from-clicks action owned by this customer. Review consent wording and prevent duplicate tracking with any other tags. |
| `GOOGLE_ADS_CAMPAIGN_CHANGES_ENABLED=true` | Allows a separate operator command to pause or enable an existing Standard Shopping campaign. Leave off during ordinary sync. |

Admin ROAS divides locally attributed paid Shopping sales after recorded refunds by Standard Shopping spend. It uses order dates. It can differ from Google's attribution and excludes Performance Max spend. Use a dedicated Standard Shopping account or compare campaign coverage before interpreting it.

The conversion job sends the checkout timestamp, Google click ID, order number, GBP total, action and consent indicator. It omits names, addresses and email. The job retries unconfirmed conversions after six hours with the same order number and action. It deletes the click record on confirmed success or after 89 days, including when uploads are off. Check scheduler warnings and `google_conversion_uploads` for attempts with no acceptance timestamp. Confirm imported conversions in Ads and reconcile later refunds there. This integration does not send refund adjustments.

## Manual campaign changes

Confirm the exact account, current campaign, budget, products and status in Google Ads first. Replace both ID placeholders with digits. Enabling a campaign **can spend money immediately**.

```sh
php artisan channels:google-campaign CAMPAIGN_ID pause --confirm=CUSTOMER_ID/CAMPAIGN_ID
php artisan channels:google-campaign CAMPAIGN_ID enable --confirm=CUSTOMER_ID/CAMPAIGN_ID --allow-spend
```

The command changes only the status of the named existing Shopping campaign. It cannot create campaigns or modify budgets. When a result is uncertain, check Ads before retrying. Disable `GOOGLE_ADS_CAMPAIGN_CHANGES_ENABLED` after use.
