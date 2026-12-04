<?php
/**
 * Restrictions of promo coupons on WooCommerce (docs/plans/coupons.md, C5a).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Checkout\Field_Editor;
use Nashenski\Checkout\Pickers;
use Nashenski\Core\Cart;
use Nashenski\Core\Commerce;
use Nashenski\Core\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Rules of a promo coupon: payment and shipping method, user role, earlier orders, excluded emails,
 * combining with other coupons, the address, and the products (attributes, taxonomy rows, quantity). A
 * "Restrictions" panel in the coupon's Usage restriction tab saves them as the coupon meta
 * `_nashenski_rules`; `Rules` holds the checks. A store credit or a voucher is never touched. A coupon is
 * refused while the cart is worked out (WooCommerce then removes it and says why) and again when the order
 * is placed, where a wrong payment or shipping method refuses the order instead of dropping the coupon
 * quietly. The product rules also drop the lines that do not fit from the discount, for every coupon type.
 */
class Woo_Rules {

	/**
	 * Start of the names of the form fields.
	 */
	const FIELD = 'nashenski_rule_';

	/**
	 * The most terms listed for one taxonomy in the panel (a chosen term beyond it stays listed).
	 */
	const TERM_LIMIT = 500;

	/**
	 * The delivery types of each courier method (the Delivery option of its shipping zone setting).
	 */
	const TYPES = array(
		'econt'  => array( 'office', 'automat', 'address' ),
		'speedy' => array( 'office', 'automat', 'address' ),
		'boxnow' => array( 'apm' ),
		'pigeon' => array( 'office', 'locker', 'address' ),
	);

	/**
	 * Why a coupon was refused last, by coupon code: WooCommerce removes it with a general sentence, this adds the reason.
	 *
	 * @var string[]
	 */
	private static $reasons = array();

	/**
	 * Earlier paid orders found in this request, by customer.
	 *
	 * @var int[]
	 */
	private static $counts = array();

