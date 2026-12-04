<?php
/**
 * Store credit on WooCommerce (docs/plans/coupons.md, C1).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * A store credit is a "Fixed cart discount" coupon with the store credit box ticked. WooCommerce applies
 * it as usual (before VAT, on the goods); this class keeps the balance: a paid order takes off what it
 * used, a cancelled, failed or refunded order gives it back.
 */
class Woo_Credit {

	const FLAG     = '_nashenski_credit';
	const ORIGINAL = '_nashenski_credit_original';
	const SPENT    = '_nashenski_credit_spent';
	const GIVEN    = '_nashenski_credit_given';

	const EMAIL_FIELD = 'nashenski_credit_email';

	/**
	 * VAT rate of the cart while WooCommerce works out its totals, or null outside that.
	 *
	 * @var float|null
	 */
	private static $rate = null;

	/**
	 * While WooCommerce works out the cart totals with a cap set: code => the most each store credit may take off;
	 * null until the first credit amount is read in that calculation.
	 *
	 * @var array|null
	 */
	private static $caps = array();

	/**
	 * The cart whose totals WooCommerce is working out, or null outside that.
	 *
	 * @var \WC_Cart|null
	 */
	private static $cart = null;

	/**
	 * Hooks in when the coupon module runs.
	 */
	public function __construct() {
		if ( ! Credit::enabled() ) {
			return;
		}

		add_action( 'woocommerce_coupon_options', array( __CLASS__, 'coupon_box' ), 10, 2 );
		add_action( 'woocommerce_coupon_options_save', array( __CLASS__, 'save_coupon' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_script' ) );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'is_valid' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_coupon_html', array( __CLASS__, 'balance_left' ), 20, 2 );
		add_action( 'woocommerce_applied_coupon', array( __CLASS__, 'applied_notice' ) );
		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'calculating' ), 1 );
		add_action( 'woocommerce_after_calculate_totals', array( __CLASS__, 'calculated' ), 1 );
		add_filter( 'woocommerce_coupon_get_amount', array( __CLASS__, 'gross_to_net' ), 10, 2 );

