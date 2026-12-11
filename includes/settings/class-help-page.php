<?php
/**
 * Help page.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Settings > Nashenski > Help: recommended settings, moving from another plugin,
 * getting started, how every part of the plugin is used, troubleshooting and support.
 */
class Help_Page {
	/**
	 * Output. Without WooCommerce the recommended settings and the imports of other WooCommerce plugins
	 * (both WooCommerce only, so far) are left out.
	 *
	 * @param bool $woo Whether the screen is WooCommerce's.
	 */
	public static function output( $woo = true ) {
		self::output_applied_notice();
		?>
		<div class="nashenski-guide">
			<?php if ( $woo ) : ?>
				<?php
				self::output_recommended();
				self::output_import();
				?>
			<?php endif; ?>

			<div class="nashenski-card">
				<h2 class="nashenski-card__head"><?php esc_html_e( 'Getting started', 'nashenski-commerce' ); ?></h2>
				<div class="nashenski-card__body">
					<p><?php echo esc_html( $woo ? __( 'The setup asks a few questions and fills in your company details, VAT, shipping methods and the checkout look. You can run it again at any time; it never adds a tax rate or shipping method twice.', 'nashenski-commerce' ) : __( 'The setup asks a few questions and fills in your company details, VAT, the couriers and the checkout phone field. You can run it again at any time; it never adds a tax rate twice.', 'nashenski-commerce' ) ); ?></p>
					<p><a class="button" href="<?php echo esc_url( Setup_Wizard::url() ); ?>"><?php esc_html_e( 'Run the setup again', 'nashenski-commerce' ); ?></a></p>
					<ol class="nashenski-guide__steps">
						<?php foreach ( self::steps( $woo ) as $step ) : ?>
							<li><?php echo wp_kses_post( $step ); ?></li>
						<?php endforeach; ?>
					</ol>
				</div>
			</div>

			<?php
			// The topics describe WooCommerce screens; each FluentCart phase adds its own (docs/plans/fluentcart.md).
			if ( $woo ) {
				self::output_topics( __( 'How to use it', 'nashenski-commerce' ), self::topics() );
				self::output_topics( __( 'Troubleshooting', 'nashenski-commerce' ), self::troubleshooting() );
			}
			self::output_support();
			?>
		</div>
		<?php
	}

