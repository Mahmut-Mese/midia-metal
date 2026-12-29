# QA deployment

Only pushes to `qa` in `Mahmut-Mese/midia-metal` deploy
`https://test.midiametal.com`. The other deployment workflows and their targets
are independent. This branch starts from Irfan's `content` commit
`50ca8f576ecbca84fc66970f0eee918145924257`.

## Pipeline

1. Validate repository, branch and push event; test deployment guards.
2. Run frontend ESLint, Astro type checks, Vitest and Node runtime tests.
3. Run PHP formatting checks and the backend suite with both SQLite and MySQL 8.
4. Run Playwright browser regressions against isolated local test servers.
5. Build the QA frontend once, validate SSR/admin assets, and package the clean
   source commit with locked production Composer dependencies and a SHA-256
   inventory. Retain the verified artifact for 14 days.
6. Check the restricted SSH gate with `qa-status` before sending any archive.
   Upload that same archive over pinned SSH, verify it again, and prepare a new
   release. Install locked production Node dependencies on the server and check
   the native image runtime. Verify the actual database and authenticated user.
7. Back up only the dedicated QA database, validate the compressed backup, apply
   permitted migrations, and cache Laravel configuration/routes/views.
8. Atomically switch the common `current` link for PHP and Node. Resolve the new
   active backend and rebuild its Laravel configuration with Hostinger PHP 8.3.
   Validate a private cache file before replacing the active one, then confirm in
   a fresh process that Laravel loaded it and connected to the QA database.
   Restart only the QA runtime. Verify release/commit headers, frontend and database health,
   public pages, CSRF cookie, an image and an available product PDF.
9. After recording a successful deployment, keep the latest three ready QA
   releases and compress older releases and finished failed attempts.

Any required CI failure prevents deployment. Workflow concurrency queues up to
100 runs without cancelling an active deployment. The server also uses a lock.
On transient SSH failures, the runner retries status checks and uploads twice,
after 2 and 5 seconds. Each upload starts at byte zero with the same checksum.
The runner never repeats `qa-deploy` automatically. If that connection drops,
check the deployment record, active release and both health endpoints first.
A deploy-only retry reuses the successful release job's artifact. Each attempt
has a distinct release ID: `qa-<commit-prefix>-<run-id>-<attempt>`.

## Private configuration

The GitHub environment `qa` allows only branch `qa` and contains:

| Setting | Purpose |
| --- | --- |
| Secret `QA_DEPLOY_TARGET` | Private target JSON matching `target.example.json` |
| Secret `QA_SSH_PRIVATE_KEY` | Dedicated QA key |
| Secret `QA_SSH_KNOWN_HOSTS` | Host keys verified against the hosting panel |
| Variable `QA_DEPLOY_ENABLED` | Must be `true` after provisioning; `false` stops deployments |

Optional repository variable `QA_STRIPE_PUBLISHABLE_KEY` supplies a Stripe test
publishable key at build time. It is not an environment variable because the
build job does not receive deployment secrets. Server-side Stripe test secrets
must be configured separately before payment integration testing. Initial QA
setup uses logged email and mock shipping; it does not send real email or create
shipping labels.

Connection identifiers and credentials are excluded from Git:
`target.json` in this directory, root `qa-ssh.local.env`, and root
`qa-bootstrap.local.env`. The latter is the local handover file for the database
connection, stable app key and unique initial QA administrator credentials.
Do not put secrets directly in `.gitignore`; it contains their filenames only.

The approved account is also pinned by a digest in both Python and PHP guards.
The target requires this exact domain and a QA database/user belonging to the
same account. A copied workflow cannot redirect deployment to another account.

## Server layout and provisioning

Within this domain only, the private `.midia-qa` directory contains:

