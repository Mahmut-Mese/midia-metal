# Midia Metal UK · Amazon API security rollout

The changes cover the staff application. They do not establish that the hosting provider, staff devices or Amazon account already meet every requirement. Use this checklist with the Amazon Solution Provider Profile. Record evidence privately and keep the form in draft while any required fact is uncertain.

## Before deploying

**Plan a staffed maintenance window.** When first adding MFA, the API rejects older admin sessions. Existing administrators start without a role or an authenticator. The first login after activation requires a fresh password when the previous password date is unknown. No default Super Admin is created. Customer sign-in is separate.

When upgrading an existing MFA installation, check the [role assignments](admin-access.md). Existing managers keep their access as Super Admins. Review former specialist accounts individually before granting the broader Admin role.

1. Confirm access to the QA maintenance terminal, a named Super Admin and a second authorised recovery operator. The restricted automated deploy key cannot run staff commands. Verify ownership of each staff account before assigning access.
2. Back up the database and the stable Laravel application key separately in access-controlled encrypted storage. Test restoration in isolation. Keep environment files, configuration caches and backups outside the public directory. Use owner-only file permissions and keep debug off. Changing the encryption key without preserving decryption access will invalidate enrolled authenticators.
3. Verify the web server enforces HTTPS before the browser loads the login page. Check valid certificates for the website and API, HTTP redirection at the edge, secure cookies, trusted reverse-proxy configuration, clock synchronisation and encryption on every remote database, queue and backup connection. Set the application and frontend URLs to the correct HTTPS site. Set secure session cookies and use persistent shared rate-limit storage.
4. Use the QA deployment process with the reviewed migration manifest. Deploy the frontend and backend together. The new migration adds nullable administrator security columns and a separate password-reset table. Older reset links stop working. Keep live marketplace credentials and live synchronisation disabled in QA.
5. Production password reset requires a configured delivery service and a trusted HTTPS frontend address. A mail transport that logs reset links is blocked. QA with logged mail requires the temporary-password path below. Do not send secrets through chat or tickets.

## Enrol staff

Use [Staff access](admin-access.md#staff-access) to manage staff after the first Super Admin is enrolled.

For the first Super Admin, confirm the account owner's identity and control of the work mailbox. Run these commands in the deployed Laravel `backend` directory from a trusted private terminal. Substitute the verified numeric account ID. The confirmation prompt shows the account before a change.

```sh
php artisan admin:access status
php artisan admin:access assign <id> super_admin
php artisan admin:access email <id>
```

- If no staff account exists yet, first run `php artisan admin:access add`. In local and QA environments this asks privately for a temporary password. In production, assign the role, then have the named user request a password reset. After they set a password, their next login sends the activation email automatically.
- Configure a private mail transport and the correct HTTPS frontend origin. The email action sends a link directly to the saved address. When mail delivery is unavailable, an authorised operator can use `php artisan admin:access enrol <id>` for an existing password-bearing account. Avoid terminal recording or CI output for activation commands.
- For staff who need the Admin role, use `php artisan admin:access assign <id> admin`. See [role permissions](admin-access.md).
- Deliver the activation code directly to the verified staff member. It expires in 15 minutes. Sign in with email and password, enter the activation code and scan the locally generated QR in an authenticator app. The manual key is an alternative. Enter the six-digit code and any required password change. A new password must differ from the current password, contain at least 12 characters and a punctuation mark or symbol, and fit in 72 UTF-8 bytes.
- Save the eight single-use recovery codes privately, separate from the device. Do not screenshot the QR or save codes in a shared folder. Starting another login replaces any unfinished challenge. A challenge lasts five minutes. If setup is interrupted after the activation code is used, issue a new activation code with `enrol` after checking identity.
- Subsequent sign-ins require a password and a fresh code. A session lasts at most eight hours and expires no later than the 365-day password deadline. An expired password must be changed during sign-in. A password reset does not remove MFA.
- If a device is lost, use one recovery code with the password. After verifying the report and identity through a second trusted channel, the operator can run `php artisan admin:access recover <id>`. This revokes sessions, removes the old authenticator and recovery codes, requires a password change and issues a new activation code. Use `disable <id>` when someone leaves. Confirm another Super Admin can sign in before disabling or recovering a Super Admin account.

## Acceptance and evidence

Run `php artisan admin:security-check` on the deployed host after signing in. This read-only command checks application settings, file access, schema, staff enrolment and audit activity. It prints no passwords, QR keys or buyer details. A successful result only covers the checks it lists. Investigate every review item. Check skipped paths against the hosting provider's secret storage.

| Amazon question | Evidence to obtain before answering Yes |
| --- | --- |
| 1. Network protections | Provider confirmation for the exact plan covering firewalls, IDS/IPS, antivirus or malware protection and network isolation. Verify managed staff devices and local networks separately. |
| 2. Access by job | Individual staff roster, signed role assignments, blocked access tests, prompt offboarding and a review of who can access Seller Central, databases, backups, developer accounts and hosting. |
| 3. Encryption in transit | Verify HTTPS and continuous encryption for all paths carrying Amazon information, including hosting infrastructure and any downstream processors. |
| 4. Response plan | Complete the [incident response plan](amazon-incident-response.md), assign leads and backups, record approval, rehearse it and schedule reviews at least every six months. |
| 5. Amazon reporting | Confirm the plan and exercise cover notifying security@amazon.com within 24 hours of detection. Use a simulated report and keep the exercise record. |
| 6. Passwords and MFA | Check enrolled staff, password settings, annual changes and recovery. Verify equivalent controls across every service that can access Amazon information. |
| 7. Credentials | Verify private secret storage, unique credentials, restricted backups, no secrets in public code, logs or frontend bundles, and rotation of any historical defaults or suspected exposure. Review older logs privately. The new redaction only affects new events. |

Review access and authentication events in the restricted audit log. Investigate unexpected role changes, repeated failed checks, recovery and buyer-data reads. Restrict log readers, protect exported records from alteration and agree appropriate retention. Keep incident evidence separate. Use the [incident response plan](amazon-incident-response.md) if misuse is suspected.

Suggested hosting support request for the account owner to send through the provider's private portal

> Please confirm which firewall, intrusion detection or prevention, malware protection, and network isolation controls cover our specific Midia Metal hosting plan and backups. Please identify any settings we must enable, which connections use encryption in transit, and where we can obtain dated evidence for our Amazon SP-API security review. Please do not include credentials or customer data.

## Connect Amazon after approval

For Midia Metal's own UK seller account, use a private seller application. For the implemented listing, stock, order and refund workflow, request Product Listing, Inventory and Order Tracking, and Finance and Accounting. Buyer or recipient access for direct shipping is a separate restricted use case. Keep it off pending approval. Answer the form according to actual controls and have the authorised account holder review the agreements.

After Amazon grants the required access, create a production app client in the Solution Provider Portal, select the approved roles and self-authorise it for the correct UK seller. Store the seller ID, Login with Amazon client ID, client secret and refresh token only in the private production backend. Start with [read-only catalogue verification](seller-listings.md). Keep publishing disabled until [order synchronisation](order-sync.md) is current and the listing is individually approved. A sandbox app cannot publish live offers.

If activation or permissions fail, pause admin traffic and marketplace jobs while investigating. Do not roll back to password-only administration or drop the MFA columns to regain access. Use the verified recovery procedure. Preserve audit and order records.