		// The balance goes when the order is made, so a second unpaid order cannot use it again; the statuses
		// are for orders made another way (the order screen, an import). Once per order either way.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'placed' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'spend' ) );
		foreach ( array( 'on-hold', 'processing', 'completed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'spend' ) );
		}
		foreach ( array( 'cancelled', 'failed', 'refunded' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'give_back' ) );
		}

		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'my_account' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_nashenski_credit_refund', array( __CLASS__, 'credit_instead_of_refund' ) );
	}

	/**
	 * Whether a coupon is a store credit.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 */
	public static function is_credit( $coupon ) {
		return $coupon instanceof \WC_Coupon && 'yes' === $coupon->get_meta( self::FLAG );
	}

	/**
	 * The script that shows the "Customer email" field only while the store credit box is ticked, on the coupon edit screen.
	 */
	public static function load_script() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( $screen && 'shop_coupon' === $screen->post_type && 'post' === $screen->base ) {
			wp_enqueue_script( 'nashenski-coupon-credit', nashenski()->base_url() . 'assets/js/coupon-credit.js', array( 'jquery' ), Commerce::RELEASE, true );
		}
	}

	/**
	 * The store credit box on the coupon's General tab.
	 *
	 * @param int        $coupon_id Coupon id.
	 * @param \WC_Coupon $coupon    Coupon.
	 */
	public static function coupon_box( $coupon_id, $coupon ) {
		wp_nonce_field( 'nashenski_woo_credit', 'nashenski_credit_nonce', false );
		woocommerce_wp_checkbox(
			array(
				'id'          => self::FLAG,
				'label'       => Credit::label(),
				'value'       => self::is_credit( $coupon ) ? 'yes' : 'no',
				'description' => __( 'The amount is a balance. Each paid order takes off what it used, until nothing is left. A cancelled or refunded order gives it back. Saved as a fixed cart discount.', 'nashenski-commerce' ),
			)
		);

		// The same value as WooCommerce's "Allowed emails" (Usage restriction), shown here so a store credit is locked where it is made.
		$emails = implode( ', ', $coupon->get_email_restrictions() );
		woocommerce_wp_text_input(
			array(
				'id'          => self::EMAIL_FIELD,
				'label'       => __( 'Customer email', 'nashenski-commerce' ),
				'value'       => $emails,
				'description' => __( 'Only this customer can use the code. It is the same as "Allowed emails" in Usage restriction.', 'nashenski-commerce' ),
			)
		);
		echo '<input type="hidden" name="' . esc_attr( self::EMAIL_FIELD ) . '_was" value="' . esc_attr( $emails ) . '">';

		$original = $coupon->get_meta( self::ORIGINAL );

		if ( self::is_credit( $coupon ) && '' !== (string) $original ) {
			/* translators: %s: amount the store credit started with */
			echo '<p class="form-field"><label></label>' . esc_html( sprintf( __( 'Started at %s.', 'nashenski-commerce' ), self::money( $original ) ) ) . '</p>';
		}
	}

	/**
	 * Saves the store credit box. WooCommerce checked its nonce and the rights before this action; the box has a nonce of its own.
	 *
	 * @param int        $coupon_id Coupon id.
	 * @param \WC_Coupon $coupon    Coupon.
	 */
	public static function save_coupon( $coupon_id, $coupon ) {
		if ( ! isset( $_POST['nashenski_credit_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nashenski_credit_nonce'] ) ), 'nashenski_woo_credit' ) ) {
			return;
		}

		$on = isset( $_POST[ self::FLAG ] );

		if ( ! $on ) {
			if ( self::is_credit( $coupon ) ) {
				$coupon->delete_meta_data( self::FLAG );
				$coupon->save();
			}
			return;
		}

		$coupon->update_meta_data( self::FLAG, 'yes' );
		$coupon->set_discount_type( 'fixed_cart' );
		// Only a changed box wins over "Allowed emails", which WooCommerce saved a moment ago from its own field.
		$emails = isset( $_POST[ self::EMAIL_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::EMAIL_FIELD ] ) ) : null;
		$was    = isset( $_POST[ self::EMAIL_FIELD . '_was' ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::EMAIL_FIELD . '_was' ] ) ) : null;
		if ( null !== $emails && $emails !== $was ) {
			$coupon->set_email_restrictions( self::email_list( $emails ) );
		}
		if ( '' === (string) $coupon->get_meta( self::ORIGINAL ) ) {
			$coupon->update_meta_data( self::ORIGINAL, wc_format_decimal( $coupon->get_amount() ) );
		}
		$coupon->save();
	}

	/**
	 * Valid email addresses from a comma-separated list.
	 *
	 * @param string $emails Addresses.
	 * @return string[]
	 */
	public static function email_list( $emails ) {
		return array_values( array_filter( array_map( 'sanitize_email', explode( ',', (string) $emails ) ), 'is_email' ) );
	}

	/**
	 * A used-up credit cannot be applied.
	 *
	 * @param bool       $valid  Valid so far.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 * @throws \Exception When the credit is used up; WooCommerce shows the message.
	 */
	public static function is_valid( $valid, $coupon ) {
		if ( $valid && self::is_credit( $coupon ) && (float) $coupon->get_amount() <= 0 ) {
			/* translators: %s: the shop's name for store credit */
			throw new \Exception( esc_html( sprintf( __( 'This %s is used up.', 'nashenski-commerce' ), Credit::label() ) ), 100 );
		}

		return $valid;
	}

	/**
	 * With the coupon module off (or Smart Coupons active) a store credit or voucher is refused: left alone
	 * it would be a plain fixed cart coupon, usable for ever and before VAT. Registered by Credit::start(),
	 * so it runs when the module does not. Deactivating the plugin cannot be guarded.
	 *
	 * @param bool       $valid  Valid so far.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 * @throws \Exception When the module is off; WooCommerce shows the message.
	 */
	public static function refuse_when_off( $valid, $coupon ) {
		if ( $valid && ! Credit::enabled() && ( self::is_credit( $coupon ) || Woo_Voucher::is_voucher( $coupon ) ) ) {
			throw new \Exception( esc_html( Voucher::off_message() ), 100 );
		}

		return $valid;
	}

	/**
	 * Cart and checkout: what is left of the credit after this order.
	 *
	 * @param string     $html   Coupon row html.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string
	 */
	public static function balance_left( $html, $coupon ) {
		if ( ! self::is_credit( $coupon ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $html;
		}

		$used = Woo_Voucher::is_voucher( $coupon ) ? Woo_Voucher::cart_paid( $coupon ) : (float) WC()->cart->get_coupon_discount_amount( $coupon->get_code(), false );
		$left = Credit::spend( $coupon->get_amount(), $used, wc_get_price_decimals() );

		/* translators: 1: amount this order uses, 2: amount left */
		return $html . '<br><small class="nashenski-credit-left">' . esc_html( sprintf( __( 'Used now: %1$s. Left after this order: %2$s', 'nashenski-commerce' ), self::money( $used ), self::money( $left ) ) ) . '</small>';
	}

	/**
	 * A notice when a credit is applied, for themes that draw their own coupon row without the line above.
	 *
	 * @param string $code Coupon code.
	 */
	public static function applied_notice( $code ) {
		$coupon = new \WC_Coupon( $code );

		if ( self::is_credit( $coupon ) && function_exists( 'wc_add_notice' ) ) {
			/* translators: 1: the shop's name for store credit, 2: code, 3: balance */
			wc_add_notice( sprintf( __( '%1$s %2$s: balance %3$s. What this order does not use stays for the next one.', 'nashenski-commerce' ), Credit::label(), $coupon->get_code(), self::money( $coupon->get_amount() ) ), 'notice' );
		}
	}

	/**
	 * WooCommerce starts working out the cart totals: remember the cart's VAT rate when prices are
	 * entered without VAT, so a credit (a gross amount) comes off as its net part.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function calculating( $cart ) {
		self::$rate = wc_tax_enabled() && ! wc_prices_include_tax() && is_object( $cart ) ? self::cart_rate( $cart ) : null;
		// Worked out at the first credit amount WooCommerce reads, once it has set the cart's subtotals.
		self::$cart = is_object( $cart ) ? $cart : null;
		self::$caps = null;
	}

	/**
	 * Whether WooCommerce is working out the cart totals now (between calculating() and calculated()).
	 *
	 * @return bool
	 */
	public static function is_calculating() {
		return null !== self::$cart;
	}

	/**
	 * The cart totals are done.
	 */
	public static function calculated() {
		self::$rate = null;
		self::$cart = null;
		self::$caps = array();
	}

	/**
	 * With "Store credit can pay at most" below 100: the most each store credit in the cart may take off, in
	 * the terms WooCommerce discounts in. The goods are the cart's subtotal as WooCommerce counted it for this
	 * calculation (after other plugins changed prices; with its VAT when prices are entered with VAT, so a
	 * customer without VAT counts net), and on a shop that adds VAT on top the net subtotal, where the same
	 * share of the net goods leaves the same share of the goods with VAT to pay. The credits share one cap,
	 * in the cart's coupon order. Vouchers are a payment and are not capped (decision 3).
	 *
	 * @param \WC_Cart $cart Cart, its subtotals set.
	 * @param int      $cap  Percent.
	 * @return array Code => amount.
	 */
	public static function caps( $cart, $cap ) {
		if ( $cap >= 100 || ! method_exists( $cart, 'get_coupons' ) ) {
			return array();
		}

		$goods = (float) $cart->get_subtotal() + ( wc_prices_include_tax() ? (float) $cart->get_subtotal_tax() : 0.0 );
		$left  = (float) Credit::limit( $goods, $cap );
		$caps  = array();
		foreach ( $cart->get_coupons() as $coupon ) {
			if ( ! self::is_credit( $coupon ) || Woo_Voucher::is_voucher( $coupon ) ) {
				continue;
			}

			$want = (float) $coupon->get_amount( 'edit' );
			$want = null !== self::$rate && self::$rate > 0 ? Credit::net( $want, self::$rate ) : $want;

			$caps[ $coupon->get_code() ] = min( $want, $left );
			$left                        = max( 0.0, $left - $caps[ $coupon->get_code() ] );
		}

		return $caps;
	}

	/**
	 * A credit's amount while the cart totals are worked out: the capped amount when the shop set a cap,
	 * else on a shop with prices without VAT its net part. The balance then drops by what was really used.
	 * shortcut: the order screen's Recalculate button reads the gross amount without the cap, so recalculating such an order in wp-admin over-discounts; fix if shops ask.
	 *
	 * @param mixed      $amount Amount.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return mixed
	 */
	public static function gross_to_net( $amount, $coupon ) {
		if ( ! self::is_credit( $coupon ) || Woo_Voucher::is_voucher( $coupon ) ) {
			return $amount;
		}
		if ( null === self::$caps ) {
			self::$caps = self::$cart ? self::caps( self::$cart, Credit::cap() ) : array();
		}
		if ( isset( self::$caps[ $coupon->get_code() ] ) ) {
			return self::$caps[ $coupon->get_code() ];
		}
		if ( null === self::$rate || self::$rate <= 0 ) {
			return $amount;
		}

		return Credit::net( $amount, self::$rate );
	}

	/**
	 * The cart's VAT rate, weighted by each line's price (lines without VAT count at 0).
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return float
	 */
	public static function cart_rate( $cart ) {
		$base = 0.0;
		$tax  = 0.0;

		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}

			$line  = (float) $product->get_price() * (float) ( $item['quantity'] ?? 1 );
			$base += $line;
			if ( $product->is_taxable() ) {
				$tax += $line * array_sum( wp_list_pluck( \WC_Tax::get_rates( $product->get_tax_class(), $cart->get_customer() ), 'rate' ) ) / 100;
			}
		}

		return Credit::rate( $tax, $base );
	}

	/**
	 * The classic checkout made an order.
	 *
	 * @param int            $order_id    Order id.
	 * @param array          $posted_data Posted checkout data.
	 * @param \WC_Order|null $order       Order.
	 */
	public static function placed( $order_id, $posted_data = array(), $order = null ) {
		self::spend( $order instanceof \WC_Order ? $order : $order_id );
	}

	/**
	 * Takes the used credit off the balances, once per order: when the checkout makes it (classic and block),
	 * else when it is on hold, processing or completed.
	 *
	 * @param \WC_Order|int $order Order, or its id.
	 */
	public static function spend( $order ) {
		$order = is_object( $order ) ? $order : wc_get_order( $order );

		if ( ! $order || $order->get_meta( self::SPENT ) ) {
			return;
		}

		$spent = array();

		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$coupon = new \WC_Coupon( $item->get_code() );

			if ( ! $coupon->get_id() || ! self::is_credit( $coupon ) ) {
				continue;
			}

			// A voucher gives no discount: it took what the order paid with it, after VAT.
			$used = Woo_Voucher::is_voucher( $coupon ) ? (float) $item->get_meta( Voucher::PAID ) : Credit::used( $item->get_discount(), $item->get_discount_tax() );
			// Never more than is left: what an order gives back must have been taken.
			$used = min( $used, (float) $coupon->get_amount() );
			$left = Credit::spend( $coupon->get_amount(), $used, wc_get_price_decimals() );

			$coupon->set_amount( $left );
			$coupon->save();
			if ( $left <= 0 && Credit::delete_used() ) {
				wp_trash_post( $coupon->get_id() );
			}

			$spent[ $coupon->get_code() ] = array(
				'id'   => $coupon->get_id(),
				'used' => $used,
			);
			/* translators: 1: the shop's name for store credit, 2: code, 3: amount used, 4: amount left */
			$order->add_order_note( sprintf( __( '%1$s %2$s: %3$s used, %4$s left.', 'nashenski-commerce' ), Credit::label(), $coupon->get_code(), self::money( $used ), self::money( $left ) ) );
		}

		if ( $spent ) {
			$order->update_meta_data( self::SPENT, $spent );
			$order->save();
		}
	}

	/**
	 * Gives the used credit back when the order is cancelled, failed or refunded, once.
	 *
	 * @param int $order_id Order id.
	 */
	public static function give_back( $order_id ) {
		$order = wc_get_order( $order_id );
		$spent = $order ? $order->get_meta( self::SPENT ) : array();

		if ( ! is_array( $spent ) || ! $spent ) {
			return;
		}

		foreach ( $spent as $code => $row ) {
			$id     = (int) ( $row['id'] ?? 0 );
			$coupon = new \WC_Coupon( $id );

			// A voucher whose selling order was cancelled or refunded stays at 0: that order took its money back.
			if ( $coupon->get_id() && Woo_Voucher::is_voucher( $coupon ) && Voucher::is_closed( (int) $coupon->get_meta( Voucher::META ) ) ) {
				if ( (float) $coupon->get_amount() > 0 ) {
					$coupon->set_amount( 0 );
					$coupon->save();
				}
				/* translators: %s: voucher code */
				$order->add_order_note( sprintf( __( 'Voucher %s was not given back: the order that sold it was cancelled or refunded.', 'nashenski-commerce' ), strtoupper( $code ) ) );
				continue;
			}

			if ( 'trash' === get_post_status( $id ) ) {
				wp_untrash_post( $id );
				wp_publish_post( $id );
				$coupon = new \WC_Coupon( $id );
			}

			if ( ! $coupon->get_id() ) {
				continue;
			}

			$left = Credit::give_back( $coupon->get_amount(), $row['used'] ?? 0, wc_get_price_decimals() );
			$coupon->set_amount( $left );
			$coupon->save();
			/* translators: 1: the shop's name for store credit, 2: code, 3: amount given back, 4: balance now */
			$order->add_order_note( sprintf( __( '%1$s %2$s: %3$s given back, balance %4$s.', 'nashenski-commerce' ), Credit::label(), $code, self::money( $row['used'] ?? 0 ), self::money( $left ) ) );
		}

		$order->delete_meta_data( self::SPENT );
		$order->save();
	}

	/**
	 * My Account dashboard: the customer's store credit with a balance, and the vouchers their own orders made
	 * (a voucher is locked to no email, so for_email() does not find it).
	 */
	public static function my_account() {
		$user = wp_get_current_user();
		$all  = $user->exists() ? array_merge( self::for_email( $user->user_email ), Woo_Voucher::bought_by( $user->ID ) ) : array();
		$rows = array();

		foreach ( $all as $row ) {
			if ( $row['balance'] > 0 && ! $row['expired'] ) {
				$rows[ $row['id'] ] = $row;
			}
		}

		if ( ! $rows ) {
			return;
		}

		echo '<h3 class="nashenski-credit-title">' . esc_html( Credit::label() ) . '</h3><table class="shop_table nashenski-credit"><thead><tr><th>' . esc_html__( 'Code', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Balance', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Valid until', 'nashenski-commerce' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><code>' . esc_html( $row['code'] ) . '</code></td><td>' . esc_html( self::money( $row['balance'] ) ) . '</td><td>' . esc_html( $row['expires'] ? $row['expires'] : __( 'No end date', 'nashenski-commerce' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The store credit coupons locked to an email address.
	 *
	 * @param string $email Email address.
	 * @return array Rows: id, code, balance, expires (site date or ''), expired.
	 */
	public static function for_email( $email ) {
		$email = strtolower( trim( (string) $email ) );

		if ( ! is_email( $email ) ) {
			return array();
		}

		$ids  = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 100,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only store credit coupons, on My Account and privacy requests.
				'meta_query'     => array(
					array(
						'key'   => self::FLAG,
						'value' => 'yes',
					),
					array(
						'key'     => 'customer_email',
						'value'   => $email,
						'compare' => 'LIKE',
					),
				),
			)
		);
		$rows = array();

		foreach ( $ids as $id ) {
			$coupon = new \WC_Coupon( $id );

			if ( in_array( $email, array_map( 'strtolower', $coupon->get_email_restrictions() ), true ) ) {
				$rows[] = self::row( $coupon );
			}
		}

		return $rows;
	}

	/**
	 * One store credit or voucher coupon as a list row.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return array Row: id, code, balance, expires (site date or ''), expired.
	 */
	public static function row( $coupon ) {
		$expires = $coupon->get_date_expires();

		return array(
			'id'      => $coupon->get_id(),
			'code'    => $coupon->get_code(),
			'balance' => (float) $coupon->get_amount(),
			'expires' => $expires ? $expires->date_i18n( get_option( 'date_format' ) ) : '',
			'expired' => $expires && $expires->getTimestamp() < time(),
		);
	}

	/**
	 * Removes an email address from a credit; a credit left with no email goes to the trash, so it never
	 * becomes a code anyone could use.
	 *
	 * @param int    $id    Coupon id.
	 * @param string $email Email address.
	 */
	public static function forget( $id, $email ) {
		$coupon = new \WC_Coupon( $id );
		$keep   = array_values(
			array_filter(
				$coupon->get_email_restrictions(),
				static function ( $one ) use ( $email ) {
					return strtolower( $one ) !== strtolower( $email );
				}
			)
		);

		$coupon->set_email_restrictions( $keep );
		$coupon->save();
		if ( ! $keep ) {
			wp_trash_post( $id );
		}
	}

	/**
	 * Order actions: give store credit instead of a refund. Not offered on an order that sold vouchers
	 * (Voucher::sold()): the vouchers stay valid, so a credit beside them would pay the customer twice.
	 *
	 * @param array     $actions Actions.
	 * @param \WC_Order $order   Order (WooCommerce 8.6 and later).
	 * @return array
	 */
	public static function order_action( $actions, $order = null ) {
		if ( $order instanceof \WC_Order && Voucher::sold( $order ) ) {
			return $actions;
		}

		if ( ! $order instanceof \WC_Order || ! $order->get_meta( self::GIVEN ) ) {
			/* translators: %s: the shop's name for store credit */
			$actions['nashenski_credit_refund'] = sprintf( __( 'Give %s instead of a refund', 'nashenski-commerce' ), Credit::label_lower() );
		}

		return $actions;
	}

	/**
	 * Makes a store credit for what the customer paid and has not had back, locked to the billing email.
	 * The order keeps its status; the shop changes it if it wants.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function credit_instead_of_refund( $order ) {
		$amount = round( (float) $order->get_total() - (float) $order->get_total_refunded(), wc_get_price_decimals() );
		$email  = $order->get_billing_email();

		if ( $order->get_meta( self::GIVEN ) ) {
			return;
		}
		if ( Voucher::sold( $order ) ) {
			$order->add_order_note( __( 'No store credit made: this order sold vouchers, and they stay valid. Refund the order instead; a full refund sets what is left on its vouchers to 0.', 'nashenski-commerce' ) );
			return;
		}
		if ( $amount <= 0 || ! is_email( $email ) ) {
			$order->add_order_note( __( 'No store credit made: the order has no amount left to refund or no billing email.', 'nashenski-commerce' ) );
			return;
		}

		$coupon = self::create( $amount, $email );
		if ( ! $coupon ) {
			return;
		}

		/* translators: %s: order number */
		$coupon->set_description( sprintf( __( 'Instead of a refund for order %s', 'nashenski-commerce' ), $order->get_order_number() ) );
		$coupon->update_meta_data( Credit::FROM, $order->get_order_number() );
		$coupon->save();
		$order->update_meta_data( self::GIVEN, $coupon->get_code() );
		$order->save();
		/* translators: 1: the shop's name for store credit, 2: code, 3: amount, 4: email */
		$order->add_order_note( sprintf( __( '%1$s %2$s made for %3$s, for %4$s. Send the customer the code.', 'nashenski-commerce' ), Credit::label(), $coupon->get_code(), self::money( $amount ), $email ) );
	}

	/**
	 * A new store credit coupon.
	 *
	 * @param float  $amount Balance.
	 * @param string $email  Allowed email; '' for none (a voucher works for whoever holds it).
	 * @param string $prefix Letters at the start of the code.
	 * @return \WC_Coupon|null
	 */
	public static function create( $amount, $email = '', $prefix = 'CR' ) {
		$coupon = new \WC_Coupon();

		do {
			$code = Credit::new_code( $prefix );
		} while ( wc_get_coupon_id_by_code( $code ) );

		$coupon->set_code( $code );
		// Without a status a later save() writes an empty one and WordPress turns the coupon into a draft.
		$coupon->set_status( 'publish' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		if ( '' !== $email ) {
			$coupon->set_email_restrictions( array( $email ) );
		}
		$coupon->update_meta_data( self::FLAG, 'yes' );
		$coupon->update_meta_data( self::ORIGINAL, wc_format_decimal( $amount ) );

		return $coupon->save() ? $coupon : null;
	}

	/**
	 * Plain-text money.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
