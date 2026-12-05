# HivePress Shops

WordPress plugin for the HivePress shop directory and seller cabinet.

## Current version: 1.4.3

- Shop role, application, public directory and seller account.
- Ordinary registered users can access their own seller orders; Shop role adds shop profile and directory features.
- Seller orders from UA HP Nova Poshta are embedded in /shop-account/.
- Freemius and Privat Konvert integration is managed centrally through UA Project Manager → UA Pay Box, service slug `hivepress-shops`.
- No Freemius secrets or separate checkout URLs are stored in HivePress Shops.
- Version is displayed in the WordPress admin menu and page headings.
- Shop owners do not receive Voice ADD CSV access; bulk listing uploads are handled by the site administrator.
- Shop role is synchronized with HivePress `hp_vendor`; expired shops are hidden from the public shop directory.
- Buyer orders are also shown in the general seller account.

## Payments

Configure Freemius product, plan, checkout and webhook in UA Project Manager → UA Pay Box → Services. The plugin registers / uses the `hivepress-shops` service. Do not enter Freemius Checkout, Privat Konvert, PayPal or LiqPay URLs in this plugin.

## Seller account

The /shop-account/ page is available to registered users. All users can access their own listings and Nova Poshta seller orders. Users with the Shop role also see their shop profile, subscription status, payment history and shop directory tools.

## Updates

Permanent package: https://github.com/portallcomua/Hivepress-Shops/releases/latest/download/hivepress-shops.zip

CSV import/export is intentionally not available to Shop users. Bulk listing creation or updates are handled by the site administrator.