```text
control/                 trusted SSH gate, release controller and validators
incoming/                verified uploaded archives
releases/<release-id>/   frontend, backend and release manifest
release-archives/        private compressed QA releases, checksums and receipts
current -> releases/<release-id>
backups/                 private QA-only compressed database backups
shared/
  target.json            private target identity (0600)
  provisioned.json       account/repository/domain/routing marker
  backend.env            stable Laravel configuration (0600)
  mysql.cnf              QA-only [client] host/port/user/password (0600)
  qa-bootstrap.env       unique first-use administrator credentials (0600)
  storage/               persistent uploads, sessions, caches and logs
  deployments/           private per-attempt outcomes and health-check results
```

Provisioning requires a new empty database and a database user granted access
only to that database, PHP 8.3 with the app's extensions, Node 22, Python 3.9 or
newer, and `mysqldump`. No root database credentials are used. Per-user MySQL
defaults are rejected to prevent them from overriding the QA backup target.

`public_html/.htaccess` is rendered from `web.htaccess.template` with the private
root substituted. API and Sanctum requests dispatch through
`public_html/__qa_laravel__/index.php`, installed from `php-entry.php`, with the
adjacent `php.htaccess`. Node handles frontend pages and bundled static assets.
`public_html/storage` links only to shared public uploads, where
`storage.htaccess` disables script execution and directory listing. Laravel
source, vendor files, environment files and backups stay outside the web root.

The dedicated key's `authorized_keys` entry uses `restrict` and a forced command
of `/bin/sh <absolute QA root>/control/ssh-gate.sh`. The launcher probes the
provider's Python 3.11 path, the system Python 3 path and versioned Hostinger
Python 3.10+ binaries. It checks Linux process descriptor support and starts
the adjacent `ssh-gate.py` once. Only the Python gate reads the requested
command. It accepts `qa-upload`, `qa-deploy` and `qa-status` with validated
arguments. Other keys are preserved. Initial provisioning and later trusted
controller/routing updates require an owner maintenance connection. Merely
pushing updated controller files does not replace installed trusted control
files.

When updating these controls, hold `deploy.lock` and keep private copies of the
previous files. Install the cache-aware `verify-backend.php` before
`remote-release.py`, then install `ssh-gate.sh` alongside `ssh-gate.py` (0600).
Verify `SSH_ORIGINAL_COMMAND=qa-status /bin/sh "$QA_ROOT/control/ssh-gate.sh"`
as the site owner before switching the restricted command. The launcher must
also reject unknown commands. Preserve the key and all its restrictions.

If **Check QA SSH gate** reports that `qa-status` was not found, stop and
verify the dedicated public key against its owner-held fingerprint. The three
QA commands are messages handled by the forced command. They are never
installed as shell executables. From the owner's maintenance account, check
for duplicate or unrestricted entries for that key, the absolute Python 3
path, and the trusted gate under the QA site's private `.midia-qa/control/`.
Restore only the verified QA key's restricted binding, preserving all unrelated
keys and any additional restrictions. If the key had unintended shell access,
revoke and replace it with a dedicated restricted key and update the GitHub
`qa` environment secret before retrying. Never use a general maintenance key
for deployments. A valid gate returns the current release and commit, or an
explicit uninitialized state on first use.

