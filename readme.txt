=== Nashenski Commerce ===
Contributors: pristadigital, milenfrom
Tags: woocommerce, fluentcart, bulgaria, shipping, invoice
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.26.6
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Bulgarian shipping, invoices and N-18 documents for WooCommerce and FluentCart: Econt, Speedy, BOX NOW, Pigeon Express and coupons.

== Description ==

**[Manual (Bulgarian and English)](https://nashenski.com/manual/)**

Nashenski Commerce adds what a Bulgarian online store needs, for WooCommerce, for FluentCart or for a site with both. Every feature works on both shops, except the checkout fields editor, quick order and the EU withdrawal function (WooCommerce only). Everything runs on your site. Data goes only to services you turn on.

**Shipping**

* Econt, Speedy, BOX NOW and Pigeon Express: to an office, a locker or an address, with search and the courier's map.
* Live prices with your courier account, or the courier's public price list. If the courier does not answer, the list takes over. Econt and Speedy also price addresses abroad.
* Who pays the courier: you, or the customer at delivery.
* Waybills from the order or for many orders at once, courier requests, tracking and order statuses that follow the parcel.
* Checkout: courier logos, grouped options, a free delivery hint. WooCommerce classic, block and page builder checkouts, and FluentCart.

**Orders and reports**

* Shipping tiles: waybills to make, on the way, coming back, cash on delivery still out.
* FluentCart > Waybills lists the courier orders with their waybills and documents. The orders list filters by courier and waybill.
* Couriers report: orders, waybills, delivered and returned parcels, cash on delivery and delivery charged, per courier.

**Documents and Ordinance N-18**

* Order documents, invoices and credit notes as PDF, in Bulgarian and English.
* The NRA audit XML file (Annex 38), in euro from January 2026, optionally emailed to your accountant every month.
* Invoice archive, Microinvest Delta export and an export builder (CSV, Excel, JSON, XML). Files stay private.
* Company invoice fields, the EU VAT number check (VIES) and an optional company lookup by EIK.
* A scan for prices that VAT cannot split, with a fix.

**Customer checks**

* nekorekten.com, Connectix and NepoStop: reports on the customer's phone, and no cash on delivery for a reported customer.
* Optional sharing of waybill numbers with Connectix and NepoStop.

**Extended Coupons**

* Store credit: a coupon balance that each order uses up, with an optional cap per order.
* PDF vouchers: sell a voucher product and the buyer gets a code and a printable PDF. Documents treat the voucher as a payment.
* Coupon restrictions: payment and shipping method, role, earlier orders, new customers, emails, other coupons, town, postcode, products.

**More**

* Minimum order amount and abandoned cart reminders.
* Quick order on WooCommerce: a short form on the product page and the cart.
* The EU withdrawal function on WooCommerce (Directive 2011/83/EU, Article 11a, from 19 June 2026). Needs WooCommerce 11.1. On FluentCart it does nothing.
* Import from Bulgarisation for WooCommerce, BulCommerce, the mreja.net plugins, Drusoft Shipping, Econt Delivery and Speedy Shipping.
* English and Bulgarian.

== Installation ==

1. Install and activate WooCommerce, FluentCart or both.
2. Upload the plugin and activate it.
3. Open the settings (WooCommerce > Settings > Nashenski Commerce, or the FluentCart menu) and follow the setup.
4. WooCommerce: add the courier methods to your shipping zones. FluentCart: the setup turns the couriers on at checkout.

== Frequently Asked Questions ==

= Does it work with FluentCart? =

Yes, alone or next to WooCommerce. Only the checkout fields editor, quick order and the EU withdrawal function need WooCommerce.

= Do I need a courier account? =

No. Without one, prices come from the courier's public price list, which you can edit. With your account, prices are live.

= Who pays the courier? =

You choose per courier method and payment method. If the customer pays the courier at delivery, the fee stays out of the total, documents and NRA file.

= Does it work with WPML or Polylang? =

Yes. Office and locker names follow the page language. Waybills stay the same.

= How do vouchers work? =

Mark a product as a voucher. When the order is paid, the buyer gets a code and a PDF in the order email. The sale is a payment received, not goods; VAT comes when the voucher is spent.

= Can I import from Bulgarisation or another plugin? =

Yes. Deactivate the old plugin and press "Import" on the Help tab: settings, shipping zones and order data come along.

== Screenshots ==

1. Couriers: Econt, Speedy, BOX NOW and Pigeon Express, each with its account and sender.
2. FluentCart checkout: courier logos, grouped options and the office search.
3. FluentCart order: the Econt waybill, the delivery, documents and customer reports.
4. FluentCart > Waybills: the shipping tiles and the courier orders.
5. Couriers report: orders, waybills and cash on delivery per courier.
6. WooCommerce order: the courier box, the customer's history and checks.
7. An invoice PDF.
8. Sales documents: the NRA audit file and invoices.
9. Extended Coupons: restrictions of a coupon.
10. A PDF voucher with its code and end date.
11. Customer checks: nekorekten.com, Connectix and NepoStop.

== External services ==

The plugin contacts a service only for a feature you turn on (a courier, a customer check, the VAT number check). Most need your account; the public price lists and BOX NOW and Pigeon Express location lists do not. A courier's public price list is read when you press "Check the courier website" and once a week; it sends nothing else.

* Econt (shipping): prices, labels, offices, cities, shipment status and courier requests. Sends the receiver's name, phone, address or office, the parcel details and the cash on delivery amount for prices and labels. Hosts: ee.econt.com, demo.econt.com. Price list: admin-ee.econt.com (tariff PDF). [Terms](https://www.econt.com/econt-express/terms-of-use), [Privacy policy](https://www.econt.com/econt-express/privacy-policy)
* Econt office map: only when the customer presses "Choose on the map". It loads from officelocator.econt.com with the customer's town and the store address. [Terms](https://www.econt.com/econt-express/terms-of-use), [Privacy policy](https://www.econt.com/econt-express/privacy-policy)
* Speedy office map: like the Econt map, from services.speedy.bg, with Google Maps. Only the Speedy town number is sent. [Terms](https://www.speedy.bg/en/terms-and-conditions-cookies), [Privacy policy](https://www.speedy.bg/en/gdpr), [Google Maps terms](https://maps.google.com/help/terms_maps/), [Google privacy](https://policies.google.com/privacy)
* Speedy (shipping): same purpose and data. Hosts: api.speedy.bg, services.speedy.bg. Price list: services.speedy.bg/pricelist. [Terms](https://api.speedy.bg/api/docs/#href-terms), [Privacy policy](https://www.speedy.bg/en/gdpr)
* BOX NOW (locker shipping): lockers, labels and status. Sends the receiver's name, phone, email and locker, the parcel details and the cash on delivery amount when a label is made. Hosts: api-production.boxnow.bg, api-stage.boxnow.bg, locationapi-production.boxnow.bg, locationapi-stage.boxnow.bg (locker list, nothing sent). [Terms](https://boxnow.bg/terms-of-use-for-shipping-services), [Privacy policy](https://boxnow.bg/personal-data-processing-notice)
* Pigeon Express (shipping): offices, lockers, prices, labels and status. Hosts: api.pigeonexpress.com, api-demo.pigeonexpress.com. Without a login, checkout loads the public office and locker list from pigeonexpress.com/api/locations (nothing about the customer is sent). Price list: pigeonexpress.com/prices-and-taxes. [Terms](https://pigeonexpress.com/terms), [Privacy policy](https://pigeonexpress.com/privacy)
* nekorekten.com (customer check): sends the customer's phone number to look up reports, and, only when you click "Send report" on an order, the report with that order's name, phone and email (later edits and deletes too). Host: api.nekorekten.com. [Terms](https://nekorekten.com/terms), [Privacy policy](https://nekorekten.com/privacy)
* Connectix (customer check): sends the customer's phone number to check their delivery record, and shipment data when tracking is on. Hosts: api.connectix.bg, api-sandbox.connectix.bg. [Terms](https://connectix.bg/bg/terms), [Privacy policy](https://connectix.bg/bg/privacy)
* NepoStop (customer check): sends the customer's phone number, and labels when that option is on. Host: nepostop.com. [Terms](https://nepostop.com/terms), [Privacy policy](https://nepostop.com/gdpr)
* EU VIES (VAT number check): sends the VAT number a company customer enters at checkout. Host: ec.europa.eu. [Website](https://ec.europa.eu/taxation_customs/vies/), [Legal notice](https://commission.europa.eu/legal-notice_en), [Privacy policy](https://commission.europa.eu/privacy-policy-websites-managed-european-commission_en)
* CompanyBook (company lookup): sends the EIK a company customer types at checkout, only while the lookup is on. Host: api.companybook.bg. [Terms](https://companybook.bg/terms), [Privacy policy](https://companybook.bg/privacy)
* nashenski.com (author's site): the Help page links its manual and help@nashenski.com; nothing is sent. [Terms](https://pristadigital.com/legal/terms/), [Privacy policy](https://pristadigital.com/legal/gdpr/)

== Third-party libraries ==

Vendor libraries: LGPL, MIT or Apache-2.0. DejaVu fonts: Bitstream Vera licence. All GPL-compatible. List and licences: assets/licenses/third-party-licenses.txt.

== Changelog ==

All versions: CHANGELOG.md (Plugins screen > Changelog).

= 0.26.6 =
* Changed: a refund method per payment method for the NRA file; quick order needs a Bulgarian mobile and an email, hides below the minimum.
