# Amazon sandbox in QA

Sign in as a QA Super Admin and open [Sales Channels → Amazon UK](https://test.midiametal.com/admin/sales-channels?view=amazon-uk). Choose **Run sandbox test**. Opening the page only reads the most recent preview.

The button exchanges the sandbox refresh token with Login with Amazon. All three Selling Partner API calls use GET on `sandbox.sellingpartnerapi-eu.amazon.com`. Amazon supplies [static examples](https://developer-docs.amazon.com/sp-api/docs/sp-api-sandbox), including a US listing for the UK query. The example has 100 units at USD 100.00 and the UK order has one unit at GBP 34.99. This verifies the sandbox flow only. Live seller access and publishing remain separate.

The QA cache holds a single preview per credential set for 24 hours. The exact UK order example requires Amazon's predefined query. The preview retains only the sample number, date, status, units and total with currency. A retry replaces the preview, including failed sections. No sample can enter the order, stock, dispatch, sales or live account verification workflows.

## Operations

- The QA guard requires the QA environment, `https://test.midiametal.com`, debug off and all four Amazon catalogue, publishing, order sync and dispatch flags off. The normal Amazon account and seller settings are unused.
- The private file lives at `.midia-qa/shared/storage/amazon-sandbox.enc`, outside the release and public storage. It contains a Laravel `Crypt::encryptString` envelope over JSON with only `client_id`, `client_secret` and `refresh_token`. The QA app key must decrypt it. Use owner-only permissions `0600`. Never place it in a build, repository, production environment or web form.
- For rotation, send the sandbox values over the pinned SSH connection via standard input. Encrypt in the QA Laravel process, verify the replacement privately and replace the file atomically. A changed credential set invalidates the previous result. Removing the file disables the button. Revoke credentials at Amazon if exposed.
- If a section fails, check that the sandbox app has access to the relevant API and compare the exact query with the current Amazon model. Keep response bodies and credentials out of logs. Never retry against a live endpoint.
