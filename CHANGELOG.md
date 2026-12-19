# Nashenski Commerce changelog

Manual: https://nashenski.com/manual/

## 0.26.7 (2026-12-19)

### Changed
- Tested with WooCommerce 11.4 (the "WC tested up to" header). No code change.

## 0.26.6 (2026-12-11)

### Changed
- NRA audit file: each payment method has its own "Refund method" (Sales documents, in the payment method's box), so a shop with cash on delivery and a card method reports both refunds right (`r_paym`: 1 payment account, 2 card, 3 cash, 4 other). "Use the store default" is the first choice: then the store-wide refund method under VAT and refunds counts, as before, so a shop that sets nothing exports the same file. FluentCart payment methods get the same row. An order paid all by vouchers takes the store's; a method turned off later keeps its own. The refund document prints the same method. The BulCommerce import takes its refund method per payment method, or the one BulCommerce worked out when it had none. Tests: `tests/rewrite-nra-xml.php` (the month file checked against the NRA schema), `tests/fluent-nra.php`, `tests/rewrite-documents.php`, `tests/import-bulcommerce.php`.
- Quick order: with Bulgaria as the phone country, the phone must be a Bulgarian mobile number: (+359), +359, 00359 or 0, then 9 digits starting with 8 or 9. Spaces, dashes, dots, slashes and brackets are fine; it is saved as +359 and 9 digits. A short number such as "0888", a landline or a foreign number is refused with "Enter a mobile phone number, for example 0888 123 456 or +359 888 123 456." and no order is made. The email is checked as typed and is required. The phone field checks the format in the browser too, says why under the form, opens empty and shows the number as 0888 123 456. Other phone countries keep the length check. Tests: `tests/quick-order-contact.php`, `tests/quick-order-phone.js`.
- Quick order follows the minimum order: the button is not shown on a product whose price is below the minimum, or on a cart below it. Test: `tests/minimum-order.php`.

## 0.26.5 (2026-12-10)

### Fixed
- The withdrawal settings (Checkout) no longer break the settings screen when another plugin loads WooCommerce's files while WooCommerce itself is not running, for example a FluentCart-only shop that keeps WooCommerce installed and listed. The withdrawal function now also needs WooCommerce to be running. Test: `tests/withdrawal-without-woo.php`.

## 0.26.4 (2026-12-10)

### Added
- Filter `nashenski_settings_screen` (`$layout, $woo`): an add-on adds its own section to the settings screen, on the WooCommerce tab and on the page under the FluentCart menu alike. A section whose settings area (`nashenski_settings_areas`) is missing is dropped, as the core's own are. A section that prints itself names an `output` callable (its return shows the Save button) and may name a `save` callable, which runs after the screen checked the capability and its nonce. Such a section has no setting rows of its own. A badly shaped section is dropped, and a filter that returns no array keeps the core layout. For Nashenski Pro's settings on shops without WooCommerce. Test: `tests/settings-layout-filter.php`.

## 0.26.3 (2026-12-09)

### Changed
- Courier price errors: the list of a courier's recent checkout price errors (label box, FluentCart order screen, courier settings tab) has a "Clear these errors" link. It empties that courier's list and goes back to the same page. Only staff who may change the shop's settings see it.
- Econt no longer keeps its "phone or email needed" error while the shopper has not typed a phone or an email yet. That error only meant the checkout was not filled in, and it showed in every order's label box for a week.

## 0.26.2 (2026-12-04)

### Fixed
- FluentCart on MySQL: the Waybills screen, the shipping tiles, the Couriers report and the "Nashenski delivery" filter (Courier and Waybill) showed no orders. MySQL reads the order data back with a space after each colon, and the plugin looked only for the compact form. Both forms are found now. MariaDB was not affected.
- FluentCart: the "not" choices of the "Nashenski delivery" filter (courier "is not", waybill not "None yet") now also list orders that have no delivery data at all.

## 0.26.1 (2026-12-04)

WordPress.org review findings that were already in 0.25.2.

### Changed
- Deleting the plugin keeps the settings but now removes the stored logins, passwords, API keys and tokens (Econt, Speedy, BOX NOW, Pigeon Express, nekorekten.com, NepoStop, Connectix, the CompanyBook key) and the courier account data the plugin downloads again after a login. After installing it again, type them again. The Help page says so.
- The notice shown when neither WooCommerce nor FluentCart is active now says to install and activate one of them.
- The suggested privacy policy text names CompanyBook (the company lookup at checkout, when the shop turns it on) and says nothing is sent to nashenski.com.
- With default settings the plugin asks no outside website: the weekly check of the couriers' public price lists runs only for couriers the shop turned on (unchanged, now covered by a test).

## 0.26.0 (2026-12-04)

FluentCart parity: everything that works on WooCommerce works on FluentCart too (docs/plans/fluentcart-parity.md).

### New
- FluentCart: the customer checks (nekorekten.com, Connectix and NepoStop). A "Customer reports" box in the side column of FluentCart's order page shows what each service knows about the order's phone number, a line when the customer has reports for refused parcels, "Check customer reports again" and, for nekorekten.com, the "Send report", "Save report" and "Delete report" buttons. A report that did not go leaves its reason in the order's activity log. Staff need FluentCart's right to change orders.
- FluentCart: at checkout, cash on delivery is taken away from a customer a service reports (the "Cash on delivery guard" setting, which now shows on FluentCart-only shops too), and so is each payment method ticked under "Hide these payment methods" (FluentCart's methods are in those lists now). Place Order is refused the same way by the phone posted with it, since FluentCart draws its payment list again only when the checkout reloads. The phone is the field, or the phone of the saved address the customer picked (FluentCart fills that one in only after this check, from the customer's billing addresses, archived ones too, or from the address copy of the cart's own order on a retry after a failed payment, unless that order is paid or finished), or the one the cart saved when the form brings none. An order that costs nothing (goods, sign-up fees and delivery paid in full by store credit, a coupon or vouchers) is never refused, as FluentCart itself forces its cash method then and skips the payment list. Place Order reads the cart again after FluentCart re-checks its coupons, so an order FluentCart took for a zero payment that stopped being free since the page loaded is checked as cash on delivery (a page that was free only through vouchers keeps the method it posted, as FluentCart forces cash only on its own zero test). The hourly limits are the same as on WooCommerce, per visitor and per address. A "Hide these payment methods" list asks a service only when it holds the shop's own ids (FluentCart's on FluentCart, WooCommerce's on WooCommerce).
- Customer checks at checkout, on WooCommerce and FluentCart: the shipping phone is checked too, not only the billing phone (the "Customer reports" box of an order already read the shipping phone first). When it is another number than the billing phone, a number a service reports takes cash on delivery away, hides the methods ticked under "Hide these payment methods" and refuses Place Order with the same text as before. A number typed twice, also written another way ("0888 123 456" and "+359 888 123 456"), is asked once; an empty or the same shipping phone changes nothing. WooCommerce: the classic form's shipping phone counts with "Ship to a different address", the block checkout reads the customer's shipping phone and the order's. FluentCart: the shipping phone field with "Ship to a different address", or the phone of the saved shipping address the customer picked (found as the billing one is: the customer's addresses of that type, or the copy on the cart's own order on a retry, read only when a saved billing address was picked, as FluentCart reads it).
- FluentCart: with "Customer pays the courier" on, vouchers that cover the goods and the delivery now pay both: the delivery stays in the total and the order, and the courier collects nothing at the door (before, the order took only the goods off the voucher, for example 50.00 of 60.00, and the courier collected the 6.00 in cash with 10.00 of the voucher left over). A voucher that covers only the goods changes nothing. Fees other plugins add to the cart count in what the vouchers pay, so a voucher that covers the goods but not a fee is not a free order.
- FluentCart: a payment method clicked earlier counts only while the payment list still offers it, cash on delivery or any other. When a reported phone takes it away, the delivery stays in the total and is paid with the method the checkout then shows checked. Before, the summary left the delivery out while the card was charged for it, and with a voucher that paid the goods the checkout showed no payment method and refused Place Order. The payment list is worked out once per cart and request for this.
- FluentCart: an order without a phone shows "No phone on this order" in the Customer reports box and asks no service.
- FluentCart: "Share waybill numbers" with Connectix and NepoStop now works on shops without WooCommerce. A new Econt or Speedy label of a FluentCart order sends its waybill number to Connectix, and the number with the order's phone (the shipping phone, else the billing phone) to NepoStop, the same as a WooCommerce label. Nothing is sent when the setting is off. Shops with both WooCommerce and FluentCart already shared FluentCart labels.
- FluentCart: a "Delivery" box in the side column of FluentCart's order page shows the courier, the delivery type and the chosen office, locker or address, the same line WooCommerce shows under the shipping address. Orders without one of our couriers get no box. Staff need FluentCart's right to see orders.
- FluentCart: when VIES does not answer FluentCart's own VAT number check at checkout, the order (placed with VAT) is marked and the number is checked again every hour for three days, as on WooCommerce. Once VIES confirms it and FluentCart would have taken the VAT off, the order's activity log, an admin notice and an email to the site admin say to refund the VAT with a refund on the order in FluentCart. A "VAT number" box on the order page shows the number with its check and, while it waits, "Check VIES again" (staff with FluentCart's right to change orders). The customer's thank-you page and paid email say why VAT was charged. Needs invoices on, as on WooCommerce. FluentCart's own VAT number field and VAT settings stay in use; the VAT number field of WooCommerce's order screen and the IP country line are not needed there.
- FluentCart: a canceled order whose waybill is still active at the courier gets the same note as on WooCommerce, in the order's activity log, so the shop cancels the waybill too.
- FluentCart: a "Waybills" screen under the FluentCart menu lists the orders that ship with Econt, Speedy, BOX NOW or Pigeon Express, 20 to a page, with a search by order number. Each row has the order number (a link to the order), the customer, date, total and status, the waybill with the courier's real state and the order documents. "New waybill" makes the label from the row. FluentCart has no place for a column in its own orders list, so this screen holds what WooCommerce shows in its Waybill and Order documents columns. Staff need FluentCart's right to see orders, and its right to change orders to make a label.
- FluentCart: the four shipping tiles of WooCommerce's orders list (Waybill to make, On the way, Coming back, Cash on delivery out) show on FluentCart's Dashboard and on top of the Waybills screen. Each tile opens the Waybills screen with only its orders. A card payment not made yet does not count, and the cash amount counts only orders in the shop's currency.
- FluentCart: a "Nashenski delivery" group in the advanced filter of FluentCart's orders list finds orders by courier and by waybill (none yet, made, delivered, returned). FluentCart runs its advanced filter only with FluentCart Pro.
- FluentCart: a "Couriers report" screen under the FluentCart menu shows the numbers of WooCommerce > Analytics > Couriers for FluentCart's orders: orders, waybills made, delivered, came back, return rate, collected on delivery and delivery charged, in total and per courier, and the abandoned carts brought back when that feature is on. Pick a start and an end date (this month so far by default, at most a year). Cash on delivery counts whether or not the order was marked paid; cash and delivery charged count only orders in the shop's currency, as on the tiles. It is also in the "More" menu of FluentCart's top bar. Staff need FluentCart's right to see reports. FluentCart's own Reports screen has no place for a plugin's report.
- FluentCart gives plugins no hook for a column in its orders list (searched in 2.3.3: PHP filters and actions, the admin script's hooks and the list's own code), so "Add a Reports column to the orders list" stays WooCommerce's. On FluentCart an order is checked when staff open it, not when it is placed.
- FluentCart: parcel lockers and prices to be agreed work as on WooCommerce. Products ship in their shipping package, those of one package in one box as FluentCart packs them: a cart that does not fit Econt's or Speedy's parcel lockers gets no locker option, and Pigeon Express and BOX NOW (also over its 20 kg) show "Too big for a parcel locker" with the reason, and Place Order is refused for it. Lockers abroad are checked the same way. BOX NOW with cash on delivery is refused for a cart that needs more than one locker box, as it collects cash for one parcel only. BOX NOW's locker list shows only lockers with a compartment the cart needs. A parcel the public price list cannot price (Pigeon Express over 30 kg) is offered at 0 with "Price to be agreed", and abroad so is a delivery the courier refuses to price. The order then keeps the reason with the same note as on WooCommerce in its activity log, and no waybill is made automatically for it. With free delivery the order stays free and only the shop is told.
- FluentCart: a BOX NOW waybill packs the order the way the checkout did. The units of one shipping package share its box, split only by the package's most weight, and the box gets the compartment its sides need. Three units of one package are one box, not three. Signup fees and bundle parts add no box. WooCommerce waybills are unchanged.
- FluentCart: "Prices that VAT cannot split" is under the FluentCart menu too, with documents and the NRA audit file on, the same scan as WooCommerce's Products page. It checks the price of every FluentCart product and variation and, on sale, the compare price, and "Change it" or "Fix every price" sets the closest price that works; the product's price range in FluentCart follows. A sale price that would reach the compare price goes just under it. The rate is the shop's VAT group, or with FluentCart's taxes on and prices entered with tax, the product's own rate; a product with several rates, or one set to prices without tax, is skipped. Staff need FluentCart's right to see products to scan and to edit products to change a price. With WooCommerce too, its Products page stays as it was.
- FluentCart: "Issue the invoice" is in the "Documents" box of FluentCart's order page, as in WooCommerce's Order actions. While the order has no invoice, the box has the invoice number field too: left empty, the numbering picks the number; a typed number must be 1 to 10 digits and not used by another order. "Issue the invoice" and "Make documents again" make nothing while documents are paused for the old N-18 plugin or BulCommerce, or while the data update runs, and the box says when documents are paused. What is refused or fails is written in the order's activity log. Staff need FluentCart's right to change orders. FluentCart's orders list has no place for another bulk action, so "Rebuild PDFs" for many FluentCart orders at once is on the Data exports screen: type up to 20 order numbers, and each gets a line saying its PDFs were rebuilt, were not (see the order's activity) or the order was not found. Anything typed that is not an order number, such as a date or a refund, stops the whole request with nothing made. It needs FluentCart's right to change orders and makes nothing while documents are paused or the data update runs.
- FluentCart checkout look: the "Cards" and "Side by side" layouts now apply to FluentCart's shipping options; our free options say "Free delivery" instead of 0.00; the free shipping progress bar shows above the options, as on WooCommerce (in the store's base currency, as the hint). After a coupon or a cart change the options are drawn again, so their prices, the "Free delivery for orders over" hint and the bar follow the cart (FluentCart drew them again only after an address change). The setup wizard's "Checkout look" step now shows on FluentCart-only shops, and the FluentCart "Shipping options look" card has the layout and the progress bar.
- FluentCart: our shipping options are grouped: offices first, then addresses, then lockers; cheapest first within each group. Zone methods and other carriers keep their places. FluentCart takes the first option as the choice until the customer picks one, so that is now the cheapest office, not the cheapest option overall.
- FluentCart: the courier's logo shows first in each Econt, Speedy, BOX NOW and Pigeon Express option at checkout, abroad too. "Courier logos" turns them off.
- FluentCart: "Free delivery for orders over" and the total show under each option that is not free yet, in Bulgaria and abroad, when "Free shipping hint" is on. Nothing shows when the customer pays in another currency than the shop's.
- FluentCart: Checkout has a "Shipping options look" card with "Courier logos", "Free shipping hint" and "Logo height", also on a shop without WooCommerce.

### Fixes
- Customer checks on WooCommerce: the "Pay for order" page (after a failed payment) is checked too. Before, it offered and took cash on delivery and the hidden payment methods whatever the services said, because that page sends no checkout form. Now the billing and shipping phones of the order count there as at checkout, for an order that still needs payment, opened with its own key. Only that page and its own form read the order: a checkout, Store API or other REST request is checked by the phones it carries.
- Customer checks at checkout, on WooCommerce: for cash on delivery the services are asked one number at a time and the questions stop at the first report, so a reported customer uses up fewer lookups of the hourly limit.
- FluentCart: the "Documents" and "Company" boxes of the order page now show only to staff with FluentCart's right to see orders, as the "Delivery" box does. FluentCart lets a role that may see customers but not orders (only a custom role has that; FluentCart's own roles see both) load that side column too, and the Documents box gave such a role working links to the documents of guest orders.
- "Issue the invoice", on WooCommerce and FluentCart: a number typed in the Documents box no longer renames an invoice the order already has, for example one made when the order was paid while the page was open. The invoice keeps its number.
- FluentCart receipts, invoices and the NRA file: the delivery always carries 20% VAT, as the courier charges it, taken out of the price the customer paid for it. A cheap delivery no longer prints 21%, a cart with goods at another rate no longer changes it, and the receipt and the NRA file now show the same delivery VAT. A delivery FluentCart did not tax stays without VAT.

