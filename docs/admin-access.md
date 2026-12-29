# Admin access by job

Assign an individual account to each member of staff. Choose the narrowest job that covers their work. The API uses `admin_users.job_role` from the authenticated account. The legacy `role` field and browser-supplied role names grant no permissions.

| Job | Permitted work |
| --- | --- |
| `manager` | All protected admin features, subject to the existing payment, marketplace and shipping checks. Managers alone can view the dashboard, analytics, quotes, messages, customers, reviews, portfolio, coupons and general settings, or handle refunds and confirm bank payments. |
| `catalogue` | Manage products, categories and sales channel listings. Check connections and approve, withdraw or release eligible listings. Upload product media. Sales channel responses omit order summaries, order references, revenue, ad spend and return on ad spend. Product prices, inventory, preparation costs and listing issues remain visible. |
| `fulfilment` | View orders and eligible shipping contacts, edit website order notes and collection status, manage shipping labels, pickups and tracking. No order deletion, billing details, Stripe identifiers, bank account details, customer request messages, payment overrides, refunds, settings or catalogue controls. |
| `content` | Edit blog posts, services, FAQs and hero slides. Upload images and videos. Portfolio access stays with managers because entries may contain customer identifiers. |
| Unassigned or unknown | View the current account and log out only. |

## Marketplace data

Only managers and fulfilment staff may load orders or download shipping labels. The order list excludes marketplace buyer details. Opening an eligible paid, unshipped seller order can retrieve the buyer name, email, phone and delivery address for dispatch. Use those details and downloaded labels solely to fulfil the order. The separate seller account, payment, carrier and order checks still apply.

Listing approval can affect live offers and Google Shopping campaigns. Restrict the catalogue job to staff authorised to make those decisions. Connection checks return status information. Seller credentials stay in backend configuration.

## Operating checks

- Assign a job before handing an account to a staff member. Revisit assignments when duties change and remove access promptly when staff leave.
- Use the admin audit trail to investigate unexpected access. Job checks record the admin identifier, route template, HTTP method, response status and local order ID when available. Request bodies, query strings and marketplace references are excluded from these events.
- Review new controller actions before granting access. New actions require explicit inclusion in `AdminJobAccess` for non-manager jobs. UI visibility alone cannot grant access.
- Run `php vendor/bin/phpunit tests/Feature/AdminJobAccessTest.php` from `backend` to verify role boundaries, including indirect order access through Sales Channels and embedded shipping responses.
