# Amazon sandbox in QA

## Editing products

Open [QA Products](https://test.midiametal.com/admin/products) and choose a size and its sales channels. Read the warnings below the channel choices. Each selected size is checked separately.

- **Save draft** leaves a published product and its stock untouched. New drafts stay hidden and get permanent size IDs. Reopen a new draft to fill in marketplace details and turn on **Active** when ready. Admins share one draft per product. A stale editor cannot overwrite someone else's draft or newer stock.
- **Publish** saves an active product to the QA website and checks each selected destination. For example, a missing Amazon category skips that Amazon size without blocking the website or eligible sizes. Invalid product data or conflicting inventory must still be corrected before saving. Clearing **Active** on a published product changes the action to **Make inactive**, which hides it from the QA website.
- Eligible Amazon sizes send a title, SKU, planned quantity and GBP price to the EU sandbox. An explicit marketplace price overrides the website price. The [static Listings Items response](https://github.com/amzn/selling-partner-api-models/blob/main/models/listings-items-api-model/listingsItems_2021-08-01.json#L1337-L1374) acknowledges a simulated submission. It cannot verify the submitted values or create a listing in Seller Central. Amazon stock is never reserved by this test.
- [Sales Channels → Amazon UK](https://test.midiametal.com/admin/sales-channels?view=amazon-uk) shows the current revision's result and local blockers. After a failed simulation, verify the sandbox connection and use **Publish** again. There is no automatic retry. Only an eligible eBay sandbox selection can be approved for sync, which reserves its units. It still requires the existing verified account, stock, seller snapshot and sync checks. Google publication is disabled on QA.

## Choosing a category

In **Marketplace details and listing matches**, open **Amazon UK category**. Search by name or ID, or browse a group. Suggestions use the product name and require an explicit choice. Each size keeps its own selection. Clear a choice to return to the missing-category warning.

The shortlist uses UK browse node IDs checked in [SellerMagnet’s UK category explorer](https://sellermagnet-api.com/amazon-categories/uk). You can enter another ID manually. Names from earlier drafts remain editable and stay local. A numeric ID is sent as a [recommended browse node](https://developer-docs.amazon/sp-api/docs/get-recommended-browse-nodes-or-item-type-keywords) in a sandbox submission. The simulator cannot validate whether Amazon accepts that node for a particular product type. Confirm it in Seller Central before going live.

Google Shopping and Google Ads share one Merchant Center feed. [Google assigns categories automatically](https://support.google.com/merchants/answer/6324436?hl=en-GB). No manual Google category is required for this catalogue.

## Read-only samples

Sign in as a QA Super Admin and open **Sales Channels → Amazon UK**. Choose **Refresh samples**. Opening the page only reads saved results.

The button exchanges the sandbox refresh token with Login with Amazon. All three Selling Partner API calls use GET on `sandbox.sellingpartnerapi-eu.amazon.com`. Amazon supplies [static examples](https://developer-docs.amazon.com/sp-api/docs/sp-api-sandbox), including a US listing for the UK query. The example has 100 units at USD 100.00 and the UK order has one unit at GBP 34.99. This verifies the sandbox flow only. Live seller access and publishing remain separate.

The QA cache holds a single preview per credential set for 24 hours. The exact UK order example requires Amazon's predefined query. The preview retains only the sample number, date, status, units and total with currency. A retry replaces the preview, including failed sections. No sample can enter the order, stock, dispatch, sales or live account verification workflows.

## Operations

- The QA guard requires the QA environment, `https://test.midiametal.com`, debug off and all four Amazon catalogue, publishing, order sync and dispatch flags off. The normal Amazon account and seller settings are unused.
- The private file lives at `.midia-qa/shared/storage/amazon-sandbox.enc`, outside the release and public storage. It contains a Laravel `Crypt::encryptString` envelope over JSON with only `client_id`, `client_secret` and `refresh_token`. The QA app key must decrypt it. Use owner-only permissions `0600`. Never place it in a build, repository, production environment or web form.
- For rotation, send the sandbox values over the pinned SSH connection via standard input. Encrypt in the QA Laravel process, verify the replacement privately and replace the file atomically. A changed credential set invalidates the previous result. Removing the file disables the button. Revoke credentials at Amazon if exposed.
- If a section fails, check that the sandbox app has access to the relevant API and compare the exact query with the current Amazon model. Keep response bodies and credentials out of logs. Never retry against a live endpoint.
