<?php
/**
 * Store credit on FluentCart (docs/plans/coupons.md, C1 and C8).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart has no balance coupon, so a credit is kept as our own private post under the FluentCart
 * menu (title = code, meta = balance, original amount, email, end date). A typed code that matches a
 * credit comes in as a virtual fixed coupon through fluent_cart/coupon/resolve_coupons; FluentCart
 * applies it to the goods and saves it on the order with no coupon id. A placed order takes off what it
 * used, a cancelled, failed or fully refunded order gives it back.
 */
class Fluent_Credit {

	const TYPE     = 'nashenski_credit';
	const BALANCE  = '_nashenski_credit_balance';
	const ORIGINAL = '_nashenski_credit_original';
	const EMAIL    = '_nashenski_credit_email';
	const EXPIRES  = '_nashenski_credit_expires';
	const SPENT    = '_nashenski_credit_spent';
	const NONCE    = 'nashenski_credit_box';
	const RATE     = '_nashenski_credit_rate';
	const GIVEN    = '_nashenski_credit_given';
	const REFUND   = 'nashenski_fluent_credit_refund';
	const PORTAL   = 'store-credit';

	/**
	 * Hooks in (called when FluentCart is active and the coupon module runs).
	 */
	public static function start() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'fluent_cart/coupon/resolve_coupons', array( __CLASS__, 'resolve' ), 20, 3 );
		add_filter( 'fluent_cart/global_customer_menu_items', array( __CLASS__, 'portal_menu' ), 10, 2 );
		add_filter( 'fluent_cart/customer_portal/custom_endpoints', array( __CLASS__, 'portal_endpoint' ) );
		add_filter( 'fluent_cart/widgets/single_order_page_main', array( __CLASS__, 'order_widget' ), 20, 2 );
		add_action( 'admin_post_' . self::REFUND, array( __CLASS__, 'credit_instead_of_refund' ) );
		// The balance goes when the checkout makes the order, so a second unpaid order cannot use it again; the events are for orders made another way. Once per order either way.
		add_action( 'fluent_cart/order/after_items_calculated', array( __CLASS__, 'placed' ), 20 );
		add_filter( 'fluent_cart/coupon/can_use_coupon', array( __CLASS__, 'refuse_when_buying' ), 10, 2 );
		add_action( 'fluent_cart/order_paid', array( __CLASS__, 'spend' ) );
		add_action( 'fluent_cart/order_placed_offline', array( __CLASS__, 'spend' ) );
		add_action( 'fluent_cart/order_status_changed_to_canceled', array( __CLASS__, 'give_back' ) );
		add_action( 'fluent_cart/payment_status_changed_to_failed', array( __CLASS__, 'give_back' ) );
		add_action( 'fluent_cart/order_fully_refunded', array( __CLASS__, 'give_back' ) );
		add_action( 'add_meta_boxes_' . self::TYPE, array( __CLASS__, 'add_box' ) );
		add_action( 'save_post_' . self::TYPE, array( __CLASS__, 'save_box' ) );
		add_filter( 'enter_title_here', array( __CLASS__, 'title_placeholder' ), 10, 2 );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
	}

	/**
	 * The credit list, under the FluentCart menu, for shop managers only.
	 */
	public static function register() {
		$cap = Shops::capability();

		register_post_type(
			self::TYPE,
			array(
				'labels'       => array(
					'name'          => Credit::label(),
					'singular_name' => Credit::label(),
					'add_new'       => __( 'Add new', 'nashenski-commerce' ),
					'add_new_item'  => Credit::label(),
					'edit_item'     => Credit::label(),
					'not_found'     => __( 'Nothing here yet.', 'nashenski-commerce' ),
				),
				'public'       => false,
				'show_ui'      => true,
				// Listed and added on the Store credit screen (Credit_Screen); only the edit screen is WordPress's own.
				'show_in_menu' => false,
				'show_in_rest' => false,
				'supports'     => array( 'title' ),
				'map_meta_cap' => false,
				'capabilities' => array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'create_posts' ), $cap ),
			)
		);
	}

	/**
	 * A credit by code, or null.
	 *
	 * @param string $code Code as typed.
	 * @return array|null id, code, balance, email, expires (Y-m-d or ''), expired, voucher.
	 */
	public static function find( $code ) {
		$code = trim( (string) $code );

		if ( '' === $code ) {
			return null;
		}

		$ids = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'publish',
				'title'          => $code,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);

		return $ids ? self::row( (int) $ids[0] ) : null;
	}

	/**
	 * One credit as an array.
	 *
	 * @param int $id Post id.
	 * @return array
	 */
	public static function row( $id ) {
		$expires = (string) get_post_meta( $id, self::EXPIRES, true );

		return array(
			'id'      => $id,
			'code'    => get_the_title( $id ),
			'balance' => (float) get_post_meta( $id, self::BALANCE, true ),
			'email'   => (string) get_post_meta( $id, self::EMAIL, true ),
			'expires' => $expires,
			'expired' => self::expired( $expires, current_time( 'Y-m-d' ) ),
			// The id of the order that sold it (a voucher, see Fluent_Voucher); 0 for a plain credit.
			'voucher' => (int) get_post_meta( $id, Voucher::META, true ),
		);
	}

	/**
	 * Whether an end date has passed; the credit works through its last day.
	 *
	 * @param string $expires End date, Y-m-d or ''.
	 * @param string $today   Today, Y-m-d (site time).
	 * @return bool
	 */
	public static function expired( $expires, $today ) {
		return '' !== $expires && $expires < $today;
	}

	/**
	 * Adds a virtual fixed coupon for each typed code that is a credit with a balance.
	 *
	 * @param \FluentCart\Framework\Support\Collection $coupons Coupons found in FluentCart.
	 * @param array                                    $codes   Typed codes.
	 * @param array                                    $context cart (FluentCart's cart) or order (the order being saved).
	 * @return mixed
	 */
	public static function resolve( $coupons, $codes, $context = array() ) {
		if ( ! class_exists( '\FluentCart\App\Models\Coupon' ) || ! is_object( $coupons ) ) {
			return $coupons;
		}

		$context = (array) $context;
		$cart    = $context['cart'] ?? ( class_exists( '\FluentCart\App\Helpers\CartHelper' ) ? \FluentCart\App\Helpers\CartHelper::getCart() : null );
		$rate    = self::cart_rate( $cart );
		// The order keeps the rate its credit came off at, so the balance later drops by the gross amount.
		if ( isset( $context['order'] ) && is_object( $context['order'] ) && method_exists( $context['order'], 'updateMeta' ) ) {
			$context['order']->updateMeta( self::RATE, $rate );
		}

		$found = array();
		foreach ( $coupons as $coupon ) {
			$found[ strtolower( (string) $coupon->code ) ] = true;
		}

		$others   = count( $found );
		$vouchers = array();
		// "Store credit can pay at most": one cap in cents for all credits of the cart, in the terms of its prices.
		$cap  = Credit::cap();
		$left = $cap < 100 ? (int) round( (float) Credit::limit( self::goods( $cart ) / 100, $cap ) * 100 ) : null;

		foreach ( (array) $codes as $code ) {
			$credit = isset( $found[ strtolower( (string) $code ) ] ) ? null : self::find( $code );

			if ( $credit && $credit['balance'] > 0 && ! $credit['expired'] && ( ! $credit['voucher'] || Fluent_Voucher::usable( $cart ) ) ) {
				// A voucher is a payment, not a discount: it comes in worth 0 (Fluent_Voucher) and is not capped.
				$data   = $credit['voucher'] ? Fluent_Voucher::coupon_data( (string) $code ) : self::coupon_data( $credit, (string) $code, $rate, $left );
				$coupon = new \FluentCart\App\Models\Coupon( $data );

				if ( $credit['voucher'] ) {
					$vouchers[ (string) $code ] = $coupon;
				} else {
					++$others;
					$left = null === $left ? null : max( 0, $left - (int) $data['amount'] );
				}

				$coupons->push( $coupon );
			}
		}

		Fluent_Voucher::settle( $vouchers, $others, isset( $context['cart'] ) ? $cart : null );

		return $coupons;
	}

	/**
	 * The VAT rate FluentCart adds on top of the goods (prices entered without VAT), 0 when prices include
	 * VAT or there is none. Coupons are worked out before VAT and on a new cart before any VAT count, so
	 * FluentCart's own TaxCalculator is asked for the VAT of the undiscounted lines at the customer's country.
	 * shortcut: one rate for the cart; a cart mixing VAT rates gets their weighted average, fine for Bulgarian shops (20% and 9%), revisit if a shop asks.
	 *
	 * @param object|null $cart FluentCart's cart.
	 * @return float
	 */
	public static function cart_rate( $cart ) {
		if ( ! is_object( $cart ) || ! class_exists( '\FluentCart\App\Modules\Tax\TaxCalculator' ) ) {
			return 0.0;
		}

		$lines = array();
		$base  = 0.0;
		foreach ( (array) $cart->cart_data as $item ) {
			$item['discount_total'] = 0;
			$lines[]                = $item;
			$base                  += (float) ( $item['subtotal'] ?? 0 );
		}

		$data    = (array) $cart->checkout_data;
		$form    = (array) ( $data['form_data'] ?? array() );
		$side    = 'yes' === ( $form['ship_to_different'] ?? '' ) ? 'shipping' : 'billing';
		$country = (string) ( $form[ $side . '_country' ] ?? '' );
		$country = '' !== $country ? $country : (string) ( $data['tax_data']['tax_country'] ?? '' );
		// A direct checkout link applies the code before the cart has an address: count with the shop's country.
		if ( '' === $country && class_exists( '\FluentCart\Api\StoreSettings' ) ) {
			$country = (string) ( new \FluentCart\Api\StoreSettings() )->get( 'store_country', '' );
		}

		if ( ! $lines || '' === $country ) {
			return 0.0;
		}

		try {
			$calculator = new \FluentCart\App\Modules\Tax\TaxCalculator(
				$lines,
				array(
					'inclusive' => false,
					'country'   => $country,
					'state'     => (string) ( $form[ $side . '_state' ] ?? '' ),
				)
			);

			return Credit::rate( $calculator->getExclusiveTaxTotal(), $base );
		} catch ( \Throwable $failed ) {
			return 0.0; // No rate: the credit then comes off as entered, as on a shop with prices with VAT.
		}
	}

	/**
	 * The goods of a FluentCart cart before coupons, in cents of the shop currency (line subtotals, as prices
	 * are entered). With FluentCart's multi-currency the lines hold the customer's currency and keep the
	 * shop currency's unit price in other_info.fx_base, which is what the credit balance and the coupon amount are in.
	 *
	 * @param object|null $cart FluentCart's cart.
	 * @return int
	 */
	public static function goods( $cart ) {
		$cents = 0;
		foreach ( is_object( $cart ) ? (array) $cart->cart_data : array() as $item ) {
			$base   = $item['other_info']['fx_base']['unit_price'] ?? null;
			$cents += null === $base ? (int) round( (float) ( $item['subtotal'] ?? 0 ) ) : (int) $base * (int) ( $item['quantity'] ?? 1 );
		}

		return $cents;
	}

	/**
	 * The fields of the virtual coupon: a fixed amount in cents (the net part of the gross balance when
	 * VAT is added on top), last in order, stackable, locked to the credit's email when it has one.
	 * FluentCart matches the code exactly as typed.
	 *
	 * @param array  $credit Credit row.
	 * @param string $code   Code as typed.
	 * @param float  $rate   VAT rate added on top of the goods.
	 * @param int    $limit  The most it may take off in cents (the store credit cap), null for no cap.
	 * @return array
	 */
	public static function coupon_data( $credit, $code, $rate = 0.0, $limit = null ) {
		$cents = (int) round( Credit::net( $credit['balance'], $rate ) * 100 );

		return array(
			'title'      => Credit::label(),
			'code'       => $code,
			'type'       => 'fixed',
			'amount'     => null === $limit ? $cents : min( $cents, max( 0, (int) $limit ) ),
			'status'     => 'active',
			'stackable'  => 'yes',
			'priority'   => 999,
			'conditions' => '' !== $credit['email'] ? array( 'email_restrictions' => $credit['email'] ) : array(),
		);
	}

	/**
	 * Action fluent_cart/order/after_items_calculated (CheckoutApi.php 400): the checkout made the order, with its
	 * applied coupons and, for vouchers, the payments in its meta (Fluent_Voucher::keep_payments, priority 10).
	 * An order made again for a retried payment first gives back what its earlier try took.
	 *
	 * @param array $data FluentCart event data with the order.
	 */
	public static function placed( $data ) {
		$order = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		// The applied coupons were saved a moment ago, after the order object may have read none.
		if ( is_object( $order ) && method_exists( $order, 'load' ) ) {
			$order->load( 'appliedCoupons' );
		}

		self::give_back( $data );
		self::spend( $data );
	}

	/**
	 * Filter fluent_cart/coupon/can_use_coupon: neither a store credit nor a voucher pays for a voucher.
	 *
	 * @param mixed $can  True so far.
	 * @param array $data coupon, cart and cart_items.
	 * @return mixed
	 */
	public static function refuse_when_buying( $can, $data ) {
		$coupon = is_array( $data ) ? ( $data['coupon'] ?? null ) : null;
		$items  = is_array( $data ) ? ( $data['cart_items'] ?? array() ) : array();

		if ( true === $can && is_object( $coupon ) && empty( $coupon->id ) && self::find( (string) $coupon->code ) && Fluent_Voucher::buys_voucher( (array) $items ) ) {
			return new \WP_Error( 'nashenski_buying_voucher', Voucher::buying_message() );
		}

		return $can;
	}

	/**
	 * Takes the used credit off the balances, once per order: offline payments when placed, others when paid.   *
	 *
	 * @param array $data FluentCart event data with the order.
	 */
	public static function spend( $data ) {
		$order = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! is_object( $order ) || ! method_exists( $order, 'getMeta' ) || $order->getMeta( self::SPENT ) ) {
			return;
		}

		$spent = array();
		$rate  = (float) $order->getMeta( self::RATE, 0 );
		$uses  = array();

		foreach ( self::applied( $order ) as $row ) {
			$credit = self::find( $row['code'] );

			// A voucher's applied row is worth 0: what it paid is kept on the order (Voucher::MAP).
			if ( $credit && ! $credit['voucher'] ) {
				$uses[] = array( $credit, round( $row['cents'] / 100 * ( 1 + $rate ), 2 ) );
			}
		}

		foreach ( Fluent_Voucher::paid( $order ) as $code => $amount ) {
			$credit = self::find( $code );

			if ( $credit ) {
				$uses[] = array( $credit, $amount );
			}
		}

		foreach ( $uses as list( $credit, $want ) ) {
			$used = min( $credit['balance'], $want );
			$left = Credit::spend( $credit['balance'], $used );

			update_post_meta( $credit['id'], self::BALANCE, $left );
			if ( $left <= 0 && Credit::delete_used() ) {
				wp_trash_post( $credit['id'] );
			}

			$spent[ $credit['code'] ] = array(
				'id'   => $credit['id'],
				'used' => $used,
			);
			/* translators: 1: the shop's name for store credit, 2: code, 3: amount used, 4: amount left */
			self::log( $order, sprintf( __( '%1$s %2$s: %3$s used, %4$s left.', 'nashenski-commerce' ), Credit::label(), $credit['code'], self::money( $used ), self::money( $left ) ) );
		}

		if ( $spent ) {
			$order->updateMeta( self::SPENT, $spent );
		}
	}

	/**
	 * Gives the used credit back, once.
	 *
	 * @param array $data FluentCart event data with the order.
	 */
	public static function give_back( $data ) {
		$order = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$spent = is_object( $order ) && method_exists( $order, 'getMeta' ) ? $order->getMeta( self::SPENT ) : array();

		if ( ! is_array( $spent ) || ! $spent ) {
			return;
		}

		foreach ( $spent as $code => $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( self::TYPE !== get_post_type( $id ) ) {
				continue;
			}
			// A voucher whose selling order was cancelled or refunded stays at 0: that order took its money back.
			if ( Voucher::is_closed( (int) get_post_meta( $id, Voucher::META, true ), true ) ) {
				update_post_meta( $id, self::BALANCE, 0 );
				/* translators: %s: voucher code */
				self::log( $order, sprintf( __( 'Voucher %s was not given back: the order that sold it was cancelled or refunded.', 'nashenski-commerce' ), strtoupper( $code ) ) );
				continue;
			}

			if ( 'trash' === get_post_status( $id ) ) {
				wp_untrash_post( $id );
				wp_publish_post( $id );
			}

			$left = Credit::give_back( get_post_meta( $id, self::BALANCE, true ), $row['used'] ?? 0 );
			update_post_meta( $id, self::BALANCE, $left );
			/* translators: 1: the shop's name for store credit, 2: code, 3: amount given back, 4: balance now */
			self::log( $order, sprintf( __( '%1$s %2$s: %3$s given back, balance %4$s.', 'nashenski-commerce' ), Credit::label(), $code, self::money( $row['used'] ?? 0 ), self::money( $left ) ) );
		}

		$order->updateMeta( self::SPENT, array() );
	}

	/**
	 * The order's coupons that FluentCart saved without a coupon id (virtual ones).
	 *
	 * @param object $order FluentCart order.
	 * @return array Rows: code, cents.
	 */
	public static function applied( $order ) {
		$rows            = array();
		$applied_coupons = $order->getRelationValue( 'appliedCoupons' );

		// A FluentCart collection is iterable; casting it to an array would give its properties instead.
		foreach ( is_iterable( $applied_coupons ) ? $applied_coupons : array() as $applied ) {
			if ( empty( $applied->coupon_id ) && '' !== (string) $applied->code ) {
				$rows[] = array(
					'code'  => (string) $applied->code,
					'cents' => (int) round( (float) $applied->amount ),
				);
			}
		}

		return $rows;
	}

	/**
	 * FluentCart customer portal menu: a page with the customer's credit. A plain link (not a portal route),
	 * so the page loads through the custom endpoint below.
	 *
	 * @param array $items Menu items.
	 * @param array $args  base_url.
	 * @return array
	 */
	public static function portal_menu( $items, $args ) {
		$items                 = is_array( $items ) ? $items : array();
		$items[ self::PORTAL ] = array(
			'label' => Credit::label(),
			'link'  => (string) ( ( (array) $args )['base_url'] ?? '' ) . self::PORTAL,
		);

		return $items;
	}

	/**
	 * The portal page of the customer's credit.
	 *
	 * @param array $endpoints Custom endpoints.
	 * @return array
	 */
	public static function portal_endpoint( $endpoints ) {
		$endpoints                 = is_array( $endpoints ) ? $endpoints : array();
		$endpoints[ self::PORTAL ] = array( 'render_callback' => array( __CLASS__, 'portal_page' ) );

		return $endpoints;
	}

	/**
	 * The credit a customer can spend: what is locked to the signed-in user's email and their FluentCart
	 * customer email, and the vouchers their own orders made (Fluent_Voucher::bought_by(); a voucher is not
	 * locked to an email). One row per credit, with a balance and not expired.
	 *
	 * @param string[] $emails      Emails of the customer.
	 * @param int      $customer_id FluentCart customer id, 0 for none.
	 * @return array[] Rows as row(), by id.
	 */
	public static function portal_rows( array $emails, $customer_id ) {
		$all = array();

		foreach ( array_unique( array_filter( array_map( 'strtolower', $emails ) ) ) as $email ) {
			$all = array_merge( $all, self::for_email( $email ) );
		}

		$rows = array();

		foreach ( array_merge( $all, Fluent_Voucher::bought_by( $customer_id ) ) as $row ) {
			if ( $row['balance'] > 0 && ! $row['expired'] ) {
				$rows[ $row['id'] ] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Prints the customer's credit with a balance, vouchers included.
	 */
	public static function portal_page() {
		$emails   = array( wp_get_current_user()->user_email );
		$customer = null;
		if ( class_exists( '\FluentCart\Api\Resource\CustomerResource' ) ) {
			$customer = \FluentCart\Api\Resource\CustomerResource::getCurrentCustomer();
			$emails[] = $customer ? (string) $customer->email : '';
		}

		$customer_id = $customer ? (int) $customer->id : 0;
		$rows        = self::portal_rows( $emails, $customer_id );

		echo '<div class="nashenski-credit-portal"><h3>' . esc_html( Credit::label() ) . '</h3>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'You have no store credit.', 'nashenski-commerce' ) . '</p>';
		} else {
			echo '<table class="nashenski-credit"><thead><tr><th>' . esc_html__( 'Code', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Balance', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Valid until', 'nashenski-commerce' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td><code>' . esc_html( $row['code'] ) . '</code></td><td>' . esc_html( self::money( $row['balance'] ) ) . '</td><td>' . esc_html( '' !== $row['expires'] ? $row['expires'] : __( 'No end date', 'nashenski-commerce' ) ) . '</td></tr>';
			}
			echo '</tbody></table><p>' . esc_html__( 'Type the code at checkout. What an order does not use stays for the next one.', 'nashenski-commerce' ) . '</p>';
		}
		self::portal_downloads( $customer_id );
		echo '</div>';
	}

	/**
	 * The voucher PDFs of the customer's own orders, as My Account > Downloads lists them on WooCommerce: what was bought,
	 * the order and its date, the end date, and the secure download link (Voucher::pdf_entry()).
	 *
	 * @param int $customer_id FluentCart customer id, 0 for none.
	 */
	private static function portal_downloads( $customer_id ) {
		$entries = Fluent_Voucher::pdf_entries( $customer_id );

		if ( ! $entries ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Voucher PDFs', 'nashenski-commerce' ) . '</h4><table class="nashenski-credit nashenski-voucher-pdfs"><thead><tr><th>' . esc_html__( 'Vouchers', 'nashenski-commerce' ) . '</th><th>' . esc_html_x( 'Order', 'a store order', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Date', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Valid until', 'nashenski-commerce' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			echo '<tr><td>' . esc_html( $entry['name'] ) . '</td><td>' . esc_html( $entry['order'] ) . '</td><td>' . esc_html( $entry['date'] ) . '</td><td>' . esc_html( '' !== $entry['when'] ? $entry['when'] : __( 'No end date', 'nashenski-commerce' ) ) . '</td><td><a target="_blank" class="nashenski-ui button nashenski-docs__button" href="' . esc_url( $entry['url'] ) . '">' . esc_html__( 'Download the vouchers', 'nashenski-commerce' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * FluentCart order screen: give store credit instead of a refund, or the credit already given. Not
	 * offered on an order that sold vouchers (Fluent_Voucher::sells()). FluentCart draws the widget with innerHTML, so a plain form posts to admin-post.php.
	 *
	 * @param mixed $widgets Widgets.
	 * @param array $data    order_id and order (FluentCart's order).
	 * @return array
	 */
	public static function order_widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$order   = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! is_object( $order ) || ! method_exists( $order, 'getMeta' ) || ! current_user_can( Shops::capability() ) ) {
			return $widgets;
		}

		$given = (string) $order->getMeta( self::GIVEN, '' );
		$left  = self::refundable( $order );

		if ( '' !== $given ) {
			/* translators: 1: the shop's name for store credit, 2: code */
			$content = '<p>' . esc_html( sprintf( __( '%1$s %2$s was given instead of a refund.', 'nashenski-commerce' ), Credit::label(), $given ) ) . '</p>';
		} elseif ( $left <= 0 || Fluent_Voucher::sells( (int) $order->id ) ) {
			// An order that sold vouchers: a credit beside them would pay twice, the vouchers stay valid.
			return $widgets;
		} else {
			$content = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="' . esc_attr( self::REFUND ) . '">'
				. '<input type="hidden" name="nashenski_credit_order" value="' . esc_attr( (string) $order->id ) . '">'
				. wp_nonce_field( self::REFUND, '_wpnonce', true, false )
				/* translators: %s: amount */
				. '<p>' . esc_html( sprintf( __( 'Makes a code for %s, locked to the customer\'s email. The order keeps its status.', 'nashenski-commerce' ), self::money( $left ) ) ) . '</p>'
				/* translators: %s: the shop's name for store credit */
				. '<p><button type="submit" class="el-button el-button--small">' . esc_html( sprintf( __( 'Give %s instead of a refund', 'nashenski-commerce' ), Credit::label_lower() ) ) . '</button></p></form>';
		}

		$widgets[] = array(
			'type'    => 'html',
			'title'   => Credit::label(),
			'content' => $content,
		);

		return $widgets;
	}

	/**
	 * What the customer paid for a FluentCart order and has not had back, in money.
	 *
	 * @param object $order FluentCart order.
	 * @return float
	 */
	public static function refundable( $order ) {
		return round( max( 0, (int) $order->total_paid - (int) $order->total_refund ) / 100, 2 );
	}

	/**
	 * The widget's button: a credit for what was paid and not refunded, locked to the customer's email.
	 */
	public static function credit_instead_of_refund() {
		if ( ! current_user_can( Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ) );
		}
		check_admin_referer( self::REFUND );

		$order_id = isset( $_POST['nashenski_credit_order'] ) ? absint( $_POST['nashenski_credit_order'] ) : 0;

		$order = class_exists( '\FluentCart\App\Models\Order' ) ? \FluentCart\App\Models\Order::find( $order_id ) : null;
		$back  = admin_url( 'admin.php?page=fluent-cart#/orders/' . $order_id . '/view' );

		if ( ! $order || '' !== (string) $order->getMeta( self::GIVEN, '' ) ) {
			wp_safe_redirect( $back );
			exit;
		}

		if ( Fluent_Voucher::sells( (int) $order->id ) ) {
			self::log( $order, __( 'No store credit made: this order sold vouchers, and they stay valid. Refund the order instead; a full refund sets what is left on its vouchers to 0.', 'nashenski-commerce' ) );
			wp_safe_redirect( $back );
			exit;
		}

		$amount = self::refundable( $order );
		$email  = $order->customer ? (string) $order->customer->email : '';

		if ( $amount <= 0 || ! is_email( $email ) ) {
			self::log( $order, __( 'No store credit made: the order has no amount left to refund or no customer email.', 'nashenski-commerce' ) );
			wp_safe_redirect( $back );
			exit;
		}

		$code   = self::create( $amount, $email );
		$credit = self::find( $code );
		if ( $credit ) {
			update_post_meta( $credit['id'], Credit::FROM, (string) $order->id );
		}
		$order->updateMeta( self::GIVEN, $code );
		/* translators: 1: the shop's name for store credit, 2: code, 3: amount, 4: email */
		self::log( $order, sprintf( __( '%1$s %2$s made for %3$s, for %4$s. Send the customer the code.', 'nashenski-commerce' ), Credit::label(), $code, self::money( $amount ), $email ) );
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * A new FluentCart credit with a unique code.
	 *
	 * @param float  $amount  Balance.
	 * @param string $email   Customer email; '' for none (a voucher works for whoever holds it).
	 * @param string $expires Last day, Y-m-d, '' for no end date.
	 * @param string $prefix  Letters at the start of the code.
	 * @return string Code.
	 */
	public static function create( $amount, $email, $expires = '', $prefix = 'CR' ) {
		do {
			$code = Credit::new_code( $prefix );
		} while ( self::find( $code ) );

		$id = wp_insert_post(
			array(
				'post_type'   => self::TYPE,
				'post_status' => 'publish',
				'post_title'  => $code,
			)
		);
		update_post_meta( $id, self::BALANCE, $amount );
		update_post_meta( $id, self::ORIGINAL, $amount );
		update_post_meta( $id, self::EMAIL, $email );
		update_post_meta( $id, self::EXPIRES, $expires );

		return $code;
	}

	/**
	 * The edit box: balance, email, end date.
	 */
	public static function add_box() {
		add_meta_box( 'nashenski-credit', Credit::label(), array( __CLASS__, 'box' ), self::TYPE, 'normal', 'high' );
	}

	/**
	 * Prints the edit box.
	 *
	 * @param \WP_Post $post Credit.
	 */
	public static function box( $post ) {
		$row      = self::row( $post->ID );
		$original = get_post_meta( $post->ID, self::ORIGINAL, true );

		wp_nonce_field( self::NONCE, self::NONCE );
		echo '<p><label>' . esc_html__( 'Balance', 'nashenski-commerce' ) . '<br><input type="number" step="0.01" min="0" name="nashenski_credit_balance" value="' . esc_attr( $row['balance'] ) . '"></label>';
		if ( '' !== (string) $original ) {
			/* translators: %s: amount the store credit started with */
			echo ' ' . esc_html( sprintf( __( 'Started at %s.', 'nashenski-commerce' ), self::money( $original ) ) );
		}
		echo '</p><p><label>' . esc_html__( 'Customer email', 'nashenski-commerce' ) . '<br><input type="email" class="regular-text" name="nashenski_credit_email" value="' . esc_attr( $row['email'] ) . '"></label><br><span class="description">' . esc_html__( 'Only this customer can use the code. Leave empty and anyone with the code can.', 'nashenski-commerce' ) . '</span></p>';
		echo '<p><label>' . esc_html__( 'Valid until', 'nashenski-commerce' ) . '<br><input type="date" name="nashenski_credit_expires" value="' . esc_attr( $row['expires'] ) . '"></label></p>';
		echo '<p class="description">' . esc_html__( 'The title is the code the customer types at checkout. Each placed order takes off what it used; a cancelled or refunded order gives it back.', 'nashenski-commerce' ) . '</p>';
	}

	/**
	 * Saves the edit box.
	 *
	 * @param int $post_id Credit.
	 */
	public static function save_box( $post_id ) {
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) ) {
			return;
		}

		if ( ! current_user_can( Shops::capability() ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$balance = round( max( 0.0, (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['nashenski_credit_balance'] ?? '0' ) ) ) ), 2 );
		$email   = sanitize_email( wp_unslash( $_POST['nashenski_credit_email'] ?? '' ) );
		$expires = sanitize_text_field( wp_unslash( $_POST['nashenski_credit_expires'] ?? '' ) );

		update_post_meta( $post_id, self::BALANCE, $balance );
		update_post_meta( $post_id, self::EMAIL, is_email( $email ) ? $email : '' );
		update_post_meta( $post_id, self::EXPIRES, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires ) ? $expires : '' );
		if ( '' === (string) get_post_meta( $post_id, self::ORIGINAL, true ) ) {
			update_post_meta( $post_id, self::ORIGINAL, $balance );
		}
	}

	/**
	 * "Code" in the title field of a credit.
	 *
	 * @param string   $text Placeholder.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function title_placeholder( $text, $post ) {
		return self::TYPE === $post->post_type ? __( 'Code', 'nashenski-commerce' ) : $text;
	}

	/**
	 * List columns.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ) {
		return array(
			'cb'                => $columns['cb'] ?? '',
			'title'             => __( 'Code', 'nashenski-commerce' ),
			'nashenski_balance' => __( 'Balance', 'nashenski-commerce' ),
			'nashenski_email'   => __( 'Customer email', 'nashenski-commerce' ),
			'nashenski_expires' => __( 'Valid until', 'nashenski-commerce' ),
		);
	}

	/**
	 * One list cell.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Credit.
	 */
	public static function column( $column, $post_id ) {
		$row = self::row( $post_id );

		if ( 'nashenski_balance' === $column ) {
			echo esc_html( self::money( $row['balance'] ) );
		} elseif ( 'nashenski_email' === $column ) {
			echo esc_html( $row['email'] );
		} elseif ( 'nashenski_expires' === $column ) {
			echo esc_html( $row['expires'] );
		}
	}

	/**
	 * The credits of an email address.
	 *
	 * @param string $email Email address.
	 * @return array Rows as row().
	 */
	public static function for_email( $email ) {
		if ( ! is_email( $email ) || ! post_type_exists( self::TYPE ) ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'      => self::TYPE,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 100,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- privacy requests only.
				'meta_key'       => self::EMAIL,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- privacy requests only.
				'meta_value'     => $email,
			)
		);

		return array_map( array( __CLASS__, 'row' ), $ids );
	}

	/**
	 * Erases the email of a credit; the credit goes to the trash so it never becomes a code anyone could use.
	 *
	 * @param int $id Credit.
	 */
	public static function forget( $id ) {
		update_post_meta( $id, self::EMAIL, '' );
		wp_trash_post( $id );
	}

	/**
	 * A note in the order's activity.
	 *
	 * @param object $order FluentCart order.
	 * @param string $text  Note.
	 */
	private static function log( $order, $text ) {
		if ( method_exists( $order, 'addLog' ) ) {
			$order->addLog( Credit::label(), $text, 'info' );
		}
	}

	/**
	 * Plain-text money in the shop currency.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		return \Nashenski\Store\Shop::price( (float) $amount, \Nashenski\Store\Shop::currency() );
	}
}
