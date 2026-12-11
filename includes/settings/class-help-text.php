<?php
/**
 * Setting help.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Descriptions and tooltips of every setting, in one place. Each entry is
 * array( description under the field, tooltip ); a description is only used when the field has
 * none of its own. Keys are setting IDs, or patterns starting with "/".
 */
class Help_Text {
	/**
	 * Constructor.
	 */
	public function __construct() {
		foreach ( array( 'econt', 'speedy', 'boxnow', 'pigeon' ) as $courier ) {
			add_filter( 'woocommerce_shipping_instance_form_fields_nashenski_' . $courier, array( __CLASS__, 'apply_to_method' ) );
		}
	}

	/**
	 * Texts.
	 *
	 * @return array Result.
	 */
	private static function texts() {
		$login_tip = __( 'Test mode uses the courier\'s test system and nothing is really shipped. Switch to Live mode with your real login before you start sending.', 'nashenski-commerce' );

		return array(
			// Overview.
			'nashenski_modules[documents]'                 => array( '', __( 'Turns on invoices, credit notes, the PDF look and the NRA audit file. The order document is made for every order either way.', 'nashenski-commerce' ) ),
			'nashenski_modules[coupons]'                   => array( '', __( 'While Smart Coupons is active, this waits until it is deactivated. Its store credit can be imported then.', 'nashenski-commerce' ) ),
			'nashenski_coupons[label]'                     => array( __( 'What the shop calls it, for example "Voucher". Leave empty for "Store credit".', 'nashenski-commerce' ), __( 'Shown in the coupon screen, the order notes and My Account.', 'nashenski-commerce' ) ),
			'nashenski_coupons[credit_cap]'                => array( __( 'The most a store credit may pay of the goods with VAT, from 1 to 100. 100 means no limit.', 'nashenski-commerce' ), __( 'The customer pays the rest, and what the credit does not use stays on it. Delivery is never paid with store credit. Vouchers are not limited: a bought voucher is a payment.', 'nashenski-commerce' ) ),
			'nashenski_coupons[delete_used]'               => array( '', __( 'Off keeps used-up credit in the list with a balance of 0, which nobody can apply.', 'nashenski-commerce' ) ),
			'nashenski_coupons[fixed_over]'                => array( __( 'What happens when a fixed coupon is worth more than the goods. Each coupon can choose its own: in the Restrictions panel on WooCommerce, on the Coupon restrictions page on FluentCart.', 'nashenski-commerce' ), __( 'Only a promo coupon of the type Fixed cart discount (WooCommerce) or Fixed (FluentCart). Allow it keeps what happens today. The credit option gives the unused part as a new store credit, locked to the billing email, when the order is paid, and takes it back if the order is cancelled or refunded. The last option refuses the coupon until the goods, with VAT and after other discounts, reach its amount. Store credit and vouchers always keep what is left on the same code.', 'nashenski-commerce' ) ),
			'nashenski_coupons[voucher_months]'            => array( __( 'How long a voucher works after it is bought. 0 means it never ends.', 'nashenski-commerce' ), __( 'The end date is printed on the PDF and set on the coupon. A new number changes only the vouchers bought afterwards.', 'nashenski-commerce' ) ),
			'nashenski_modules[language]'                  => array( '', __( 'Auto uses the language of the site, or of your user profile in wp-admin. The PDF documents are still made in Bulgarian and in English.', 'nashenski-commerce' ) ),
			'nashenski_shipping[reference]'                => array( '', __( 'The courier prints it on the waybill, so whoever packs or delivers the parcel knows which order it is.', 'nashenski-commerce' ) ),
			'nashenski_shipping[status_delivered]'         => array( __( 'The status an order gets when the courier reports the parcel delivered.', 'nashenski-commerce' ), __( 'Usually Completed. "Do not change" only adds a note to the order.', 'nashenski-commerce' ) ),
			'nashenski_shipping[status_returned]'          => array( '', __( 'For example Cancelled or On hold. The note on the order says what the courier reported.', 'nashenski-commerce' ) ),
			'nashenski_shipping[fluent_cod_paid]'          => array( __( 'Otherwise only the FluentCart shipping status changes to Delivered.', 'nashenski-commerce' ), __( 'Done once, through FluentCart, so its emails for a paid order go out. Never for a returned parcel or an order paid online.', 'nashenski-commerce' ) ),

			// Courier logins and price lists.
			'/^nashenski_courier_(econt|boxnow|pigeon)\[mode\]$/' => array( '', $login_tip ),
			'nashenski_courier_econt[account_user]'        => array( __( 'The username of your Econt account.', 'nashenski-commerce' ), __( 'For a test, choose Test mode and use the test login shown under Connection mode.', 'nashenski-commerce' ) ),
			'nashenski_courier_econt[account_password]'    => array( __( 'The password of your Econt account.', 'nashenski-commerce' ), __( 'Stored on your site and sent only to Econt.', 'nashenski-commerce' ) ),
			'nashenski_courier_speedy[account_user]'       => array( __( 'The Speedy username for online shops. It is not your MySpeedy login.', 'nashenski-commerce' ), __( 'Speedy gives it with your contract. Without a contract, write to telesales@speedy.bg.', 'nashenski-commerce' ) ),
			'nashenski_courier_speedy[account_password]'   => array( __( 'The password that goes with the Speedy username.', 'nashenski-commerce' ), __( 'Stored on your site and sent only to Speedy.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_boxnow\[account_(id|secret)\]$/' => array( __( 'From the email BOX NOW sends with your contract.', 'nashenski-commerce' ), __( 'Test and live mode have different keys. Choose the connection mode that matches them.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_pigeon\[account_(key|secret)\]$/' => array( __( 'Given by Pigeon Express for your account.', 'nashenski-commerce' ), __( 'Without them customers still choose Pigeon offices and lockers from Pigeon\'s public list, but waybills need them.', 'nashenski-commerce' ) ),
			'/^nashenski_price_list_(econt|speedy|pigeon)$/' => array( __( 'The courier\'s published prices by weight for each delivery type.', 'nashenski-commerce' ), __( 'Edit them, or press "Check the courier website" to compare with the latest published prices.', 'nashenski-commerce' ) ),

			// Courier settings that appear once the login works.
			'/^nashenski_courier_(econt|speedy)\[sender_profile\]$/' => array( '', __( 'An account can have several sender profiles. Waybills are made with the one you choose.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_(econt|speedy|boxnow)\[sender_name\]$/' => array( __( 'Sender contact on the waybill.', 'nashenski-commerce' ), __( 'The courier contacts this person about pickups and problems with a parcel.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_(econt|speedy|boxnow)\[sender_phone\]$/' => array( __( 'Sender phone on the waybill.', 'nashenski-commerce' ), __( 'The courier calls this number about pickups and problems with a parcel.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[sender_email]'       => array( __( 'Sender email on the waybill.', 'nashenski-commerce' ), __( 'The courier writes to this address about your parcels.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_[a-z]+\[variations_in_contents\]$/' => array( '', __( 'Use it only when the waybill contents miss sizes or colours of the products.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_[a-z]+\[auto_waybill\]$/' => array( '', __( 'The waybill is made as soon as the order is placed and its number goes into the order emails. Leave it off if you check orders before shipping.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_[a-z]+\[insure\]$/'       => array( '', __( 'Insures the parcel for the order value. The courier charges a little extra for it.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_[a-z]+\[locker_size\]$/'  => array( '', __( 'Uses the product dimensions to fit the order into the courier\'s box sizes. Products without dimensions count as the default size.', 'nashenski-commerce' ) ),
			'nashenski_courier_econt[cod_agreement]'       => array( '', __( 'Your cash on delivery agreement with Econt: how and when Econt pays the collected money to you.', 'nashenski-commerce' ) ),
			'nashenski_courier_econt[sender_pay_method]'   => array( '', __( 'How you pay Econt for the shipments you send. Credit needs a credit agreement with Econt; without one Econt refuses the label, and the plugin sends it again in cash.', 'nashenski-commerce' ) ),
			'nashenski_courier_econt[paper_document]'      => array( '', __( 'Econt shows the customer either your invoice number or a packing list of the products.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_[a-z]+\[sender_kind\]$/'  => array( '', __( 'Address: the courier comes to you. Office: you take the parcels to a courier office, which is often cheaper. Save to see the next fields.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_[a-z]+\[sender_(address|office|town|office_town)\]$/' => array( '', __( 'Where your parcels start. Prices are calculated from here.', 'nashenski-commerce' ) ),
			'nashenski_courier_speedy[cod_postal_transfer]' => array( '', __( 'Speedy pays the collected money back by postal money transfer. Needs that agreement with Speedy and cannot be combined with ordinary cash on delivery.', 'nashenski-commerce' ) ),
			'nashenski_courier_speedy[cod_cash_receipt]'   => array( '', __( 'Speedy issues the cash receipt for the collected amount on your behalf. Needs that agreement with Speedy.', 'nashenski-commerce' ) ),
			'nashenski_courier_speedy[admin_fee]'          => array( '', __( 'Adds the administrative fee from your Speedy contract to the price, when the customer pays for delivery.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[sender_locker]'      => array( '', __( 'The warehouse or locker BOX NOW collects your parcels from.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[returns]'            => array( '', __( 'The customer can return the parcel at a BOX NOW locker.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[pricing]'            => array( '', __( 'BOX NOW has no price calculation in its API, so you set the prices here. Save after choosing to see the right table.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_boxnow\[prices_by_/'      => array( '', __( 'Each row is a range and the price the customer pays in it.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[hide_over_total]'    => array( '', __( 'For example 200: BOX NOW is not offered for bigger orders.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[free_over]'          => array( '', __( 'Orders at or above this total ship for free with BOX NOW.', 'nashenski-commerce' ) ),
			'nashenski_courier_boxnow[default_box]'        => array( '', __( 'The locker compartment size for orders whose products have no dimensions.', 'nashenski-commerce' ) ),
			'/^nashenski_courier_pigeon\[service_/'        => array( '', __( 'An extra Pigeon Express service. It may cost extra and must be in your contract.', 'nashenski-commerce' ) ),

			// Checkout.
			'nashenski_checkout[countries]'                => array( '', __( '"As set in WooCommerce" keeps the countries of WooCommerce > Settings > General.', 'nashenski-commerce' ) ),
			'nashenski_checkout[courier_logos]'            => array( '', __( 'Customers recognise the courier at a glance.', 'nashenski-commerce' ) ),
			'nashenski_checkout[latin_addresses]'          => array( '', __( 'Couriers search addresses in Cyrillic, so Latin addresses are converted. Each order also has a "Transliterate addresses" action.', 'nashenski-commerce' ) ),
			'nashenski_checkout[latin_names]'              => array( '', __( 'Names on the waybill then match the customer\'s ID card.', 'nashenski-commerce' ) ),
			'nashenski_checkout[classic_order_comments]'   => array( '', __( 'Hidden: customers cannot leave a note with the order.', 'nashenski-commerce' ) ),
			'nashenski_checkout[minimum_order]'            => array( '', __( 'In the shop currency, for example 30. The order cannot be placed until the products reach it.', 'nashenski-commerce' ) ),
			'nashenski_checkout[company_lookup]'           => array( '', __( 'Works on the WooCommerce checkout while invoices are on, and on the FluentCart checkout with its business fields. Fields the customer typed are kept.', 'nashenski-commerce' ) ),
			'nashenski_checkout[companybook_key]'          => array( '', __( 'Stored on your site and sent only to CompanyBook. Each answer is kept for 7 days, so a repeated EIK uses no lookup.', 'nashenski-commerce' ) ),
			'nashenski_checkout[look_layout]'              => array( __( 'Cards with a border, buttons side by side, or the plain list of your theme.', 'nashenski-commerce' ), __( 'Cards make the chosen courier stand out. Side by side saves space when there are few options.', 'nashenski-commerce' ) ),
			'nashenski_checkout[look_delivery_kind]'       => array( '', __( 'Shows "To an office", "To a parcel locker" or "To your address" under each option.', 'nashenski-commerce' ) ),
			'nashenski_checkout[look_free_label]'          => array( '', __( 'Uses the "Free delivery for orders over" total of each shipping method. Customers see what they need to spend to ship for free.', 'nashenski-commerce' ) ),
			'nashenski_checkout[look_free_bar]'            => array( '', __( 'On the cart and checkout. Uses the option offered that is closest to free shipping.', 'nashenski-commerce' ) ),
			'/^nashenski_checkout\[look_(accent|selected_bg|border|muted|field_border|field_bg)\]$/' => array( __( 'Empty: the colour of your design tokens or theme.', 'nashenski-commerce' ), __( 'Any CSS colour, for example #1a7f37 or var(--primary).', 'nashenski-commerce' ) ),
			'/^nashenski_checkout\[look_(radius|field_radius|gap|logo_height)\]$/' => array( __( 'Empty: the size of your design tokens or theme.', 'nashenski-commerce' ), __( 'Any CSS size, for example 8px, 0.5rem or var(--space-s).', 'nashenski-commerce' ) ),
			'woocommerce_feature_order_withdrawal_enabled' => array( '', __( 'Required by EU law from 19 June 2026 for shops with online checkout.', 'nashenski-commerce' ) ),
			'nashenski_checkout[withdrawal_place]'         => array( '', __( 'Or place the link yourself with the shortcode [nashenski_withdrawal_link].', 'nashenski-commerce' ) ),
			'nashenski_checkout[withdrawal_days]'          => array( '', __( '14 days is the legal minimum; give more if your terms promise more.', 'nashenski-commerce' ) ),

			// Documents.
			'nashenski_store[company_name]'                => array( __( 'As in the Commercial Register.', 'nashenski-commerce' ), '' ),
			'nashenski_store[manager]'                     => array( __( 'The person who represents the company.', 'nashenski-commerce' ), '' ),
			'nashenski_store[company_id]'                  => array( __( '9 or 13 digits. The NRA audit file cannot be made without it.', 'nashenski-commerce' ), '' ),
			'nashenski_store[vat_exempt_113_9]'            => array( '', __( 'For a company that is not registered for VAT: invoices carry the note about Article 113(9), and invoices, proformas and credit notes show no VAT. Works while WooCommerce taxes are off.', 'nashenski-commerce' ) ),
			'nashenski_store[vat_number]'                  => array( __( 'Starts with BG. Leave empty if you are not registered for VAT.', 'nashenski-commerce' ), '' ),
			'nashenski_store[vat_number_required]'         => array( '', __( 'Customers who ask for a company invoice must then enter the company VAT number.', 'nashenski-commerce' ) ),
			'nashenski_store[phone]'                       => array( __( 'Shown on your documents.', 'nashenski-commerce' ), '' ),
			'nashenski_store[town]'                        => array( __( 'Town of the registered address.', 'nashenski-commerce' ), '' ),
			'nashenski_store[address]'                     => array( __( 'Registered address, shown on invoices.', 'nashenski-commerce' ), '' ),
			'nashenski_store[email]'                       => array( __( 'Shown on your documents.', 'nashenski-commerce' ), __( 'Customers and the NRA may write to this address about documents.', 'nashenski-commerce' ) ),
			'nashenski_store[nra_shop_number]'             => array( __( 'The NRA gives it when you register the online shop.', 'nashenski-commerce' ), '' ),
			'nashenski_store[domain]'                      => array( __( 'The shop address as registered with the NRA.', 'nashenski-commerce' ), '' ),
			'nashenski_nra[audit_file]'                    => array( '', __( 'Needed by shops that take card or bank payments without a fiscal receipt (Ordinance N-18, Article 52o).', 'nashenski-commerce' ) ),
			'nashenski_documents[invoices]'                => array( '', __( 'The customer fills in company name, EIK, VAT number, MOL, town and address. In a builder checkout of single field elements, the fields come after the billing fields unless you place them. Any order can also get an invoice by hand, on the order screen.', 'nashenski-commerce' ) ),
			'nashenski_documents[invoice_mode]'            => array( '', __( 'Changing it later does not move invoices already made in or out of the NRA audit file. Ask your accountant which one fits your shop.', 'nashenski-commerce' ) ),
			'nashenski_documents[issue_on]'                => array( __( 'When the order document and invoice are made.', 'nashenski-commerce' ), __( '"When the order is completed" waits until you complete the order, so cancelled orders get no documents.', 'nashenski-commerce' ) ),
			'nashenski_counter_invoice'                    => array( __( 'The number of the next order document, 10 digits.', 'nashenski-commerce' ), '' ),
			'nashenski_counter_receipt'                    => array( __( 'Leave empty to number invoices together with order documents.', 'nashenski-commerce' ) . ' ' . __( 'Also used when you make an invoice by hand.', 'nashenski-commerce' ), '' ),
			'nashenski_documents[due_days]'                => array( __( 'Days from the invoice date to the payment due date.', 'nashenski-commerce' ), '' ),
			'nashenski_documents[author]'                  => array( __( 'Printed as the person who prepared the document.', 'nashenski-commerce' ), '' ),
			'nashenski_documents[author_code]'             => array( '', __( 'Bulgarian invoices may carry an identification code instead of a signature.', 'nashenski-commerce' ) ),
			'nashenski_documents[footer]'                  => array( __( 'Printed at the bottom of every document.', 'nashenski-commerce' ), __( 'For example your bank account or a thank-you line.', 'nashenski-commerce' ) ),
			'nashenski_documents[amount_words]'            => array( '', __( 'Bulgarian invoices often show the total in words.', 'nashenski-commerce' ) ),
			'nashenski_documents[copies]'                  => array( '', __( 'Turn on to send the copies to your accountant.', 'nashenski-commerce' ) ),
			'nashenski_documents[accountant_email]'        => array( __( 'Your accountant\'s email address.', 'nashenski-commerce' ), '' ),
			'nashenski_nra[monthly_email]'                 => array( '', __( 'The file is due by the 15th of the next month. Your accountant gets it on the 1st.', 'nashenski-commerce' ) ),
			'nashenski_documents[digital_tax_classes]'     => array( '', __( 'Products in these tax classes count as digital goods for EU VAT: the customer\'s country rate applies.', 'nashenski-commerce' ) ),
			'nashenski_nra[vat_group]'                     => array( '', __( 'The VAT group of your sales in the NRA audit file. Most shops sell in group B (20%).', 'nashenski-commerce' ) ),
			'nashenski_nra[refund_method]'                 => array( __( 'How you pay customers back for cancelled orders.', 'nashenski-commerce' ), __( 'Goes into the NRA audit file for refunded orders.', 'nashenski-commerce' ) ),
			'/^nashenski_shipping\[courier_service_.+\]$/' => array( '', __( 'For shipping methods of other plugins. Yes: with cash on delivery the courier collects the delivery and gives its own receipt, so it is left out of the order document and the NRA file. Econt, Speedy and Pigeon Express of Nashenski Commerce use "Customer pays the courier" on each method instead.', 'nashenski-commerce' ) ),
			'/^nashenski_nra\[payment_.+\]$/'              => array( __( 'The NRA payment type of this payment method.', 'nashenski-commerce' ), __( 'How the NRA audit file reports payments made with this method.', 'nashenski-commerce' ) ),
			'/^nashenski_nra\[pos_.+\]$/'                  => array( __( 'The number of the virtual POS terminal from your bank.', 'nashenski-commerce' ), __( 'Needed in the NRA audit file for card payments.', 'nashenski-commerce' ) ),
			'/^nashenski_nra\[provider_.+\]$/'             => array( __( 'The identifier of the payment provider, if it gave you one.', 'nashenski-commerce' ), __( 'Goes into the NRA audit file with each payment.', 'nashenski-commerce' ) ),
			'/^nashenski_nra\[refund_.+\]$/'               => array( __( 'How the money goes back to the buyer for orders paid this way.', 'nashenski-commerce' ), __( 'Goes into the NRA audit file for refunded orders.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_logo]'                => array( '', __( 'A PNG or JPG about 600 pixels wide prints sharp.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_logo_size]'           => array( __( 'How big the logo is at the top of the document.', 'nashenski-commerce' ), __( 'Larger logos push the document down; Small keeps long orders on one page.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_site_details]'        => array( '', __( 'Turn off when your logo already has these details.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_follow_tokenforge]'   => array( '', __( 'Documents then keep the colours of your site.', 'nashenski-commerce' ) ),
			'/^nashenski_documents\[pdf_(title_color|accent_color|text_color|table_color)\]$/' => array( __( 'Pick a colour or type a hex code.', 'nashenski-commerce' ), __( 'Dark text on a light table header prints best.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_font]'                => array( '', __( 'Both have Cyrillic letters.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_font_size]'           => array( __( 'Size of the document text.', 'nashenski-commerce' ), __( 'Smaller text fits more products on a page.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_paper]'               => array( __( 'The page size of the PDF documents.', 'nashenski-commerce' ), __( 'A4 suits most office printers.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_density]'             => array( '', __( 'Compact fits long orders on one page.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_date_format]'         => array( __( 'How dates look on the documents.', 'nashenski-commerce' ), __( 'Bulgarian documents usually use day.month.year.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_contacts]'            => array( '', __( 'Turn off to keep phone numbers and emails off printed documents.', 'nashenski-commerce' ) ),
			'nashenski_documents[pdf_received_by]'         => array( '', __( 'The space where the customer signs on receipt.', 'nashenski-commerce' ) ),

			// Customer checks.
			'nashenski_checks[orders_column]'              => array( '', __( 'A warning sign in the orders list for customers with reports.', 'nashenski-commerce' ) ),
			'nashenski_checks[at_checkout]'                => array( '', __( 'Customers with refused parcels then pay online or by bank transfer.', 'nashenski-commerce' ) ),
			'/^nashenski_checks\[(nekorekten|nepostop|connectix)_key\]$/' => array( '', __( 'From your account on the service\'s website.', 'nashenski-commerce' ) ),
			'/^nashenski_checks\[(nekorekten|nepostop|connectix)_warn_level\]$/' => array( '', __( 'Lower means stricter: more customers get a warning.', 'nashenski-commerce' ) ),
			'nashenski_checks[nepostop_share_waybills]'    => array( '', __( 'Shares your waybills with NepoStop, so its data about refused parcels grows. Tell your customers in your privacy policy.', 'nashenski-commerce' ) ),

			// Shipping methods in WooCommerce > Settings > Shipping zones.
			'method:title'                                 => array( __( 'The name customers see at checkout.', 'nashenski-commerce' ), __( 'Short is best, for example "To an office". The courier logo is shown next to it.', 'nashenski-commerce' ) ),
			'method:delivery'                              => array( __( 'Add one method per delivery type to the zone.', 'nashenski-commerce' ), __( 'Office and parcel locker show a list and a map; address shows the street search.', 'nashenski-commerce' ) ),
			'method:parcel_check'                          => array( __( 'Whether the customer may open or test the parcel before paying.', 'nashenski-commerce' ), __( 'Not possible at parcel lockers. If the customer refuses after a test, the return is paid as your contract says.', 'nashenski-commerce' ) ),
			'method:sms_notice'                            => array( '', __( 'The courier texts the customer about the delivery. It may cost extra.', 'nashenski-commerce' ) ),
			'method:free_over'                             => array( __( 'Orders at or above this total ship for free with this method.', 'nashenski-commerce' ), __( 'You still pay the courier; the customer sees "Free delivery".', 'nashenski-commerce' ) ),
			'method:international'                         => array( __( 'Also deliver to customers in other countries. Prices come only from the courier.', 'nashenski-commerce' ), '' ),
			'method:free_shipping_by_country'              => array( __( 'Free shipping for customers abroad, per country: RO=150, GR=200.', 'nashenski-commerce' ), '' ),
			'method:flat_price'                            => array( __( 'A set delivery price instead of the courier\'s calculation.', 'nashenski-commerce' ), __( 'The difference to the real courier price is yours.', 'nashenski-commerce' ) ),
			'method:customer_pays'                         => array( __( 'With these payment methods the customer pays the delivery to the courier on delivery. It is then not in the order total, on your documents or in the NRA file.', 'nashenski-commerce' ), __( 'Otherwise you collect the delivery and the courier bills you: other payment methods, deliveries abroad, and Speedy or Pigeon Express with a fixed price. Free shipping is always yours.', 'nashenski-commerce' ) ),
		);
	}

	/**
	 * Find.
	 *
	 * @param mixed $id Id.
	 * @return mixed|null Result.
	 */
	private static function find( $id ) {
		static $texts = null;
		$texts        = $texts ?? self::texts();

		if ( isset( $texts[ $id ] ) ) {
			return $texts[ $id ];
		}

		foreach ( $texts as $key => $text ) {
			if ( '/' === $key[0] && preg_match( $key, $id ) ) {
				return $text;
			}
		}

		return null;
	}

	/**
	 * Settings of a section (WooCommerce settings arrays).
	 *
	 * @param mixed $settings Settings.
	 */
	public static function apply( $settings ) {
		foreach ( $settings as &$setting ) {
			$text = empty( $setting['id'] ) || in_array( $setting['type'] ?? '', array( 'title', 'sectionend' ), true ) ? null : self::find( $setting['id'] );

			if ( ! $text ) {
				continue;
			}

			if ( '' !== $text[0] && '' === trim( wp_strip_all_tags( (string) ( $setting['desc'] ?? '' ) ) ) ) {
				$setting['desc'] = $text[0];
			}

			if ( '' !== $text[1] && ! is_string( $setting['desc_tip'] ?? null ) ) {
				// A string tooltip keeps the description visible under the field.
				$setting['desc_tip'] = $text[1];
			}
		}

		return $settings;
	}

	/**
	 * Shipping method settings in a shipping zone.
	 *
	 * @param mixed $fields Fields.
	 */
	public static function apply_to_method( $fields ) {
		foreach ( $fields as $key => &$field ) {
			$text = self::find( 'method:' . $key );

			if ( ! $text ) {
				continue;
			}

			$description = trim( (string) ( $field['description'] ?? '' ) );

			// "desc_tip => true" showed the description as the tooltip: keep it there, the new text goes under the field.
			$tip                  = true === ( $field['desc_tip'] ?? false ) && '' !== $description ? $description : $text[1];
			$field['description'] = true === ( $field['desc_tip'] ?? false ) || '' === $description ? $text[0] : $description;

			if ( '' !== $tip ) {
				$field['desc_tip'] = $tip;
			}
		}

		return $fields;
	}
}