	/**
	 * Hooks in when the coupon module runs.
	 */
	public function __construct() {
		if ( ! Credit::enabled() ) {
			return;
		}

		add_action( 'woocommerce_coupon_options_usage_restriction', array( __CLASS__, 'panel' ), 20, 2 );
		add_action( 'woocommerce_coupon_options_save', array( __CLASS__, 'save' ), 20, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'is_valid' ), 20, 3 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( __CLASS__, 'items_to_apply' ), 20, 2 );
		add_filter( 'woocommerce_coupon_error', array( __CLASS__, 'removed_reason' ), 10, 3 );
		// An array callback of this class, so the block checkout runs it too (Block_Checkout).
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_placing' ), 30, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'refresh_on_payment' ), 30 );
	}

	/**
	 * Whether a coupon is a promo coupon: not a store credit and not a voucher.
	 *
	 * @param mixed $coupon Coupon.
	 * @return bool
	 */
	public static function is_promo( $coupon ) {
		return $coupon instanceof \WC_Coupon && ! Woo_Credit::is_credit( $coupon ) && ! Woo_Voucher::is_voucher( $coupon );
	}

	/**
	 * The rules of a coupon.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return array
	 */
	public static function rules_of( $coupon ) {
		return Rules::clean( $coupon->get_meta( Rules::META ), $coupon->get_id() );
	}

	// ---------- Checking ----------

	/**
	 * With the coupon module off (or Smart Coupons active) the rules are not hooked, so a coupon that carries
	 * rules is refused: left alone it would work for everyone (a "new customers only" coupon for old ones).
	 * Registered by Credit::start(), so it runs when the module does not; like Woo_Credit::refuse_when_off().
	 *
	 * @param bool       $valid  Valid so far.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 * @throws \Exception When the module is off; WooCommerce shows the message.
	 */
	public static function refuse_when_off( $valid, $coupon ) {
		if ( $valid && ! Credit::enabled() && self::is_promo( $coupon ) && Rules::carries( self::rules_of( $coupon ) ) ) {
			throw new \Exception( esc_html__( 'This coupon has restrictions that are switched off in this shop.', 'nashenski-commerce' ), 100 );
		}

		return $valid;
	}

	/**
	 * Cart rules while the cart (or, on the order screen, the order) is worked out.
	 *
	 * @param bool          $valid     Valid so far.
	 * @param \WC_Coupon    $coupon    Coupon.
	 * @param \WC_Discounts $discounts What the coupon is applied to.
	 * @return bool
	 * @throws \Exception When a rule refuses the coupon; WooCommerce shows the message.
	 */
	public static function is_valid( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! self::is_promo( $coupon ) ) {
			return $valid;
		}

		$holder = $discounts instanceof \WC_Discounts ? $discounts->get_object() : ( function_exists( 'WC' ) ? WC()->cart : null );

		if ( ! $holder instanceof \WC_Cart && ! $holder instanceof \WC_Abstract_Order ) {
			return $valid;
		}

		$rules  = self::rules_of( $coupon );
		$reason = $rules ? Rules::check( $rules, self::context( $rules, $holder, array(), $coupon, $discounts ), false ) : '';
		$text   = '' !== $reason ? Rules::message( $reason, $rules ) : self::combining( $coupon, $rules, $holder );
		$text   = '' !== $text ? $text : Woo_Fixed_Over::refusal( $coupon, $rules, $holder );

		if ( '' === $text ) {
			unset( self::$reasons[ $coupon->get_code() ] );
			return $valid;
		}

		self::$reasons[ $coupon->get_code() ] = $text;
		throw new \Exception( esc_html( $text ), 100 );
	}

	/**
	 * The lines the discount reaches. WooCommerce gives a fixed cart coupon every line and a product type coupon
	 * (percent, fixed product) the lines that fit its own product fields; the attribute and term rules drop the rest,
	 * for both. A line without a product (a deleted one on the order screen) has no terms, so it fits an exclude only.
	 *
	 * @param array      $items  Lines (the items of WC_Discounts).
	 * @param \WC_Coupon $coupon Coupon.
	 * @return array
	 */
	public static function items_to_apply( $items, $coupon ) {
		if ( ! is_array( $items ) || ! $items || ! self::is_promo( $coupon ) ) {
			return $items;
		}

		$rules = self::rules_of( $coupon );

		if ( ! Rules::has_product_rules( $rules ) ) {
			return $items;
		}

		$taxonomies = Rules::taxonomies( $rules );

		return array_values(
			array_filter(
				$items,
				static function ( $item ) use ( $rules, $taxonomies ) {
					return Rules::line_ok( $rules, self::line( $item->product, $item->quantity, $item->object, $rules, $taxonomies ) );
				}
			)
		);
	}

	/**
	 * The sentence of a refusal when two coupons cannot be together: the coupon being checked is the later one,
	 * so it is the one refused (the coupons applied before it stay).
	 *
	 * @param \WC_Coupon                  $coupon Coupon.
	 * @param array                       $rules  Its rules.
	 * @param \WC_Cart|\WC_Abstract_Order $holder Cart or order.
	 * @return string '' when it can stay.
	 */
	private static function combining( $coupon, array $rules, $holder ) {
		$codes = $holder instanceof \WC_Cart ? $holder->get_applied_coupons() : $holder->get_coupon_codes();
		$at    = array_search( $coupon->get_code(), $codes, true );
		$codes = false === $at ? $codes : array_slice( $codes, 0, $at );

		foreach ( $codes as $code ) {
			$other = new \WC_Coupon( $code );

			if ( $other->get_id() && $other->get_id() !== $coupon->get_id() && self::is_promo( $other ) && Rules::conflict( $coupon->get_id(), $rules, $other->get_id(), self::rules_of( $other ) ) ) {
				/* translators: 1: coupon code, 2: the code of the coupon already in the order */
				return sprintf( __( 'The coupon %1$s cannot be used together with %2$s.', 'nashenski-commerce' ), $coupon->get_code(), $other->get_code() );
			}
		}

		return '';
	}

	/**
	 * WooCommerce removes a coupon that stopped being valid with one general sentence; ours adds why.
	 *
	 * @param string     $error Message.
	 * @param int        $code  Error code.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string
	 */
	public static function removed_reason( $error, $code, $coupon = null ) {
		if ( \WC_Coupon::E_WC_COUPON_INVALID_REMOVED === (int) $code && $coupon instanceof \WC_Coupon && isset( self::$reasons[ $coupon->get_code() ] ) ) {
			/* translators: 1: coupon code, 2: why the coupon does not work */
			return esc_html( sprintf( __( 'The coupon "%1$s" was removed. %2$s', 'nashenski-commerce' ), $coupon->get_code(), self::$reasons[ $coupon->get_code() ] ) );
		}

		return $error;
	}

	/**
	 * Order placing, classic and block checkout (Block_Checkout runs this callback too): the rules once more with
	 * what the customer posted, and the address must match. A refusal stops the order with its sentence.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function validate_placing( $data, $errors ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		foreach ( WC()->cart->get_coupons() as $coupon ) {
			$rules = self::is_promo( $coupon ) ? self::rules_of( $coupon ) : array();
			$text  = $rules ? Rules::message( Rules::check( $rules, self::context( $rules, WC()->cart, (array) $data, $coupon ), true ), $rules ) : '';

			if ( '' !== $text ) {
				$errors->add( 'nashenski_coupon_rules', esc_html( $text ) );
			}
		}
	}

	/**
	 * The values the rules of one coupon ask for, from the cart or order and, when the order is placed, what was posted.
	 *
	 * @param array                       $rules  Rules (only the values they need are collected).
	 * @param \WC_Cart|\WC_Abstract_Order $holder Cart, or the order on the order screen.
	 * @param array                       $data   Posted checkout data.
	 * @param \WC_Coupon|null             $coupon    The coupon the rules belong to.
	 * @param \WC_Discounts|null          $discounts What the coupon is applied to, when WooCommerce is working it out.
	 * @return array
	 */
	private static function context( array $rules, $holder, array $data = array(), $coupon = null, $discounts = null ) {
		$order = $holder instanceof \WC_Abstract_Order ? $holder : null;
		$wc    = function_exists( 'WC' ) ? WC() : null;
		$ctx   = array();

		if ( isset( $rules['payment'] ) ) {
			$session        = $wc && $wc->session ? $wc->session->get( 'chosen_payment_method' ) : '';
			$ctx['payment'] = (string) ( $data['payment_method'] ?? ( $order ? $order->get_payment_method() : $session ) );
		}
		if ( isset( $rules['shipping'] ) ) {
			$ctx['shipping'] = self::shipping_choices( $order, $data );
		}

		$user_id = $order ? (int) $order->get_user_id() : get_current_user_id();
		if ( isset( $rules['roles'] ) || isset( $rules['roles_not'] ) ) {
			$user         = $user_id ? get_userdata( $user_id ) : false;
			$ctx['roles'] = $user ? array_values( (array) $user->roles ) : array( Rules::GUEST );
		}

		$email = self::email( $order, $data );
		if ( isset( $rules['emails_not'] ) ) {
			$ctx['email'] = $email;
		}
		if ( ! empty( $rules['new_only'] ) || isset( $rules['orders_op'] ) ) {
			$stop          = max( isset( $rules['orders_op'] ) ? (int) $rules['orders_n'] + 1 : 0, 1 );
			$ctx['orders'] = static function () use ( $user_id, $email, $stop, $order ) {
				return self::paid_orders( $user_id, $email, $stop, $order ? $order->get_id() : 0 );
			};
		}

		if ( isset( $rules['towns'] ) || isset( $rules['postcodes'] ) ) {
			$kind = $rules['where'] ?? 'billing';
			$town = self::address( $kind, 'city', $order, $data );
			$code = self::address( $kind, 'postcode', $order, $data );

			// No delivery address (a cart of virtual goods posts none, the block checkout sends it empty): the billing one.
			if ( 'shipping' === $kind && '' === trim( $town . $code ) ) {
				$town = self::address( 'billing', 'city', $order, $data );
				$code = self::address( 'billing', 'postcode', $order, $data );
			}

			$ctx['town']     = $town;
			$ctx['postcode'] = $code;
		}

		if ( Rules::has_product_rules( $rules ) || isset( $rules['qty_in'] ) ) {
			$ctx['lines'] = static function () use ( $rules, $holder, $coupon, $discounts ) {
				return self::lines( $rules, $coupon, $discounts instanceof \WC_Discounts ? $discounts : new \WC_Discounts( $holder ) );
			};
		}

		return $ctx;
	}

	/**
	 * The lines of the cart or order, each with what the product rules ask about it and whether WooCommerce itself
	 * would discount it (as in WC_Discounts::get_items_to_apply_coupon(): something left to discount, and a line that
	 * fits the coupon's own product fields or a cart type coupon), so a coupon is not accepted and then gives nothing.
	 *
	 * @param array         $rules     Rules.
	 * @param \WC_Coupon    $coupon    The coupon.
	 * @param \WC_Discounts $discounts The lines of the cart or order and what earlier coupons took.
	 * @return array[]
	 */
	private static function lines( array $rules, $coupon, $discounts ) {
		$taxonomies = Rules::taxonomies( $rules );
		$lines      = array();

		foreach ( $discounts->get_items_to_validate() as $item ) {
			$line             = self::line( $item->product, $item->quantity, $item->object, $rules, $taxonomies );
			$line['eligible'] = $item->quantity > 0 && 0 !== $discounts->get_discounted_price_in_cents( $item ) && ( $coupon->is_valid_for_product( $item->product, $item->object ) || $coupon->is_valid_for_cart() );
			$lines[]          = $line;
		}

		return $lines;
	}

	/**
	 * One line for the product rules: its quantity, its term refs of the taxonomies the rules name, and for a
	 * quantity of chosen products or categories the product and parent ids and the product's categories.
	 *
	 * @param \WC_Product|mixed $product    The line's product (false when it is gone).
	 * @param int|float         $quantity   Quantity.
	 * @param array|object      $entry     The cart item, or the order item.
	 * @param array             $rules      Rules.
	 * @param string[]          $taxonomies The taxonomies the rules name.
	 * @return array
	 */
	private static function line( $product, $quantity, $entry, array $rules, array $taxonomies ) {
		$line = array(
			'qty'  => (float) $quantity,
			'refs' => array(),
			'ids'  => array(),
			'cats' => array(),
		);

		if ( ! $product instanceof \WC_Product ) {
			return $line;
		}

		$parent = (int) $product->get_parent_id();

		foreach ( $taxonomies as $taxonomy ) {
			foreach ( self::term_ids( $product, $taxonomy, $entry ) as $term_id ) {
				$line['refs'][] = $taxonomy . ':' . $term_id;
			}
		}
		if ( ! empty( $rules['qty_products'] ) ) {
			$line['ids'] = array( (int) $product->get_id(), $parent );
		}
		if ( ! empty( $rules['qty_cats'] ) ) {
			$line['cats'] = wc_get_product_cat_ids( $parent ? $parent : $product->get_id() );
		}

		return $line;
	}

	/**
	 * The ids of the terms a line has in a taxonomy. A variation has its parent's terms, except in the shipping
	 * class (its own, WooCommerce gives it the parent's when it has none) and in an attribute it fixes: there it
	 * has the one value it was made for, or for "any" the one the customer chose. Categories include the parents.
	 * WooCommerce keeps a variation's attributes under sanitize_title( taxonomy ), so a Cyrillic attribute name is
	 * percent-encoded there, in the cart item (attribute_ in front) and in the order item's meta.
	 *
	 * @param \WC_Product  $product  The line's product.
	 * @param string       $taxonomy Taxonomy name.
	 * @param array|object $entry    The cart item, or the order item.
	 * @return int[]
	 */
	private static function term_ids( $product, $taxonomy, $entry ) {
		$parent = (int) $product->get_parent_id();
		$base   = $parent ? $parent : (int) $product->get_id();

		if ( 'product_shipping_class' === $taxonomy ) {
			$class = (int) $product->get_shipping_class_id();

			return $class ? array( $class ) : array();
		}
		if ( 'product_cat' === $taxonomy ) {
			return array_map( 'intval', wc_get_product_cat_ids( $base ) );
		}

		if ( $parent && taxonomy_is_product_attribute( $taxonomy ) ) {
			$key  = sanitize_title( $taxonomy );
			$slug = (string) ( $product->get_attributes()[ $key ] ?? '' );

			if ( '' === $slug ) {
				$slug = is_array( $entry ) ? (string) ( $entry['variation'][ wc_variation_attribute_name( $taxonomy ) ] ?? '' ) : ( is_object( $entry ) ? (string) $entry->get_meta( $key ) : '' );
			}
			if ( '' !== $slug ) {
				$term = get_term_by( 'slug', $slug, $taxonomy );

				return $term instanceof \WP_Term ? array( (int) $term->term_id ) : array();
			}
		}

		return array_map( 'intval', wc_get_product_term_ids( $base, $taxonomy ) );
	}

	/**
	 * The chosen shipping methods as lists of keys: the method id, and for a courier method also the
	 * method id with its delivery type (nashenski_econt:office).
	 *
	 * @param \WC_Abstract_Order|null $order Order on the order screen, or null for the cart.
	 * @param array                   $data  Posted checkout data.
	 * @return array|null Null when a courier choice cannot be read yet.
	 */
	private static function shipping_choices( $order, array $data ) {
		$choices = array();

		if ( $order ) {
			foreach ( $order->get_shipping_methods() as $item ) {
				$choices[] = self::method_keys( (string) $item->get_method_id(), (string) $item->get_meta( '_nashenski_delivery' ) );
			}

			return $choices;
		}

		$wc     = function_exists( 'WC' ) ? WC() : null;
		$chosen = isset( $data['shipping_method'] ) ? (array) $data['shipping_method'] : (array) ( $wc && $wc->session ? $wc->session->get( 'chosen_shipping_methods' ) : array() );

		foreach ( $chosen as $key => $rate_id ) {
			$method_id = (string) strtok( (string) $rate_id, ':' );
			$type      = '';

			if ( Pickers::courier_of( $method_id ) ) {
				$rate = Cart::chosen_rate( $key, $rate_id );

				if ( ! $rate ) {
					return null;
				}

				$type = Pickers::type_of( $rate );
			}

			$choices[] = self::method_keys( $method_id, $type );
		}

		return $choices;
	}

	/**
	 * Keys a shipping method answers to: its id, and for a courier the id with the delivery type.
	 *
	 * @param string $method_id Method id.
	 * @param string $type      Delivery type of a courier method.
	 * @return string[]
	 */
	private static function method_keys( $method_id, $type ) {
		$courier = Pickers::courier_of( $method_id );
		$keys    = array( $method_id );

		// A line without a delivery type is an office, as Pickers::type_of() reads a rate.
		if ( $courier ) {
			$keys[] = $method_id . ':' . ( 'boxnow' === $courier ? 'apm' : ( '' !== $type ? $type : 'office' ) );
		}

		return $keys;
	}

	/**
	 * The billing email: posted at order placing, the order's on the order screen, else the one the checkout
	 * form sent with its last refresh or the customer holds.
	 *
	 * @param \WC_Abstract_Order|null $order Order or null.
	 * @param array                   $data  Posted checkout data.
	 * @return string
	 */
	private static function email( $order, array $data ) {
		if ( isset( $data['billing_email'] ) ) {
			return (string) $data['billing_email'];
		}
		if ( $order ) {
			return (string) $order->get_billing_email();
		}

		$kept = Request::review_form( array( 'billing_email' ) );

		return (string) ( $kept['billing_email'] ?? ( function_exists( 'WC' ) && WC()->customer ? WC()->customer->get_billing_email() : '' ) );
	}

	/**
	 * A town or postcode of the billing or delivery address. A town the courier picker asked for counts when
	 * the checkout hides that field or the customer left it empty, as when the picker fills the order's address.
	 *
	 * @param string                  $kind  billing or shipping.
	 * @param string                  $field city or postcode.
	 * @param \WC_Abstract_Order|null $order Order or null.
	 * @param array                   $data  Posted checkout data.
	 * @return string
	 */
	private static function address( $kind, $field, $order, array $data ) {
		if ( $order ) {
			return (string) $order->{"get_{$kind}_{$field}"}();
		}

		if ( isset( $data[ "{$kind}_{$field}" ] ) ) {
			$current = (string) $data[ "{$kind}_{$field}" ];
		} elseif ( 'shipping' === $kind && isset( $data[ "billing_{$field}" ] ) ) {
			$current = (string) $data[ "billing_{$field}" ];
		} else {
			$current = function_exists( 'WC' ) && WC()->customer ? (string) WC()->customer->{"get_{$kind}_{$field}"}() : '';
		}

		$picked = self::picked( $field );

		return '' !== $picked && ( '' === $current || 'hidden' === Field_Editor::rule( $field ) ) ? $picked : $current;
	}

	/**
	 * The town or postcode in the courier picker's choice for the chosen shipping method.
	 *
	 * @param string $field city or postcode.
	 * @return string
	 */
	private static function picked( $field ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $key => $rate_id ) {
			$rate   = Pickers::courier_of( $rate_id ) ? Cart::chosen_rate( $key, $rate_id ) : null;
			$cookie = $rate ? ( $rate->get_meta_data()['_nashenski_pickup'] ?? null ) : null;

			if ( is_array( $cookie ) && '' !== (string) ( $cookie[ $field ] ?? '' ) ) {
				return (string) $cookie[ $field ];
			}
		}

		return '';
	}

	/**
	 * How many earlier paid orders (processing or completed) the account or the billing email has, counted up
	 * to $stop: one query for at most $stop ids. A fully refunded order has the status refunded, so it is not
	 * among them and no order is loaded to look at its refunds.
	 *
	 * @param int    $user_id    Account id, 0 for a guest.
	 * @param string $email      Billing email.
	 * @param int    $stop       Where counting stops (the rules never need more).
	 * @param int    $exclude_id An order that does not count (the order being edited).
	 * @return int
	 */
	private static function paid_orders( $user_id, $email, $stop, $exclude_id ) {
		$who = array_values( array_filter( array( (int) $user_id, is_email( $email ) ? strtolower( $email ) : '' ) ) );

		if ( ! $who ) {
			return 0;
		}

		$memo = $user_id . '|' . strtolower( (string) $email ) . '|' . $stop . '|' . $exclude_id;

		if ( ! isset( self::$counts[ $memo ] ) ) {
			// One more id when an order is left out, which is then dropped here, not by an exclude list in the query.
			$ids                   = wc_get_orders(
				array(
					'status'   => array( 'processing', 'completed' ),
					'customer' => $who,
					'limit'    => $stop + ( $exclude_id ? 1 : 0 ),
					'return'   => 'ids',
				)
			);
			self::$counts[ $memo ] = min( $stop, count( array_diff( array_map( 'intval', (array) $ids ), array( (int) $exclude_id ) ) ) );
		}

		return self::$counts[ $memo ];
	}

	/**
	 * Classic checkout: totals are worked out again when the payment method changes, so a coupon that does not work
	 * with it is dropped before the customer pays. The first selection (the page opening) does not refresh.
	 */
	public static function refresh_on_payment() {
		// Only where the classic checkout script is on the page: the block checkout does not load it, and a script that
		// depends on it must not pull it in there.
		if ( function_exists( 'is_checkout' ) && is_checkout() && wp_script_is( 'wc-checkout', 'enqueued' ) ) {
			wp_enqueue_script( 'nashenski-coupon-rules', nashenski()->base_url() . 'assets/js/coupon-rules.js', array( 'jquery', 'wc-checkout' ), Commerce::RELEASE, true );
		}
	}

	// ---------- The coupon screen ----------

	/**
	 * The Restrictions panel in the coupon's Usage restriction tab.
	 *
	 * @param int        $coupon_id Coupon id.
	 * @param \WC_Coupon $coupon    Coupon.
	 */
	public static function panel( $coupon_id, $coupon ) {
		// A store credit or a voucher has its own rules.
		if ( ! self::is_promo( $coupon ) ) {
			return;
		}

		$rules = self::rules_of( $coupon );
		$id    = (int) $coupon_id;

		echo '<div class="options_group"><p class="form-field"><strong>' . esc_html__( 'Nashenski Commerce restrictions', 'nashenski-commerce' ) . '</strong></p>';
		echo '<input type="hidden" name="nashenski_rules_shown" value="1">';
		wp_nonce_field( 'nashenski_woo_rules', 'nashenski_rules_nonce', false );

		woocommerce_wp_select(
			array(
				'id'          => self::FIELD . 'over',
				'label'       => __( 'Bigger than the order', 'nashenski-commerce' ),
				'description' => __( 'For a Fixed cart discount coupon worth more than the goods: the rest is lost, the customer gets it as a new store credit, or the coupon is refused until the goods reach its amount after other discounts. Shop default follows the Extended Coupons setting.', 'nashenski-commerce' ),
				'desc_tip'    => true,
				'value'       => $rules['over'] ?? '',
				'options'     => Fixed_Over::choices( true ),
			)
		);

		self::select( 'payment', __( 'Payment methods', 'nashenski-commerce' ), self::payment_options( $rules['payment'] ?? array() ), $rules['payment'] ?? array(), __( 'Any payment method', 'nashenski-commerce' ), __( 'The coupon works only with one of these payment methods. Leave empty for all. It is checked again when the order is placed.', 'nashenski-commerce' ) );
		self::select( 'shipping', __( 'Shipping methods', 'nashenski-commerce' ), self::shipping_options( $rules['shipping'] ?? array() ), $rules['shipping'] ?? array(), __( 'Any shipping method', 'nashenski-commerce' ), __( 'The coupon works only with one of these delivery methods. Leave empty for all. Courier methods are listed by where they deliver: an office, a locker or an address.', 'nashenski-commerce' ) );
		self::select( 'roles', __( 'User roles', 'nashenski-commerce' ), self::role_options(), $rules['roles'] ?? array(), __( 'Any role', 'nashenski-commerce' ), __( 'Only these customers can use the coupon. A guest is a customer who is not logged in. Leave empty for everyone.', 'nashenski-commerce' ) );
		self::select( 'roles_not', __( 'Exclude user roles', 'nashenski-commerce' ), self::role_options(), $rules['roles_not'] ?? array(), __( 'No roles', 'nashenski-commerce' ), __( 'Customers with one of these roles cannot use the coupon. This wins over the list above.', 'nashenski-commerce' ) );

		woocommerce_wp_select(
			array(
				'id'          => self::FIELD . 'orders_op',
				'label'       => __( 'Earlier orders', 'nashenski-commerce' ),
				'description' => __( 'Counts the customer\'s earlier paid orders: in processing or completed, not fully refunded. A guest is counted by billing email.', 'nashenski-commerce' ),
				'desc_tip'    => true,
				'value'       => $rules['orders_op'] ?? '',
				'options'     => array(
					''   => __( 'Any number', 'nashenski-commerce' ),
					'eq' => __( 'Equal to', 'nashenski-commerce' ),
					'lt' => __( 'Less than', 'nashenski-commerce' ),
					'gt' => __( 'More than', 'nashenski-commerce' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => self::FIELD . 'orders_n',
				'label'             => __( 'Number of orders', 'nashenski-commerce' ),
				'type'              => 'number',
				'value'             => isset( $rules['orders_op'] ) ? (int) $rules['orders_n'] : '',
				'custom_attributes' => array(
					'min'  => 0,
					'max'  => Rules::MAX_ORDERS,
					'step' => 1,
				),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => self::FIELD . 'new_only',
				'label'       => __( 'New customers only', 'nashenski-commerce' ),
				'description' => __( 'The customer has no earlier paid order.', 'nashenski-commerce' ),
				'value'       => ! empty( $rules['new_only'] ) ? 'yes' : 'no',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => self::FIELD . 'emails_not',
				'label'       => __( 'Excluded emails', 'nashenski-commerce' ),
				'placeholder' => __( 'No exclusions', 'nashenski-commerce' ),
				'description' => __( 'Billing emails that cannot use the coupon. Separate them with commas. Write an address (anna@example.com) or a whole domain (@example.com).', 'nashenski-commerce' ),
				'desc_tip'    => true,
				'value'       => implode( ', ', $rules['emails_not'] ?? array() ),
			)
		);

		$coupons = self::coupon_options( $id, array_merge( $rules['with'] ?? array(), $rules['without'] ?? array() ) );
		$marked  = static function ( $ids ) {
			return array_map(
				static function ( $coupon_id ) {
					return '#' . $coupon_id;
				},
				$ids
			);
		};
		self::select( 'with', __( 'Works with', 'nashenski-commerce' ), $coupons, $marked( $rules['with'] ?? array() ), __( 'Any coupon', 'nashenski-commerce' ), __( 'The coupon can be used only together with these coupons. Leave empty to allow any. Pick a coupon, or type a code for one that is not listed.', 'nashenski-commerce' ), true );
		self::select( 'without', __( 'Does not work with', 'nashenski-commerce' ), $coupons, $marked( $rules['without'] ?? array() ), __( 'No coupons', 'nashenski-commerce' ), __( 'The coupon cannot be used together with these coupons. Pick a coupon, or type a code for one that is not listed. The other coupons get the same rule when you save.', 'nashenski-commerce' ), true );

		woocommerce_wp_select(
			array(
				'id'      => self::FIELD . 'where',
				'label'   => __( 'Address to check', 'nashenski-commerce' ),
				'value'   => $rules['where'] ?? 'billing',
				'options' => array(
					'billing'  => __( 'Billing address', 'nashenski-commerce' ),
					'shipping' => __( 'Delivery address', 'nashenski-commerce' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => self::FIELD . 'towns',
				'label'       => __( 'Towns', 'nashenski-commerce' ),
				'placeholder' => __( 'Any town', 'nashenski-commerce' ),
				'description' => __( 'Separate them with commas. The address must match a town or a postcode from the two lists. Latin and Cyrillic spelling both work, and "gr." in front is ignored.', 'nashenski-commerce' ),
				'desc_tip'    => true,
				'value'       => implode( ', ', $rules['towns'] ?? array() ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => self::FIELD . 'postcodes',
				'label'       => __( 'Postcodes', 'nashenski-commerce' ),
				'placeholder' => __( 'Any postcode', 'nashenski-commerce' ),
				'description' => __( 'Separate them with commas. End a code with * for a start, for example 91* for every code that starts with 91.', 'nashenski-commerce' ),
				'desc_tip'    => true,
				'value'       => implode( ', ', $rules['postcodes'] ?? array() ),
			)
		);

		self::product_panel( $rules );

		echo '</div>';
	}

	/**
	 * The product rules in the panel: attribute values, term rows and quantity.
	 *
	 * @param array $rules Rules of the coupon.
	 */
	private static function product_panel( array $rules ) {
		$attr_terms = self::term_options( self::attribute_groups(), array_merge( $rules['attr'] ?? array(), $rules['attr_not'] ?? array() ) );

		if ( $attr_terms ) {
			self::select( 'attr', __( 'Product attributes', 'nashenski-commerce' ), $attr_terms, $rules['attr'] ?? array(), __( 'Any attribute', 'nashenski-commerce' ), __( 'The discount reaches only products that have one of these values, for example Colour: Red. A variation counts by its own value, or by its product\'s value where it has none. A cart with no such product refuses the coupon. Leave empty for all.', 'nashenski-commerce' ) );
			self::select( 'attr_not', __( 'Exclude product attributes', 'nashenski-commerce' ), $attr_terms, $rules['attr_not'] ?? array(), __( 'No attributes', 'nashenski-commerce' ), __( 'Products that have one of these values get no discount.', 'nashenski-commerce' ) );
		}

		$rows      = $rules['rows'] ?? array();
		$row_terms = self::term_options( self::taxonomy_groups(), array_merge( array(), ...array_column( $rows, 'terms' ) ) );

		$shown = max( 3, count( $rows ) );

		for ( $i = 1; $i <= $shown; $i++ ) {
			$row = $rows[ $i - 1 ] ?? array();

			woocommerce_wp_select(
				array(
					'id'          => self::FIELD . "row_{$i}_op",
					/* translators: %d: row number */
					'label'       => sprintf( __( 'Taxonomy rule %d', 'nashenski-commerce' ), $i ),
					'description' => 1 === $i ? __( 'Each rule asks one thing of a product, and all rules must hold. Include: the product has one of the terms. Exclude: the product has none of them. Terms come from product categories, tags, type, shipping class, visibility and other product taxonomies. A variation has the terms of its product.', 'nashenski-commerce' ) : '',
					'desc_tip'    => true,
					'value'       => $row['op'] ?? '',
					'options'     => array(
						''    => __( 'Not used', 'nashenski-commerce' ),
						'in'  => __( 'Include', 'nashenski-commerce' ),
						'out' => __( 'Exclude', 'nashenski-commerce' ),
					),
				)
			);
			self::select( "row_{$i}_terms", __( 'Terms', 'nashenski-commerce' ), $row_terms, $row['terms'] ?? array(), __( 'Choose terms', 'nashenski-commerce' ), '' );
		}

		woocommerce_wp_select(
			array(
				'id'          => self::FIELD . 'qty_in',
				'label'       => __( 'Validate quantity of', 'nashenski-commerce' ),
				'description' => __( 'The coupon works only when the quantity is in range, both ends included. Count the whole cart, or only the products and categories chosen below (with none chosen there is no check).', 'nashenski-commerce' ),
				'desc_tip'    => true,
				'value'       => $rules['qty_in'] ?? '',
				'options'     => array(
					''      => __( 'No quantity check', 'nashenski-commerce' ),
					'cart'  => __( 'The cart', 'nashenski-commerce' ),
					'items' => __( 'Chosen products or categories', 'nashenski-commerce' ),
				),
			)
		);
		foreach ( array(
			'qty_min' => __( 'Minimum quantity', 'nashenski-commerce' ),
			'qty_max' => __( 'Maximum quantity', 'nashenski-commerce' ),
		) as $key => $label ) {
			woocommerce_wp_text_input(
				array(
					'id'                => self::FIELD . $key,
					'label'             => $label,
					'type'              => 'number',
					'placeholder'       => __( 'No limit', 'nashenski-commerce' ),
					'value'             => $rules[ $key ] ?? '',
					'custom_attributes' => array(
						'min'  => 1,
						'max'  => Rules::MAX_QTY,
						'step' => 1,
					),
				)
			);
		}

		$products = array();
		foreach ( $rules['qty_products'] ?? array() as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				$products[ $id ] = wp_strip_all_tags( $product->get_formatted_name() );
			}
		}
		self::select( 'qty_products', __( 'Chosen products', 'nashenski-commerce' ), $products, array_keys( $products ), __( 'Search for a product', 'nashenski-commerce' ), __( 'For "Chosen products or categories": the quantity counts these products (all variations of a variable product).', 'nashenski-commerce' ), false, 'woocommerce_json_search_products_and_variations' );
		self::select( 'qty_cats', __( 'Chosen categories', 'nashenski-commerce' ), self::category_options( $rules['qty_cats'] ?? array() ), $rules['qty_cats'] ?? array(), __( 'Any category', 'nashenski-commerce' ), __( 'For "Chosen products or categories": the quantity counts the products in these categories and their subcategories.', 'nashenski-commerce' ) );
	}

	/**
	 * Attribute taxonomies with their names, for the attribute lists.
	 *
	 * @return string[] Taxonomy => name.
	 */
	private static function attribute_groups() {
		$groups = array();

		foreach ( wc_get_attribute_taxonomy_names() as $taxonomy ) {
			$groups[ $taxonomy ] = wc_attribute_label( $taxonomy );
		}

		return $groups;
	}

	/**
	 * The product taxonomies for the term rows (the attributes have their own lists).
	 *
	 * @return string[] Taxonomy => name.
	 */
	private static function taxonomy_groups() {
		$groups = array();

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy => $entry ) {
			if ( ! taxonomy_is_product_attribute( $taxonomy ) ) {
				$groups[ $taxonomy ] = $entry->labels->singular_name;
			}
		}

		return $groups;
	}

	/**
	 * The terms of a taxonomy for a list: the first TERM_LIMIT by name.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return \WP_Term[]
	 */
	private static function terms_of( $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::TERM_LIMIT,
				'orderby'    => 'name',
			)
		);

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Terms of several taxonomies for a list, one flat list with the taxonomy in front of each name (Colour: Red),
	 * the terms of a taxonomy together. A chosen term that is beyond the limit or whose taxonomy is gone stays listed.
	 *
	 * @param string[] $groups Taxonomy => name.
	 * @param string[] $chosen Chosen refs (taxonomy:term id).
	 * @return array Ref => text.
	 */
	private static function term_options( array $groups, array $chosen ) {
		$options = array();

		foreach ( $groups as $taxonomy => $name ) {
			foreach ( self::terms_of( $taxonomy ) as $term ) {
				$options[ $taxonomy . ':' . $term->term_id ] = $name . ': ' . $term->name;
			}
		}
		foreach ( $chosen as $ref ) {
			if ( ! isset( $options[ $ref ] ) ) {
				list( $taxonomy, $id ) = explode( ':', $ref );
				$term                  = get_term( (int) $id, $taxonomy );
				$options[ $ref ]       = $term instanceof \WP_Term ? ( $groups[ $taxonomy ] ?? $taxonomy ) . ': ' . $term->name : $ref;
			}
		}

		return $options;
	}

	/**
	 * Product categories for the quantity list.
	 *
	 * @param int[] $chosen Chosen category ids.
	 * @return array Id => name.
	 */
	private static function category_options( array $chosen ) {
		$options = array();

		foreach ( self::terms_of( 'product_cat' ) as $term ) {
			$options[ $term->term_id ] = $term->name;
		}
		foreach ( $chosen as $id ) {
			$term = isset( $options[ $id ] ) ? null : get_term( $id, 'product_cat' );

			if ( $term instanceof \WP_Term ) {
				$options[ $id ] = $term->name;
			}
		}

		return $options;
	}

	/**
	 * A multiple choice field in the panel (WooCommerce's own look and search box).
	 *
	 * @param string $key         Rule key.
	 * @param string $label       Label.
	 * @param array  $options     Value => text.
	 * @param array  $selected    Chosen values.
	 * @param string $placeholder Text when nothing is chosen.
	 * @param string $tip         Tooltip.
	 * @param bool   $tags        Whether a value that is not listed can be typed.
	 * @param string $search      WooCommerce's ajax action for a search box that looks products up as you type.
	 */
	private static function select( $key, $label, array $options, array $selected, $placeholder, $tip, $tags = false, $search = '' ) {
		woocommerce_wp_select(
			array(
				'id'                => self::FIELD . $key,
				'name'              => self::FIELD . $key . '[]',
				'label'             => $label,
				'description'       => $tip,
				'desc_tip'          => true,
				'class'             => $search ? 'wc-product-search' : 'wc-enhanced-select',
				'style'             => 'width: 50%;',
				'value'             => array_map( 'strval', $selected ),
				'options'           => $options,
				'custom_attributes' => array(
					'multiple'         => 'multiple',
					'data-placeholder' => $placeholder,
				) + ( $tags ? array( 'data-tags' => 'true' ) : array() ) + ( $search ? array( 'data-action' => $search ) : array() ),
			)
		);
	}

	/**
	 * Payment gateways for the list, with any chosen one the shop no longer has.
	 *
	 * @param string[] $chosen Chosen ids.
	 * @return array
	 */
	private static function payment_options( array $chosen ) {
		$options = array();

		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$options[ $id ] = wp_strip_all_tags( $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->get_title() );
		}

		return $options + array_combine( $chosen, $chosen );
	}

	/**
	 * Shipping methods for the list: WooCommerce's and other plugins' by id, our couriers by where they deliver.
	 *
	 * @param string[] $chosen Chosen keys.
	 * @return array
	 */
	private static function shipping_options( array $chosen ) {
		$options = array();
		$types   = array(
			'office'  => __( 'Office', 'nashenski-commerce' ),
			'automat' => __( 'Automat', 'nashenski-commerce' ),
			'locker'  => __( 'Locker (APS)', 'nashenski-commerce' ),
			'apm'     => __( 'Locker', 'nashenski-commerce' ),
			'address' => __( 'Address', 'nashenski-commerce' ),
		);

		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			if ( ! Pickers::courier_of( $id ) ) {
				$options[ $id ] = wp_strip_all_tags( $method->get_method_title() );
			}
		}
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			foreach ( Pickers::courier_of( $id ) ? self::TYPES[ Pickers::courier_of( $id ) ] : array() as $type ) {
				$options[ $id . ':' . $type ] = wp_strip_all_tags( $method->get_method_title() ) . ': ' . $types[ $type ];
			}
		}

		return $options + array_combine( $chosen, $chosen );
	}

	/**
	 * Roles for the lists, with the guest first.
	 *
	 * @return array
	 */
	private static function role_options() {
		$options = array( Rules::GUEST => __( 'Guest (not logged in)', 'nashenski-commerce' ) );

		foreach ( wp_roles()->get_names() as $role => $name ) {
			$options[ $role ] = translate_user_role( $name );
		}

		return $options;
	}

	/**
	 * Promo coupons for the combining lists: the newest 100, with any chosen one beyond them. WooCommerce has no
	 * coupon search box, so an older coupon is added by typing its code (the save looks it up).
	 *
	 * @param int   $coupon_id Coupon being edited.
	 * @param int[] $chosen    Chosen coupon ids.
	 * @return array '#' and the id => code.
	 */
	private static function coupon_options( $coupon_id, array $chosen ) {
		$options = array();
		$posts   = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'date',
				'order'          => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one lookup on the coupon screen; keeps store credit and vouchers out of the list.
				'meta_query'     => array(
					array(
						'key'     => Woo_Credit::FLAG,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		// The coupon being edited is dropped here, not by an exclude list in the query.
		$posts = array_filter( $posts, fn( $post ) => (int) $post->ID !== (int) $coupon_id );
		foreach ( $posts as $post ) {
			$options[ '#' . $post->ID ] = $post->post_title;
		}
		foreach ( $chosen as $id ) {
			if ( ! isset( $options[ '#' . $id ] ) && 'shop_coupon' === get_post_type( $id ) && 'publish' === get_post_status( $id ) ) {
				$options[ '#' . $id ] = get_the_title( $id );
			}
		}

		return $options;
	}

	/**
	 * Saves the panel. WooCommerce checked its nonce and the rights before this action, and saved the coupon; the panel has a nonce of its own.
	 *
	 * @param int        $coupon_id Coupon id.
	 * @param \WC_Coupon $coupon    Coupon.
	 */
	public static function save( $coupon_id, $coupon ) {
		if ( ! isset( $_POST['nashenski_rules_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nashenski_rules_nonce'] ) ), 'nashenski_woo_rules' ) ) {
			return;
		}

		if ( ! isset( $_POST['nashenski_rules_shown'] ) || ! self::is_promo( $coupon ) ) {
			return;
		}

		$keys  = array( 'over', 'payment', 'shipping', 'roles', 'roles_not', 'orders_op', 'orders_n', 'new_only', 'emails_not', 'with', 'without', 'where', 'towns', 'postcodes', 'attr', 'attr_not', 'qty_in', 'qty_min', 'qty_max', 'qty_products', 'qty_cats' );
		$names = $keys;

		for ( $i = 1; $i <= Rules::MAX_ROWS; $i++ ) {
			array_push( $names, "row_{$i}_op", "row_{$i}_terms" );
		}

		$post = array();

		foreach ( $names as $name ) {
			$post[ $name ] = isset( $_POST[ self::FIELD . $name ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD . $name ] ), 'sanitize_text_field' ) : '';
		}

		$raw = array_intersect_key( $post, array_flip( $keys ) );

		// Only terms that exist, in a product taxonomy.
		foreach ( array( 'attr', 'attr_not' ) as $key ) {
			$raw[ $key ] = array_filter( (array) $raw[ $key ], array( __CLASS__, 'is_product_term' ) );
		}
		for ( $i = 1; $i <= Rules::MAX_ROWS; $i++ ) {
			$raw['rows'][] = array(
				'op'    => $post[ "row_{$i}_op" ],
				'terms' => array_filter( (array) $post[ "row_{$i}_terms" ], array( __CLASS__, 'is_product_term' ) ),
			);
		}

		// A listed coupon comes as #id, a typed one as its code. Only real promo coupons can be combined.
		foreach ( array( 'with', 'without' ) as $key ) {
			$ids = array();

			foreach ( (array) $raw[ $key ] as $value ) {
				$ids[] = 0 === strpos( (string) $value, '#' ) ? (int) substr( (string) $value, 1 ) : (int) wc_get_coupon_id_by_code( wc_format_coupon_code( (string) $value ) );
			}

			$raw[ $key ] = array_filter( $ids, array( __CLASS__, 'is_promo_id' ) );
		}

		$before = self::rules_of( $coupon );
		$after  = Rules::clean( $raw, (int) $coupon_id );

		self::store( $coupon, $after );
		self::mirror( (int) $coupon_id, $before, $after );
	}

	/**
	 * Whether a posted term ref (taxonomy:term id) names a term that exists in a product taxonomy.
	 *
	 * @param mixed $ref Posted value.
	 * @return bool
	 */
	private static function is_product_term( $ref ) {
		$parts = explode( ':', (string) $ref, 2 );

		return 2 === count( $parts ) && is_object_in_taxonomy( 'product', $parts[0] ) && (bool) term_exists( (int) $parts[1], $parts[0] );
	}

	/**
	 * Whether an id is a published promo coupon (a draft, a trashed coupon or a store credit cannot be listed).
	 *
	 * @param mixed $id Coupon id.
	 * @return bool
	 */
	private static function is_promo_id( $id ) {
		return 'shop_coupon' === get_post_type( (int) $id ) && 'publish' === get_post_status( (int) $id ) && self::is_promo( new \WC_Coupon( (int) $id ) );
	}

	/**
	 * Writes the rules to a coupon, or removes the meta when nothing is left.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @param array      $rules  Rules.
	 */
	private static function store( $coupon, array $rules ) {
		if ( $rules ) {
			$coupon->update_meta_data( Rules::META, $rules );
		} else {
			$coupon->delete_meta_data( Rules::META );
		}

		$coupon->save();
	}

	/**
	 * Keeps "does not work with" two-way: a coupon added to this one's list gets this one in its own list, a
	 * coupon taken off loses it. "Works with" is never mirrored: it is the other coupon's own choice, and
	 * Rules::conflict() reads both coupons both ways.
	 *
	 * @param int   $id     This coupon's id.
	 * @param array $before Its rules before the save.
	 * @param array $after  Its rules now.
	 */
	private static function mirror( $id, array $before, array $after ) {
		foreach ( array_diff( $after['without'] ?? array(), $before['without'] ?? array() ) as $other_id ) {
			self::mirror_one( $other_id, $id, true );
		}
		foreach ( array_diff( $before['without'] ?? array(), $after['without'] ?? array() ) as $other_id ) {
			self::mirror_one( $other_id, $id, false );
		}
	}

	/**
	 * Puts a coupon in, or takes it out of, the "does not work with" list of another coupon, and leaves the
	 * rest of that coupon's rules as they are. A coupon the user cannot edit is skipped.
	 *
	 * @param int  $other_id The other coupon's id.
	 * @param int  $id       The coupon to put in or take out.
	 * @param bool $add      True to put it in, false to take it out.
	 */
	private static function mirror_one( $other_id, $id, $add ) {
		$other = new \WC_Coupon( $other_id );

		if ( ! $other->get_id() || ! current_user_can( 'edit_post', $other->get_id() ) ) {
			return;
		}

		$rules = $other->get_meta( Rules::META );
		$rules = is_array( $rules ) ? $rules : array();
		$was   = array_values( array_unique( array_map( 'intval', (array) ( $rules['without'] ?? array() ) ) ) );
		$list  = array_values( array_unique( $add ? array_merge( $was, array( $id ) ) : array_diff( $was, array( $id ) ) ) );

		if ( $list === $was ) {
			return;
		}

		if ( $list ) {
			$rules['without'] = $list;
		} else {
			unset( $rules['without'] );
		}

		self::store( $other, $rules );
	}
}
