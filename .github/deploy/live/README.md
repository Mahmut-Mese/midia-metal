# Main-domain deployment and search indexing

These files deploy `https://midiametal.com` using Astro/Node 22 and Laravel/PHP
8.3 on the same Hostinger website. They do not change the existing QA pipeline.
Only the live build can enable search. Set MIDIA_SEARCH_INDEXING=enabled in
the private live frontend environment and restart the worker. Leaving it unset
keeps pages excluded. The layout sets the robots meta tag and HTTP header
together. Login, admin, account, checkout, internal searches, errors, API
responses and private uploads retain their exclusions. Search directives do
not restrict access to a URL.

Live catalogue uploads use a stable ?v=1 image URL to avoid pre-launch
cached headers. Keep this version stable between deployments. No change to
the stored file path or the page canonical is needed.

## Build and check

```sh
node --test .github/deploy/live/runtime.test.mjs
npm run check -- --config .github/deploy/live/astro.config.mjs
API_BACKEND_URL=https://midiametal.com npm run build -- --config .github/deploy/live/astro.config.mjs
bash .github/deploy/live/validate-build.sh
```

Browser requests use `/api`. The server accepts only the explicitly configured
`API_BACKEND_URL=https://midiametal.com`; it never falls back to QA. Public pages
render at request time, so building does not require the live API to be ready.
`BUILD_TEST_MODE=true` permits loopback HTTP build fixtures only and is rejected
by the deployed runtime. Use `DIST_DIR` when validating a custom build directory.

## Manual deployment

1. Inspect and back up the main domain's current document root and configuration.
   Prepare a dedicated live database/user and persistent uploads, or explicitly
   resolve the intended data arrangement before activation. Do not silently
   share QA's database, credentials, storage or runtime. These files do not
   provision a database or copy content.
2. Create a private `.midia-live` directory next to `public_html`, containing
   `releases`, `shared` and `backups`. Stage each release under
   `releases/live-YYYYMMDDHHMMSS`; never overwrite an existing release.
   Hostinger's static file worker must be able to traverse the parents of the
   public storage symlink. Use mode `751` for `.midia-live` and `711` for
   `shared`; keep `.env`, `mysql.cnf` and database backups at `600`, and private
   backup directories at `700`. Public uploads retain readable file permissions.
3. Place the validated `dist`, package manifests and this directory's `server.mjs`
   in the release's `frontend` directory. Install locked production Node
   dependencies there and check `sharp` on the server. Create `frontend/tmp`.
   Place Laravel source and locked production Composer dependencies in `backend`.
   Link backend `.env` and `storage` to private live-specific shared paths; clear
   copied Laravel configuration caches and rebuild them with the live environment.
   Review and back up the selected database before any required migrations.
4. Write `release.json` at the release root with the exact repository, domain,
   release name and source commit (40 lowercase hexadecimal characters):

   ```json
   {"repository":"Mahmut-Mese/midia-metal","domain":"midiametal.com","release":"live-20261205220000","source_commit":"<40-character Git SHA>","indexing_enabled":true}
   ```

   Also record the deployed source changes and artifact checksum when the build
   includes uncommitted changes; the source SHA alone does not describe them.
5. Write a private `frontend/.env` containing the variables below. Install
   `php-entry.php` as `public_html/__live_laravel__/index.php` with `php.htaccess`
   alongside it as `.htaccess`. Render `web.htaccess.template` into the public
   root, replacing `@LIVE_ROOT@` with the absolute private live root. Link public
   `storage` to the live public uploads and put `storage.htaccess` in that uploads
   directory as `.htaccess`. Install `catalogue-images.htaccess` as the child
   `.htaccess` in `storage/app/public/uploads` and `storage/app/public/product-content`
   for live search. These two folders contain the public catalogue images.
   Leave the storage exclusion in place for quotes, labels and other files.
   Check an uploaded image and an inline image for an HTTP 200 without noindex.
   Do not leave the old placeholder index active.
6. Atomically point `.midia-live/current` to the prepared release and touch its
   `frontend/tmp/restart.txt`. Keep the previous release and document-root backup.
   Check the public health endpoint for the expected release. If Hostinger still
   serves the previous release, gracefully restart its old Node worker after
   verifying its owner, Node executable and physical release directory.
   If activation fails, restore only this deployment's previous routing/link;
   database migration rollback requires a separate reviewed decision.
7. Verify HTTPS and www redirects, `/_live/health`, homepage, shop, product,
   sitemap, API, login/CSRF, uploaded image and product PDF. Confirm main-domain
   canonical URLs and the directive for each route. Check that both sitemap
   feeds return 200 and that robots.txt links to the sitemap index. Public
   pages should return index, follow on live. Check that admin, account, cart,
   API and error responses still return noindex. Verify QA stays excluded.
   Install the storage rules before removing the old web root's blanket
   exclusion. Restore the corresponding web and storage rules together when rolling back.

## Daily DPD pickups

Install [dpd-pickup.sh](./dpd-pickup.sh) as a private, owner-readable
`.midia-live/shared/dpd-pickup.sh` outside the web root. The script follows
`current` across releases. In hPanel use two daily Custom entries,
`55 12 * * *` and `55 13 * * *` (UTC), with this same command in each.
Replace `ACCOUNT` with the live username.

```sh
/bin/sh /home/ACCOUNT/domains/midiametal.com/.midia-live/shared/dpd-pickup.sh
```

The script checks the server's Europe/London clock. At 13:55 local time it
runs the existing DPD Artisan command directly, avoiding PHP's disabled
`proc_open`. The other invocation exits with a skip message, as does
**Run now** outside 13:55. Remove any older direct DPD timer and avoid
running this alongside another scheduler that handles DPD.

Check each entry's last run and output in hPanel. In Admin Orders, look
for a booked collection date and reference. These entries only handle DPD
pickups and do not run tracking or Palletways.

## Environment

Frontend (private `frontend/.env`):

```env
API_BACKEND_URL=https://midiametal.com
NODE_ENV=production
MIDIA_RUNTIME_AUTOSTART=enabled
MIDIA_SEARCH_INDEXING=enabled
MIDIA_RELEASE=live-20261205220000
MIDIA_COMMIT=<40-character Git SHA>
HOST=127.0.0.1
```

Laravel requires its own app key, reviewed database credentials and storage.
On this host, the live MySQL connection uses the local socket at
`/var/lib/mysql/mysql.sock`. Verify the active database name when caching a
release configuration.
Set `APP_URL` and `FRONTEND_URL` to `https://midiametal.com`,
`SANCTUM_STATEFUL_DOMAINS=midiametal.com`, `SESSION_DOMAIN=null`,
`SESSION_SECURE_COOKIE=true`, a live-specific session cookie name, `APP_DEBUG=false`
and `FRONTEND_DEPLOY_TRIGGER_ENABLED=false`. Check copied absolute content/media
URLs against the final domain. Preserve existing payment, email and shipping
behavior unless separately configured; publishing does not enable those services.

No automated main-domain deployment or database provisioning is installed by
these templates. Keep QA and local builds excluded from search.
