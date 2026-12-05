=== HivePress Shops ===
Contributors: portallcomua
Tags: hivepress, shops, seller, directory
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

HivePress shop directory, seller application and seller account. Freemius and Privat Konvert payment integration is managed centrally by UA Project Manager / UA Pay Box.

== Description ==

The /shop-account/ page is available to registered users. Ordinary users can access their own listing and Nova Poshta seller-order information. Shop-role users additionally access shop profile, subscription and directory features.

The plugin does not store Freemius secrets or separate checkout URLs. Configure the hivepress-shops service in UA Project Manager > UA Pay Box.

Legacy Voice ADD CSV links are disabled because the previous admin-side workflow did not guarantee seller-only ownership checks. A dedicated safe front-end CSV importer is not yet included.

== Changelog ==

= 1.4.0 =
* Remove redundant Freemius, Privat Envelope, PayPal and LiqPay URL settings.
* Centralize payment configuration in UA Project Manager / UA Pay Box.
* Fix Pay Box namespaced function calls and guard missing WordPress users.
* Move page synchronization from every request to a versioned one-time migration.
* Add plugin version labels in admin screens.
* Add a seller-specific listing archive query and apply link for ordinary sellers.
* Disable unsafe legacy Voice ADD CSV admin links.
* Improve updater version parsing and transient response handling.
