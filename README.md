# HivePress Shops

WordPress plugin for the HivePress Shop role, shop application workflow, public shop directory, seller/buyer cabinet and built-in frontend CSV import/export (adapted from Voice ADD for HivePress).

### HivePress Shops — 1.6.1

The CSV column is **Зображення / Images**. One cell can contain up to 8 photo references separated by the vertical bar:

`books/cover.jpg|books/back.jpg|books/inside-01.jpg`

Accepted references:
- `books/photo.jpg` — file in `wp-content/uploads/books/`;
- `photo.jpg` — filename looked up in `wp-content/uploads/books/`;
- `uploads/books/photo.jpg`, `upload/books/photo.jpg`, or `wp-content/uploads/books/photo.jpg`;
- a full URL to an image, or an existing attachment ID.

For a semicolon-separated CSV, keep all references in the same quoted cell, for example:
`"books/cover.jpg|books/back.jpg|books/inside-01.jpg"`.

Local files are only accepted when their resolved real path remains inside the configured WordPress uploads directory. Imported images are registered as WordPress attachments, the first becomes the listing thumbnail, and all are saved to the HivePress `hp_images` gallery.


## Current version: 1.6.1

- Clear 5-step BookMarket shop onboarding:
  1. Regular user registration (never assigns the `shop` role automatically).
  2. Shop application on `/shop-application/` (`[hps_apply]`): shop name, website, contact email, phone, address, logo upload, and short description (up to 300 chars) + instant email notification to the administrator.
  3. Admin verification in WordPress (`Users → Edit User` or `Крамниці v1.5.0`): review/edit all shop fields, manage expiry date `hps_expires` directly, record manual payments, and assign the `Крамниця` (`shop`) role (syncs `hp_vendor` profile automatically and notifies the shop owner).
  4. Active shop directory on `/shops/` (`[hps_shops]`) hiding expired shops, shop contact blocks on listings, and author-filtered shop listing archives (`?hps_shop=ID`).
  5. Owner self-management on `/shop-application/` and full cabinet on `/shop-account/` (`[hps_account]`).
- Shop owners get a downloadable Excel (`.xlsx`) product template in `/shop-account/`; completed files are sent to the administrator for bulk import. Shop owners do not get CSV bulk-import controls.
- Seller and buyer Nova Poshta order management (`[ua_hpnp_seller_orders]` and `[ua_hpnp_buyer_orders]`) accessible for both ordinary sellers and shops.
- Version label shown in the WordPress admin sidebar and page headings.
- Version 1.6.1: shop account navigation link, direct shortcuts to Excel template and payment history, administrator account preview, paid-period display, expiry reminder and expiry-day email, automatic listing deactivation on expiry and reactivation after renewal.
- Automatic page creation on activation & upgrade + admin **"Створити / перевірити сторінки"** diagnostic button:
  - `/shop-application/` (`[hps_apply]`)
  - `/shop-account/` (`[hps_account]`)
  - `/shops/` (`[hps_shops]`)
  - `/shop-instructions/` (`[hps_instructions]`)
  - `/my-orders/` (`[ua_hpnp_buyer_orders]`)
