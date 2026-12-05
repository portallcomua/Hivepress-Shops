=== HivePress Shops ===
Contributors: portallcomua
Tags: hivepress, shops, seller, directory
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.4.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

HivePress shop directory, seller application and seller account. Freemius and Privat Konvert payment integration is managed centrally by UA Project Manager / UA Pay Box.

== Description ==

The /shop-account/ page is available to registered users. Ordinary users can access their own listing and Nova Poshta seller-order information. Shop-role users additionally access shop profile, subscription and directory features.

The plugin does not store Freemius secrets or separate checkout URLs. Configure the hivepress-shops service in UA Project Manager > UA Pay Box.

Shop users do not have CSV import/export tools. Bulk listing uploads and updates are handled by the site administrator.

== Changelog ==

= 1.4.3 =
* Place the shop contacts block in HivePress listing page_content using the supported listing_view_page template hook.

= 1.4.3 =
* Synchronize the Shop role with HivePress hp_vendor.
* Hide expired shops from the public directory.
* Show buyer orders in the general seller and shop accounts.
* Add the listing contacts block through the HivePress listing view template filter.
* Remove Voice ADD bulk CSV access for the Shop role; bulk listing operations remain administrator-managed.

= 1.4.0 =
* Remove redundant Freemius, Privat Envelope, PayPal and LiqPay URL settings.
* Centralize payment configuration in UA Project Manager / UA Pay Box.
* Fix Pay Box namespaced function calls and guard missing WordPress users.
* Move page synchronization from every request to a versioned one-time migration.
* Add plugin version labels in admin screens.
* Add a seller-specific listing archive query and apply link for ordinary sellers.
* Disable unsafe legacy Voice ADD CSV admin links.
* Improve updater version parsing and transient response handling.