Hostinger can retain an old Node process after a deployment
([hosting guidance](https://www.hostinger.com/support/how-to-fix-changes-not-showing-after-a-node-js-deployment-at-hostinger/)).
The controller checks the process owner, Node executable and exact managed QA
release directory before signalling a stale worker. Linux process descriptors
bind the signal to that process; no account-wide process-stop command is used.
Activation preserves workers belonging to the new release, and rollback applies
the same scope checks. Static images may lack release headers after CDN delivery;
their MIME type and image signature are checked instead. Frontend, API and PDF
responses must still identify the exact release and commit.

## Database changes and recovery

The exact existing migration baseline is allowed only for the initial empty
database. The first deployment then runs `QaBootstrapSeeder` once, creating
labeled sample content and a unique administrator. The bootstrap password must
be 20–72 bytes and include a punctuation mark or symbol. Allow maintenance access
for [staff enrolment](../../../docs/amazon-security-rollout.md) before switching
versions. Existing users also require job assignment and MFA enrolment.
Routine deployments preserve
data and never run `migrate:fresh`, generic seeders, or database restores.

For a future migration, add its file hash and an explanation to
`migration-policy.json` under `backwards_compatible`. Review that it preserves
the previous app's behavior. Destructive or incompatible migrations need a
separate maintenance procedure. Applied migration files may not be edited or
removed. A failed initial migration/bootstrap requires deliberate recovery;
the pipeline will not treat a partly initialized database as empty.

If the active cache refresh or health checks fail, the controller restores the previous common
release link only when the schema remains compatible and the link still points
to its own candidate. It rebuilds and verifies the restored release's cache,
then checks its HTTP responses against its original manifest and commit.
A failed first activation removes only that candidate's
link. It never reverses database changes automatically.

### QA release retention

The trusted controller loads `control/retention.py` only after the deployment
passes its health checks and records success, while it still holds `deploy.lock`.
Install that helper privately (0600) with the controller on the QA host.
Ready releases are ranked by successful completion time and checked against their
manifests, installed runtimes and shared links. The active release and direct
rollback must match the two newest ready releases. Fewer than three ready
releases disables cleanup. Failed deployments never trigger cleanup.

Each archived release gets a private `<release-id>.tar.gz`, a SHA-256 file and a
`.verified.json` receipt. The controller checks every file, directory and link,
then checks the published checksum and source tree before removing the inactive
copy. Shared data stays outside the archive. Keep the directory private (0700)
because cached configuration may contain secrets. Archives, incoming packages
and database backups have no automatic expiry.

Look for `retention` in the deployment result. A skipped or deferred cleanup
leaves the successful deployment active. Check for a running worker, an unfinished
deployment record or an existing archive before retrying. Never overwrite an
archive to resolve a conflict. To recover an older build, verify its checksum
and extract it under `releases/` while holding the deploy lock. Some earlier
receipts also name a separate dependency archive. Check its SHA-256 and extract
it under that build's `frontend/`. Verify shared links and schema compatibility
before activating any recovered build. Failed or interrupted attempts are
diagnostic copies only.

On a failed release, look for **QA deployment failed** in the GitHub Actions
annotations. The runner reports the step and a recognized failure category
without copying raw SSH output. A generic refusal means the server did not
supply a more specific reason. For a failed deploy job, use its numeric job ID
to read the annotation with GitHub CLI from the repository root.

```sh
gh api "repos/{owner}/{repo}/check-runs/JOB_ID/annotations" --jq '.[] | select(.title == "QA deployment failed") | .message'
```

Inspect the GitHub run, its browser diagnostics, and the private deployment
outcome to identify the failing stage. Set `QA_DEPLOY_ENABLED=false` to stop new
deployment jobs while investigating. Prefer reverting the source change and
pushing to `qa` so the complete checks run again. Re-run a failed deploy job only
after fixing an infrastructure issue; it uses the previously verified artifact.

For manual recovery, the owner must inspect the recorded previous release and
migration compatibility before atomically changing `current` and touching that
release's `frontend/tmp/restart.txt`. Do not restore a database over newer test
data without a deliberate recovery decision. Never use another account's
credentials, root path or database for these operations.

## Local checks

Use Node 22 and PHP 8.3 for parity with CI:

```sh
npm ci
npm run lint
npm run check -- --config .github/deploy/qa/astro.config.mjs
npm run test
node --test .github/deploy/qa/runtime.test.mjs
python3 -m unittest discover -s .github/deploy/qa -p 'test_*.py' -v
cd backend
composer install
vendor/bin/pint --test
php artisan test
```

From the repository root, install Chromium with `npx playwright install chromium`
and run `npm run test:e2e`. These use isolated test state. GitHub also runs the
backend against its disposable MySQL service; local SQLite alone does not cover
MySQL behavior.
