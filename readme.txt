# HivePress Shops

WordPress plugin for building a shop directory on HivePress, providing seller accounts, shop profile applications, subscription/payment records and bulk listing import via Voice ADD for HivePress.

## Requirements

- WordPress 6.0+
- PHP 7.4+
- HivePress (for listing archive, listing counts and listing contact panel)
- Voice ADD for HivePress (for CSV bulk import/export)
- UA Project Manager with embedded UA Pay Box (for Freemius checkout and verified Freemius subscription status)

## Installation

1. Download `hivepress-shops.zip` from the latest GitHub release and install it in **Plugins → Add New → Upload Plugin**.
2. Activate HivePress Shops. It creates the **Shop / Крамниця** role and four pages:
   - `/shop-application/` — shop application and profile editor.
   - `/shop-account/` — seller cabinet.
   - `/shops/` — public shop directory.
   - `/shop-instructions/` — bilingual instructions.
3. In **Users → Edit User**, approve an application by assigning the **Shop** role.
4. Configure the service slug `hivepress-shops` in **UA Project Manager → UA Pay Box → Services**. Configure Freemius product, plan, checkout and webhook in UA Pay Box. This plugin does not duplicate Freemius secrets or credentials.
5. In **HivePress Shops → Payments & settings**, set the fallback checkout links for Privat Envelope, PayPal and LiqPay. Freemius checkout is read from the configured UA Pay Box service whenever available.
6. Keep Voice ADD for HivePress active. Shop role is added to its allowed roles; the cabinet opens its CSV block at `admin.php?page=vahp_main#va_csv`.

## Seller application and directory

The application collects shop name, website, logo, email, phone, address and a 300-character description. Logo guidance requests a filename matching the WordPress login (for example `username.png`). Only an administrator can approve the application by assigning the Shop role.

The public directory supports table and card layouts. Logo opens the shop listings; shop name opens its website; phone uses a `tel:` link. The shop listings URL filters the HivePress listing archive by author.

## Seller cabinet

The cabinet allows shop profile editing and displays listing count, listing link, payment history, subscription expiry, renewal methods, CSV import/export and instructions. When UA HP Nova Poshta is active, the cabinet also embeds the seller's own delivery orders, buyer contacts, destination details, TTN number and live tracking status. The same `/shop-account/` page is also available to every registered user: ordinary users see their own listings and their own Nova Poshta seller orders without needing the Shop role. Shop-only profile, subscription and directory features remain restricted to the Shop role. CSV template download calls the Voice ADD CSV template endpoint directly.

## Payments and renewals

- Freemius: configured centrally in UA Pay Box under service slug `hivepress-shops`. The cabinet uses the Pay Box hosted checkout and reads the active license/expiry from its license store. Recurring Freemius license updates are reflected in the shop account.
- Privat Envelope and cash: administrator records amount, currency, payment date, method and new expiry in the WordPress user profile. The record extends the shop expiry immediately after the admin saves it.
- PayPal and LiqPay: configurable fallback payment links; the administrator records the resulting payment manually.
- The daily scheduled task sends one email reminder seven days before expiry.

## Listing contacts and location

A contact card is appended only to a single HivePress listing whose author has the Shop role. It displays shop logo, name, phone, address, website and an address map. Non-shop listings are not modified.

## Shortcodes

- `[hps_apply]`
- `[hps_account]`
- `[hps_shops]`
- `[hps_instructions]`
- The `[hps_account]` cabinet automatically displays `[ua_hpnp_seller_orders]` when UA HP Nova Poshta is active.

## Updates and release package

GitHub Actions runs PHP syntax validation, creates the WordPress installable ZIP and uploads `hivepress-shops.zip` to the latest release. WordPress checks the latest release and uses the permanent URL:
`https://github.com/portallcomua/Hivepress-Shops/releases/latest/download/hivepress-shops.zip`.

## Important integration note

Payment credentials and webhook signing must remain in UA Project Manager / UA Pay Box. Configure the Freemius webhook there for the HivePress Shops service and test a sandbox transaction before accepting live payments. The site owner manually verifies Privat Envelope/cash receipts and enters them in the shop's user profile.
