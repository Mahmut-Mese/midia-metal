# eBay UK setup

Start with the UK sandbox seller and an isolated local database. The application uses the eBay GB marketplace, GBP and UK Trading site 3. Keep the production file empty until live setup.

| Laravel environment | eBay target | Settings source |
| --- | --- | --- |
| `local` | `sandbox` | Project root `ebay-sandbox.env.local` when present, otherwise `backend/.env` |
| `qa` | `sandbox` | QA shared Laravel environment only |
| `production` | `production` | Production shared Laravel environment only |

The local file supplies the eBay settings and the account check switch. Keep one set of credentials per environment. Unsupported combinations block requests. The default target is sandbox, so an existing live installation must set `EBAY_UK_ENVIRONMENT=production` explicitly before upgrading. The production template `ebay-production.env.local` is never loaded automatically. Both files belong outside public directories, with permissions `0600`. Git ignores them. Future checkouts can copy the eBay section and account check switch from `backend/.env.example` into a private file.

## Check your keys

Fill the sandbox file from [eBay Application Keys](https://developer.ebay.com/my/keys). Use the values from a single sandbox keyset.

| eBay field | Private setting |
| --- | --- |
| App ID | `EBAY_UK_CLIENT_ID` |
| Dev ID | `EBAY_UK_DEV_ID` is optional for reference. The OAuth client never sends it. |
| Cert ID | `EBAY_UK_CLIENT_SECRET` |

Run these commands from the project root. Use a fresh terminal after editing settings. Clear the local Laravel configuration cache if it was previously built.

```sh
cd backend
php artisan config:clear
php artisan ebay:connect --check-app
```

The check requests an application token and discards it. It needs only the App ID and Cert ID. All remaining commands run from `backend`.

## Authorize a UK seller

1. In eBay's [authorization guide](https://developer.ebay.com/develop/guides/sell/authorization), follow the instructions for **User Tokens** under the sandbox App ID. Configure an OAuth redirect with the privacy policy, accepted and declined URLs. Use an HTTPS acceptance page you control that preserves the query string and keeps authorization codes out of access logs and analytics. Enter the generated **RuName** in `EBAY_UK_REDIRECT_URI`.
2. Set `EBAY_UK_SELLER_ID` to the test seller identifier that matches `sellerId` on orders. Use a UK sandbox seller with UK business policies. Keep `CHANNEL_ACCOUNT_CHECKS_ENABLED=true` and all sync, publish and dispatch switches off.
3. Run `php artisan ebay:connect`. Open the consent URL in a private browser window and sign in as the intended sandbox seller. Paste the full resulting HTTPS address into the hidden prompt in the same terminal. Keep the address private. The command checks the returned state, exchanges the code once and saves a single quoted line in `backend/.env.ebay-sandbox-token.local`. It refuses to overwrite an existing file.
4. Replace the empty `EBAY_UK_REFRESH_TOKEN` line in the sandbox settings with that line. Keep the quotes to preserve special characters. Remove the temporary token file once copied. The client obtains fresh access tokens using this grant. If the grant is revoked or expires, repeat consent.
5. Run `php artisan channels:check-accounts ebay-uk`. Confirm the seller is verified under **Admin → Sales Channels → eBay UK (Sandbox)**. Add `--status` to the command for a local status check without contacting eBay. The check verifies identity and UK account access. Inventory and order permissions are exercised separately.

Default consent requests the Trading API scope and read access to identity, account, inventory and fulfilment. When ready for sandbox publishing, repeat consent with `php artisan ebay:connect --publish` and replace the token. This requests inventory write access while keeping fulfilment read-only. Granting permissions leaves the local feature switches unchanged.

## Test one SKU

Run sandbox jobs manually. Use separate local or QA storage, cache and database. Even a read-only offer sync replaces the local seller snapshot. Importing orders changes local revenue, reservations and stock.

On QA, **Recheck** in **Sales Channels → eBay UK (Sandbox)** also refreshes the offer snapshot when offer reads are enabled and the seller check passes. Refresh it before matching listings if the snapshot is over 15 minutes old. A failed refresh keeps the previous snapshot and shows a separate warning. The published count includes only offers linked to approved Midia products.

1. Set `EBAY_UK_OFFERS_ENABLED=true`, recheck the account, then run `php artisan channels:sync-listings ebay-uk --read-only`. Compare the seller's legacy and Inventory listings.
2. Enter the exact shipping service code in `EBAY_UK_STANDARD_SERVICE`. Set `EBAY_UK_ORDER_SYNC_ENABLED=true` and run `php artisan channels:sync-orders ebay-uk`. Reconcile any open orders. [Order import details](order-sync.md) cover the time window and exception handling.
3. For new offers, supply the sandbox location key and the seller's UK payment, fulfilment and return policy IDs. In Marketplace details, open the eBay UK category chooser. Search by name, review suggestions for the product or browse to the final category. Check its full path, select it and save the product. The editor stores the numeric ID for that size. Provide the product details, HTTPS image and any required item specifics. Follow the [listing checks](seller-listings.md).
4. With a publishing grant, enable `EBAY_UK_PUBLISH_ENABLED=true`. Refresh account, order and listing reads before approving that SKU in Admin. Run `php artisan channels:sync-listings ebay-uk` and verify the listing in the sandbox. Test a price change and stock change. Check a fresh read before any retry.
5. Use a separate sandbox buyer to test a purchase, cancellation and refund. Run order sync after each seller change. Sandbox orders carry the `EBY-SANDBOX-` prefix. Real DPD booking and tracking uploads are blocked. The automated shipping tests use simulated carrier and seller responses.

## Production later

Use a fresh production keyset, RuName, seller grant, location and policies. Merge the production settings into the site's private Laravel environment, preserving any shared switches used by other channels. Rebuild the Laravel configuration cache on the server and verify the active site's domain, database and eBay target before testing access. Never copy sandbox credentials, caches, records or approvals. The production scheduler runs enabled syncs automatically.

Begin with application and account checks. Repeat the seller consent steps for production in a private terminal. Use the production token file and recheck access after installing the grant. Review read-only listings and orders before enabling publishing. Request `--dispatch` only for a separately approved production dispatch rollout, together with `--publish` if both permissions are required. Live dispatch also requires the configured DPD credentials, carrier and service codes, and its own switch.
