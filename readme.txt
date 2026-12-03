# HivePress Shops

Bilingual (Ukrainian/English) WordPress plugin for HivePress shop directory, shop applications, seller dashboard, payment records and bulk listing import links.

## Features
- Creates the **Shop / Крамниця** role and pages: Shop account, Shops directory, application, instructions.
- Application form with store name, website, logo, email, phone, address and 300-character description.
- Shop account with listing count, seller listing link, renewal links and payment history.
- Admin user-profile payment entry (cash, Privat Envelope, Freemius, PayPal, LiqPay), amount, date and expiry.
- Daily email reminder seven days before expiry.
- Freemius webhook endpoint: `/wp-json/hps/v1/freemius-webhook`.
- Listing contact block only for authors with the Shop role.
- GitHub release updater using permanent latest-release asset URL.

## Shortcodes
- `[hps_apply]`
- `[hps_account]`
- `[hps_shops]`
- `[hps_instructions]`

## Setup
1. Install and activate HivePress and this plugin.
2. Open **Крамниці → Оплати та налаштування** and add the checkout URLs and webhook secret.
3. Assign the **Крамниця** role to approved user accounts.
4. Configure Freemius to call `https://YOUR-DOMAIN/wp-json/hps/v1/freemius-webhook`.
5. The plugin creates four pages on activation.

## Build
The GitHub Actions release workflow packages the plugin as `hivepress-shops.zip` on every version tag.