	/**
	 * A card of closed topics: title => lines.
	 *
	 * @param string $heading Card title.
	 * @param array  $topics  Title => lines (HTML allowed, already escaped).
	 */
	private static function output_topics( $heading, $topics ) {
		?>
		<div class="nashenski-card">
			<h2 class="nashenski-card__head"><?php echo esc_html( $heading ); ?></h2>
			<div class="nashenski-card__body nashenski-guide__topics">
				<?php foreach ( $topics as $title => $lines ) : ?>
					<details class="nashenski-guide__topic">
						<summary><?php echo esc_html( $title ); ?></summary>
						<ul>
							<?php foreach ( $lines as $line ) : ?>
								<li><?php echo wp_kses_post( $line ); ?></li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Support card: the forum, the email and the manual.
	 */
	private static function output_support() {
		?>
		<div class="nashenski-card">
			<h2 class="nashenski-card__head"><?php esc_html_e( 'Support', 'nashenski-commerce' ); ?></h2>
			<div class="nashenski-card__body">
				<p>
					<?php
					printf(
						/* translators: %s: link to the support forum */
						esc_html__( 'Ask questions and report problems in the %s.', 'nashenski-commerce' ),
						'<a href="' . esc_url( 'https://wordpress.org/support/plugin/nashenski-commerce/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'support forum', 'nashenski-commerce' ) . '</a>'
					);
					?>
				</p>
				<p>
					<?php
					printf(
						/* translators: %s: email address link */
						esc_html__( 'Or write to %s.', 'nashenski-commerce' ),
						'<a href="' . esc_url( 'mailto:help@nashenski.com' ) . '">' . esc_html( 'help@nashenski.com' ) . '</a>'
					);
					?>
				</p>
				<p>
					<?php
					printf(
						/* translators: %s: link to the manual */
						esc_html__( 'Every screen and setting is explained in the %s.', 'nashenski-commerce' ),
						'<a href="' . esc_url( 'https://nashenski.com/manual/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'manual', 'nashenski-commerce' ) . '</a>'
					);
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Link.
	 *
	 * @param mixed $section Section.
	 * @param mixed $label Label.
	 * @return string Result.
	 */
	private static function link( $section, $label ) {
		// The Documents section is not in the menu while documents are off.
		if ( 'documents' === $section && 'yes' !== \Nashenski\Core\Settings::get( 'modules', 'documents' ) ) {
			return esc_html( $label );
		}

		return '<a href="' . esc_url( Page_Links::url( $section ) ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Steps. Without WooCommerce only the ones for sections that screen has: no zones, Checkout or Data exports there yet.
	 *
	 * @param bool $woo Whether the screen is WooCommerce's.
	 * @return array Result.
	 */
	private static function steps( $woo = true ) {
		$zones = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ) . '">' . esc_html__( 'WooCommerce > Settings > Shipping', 'nashenski-commerce' ) . '</a>';

		$steps = array(
			/* translators: %s: link to the Overview section */
			sprintf( esc_html__( 'In %s, turn on the couriers you work with, invoices and the customer checks you need, and save.', 'nashenski-commerce' ), self::link( '', __( 'Overview', 'nashenski-commerce' ) ) ),
			/* translators: %s: link to the Couriers section */
			sprintf( esc_html__( 'In %s, enter the login or API keys the courier gave you for online shops.', 'nashenski-commerce' ), self::link( 'couriers', __( 'Couriers', 'nashenski-commerce' ) ) ),
			/* translators: %s: link to WooCommerce shipping zones */
			sprintf( esc_html__( 'In %s, add the courier shipping methods to your zone: one method per delivery type (to an office, to a locker, to an address).', 'nashenski-commerce' ), $zones ),
			/* translators: %s: link to the Checkout section */
			sprintf( esc_html__( 'In %s, choose the countries, the checkout fields and the look of the shipping options.', 'nashenski-commerce' ), self::link( 'checkout', __( 'Checkout', 'nashenski-commerce' ) ) ),
			/* translators: %s: link to the Documents section */
			sprintf( esc_html__( 'In %s, fill in your company details and choose when invoices are made. Add your logo for the PDF documents.', 'nashenski-commerce' ), self::link( 'documents', __( 'Sales documents', 'nashenski-commerce' ) ) ),
			/* translators: %s: link to the Exports section */
			sprintf( esc_html__( 'Every month, create the NRA audit file in %s and submit it by the 15th, or have it emailed to your accountant.', 'nashenski-commerce' ), self::link( 'exports', __( 'Data exports', 'nashenski-commerce' ) ) ),
		);

		// Overview, Couriers, Sales documents and Data exports.
		return $woo ? $steps : array( $steps[0], $steps[1], $steps[4], $steps[5] );
	}

	/**
	 * How to use store credit, vouchers and coupon restrictions, on the shops this site has.
	 *
	 * @return array Lines, HTML allowed, already escaped.
	 */
	private static function coupon_steps() {
		$section = self::link( 'coupons', __( 'Extended Coupons', 'nashenski-commerce' ) );
		$woo     = \Nashenski\Store\Shops::has_woo();
		$lines   = array(
			/* translators: %s: link to the Extended Coupons section */
			sprintf( esc_html__( 'Turn it on in %s. It is off by default.', 'nashenski-commerce' ), $section ),
			/* translators: %s: where the Store credit screen is */
			sprintf( esc_html__( 'Store credit: open %s, enter the amount and the customer\'s email, and press "Add store credit". Only that email can use the code, and it can be emailed to the customer. Each order takes off what it uses and the rest stays.', 'nashenski-commerce' ), esc_html( $woo ? __( 'Marketing > Store credit', 'nashenski-commerce' ) : __( 'FluentCart > Store credit', 'nashenski-commerce' ) ) ),
			/* translators: %s: link to the Extended Coupons section */
			sprintf( esc_html__( '"Store credit can pay at most" in %s sets the share of the goods with VAT a store credit may pay, for example 50. The customer pays the rest. Delivery is never paid with store credit.', 'nashenski-commerce' ), $section ),
			/* translators: %s: link to the Extended Coupons section */
			sprintf( esc_html__( 'A fixed coupon worth more than the order: "Fixed coupon bigger than the order" in %s says what happens to the rest. It is lost, it becomes a new store credit for the customer when the order is paid, or the coupon is refused until the goods reach its amount. Each coupon can choose its own in its restrictions.', 'nashenski-commerce' ), $section ),
		);

		if ( $woo ) {
			$lines[] = esc_html__( 'On WooCommerce, a coupon becomes store credit when you tick "Store credit" in its General tab and fill in "Customer email" next to it.', 'nashenski-commerce' );
			$lines[] = esc_html__( 'Vouchers on WooCommerce: open a product, tick "Voucher" next to "Virtual" and set the price. When the order is paid, the customer gets a code and a printable PDF in the order email. The products list marks voucher products. To take vouchers back, cancel or fully refund their order: what is left on them goes to 0. That order does not offer store credit instead of a refund.', 'nashenski-commerce' );
			$lines[] = esc_html__( 'On WooCommerce, a voucher bought by bank transfer is made when you set the order to Processing or Completed, and the customer sees the vouchers they bought, and their PDF under Downloads, in My Account.', 'nashenski-commerce' );
			$lines[] = esc_html__( 'On WooCommerce, a voucher is sold with bank transfer and card only (Stripe, WooPayments, PayPal and Mollie bank transfer). A shop adds other card gateways with the filter nashenski_voucher_allowed_gateways. If none of its gateways is on the list, only cash on delivery and cheque are taken away.', 'nashenski-commerce' );
			$lines[] = esc_html__( 'A WooCommerce shop whose only payment method is cash on delivery has no payment method for a voucher. This is by design: turn on bank transfer or a card gateway to sell vouchers.', 'nashenski-commerce' );
			$lines[] = esc_html__( 'Coupon restrictions on WooCommerce: open a coupon, go to Usage restriction and fill in the Restrictions panel: payment and shipping methods, user roles, earlier orders, excluded emails, coupons it works with and the town or postcode.', 'nashenski-commerce' );
		}
		if ( \Nashenski\Store\Shops::has_fluent() ) {
			$lines[] = esc_html__( 'Vouchers on FluentCart: open a product and use its "Voucher" tab, next to "Edit Product": tick "This product sells vouchers". Vouchers are sold without VAT, unless a FluentCart category tax override adds it; then the order gets a note. When the order is paid, the customer gets a code and a printable PDF in the order email, and the codes are listed in the customer portal under store credit, with a download of the PDF of each order. To take vouchers back, cancel or fully refund their order: what is left on them goes to 0. That order does not offer store credit instead of a refund.', 'nashenski-commerce' );
			$lines[] = esc_html__( 'FluentCart has one offline method, Cash, which covers cash on delivery, bank transfer and other manual payments. A voucher there is sold with card or another online payment, and Cash is taken away.', 'nashenski-commerce' );
			/* translators: %s: link to the Coupon restrictions page of FluentCart */
			$lines[] = sprintf( esc_html__( 'Coupon restrictions on FluentCart: open %s, pick a coupon and fill in its rules: payment and shipping methods, user roles, earlier orders, excluded emails, coupons it works with, the town or postcode, products and quantity. FluentCart\'s own coupon editor does not show them.', 'nashenski-commerce' ), '<a href="' . esc_url( \Nashenski\Coupons\Fluent_Rules::url() ) . '">' . esc_html__( 'FluentCart > Coupon restrictions', 'nashenski-commerce' ) . '</a>' );
		}

		$lines[] = esc_html__( 'A voucher is paid in advance, so cash on delivery is not offered with a voucher in the cart, the checkout says so above the payment methods, and an order placed that way is refused.', 'nashenski-commerce' );
		/* translators: %s: link to the Extended Coupons section */
		$lines[] = sprintf( esc_html__( 'The PDF voucher has a look of its own: "Voucher design" in %s sets its logo, title, terms, colours, font, text size, paper, date format, end date line and shop contacts. When you update, it starts once from the logo and colours you had saved for your invoices. After that it does not follow the PDF appearance of your invoices, and changing one never changes the other.', 'nashenski-commerce' ), $section );

		return $lines;
	}

	/**
	 * How to use the customer checks, on the shops this site has.
	 *
	 * @return array Lines, HTML allowed, already escaped.
	 */
	private static function check_steps() {
		$lines = array(
			esc_html__( 'nekorekten.com, Connectix and NepoStop tell you whether a phone number has a history of refused parcels. Nashenski Commerce can show a warning on the order and hide cash on delivery for such customers.', 'nashenski-commerce' ),
			esc_html__( 'In NepoStop and nekorekten.com you can also tick the payment methods to hide under "Hide these payment methods". When the service flags the customer at its level of warning, those payment methods are not offered at checkout.', 'nashenski-commerce' ),
			esc_html__( 'A visitor may cause at most 20 phone checks an hour, and one address at most 60. Over that, the number counts as reported until the hour has passed: cash on delivery and the payment methods you chose to hide are not offered.', 'nashenski-commerce' ),
			esc_html__( 'Turn a service on in Overview, save, then enter its API key or token in Customer checks. A service without a key is not asked.', 'nashenski-commerce' ),
			esc_html__( 'For nekorekten.com you can report a customer yourself: write what happened and press "Send report". The report carries the name, phone and email of the order. Change the text and press "Save report", or press "Delete report" to remove it from nekorekten.com.', 'nashenski-commerce' ),
			esc_html__( 'Connectix and NepoStop can also get tracking information or labels from your orders. Both are optional.', 'nashenski-commerce' ),
		);

		// The "Order actions" box is WooCommerce's; the FluentCart line below says where its button is.
		if ( \Nashenski\Store\Shops::has_woo() ) {
			array_splice( $lines, 4, 0, esc_html__( 'On the order, the "Customer reports" box shows the answers. To ask again, choose "Check customer reports again" in the "Order actions" box.', 'nashenski-commerce' ) );
		}

		if ( \Nashenski\Store\Shops::has_fluent() ) {
			$lines[] = esc_html__( 'On FluentCart, the "Customer reports" box is in the side column of the order page, with the answers, a "Check customer reports again" button and the nekorekten.com report buttons. Staff need FluentCart\'s right to change orders. At checkout, cash on delivery and the payment methods you ticked are taken away from a flagged customer, and Place Order is refused with one of them, because FluentCart draws its payment list again only when the checkout reloads. FluentCart gives plugins no hook for a column in its orders list, so the "Reports" column is WooCommerce only and an order is checked when you open it.', 'nashenski-commerce' );
		}

		return $lines;
	}

	/**
	 * Title => lines (HTML allowed, already escaped).
	 */
	private static function topics() {
		$overview  = self::link( '', __( 'Overview', 'nashenski-commerce' ) );
		$couriers  = self::link( 'couriers', __( 'Couriers', 'nashenski-commerce' ) );
		$checkout  = self::link( 'checkout', __( 'Checkout', 'nashenski-commerce' ) );
		$documents = self::link( 'documents', __( 'Sales documents', 'nashenski-commerce' ) );
		$exports   = self::link( 'exports', __( 'Data exports', 'nashenski-commerce' ) );

		return array(
			__( 'Couriers and shipping methods', 'nashenski-commerce' ) => array(
				/* translators: %s: link to the Overview section */
				sprintf( esc_html__( 'Turn a courier on in %s. Its page appears in Couriers and its methods can be added to your shipping zones.', 'nashenski-commerce' ), $overview ),
				esc_html__( 'Add one method per delivery type to a zone: to an office, to a parcel locker and to an address. BOX NOW has one method, for its lockers.', 'nashenski-commerce' ),
				/* translators: %s: link to the Couriers section */
				sprintf( esc_html__( 'Enter the login in %s. Test mode logins only reach the courier\'s test system, where nothing is really shipped. If the courier refuses a login, the courier page says so.', 'nashenski-commerce' ), $couriers ),
				esc_html__( 'On the courier page, fill in "Where you send from" and the sender details. They stay greyed out until the courier accepts the login.', 'nashenski-commerce' ),
				esc_html__( 'Deleting the plugin keeps your settings but removes the logins, passwords and API keys. If you install it again, type them again.', 'nashenski-commerce' ),
				esc_html__( 'Without a login, customers can still choose: Econt offices and lockers from Econt\'s list, Speedy offices on Speedy\'s map, Pigeon Express offices and lockers and BOX NOW lockers from the lists they publish. Waybills always need one.', 'nashenski-commerce' ),
				esc_html__( 'Cities, offices and lockers are kept on your site and refreshed once a week. "Reload offices and cities" on a courier page refreshes them at once.', 'nashenski-commerce' ),
				esc_html__( 'On each courier page, the account and "Where you send from" sit side by side. Less used options are under "More options", closed by default.', 'nashenski-commerce' ),
			),
			__( 'What delivery costs', 'nashenski-commerce' ) => array(
				esc_html__( 'With a login, the courier calculates each price with your contract. Without one, or when the courier does not answer or answers with an error (for example after it changed its system), the courier\'s public price list is always used in Bulgaria, so orders never stop. You can edit it on the courier page and compare it with the courier website.', 'nashenski-commerce' ),
				esc_html__( 'With a public price, the customer reads at checkout that the courier connection is unavailable and the price may differ. The order gets a note, and "Public prices" on the courier page shows when the list was last used. Then check the courier login.', 'nashenski-commerce' ),
				esc_html__( 'A cart too big or heavy for the courier\'s price (for example Pigeon Express over 30 kg) can still be ordered: the checkout says "Price to be agreed", and the order gets a note to contact the customer and add the delivery price. A parcel locker that cannot take the cart says so and stops the order.', 'nashenski-commerce' ),
				esc_html__( 'To compare, open the courier page, open the price list in "Public prices" and press "Check the courier website". You see what changed, and new prices are filled in only when you choose. It also checks once a week by itself.', 'nashenski-commerce' ),
				esc_html__( 'Each shipping method in a zone can have a free shipping amount and a fixed price.', 'nashenski-commerce' ),
				esc_html__( '"Customer pays the courier" on an Econt, Speedy or Pigeon Express method in a zone lists the payment methods for which the customer pays the delivery to the courier on delivery. The checkout then shows the price for information, not in the total, and the waybill says the receiver pays. With any other payment method you collect the delivery in the total and the sender pays. BOX NOW cannot charge the customer, so you always collect it there.', 'nashenski-commerce' ),
				esc_html__( 'The total follows the payment method the customer picks at checkout. The courier box on the order screen can still change who pays for one waybill.', 'nashenski-commerce' ),
				esc_html__( 'New Econt, Speedy and Pigeon Express methods start with cash on delivery in "Customer pays the courier". A cart whose goods cost nothing is always yours to collect.', 'nashenski-commerce' ),
				esc_html__( 'In the courier box of an order whose customer pays the courier, a waybill paid by the sender changes nothing: you pay the courier. A fixed price you collect in the cash on delivery amount makes it an order you collected once the courier accepts the waybill, while it has no documents; a later waybill paid by the receiver puts it back. Once the order has documents, a fixed price waybill is refused. Choosing the receiver as payer on an order you collected shows a warning.', 'nashenski-commerce' ),
				esc_html__( 'Review or test before payment is set on the courier method in the shipping zone and goes on every label. For Pigeon Express choose review or test; the order screen can change it for one label.', 'nashenski-commerce' ),
				esc_html__( 'When a courier publishes new prices, a notice says so. Save that courier\'s prices or press Dismiss.', 'nashenski-commerce' ),
			),
			__( 'Shipping abroad', 'nashenski-commerce' )  => array(
				esc_html__( 'Your store is always in Bulgaria. Only the customer may be abroad. Turn on "Ship abroad" on the courier method in the shipping zone, for each courier you want to use.', 'nashenski-commerce' ),
				esc_html__( 'Econt delivers to Romania and Greece. Speedy delivers to Romania, Greece, Cyprus, Hungary, the Czech Republic, Croatia, Poland, Slovakia and Slovenia. Other countries are not offered.', 'nashenski-commerce' ),
				esc_html__( 'Add the countries to the shipping zone as usual. Customers there choose the office, locker or address as at home.', 'nashenski-commerce' ),
				esc_html__( 'Prices abroad come only from the courier\'s live calculation, so a courier login is needed. The public price list is for Bulgaria only and is never used abroad. If the courier cannot price the delivery, the customer can still order with the price to be agreed, and the order gets a note to contact them.', 'nashenski-commerce' ),
				esc_html__( 'If the customer has chosen no office, locker or address, the checkout says "Please fill in your delivery address."', 'nashenski-commerce' ),
				esc_html__( '"Free delivery for orders over" is for Bulgaria. For other countries use "Free shipping over, abroad" and write the country code and the total, for example RO=150, GR=200. A country that is not listed gets no free shipping. BG is not allowed in this field.', 'nashenski-commerce' ),
				esc_html__( 'Pigeon Express gives no price for a parcel over 30 kg.', 'nashenski-commerce' ),
			),
			__( 'Checkout', 'nashenski-commerce' )         => array(
				esc_html__( 'Works with the classic checkout, the block checkout and checkout pages made with a page builder, including step-by-step checkouts.', 'nashenski-commerce' ),
				esc_html__( 'When the customer picks a courier, they choose an office, a locker or an address right under it, from a list or on the courier\'s map. Until then the option says "Complete the fields to calculate".', 'nashenski-commerce' ),
				esc_html__( 'Office and locker names follow the page language. On a page that is not in Bulgarian (with WPML, Polylang or the site language) they show in Latin letters, with the courier\'s own English names where it has them. The waybill is the same: it uses the office or locker number.', 'nashenski-commerce' ),
				/* translators: %s: link to the Checkout section */
				sprintf( esc_html__( 'In %s > Checkout fields you set the order, Required, Optional or Hidden and the width of every field, and add your own fields.', 'nashenski-commerce' ), $checkout ),
				esc_html__( 'The Condition dropdown of a field shows or hides it by the value of other fields (is, is not, greater, less, empty, not empty). Conditions in one group all have to be true (and); "Add alternative (or)" adds another group, and one true group is enough (or). Example: for a "Company" field pick "Show when...", then "Invoice for a company" "is" "Yes". "Always shown" removes the rule. The classic checkout follows every condition; the block checkout follows conditions on your own fields that read your own fields (not greater or less).', 'nashenski-commerce' ),
				esc_html__( 'Using WooCommerce Checkout Field Editor (free or Pro) before? "Import fields from Checkout Field Editor" copies its fields, rules and field conditions. Cart, product and repeat rules are left out and counted in the notice. Company invoice fields stay with Nashenski. The block checkout applies field conditions to the extra fields only, and not the "greater" and "less" ones.', 'nashenski-commerce' ),
				esc_html__( '"Shipping options look" sets cards, buttons side by side or the plain look of your theme. "Colours and sizes" holds the colours, borders, corners and spacing. Empty settings follow your design tokens or theme.', 'nashenski-commerce' ),
				esc_html__( '"Free shipping hint" shows "Free delivery for orders over" and the total under each option that is not free yet. "Free shipping progress bar" shows above the options how much more the customer needs to buy. Both use the "Free delivery for orders over" total of the shipping methods.', 'nashenski-commerce' ),
				esc_html__( 'Apple Pay, Google Pay and other express buttons (Stripe, WooPayments, PayPal Payments) skip the checkout form, so the customer cannot pick an office, locker or address there. When the cart ships and a courier method is on, those buttons are hidden. Carts that do not ship keep them. PayPal Payments shows its Apple Pay and Google Pay on the block cart and checkout anyway: turn them off there in PayPal Payments.', 'nashenski-commerce' ),
				/* translators: %s: link to the Checkout section */
				sprintf( esc_html__( 'In %s > Minimum order, set the least the products must cost, with VAT and after coupons, delivery left out. Below it, the cart, the checkout and the quick order form say how much is missing, and no order is placed. The quick order button is not shown on a product or a cart below it.', 'nashenski-commerce' ), $checkout ),
				/* translators: %s: link to the Checkout section */
				sprintf( esc_html__( 'In %s > Company lookup, turn on "Fill in company details from the register" and enter your CompanyBook key (free at companybook.bg, 100 lookups a day). When a customer types the EIK, the company name, MOL, address and VAT number are filled in where the fields are empty. On FluentCart, turn on its company name, Legal Registration ID and VAT fields: the ID is named EIK and checked for buyers from Bulgaria, and with invoices on the checkout also asks the MOL and the registered town and address, as on WooCommerce.', 'nashenski-commerce' ), $checkout ),
			),
			__( 'VAT', 'nashenski-commerce' )              => array(
				esc_html__( 'Registered for VAT: the setup turns WooCommerce taxes on, shows prices with VAT and adds a 20% rate for Bulgaria, shipping included.', 'nashenski-commerce' ),
				esc_html__( 'Some goods at 9%: the tax class "Reduced rate" also gets a 9% rate. Set that tax class on those products.', 'nashenski-commerce' ),
				esc_html__( 'Not registered for VAT: the setup turns WooCommerce taxes off. Your tax rates are kept.', 'nashenski-commerce' ),
				esc_html__( 'The delivery price is taxed like the goods: same country, same rate. With 9% goods only, the delivery is at 9% too.', 'nashenski-commerce' ),
				esc_html__( 'Selling to consumers in other EU countries: under the EU threshold, Bulgarian VAT applies. If you ship only inside the EU, keep WooCommerce > Settings > Tax > "Calculate tax based on" at "Shop base address". Over the threshold (OSS), set it to "Customer shipping address" and add a rate for each country you sell to.', 'nashenski-commerce' ),
			),
			__( 'Waybills, couriers and order statuses', 'nashenski-commerce' ) => array(
				esc_html__( 'Under the shipping address of every order, one line shows the courier, the delivery type and the chosen office, locker or address.', 'nashenski-commerce' ),
				esc_html__( 'Open an order to create, update, print or cancel its waybill in the courier box.', 'nashenski-commerce' ),
				esc_html__( 'BOX NOW and Pigeon Express keep one live label per order: cancel it to make a new one. A label made from the orders list or when the order is placed takes cash on delivery from the order\'s current payment method.', 'nashenski-commerce' ),
				esc_html__( 'Only one label request per order runs at a time. When the courier gives no clear answer, the label box says so: check the order in the courier\'s own system, then confirm in the box before you make a new label.', 'nashenski-commerce' ),
				esc_html__( 'When a courier cannot price a cart at checkout, its last errors show in the courier\'s own words in the label box and on the courier\'s settings tab. That tab also counts the products without a weight, which are priced at 1 kg, and links to them.', 'nashenski-commerce' ),
				esc_html__( 'In the "Order actions" box of an order, and in the bulk actions of the orders list: "Create waybill" makes the waybill from the customer\'s choices, "Request a courier" books a pickup with Econt or Speedy for all the chosen waybills, "Check the shipment now" reads the status from the courier.', 'nashenski-commerce' ),
				esc_html__( 'Print the label from the order or from the orders list. Where a courier offers several print sizes, such as A4 or A6 for Speedy, choose one first.', 'nashenski-commerce' ),
				esc_html__( 'Econt courier requests skip weekends and holidays by themselves. Speedy picks the next possible day.', 'nashenski-commerce' ),
				esc_html__( 'Speedy: the city and region of a waybill come from the order\'s address. In the street box, type in Bulgarian or Latin letters; the list shows Speedy\'s streets and quarters for that city.', 'nashenski-commerce' ),
				esc_html__( 'Turn on "Create the waybill when the order is placed" on a courier page to get the waybill as soon as an order comes in.', 'nashenski-commerce' ),
				/* translators: %s: link to the Overview section */
				sprintf( esc_html__( 'In %s > Waybills and order statuses: put the order number on the waybill, and choose the status orders get when the parcel is delivered or goes back to you. Parcels of the last 60 days are checked every hour, and the orders list shows where each one is.', 'nashenski-commerce' ), $overview ),
				esc_html__( 'Customers see "Track your parcel" with the waybill number on their order page, and get it in the order emails.', 'nashenski-commerce' ),
				esc_html__( 'On FluentCart, FluentCart > Waybills lists the orders with one of our couriers: the waybill and where the parcel is, the order documents and "New waybill". The four shipping tiles are on top of it and on FluentCart\'s Dashboard. With FluentCart Pro, the "Nashenski delivery" group of the orders list\'s advanced filter finds orders by courier and by waybill.', 'nashenski-commerce' ),
				esc_html__( 'On FluentCart, FluentCart > Couriers report shows the numbers of WooCommerce > Analytics > Couriers for the dates you pick: orders, waybills made, delivered and returned parcels, cash collected on delivery and delivery charged, per courier, and the abandoned carts brought back. It is also in the "More" menu of FluentCart\'s top bar. Staff need FluentCart\'s right to see reports.', 'nashenski-commerce' ),
			),
			__( 'Quick order', 'nashenski-commerce' )      => array(
				esc_html__( 'Turn it on in WooCommerce > Settings > Nashenski Commerce > Quick order. A "Quick order" button then shows on the product page and/or the cart, for shoppers who do not want to go through checkout.', 'nashenski-commerce' ),
				esc_html__( 'Choose how the form opens (dialog, inline or side panel) and its fields: a ready-made template or a Custom one. Name, phone and email are always asked. The phone must be a Bulgarian mobile number, such as 0888 123 456 or +359 888 123 456, and the email a valid address.', 'nashenski-commerce' ),
				esc_html__( 'Each submission becomes an order with the status "Quick order". No stock is reserved and no payment link is sent until you change the status. You get the WooCommerce "New order" email.', 'nashenski-commerce' ),
				esc_html__( 'To ship it, open the order. In the Delivery box choose the shipping option, the town and the office, locker or address, then press "Save delivery". The courier box for the label appears, and the price comes when the label is made. The customer then gets an email with the delivery price and the new total.', 'nashenski-commerce' ),
				esc_html__( 'For Econt, once the delivery is saved, the label button in the orders list also makes the label.', 'nashenski-commerce' ),
			),
			__( 'Abandoned carts', 'nashenski-commerce' )  => array(
				esc_html__( 'Turn it on in WooCommerce > Settings > Nashenski Commerce > Abandoned carts. It is off by default.', 'nashenski-commerce' ),
				esc_html__( 'It keeps the carts that were not ordered and records the email as soon as the shopper types it, even at checkout without an account. Mention this in your privacy policy.', 'nashenski-commerce' ),
				esc_html__( 'Set when the reminders go out (by default 1, 24 and 72 hours after the last change, at most three, only between 08:00 and 22:00) and whether each cart gets a single-use coupon. Edit the "Abandoned cart reminder" email in WooCommerce > Settings > Emails.', 'nashenski-commerce' ),
				esc_html__( 'The link in the email refills the cart. Every email has an unsubscribe link, and a shopper who unsubscribes gets no more reminders.', 'nashenski-commerce' ),
				esc_html__( 'See the carts in WooCommerce > Abandoned carts. Filter them by status, send a reminder by hand or delete carts. Old carts are deleted once the retention period ends.', 'nashenski-commerce' ),
			),
			__( 'Extended Coupons', 'nashenski-commerce' ) => self::coupon_steps(),
			__( 'Invoices and documents', 'nashenski-commerce' ) => array_merge(
				array(
					esc_html__( 'The order document is made for every order. Invoices are made for customers who ask for one at checkout, when "Enable invoices" is on, and credit notes for refunds.', 'nashenski-commerce' ),
					esc_html__( 'To make an invoice by hand, open the order, check or change its number in the "Order documents" box and choose "Issue the invoice" in the "Order actions" box. The next automatic number continues after it.', 'nashenski-commerce' ),
					/* translators: %s: link to the Documents section */
					sprintf( esc_html__( 'The look of the PDF files (logo, colours, font, spacing) is in %s > PDF appearance. Every document is made in Bulgarian and in English.', 'nashenski-commerce' ), $documents ),
					/* translators: %s: link to the Documents section */
					sprintf( esc_html__( 'Your company details, the numbering and when documents are made are in %s > Company details and Invoices and documents.', 'nashenski-commerce' ), $documents ),
					esc_html__( 'To save disk space, set "Delete order documents after (days)" in Sales documents > Invoices and documents. Only the order document PDFs of older orders are deleted; invoices, credit notes and refund documents stay. "Delete all order documents now" does it at once, after a confirmation.', 'nashenski-commerce' ),
					/* translators: %s: link to the Documents section */
					sprintf( esc_html__( 'In %s > Invoices and documents, "Enable invoices" adds "I want an invoice for a company" to the checkout, with company name, EIK, VAT number, MOL, town and address. The website makes the invoice of every order where it is ticked.', 'nashenski-commerce' ), $documents ),
					/* translators: %s: link to the Documents section */
					sprintf( esc_html__( 'In %s > Invoices and documents, "How to issue invoices" says whether orders with an invoice are in the NRA audit file. By default they are left out of it. "In the NRA audit file" keeps them in and needs "N-18 audit file" on.', 'nashenski-commerce' ), $documents ),
					esc_html__( 'Copies can go to your accountant by email, and the monthly NRA audit file too.', 'nashenski-commerce' ),
					esc_html__( 'A delivery with no VAT, on an order with no VAT at all, is printed at 0% with its full price.', 'nashenski-commerce' ),
					esc_html__( 'Downloaded documents, email attachments and the invoice ZIP are named by kind, number and order, for example faktura-0000000123-poruchka-4567.pdf. The stored files keep random names, so nobody can guess them.', 'nashenski-commerce' ),
					esc_html__( 'The EIK of a company customer and your own EIK are checked with the BULSTAT check digit, so a mistyped number is refused.', 'nashenski-commerce' ),
					esc_html__( 'A delivery the customer paid to the courier is not on the documents or in the NRA audit file, because you did not collect it. Credit notes follow their order. Each order keeps what was decided at checkout; orders from before version 0.21.8 keep the old "Remove delivery from documents" rule.', 'nashenski-commerce' ),
					esc_html__( 'Quick orders and orders made on the order screen are decided the same way once they have a shipping method and a payment method, and again when either changes, until the order has documents. A waybill made there for an order whose customer pays the courier shows its price for information only.', 'nashenski-commerce' ),
					esc_html__( 'Shipping methods of other plugins keep "... is a courier service" in Sales documents > Shipping on documents: with cash on delivery, their delivery is left out of documents and the NRA audit file.', 'nashenski-commerce' ),
					esc_html__( 'When the payment method of a checkout order is changed on the order screen, who pays the courier stays as decided at checkout, and a notice asks you to check the delivery line and the waybill by hand.', 'nashenski-commerce' ),
				),
				\Nashenski\Store\Shops::has_fluent() ? array(
					esc_html__( 'On FluentCart, the "Documents" box in the side column of the order page has "Issue the invoice", with the number field while the order has no invoice, and "Make documents again". Staff need FluentCart\'s right to change orders. What is refused or fails is written in the order\'s activity log.', 'nashenski-commerce' ),
					/* translators: %d: the most orders one request may rebuild */
					sprintf( esc_html__( 'To make the documents of several FluentCart orders again, type up to %d order numbers in Data exports > "Rebuild PDFs of FluentCart orders". Each order gets a line with its result.', 'nashenski-commerce' ), \Nashenski\Documents\Fluent_Rebuild::LIMIT ),
				) : array()
			),
			__( 'NRA audit file and exports', 'nashenski-commerce' ) => array(
				/* translators: %s: link to the Exports section */
				sprintf( esc_html__( '%s has the NRA audit file (Ordinance N-18), the invoice archive and the Microinvest Delta file for a chosen month. The audit file is checked against the NRA schema and has no order limit.', 'nashenski-commerce' ), $exports ),
				esc_html__( 'Choose the month and press "Create XML file" for the NRA, "Download archive" for the invoices or "Create file" for Delta.', 'nashenski-commerce' ),
				esc_html__( 'In Sales documents each payment method has a "Refund method": how the money goes back to the buyer for its refunded orders, as the NRA audit file shows it. Left on "Use the store default", the refund method under VAT and refunds counts.', 'nashenski-commerce' ),
				esc_html__( 'Dates follow your site\'s time zone. In Delta and the invoice archive, each document goes into the month of its own date: an invoice in the month it was issued, a credit note in the month of its refund. A sale paid in a month stays in that month\'s NRA file even when it is refunded later.', 'nashenski-commerce' ),
				esc_html__( 'The created files are kept for 7 days, then deleted. Download them when you create them.', 'nashenski-commerce' ),
				esc_html__( 'The custom export takes orders, products sold or documents, with your filters, columns and order, as CSV, Excel, JSON or XML. Save an export to run it again next month.', 'nashenski-commerce' ),
			),
			__( 'EU VAT number check', 'nashenski-commerce' ) => array_merge(
				array(
					esc_html__( 'Turn on "Check VAT numbers in VIES" in Sales documents > Invoices and documents. A company customer\'s VAT number is then checked with the European VIES system when the order is placed.', 'nashenski-commerce' ),
					esc_html__( 'VAT comes off only for a company in another EU country whose number VIES confirms; a number that only looks right is not enough. An error shows when the number is not valid.', 'nashenski-commerce' ),
					esc_html__( 'When VIES does not answer, the order goes through with VAT and the customer is told why. The number is checked again every hour, or with "Check VIES again" on the order. Once VIES confirms it, you get an email and a notice to refund the VAT with a WooCommerce refund, which makes the credit note.', 'nashenski-commerce' ),
					esc_html__( 'The VAT number is optional at checkout. Tick "Make the VAT number a required checkout field" in Sales documents so company customers must enter it.', 'nashenski-commerce' ),
				),
				\Nashenski\Store\Shops::has_fluent() ? array( esc_html__( 'FluentCart orders use FluentCart\'s own VAT number field and VIES check. When VIES does not answer there, the number is checked again the same way, and the "VAT number" box of the order page has "Check VIES again". Once VIES confirms it, refund the VAT with a refund on the order in FluentCart.', 'nashenski-commerce' ) ) : array()
			),
			__( 'EU withdrawal function', 'nashenski-commerce' ) => array(
				/* translators: %s: link to the Checkout section */
				sprintf( esc_html__( 'Turn it on in %s > EU withdrawal function. A "Withdraw from contract here" link appears at the bottom of every page, on each order in My Account and in the order emails.', 'nashenski-commerce' ), $checkout ),
				esc_html__( 'Place the link yourself with the shortcode [nashenski_withdrawal_link] (button="yes" makes it a button).', 'nashenski-commerce' ),
				esc_html__( 'The links are not shown inside page-builder editors (Bricks, Oxygen, Breakdance, Elementor, Etch and others), only on the live site. A shortcode you place yourself still shows there.', 'nashenski-commerce' ),
				esc_html__( 'Requests show on the order, with everything the customer submitted, and in the orders list in the "Withdrawal" column. Turn the column on in Screen Options.', 'nashenski-commerce' ),
			),
			__( 'Customer checks', 'nashenski-commerce' )  => self::check_steps(),
			__( 'Impossible VAT prices', 'nashenski-commerce' ) => array_merge(
				array(
					esc_html__( 'Open Products > Prices that VAT cannot split and press "Start the scan". It lists the prices that cannot be split into a price without VAT and the VAT without rounding.', 'nashenski-commerce' ),
					esc_html__( 'Press "Fix every price" to correct them. The check matters most when your prices are entered including tax.', 'nashenski-commerce' ),
				),
				\Nashenski\Store\Shops::has_fluent() ? array( esc_html__( 'On FluentCart, open FluentCart > Prices that VAT cannot split. It checks the price of every product and variation, and the compare price of a sale. Staff need FluentCart\'s right to see products, and to edit products for a change.', 'nashenski-commerce' ) ) : array()
			),
			__( 'Moving from another plugin', 'nashenski-commerce' ) => array(
				esc_html__( 'Nashenski Commerce imports from Bulgarisation for WooCommerce, BulCommerce, the mreja.net plugins (Econt Express, BOX NOW Delivery, Speedy shipping method, Pigeon Express shipping, Ordinance N-18), Drusoft Shipping for Econt and for Speedy, Econt Delivery and Speedy Shipping.', 'nashenski-commerce' ),
				esc_html__( 'The order documents and invoices of Bulgarisation for WooCommerce move into the private documents folder and open from the order as before.', 'nashenski-commerce' ),
				esc_html__( 'It takes over the courier logins, sender details, the waybill numbers of your orders, the shipping zone methods with the mreja.net free shipping totals and, from the N-18 plugin, the company details, whether invoices are on and the document numbers. Bulgarisation for WooCommerce passes its invoice settings on too. Then deactivate the old plugin on the Plugins screen. Its own data stays in the database.', 'nashenski-commerce' ),
				esc_html__( 'While Bulgarisation for WooCommerce (4.x or 5.x) is active, Nashenski Commerce is paused. Deactivate it before the import.', 'nashenski-commerce' ),
				esc_html__( 'Import the mreja.net Ordinance N-18 plugin while it is off. Until its documents are imported, Nashenski Commerce makes no invoices or other documents while a new number could clash with one of them. If it is turned on again after the import, it can reuse numbers Nashenski Commerce already gave out: documents pause until it is off and its import is run again. Correct the orders that import lists, then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' ),
				esc_html__( 'From BulCommerce it takes over the company, document, NRA and NepoStop settings, the courier logins and sender details, the shipping zone methods, and on orders the waybills, company details and the numbers of its sales documents, invoices and credit notes. Import it while it is off: like the N-18 plugin, documents pause while its numbers could clash with new ones.', 'nashenski-commerce' ),
				esc_html__( 'Econt Delivery and Drusoft Shipping for Econt use a different Econt key: enter your Econt username and password after the import.', 'nashenski-commerce' ),
				esc_html__( 'Only users who can manage plugins see the import button. If an old document number clashes with a number already in use, that number is skipped and the summary says "N document numbers skipped (conflict)".', 'nashenski-commerce' ),
			),
			__( 'Command line (WP-CLI)', 'nashenski-commerce' ) => array(
				esc_html__( 'Settings can be read and changed with WP-CLI: wp nashenski setting list, get, set and reset. A setting is named by its area and key, for example modules.econt. The older names, such as apis_enable_econt, still work for now, with a warning.', 'nashenski-commerce' ),
				esc_html__( 'Save a password from standard input so it stays out of the shell history: echo "$PASSWORD" | wp nashenski setting set courier_econt.account_password -', 'nashenski-commerce' ),
				esc_html__( 'wp nashenski courier reload and check do the "Reload offices and cities" button and the login check of a courier.', 'nashenski-commerce' ),
				esc_html__( 'wp nashenski upgrade status, run, verify, rollback and cleanup show and run the data update. On a multisite network, run them for each site with --url.', 'nashenski-commerce' ),
			),
			__( 'Updates', 'nashenski-commerce' )          => array(
				esc_html__( 'New versions show up in Dashboard > Updates and on the Plugins screen, like any other plugin update. Automatic updates can be turned on there too.', 'nashenski-commerce' ),
				esc_html__( 'Back up the database before you update. When a new version renames the stored data, the plugin copies it in the background, in batches. A notice shows the progress. Document numbers and exports wait until the copy is checked.', 'nashenski-commerce' ),
				esc_html__( 'If the check fails, document numbers and exports wait, and the plugin tries again up to three times, an hour apart. The reason is in WooCommerce > Status > Logs (nashenski-upgrade).', 'nashenski-commerce' ),
				esc_html__( 'The old data is kept for 30 days, then removed. Until then, Tools has "Roll back the data update": it puts the data back under the old names, so the previous version can be installed again. After that, only your backup can take you back.', 'nashenski-commerce' ),
			),
		);
	}

	/**
	 * Common problems => what to do (HTML allowed, already escaped).
	 */
	private static function troubleshooting() {
		$overview  = self::link( '', __( 'Overview', 'nashenski-commerce' ) );
		$couriers  = self::link( 'couriers', __( 'Couriers', 'nashenski-commerce' ) );
		$documents = self::link( 'documents', __( 'Sales documents', 'nashenski-commerce' ) );
		$zones     = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ) . '">' . esc_html__( 'WooCommerce > Settings > Shipping', 'nashenski-commerce' ) . '</a>';

		return array(
			__( 'No courier options at checkout', 'nashenski-commerce' ) => array(
				/* translators: 1: link to the Overview section, 2: link to WooCommerce shipping zones */
				sprintf( esc_html__( 'Turn the courier on in %1$s, then add its methods to the shipping zone of the customer\'s address in %2$s.', 'nashenski-commerce' ), $overview, $zones ),
				esc_html__( '"Complete the fields to calculate" stays until the customer chooses an office, a locker or an address.', 'nashenski-commerce' ),
			),
			__( 'No offices or lockers, or the courier connection is unavailable', 'nashenski-commerce' ) => array(
				/* translators: %s: link to the Couriers section */
				sprintf( esc_html__( 'Check the login on the courier page in %s, then press "Reload offices and cities" there.', 'nashenski-commerce' ), $couriers ),
				esc_html__( 'When the courier does not answer, deliveries in Bulgaria use its public price list, and the checkout says so.', 'nashenski-commerce' ),
				esc_html__( '"Nothing found" means the town in the address is not in the courier\'s list.', 'nashenski-commerce' ),
			),
			__( 'A label is refused', 'nashenski-commerce' ) => array(
				esc_html__( 'The courier box on the order shows the courier\'s reason. Correct the order and try again.', 'nashenski-commerce' ),
				esc_html__( 'BOX NOW and Pigeon Express keep one live label per order: cancel it before you make a new one.', 'nashenski-commerce' ),
			),
			__( 'No documents or no invoice', 'nashenski-commerce' ) => array(
				/* translators: 1: link to the Overview section, 2: link to the Documents section */
				sprintf( esc_html__( 'Turn on "Invoices and N-18" in %1$s and check "Create documents" in %2$s.', 'nashenski-commerce' ), $overview, $documents ),
				esc_html__( 'An invoice needs "Enable invoices" on and the customer\'s tick on "I want an invoice for a company".', 'nashenski-commerce' ),
				esc_html__( 'The order note "Some documents were not generated" gives the reason.', 'nashenski-commerce' ),
			),
			__( 'Documents are paused', 'nashenski-commerce' ) => array(
				esc_html__( 'Documents wait while the old N-18 plugin or BulCommerce could reuse their document numbers, and during a data update.', 'nashenski-commerce' ),
				esc_html__( 'The notice says what to do: usually deactivate the old plugin and run its import on this page.', 'nashenski-commerce' ),
			),
			__( 'The data update notice does not go away', 'nashenski-commerce' ) => array(
				esc_html__( 'The update runs in batches as scheduled actions: look for pending "nashenski" actions in WooCommerce > Status > Scheduled Actions.', 'nashenski-commerce' ),
				esc_html__( 'If its check fails, the reason is in the nashenski-upgrade log, and "wp nashenski upgrade run" starts it again.', 'nashenski-commerce' ),
			),
			__( 'Emails come without the PDF files', 'nashenski-commerce' ) => array(
				esc_html__( 'The files go with the "Processing order" and "Order on-hold" emails when documents are made as the order is placed, and with "Completed order" when they are made on completion.', 'nashenski-commerce' ),
				esc_html__( 'A file missing on the server is noted in the nashenski log. If no WooCommerce email arrives at all, ask your host to check the site\'s email sending.', 'nashenski-commerce' ),
			),
			__( 'Problems with a cache plugin', 'nashenski-commerce' ) => array(
				esc_html__( 'Leave the cart, checkout and My account pages out of the page cache.', 'nashenski-commerce' ),
				esc_html__( 'A cached checkout carries an expired security code, so the office and locker lists stay empty.', 'nashenski-commerce' ),
			),
			__( 'Where are the logs?', 'nashenski-commerce' ) => array(
				esc_html__( 'In WooCommerce > Status > Logs. Choose the source: nashenski for labels, documents and emails, nashenski-commerce for courier prices, nashenski-upgrade for the data update.', 'nashenski-commerce' ),
			),
			__( 'The plugin\'s texts are in the wrong language', 'nashenski-commerce' ) => array(
				/* translators: %s: link to the Overview section */
				sprintf( esc_html__( 'Set "Plugin language" in %s. Auto follows the site language, or your profile language in wp-admin.', 'nashenski-commerce' ), $overview ),
			),
		);
	}

	/**
	 * Plugins whose data can be imported, with their state and the import button.
	 */
	private static function output_import() {
		$rows       = array();
		$can_import = current_user_can( 'manage_woocommerce' ) && current_user_can( 'activate_plugins' );

		if ( \Nashenski\Upgrade\Bulgarisation_Import::has_old_data() ) {
			$rows[] = array( __( 'Bulgarisation for WooCommerce', 'nashenski-commerce' ), get_option( \Nashenski\Upgrade\Bulgarisation_Import::DONE_OPTION ), $can_import ? wp_nonce_url( admin_url( 'admin-post.php?action=' . \Nashenski\Upgrade\Bulgarisation_Import::ACTION ), \Nashenski\Upgrade\Bulgarisation_Import::ACTION ) : '', false );
		}

		foreach ( Import_Sources::sources() as $slug => $source ) {
			// The N-18 plugin and BulCommerce are imported only while off; active again after their import, they are imported again.
			$numbering = isset( Import_Sources::NUMBERING[ $slug ] );
			$wait      = $numbering && Import_Sources::n18_active( $slug ) ? $slug : '';
			$done      = ( $numbering && 'again' === Import_Sources::n18_state( $slug ) ) ? null : $source['done'];
			$rows[]    = array( $source['name'], $done, $can_import ? Import_Sources::url( $slug ) : '', $wait );
		}

		if ( ! $rows ) {
			return;
		}
		?>
		<div class="nashenski-card" id="import">
			<h2 class="nashenski-card__head"><?php esc_html_e( 'Moving from another plugin', 'nashenski-commerce' ); ?></h2>
			<div class="nashenski-card__body">
				<p><?php esc_html_e( 'These plugins are installed or left data on your site. Import takes over what Nashenski Commerce can use. Then deactivate the old plugin.', 'nashenski-commerce' ); ?></p>
				<table class="widefat striped nashenski-import">
					<tbody>
						<?php foreach ( $rows as list( $name, $done, $url, $wait ) ) : ?>
							<tr>
								<td><?php echo esc_html( $name ); ?></td>
								<td>
									<?php if ( $wait ) : ?>
										<?php echo wp_kses_post( Import_Sources::n18_first_html( $wait ) ); ?>
									<?php elseif ( $done ) : ?>
										<span class="nashenski-pill nashenski-pill--done">
											<?php
											/* translators: %s: date */
											echo esc_html( sprintf( __( 'Imported on %s', 'nashenski-commerce' ), wp_date( get_option( 'date_format' ), (int) ( $done['time'] ?? 0 ) ) ) );
											?>
										</span>
									<?php elseif ( $url ) : ?>
										<a class="button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Import', 'nashenski-commerce' ); ?></a>
									<?php else : ?>
										<span class="description"><?php esc_html_e( 'You are not allowed to do this.', 'nashenski-commerce' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Output applied notice.
	 */
	private static function output_applied_notice() {
		$count = \Nashenski\Core\Request::notice_arg( 'nashenski_recommended_applied', null );

		if ( null === $count ) {
			return;
		}

		$count = absint( $count );

		echo '<div class="notice notice-success inline"><p>' . esc_html(
			sprintf(
			/* translators: %d: number of settings */
				_n( '%d setting changed.', '%d settings changed.', $count, 'nashenski-commerce' ),
				$count
			)
		) . '</p></div>';
	}

	/**
	 * Table of recommended settings with a checkbox per row. The button submits WooCommerce's
	 * settings form to admin-post (formaction), because forms cannot be nested.
	 */
	private static function output_recommended() {
		$items = Recommended::items();
		$open  = 0;
		?>
		<div class="nashenski-card" id="recommended">
			<h2 class="nashenski-card__head"><?php esc_html_e( 'Suggested settings', 'nashenski-commerce' ); ?></h2>
			<div class="nashenski-card__body">
				<p><?php esc_html_e( 'Settings that suit most Bulgarian stores. Tick the ones you want and apply them; nothing else changes.', 'nashenski-commerce' ); ?></p>
				<table class="widefat striped nashenski-recommended">
					<thead>
						<tr>
							<td class="check-column"><span class="screen-reader-text"><?php esc_html_e( 'Apply', 'nashenski-commerce' ); ?></span></td>
							<th><?php esc_html_e( 'Setting name', 'nashenski-commerce' ); ?></th>
							<th><?php esc_html_e( 'Now', 'nashenski-commerce' ); ?></th>
							<th><?php esc_html_e( 'Recommended', 'nashenski-commerce' ); ?></th>
							<th><?php esc_html_e( 'Why', 'nashenski-commerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $key => $item ) : ?>
							<?php
							$current = Recommended::current( $item );
							$same    = $current === (string) $item['value'];
							$open   += $same ? 0 : 1;
							?>
							<tr>
								<th scope="row" class="check-column">
									<?php if ( $same ) : ?>
										<span class="nashenski-pill nashenski-pill--done"><span class="dashicons dashicons-yes" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Already set', 'nashenski-commerce' ); ?></span></span>
									<?php else : ?>
										<input type="checkbox" name="nashenski_recommended[]" value="<?php echo esc_attr( $key ); ?>" id="nashenski-recommended-<?php echo esc_attr( $key ); ?>" checked>
									<?php endif; ?>
								</th>
								<td><label for="nashenski-recommended-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $item['label'] ); ?></label></td>
								<td><?php echo esc_html( Recommended::readable( $item, $current ) ); ?></td>
								<td><?php echo esc_html( Recommended::readable( $item, (string) $item['value'] ) ); ?></td>
								<td><?php echo esc_html( $item['why'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="nashenski-recommended__apply">
					<?php if ( $open ) : ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( Recommended::ACTION ); ?>">
						<?php wp_nonce_field( Recommended::ACTION, Recommended::NONCE ); ?>
						<button type="submit" class="button button-primary" formaction="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" formmethod="post"><?php esc_html_e( 'Apply recommended settings', 'nashenski-commerce' ); ?></button>
					<?php else : ?>
						<span class="nashenski-pill nashenski-pill--done"><?php esc_html_e( 'All recommended settings are in place.', 'nashenski-commerce' ); ?></span>
					<?php endif; ?>
				</p>
			</div>
		</div>
		<?php
	}
}