## 0.25.2 (2026-12-03)

### Fixes
- Vouchers are paid in advance, so there is no cash on delivery with one, and the checkout says so. A notice above the payment methods tells the customer: "Your cart contains a voucher. A voucher is paid in advance, so cash on delivery is not available. Choose bank transfer or card." It shows on the WooCommerce classic checkout, the block checkout and the pay page of an order with a voucher line, and on the FluentCart page checkout, modal checkout and checkout block. It is written when the page loads.
- WooCommerce: a cart or an order with a voucher is offered bank transfer and card only: bank transfer, the Stripe gateways (`stripe` and `stripe_...`), WooPayments, PayPal (WooCommerce's and PayPal Payments) and Mollie bank transfer. Cash on delivery, cheque and every other gateway are not offered. A shop adds its other card gateways with the filter `nashenski_voucher_allowed_gateways`; cash on delivery and the gateways of `nashenski_voucher_pay_later_gateways` cannot be added. A shop none of whose gateways is on that list (a card gateway with another name, bank transfer off) can still sell vouchers: then only cash on delivery, the other pay-later gateways and cheque are taken away. A cash on delivery gateway that has another id (a copy of WooCommerce's own) is known by its class and never offered, even when the filter names it; in the fallback a cheque gateway of another id goes too, while a shop that names cheque in the filter keeps it. Cash on delivery cannot be taken out of `nashenski_voucher_pay_later_gateways`: a filter that returns its own list still leaves it blocked. The voucher list is made last (priority 1000), on the final list, so the customer checks and other plugins cannot leave a voucher cart without its card gateway or bring cash on delivery back. My Account > Add payment method is not trimmed. A WooCommerce shop whose only payment method is cash on delivery has no payment method for a voucher: this is by design (owner accepted, 2026-12-03). An order placed with a gateway that is not offered (a posted payment method, the classic or the block checkout) is refused, with "A voucher is paid in advance, so cash on delivery is not available. Please choose another payment method." for cash on delivery.
- FluentCart: FluentCart 2.3.3 has one offline method, "Cash" (offline_payment), which covers cash on delivery, bank transfer and other manual payments. A cart that buys a voucher loses it only; card, PayPal and the other online methods stay (the notice says "Choose card or another online payment"), and FluentCart refuses a posted Cash for it in its own place-order check. An order paid in full by vouchers still goes through FluentCart's zero-total payment, and an admin can still mark a paid order paid by hand.
- WooCommerce vouchers: an order that moves to Processing (a bank transfer you set from On hold to Processing by hand) now makes its vouchers and PDF, and the "Processing order" email carries the PDF. Before, only Completed or a gateway's payment made them. The codes are made before WooCommerce's own status emails (the transition and Completed hooks run at priority 5), and still once per order, so a later Completed or payment does not make them twice.
- WooCommerce My Account: the vouchers a customer bought are listed with their balance and end date, beside the store credit locked to their email. Before, the list was empty for a buyer, because a voucher is locked to no email. Only the vouchers of the customer's own orders are shown (the newest 100 orders that made some), nothing twice, none in the trash, and never another customer's code.
- WooCommerce vouchers, a safety net: the checkout never sells a voucher for cash on delivery, but an order made outside it (the order screen, the REST API, the quick order) can have that payment method. Such an order makes its vouchers only when it is Completed, not at Processing, when the money is not in yet (a cash on delivery gateway under another id too). A cheque order is not held: it is on hold until the shop sets Processing when the cheque has cleared, and then it makes its vouchers. A shop can add other gateways that settle on delivery with the filter `nashenski_voucher_pay_later_gateways`.
- WooCommerce My Account: the list of a customer's vouchers asks WooCommerce for their orders in the way the order storage takes. With orders kept as posts, WooCommerce ignored the filter and the newest 100 orders of any kind were read, so older voucher orders could be missing, and a notice was logged.
- FluentCart checkout: when a customer had chosen Cash and then put a voucher in the cart, no payment method was checked. The first method still offered is checked now.
- WooCommerce My Account > Downloads lists the voucher PDF of each of the customer's own orders (what was bought, the order and its date, the end date), with the same secure link as the order page. The customer portal of FluentCart lists them too, under the store credit: the PDF of each order with its download button. The date is the order's day in the site time zone (an order placed at 00:30 is that day, not the one before). Orders that were cancelled or fully refunded, or whose PDF file is gone, are left out. On FluentCart the customer's newest 100 orders that made vouchers are read, as on WooCommerce, once for the whole portal page.
- Vouchers have a design of their own: the box "Voucher design" in the Extended Coupons settings (WooCommerce and the FluentCart screen) sets the voucher PDF's logo and its size, title, terms line, title, highlight and text colours, font, text size, paper size, date format, whether it prints the end date, and the shop contacts (website, email, phone) at the foot. With TokenForge active its colours are the starting point, and saving the page with the colours its fields showed keeps the voucher following TokenForge: only a colour you pick is stored. These settings are the voucher's alone: the PDF appearance of invoices (Documents) no longer changes it, nor it the invoices. The voucher no longer borrows the invoices' logo (it uses its own, else the site logo or the site icon) and its end date is printed in its own date format. On update, once, the voucher design starts from the logo and colours the shop saved for its invoices (only the ones it picked itself: colours that follow TokenForge or were never changed are not copied, and a voucher value that is already saved is kept); after that the two are separate and a change of one never changes the other. A new shop copies nothing.
- Help page: the voucher lines say that cash on delivery is not offered with a voucher and which payment methods stay, when a bank transfer voucher is made, that My Account lists bought vouchers and their PDF, that a shop with only cash on delivery cannot sell vouchers, that FluentCart's Cash method covers bank transfer too and is taken away, and where the voucher design is and that it starts from the invoice look once.

## 0.25.1 (2026-12-03)

### Fixes
- PDF vouchers on FluentCart: no VAT is charged on a voucher, except where a FluentCart category tax override still adds it; the order then gets a note to check the product's tax settings and that override. FluentCart has no filter for a line's tax, so a voucher product reads as tax exempt only while FluentCart works out the tax, and the voucher is worth what the customer paid. The product itself is not changed: FluentCart's product editor, bulk edit and "Duplicate" never see the mark, so they cannot save it, and unticking the Voucher flag brings VAT back. Before, the shop had to tick "Tax exempt" on the product's variation itself, and without it VAT was added to the voucher's price.
- PDF vouchers on FluentCart: a product sells vouchers by its own "Voucher" tab, next to "Edit Product" in FluentCart's product screen ("This product sells vouchers"), as on WooCommerce. The checkbox list "Voucher products" in the Extended Coupons settings (the first 100 products only) is gone; a product ticked there before keeps working, and saving its Voucher tab takes it off the old list.
- PDF vouchers on FluentCart: an order now says in its activity when something is wrong with its vouchers: a product named like a voucher that is not set as one (the note says VAT was charged only when the line had VAT), the Extended Coupons module being off, vouchers that could not be made (an error is logged and noted, it no longer reaches FluentCart), or a voucher line that was charged VAT after all (also logged; the voucher is still worth what was paid). Each reason gets its own note, once, however often the paid event fires. A voucher line paid 0 makes no voucher and no note.
- PDF vouchers on FluentCart: the voucher PDF goes to the customer with FluentCart's "paid" email, and, when a shop has turned that email off, it is mailed on its own, once.
- FluentCart customer portal, Store credit page: the vouchers the customer bought are listed too, with balance and end date, beside the credit locked to their email. Only the vouchers of the customer's own orders are shown, nothing twice, and none in the trash.
- FluentCart and WooCommerce order screens: "Give store credit instead of a refund" (the button on FluentCart, the order action on WooCommerce) is not offered on an order that sold vouchers, and its action refuses such an order with a note. The vouchers stay valid, so the credit would pay the customer twice; cancel or fully refund the order instead, which sets what is left on its vouchers to 0. An order paid with a voucher keeps it.

## 0.25.0 (2026-12-03)

FluentCart support: the plugin now runs on shops with WooCommerce, with FluentCart, or with both. On a FluentCart-only shop its settings are under FluentCart > Nashenski Commerce.

### New
- FluentCart: the settings screen under the FluentCart menu, with the same sections, cards, jump menu and save bar as on WooCommerce. Sections that need WooCommerce stay hidden there.
- FluentCart: the setup wizard asks the same questions and writes the answers into FluentCart (store details with the EIK and VAT number, VAT on or off with a Bulgarian VAT registration at 20%, and 9% when asked, a required phone, the couriers).
- FluentCart: Econt, Speedy, BOX NOW and Pigeon Express as FluentCart shipping carriers, with office, locker and address rates from the couriers' price lists, the same prices as on WooCommerce, and free delivery over a total. The office and locker picker opens under the chosen rate, and Place Order is refused without a place. It also works with FluentCart's country, region or street fields turned off: the town search and the street picker take their place.
- FluentCart: waybill label boxes for all four couriers on FluentCart's order screen, the label made when the order is placed (when that setting is on), the hourly tracking check, and FluentCart's shipment kept in step with the label. A new setting, off by default, marks the FluentCart payment paid and the order completed when a cash on delivery parcel is delivered.
- FluentCart: cash on delivery and "Customer pays the courier on cash on delivery" per courier in FluentCart's carrier settings. When the customer pays the courier, the checkout says so and the delivery stays out of the order total.
- FluentCart: Econt and Speedy prices abroad ("Ship abroad" per carrier, off by default), with free delivery abroad per country. Cash on delivery is not offered for an address abroad.
- FluentCart: the minimum order amount in the cart, the cart drawer and at checkout; abandoned carts with reminders and a link that reopens the cart (FluentCart > Abandoned carts on FluentCart-only shops).
- FluentCart: company fields as on WooCommerce (MOL, registered town and address, the EIK check), shown inside FluentCart's Business Information on the order screen. "Legal Registration ID" reads EIK.
- FluentCart: N-18 documents. Order documents, invoices and credit notes are made for FluentCart orders and refunds, with one numbering across both shops. They go with FluentCart's customer emails, show on the thank-you page and in the customer portal, and have smart codes for FluentCart's email editor. With FluentCart Pro, its receipt PDF is our invoice.
- FluentCart: the NRA audit file, the Delta file and the invoice archive include FluentCart orders, with the NRA payment kind per FluentCart payment method. Data exports are under the FluentCart menu on FluentCart-only shops.
- Company lookup (Checkout > Company lookup, off by default): with a CompanyBook key, typing the EIK at checkout fills the empty company fields (name, MOL, address, town, postcode, VAT number) from the Bulgarian register, on the classic and block WooCommerce checkouts and on FluentCart. Answers are kept 7 days, and each visitor can ask 10 times in 10 minutes.
- Extended Coupons (Modules > Extended Coupons, off by default), on WooCommerce and FluentCart:
  - Store credit: an amount on a code that only one customer email can use. Each paid order takes off what it used, and a cancelled or refunded order gives it back. Give store credit instead of a refund from an order, or add it on the Store credit screen. Customers see their balance in My Account or the FluentCart portal.
  - PDF vouchers: tick "Voucher" on a WooCommerce product, or choose the voucher products in the Extended Coupons settings on FluentCart. When the order is paid, each voucher gets a unique code worth what was paid, sent as a PDF with the order email. A voucher is multi-purpose: no VAT when it is bought, VAT on the goods when it is spent, and it pays part of the total as a payment, not a discount (NRA answer 55-0002-91).
  - Coupon restrictions, product rules and the fixed coupon bigger than the order: see Changes.
  - Import from Smart Coupons: its store credits and settings come over once it is turned off. While Smart Coupons is active, Extended Coupons waits.

