# Admin access

Give each staff member an individual account, password and authenticator. Choose one of two roles. The API uses `admin_users.job_role` from the authenticated account. The legacy `role` field and browser-supplied role names grant no permissions.

| Role | Permitted work |
| --- | --- |
| Admin (`admin`) | Manage products, categories and sales channel listings. View orders and eligible shipping contacts, edit website order notes and collection status, manage shipping labels, pickups and tracking. Edit blog posts, services, FAQs and hero slides. Upload images and videos. |
| Super Admin (`super_admin`) | All admin features, including staff access, dashboard, analytics, quotes, messages, customers, reviews, portfolio, coupons and general settings. Only Super Admins can delete orders, override payments, issue refunds and confirm bank payments. Existing payment, marketplace and shipping checks still apply. |

An Admin can see prices, inventory, preparation costs and listing issues. Sales channel responses omit order summaries, order references, revenue, ad spend and return on ad spend. Order responses exclude billing details, Stripe identifiers, bank account details and customer request messages.

Existing `manager` accounts retain full access as Super Admin. Existing `catalogue`, `fulfilment` and `content` accounts need approval in **Staff access** before gaining the combined permissions of Admin. An unassigned or unknown role only allows an authenticated user to view their own account and log out.

## Marketplace data

Both roles can load orders and download shipping labels. The order list excludes marketplace buyer details. Opening an eligible paid, unshipped seller order can retrieve the buyer name, email, phone and delivery address for dispatch. Use those details and downloaded labels solely to fulfil the order. The separate seller account, payment, carrier and order checks still apply.

Both roles can check connections and approve, withdraw or release eligible listings. Listing approval can affect live offers and Google Shopping campaigns. Assign these roles only to staff authorised for both listing decisions and order fulfilment. Connection checks return status information. Seller credentials stay in backend configuration.

## Operating checks

- Assign a role before handing an account to a staff member. Revisit assignments when duties change and remove access promptly when staff leave.
- Use the admin audit trail to investigate unexpected access. Role checks record the admin identifier, route template, HTTP method, response status and local order ID when available. Request bodies, query strings and marketplace references are excluded from these events.
- Review new controller actions before granting access. New actions require explicit inclusion in `AdminJobAccess` for the Admin role. UI visibility alone cannot grant access.
- Run `php vendor/bin/phpunit tests/Feature/AdminJobAccessTest.php` from `backend` to verify role boundaries, including indirect order access through Sales Channels and embedded shipping responses.

## Staff access

Super Admins can open **Staff access** at `/admin/staff`. Verify the person's identity
and work email through a trusted channel before confirming a change. Enter your
own password. A second Super Admin must handle changes to your own account.

- **Invite staff** sends a single-use link. Choose Admin unless the person needs
  full access. The recipient accepts the invitation, sets a password, connects their
  authenticator and saves the eight recovery codes privately.
- **Assign role** approves an existing account. The next password sign-in sends
  the initial activation email. A Super Admin can also send it from **Manage**.
  Staff can paste the code into the current sign-in or follow the link and sign
  in again. Opening a link alone does not consume it.
- Activation links expire after 15 minutes. Each setup screen lasts five minutes.
  Wait one minute before resending. A new email replaces the previous link.
  If a new staff member closes setup after accepting an invitation, a Super Admin
  must resend the invitation.
- For a forgotten password, use **Forgot password**. For a lost device, use
  **Use a recovery code** after entering the password. If both factors are lost,
  verify the person independently before choosing **Reset authenticator**.
  That action revokes sessions, the previous authenticator and recovery codes.
  The user must sign in with their password, use the emailed link, set up MFA
  and change their password. If they also need a password reset, complete it
  first and sign in again to trigger a fresh activation email.
- **Disable access** revokes access immediately. To restore access, reassign a
  role and send an invitation for fresh credentials.

The first Super Admin requires verified owner approval. See
[first Super Admin and emergency access](amazon-security-rollout.md#enrol-staff).
