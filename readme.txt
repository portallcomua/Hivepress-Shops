=== HivePress Shops ===
Contributors: portallcomua
Tags: hivepress, shops, seller, csv, import, directory
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

HivePress shop directory, application workflow, shop cabinet, payment history, subscription expiry notices and automatic listing activation management.

== Description ==

* Ordinary users register without automatically receiving the Shop role.
* Users apply via `/shop-application/` (`[hps_apply]`) with shop name, website, email, phone, address, logo and short description (max 300 chars).
* Administrators verify the details in WordPress User Profile, manage expiry date, and assign the `Крамниця` role.
* Active non-expired shops appear in `/shops/` (`[hps_shops]`), show contact details on their listings, and unlock frontend CSV sample download, export and bulk import inside `/shop-account/`.
* Both ordinary sellers and shops see the same order details inside their accounts. Both ship parcels directly at Nova Poshta; BookMarket does not require TTN creation, entry or tracking.

== Changelog ==

= 1.6.2 =
* Clarify that Shop-role users work like ordinary marketplace sellers: they take parcels to Nova Poshta and the postal operator processes shipment. No TTN creation or entry on BookMarket is required.


= 1.6.1 =
* Add a visible shop cabinet link to site navigation for logged-in shop owners.
* Add cabinet shortcuts to the Excel template and payment history, including the paid period.
* Allow administrators to preview a selected shop account.
* Send an expiry reminder approximately one week before the paid service ends and an expiry notice when it ends.
* Deactivate published shop listings on the expiry date and reactivate only listings automatically deactivated by this plugin after renewal.
* Keep shop listings synchronized with the paid service status when the cabinet is opened.

= 1.5.1 =
* Import photos directly from local files in wp-content/uploads/books without HTTP sideloading.
* Accept photo references as attachment IDs, absolute URLs, uploads-relative paths, same-site uploads URLs, and filenames located in uploads/books.
* Support multiple photos in one CSV cell separated by | (up to 8 photos per listing).
* Include assets in the installable ZIP package.

= 1.5.0 =
* Implement full built-in frontend CSV template download, listing export and batch CSV import with column mapping and strict per-seller ownership isolation.
* Add admin version badge (`v1.5.0`) next to plugin menu item and page headings.
* Notify site administrator by email on new shop applications and list pending applicants in the Shops admin page.
* Add standalone shop expiry date editing, logo preview, and `hps_profile_present` guard on admin user profile edits.
* Sync `hp_vendor` posts automatically when approving or updating a shop.
* Hide expired shops from `/shops/` public directory and listing contact blocks.
* Create `/my-orders/` (`[ua_hpnp_buyer_orders]`) alongside all shop pages and add an admin page diagnostic & recreate button.
* Hook `hivepress/v1/templates/listing_view_page` cleanly with `the_content` fallback for shop contact blocks.