### Changes
- NRA audit file in euro: the file of a month from January 2026 has every amount in euro, as Annex 38 of Ordinance N-18 now asks, and the file of a month up to December 2025 stays in leva. An order or refund in the other of the two is converted at the fixed rate 1.95583 and rounded to the cent before the file adds it up, so a converted order can differ by a cent from its invoice, which stays as it was issued. Before, the file held each order's amounts in the order's own currency. An order in any other currency has no fixed rate: it stays out of the file, and its number shows on the Data exports screen and in the monthly email, to report with your accountant. A month that makes no file but has something to tell, such as a month whose only sale is in another currency or one with only refunds, now gets the monthly email too, without a file and with the notes. Before, no email went. The filter nashenski_export_nra_rate can give a rate for such a currency. The totals line under the file shows the file's currency.
- Microinvest Delta file in euro, by the same rule as the NRA audit file: the totals of the invoices and credit notes of a month from January 2026 are in euro, those of a month up to December 2025 in leva. A document in the other of the two is converted at 1.95583 and rounded to the cent; one already in the file's currency is written as it was. Before, each total was written in the document's own currency. A document in any other currency has no fixed rate: it gets no row, and its order number shows on the Data exports screen under the download link (alone when the month then has no file). The filter nashenski_export_nra_rate can give a rate for such a currency in both files.
- Coupon restrictions on WooCommerce (Extended Coupons): a Restrictions panel in the coupon's Usage restriction tab limits a promo coupon by payment method, shipping method (a WooCommerce method, or a courier by office, locker or address), user role (guests too, excluded roles win), the number of earlier paid orders or new customers only, excluded emails (an address or @domain), coupons it works or does not work with ("does not work with" is kept two-way on save; the later coupon is refused), and the billing or delivery address (towns in Latin or Cyrillic, postcodes with a * ending). A coupon that stops fitting is removed from the cart with the reason, and the order is refused at placing, in the classic and the block checkout, when the payment or shipping method is wrong. Store credit and vouchers are never touched. With Extended Coupons off, a coupon that carries restrictions is refused instead of working for everyone.
- Store credit has its own screen, on WooCommerce under Marketing > Store credit and on a FluentCart-only shop under FluentCart > Store credit: it says what store credit is, lists every credit and voucher with its customer email, balance and starting amount, end date and where it came from, and adds a credit for one customer email with an optional end date and note, emailing the code to the customer if you want. On a WooCommerce coupon the store credit box now shows the customer email right next to it (the same value as Allowed emails). New setting "Store credit can pay at most (%)": a store credit then pays at most that share of the goods with VAT, on WooCommerce and FluentCart, and the rest of the balance stays on the code; delivery is never paid with store credit, and vouchers are not capped. The default, 100, changes nothing. Voucher products are marked in the WooCommerce products list, and the settings and the Help page say how to sell vouchers on each shop.
- Product rules for coupons on WooCommerce (Extended Coupons), in the same Restrictions panel: attribute values to include or exclude (Colour: Red; a variation counts by its own value), up to three taxonomy rules (include or exclude terms of product categories, tags, type, shipping class, visibility or any other product taxonomy; the terms of a rule are "or", the rules are "and"), and a quantity range (minimum and maximum, both included) of the whole cart or of chosen products and categories. The discount reaches only the lines that fit, a fixed cart coupon included; a cart with no fitting line, or a quantity out of range, refuses the coupon with its reason, and the order screen runs the same checks. WooCommerce's own product and category fields still apply. Store credit and vouchers are never touched.
- Coupon restrictions on FluentCart (Extended Coupons): the same rules for the coupons of FluentCart > Coupons, set on a new page under the FluentCart menu, Coupon restrictions: pick a coupon, tick the payment and shipping methods (FluentCart's own, or a courier by office, locker or address) and the user roles (guests too), set earlier orders or new customers only, excluded emails, coupons it does not work with (kept two-way) or works with, towns and postcodes of the billing or delivery address, attribute values, category and brand rules and a quantity range. A coupon that does not fit is refused with its reason where FluentCart shows its coupon messages, the discount reaches only the lines that fit, and the order is refused when placed for a wrong payment method or a customer or address that does not fit. The payment method is checked only when the order is placed. Store credit and vouchers are never touched. With Extended Coupons off, a coupon that carries restrictions is refused instead of working for everyone. The Extended Coupons settings text and the Help page link the new page.
- Fixed coupon bigger than the order (Extended Coupons), on WooCommerce (Fixed cart discount) and FluentCart (Fixed): a new setting "Fixed coupon bigger than the order", which each coupon can override in its Restrictions panel (WooCommerce) or on the Coupon restrictions page (FluentCart), chooses between three things. Allow it, the rest is lost, as before (the default, so nothing changes until you choose). Allow it and give the rest as store credit: when the order is paid (a cash on delivery order: when it is completed), the unused part of the coupon becomes a new store credit locked to the billing email (gross, so on prices without VAT the unused net part plus its VAT), once, named in the customer's order email, shown in My Account or the FluentCart portal and on the Store credit screen as "Rest of coupon X in order N"; a cancelled or fully refunded order takes it back (removed when nobody used it, else a note). Or refuse the coupon until the goods, with VAT and after other discounts, delivery left out, reach its amount, with a sentence that names the amount. Store credit, vouchers, percent coupons and fixed product coupons are never touched.
- The plugin header no longer requires WooCommerce, so the plugin can be activated on a FluentCart-only shop. With neither shop active it shows one notice and does nothing else.
- On FluentCart shops, FluentCart's shopper requests use the site language, so our texts and FluentCart's match the page.
- A month without a sale to report gets no NRA file: the export says why, and mentions refunds to discuss with the accountant.
- The import from BulCommerce runs for at most ten minutes. A very large import that stops can be run again.
- Updates come from WordPress.org only. The "Nashenski Commerce Beta Updates" plugin is retired: deactivate and delete it. GitHub releases carry only the WordPress.org zip.

### Fixes
- Econt: a private customer is sent as a private person. Before, Econt refused the label ("За юридическо лице, задължително се попълва упълномощено лице") when the customer's phone belonged to a firm in Econt's client list.
- Econt: the shipping payment option "On credit" is now "On a credit agreement with Econt", and its help says a cash on delivery agreement alone is not enough. When Econt refuses a label paid on credit ("грешен клиентски номер за платец подател"), the label is sent once more paid in cash, with an order note.
- Speedy: a fixed delivery price added to the cash on delivery amount now goes on the order too, as its delivery line with VAT, so the documents and the NRA audit file show what the courier collects. An order that already has documents is not changed; a note asks for a corrected document. A FluentCart order does not take the fixed price, and a note says so.
- Speedy label contents: product names are separated by ", " again (they ran together).

## 0.24.0 (2026-11-26)

### New
- Import from BulCommerce 1.6.4 (Help > Moving from another plugin): the company, document, NRA, accountant and NepoStop settings, the courier logins and sender details, one Nashenski method for each BulCommerce method in your shipping zones (its title and free shipping total; the old method is turned off and cash on delivery follows the new one), and on orders the waybills (Econt, Speedy with every parcel, BOX NOW, Pigeon Express), the courier shipping lines and the company details with their VIES check. The numbers of its sales documents, invoices and credit notes go onto their orders and refunds, and both counters continue after its highest numbers, also those of its FluentCart shop. Only empty Nashenski settings are filled. Its licence key, Stripe settings, webhook key and backup token are never read. Everything else it saved stays in "From earlier plugins" on the order.
- BulCommerce is imported only while it is off. Until then, and again if it is turned on after the import, Nashenski Commerce makes no documents while a new number could clash with one of its numbers, as for the mreja.net N-18 plugin.
- A Nashenski Commerce item with the plugin logo in the admin menu opens WooCommerce > Settings > Nashenski Commerce.
- Waybill labels: only one label request per order runs at a time. When a courier gives no clear answer (timeout or server error), the order is marked and new labels wait until you check the courier and confirm in the label box.
- Courier price errors: each courier's last price errors at checkout, in the courier's own words, show in the label box and on the courier's settings tab, never to shoppers. The courier tab also counts products without a weight (priced at the default 1 kg) and links to them.
- Second copy: a second copy of the plugin in another folder stays off and shows one notice naming both folders. Its activation is refused, and deleting it keeps the running copy's data.
- The EIK of a company customer, the shop's own EIK in the setup and in Sales documents, and the EIK for the NRA audit file are checked with the BULSTAT check digit.
- Help page: the Support card adds help@nashenski.com and the manual (nashenski.com/manual); a new Troubleshooting card answers ten common problems.
- Plugin language in Overview: Auto (the site language), Bulgarian or English for the plugin's own texts. The WordPress.org zip now ships the bundled translations.
- Minimum order amount in Checkout settings: the cart, the classic and block checkout and the quick order refuse an order whose products (with VAT, after coupons, without delivery) cost less, and say how much is missing.
- Settings: on wide screens the cards sit in two balanced columns with a menu of the card titles; the Save button stays at the bottom of the screen and says when there are unsaved changes; help under fields takes less room.
- Readable PDF names: a downloaded document, an email attachment and the invoice ZIP for the accountant are named by kind, number and order, for example faktura-0000000123-poruchka-4567.pdf or kreditno-izvestie-0000000124-poruchka-4567.pdf (Bulgarian words in Latin letters). The stored files keep their random names, so nobody can guess them.

### Fixes
- Documents show the logo set in Sales documents also when an image optimizer, CDN or media offload plugin removed its file from the uploads folder: the logo is then read once from its address on the site. Before, such documents had no logo.
- Document colours with TokenForge: while "Follow TokenForge colours" is on, the colour fields show the palette colours the documents print. Saving a colour of your own turns following off, so the colour you set is the one that prints. Before, the fields showed colours the documents did not use.

## 0.23.6 (2026-11-25)

A full review of the plugin. The fixes below come from it.

### Changes
- Documents and the Delta file use the site's time zone. An order placed at 01:30 Sofia time on 1 December is dated 01.12 on its order document, invoice, credit note and in the Delta file, like its QR code and the NRA audit file already were. Before, these used the UTC day (30.11).
- The Delta file and the invoice ZIP take each document by its own date: an invoice in the month it was issued, a credit note in the month of its refund. Before, an invoice issued in December for a November order went into November's files.
- The NRA audit file keeps a sale that was paid in the month and refunded later, also when the order was cancelled. A cancelled order with no refund, such as a refused cash on delivery parcel, stays out. Making an older month's file again now gives the same totals as the first time.
- BOX NOW and Pigeon Express refuse a second label while the order has a live one. Cancel the label to make a new one.
- The "Customer countries" setting is always shown under Checkout, also with no courier turned on.
- Speedy and Pigeon Express address searches start at the second typed character.

### Fixes
- Labels made from the orders list or by the status automation follow the order's current payment method: cash on delivery is added when the order was switched to it and removed when it was switched away. Econt and Speedy.
- Speedy fiscal receipt: the delivery row uses the delivery's real VAT rate, not always 20%.
- Econt labels for companies: the company and VAT numbers are read correctly when the customer typed the VAT number without the country prefix or with spaces.
- Speedy offices in the label box are looked up in the order's country. Before, a Greek or Romanian order could get Bulgarian offices, and the checkout could show the wrong list for that town.
- Customer emails no longer print the number of an Econt or Speedy waybill that was cancelled.
- BOX NOW: the print link in the orders list works again. A label is made after checkout only for orders that ship with BOX NOW. An error reply from BOX NOW is no longer taken as a made or cancelled label.
- A new label on an order clears its old delivered or returned state, so the hourly check follows the new parcel.
- The courier tiles above the orders list are not rebuilt on every order status change.
- A failed data-update check tries again by itself, up to three times an hour apart, and its notice says that document numbers and exports wait.
- Credit notes: a refund by amount with no reason shows its total. The custom export shows the credit note number with shared numbering.
- A waiting refund document whose refund or order was deleted no longer retries forever.
- The custom documents export no longer reads every older order on stores without HPOS.
- Customer checks: "Hide these payment methods" also applies when the classic checkout is submitted, the hourly lookup limit counts per visitor and keeps cash on delivery hidden once reached, and a failed nekorekten answer is not asked again on every order screen view.
- Block checkout: the VAT number is checked (format and VIES) and the EU VAT exemption applies, as in the classic checkout. Extra email and phone fields are checked too.
- Block checkout with "Bulgaria only": the hidden country is Bulgaria for every shopper. Before, a store based abroad, a geolocated visitor outside Bulgaria or "No location by default" left it empty, and the order could not be placed.
- Classic checkout: the company EIK is checked, as in the block checkout.
- Quick order from the cart keeps the cart's coupons and the chosen variation.
- Abandoned carts: a reminder is no longer delayed by older carts waiting for their next reminder.
- Suggested settings and the setup wizard change the real transliteration, postcode, countries and courier logo settings. Leftover options from 0.23.0 to 0.23.5 are removed.
- Connectix and NepoStop start at the intended warning levels.
- Tooltips and descriptions are back on courier profile, automatic label, insurance, locker size, ship-from and the NRA payment fields.
- Checkout pickers: a slow reply for an earlier town no longer replaces the list for the current one, a failed reply can be tried again, and the focus stays in place after Change or a choice.
- Order screen pickers start empty for each order instead of the last office chosen in this browser.
- Label boxes: a second click while a request runs is ignored, the focus stays on the control you used, and errors are read out by screen readers. Speedy street search shows the results of the latest typing.
- Quick order: the side panel opens as a dialog (focus inside, Escape closes it), and a failed send shows an error.
- Custom export: a refused delete keeps the saved templates.

## 0.23.5 (2026-11-23)

### Fixes
- Waybill box on the order screen: "Refresh the status" now moves the steps and the header pill at once. Before, only the shipment history changed, and a delivered parcel still showed "Created" until the page was reloaded.

## 0.23.4 (2026-11-23)

### Fixes
- Orders list, Waybill column: the pill shows where the parcel really is (created, picked up, on the way, at the office or locker, delivered, going back), from the same courier data as the waybill box on the order, whose header pill now says the same. Until the courier was asked, the list shows only the waybill number. Before, every waybill without a delivery or a return showed "On the way", even long after delivery.
- The hourly courier check runs whenever Econt, Speedy, BOX NOW or Pigeon Express has its login, not only when a status is chosen for delivered or returned parcels. "Do not change" now only keeps the order status.
- The check reads completed orders of the last 60 days too, after the open ones, so open orders still get their new status within the hour. A completed, cancelled, refunded or failed order never gets a new status from it; a delivery or a return is noted on the order.
- Pigeon Express parcels are followed with all their steps: picked up, on the way, ready at the office or locker, and delivered when the receiver takes the parcel. The waybill box and the customer's order page show the steps too. A Pigeon Express parcel going back is not recognised yet.
- "Refresh the status" in the waybill box and the hourly check send the same request, and the order is saved only when the courier's answer changed, once per check.

## 0.23.3 (2026-11-23)

### Fixes
- Orders list tiles: a completed order with a waybill counts as delivered, not "On the way". Shops that do not follow parcels by courier tracking no longer see old completed parcels, and their cash on delivery total, as still on the way.

## 0.23.2 (2026-11-21)

### Fixes
- Card payments: the sales document made at checkout had no payment ID in its text and QR code, because the card gateway completes the payment after the order is placed. When the payment completes with a transaction ID, the sales document, and the invoice when it exists, are made again under the same numbers. The separate invoice copy is not emailed to the accountant a second time.
- NRA audit file: the refunds query asks for refunds only. The file is unchanged; a month with many orders is read faster.

## 0.23.1 (2026-11-21)

### Changes
- Rebuilt from scratch. `license.txt` is the plain GPLv3 text.
- The import from Bulgarisation for WooCommerce lists it under its name alone.

## 0.23.0 (2026-11-20)

Back up the database before this update. The plugin renames all of its stored data, so it moves the data of your site once, in the background.

### New
- Data update: after the update the plugin copies its settings, order data, order line data, customer data and scheduled jobs to the new names. Settings and jobs move on the first admin or cron request; orders move in batches of 500 through WooCommerce's scheduled actions, so a large store is never stopped. A notice on the Dashboard, the Plugins screen and the WooCommerce screens shows the progress. Document numbers, credit notes and exports wait until the copy is checked, so no number is given out twice. The copy is checked key by key before the new data is used. If the check fails, the old data stays in use and the notice points to WooCommerce > Status > Logs (source `nashenski-upgrade`).
- The old data is kept for 30 days after the check, then removed. Until then you can go back: Tools shows "Roll back the data update" (and "Remove the old data now"), or run `wp nashenski upgrade rollback`. The rollback puts every value back under its old name, so you can then install 0.21.12 again. After the old data is removed, only your database backup can take you back.
- WP-CLI: `wp nashenski upgrade status`, `run`, `verify`, `rollback` and `cleanup` (`cleanup --now` removes the old data at once). On a multisite network each site updates on its own; run the command per site with `--url`.
- EU VAT: VAT comes off only for a company whose VAT number VIES confirms. A number that only looks right is no longer enough. When VIES does not answer, the order goes through with VAT and the checkout, the thank-you page and the order email tell the customer why. The order gets a note and a "Check VIES again" button, and the plugin checks the number again every hour, for up to 3 days. Once VIES confirms it, you get an email and an admin notice to refund the VAT with a WooCommerce refund, which makes the credit note. The plugin never moves money itself.
- Orders list: shipping tiles with a filter by courier and waybill state. WooCommerce Analytics has a Couriers report.
- Order screen: a Documents box with the document links and a field for your own invoice number, the courier line on the order, compact waybill boxes with the delivery steps, and a VAT mark for EU VAT orders. The customer's order page shows the delivery steps.
- Abandoned carts use the standard WordPress list table. The NRA file email and the quick order emails are WooCommerce emails, so you can edit them in WooCommerce > Settings > Emails.

### Changes
- New names for every class, file, option, meta key, hook, AJAX action and scheduled job. The settings are now one option per area (`nashenski_documents`, `nashenski_courier_econt` and so on) instead of about 165 single options. The company checkout fields are now `billing_nashenski_is_company`, `billing_nashenski_company_id`, `billing_nashenski_manager` and `billing_nashenski_company_address`. The shipping method ids (`nashenski_econt`, `nashenski_speedy`, `nashenski_boxnow`, `nashenski_pigeon`) stay, so shipping zones and other plugins' settings keep working.
- Custom PDF templates must be made again. A template copied from 0.21 uses classes that no longer exist. Such a template is now skipped: the document is made with the bundled template and the log says so once. Copy `includes/documents/views/document.php` and return its path from the `nashenski_document_view` filter.
- Delivery VAT follows the goods: the delivery gets the goods' country and rate from your WooCommerce tax rates, so with 9% goods only it is at 9%. A rate counts for the delivery even when its "Shipping" box is off, as before. There is no 20% fallback: with no rate set up, the delivery has no VAT, as the goods. A fixed or table price you typed with VAT is exactly what the shopper pays, also on the waybill's fixed fee.
- WP-CLI settings use the area and key, for example `wp nashenski setting get modules.econt`. The 0.21 names (`apis_enable_econt`) still work, with a warning.
- A shopper who chose an office or a locker before the update keeps the choice: the old checkout session values and the old picker cookie are read too, also on cached checkout pages.
- The data update works with a persistent object cache (Redis, Memcached). It empties the cache of the orders it changes, and the whole cache when a group cannot be emptied, so no screen shows old or empty values. The check reads around a stale cached "missing" list, and a rollback writes only the options it put back.

### For developers
- `nashenski_rate_flat_vat` gets the delivery's own rate as its default (a float such as 20.0 or 9.0, 0 when no rate is set up) instead of 20.
- The 0.21 hook names, global functions (such as `nashenski_get_option()`), the front-end AJAX actions for offices, streets, lockers and address search, and the old WP-CLI setting names still work but are deprecated since 0.23.0. WordPress shows the deprecation notice when `WP_DEBUG` is on. The old and new hook names are listed in `includes/compat/hook-names.php`. Settings are read with `Nashenski\Core\Settings::get( $area, $key )`.
- Hooks bound to one courier are now one hook per subject, with the courier as the last argument (for example `nashenski_rate_result` with `$rate, $method, $courier`). Old callbacks get their old arguments in the old order, except in the cases below.
- Old hooks that changed: `nashenski_admin_settings_after_save_fields` gets the area (`courier_econt`) instead of the tab class, once per saved area. The Connectix, Nekorekten and NePoStop field filters each run on all three customer check screens. `nashenski_shipping_fixed_price_tax_rate` also runs on the waybill screens.
- Nashenski Pro needs 0.10.0 or newer with this version. The main file defines `NASHENSKI_COMMERCE_API` (2) for it. An older Pro stays idle and a notice says how to update it.
- Classes are in `includes/`, one folder per area (`core`, `settings`, `courier/econt` and so on). There are no class aliases for the old names. Pimple is no longer bundled.

### Fixes
- EU VAT: a company whose VAT number VIES confirmed paid no VAT on the goods but still paid VAT on the delivery. The delivery is now VAT free too.
- EU VAT: VAT numbers are checked through the VIES REST service with a 10-second limit, so a hanging VIES no longer holds the checkout for up to a minute. A time-out counts as VIES not answering: the order goes through with VAT and the number is checked again later. The PHP SOAP extension is no longer needed.
- Express checkout: Apple Pay, Google Pay and other express buttons of Stripe, WooPayments and PayPal Payments are hidden when the cart ships and a courier method is on. They skip the checkout form, so no office, locker or address could be picked, and the order was refused after the customer confirmed. Carts that do not ship keep them. The `nashenski_hide_express_buttons` filter turns them back on. PayPal Payments' Apple Pay and Google Pay on the block cart and checkout have no filter for this: turn them off in PayPal Payments.
- Courier labels: cash on delivery amounts and Econt line prices are sent with exactly two decimals and no thousands separator.
- Econt packing list: each line adds net and tax before rounding (5.07 was sent as 5.06 on PHP 8.4 and newer). When a coupon, a negative fee or "round at subtotal" leaves the lines apart from the order's cash on delivery amount, the difference is shared over the product lines by their prices, so Econt accepts the label and a partial delivery still charges each line its part. An amount edited by hand or saved before the order changed is left alone, so Econt still refuses a wrong amount.
- Econt and BOX NOW: a declared value sent as a list is ignored instead of raising a PHP warning.
- Econt, Speedy and Pigeon Express: a product with a negative side, or a side under 1 mm, is packed as a product without sizes instead of stopping the price calculation with an error.
- BOX NOW label: a declared value that is not a number no longer stops the request with an error.
- Speedy price check: a reply without the VAT amount no longer raises a PHP warning.

## 0.21.12 (2026-11-16)

### New
- Office and locker names follow the page language. On a page that is not in Bulgarian (WPML, Polylang or the site language) the checkout lists show Econt's and Speedy's own English names, BOX NOW's Latin locker names, and the rest in Latin letters by the Bulgarian Transliteration Act. The Speedy map opens in English there. The waybill does not change: it uses the office or locker number. Add-ons can turn this off with the `nashenski_latin_place_names` filter.

### Changes
- readme.txt: a shorter description and an FAQ for every feature.

## 0.21.11 (2026-11-13)

### Fixes
- WooCommerce Subscriptions: a renewal or a new subscription no longer copies the document files, numbers and dates of the earlier order. A renewal used to delete the earlier order's English order document and invoice files when it made its own, and could repeat its invoice number.
- Delivery prices: an Econt, Speedy or Pigeon Express reply without a price is an error, so the public price list applies or the option is not shown. Before, such a reply could show the delivery as free.
- Abandoned cart reminders: links and web addresses typed into the name field are removed, and the email no longer turns shopper text into links. The quick order form uses the same rule.
- Abandoned carts: a visitor with an empty cart no longer writes to the database on every page view.
- Abandoned carts: an address that unsubscribed stays unsubscribed after its cart is deleted. The store keeps a code made from the email, not the email itself.
- EU VAT: the checkout no longer asks an outside service (ipinfo.io) for the shopper's country. It uses only what WooCommerce knows on the site.
- EU VAT: the VAT box shows on the order screen of stores with WooCommerce's order tables (HPOS), and the VAT number is in the WooCommerce REST API order data. When VIES is down for a country, the check waits 5 minutes before it asks again; a busy service or a wrong number is tried again at once.
- Exports: the export builder and the import read orders in batches, so large stores no longer run out of time or memory.
- Exports: the invoice archive and the NRA file show their error on the screen when the file cannot be made.
- Order documents: an error of any kind while documents are made no longer stops the checkout or the status change.
- Plain text emails show the tracking number as text with its link, not as HTML.
- The company name on invoices is no longer transliterated.
- Econt town search runs only when Econt is used at checkout, accepts only two letter country codes and waits 5 minutes after a failed call.
- BOX NOW: a refused login is not tried again on every request for 5 minutes; saving the settings tries at once.
- The REST API media list hides only the private documents, not every PDF, XML or TXT file, and robots.txt no longer blocks the plugin's CSS and JS.
- Smaller fixes: the Connectix box after a failed label, the Reports box markup on the order screen, the EU VAT box markup, the nekorekten.com delete confirmation without inline script, the impossible price check script loaded only where it is used, the comment on the time of the monthly NRA email.

## 0.21.10 (2026-11-13)

### Changes
- Security Audit: every function that reads a form, a link or an AJAX request checks its nonce first, on its own, and only then reads the fields; actions that change data also check the user's rights. This covers the checkout update, the checkout field rules, the Pigeon Express label payment, the order withdrawal form, the quick order, the abandoned carts screen and the export, report and price screens.
- Security Audit: notices after an action (carts reminded or deleted, documents regenerated, import or setup done) show only when the link carries its nonce. The filter, page and edit links of the abandoned carts screen and the courier links in the settings carry one too; an old bookmark opens the default view.
- Security Audit: CSS and scripts are escaped where they are printed. The quick order, withdrawal form and email settings scripts are now files in assets/js. The quick order button asks for a fresh security token on each click, so it also works on cached product pages.
- Security Audit: the plugin no longer defines WordPress's FS_CHMOD_DIR and FS_CHMOD_FILE. Its own files get the permissions of their folder, as uploads do.
- Security Audit: document and export download links carry a nonce besides their signature. A link on a page left open for more than a day needs a reload.
- Security Audit: only standard file types in the plugin. Library licence files end in .txt, the NRA audit schema is dex-audit-schema.xml, and unused PDF library files (encoding maps, the PDF/A colour profile) are left out. The WordPress.org zip has no .pot file.
- Security Audit: XML uploads are no longer allowed on the whole site. The plugin allows the type only while it saves its own NRA audit file.
- Security Audit: deactivating or deleting the plugin clears every scheduled job, the daily export file cleanup and the 0.21.8 background step too. The jobs come back when the plugin is turned on again.
- Security Audit: the courier choice cookie, the export settings and the delivery choice on the order screen are sanitized before and after they are decoded. The checkout form of "update order review" is taken from WooCommerce, not read from the request.
- Security Audit: every file the plugin sends (an export, a stored document, a courier label) goes through one place, with its content type and "nosniff".
- Security Audit: the settings, export builder and quick order scripts put texts on the page as text and build their rows and tables as elements, not as HTML strings. The Econt label preview opens only addresses on Econt's own hosts.
- PDF documents: the logo is read from its file in the media library. A custom template that asks for Helvetica, Times, Courier or a generic font family now prints in the DejaVu font, which has Cyrillic letters; the unused built-in font metric files are left out of the plugin.
- The libraries and fonts that come with the plugin, and the DejaVu font licence, are listed in assets/licenses/third-party-licenses.txt.
- Abandoned carts: the cart table is read through the object cache, and every change clears it.
- Security Audit: every request of the order screen label tools and of the checkout pickers checks its nonce itself, and the label tools also check the right to manage the store. A label request with a missing order or value answers with an error, with no PHP warning.
- Security Audit: the quick order form is read from a public, read-only address of the REST API (nashenski/v1/quick-order/form) with a fresh security token in it. The request that only handed out a token is gone.
- Security Audit: a courier login, key or secret is saved as typed, with any printable character. Only control characters and broken text are taken out.
- Security Audit: list choices and rule values of the checkout fields are saved without HTML tags.
- Security Audit: a label PDF from BOX NOW or Pigeon Express is sent only when the courier answers with a file. Courier requests that get no answer are handled as errors.
- Security Audit: the label preview shows addresses on Econt's own hosts only.
- The monthly exports (NRA file, Delta, invoice archive) send the chosen month as "period".
- Deleting the plugin also deletes the options that only remember the state of a screen or notice. Settings, documents, numbering and import flags stay, as listed at the top of uninstall.php.
- The suggested privacy policy text names every outside service: Econt, Speedy, BOX NOW, Pigeon Express, the office maps (Google Maps for Speedy), nekorekten.com, Connectix, NepoStop and VIES.
- The hourly shipment check reads at most 500 open orders a run. The filter value -1 now means 500, not every order at once.
- After the settings of a tab are saved, one action runs for every tab: nashenski_admin_settings_after_save_fields, with the tab class as its argument. The older names with the class in them still run.
- New orders save the VAT number check under _nashenski_vat_number_is_validated and _nashenski_vat_number_is_valid. Older orders are read from the earlier names.
- The quick order form and the block checkout price texts are styled from CSS files; scripts no longer add style elements to the page.
- The withdrawal link in emails now carries the order number as nashenski_order. Links in emails sent before this version still open the form, without the order number filled in.
- Old settings links (admin.php?page=nashenski&tab=...) open the Nashenski Commerce settings at the start.
- Invoice settings: Documents > Invoices and documents has one checkbox, "Enable invoices", and one choice, "How to issue invoices". They replace "When to generate invoices?", "Invoice numbering" and the "Company invoice fields" checkbox.
- Invoice settings: with "Enable invoices" on, the checkout shows "I want an invoice for a company" with the company fields, and the website makes the invoice of every order where it is ticked. Invoices are for companies only; "Always" is gone.
- Invoice settings: "How to issue invoices" is "On request, not in the NRA audit file" (the default: orders with an invoice are left out of the file and the monthly audit email) or "On request, in the NRA audit file", which needs "Enable N-18" on.
- Invoice settings: the website makes and numbers every invoice. The "Own invoicing program" choice is gone. "Make invoice" on the order screen still takes a number you type, and the next number continues after it.
- Invoice settings: your old choices are carried over once. "Disable invoice generation" becomes off. Any other choice becomes on: in the NRA audit file with "Website invoices", out of it with "Own invoicing program". Documents and numbers already made do not change, and orders kept out of the NRA audit file stay out. A store that never saved "When to generate invoices?" keeps the company box it had: on while documents are on, unless "Company invoice fields" was off.
- Invoice settings: check after the update. If invoices were disabled and only "Company invoice fields" was on, the company fields are off now; turn on "Enable invoices" to get them back. Stores on "Add only fields on checkout" now get an invoice for each order where the box is ticked.
- Invoice settings: the imports from Bulgarisation for WooCommerce and from the mreja.net N-18 plugin set the two new settings from those plugins' invoice settings. The company fields keep their names and order data.
- Invoice settings: the setup wizard asks "Only for companies" or "No invoices".

## 0.21.9 (2026-11-12)

### Changes
- Changelog wording only. No code changes from 0.21.8.

## 0.21.8 (2026-11-11)

0.21.7 was not released; its changes are part of 0.21.8.

### New
- Who pays the courier: Econt, Speedy and Pigeon Express methods in a shipping zone have "Customer pays the courier", the payment methods for which the customer pays the delivery to the courier on delivery. Then the price is shown for information only ("6,50 €, paid to the courier on delivery, not included in the total") in the checkout, the cart, the emails, My Account and the order screen; the delivery is not in the order total, on the documents or in the NRA audit file; and the waybill is paid by the receiver. With any other payment method the shop collects the delivery: it is in the total and on the documents, the sender pays the courier, and cash on delivery collects the whole order total. The total follows the payment method the customer picks, in the classic, block and page builder checkouts. Free shipping, deliveries abroad, and Speedy or Pigeon Express with a fixed price are always collected or paid by the shop. BOX NOW cannot charge the customer, so it has no list. The courier box on the order screen can still change the payer of one waybill.
- Each order keeps who paid the courier as decided at checkout, so later setting changes do not change its documents. Credit notes follow their order.
- Quick orders and orders made on the order screen follow the same rule: it is decided once the order has a shipping method and a payment method, and again when the payment method changes on the order screen, until the order has documents (at the latest when its first document is made). Checkout orders keep their checkout decision; when their payment method is changed on the order screen, a notice asks to check the delivery line and the waybill by hand. A waybill made on the order screen for an order whose customer pays the courier keeps its price as information, not in the total. In the label box, a waybill paid by the sender leaves such an order as it is (the shop pays the courier). A fixed price the shop collects in the cash on delivery amount makes it an order the shop collected once the courier accepts the waybill, while it has no documents, and a later waybill paid by the receiver puts it back; once it has documents, such a waybill is refused. Choosing the receiver as payer on an order the shop collected shows a warning. Documents decide before they read the order, also when the first one is made before the number.
- Update: every Econt and Speedy method marked as a courier (the "Is ... courier?" setting, on by default) and every Pigeon Express method get cash on delivery in their list, whatever "Remove delivery from documents" was, so their cash on delivery orders keep the same money flow (Pigeon Express documents now leave that delivery out to match its waybills). Econt or Speedy methods marked as not a courier get an empty list: their cash on delivery waybills are now paid by the sender, with the delivery in the cash on delivery amount and on the documents. Abroad the shop always collects: Econt cash on delivery orders abroad, before paid by the receiver, are now paid by the sender. "Remove delivery from documents" is gone: when it was on, "Is ... courier?" is turned on for every shipping method in a zone or on an order, so orders made before the update keep their documents and NRA lines as they were.
- New Econt, Speedy and Pigeon Express methods (also those added by the setup, the import from other plugins and the move from Bulgarisation) start with cash on delivery in "Customer pays the courier". A cart whose goods cost nothing (a free sample, a 100% coupon) is always collected by the shop, so it can be ordered.
- Shipping methods of other plugins keep the old rule: "Is ... courier?" in Documents > Shipping on documents (now shown only for them) leaves their delivery out of documents and the NRA audit file for cash on delivery orders.
- Econt packing list: a delivery the shop collects (in the cash on delivery amount) is a row of the list. The Speedy box leaves a delivery the customer pays the courier out of its default cash on delivery amount.

### Changes
- Shipping option cards (Cards and Side by side looks): the courier logo in a box of the same size for every courier, the delivery type as the main line and one short price line ("Price after address", "Free", or "3,52 € to the courier"); the courier name stays for screen readers. The longer text of the chosen option is shown once under the options, and screen readers read it when it changes. A fee paid to the courier shows in the store currency, also when the shopper switched currency. Side by side cards are at least 150px wide. The chosen card has an accent border, a light tint and a check mark instead of a solid fill, and the office or address panel is light grey. Focus rings and button texts use a darker accent for contrast. The plain look keeps its one-line labels.
- Security Audit: the PDF library keeps its font cache, and the fonts a custom template installs, in uploads/nashenski-cache/fonts instead of the plugin folder. readme.txt lists the privacy and terms pages of every outside service (Google Maps for the Speedy map too). Requests are read only by the field names the plugin needs, each sanitized where it is read. The abandoned carts have a personal data export and erase (Tools > Export or Erase Personal Data; the erase also deletes their unused reminder coupons, and keeps used ones for the accounts), and the plugin suggests text for your privacy policy. The quick order form reads only its own fields. WooCommerce tested up to 11.3.
- Security Audit: the cache of courier offices, cities and streets moves from wp-content/cache/nashenski to the uploads folder (uploads/nashenski-cache, each site of a network has its own). The old folder is removed on update, and both are removed when the plugin is deleted.
- The import from another plugin no longer deactivates that plugin (a plugin must not change other plugins). Until you deactivate it, a notice on the Dashboard, the Plugins screen and the Nashenski settings asks you to, with a link to the Plugins screen (the network one for a network-activated plugin). The Help button is now "Import".
- Nashenski Commerce also pauses while Bulgarisation for WooCommerce 5.x is active, as it did for 4.x: both would number the same documents.
- The mreja.net Ordinance N-18 plugin is imported only while it is off (both would give out the same document numbers); while it is active, the Help page, the import notice and the import itself say to deactivate it first. Until its documents are imported, Nashenski Commerce makes no invoices or other documents and takes no numbers while a new number could clash with one of them (the plugin is active, or a counter has not passed its numbers); a store without its documents, or whose counters are already past them, is not paused and is offered the import. The import also works from its documents table alone. If it is turned on again after the import, it can reuse numbers Nashenski Commerce already gave out: documents and numbers pause, also after it is off again, until its import is run again from the Help page (noticed on admin pages, also when it was turned on and off from the command line). That run takes over its new numbers, continues the counters after its highest number (order documents and cancellations; invoices, credit and debit notes), and notes and lists each order whose number clashes, to correct. Shipping and everything else keep working. An error notice on the Dashboard, the Plugins screen, the orders list, the order screen and the Nashenski settings says so, with a link to Plugins while it is active (shop managers who cannot manage plugins are asked to get an administrator) and to the import while it is off; the setup, the PDF Files box and the document actions of an order give the reason; orders whose documents were skipped get a note; the orders list reports a bulk "Regenerate PDF's" that could not run; a dismissed import notice comes back when a new import is due.
- The notices shown when the plugin cannot start (Bulgarisation active, old PHP or WordPress, no WooCommerce) appear only on the Dashboard, the Plugins screen and the WooCommerce screens, to users who manage plugins.
- The notice after "Regenerate PDF's" on the orders list shows only on that screen, can be dismissed and reads "Documents of N orders were regenerated."
- Cache and temporary files are written with WordPress's direct file access, so hosts set to FTP updates no longer break the update step or the courier cache.
- Deleting the plugin removes the abandoned carts table and transients on every site of a network, before the cache folders.
- The demos, docs and development files of the bundled libraries (FPDF tutorial, doc and makefont, the html5 entities script, PHPUnit and PHPStan files) are no longer shipped.
- The original and the copy of a document are joined with FPDI directly. The PDF merger library (clegginabox/pdf-merger, which had no stable release) is no longer bundled.
- The "Mathematically impossible prices" page explains the problem itself instead of linking to an outside article.
- readme.txt: the description is in English only and shorter, and the changelog keeps the current version (all versions stay in this file).

### Fixes
- Pigeon Express: when a label with a fixed price is refused or fails, the order keeps its delivery price and totals as they were, and the label box shows a plain error.
- Documents and the NRA audit file: a cash on delivery courier order left the delivery out while the order total still had it, also with BOX NOW, whose cash on delivery collects the whole total. Now the total, the documents and the waybill agree: the delivery is left out only when the customer paid it to the courier.
- Documents and the NRA audit file: a courier delivery with no tax, on an order with no tax at all (for example goods at 0%), prints at 0% with its full price. Before, 20% was taken out of it (5.25 printed as 4.38 at 20%) and the lines added up to less than the order. Orders with other tax keep the old rule, and so do orders whose taxed goods a 100% coupon made free. Credit notes follow the order they refund.
- Documents and the NRA audit file: when the shop's tax rate does not apply to shipping, Nashenski adds 20% VAT to courier deliveries, but documents and the NRA audit file printed that delivery at 0%. Now they print it at 20%.
- Block checkout, Cards and Side by side looks: the price line of each shipping option ("Price after address", "3,59 € to the courier") was invisible. It now shows as in the classic checkout.

## 0.21.6 (2026-11-11)

### Changes
- Security Audit: the quick order button style, the abandoned carts "select all" script and the changelog page style now load through WordPress (no inline style or script tags). The quick order form, the order delivery box, the export builder and the courier cookie sanitize every value they read.
- Libraries updated: php-qrcode 6.0.1, vatin 3.1.0, Dompdf 3.1.6, Pimple 3.6.2. Development files of the libraries are no longer shipped.
- Documents: the page count in the footer is placed without a float, which Dompdf 3.1 needs to keep the document on one page. A custom document template (filter nashenski_invoice_pdf_default_template) needs the same change: `.page-count { position: absolute; right: 0px; top: 0px; }`.
- Documents print in Bulgarian even before a Bulgarian translation of the plugin is installed (the WordPress.org zip has none until WordPress.org ships the language pack).
- Each release has a third zip, nashenski-commerce-wporg-X.Y.Z.zip, for WordPress.org: the same plugin without the bundled Bulgarian translation, which WordPress.org delivers as a language pack. The WooCommerce withdrawal texts in Bulgarian moved from languages/ to app/Front_End/.

## 0.21.5 (2026-11-10)

### New
- Setup: a short first-run setup (notice, and Help > "Run the setup again") asks for the company details, VAT, invoices, couriers, delivery types, a free shipping total and the checkout look. Registered for VAT: WooCommerce taxes on, prices shown with VAT, a 20% rate for Bulgaria (shipping taxed); with some goods at 9%, the tax class "Reduced rate" gets a 9% rate. Not registered: taxes off, rates kept. It creates the zone "Bulgaria" when there is none and adds one method per courier and delivery type. Running it again never adds a rate or method twice. In Bulgarian and English.
- Checkout: shipping options can show side by side, as buttons in a row, with the fields of the chosen one under the row (classic, block and page-builder checkouts; two columns on phones).
- Checkout: "Free shipping hint" shows "Free shipping over" and the total under each option that is not free yet, and "Free shipping progress bar" shows how much more the customer needs to buy. Both are off until turned on.

### Changes
- Import from the mreja.net plugins: the free shipping totals come along. Econt, Speedy and Pigeon Express give each new shipping method its "Free shipping over" (per delivery type, or the one old sum; a price row where the customer pays nothing counts too, unless it is limited to another country, a weight, a shipping class or a top total; a row free from 0 stays free for every order). BOX NOW fills "Free shipping over" in Couriers > BOX NOW when it is empty.
- Econt Express 1.9 with shipping zones on: the Nashenski Econt methods go into the zones that had the Econt method, and that method is turned off. Before, they went into the zone of Bulgaria only.
- The import turns the courier on in Nashenski before it adds its shipping methods. Before, a courier that was off got no methods, while the old plugin's methods were still turned off.
- The import finds "MrejaNet Checkout", the new name of Change Speedy and Econt Shipping Methods v2 from 0.1.7, and switches it off.

## 0.21.4 (2026-11-09)

### Fixes
- Pigeon Express: "Review before payment" can now be chosen. "Review or test before payment" on the Pigeon Express shipping method (WooCommerce > Settings > Shipping, the zone, the method) and the label on the order screen offer review, or review and test (Pigeon takes one of the two, and neither for a locker). The label sends the one chosen. Before, only test was ever sent.

## 0.21.3 (2026-11-07)

### Changes
- The plugin link in the plugin header points to the manual, so it differs from the author link (WordPress.org requires that).

## 0.21.2 (2026-11-07)

### Fixes
- Issuing an invoice for an order with no items and a zero total no longer ends in a server error.

### Changes
- The plugin needs PHP 8.2 or newer.

## 0.21.1 (2026-11-07)

### Fixes
- Nine texts that had no Bulgarian translation are translated now.

## 0.21.0 (2026-11-06)

### Changes
- Developer hooks use underscores: `nashenski/econt/rate` is now `nashenski_econt_rate`. The old slash names still work but are deprecated.
- Four hook names with a hyphen also use underscores now (`nashenski_init_classes`, `nashenski_before_init_classes`, `nashenski_invoice_pdf_default_template`, `nashenski_admin_export_microinvest_order`). The old names keep working.
- Every admin action checks its security token in the code that reads the request, and every printed page piece is passed through WordPress escaping.
- The code follows the WordPress coding standard, so class files are named `class-*.php`. Add-ons that load Nashenski class files by path need the new names.

## 0.20.4 (2026-11-06)

### Fixes
- Bulgarian text in order PDFs no longer prints as question marks.
- BOX NOW gives no rate until the price type is saved, and the BOX NOW tab says so.

### Changes
- The 'Remove delivery from documents' description is clearer.

## 0.20.3 (2026-11-06)

### Fixes
- Checkout no longer fails when it makes an invoice automatically (HTTP 500).
- Card orders keep delivery on the invoice. Only cash-on-delivery invoices leave it out.
- Econt adds declared value only to cash-on-delivery labels.
- The command line hides secret values in 'setting get' and refuses the same bad amounts as the settings screen.

## 0.20.2 (2026-11-06)

### Changes
- Invoice numbering sits under "When to generate invoices?" in Invoices and documents. It stays visible when invoices are off, because "Make invoice" uses it.
- Settings defaults match what the code uses: Pigeon, Econt and BOX NOW start in demo mode, the PDF logo starts medium, and BOX NOW starts with weight bands. Saved values are kept.

## 0.20.1 (2026-11-06)

### Fixes
- The Bulgarian description in the update window was cut into broken pieces wherever a word had the letter "х". It now shows in full (Beta Updates 1.0.3).
- The update window shows the plugin icon and banner. Beta Updates 1.0.3 is offered to sites with 1.0.2, so they get the code that sends them; the window shows them after this update.

## 0.20.0 (2026-11-06)

### Shipping abroad
- New "Ship abroad" setting on the Econt and Speedy methods, off by default. Econt delivers to Romania and Greece. Speedy delivers to Romania, Greece, Cyprus, Hungary, the Czech Republic, Croatia, Poland, Slovakia and Slovenia, the countries on Speedy's published price list. Other countries are not offered.
- Prices abroad come only from the courier's live calculation. The public price list stays Bulgarian only. A foreign order with no courier data gets no price.
- New "Free shipping over, abroad" setting: free shipping over a total for each country, written like RO=150, GR=200. Countries not listed get no free shipping. Bulgaria keeps its own "Free shipping over" field.
- A customer with no delivery point or address sees "Please fill in your delivery address."
- Pigeon Express gives no rate for a parcel above its 30 kg band.
- Known limit: a "Free shipping over, abroad" value saved through the REST API is not checked for bad pairs. Saving on the settings screen is checked.

### Fixes
- Speedy: the fixed price now applies whenever the delivery point is in Bulgaria, like Econt, also when the address country of the order is another one.
- Pigeon Express: a store that saved the older price list with bands up to 40 kg no longer gets a rate above 30 kg.

## 0.19.9 (2026-11-05)

### Updates
- The update window shows the plugin icon and banner.
- The description and the help manual are updated for 0.19.x.

### Fixes
- BOX NOW: a band row saved with an empty or invalid price used to give a free rate. Now the row is refused on save with a notice, and a saved row with no price gives no BOX NOW rate.
- A weight band with no price for the parcel type now gives no rate, not a negative one.

## 0.19.8 (2026-11-05)

### Security
- BOX NOW: an order with more than 200 units is no longer packed into boxes automatically, so a large order cannot make a page load or label request run for minutes. Add the boxes by hand.
- BOX NOW: the sender addresses cache moved to the private uploads folder, next to the other private files, and is cleared with the other courier caches.

## 0.19.7 (2026-11-05)

### Documents
- Credit notes under the Article 113(9) setting show no VAT column, as invoices and pro formas do.
- Plugin Check fixes: escaped Pigeon Express error texts, safer document numbering queries, and the Pigeon label nonce is checked.

## 0.19.6 (2026-11-05)

### Orders
- Each order shows the courier and the delivery type.

## 0.19.5 (2026-11-04)

Security release. Please update.

### Security
- The import from other plugins and the "Import and switch off" link need the rights to manage plugins, not only to manage the shop. Users without them no longer see the link.
- BOX NOW, Speedy, Econt and Pigeon Express refuse a cart that is too large to price instead of running out of memory. The courier is hidden for that cart and no partial price is shown.
- Invoice, credit note and pro forma numbers are reserved safely, so two orders at the same moment cannot get the same number. This works for both the old and the high-performance order storage.
- Invoice numbers brought in by the import can no longer collide with new ones. An old number that clashes is skipped and counted in the import summary ("N document numbers skipped (conflict)").
- Courier PDF links (labels and waybills) are checked before they are shown.
- Econt service rules are enforced on the server, not only in the order screen.
- Pigeon Express: a payment amount sent by a guest is ignored, and a change made by shop staff is validated.

### Fixes
- A document that cannot be made no longer breaks a refund, a subscription renewal or the checkout. The order gets the note "Some documents were not generated" with the reason.
- A subscription renewal no longer reuses the document number of an earlier order.

## 0.19.4 (2026-10-29)

### Changed
- Checkout: the VAT number of a company is required only when "VAT number required on checkout?" is ticked (the Documents tab). Before, a store that never saved this setting asked for it although the box showed as off. If you want the VAT number required, tick the box and save.

### Fixes
- Checkout: when the EU VAT check (VIES) cannot be reached, the customer sees "please try again" instead of a site error. Without the PHP SOAP extension only the number format is checked.
- Checkout: a VAT number checked by format only, while VIES was off, is checked again with VIES once you turn VIES on.
- Order emails: emails that are not about an order keep the files other plugins attach to them. The pro forma is attached once, not twice, to the "on hold" email.
- Article 113(9) stores: the pro forma and the separate invoice copy no longer show a VAT column, like the invoice. The copy also has the Article 113(9) text.
- Invoice PDF: on documents longer than one page the product table header repeats on each page, a row is not split across pages, and the footer with the page number shows on every page (it showed only on the last page, with the page number twice).
- Econt: creating a label for an order whose product was deleted no longer fails. The invoice reference for cash on delivery uses the store's date, not UTC, and the order number. A declared value must be a positive number; a decimal comma is accepted.
- Speedy: a login without a client contract no longer saves an empty profile or shows as working.
- NepoStop: a reply without statistics no longer causes PHP warnings.
- Small guards against errors: invoices for a refund whose order is gone, and the first document number when no order has one yet.

## 0.19.3 (2026-10-29)

### Fixes
- Import from Bulgarisation for WooCommerce: its order documents and invoices (in the public `uploads/bulgarisation` or `uploads/woo-bg` folder) could not be opened from the order (page not found). They now move into the private documents folder after the import and open as before. Sites that imported earlier get the move once after the update.
- Documents left in the old public folder from before 0.11.1 are moved into the private folder again. A change in 0.19.0 had stopped this.
- Checkout fields import: when the field table cannot be saved, the standard field rules go back to what they were, and the notice says nothing was changed.
- Checkout fields: a condition that reads a field no longer in the table now drops the whole rule on save, as the import does. Before, only that condition was dropped, which showed or hid the field in more cases than the rule allowed.
- Checkout fields import: an extra field whose title is only HTML is kept, with its key as the label, instead of being left out without a count.

## 0.19.2 (2026-10-29)

### Fixes
- A product line discounted to zero (a 100% coupon) keeps its VAT rate (for example 20%) on the invoice and in the NRA export. Before, it showed 0%, and the NRA file's order total came out higher than the payment.
- NRA export: product names with "&" or quotes are written once, not as "&amp;amp;".

## 0.19.1 (2026-10-29)

### Fixes
- Invoices: each product line shows its price before discount, so the lines add up to the subtotal; the discount and the total stay in the totals block. Fees show their own amount.
- NRA export: a product line with a 100% discount is no longer left out of the file.
- Export builder: the "Documents" source picks documents by their own date (invoice date, credit note date), not the order date.
- Customer checks: at most 20 paid phone checks an hour from one visitor address, so the checkout cannot be used to test other people's numbers. Over the limit the check is skipped and the checkout goes on.
- Order documents and export files no longer show in the Media Library. Export files (NRA XML, Delta) are deleted 7 days after they are made.

## 0.19.0 (2026-10-28)

### Checkout
- Field conditions: every row of the Checkout fields table has a Condition dropdown ("Always shown", "Show when...", "Hide when...") next to Required and Width. Pick a rule and add conditions on the value of other fields; pick "Always shown" to remove it. When you choose a field in a condition, a list or checkbox field offers its choices.
- Conditions in one group must all be true (and); "Add alternative (or)" adds another group, and one true group is enough (or). Imported rules with alternatives are edited in full.
- The classic checkout follows every condition. The block checkout follows conditions on your own fields that read your own fields (not "greater" or "less").

### Fixes and hardening
- Invoice date uses the shop's time zone, not UTC. Two invoices made at the same moment can no longer get the same number.
- The NRA export keeps every shipping line of an order, and refunds fall in the right month.
- The accountant export shows the credit note number, and the Delta export cleans separators out of the customer text.
- Running the import from another plugin twice no longer overwrites your invoice numbers.
- Courier connections: a slow or wrong login no longer slows the checkout on every page (failed logins and empty answers are remembered for 5 minutes); BOX NOW keeps its login token; the courier town and street lists are no longer saved half-finished; a typed street or town search is cut to 64 characters; a failed NepoStop or Connectix check shows as failed.
- The quick order confirmation email leaves links out of the name, and shops behind a proxy can pass the real visitor address with the `nashenski/quick_order/client_ip` filter.

## 0.18.0 (2026-10-28)

### Checkout
- "Import fields from Checkout Field Editor" on the Checkout fields table copies the fields of WooCommerce Checkout Field Editor (free or Pro): show, required and hidden for the address fields and email, widths, order and extra fields. It replaces the table. Company invoice fields are left out, and the Pro conditions are not copied.

## 0.17.3 (2026-10-28)

### Orders
- The shipment status check for Econt shows an error instead of breaking the order screen when Econt returns an error.

### Couriers
- Econt courier calls report an error instead of an empty answer when Econt cannot be reached.

### Import
- Importing settings from Bulgarisation for WooCommerce 5.x works, as well as from 4.x.

### Translation
- Bulgarian translations show again: a stale translation cache file was removed.

### Settings
- A settings link with the wrong tab name now goes to the Nashenski Commerce tab without a PHP warning.

## 0.17.2 (2026-10-28)

### Orders
- The orders list no longer shows a PHP warning for an order on the removed CVC courier.

### Translation
- Bulgarian translations for the texts added in 0.17.0 and 0.17.1: the courier pages, the checkout sections and invoice numbering.

## 0.17.1 (2026-10-28)

### Upgrade
- Upgrading removes the stored settings of the removed CVC courier, its scheduled job and its cached offices.

### Checkout
- The colour and size fields on the Checkout screen fit a phone-width screen.

## 0.17.0 (2026-10-28)

### Couriers
- CVC is removed. Its settings, labels, shipping method and cron jobs are gone. Stored CVC settings stay in the database until you delete them.
- Each courier page is shorter. Less used options are under "More options", closed by default.
- The courier account and "Where you send from" sit side by side on wide screens.
- "Public prices" shows only when "Use public prices" is ticked.

### Checkout
- The Checkout settings are regrouped into six sections, in the order a shop owner reads them.
- The "Alternative shipping options layout" option is removed. It did not work in the block checkout.

### Invoices and the NRA audit file
- New "Invoice numbering" for company invoices. "Own invoicing program" lets you type an invoice number from your own program. Those orders are left out of the NRA audit file and the monthly audit email.

### Fixes
- An Econt order with no region no longer shows a PHP warning on the order screen.

## 0.16.9 (2026-10-21)

### EU withdrawal function
- The "Withdraw from contract here" link no longer shows inside page-builder editors and their canvas (Bricks, Oxygen, Breakdance, Elementor, Etch, Beaver Builder, Divi, WPBakery, Brizy, Thrive and the Customizer preview). It still shows on the live site. A shortcode you place yourself still shows in the builder, so you can see where it sits.

## 0.16.8 (2026-10-20)

### Command line
- New WP-CLI commands for every setting on the settings screens: `wp nashenski setting list`, `get`, `set` and `reset`. A value is checked the same way the screen checks it. A password can be read from standard input so it stays out of the shell history.
- `wp nashenski courier reload` downloads a courier's offices and cities again, and `wp nashenski courier check` checks its login. They do what the buttons on the courier tab do.
- `wp nashenski setting set` runs the plugin's own checks for custom fields directly, as the settings screen does on save.

## 0.16.7 (2026-10-20)

### Pigeon Express
- A receiver whose region is stored by name (for example "София (столица)") gets the right city on the label. Before, Pigeon Express refused the label for a missing city.
- A new pack on a label starts with its length, width and height fields. Before, a label without a pack was refused.
- The receiver's city and region come from the order's address. When the shipping address has no region, the billing address is used.

### Moving from another plugin
- Speedy shipping method and Pigeon Express (mreja.net) can be imported: the logins, the Speedy sender name and phone, the sender office and the shipping zone methods.

### Customer checks
- NepoStop and nekorekten.com: "Hide these payment methods" hides the ticked payment methods at checkout when the service flags the phone at its level of warning.

### Couriers
- The courier logos on the Couriers tab have the same height, and each keeps its own width.

## 0.16.6 (2026-10-20)

### Speedy
- The city and region on a waybill come from the order's address, not from the checkout. Before, a waybill could go to the city chosen at checkout after the address was changed.
- Speedy's city list matches the region of the order, also when the order keeps the region by name. Before, "Invalid site" came up for these orders and the street lists stayed empty.
- Street and quarter search works when typing in Bulgarian letters. Before, Speedy found nothing for them.

## 0.16.5 (2026-10-16)

### BOX NOW
- When BOX NOW refuses a label, the label box shows BOX NOW's code and the reason in plain words (for example P402: the destination locker is not valid), from BOX NOW's API manual. Before, the server stopped with an error.
- The label box sends parcel weight and box size as numbers, as BOX NOW requires (it refused "weight must be number").

### Security Audit
- Plugin Check shows no errors and no warnings.

## 0.16.4 (2026-10-16)

### Admin scripts
- No compiled code is left: the old `dist/` folder is gone, and every script and style in the plugin is readable. The admin styles moved to `assets/css/`.
- Speedy: the label box shows again on orders (it could stay empty).
- Making a label with no office or locker chosen shows the courier's answer instead of a server error (Speedy, CVC, Econt, Pigeon).

### Help
- Quick order: for Econt, the label button in the orders list also makes the label once the delivery is saved.

### Updates
- "Tested up to" is 7.1 again, as WordPress.org asks. The Beta Updates plugin (1.0.2) reads it as your own 7.1.x, like WordPress.org does, so the update details do not warn.

## 0.16.3 (2026-10-16)

### Admin scripts
- The CVC, BOX NOW, Pigeon, Speedy and Econt label boxes now run on readable scripts instead of the old compiled files.
- Econt: the order list label button builds a label from the order when there is no checkout draft, and shows the courier message when no label was made.
- Courier settings no longer lock or show fields twice after saving.

## 0.16.2 (2026-10-16)

### Help
- The Help screen covers every part of the plugin, old and new, with short how-to steps: couriers and prices, checkout, waybills and statuses, quick order, abandoned carts, invoices and documents, the NRA file and exports, the EU VAT check, the withdrawal function, customer checks, impossible prices, moving from another plugin and updates.

### Admin scripts
- The order list "Generate label" button, the BOX NOW and Pigeon notices and the impossible VAT price check now run on a new readable script instead of the old compiled one. The notices check a security token when dismissed. The price check texts are translated.
- Unused compiled files were removed (about 350 KB smaller).

### Updates
- "Tested up to" is WordPress 7.1.3, so the update details no longer warn on 7.1.x sites.
- Beta Updates 1.0.1: "View version details" shows the description, installation, FAQ and changelog of the release, with the required and tested versions.

## 0.16.1 (2026-10-16)

### Security
- The courier choice saved in a cookie is checked value by value.
- Only shop managers can hide the BOX NOW and Pigeon notices.
- The quick order limit counts the visitor's real address, not one a visitor can make up.
- Parcel numbers are checked before they go to BOX NOW or Speedy, and export errors are shown as plain text.
- The import from older plugins no longer turns stored data into PHP objects.

### Speed
- The courier cache jobs and the weekly price check are checked from the admin, not on every page of the store.
- When the BOX NOW or Pigeon office list cannot be fetched, the checkout waits 5 minutes before trying again instead of trying on every search.
- The withdrawal link style loads only where the link shows.
- Order, label and price notice scripts load only on the order and product screens.

### Removing the plugin
- Deactivating stops the plugin's scheduled jobs. Deleting it also removes the abandoned carts table and its temporary data. Settings, orders and documents stay.

## 0.16.0 (2026-10-16)

### Updates
- Stable versions now come from WordPress.org, through Dashboard > Updates like any other plugin. The plugin no longer checks GitHub itself.
- Beta versions are opt in: install "Nashenski Commerce Beta Updates" (`nashenski-beta-updates-<version>.zip` in each GitHub release). It offers every GitHub release, betas included, and updates itself. Deactivate it to go back to the stable versions. A private repository still needs `NASHENSKI_GITHUB_TOKEN` in wp-config.php.
- Sites on 0.15.x update to 0.16.0 from GitHub as before. After that, install the beta plugin to keep getting GitHub versions until the plugin is on WordPress.org.

## 0.15.4 (2026-10-16)

### Customer checks
- A report sent to nekorekten.com carries the first name, last name, phone and email of the order, as the service asks for. The box lists what goes with the report. An order with neither a phone nor an email cannot be reported.
- A report sent from an order shows in the box: change its text and press "Save report", or press "Delete report" (with a confirmation) to remove it from nekorekten.com. Each change leaves a note on the order.

## 0.15.3 (2026-10-16)

### Quick order
- Fixed: the Delivery box did not show on the order screen in 0.15.2.
- Fixed: the Econt label box stayed empty on a quick order, because only orders from the checkout had its starting data. It now starts from the order: receiver, office, weight, one parcel and the cash on delivery amount.
- Fixed: a quick order paid on delivery now gets the "Cash on delivery" payment method when the delivery is saved, so the label collects the amount and the shipping price comes onto the order.
- After a label is made, the order totals on the screen update without reloading the page (all couriers).
- The customer gets the WooCommerce "Order details" email with the delivery price and the new total once a label sets the price, and again only if the price changes. A note on the order says so.
- The Delivery box has its own "Save delivery" button, and the town and street lists open above the boxes below it.

### Customer checks
- "Send report" on the order screen: write what happened and send it to nekorekten.com with the phone number and the name of the order. A note on the order keeps the text. Before, the box could only refresh the data.

### Documents
- New setting "Delete order documents after (days)" under Documents > Invoices and documents: the order document PDFs (Bulgarian and English) of older orders are deleted once a day to save disk space. Invoices, credit notes and refund documents stay. The document number stays on the order and in exports, so the document can be made again. 0 keeps them all (default).
- "Delete all order documents now" under the same setting, with a confirmation.

## 0.15.2 (2026-10-16)

### Quick order
- A "Delivery" box on the order screen of a quick order without courier shipping. Choose the shipping option (for example Econt: To an office), then the town and the office, locker or address, with the same pickers as the checkout. Saving the order adds the courier shipping line with the choice, puts the town into the shipping address and leaves a note; the courier box for the label then appears. The shipping price comes when the label is made.
- The store owner gets the WooCommerce "New order" email for a quick order, the same as for any order (its recipients and on/off setting apply). It is not sent again when the quick order is confirmed.
- Quick orders count in the number next to WooCommerce > Orders in the menu, together with the orders that are processing.

## 0.15.1 (2026-10-16)

### Changed
- Quick order and Abandoned carts have their own sections in the Nashenski Commerce settings menu (WooCommerce > Settings > Nashenski Commerce). Each shows its on/off switch, and its settings appear as soon as it is on. Before, they were inside Checkout and only showed after turning them on in Overview.

### Fixed
- Abandoned carts: logging out no longer stops the reminders for a saved cart.
- Abandoned carts: orders from the block checkout count as ordered.
- Abandoned carts: "Send reminder" by hand works only for open carts, so a shopper who ordered gets no reminder or coupon.
- Quick order from the cart empties the cart, so it is not ordered twice or reminded as abandoned.
- Quick order on a product page keeps the quantity the shopper chose and refuses products out of stock.
- Quick order no longer writes a database error when abandoned carts were never turned on.

## 0.15.0 (2026-10-16)

### Quick order
- A "Quick order" button on the product page and/or the cart, for shoppers who do not want to go through checkout. It opens a short form as a dialog window, inline under the button, or a sliding panel from the right.
- Ready-made form templates (Minimal, Callback request, Standard, Full order) or a Custom one where you tick the fields one by one. Name, phone and email are always asked.
- Bulgarian phone numbers only, with a local (0888 123 456) or international (+359 88 123 4567) mask and a check on the page and again on the server.
- The submission becomes an order with the status "Quick order". No stock is reserved and no payment link is sent until you change the status. You get an email, and the shopper can get a confirmation (off by default).
- Spam protection with a nonce, a hidden honeypot field and a rate limit per IP address. The consent checkbox links to the privacy policy.

### Abandoned carts
- Off by default. Keeps the carts that were not ordered and records the email as soon as the shopper types it, even for a logged-out shopper at checkout.
- Reminders at the times you set (default 1, 24 and 72 hours after the last change), at most three, only between 08:00 and 22:00 site time, sent through WooCommerce.
- The reminder is a WooCommerce email, "Abandoned cart reminder", with an editable subject and body and placeholders, under WooCommerce > Settings > Emails.
- An optional single-use coupon for each cart, created when the first reminder goes out; the link in the email refills the cart and applies the coupon. Or a manual coupon code you create yourself in WooCommerce.
- A one-click unsubscribe link. A shopper who unsubscribes gets no more reminders.
- WooCommerce > Abandoned carts: totals, the newest carts, a status filter, paging, edit and send per cart, and bulk send and delete.
- Carts older than the retention period (default 90 days) are deleted daily.

## 0.14.2 (2026-10-15)

### Fixed
- CVC "to an address": the street and address search at checkout stopped with a server error while CVC was not connected yet (no token saved). It now answers like the other couriers, and the shipping price check no longer trips over it.
- Speedy offices and lockers at checkout no longer write PHP notices to the log while Speedy is not connected yet.

## 0.14.1 (2026-10-14)

### Fixed
- "View version details" on an update shows the whole changelog, every version, with headings and lists that wrap to the window. Before, it showed only the new version's notes as long lines you had to scroll sideways.
- The "Changelog" link on the Plugins screen shows the same headings and lists instead of raw text.
- Update details show the Nashenski Commerce banner, the developer PristaDigital with a link to pristadigital.com, and the WordPress and PHP versions the update needs. The plugin site link goes to pristadigital.com instead of the GitHub release, which a private repository does not show.
- On the Plugins screen the developer name and "Visit plugin site" link to pristadigital.com.

## 0.14.0 (2026-10-14)

### Settings screens
- Every group of settings now sits in its own box, and on wide screens the boxes flow in two columns, so long pages like Documents and Checkout need much less scrolling. Rows are tighter and fields fit their column. On narrower screens the boxes stack in one column.
- The courier switches on the Overview are one row, and so are the customer check services, instead of one tall row each with the same note repeated.
- Courier options no longer wait for a working login to appear. The sender details, label options, where you send from and the BOX NOW prices are always shown, greyed out until the courier accepts the login. Greyed-out values are kept when you save.
- The courier logos above the courier settings all sit in the same size box, so the row looks even.
- Wide tables (price lists, checkout fields) use the full width, and their columns no longer push the page sideways.

### Fixed
- The Pigeon Express "Extra services on labels" note with the link to the price page was never shown.

## 0.13.0 (2026-10-12)

### Checkout with the town or region hidden
- When the store hides the town or the region field, the courier fields ask for the town themselves: the customer starts typing and picks the town or village from a list with its region and postcode, so places with the same name (there are six called Nikolaevo) are told apart. Latin letters work too ("Varna", "Ruse"). Before, office and address delivery waited for a town the customer could not enter, and the order failed with "Choose a delivery option".
- When only the region is hidden and the customer types the town, the town is matched by itself when only one place has that name, so nothing is typed twice. This fixes Econt's "invalid settlement" error for the receiver.
- The chosen town, region and postcode are saved on the order in every checkout: classic, block and page builder checkouts. In the block checkout they also go into the customer's address.
- The town list is Econt's public list of towns, so this needs Econt switched on.

### Block checkout
- The office, locker or address fields now open right under the chosen delivery option, joined to it, instead of below the whole list.
- The field widths from the field layout now apply to the address in the block checkout too (for example phone on its own line and first and last name side by side). On phones WooCommerce still shows one field per line.
- "Complete the fields to calculate" no longer runs over the "Shipping" label in the order summary or over the courier name on narrow screens.

### Fixed
- PHP warnings "Trying to access array offset on false" from the weekly courier cache clean-up when a courier's cache folder did not exist yet.
## 0.12.1 (2026-10-12)

### Checkout
- A customer who typed the street number (or chose an office or locker) and pressed "Place order" straight away was told to choose a delivery option, although everything was filled in. The order now prices the choice that is on screen at that moment. This was most visible in the block checkout with the street address field hidden, and it is fixed for every courier and every checkout: classic, block and page builder checkouts.
- An address changed right before "Place order" could be saved with its old street number on the order and on the waybill. The order now always gets the latest choice.
- When the street address field is hidden, the chosen office or address always becomes the order address. Before, a street saved from an earlier order could stay on the new order. The customer types the address only once, in the courier fields.
- If the shipping price was calculated only when the order was placed, the customer now sees the new total and places the order again, so nobody orders at a price they have not seen. The block checkout already did this through WooCommerce.

### Courier price lists
- The Econt price list can be read again. Econt's server now ends the file in a way that the usual connection method reports as an error, so Nashenski Commerce reads it another way when that happens.

## 0.12.0 (2026-10-10)

### Updates from the dashboard
- New versions now show up in Dashboard > Updates and on the Plugins screen, and install with "Update now" like any other plugin. Automatic updates can be turned on too. "View version details" shows what changed.
- Every new version on the main branch of the GitHub repository is published as a release by itself.
- While the repository is private, each site needs a read-only GitHub token in wp-config.php. See Help > Updates.

### Fixed
- PHP warnings at checkout ("Trying to access array offset on null" in the Econt shipping method) when the shipping price had to be calculated again, for example after the payment method changed. The same was fixed for Speedy, BOX NOW, CVC and Pigeon Express. The courier checks now always run on the rates of the current checkout.

## 0.11.1 (2026-10-10)

Security release. Please update.

### Customer documents are private
- Invoices, order documents, credit notes, pro formas and the NRA and Delta export files are kept in a private folder and are no longer public files. Before, anyone could find and download them through the WordPress media list.
- Every document link now checks who opens it. Shop staff can open all documents. A customer with an account opens their own documents when logged in. A guest gets a link on the order page that works for 24 hours.
- Documents made before this version are moved to the private folder in the background after the update. Their old direct addresses stop working; the links on the order screens keep working.
- While an invoice with its copy was being made, the two halves were briefly public files with fixed names. They are now made in the server's temporary folder and deleted right after.

### Checkout
- Cash on delivery is checked when the order is placed, not only when the payment methods are shown. A customer flagged by Customer checks can no longer place a cash on delivery order by sending the order directly. In the block checkout, cash on delivery is now also hidden for them.
- The order is refused when the payment method does not match the one the shipping price was calculated with. Before, a changed browser cookie could leave out the cash on delivery amount from the Econt, Speedy, CVC and Pigeon waybill and lower the shipping price. The customer sees the updated total and places the order again.

### Exports
- CSV exports escape every text cell that a spreadsheet would run as a formula, also when it starts with + or - followed by a number (for example a company name like "+1+1"). Amounts and numbers are not changed.

### Fixed
- A PHP warning when making a PDF before the VAT group is set.

## 0.11.0 (2026-10-09)

### Nothing from the old plugins is lost
- The import now keeps everything an earlier plugin saved on each order: all its order fields and its own records for that order. For Econt Express (mreja.net) that is the full waybill record with the tracking history and the checkout choices; for the N-18 plugin (mreja.net) every document with its products and the links to its PDF files; for BOX NOW, Drusoft, Econt Delivery and Speedy Shipping their waybill and locker details.
- A new box on the order, "From earlier plugins", shows all of it, with the PDF and waybill links.
- Customers still see the documents the N-18 plugin made for them (order document, invoice, credit note, in Bulgarian and English) on their order page.
- Bulgarisation for WooCommerce needs nothing extra: its settings, order data, documents and product data come over one to one.

### Import notice
- The notice about other plugins is now one line with "Review and import" (the Help page) and "Dismiss". After Dismiss it comes back only when another plugin is found. It shows on the Dashboard, the Plugins screen and the plugin settings.
- Bulgarisation for WooCommerce is listed in the same notice instead of its own block.

### Name
- In Bulgarian the plugin name is written in Cyrillic everywhere (Nashenski Komers): the settings tab, the plugin list, notices and texts.

## 0.10.0 (2026-10-09)

### Moving from another plugin
- New import from the other Bulgarian shipping and N-18 plugins: the mreja.net plugins (Econt Express, BOX NOW Delivery, Ordinance N-18 light regime, Change Speedy and Econt Shipping Methods), Drusoft Shipping for Econt and for Speedy, Econt Delivery (also OneCheckout) and Speedy Shipping, and WooCommerce Speedy Offices.
- What comes along: courier logins (only when Nashenski Commerce has none yet), sender name and phone, the waybill numbers of your old orders (so tracking, status checks and courier requests work for them), the shipping zone methods (one Nashenski method per delivery type is added and the old method is turned off) and, from the N-18 plugin, your company details and the numbers of order documents and invoices, with the numbering continuing after the highest.
- After the import the old plugin is switched off. Its own data stays in the database.
- The import from Bulgarisation for WooCommerce now switches Bulgarisation (and its Pro add-on) off too.
- Plugins that are found are listed on the Help page with an "Import and switch off" button, and in a notice on the Dashboard and Plugins screens.

### Help everywhere
- Every setting has a short description under it and a tooltip with more detail, also the shipping method settings in your shipping zones.
- The Help page starts with the recommended settings, then the import from other plugins, getting started and "How to use it", one part of the plugin per section.

### Fixed
- Automatic order statuses: only Speedy's "delivered back to the sender" counts as returned. Destroyed, lost, cancelled or closed parcels no longer count as returned.
- Econt waybills without a PDF address (for example imported ones) link to Econt's tracking page.
- A PHP warning on the CVC settings page without a CVC login.

## 0.9.0 (2026-10-09)

Ideas taken from other Bulgarian courier plugins and the couriers' own guides, built for all five couriers at once.

### Waybills and order statuses (Overview settings)
- Order number on the waybill: Econt and Speedy get it in their reference field, BOX NOW on the label, Pigeon Express in the note for the courier and CVC in front of the contents.
- Order statuses that follow the shipment: choose a status for "delivered" (for example Completed) and one for "goes back to you" (refused or returned). Open orders with an Econt, Speedy, BOX NOW or CVC waybill are checked every hour and each change is noted on the order. Pigeon Express does not publish its statuses yet. Both are "Do not change" until you choose.
- New actions on each order (Order actions) and for many orders at once (orders list): "Create waybill" makes the same waybill as "Generate label after checkout", "Request a courier" books a pickup with Econt or Speedy for all the chosen waybills in one request, "Check the shipment now" reads the status straight away.
- Econt courier requests skip weekends and public holidays: when Econt says the day is a holiday, the next working day is asked.
- Customers see "Track your parcel" with the waybill number linked to the courier's tracking page on their order page (Econt, Speedy, BOX NOW, Pigeon Express).

### Documents
- New option: email the NRA audit file (Ordinance N-18) of the month before to the accountant on the 1st of every month.

### Fixed
- Making an Econt waybill automatically crashed for an order without the customer's checkout choices (for example an order made in the admin).

## 0.8.2 (2026-10-09)

### Order screen no longer breaks for couriers without a login
- Opening an order sent with Speedy crashed the order screen when Speedy had no login ("There has been a critical error"). Fixed. The same kind of crash is fixed for BOX NOW and CVC orders, and warnings are gone from the Econt box.
- When a town is not found, the Speedy label no longer takes the first town of the region by mistake, and CVC no longer takes the first country of its list.

### Pigeon Express offices and lockers without a login
- Pigeon Express offers no test login, so until you have a real one, customers now choose a Pigeon office or locker from the list Pigeon Express publishes on its website. The price comes from Pigeon's public price list, as before. Labels still need your Pigeon login.
- CVC does not publish its offices anywhere, so "CVC to an office" stays hidden until you enter your CVC login. "CVC to an address" works without it.

## 0.8.1 (2026-10-09)

### BOX NOW lockers at checkout
- Customers always get the list of BOX NOW lockers. It now comes from the public locker list that BOX NOW publishes, so it no longer depends on your BOX NOW login working. Your login is still needed to make labels.
- In demo mode BOX NOW has only two test lockers, both in Sofia. That is BOX NOW's test environment, not a fault in your settings.
- The locker search also looks at the town of each locker, so typing the town finds every locker there.
- When the cart needs a certain locker size, the size filter still asks BOX NOW with your login.

### Your own checkout fields in page builder checkouts
- Builder checkouts made of single field elements now show your own fields after the billing fields, as they already did for the company invoice fields. If you place a field yourself in the builder, it stays where you put it.

## 0.8.0 (2026-10-09)

### Checkout fields: order, width and your own fields
- Checkout > Checkout fields is now one table: move each field up or down, choose Default, Required, Optional or Hidden, and Full width or Half width. Two half-width fields next to each other share a line, so you can have one or two columns.
- Email and phone can be required and placed at the top, before the name and address.
- Add your own fields: text, text area, list, checkbox, email, phone, number or date. They show in the billing section of the classic checkout and page builder checkouts, under the email in the block checkout, on the order screen and in the order emails.
- The block checkout follows the order of the address fields and the phone; the email always comes first there.
- Your earlier show, require and hide choices are kept.

### Invoices: make one by hand with your own number
- The PDF Files box on the order screen has "Make invoice" with an invoice number box, filled in with the next number. Change it if you need to and press the button. The invoice uses your logo, colours and other PDF settings, like the automatic ones.
- A number that another order already uses is refused. The next automatic number continues after the one you typed.
- Automatic invoices work as before.

### Courier price notice
- "New published prices were found" now has a Dismiss link, and it goes away for a courier once you save that courier's prices. It only comes back when the courier publishes a newer price list.

## 0.7.2 (2026-10-09)

### EU withdrawal function: see the requests
- WooCommerce only marks the order and adds a short note when a customer withdraws; the details are only in the emails. Nashenski Commerce now keeps on the order what the customer submitted: the date and time (the same second as in the customer's acknowledgement), name, email, order number, full order or specific items, and the details.
- Orders list: a "Withdrawal" column after the status with a pill, the date and time, the choice and the start of the details.
- Order screen: a pill under the customer (like the reports pill) and a "Withdrawal from contract" box with everything the customer submitted.
- Withdrawals sent before this version show the date and the choice from WooCommerce's order note.
- Withdrawals stay visible on their orders if the withdrawal function is turned off later.

## 0.7.1 (2026-10-09)

### EU withdrawal function
- The My Account page shows "Ordered without an account?" and the "Withdraw from contract here" button under the login form for visitors who are not signed in. It works with WooCommerce's login form and with page builder login form elements that use WooCommerce's login form hooks.

## 0.7.0 (2026-10-09)

### EU withdrawal function
Directive 2011/83/EU, Article 11a (added by Directive (EU) 2023/2673, applied from 19 June 2026) asks every shop with an online checkout for a "withdraw from contract here" function. Nashenski Commerce builds on WooCommerce's own withdrawal form (WooCommerce 11.1 or newer), which already has the online statement (name, order number, email), the "confirm withdrawal" step, the acknowledgement email with the date and time, an email to the shop and an order note.

- Turn it on in Checkout > EU withdrawal function (it is WooCommerce's own "Order withdrawal" switch).
- "Withdraw from contract here" link at the bottom of every page, whatever the theme or builder, or placed by you: shortcode [nashenski_withdrawal_link] (button="yes" for a button) or the form address in a menu.
- On each order during the withdrawal period: a button in My Account > Orders, a link on the order page and on the order received page, and a link in the customer order emails. The withdrawal period is set in days after the order is completed (14 or more). The form itself is always open.
- The order number is filled in from the link; signed-in customers also get their name and email filled in.
- The form takes the site's look: the same colours, corners and spacing as the checkout (design tokens of TokenForge or another token-based CSS framework, or the theme). Steps as tabs, choices as cards, the review as a clear list.
- Bulgarian for all of WooCommerce's withdrawal texts while WooCommerce's own language pack has none, with the exact wording of the Bulgarian text of the directive for the link and the confirm button.

## 0.6.1 (2026-10-09)

### Fixed
- Reports box on the order screen: Connectix showed "Error:" with nothing after it, and NepoStop said "No data for this phone number", when they were turned on without a token or API key. Such a service is no longer asked (at checkout either); the box names it as "Not checked" with a link to Customer checks.
- When Connectix gives no answer, the box now says so instead of an empty error.

## 0.6.0 (2026-10-09)

### Order document for every order
- The order document ("Order", the sale document with the QR code) is now made for every order, also when invoices or documents are turned off in the settings or Ordinance N-18 is off. The N-18 setting now only turns on the NRA audit file in Exports.
- The Documents column in the orders list and the PDF box on the order screen are always shown.
- The refund document of a refunded order is made the same way.

### Bulgarian and English
- Every document (order document, invoice, invoice copy, credit note, refund document, pro forma) is made twice: in Bulgarian and in English, whatever the language of the site or of the user who placed or opened the order.
- The Bulgarian file stays the main one: it is attached to the emails and used by the exports. The English file has an "EN" link next to it in the orders list and on the order screen, and an "English" button on the customer's order page.

### PDF look
- The supplier and customer boxes are much smaller: one line per detail, address and town on one line, no empty lines.
- Empty header lines (for example "Place of transaction" without a town) are left out.
- New options in Documents > PDF appearance: spacing (compact, normal, spacious), date format (02.10.2026, 2026-10-02 or 2 October 2026), phone and email in the boxes, and the "Received" box.
- Dates use the chosen format instead of "Oct 02, 2026".

### Fixed
- The refund document showed a "Compiled by" column value even when no compiler was set, so its last row did not line up with the headings.
- The credit notice saved its date in the site language, which could not be read back in Bulgarian. It is now saved as 2026-10-09.

## 0.5.3 (2026-10-09)

### Fixed
- The NRA audit file (Annex 38) was built without the company EIK when Documents had none, and the check then reported a schema error. Now the button asks for the EIK (9 or 13 digits), with a link to Documents, before building the file.
- The first document of a store with an empty "Next NRA Document Number" got number 0000000000. Numbering now starts at 1.

## 0.5.2 (2026-10-07)

### Leaner code, same features
- About 1,900 fewer lines of code (33,166 to 31,247). Everything works as before; Plugin Check still reports no errors and no warnings.
- Code that was copied for every courier is now written once and shared: the label box on the order screen, its scripts, the checkout label saving, the courier login helpers, the cache clean-up and the shipping method setup.
- Invoices and credit notes build the "original and copy in one PDF" file in one shared place.
- The courier list and courier names are kept in one place.
- One security check for every request helper (label tools, checkout lists, place order).
- Removed code nothing used: an old CSV reader (replaced by PHP's own), the old settings app leftovers, an old help form, an image upload helper, unused helpers and hooks, and a check for the paid version that no longer exists.
- The office search box uses React's own unique IDs.

### Fixed
- The custom export showed no waybill number for Pigeon Express orders. It now uses the same number as the orders list.
- CVC orders did not keep the office or address chosen at checkout (a wrong argument when saving it).

### Changed
- The Changelog window shows this file as plain text.
- The NRA export reads the payment settings directly from the saved settings (same result in the file).

## 0.5.1 (2026-10-02)

### WordPress.org Plugin Check
- The plugin now passes Plugin Check with no errors and no warnings (it reported 129 errors and 649 warnings for 0.5.0).

### Security
- Every office, locker and street list at checkout now checks a security code (nonce) sent by the checkout page.
- All label tools on the order screen read their data through one function that checks the label security code first, then cleans every value.
- Label print links (Speedy, Pigeon Express, BOX NOW) now carry a security code, on the order screen and in the orders list.
- "Refresh data" in the Reports box now carries a security code before it asks the services again.
- The checkout company and VAT checks read the order form only after checking WooCommerce's own security code again.
- Removed an old "Clear cache" link that deleted the courier cache without a security code (the "Reload offices and cities" button replaced it in 0.3.0).

### Fixed
- A company customer with a valid VAT number could not place an order when the VIES check was on: an empty error was added at checkout. Now an error only shows for an invalid number or when the check itself fails.
- Text in documents, the help page and the orders list is escaped before it is printed.
- Translator notes for every text with placeholders, and numbered placeholders where a text has more than one.

### Under the hood
- Removed code no longer used since 0.2.0 and 0.5.0: the old settings pages and their save handler, the old checkout picker scripts and their styles, and the per-courier picker holders.
- Bundled translations are loaded with load_textdomain(); a language pack from WordPress.org, when there is one, still wins.
- File downloads (custom export, invoice archive) go through one helper that reads the temporary file with the WordPress file system class and deletes it.
- Asset versions on every script and style, so browsers load new files after an update.

## 0.5.0 (2026-10-02)

### Checkout: one picker for every checkout
- A new office, locker and address picker replaces the old one, the same in the classic checkout, the block checkout and page builder checkouts (also step-by-step ones). Search by town, name or address, use the arrow keys, and see the chosen office with its address and a "Change" button.
- "Choose on the map" opens the courier's own office map for Econt and Speedy.
- Speedy parcel lockers and offices can be chosen on Speedy's map without a Speedy login, and are priced from the public price list. Before, picking a Speedy parcel locker without a login did nothing.
- Speedy, Pigeon Express and CVC delivery to an address works without a login too: the customer types the street and number, and the price comes from the public price list.
- Office and locker options of a courier that has no login and no public office list (BOX NOW, Pigeon Express, CVC) are hidden, so customers never get an empty list.
- A choice is remembered in the browser, and typing in the address fields no longer jumps or loses focus.
- When the store shows the street field, the chosen office or address is written into it. Orders without a street get the chosen office or address in their address.

### Checkout: prices and looks
- Options that still need an office, locker or address say "Complete the fields to calculate" instead of "Free", in the options and in the order summary.
- Each option shows its delivery type under the name: "To an office", "To a parcel locker" or "To your address".
- New settings in Checkout > Shipping options look: cards or the plain look of the theme, accent colour, backgrounds, borders, corners, spacing and logo height. Empty settings follow the design tokens of TokenForge or another token-based CSS framework when one is active, and your theme otherwise.

### Company invoices
- Checkout > Company invoice turns the company fields on or off: "I want an invoice for a company", then company name, EIK, VAT number, MOL, town and address.
- They now work in the block checkout too, and in builder checkouts made of single field elements they appear after the billing fields by themselves, in the same style.

### Exports
- Custom export builder: choose orders, products sold or documents; filter by dates, status, payment method, courier and document type; pick about 70 columns (or any order meta field), order and rename them; choose CSV (separator and encoding), Excel, JSON or XML, the date format, the decimal mark and the file name. Preview the first rows, download, and save the export to run it again.
- Three ready-made starting points: sales for the accountant, products sold and shipments.
- The ready-made files (NRA audit file, invoice archive, Microinvest Delta) are now shown as cards above the builder.

### Documents
- "Total in words" works in euro, written in Bulgarian with euro and euro cents. Older orders in leva stay in leva.

### Orders list
- The Reports column shows a small status label in the WooCommerce style ("No reports" or "2 reports") instead of the large icons.

### Everything else
- Bulgarian translation of the whole plugin.
- The plugin is called Nashenski Commerce everywhere, also in shipping method names and messages.
- Speedy is not called without a login any more, so no error pages end up in its cached city list.

## 0.4.0 (2026-10-01)

### Block checkout
- Office, locker and address pickers under the shipping options of the WooCommerce block checkout, for Econt, Speedy, BOX NOW, Pigeon Express and CVC. The price updates after each choice, and the order is checked and saved the same way as in the classic checkout.

### Public prices
- Each courier has a built-in price list from its published prices (Econt from 01.10.2026, Speedy from 01.10.2026, Pigeon Express for October 2026, CVC from 01.09.2025), with office, locker and address prices by weight, the price above the heaviest row, VAT, surcharges and the cash on delivery fee.
- When a courier is not connected or does not answer, orders are priced with this list, so customers can always order.
- Edit the lists in Couriers, or press "Check the courier website": Nashenski Commerce reads the courier price list, shows what changed and fills in the new prices only when you choose to. Once a week it checks by itself and shows a notice when there are new prices.

### Fixed
- The courier checks before an order is placed ("Please choose an office", missing street number, courier errors) did not run since 0.1.0, because the shipping method names changed. They work again, in the classic and the block checkout.
- Warnings when an Econt order was placed without a working Econt login.

## 0.3.0 (2026-10-01)

### Settings: fewer sections, clearer wording
- Seven sections instead of eleven: Overview, Couriers, Checkout, Documents, Customer checks, Exports and Help.
- Couriers has one switcher with the courier logos, a connection status and a "Reload offices and cities" button (it used to say "Clear cache").
- New wording and short explanations for every group of settings.
- Old links to the previous sections still open the right place.

### Help page
- Step-by-step getting started, how shipping, offices, labels, documents and customer checks work, and how to move from Bulgarisation for WooCommerce.
- Recommended settings: a table with the current and the recommended value of each setting and why. Tick the rows you want and apply them; nothing else changes.

### Checkout
- Office and locker pickers are now found by their shipping rate, not by the page layout, so they work in the classic checkout and in page builder checkouts (Bricks, Elementor and others).
- Block checkout: courier logos, the country setting and the field editor work. Office and locker pickers in the block checkout came in 0.4.0.
- Courier logos next to each shipping option, in every checkout.
- Customer countries: Bulgaria only (the country field is hidden and every order is for Bulgaria), Bulgaria, Greece and Romania, or the WooCommerce settings.
- Checkout field editor: make address fields required, optional or hidden. Hidden fields also stay hidden in page builders that place fields one by one.
- Transliterate addresses: Bulgarian addresses typed in Latin letters become Cyrillic, and addresses abroad become Latin (Bulgarian Transliteration Act). Orders also get a "Transliterate addresses" action.
- Econt cities, offices and lockers load without an Econt login (they are public), so the office picker works before you connect.

### Customer checks
- nekorekten.com: reports about the customer phone number on the order, in the orders list, and to hide cash on delivery. Answers are remembered for 10 minutes (the service allows 10 checks a minute).

### Documents
- Logo and website details (name, address, email, phone) at the top of every PDF. The N-18 QR code moved under the document title.
- PDF appearance: logo size, title, accent, text and table colours, font, text size and paper size.
- With TokenForge active, the colours come from its palette and keep following it.

### Security
- The PDF generator no longer runs PHP code or loads remote files.

## 0.2.0 (2026-10-01)

### Settings now live inside WooCommerce
- The settings moved to **WooCommerce > Settings > Nashenski Commerce**. They look and save like every other WooCommerce settings tab: the same fields, help tips, section links and Save button.
- Sections: General, Documents, Export, Shipping, one section per courier you turn on (Econt, Speedy, BOX NOW, Pigeon Express, CVC), Connectix and NepoStop when turned on, and Help.
- All saved settings stay as they are. Old links to the previous Nashenski Commerce page open the new tab.
- Courier sections show login problems at the top and have a "Clear cache" button.
- BOX NOW price tables are now simple rows you can add and remove.
- The Export section creates the NRA XML file, the invoice archive and the Microinvest Delta file for a chosen month.
- The logo is now a small mark above the section links.

### Removed
- The "Enable BGN/EUR dual price" option and everything it switched on (dual prices in the shop, cart, emails and invoices). Bulgaria uses the euro and the dual price period has ended.

### Fixed
- Saving settings and running exports now check that the user may manage WooCommerce.

### Other
- A "Changelog" link next to the plugin on the Plugins screen opens this list.

## 0.1.0 (2026-10-01)

First build of Nashenski Commerce, based on Bulgarisation for WooCommerce 4.0.13 (GPLv3).

- Everything runs on your site. Shipping prices and labels go straight to Econt, Speedy and BOX NOW, and the NRA N-18 XML file is built on your site with no limit on the number of orders. Nothing goes through a third-party server.
- Econt now uses a secure (https) connection.
- Import of settings, shipping zones and order data from Bulgarisation for WooCommerce, with one button.
- Nashenski Commerce stays paused while Bulgarisation for WooCommerce is active, so the two never run together.
- Office, locker and address pickers now appear on the multi-step checkout of the builder.
- Customers see the courier name ("Econt", "Speedy") as the shipping method title.
- Fixed a crash when the BOX NOW locker list was empty.
- Removed: usage statistics sent to the original author, the paid add-on tab, the contact form, the donation box and partner advertisements.
