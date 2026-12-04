<?php
/**
 * Restrictions of promo coupons on FluentCart (docs/plans/coupons.md, C5c).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Checkout\Fluent_Pickers;
use Nashenski\Core\Cart;
use Nashenski\Core\Commerce;
use Nashenski\Core\Request;
use Nashenski\Core\Settings;
use Nashenski\Pricing\Delivery_Price;
use Nashenski\Store\Fluent_Gateways;

defined( 'ABSPATH' ) || exit;

/**
 * The rules of C5a and C5b (Rules) for FluentCart's own coupons. A coupon of the FluentCart > Coupons list
 * keeps its rules in FluentCart's meta table (object type coupon, key `_nashenski_rules`, the array of the
 * WooCommerce meta); a virtual coupon (store credit, voucher) has no id and is never touched. The coupon
 * is refused while FluentCart works out the cart (`fluent_cart/coupon/can_use_coupon`), the product rules
 * narrow its lines (`will_skip_item`), and the order is refused when placed (`validate_data`) for the
 * rules FluentCart cannot know before: the payment method, and the customer's data as posted. FluentCart
 * revalidates the cart on the way in and drops a coupon that no longer fits without a word, so the payment
 * method (which the cart does not hold) is read only when the order is placed.
 *
 * FluentCart's coupon editor is its own app, so the rules are edited on one screen under the FluentCart
 * menu: pick a coupon, change its rules.
 */
class Fluent_Rules {

	/**
	 * Start of the names of the form fields (as on the WooCommerce panel).
	 */
	const FIELD = 'nashenski_rule_';

	const ACTION = 'nashenski_fluent_rules';

	/**
	 * Nonce of the links that open one coupon's rules (viewed() checks it before reading the address).
	 */
	const VIEW = 'nashenski_fluent_rules_view';
	const SLUG = 'nashenski-coupon-rules';

	/**
	 * Start of the taxonomy name of an attribute group in a term ref: fct_attr_3:12 is term 12 of group 3.
	 */
	const ATTR = 'fct_attr_';

	/**
	 * Start of the id of a courier's rate: Courier\Fluent_Carrier::PREFIX, which is not loaded here because that
	 * class needs FluentCart's carrier base class.
	 */
	const RATE = 'nashenski_';

	/**
	 * FluentCart's product taxonomies, for the term rows.
	 */
	const TAXONOMIES = array( 'product-categories', 'product-brands' );

	/**
	 * The most coupons, products and terms listed on the screen (a chosen one beyond it stays listed).
	 */
	const LIMIT = 300;

	/**
	 * The statuses of a coupon another coupon can be combined with (not an expired one or a draft).
	 */
	const LIVE = array( 'active', 'scheduled' );

	/**
	 * Rules by coupon id, read once in a request.
	 *
	 * @var array[]
	 */
	private static $rules = array();

	/**
	 * Attribute terms of the variations seen so far: variation id => list of array( group id, term id ).
	 *
	 * @var array[]
	 */
	private static $relations = array();

	/**
	 * Earlier paid orders found in this request, by customer.
	 *
	 * @var int[]
	 */
	private static $counts = array();

	/**
	 * Hooks in when the coupon module runs and FluentCart is active.
	 */
	public static function start() {
		add_filter( 'fluent_cart/coupon/can_use_coupon', array( __CLASS__, 'can_use' ), 20, 2 );
		add_filter( 'fluent_cart/coupon/will_skip_item', array( __CLASS__, 'skip_item' ), 20, 2 );
		add_filter( 'fluent_cart/checkout/validate_data', array( __CLASS__, 'validate' ), 30, 2 );
		// FluentCart fires it right after its own menu, so the parent item exists.
		add_action( 'fluent_cart/admin_submenu_added', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	// ---------- Checking ----------

	/**
	 * With the coupon module off the rules are not hooked, so a coupon that carries rules is refused: left alone
	 * it would work for everyone (a "new customers only" coupon for old ones). Registered by Credit::start(), so it
	 * runs when the module does not; like Woo_Rules::refuse_when_off().
	 *
	 * @param mixed $can  True so far, or an error.
	 * @param array $data coupon, cart and cart_items.
	 * @return mixed
	 */
	public static function refuse_when_off( $can, $data ) {
		$coupon = is_array( $data ) ? ( $data['coupon'] ?? null ) : null;

		if ( true === $can && ! Credit::enabled() && Rules::carries( self::rules_of( $coupon ) ) ) {
			return new \WP_Error( 'nashenski_rules_off', esc_html__( 'This coupon has restrictions that are switched off in this shop.', 'nashenski-commerce' ) );
		}

		return $can;
	}

	/**
	 * Filter fluent_cart/coupon/can_use_coupon: the rules and the combining lists while FluentCart works out
	 * the cart. A refusal reaches the customer where FluentCart shows its own coupon messages; a coupon that
	 * stops fitting later is dropped from the cart by FluentCart.
	 *
	 * @param mixed $can  True so far, or an error.
	 * @param array $data coupon, cart (null when no cart is known) and cart_items.
	 * @return mixed
	 */
	public static function can_use( $can, $data ) {
		$data   = is_array( $data ) ? $data : array();
		$coupon = $data['coupon'] ?? null;
		$cart   = $data['cart'] ?? null;

		// No cart: no customer to ask about (the editing admin is not the buyer). A virtual coupon has no rules.
		if ( true !== $can || ! is_object( $coupon ) || ! is_object( $cart ) || ! self::real( $coupon ) ) {
			return $can;
		}

		$rules  = self::rules_of( $coupon );
		$reason = $rules ? Rules::check( $rules, self::context( $rules, $cart, (array) ( $data['cart_items'] ?? array() ) ), false ) : '';
		$text   = '' !== $reason ? Rules::message( $reason, $rules ) : self::combining( $coupon, $rules, $cart );
		$text   = '' !== $text ? $text : Fluent_Fixed_Over::refusal( $coupon, $rules, $cart, (array) ( $data['cart_items'] ?? array() ) );

		return '' === $text ? $can : new \WP_Error( 'nashenski_coupon_rules', esc_html( $text ) );
	}

	/**
	 * Filter fluent_cart/coupon/will_skip_item: a line that does not fit the attribute and term rows gets no
	 * discount, whatever the coupon's type. Quantity is checked on all the lines, not on one.
	 *
	 * @param bool  $skip Skipped already.
	 * @param array $data item (the cart line), coupon and cart.
	 * @return bool
	 */
	public static function skip_item( $skip, $data ) {
		$data   = is_array( $data ) ? $data : array();
		$coupon = $data['coupon'] ?? null;

		if ( $skip || ! is_object( $coupon ) || ! self::real( $coupon ) ) {
			return $skip;
		}

		$rules = self::rules_of( $coupon );

		if ( ! Rules::has_product_rules( $rules ) ) {
			return $skip;
		}

		$item = (array) ( $data['item'] ?? array() );
		$cart = $data['cart'] ?? null;

		self::prime( array_merge( array( $item ), is_object( $cart ) ? (array) $cart->cart_data : array() ), $rules );

		return ! Rules::line_ok( $rules, self::line( $item, $rules, Rules::taxonomies( $rules ) ) );
	}

	/**
	 * Filter fluent_cart/checkout/validate_data, when the order is placed: the rules once more with what the
	 * customer posted, the payment method included, and the address must match. A refusal stops the order with
	 * its sentence (FluentCart prints it as HTML).
	 *
	 * @param mixed $errors Errors by field.
	 * @param array $args   data (the posted form) and cart.
	 * @return array
	 */
	public static function validate( $errors, $args ) {
		$errors = is_array( $errors ) ? $errors : array();
		$cart   = is_array( $args ) ? ( $args['cart'] ?? null ) : null;

		if ( ! is_object( $cart ) || ! class_exists( '\FluentCart\App\Models\Coupon' ) ) {
			return $errors;
		}

		$data  = (array) ( $args['data'] ?? array() );
		$items = (array) $cart->cart_data;

		foreach ( self::coupons_by_code( (array) $cart->coupons ) as $coupon ) {
			$rules = self::rules_of( $coupon );
			$text  = $rules ? Rules::message( Rules::check( $rules, self::context( $rules, $cart, $items, $data, true ), true ), $rules ) : '';

			if ( '' !== $text ) {
				// FluentCart's checkout shows only errors under a form field id or shipping_method.
				$errors['shipping_method'][ 'nashenski_coupon_' . (int) $coupon->id ] = esc_html( $text );
			}
		}

		return $errors;
	}

	/**
	 * Whether a coupon is a coupon of the FluentCart list: a virtual one (store credit, voucher) has no id.
	 *
	 * @param mixed $coupon Coupon.
	 * @return bool
	 */
	private static function real( $coupon ) {
		return is_object( $coupon ) && (int) ( $coupon->id ?? 0 ) > 0;
	}

	/**
	 * The rules of a coupon, empty for a virtual one.
	 *
	 * @param mixed $coupon Coupon.
	 * @return array
	 */
	public static function rules_of( $coupon ) {
		if ( ! self::real( $coupon ) ) {
			return array();
		}

		$id = (int) $coupon->id;

		if ( ! isset( self::$rules[ $id ] ) ) {
			self::$rules[ $id ] = Rules::clean( $coupon->getMeta( Rules::META, array() ), $id );
		}

		return self::$rules[ $id ];
	}

	/**
	 * Real coupons by their codes, in the given order.
	 *
	 * @param string[] $codes Codes.
	 * @return object[]
	 */
	private static function coupons_by_code( array $codes ) {
		$codes = array_values( array_filter( array_map( 'strval', $codes ) ) );

		if ( ! $codes || ! class_exists( '\FluentCart\App\Models\Coupon' ) ) {
			return array();
		}

		$found = array();

		foreach ( \FluentCart\App\Models\Coupon::query()->whereIn( 'code', $codes )->get() as $coupon ) {
			$found[ strtolower( (string) $coupon->code ) ] = $coupon;
		}

		$ordered = array();

		foreach ( $codes as $code ) {
			if ( isset( $found[ strtolower( $code ) ] ) ) {
				$ordered[] = $found[ strtolower( $code ) ];
			}
		}

		return $ordered;
	}

	/**
	 * The sentence of a refusal when two coupons cannot be together: the coupon being checked is the later one,
	 * so it is the one refused (the coupons applied before it stay).
	 *
	 * @param object $coupon Coupon.
	 * @param array  $rules  Its rules.
	 * @param object $cart   FluentCart's cart.
	 * @return string '' when it can stay.
	 */
	private static function combining( $coupon, array $rules, $cart ) {
		$codes = array_values( array_filter( array_map( 'strval', (array) $cart->coupons ) ) );
		$at    = array_search( strtolower( (string) $coupon->code ), array_map( 'strtolower', $codes ), true );
		$codes = false === $at ? $codes : array_slice( $codes, 0, $at );

		foreach ( self::coupons_by_code( $codes ) as $other ) {
			if ( (int) $other->id !== (int) $coupon->id && Rules::conflict( (int) $coupon->id, $rules, (int) $other->id, self::rules_of( $other ) ) ) {
				/* translators: 1: coupon code, 2: the code of the coupon already in the order */
				return sprintf( __( 'The coupon %1$s cannot be used together with %2$s.', 'nashenski-commerce' ), $coupon->code, $other->code );
			}
		}

		return '';
	}

	/**
	 * The values the rules of one coupon ask for, from the cart and, when the order is placed, what was posted
	 * (that wins over what the cart saved). Only the values they need are collected.
	 *
	 * @param array   $rules   Rules.
	 * @param object  $cart    FluentCart's cart.
	 * @param array[] $items   The cart's lines.
	 * @param array   $data    Posted checkout data.
	 * @param bool    $placing Whether the order is being placed.
	 * @return array
	 */
	private static function context( array $rules, $cart, array $items, array $data = array(), $placing = false ) {
		$form = $data + (array) ( ( (array) $cart->checkout_data )['form_data'] ?? array() );
		$rate = self::rate( $cart, $data );
		$ctx  = array();

		// The cart holds no payment method until a click and FluentCart drops a coupon quietly, so only the placed order is asked.
		// An order paid in full (vouchers, credit) posts the zero payment method, which no rule is about.
		if ( isset( $rules['payment'] ) && $placing && ! self::paid_in_full( $cart ) ) {
			$ctx['payment'] = (string) ( $data['_fct_pay_method'] ?? '' );
		}
		if ( isset( $rules['shipping'] ) ) {
			$ctx['shipping'] = self::shipping_choices( $cart, $rate );
		}

		$user_id = (int) ( $cart->user_id ?? 0 ) > 0 ? (int) $cart->user_id : get_current_user_id();
		if ( isset( $rules['roles'] ) || isset( $rules['roles_not'] ) ) {
			$user         = $user_id ? get_userdata( $user_id ) : false;
			$ctx['roles'] = $user ? array_values( (array) $user->roles ) : array( Rules::GUEST );
		}

		$email = trim( (string) ( $form['billing_email'] ?? '' ) );
		$email = '' !== $email ? $email : (string) ( $cart->email ?? '' );
		if ( isset( $rules['emails_not'] ) ) {
			$ctx['email'] = $email;
		}
		if ( ! empty( $rules['new_only'] ) || isset( $rules['orders_op'] ) ) {
			$stop          = max( isset( $rules['orders_op'] ) ? (int) $rules['orders_n'] + 1 : 0, 1 );
			$ctx['orders'] = static function () use ( $user_id, $email, $stop ) {
				return self::paid_orders( $user_id, $email, $stop );
			};
		}

		if ( isset( $rules['towns'] ) || isset( $rules['postcodes'] ) ) {
			$ctx['town']     = self::address( $rules['where'] ?? 'billing', 'city', $form, $rate );
			$ctx['postcode'] = self::address( $rules['where'] ?? 'billing', 'postcode', $form, $rate );
		}

		if ( Rules::has_product_rules( $rules ) || isset( $rules['qty_in'] ) ) {
			$ctx['lines'] = static function () use ( $rules, $items ) {
				return self::lines( $rules, $items );
			};
		}

		return $ctx;
	}

	/**
	 * Whether nothing is left to pay (vouchers or credit paid all of it, or the cart is free), now and on the
	 * renewals: a free trial still has a payment method to choose.
	 *
	 * @param object $cart FluentCart's cart.
	 * @return bool
	 */
	private static function paid_in_full( $cart ) {
		return method_exists( $cart, 'getEstimatedTotal' ) && (int) $cart->getEstimatedTotal() <= 0
			&& ( ! method_exists( $cart, 'getEstimatedRecurringTotal' ) || (int) $cart->getEstimatedRecurringTotal() <= 0 );
	}

	/**
	 * The rate id of the chosen shipping method: posted when the order is placed, else the one the cart saved.
	 * A zone method of FluentCart is its number, a carrier's rate a token such as nashenski_econt:office.
	 *
	 * @param object $cart FluentCart's cart.
	 * @param array  $data Posted checkout data.
	 * @return string '' when none is chosen.
	 */
	private static function rate( $cart, array $data ) {
		$rate = $data['fc_selected_shipping_method'] ?? ( ( (array) $cart->checkout_data )['shipping_data']['shipping_method_id'] ?? '' );
		$rate = is_scalar( $rate ) ? (string) $rate : '';

		return '0' === $rate ? '' : $rate;
	}

	/**
	 * The chosen shipping method as Rules::shipping_ok() reads it: one list of keys, the rate's own id and for a
	 * zone method of FluentCart method: and its number.
	 *
	 * @param object $cart FluentCart's cart.
	 * @param string $rate The chosen rate id.
	 * @return array|null Null when no method is chosen or the cart ships nothing.
	 */
	private static function shipping_choices( $cart, $rate ) {
		if ( '' === $rate || ( method_exists( $cart, 'requireShipping' ) && ! $cart->requireShipping() ) ) {
			return null;
		}

		return array( array( ctype_digit( $rate ) ? 'method:' . $rate : $rate ) );
	}

	/**
	 * A town or postcode of the billing or delivery address. FluentCart ships to the billing address unless the
	 * shopper ships elsewhere. A town the courier picker asked for counts when the checkout has no such field
	 * or the customer left it empty, as when the picker fills the order's address.
	 *
	 * @param string $kind  billing or shipping.
	 * @param string $field city or postcode.
	 * @param array  $form  The checkout fields, posted over saved.
	 * @param string $rate  The chosen rate id.
	 * @return string
	 */
	private static function address( $kind, $field, array $form, $rate ) {
		$side    = 'shipping' === $kind && 'yes' === (string) ( $form['ship_to_different'] ?? 'no' ) ? 'shipping' : 'billing';
		$current = trim( (string) ( $form[ "{$side}_{$field}" ] ?? '' ) );
		$picked  = self::picked( $field, $rate );

		return '' !== $picked && ( '' === $current || ! Fluent_Pickers::field_on( $side, $field ) ) ? $picked : $current;
	}

	/**
	 * The town or postcode in the courier picker's choice for the chosen courier rate.
	 *
	 * @param string $field city or postcode.
	 * @param string $rate  The chosen rate id.
	 * @return string
	 */
	private static function picked( $field, $rate ) {
		if ( 1 !== preg_match( '/^' . self::RATE . '([a-z]+):/', $rate, $found ) || ! in_array( $found[1], Commerce::COURIERS, true ) ) {
			return '';
		}

		$cookie = Cart::picker_cookie( 'nashenski_pickup_' . $found[1] );

		return is_array( $cookie ) ? (string) ( $cookie[ $field ] ?? '' ) : '';
	}

	/**
	 * How many earlier orders (processing or completed, not refunded in full) the account or the email has, counted
	 * up to $stop: one query for at most $stop orders. Counted by status, as on WooCommerce: a cash on delivery
	 * order of FluentCart stays pending until someone marks it paid, so its payment status says nothing.
	 *
	 * @param int    $user_id Account id, 0 for a guest.
	 * @param string $email   Billing email.
	 * @param int    $stop    Where counting stops (the rules never need more).
	 * @return int
	 */
	private static function paid_orders( $user_id, $email, $stop ) {
		$email = is_email( $email ) ? strtolower( $email ) : '';

		if ( ! $user_id && '' === $email ) {
			return 0;
		}

		$memo = $user_id . '|' . $email . '|' . $stop;

		if ( ! isset( self::$counts[ $memo ] ) ) {
			$customers = array();
			$model     = '\FluentCart\App\Models\Customer';

			foreach ( array(
				'user_id' => $user_id,
				'email'   => $email,
			) as $column => $value ) {
				if ( $value ) {
					foreach ( $model::query()->where( $column, $value )->limit( 5 )->get() as $customer ) {
						$customers[ (int) $customer->id ] = (int) $customer->id;
					}
				}
			}

			self::$counts[ $memo ] = $customers
				? count( \FluentCart\App\Models\Order::query()->whereIn( 'customer_id', array_values( $customers ) )->whereIn( 'status', array( 'processing', 'completed' ) )->where( 'payment_status', '!=', 'refunded' )->limit( $stop )->get( array( 'id' ) ) )
				: 0;
		}

		return self::$counts[ $memo ];
	}

	/**
	 * The lines of the cart, each with what the product rules ask about it.
	 *
	 * @param array   $rules Rules.
	 * @param array[] $items The cart's lines.
	 * @return array[]
	 */
	private static function lines( array $rules, array $items ) {
		$taxonomies = Rules::taxonomies( $rules );

		self::prime( $items, $rules );

		return array_map(
			static function ( $item ) use ( $rules, $taxonomies ) {
				return self::line( (array) $item, $rules, $taxonomies );
			},
			$items
		);
	}

	/**
	 * Reads what the rules ask of the cart's lines in as few queries as there can be: the attribute terms of all
	 * the variations (one query) and the terms of all the products (one cache fill), each only when a rule needs it.
	 *
	 * @param array[] $items Cart lines.
	 * @param array   $rules Rules.
	 */
	private static function prime( array $items, array $rules ) {
		$taxonomies = Rules::taxonomies( $rules );
		$attributes = array_filter(
			$taxonomies,
			static function ( $taxonomy ) {
				return 0 === strpos( $taxonomy, self::ATTR );
			}
		);

		if ( $attributes ) {
			self::relations( array_column( $items, 'object_id' ) );
		}

		$posts = array_values( array_unique( array_filter( array_map( 'intval', array_column( $items, 'post_id' ) ) ) ) );

		if ( $posts && ( count( $taxonomies ) > count( $attributes ) || ! empty( $rules['qty_cats'] ) ) && class_exists( '\FluentCart\App\CPT\FluentProducts' ) ) {
			update_object_term_cache( $posts, \FluentCart\App\CPT\FluentProducts::CPT_NAME );
		}
	}

	/**
	 * One line for the product rules: its quantity, its term refs of the taxonomies the rules name, and for a
	 * quantity of chosen products or categories the product id and the product's categories.
	 *
	 * @param array    $item       The cart line.
	 * @param array    $rules      Rules.
	 * @param string[] $taxonomies The taxonomies the rules name.
	 * @return array
	 */
	private static function line( array $item, array $rules, array $taxonomies ) {
		$post      = (int) ( $item['post_id'] ?? 0 );
		$variation = (int) ( $item['object_id'] ?? 0 );
		$line      = array(
			'qty'      => (float) ( $item['quantity'] ?? 0 ),
			'refs'     => array(),
			'ids'      => array(),
			'cats'     => array(),
			// FluentCart gives a locked line no discount; it fits no rule then, but its quantity still counts.
			'eligible' => 'yes' !== ( $item['other_info']['is_locked'] ?? '' ),
		);

		foreach ( $taxonomies as $taxonomy ) {
			foreach ( self::term_ids( $post, $variation, $taxonomy ) as $term_id ) {
				$line['refs'][] = $taxonomy . ':' . $term_id;
			}
		}
		if ( ! empty( $rules['qty_products'] ) ) {
			$line['ids'] = array( $post );
		}
		if ( ! empty( $rules['qty_cats'] ) ) {
			$line['cats'] = self::term_ids( $post, $variation, 'product-categories' );
		}

		return $line;
	}

	/**
	 * The ids of the terms a line has in a taxonomy: for an attribute group the values of its variation, for
	 * FluentCart's taxonomies those of the product. Categories include their parents, as on WooCommerce.
	 *
	 * @param int    $post      Product (post) id.
	 * @param int    $variation Variation id.
	 * @param string $taxonomy  Taxonomy name, or fct_attr_ and a group id.
	 * @return int[]
	 */
	private static function term_ids( $post, $variation, $taxonomy ) {
		if ( 0 === strpos( $taxonomy, self::ATTR ) ) {
			$group = (int) substr( $taxonomy, strlen( self::ATTR ) );
			$ids   = array();

			foreach ( self::$relations[ $variation ] ?? array() as $pair ) {
				if ( $pair[0] === $group ) {
					$ids[] = $pair[1];
				}
			}

			return $ids;
		}

		$terms = $post ? get_the_terms( $post, $taxonomy ) : false;
		$ids   = is_array( $terms ) ? array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) ) : array();

		if ( 'product-categories' === $taxonomy ) {
			foreach ( $ids as $id ) {
				$ids = array_merge( $ids, array_map( 'intval', get_ancestors( $id, $taxonomy, 'taxonomy' ) ) );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Reads the attribute terms of variations that are not known yet, in one query.
	 *
	 * @param array $ids Variation ids.
	 */
	private static function relations( array $ids ) {
		$ids = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $ids ) ) ), array_keys( self::$relations ) ) );

		if ( ! $ids || ! class_exists( '\FluentCart\App\Models\AttributeRelation' ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			self::$relations[ $id ] = array();
		}

		foreach ( \FluentCart\App\Models\AttributeRelation::query()->whereIn( 'object_id', $ids )->get() as $row ) {
			self::$relations[ (int) $row->object_id ][] = array( (int) $row->group_id, (int) $row->term_id );
		}
	}

	// ---------- The screen ----------

	/**
	 * Whether the user may change coupons: FluentCart's own right (an administrator has it).
	 *
	 * @return bool
	 */
	private static function may() {
		return class_exists( '\FluentCart\App\Services\Permission\PermissionManager' ) && \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'coupons/manage' );
	}

	/**
	 * Adds "Coupon restrictions" under the FluentCart menu. The menu asks what FluentCart's own does: an
	 * administrator, or with FluentCart Pro a store manager; the page and the save ask for the coupon right.
	 */
	public static function add_menu() {
		// Nobody without the coupon right is shown a page that dies when opened.
		if ( ! self::may() ) {
			return;
		}

		$capability = current_user_can( 'manage_options' ) ? 'manage_options' : 'fluent_cart_admin';

		add_submenu_page( 'fluent-cart', __( 'Coupon restrictions', 'nashenski-commerce' ), __( 'Coupon restrictions', 'nashenski-commerce' ), $capability, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Address of the page, or of one coupon's rules. A link to a coupon carries a nonce, which viewed() checks
	 * before it reads the coupon from the address.
	 *
	 * @param array $args Query arguments to add (nashenski_coupon, nashenski_saved).
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array( 'page' => self::SLUG ) + $args + ( $args ? array( '_nashenski_view' => wp_create_nonce( self::VIEW ) ) : array() ), admin_url( 'admin.php' ) );
	}

	/**
	 * The coupon whose rules the address asks for: its id when the link's nonce is good, else 0 (the list).
	 *
	 * @return int
	 */
	private static function viewed() {
		if ( ! isset( $_GET['_nashenski_view'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_view'] ) ), self::VIEW ) ) {
			return 0;
		}

		return isset( $_GET['nashenski_coupon'] ) ? absint( wp_unslash( $_GET['nashenski_coupon'] ) ) : 0;
	}

	/**
	 * The page: the list of coupons, or the rules of the coupon in the address.
	 */
	public static function render() {
		if ( ! self::may() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), 403 );
		}

		$id     = self::viewed();
		$coupon = $id && class_exists( '\FluentCart\App\Models\Coupon' ) ? \FluentCart\App\Models\Coupon::find( $id ) : null;

		echo '<div class="wrap"><h1>' . esc_html__( 'Coupon restrictions', 'nashenski-commerce' ) . '</h1>';

		if ( '' !== Request::notice_arg( 'nashenski_saved' ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Restrictions saved.', 'nashenski-commerce' ) . '</p></div>';
		}

		if ( $coupon ) {
			self::form( $coupon );
		} else {
			self::coupon_list();
		}

		echo '</div>';
	}

	/**
	 * The coupons of FluentCart with a link to the rules of each.
	 */
	private static function coupon_list() {
		echo '<p>' . esc_html__( 'Choose a FluentCart coupon to limit who can use it and what it covers. A store credit or a voucher keeps its own rules.', 'nashenski-commerce' ) . '</p>';

		$coupons = class_exists( '\FluentCart\App\Models\Coupon' ) ? \FluentCart\App\Models\Coupon::query()->orderBy( 'id', 'DESC' )->limit( self::LIMIT )->get() : array();

		if ( ! count( $coupons ) ) {
			echo '<p>' . esc_html__( 'No coupons yet. Add one under FluentCart > Coupons.', 'nashenski-commerce' ) . '</p>';
			return;
		}

		$has = array();

		foreach ( \FluentCart\App\Models\Meta::query()->where( 'object_type', 'coupon' )->where( 'meta_key', Rules::META )->get() as $meta ) {
			$has[ (int) $meta->object_id ] = true;
		}

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Code', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Title', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Status', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Restrictions', 'nashenski-commerce' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $coupons as $coupon ) {
			$url = self::url( array( 'nashenski_coupon' => (int) $coupon->id ) );

			echo '<tr><td>' . esc_html( (string) $coupon->code ) . '</td><td>' . esc_html( (string) $coupon->title ) . '</td><td>' . esc_html( (string) $coupon->status ) . '</td><td>' . ( isset( $has[ (int) $coupon->id ] ) ? esc_html__( 'Yes', 'nashenski-commerce' ) : esc_html__( 'No', 'nashenski-commerce' ) ) . '</td><td><a href="' . esc_url( $url ) . '">' . esc_html__( 'Edit restrictions', 'nashenski-commerce' ) . '</a></td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * The rules of one coupon as a form.
	 *
	 * @param object $coupon FluentCart's coupon.
	 */
	private static function form( $coupon ) {
		$id    = (int) $coupon->id;
		$rules = self::rules_of( $coupon );
		$none  = array();

		/* translators: %s: coupon code */
		echo '<h2>' . esc_html( sprintf( __( 'Restrictions for %s', 'nashenski-commerce' ), (string) $coupon->code ) ) . '</h2>';
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Back to the coupons', 'nashenski-commerce' ) . '</a></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="nashenski_coupon" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';

		self::open( __( 'Bigger than the order', 'nashenski-commerce' ) );
		self::choice( 'over', Fixed_Over::choices( true ), $rules['over'] ?? '' );
		self::close( __( 'For a Fixed coupon worth more than the goods: the rest is lost, the customer gets it as a new store credit, or the coupon is refused until the goods reach its amount after other discounts. Shop default follows the Extended Coupons setting.', 'nashenski-commerce' ) );

		self::open( __( 'Payment methods', 'nashenski-commerce' ) );
		self::checks( 'payment', self::payment_options( $rules['payment'] ?? $none ), $rules['payment'] ?? $none );
		self::close( __( 'The coupon works only with these payment methods. Leave all empty for any. Checked when the order is placed: an order with another method is refused with a message.', 'nashenski-commerce' ) );

		self::open( __( 'Shipping methods', 'nashenski-commerce' ) );
		self::checks( 'shipping', self::shipping_options( $rules['shipping'] ?? $none ), $rules['shipping'] ?? $none );
		self::close( __( 'The coupon works only with one of these delivery methods. Leave empty for all. Courier methods are listed by where they deliver: an office, a locker or an address.', 'nashenski-commerce' ) );

		self::open( __( 'User roles', 'nashenski-commerce' ) );
		self::checks( 'roles', self::role_options(), $rules['roles'] ?? $none );
		self::close( __( 'Only these customers can use the coupon. A guest is a customer who is not logged in. Leave empty for everyone.', 'nashenski-commerce' ) );

		self::open( __( 'Exclude user roles', 'nashenski-commerce' ) );
		self::checks( 'roles_not', self::role_options(), $rules['roles_not'] ?? $none );
		self::close( __( 'Customers with one of these roles cannot use the coupon. This wins over the list above.', 'nashenski-commerce' ) );

		self::open( __( 'Earlier orders', 'nashenski-commerce' ) );
		self::choice(
			'orders_op',
			array(
				''   => __( 'Any number', 'nashenski-commerce' ),
				'eq' => __( 'Equal to', 'nashenski-commerce' ),
				'lt' => __( 'Less than', 'nashenski-commerce' ),
				'gt' => __( 'More than', 'nashenski-commerce' ),
			),
			$rules['orders_op'] ?? ''
		);
		self::number( 'orders_n', isset( $rules['orders_op'] ) ? (int) $rules['orders_n'] : '', 0, Rules::MAX_ORDERS, '' );
		self::close( __( 'Counts the customer\'s earlier paid orders: in processing or completed, not fully refunded. A guest is counted by billing email.', 'nashenski-commerce' ) );

		self::open( __( 'New customers only', 'nashenski-commerce' ) );
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . 'new_only' ) . '" value="yes"' . checked( ! empty( $rules['new_only'] ), true, false ) . '> ' . esc_html__( 'The customer has no earlier paid order.', 'nashenski-commerce' ) . '</label>';
		self::close( '' );

		self::open( __( 'Excluded emails', 'nashenski-commerce' ) );
		self::text( 'emails_not', implode( ', ', $rules['emails_not'] ?? $none ), __( 'No exclusions', 'nashenski-commerce' ) );
		self::close( __( 'Billing emails that cannot use the coupon. Separate them with commas. Write an address (anna@example.com) or a whole domain (@example.com).', 'nashenski-commerce' ) );

		$coupons = self::coupon_options( $id, array_merge( $rules['with'] ?? $none, $rules['without'] ?? $none ) );

		self::open( __( 'Works with', 'nashenski-commerce' ) );
		self::multi( 'with', $coupons, $rules['with'] ?? $none );
		self::close( __( 'The coupon can be used only together with these coupons. Leave empty to allow any.', 'nashenski-commerce' ) );

		self::open( __( 'Does not work with', 'nashenski-commerce' ) );
		self::multi( 'without', $coupons, $rules['without'] ?? $none );
		self::close( __( 'The coupon cannot be used together with these coupons. The other coupons get the same rule when you save.', 'nashenski-commerce' ) );

		self::open( __( 'Address to check', 'nashenski-commerce' ) );
		self::choice(
			'where',
			array(
				'billing'  => __( 'Billing address', 'nashenski-commerce' ),
				'shipping' => __( 'Delivery address', 'nashenski-commerce' ),
			),
			$rules['where'] ?? 'billing'
		);
		self::close( '' );

		self::open( __( 'Towns', 'nashenski-commerce' ) );
		self::text( 'towns', implode( ', ', $rules['towns'] ?? $none ), __( 'Any town', 'nashenski-commerce' ) );
		self::close( __( 'Separate them with commas. The address must match a town or a postcode from the two lists. Latin and Cyrillic spelling both work, and "gr." in front is ignored.', 'nashenski-commerce' ) );

		self::open( __( 'Postcodes', 'nashenski-commerce' ) );
		self::text( 'postcodes', implode( ', ', $rules['postcodes'] ?? $none ), __( 'Any postcode', 'nashenski-commerce' ) );
		self::close( __( 'Separate them with commas. End a code with * for a start, for example 91* for every code that starts with 91.', 'nashenski-commerce' ) );

		self::product_fields( $rules );

		echo '</tbody></table>';
		submit_button( __( 'Save restrictions', 'nashenski-commerce' ) );
		echo '</form>';
	}

	/**
	 * The product rules of the form: attribute values, term rows and quantity.
	 *
	 * @param array $rules Rules of the coupon.
	 */
	private static function product_fields( array $rules ) {
		$attr_terms = self::attribute_options( array_merge( $rules['attr'] ?? array(), $rules['attr_not'] ?? array() ) );

		if ( $attr_terms ) {
			self::open( __( 'Product attributes', 'nashenski-commerce' ) );
			self::multi( 'attr', $attr_terms, $rules['attr'] ?? array() );
			self::close( __( 'The discount reaches only products whose variation has one of these values, for example Colour: Red. A cart with no such product refuses the coupon. Leave empty for all.', 'nashenski-commerce' ) );

			self::open( __( 'Exclude product attributes', 'nashenski-commerce' ) );
			self::multi( 'attr_not', $attr_terms, $rules['attr_not'] ?? array() );
			self::close( __( 'Products that have one of these values get no discount.', 'nashenski-commerce' ) );
		}

		$rows      = $rules['rows'] ?? array();
		$row_terms = self::taxonomy_options( array_merge( array(), ...array_column( $rows, 'terms' ) ) );

		$shown = max( 3, count( $rows ) );

		for ( $i = 1; $i <= $shown; $i++ ) {
			$row = $rows[ $i - 1 ] ?? array();

			/* translators: %d: row number */
			self::open( sprintf( __( 'Taxonomy rule %d', 'nashenski-commerce' ), $i ) );
			self::choice(
				"row_{$i}_op",
				array(
					''    => __( 'Not used', 'nashenski-commerce' ),
					'in'  => __( 'Include', 'nashenski-commerce' ),
					'out' => __( 'Exclude', 'nashenski-commerce' ),
				),
				$row['op'] ?? ''
			);
			self::multi( "row_{$i}_terms", $row_terms, $row['terms'] ?? array(), 5 );
			self::close( 1 === $i ? __( 'Each rule asks one thing of a product, and all rules must hold. Include: the product has one of the terms. Exclude: the product has none of them. Terms come from product categories and brands. A variation has the terms of its product.', 'nashenski-commerce' ) : '' );
		}

		self::open( __( 'Validate quantity of', 'nashenski-commerce' ) );
		self::choice(
			'qty_in',
			array(
				''      => __( 'No quantity check', 'nashenski-commerce' ),
				'cart'  => __( 'The cart', 'nashenski-commerce' ),
				'items' => __( 'Chosen products or categories', 'nashenski-commerce' ),
			),
			$rules['qty_in'] ?? ''
		);
		self::close( __( 'The coupon works only when the quantity is in range, both ends included. Count the whole cart, or only the products and categories chosen below (with none chosen there is no check).', 'nashenski-commerce' ) );

		self::open( __( 'Minimum quantity', 'nashenski-commerce' ) );
		self::number( 'qty_min', $rules['qty_min'] ?? '', 1, Rules::MAX_QTY, __( 'No limit', 'nashenski-commerce' ) );
		self::close( '' );

		self::open( __( 'Maximum quantity', 'nashenski-commerce' ) );
		self::number( 'qty_max', $rules['qty_max'] ?? '', 1, Rules::MAX_QTY, __( 'No limit', 'nashenski-commerce' ) );
		self::close( '' );

		self::open( __( 'Chosen products', 'nashenski-commerce' ) );
		self::multi( 'qty_products', self::product_options( $rules['qty_products'] ?? array() ), $rules['qty_products'] ?? array() );
		self::close( __( 'For "Chosen products or categories": the quantity counts these products (all their variations).', 'nashenski-commerce' ) );

		self::open( __( 'Chosen categories', 'nashenski-commerce' ) );
		self::multi( 'qty_cats', self::category_options( $rules['qty_cats'] ?? array() ), $rules['qty_cats'] ?? array() );
		self::close( __( 'For "Chosen products or categories": the quantity counts the products in these categories and their subcategories.', 'nashenski-commerce' ) );
	}

	/**
	 * Opens a row of the form.
	 *
	 * @param string $label Label.
	 */
	private static function open( $label ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
	}

	/**
	 * Closes a row of the form with its hint.
	 *
	 * @param string $tip Hint, or '' for none.
	 */
	private static function close( $tip ) {
		echo '' === $tip ? '' : '<p class="description">' . esc_html( $tip ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * A list of tick boxes.
	 *
	 * @param string   $key      Rule key.
	 * @param array    $options  Value => text.
	 * @param string[] $selected Chosen values.
	 */
	private static function checks( $key, array $options, array $selected ) {
		foreach ( $options as $value => $text ) {
			echo '<label style="display:block"><input type="checkbox" name="' . esc_attr( self::FIELD . $key . '[]' ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( in_array( (string) $value, array_map( 'strval', $selected ), true ), true, false ) . '> ' . esc_html( $text ) . '</label>';
		}
	}

	/**
	 * A list to choose several from.
	 *
	 * @param string $key      Rule key.
	 * @param array  $options  Value => text.
	 * @param array  $selected Chosen values.
	 * @param int    $size     Rows shown.
	 */
	private static function multi( $key, array $options, array $selected, $size = 8 ) {
		echo '<select multiple size="' . esc_attr( (string) $size ) . '" style="min-width:20em;max-width:100%" name="' . esc_attr( self::FIELD . $key . '[]' ) . '">';

		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( in_array( (string) $value, array_map( 'strval', $selected ), true ), true, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo '</select>';
	}

	/**
	 * A list to choose one from.
	 *
	 * @param string $key      Rule key.
	 * @param array  $options  Value => text.
	 * @param string $selected Chosen value.
	 */
	private static function choice( $key, array $options, $selected ) {
		echo '<select name="' . esc_attr( self::FIELD . $key ) . '">';

		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value === (string) $selected, true, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo '</select> ';
	}

	/**
	 * A text field.
	 *
	 * @param string $key         Rule key.
	 * @param string $value       Text.
	 * @param string $placeholder Text when empty.
	 */
	private static function text( $key, $value, $placeholder ) {
		echo '<input type="text" class="regular-text" name="' . esc_attr( self::FIELD . $key ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
	}

	/**
	 * A number field.
	 *
	 * @param string     $key         Rule key.
	 * @param int|string $value       Number, or '' for none.
	 * @param int        $min         Smallest.
	 * @param int        $max         Largest.
	 * @param string     $placeholder Text when empty.
	 */
	private static function number( $key, $value, $min, $max, $placeholder ) {
		echo '<input type="number" step="1" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" name="' . esc_attr( self::FIELD . $key ) . '" value="' . esc_attr( (string) $value ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
	}

	/**
	 * Payment methods that are on in FluentCart, with any chosen one it no longer has.
	 *
	 * @param string[] $chosen Chosen ids.
	 * @return array
	 */
	private static function payment_options( array $chosen ) {
		return Fluent_Gateways::enabled() + array_combine( $chosen, $chosen );
	}

	/**
	 * Shipping methods: FluentCart's zone methods by number, our couriers (the ones switched on) by where they
	 * deliver, as FluentCart names their rates.
	 *
	 * @param string[] $chosen Chosen keys.
	 * @return array
	 */
	private static function shipping_options( array $chosen ) {
		$options = array();

		if ( class_exists( '\FluentCart\App\Models\ShippingMethod' ) ) {
			foreach ( \FluentCart\App\Models\ShippingMethod::query()->where( 'is_enabled', 1 )->get() as $method ) {
				$options[ 'method:' . (int) $method->id ] = (string) $method->title;
			}
		}

		foreach ( Commerce::COURIERS as $courier ) {
			if ( 'yes' === Settings::get( 'modules', $courier ) ) {
				foreach ( array_keys( Delivery_Price::TYPES[ $courier ] ) as $type ) {
					$options[ self::RATE . $courier . ':' . $type ] = Delivery_Price::title( $courier, $type );
				}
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
	 * The coupons of FluentCart for the combining lists: the newest LIMIT, with any chosen one beyond them.
	 *
	 * @param int   $coupon_id Coupon being edited.
	 * @param int[] $chosen    Chosen coupon ids.
	 * @return array Id => code.
	 */
	private static function coupon_options( $coupon_id, array $chosen ) {
		$options = array();
		$model   = '\FluentCart\App\Models\Coupon';

		if ( ! class_exists( $model ) ) {
			return $options;
		}

		foreach ( $model::query()->where( 'id', '!=', $coupon_id )->whereIn( 'status', self::LIVE )->orderBy( 'id', 'DESC' )->limit( self::LIMIT )->get() as $coupon ) {
			$options[ (int) $coupon->id ] = (string) $coupon->code;
		}

		foreach ( array_diff( $chosen, array_keys( $options ) ) as $id ) {
			$coupon = $model::find( $id );

			if ( $coupon ) {
				$options[ (int) $coupon->id ] = (string) $coupon->code;
			}
		}

		return $options;
	}

	/**
	 * The values of FluentCart's attribute groups, for the attribute lists: Colour: Red.
	 *
	 * @param string[] $chosen Chosen refs.
	 * @return array Ref => text.
	 */
	private static function attribute_options( array $chosen ) {
		$options = array();

		if ( class_exists( '\FluentCart\App\Models\AttributeGroup' ) ) {
			foreach ( \FluentCart\App\Models\AttributeGroup::query()->with( 'terms' )->get() as $group ) {
				foreach ( $group->terms as $term ) {
					$options[ self::ATTR . (int) $group->id . ':' . (int) $term->id ] = $group->title . ': ' . $term->title;
				}
			}
		}

		// A value that is gone stays listed, so it can be taken off.
		return $options + array_combine( $chosen, $chosen );
	}

	/**
	 * The terms of FluentCart's product taxonomies for the term rows, one flat list with the taxonomy in front
	 * of each name (Category: Shoes). A chosen term beyond the limit stays listed.
	 *
	 * @param string[] $chosen Chosen refs.
	 * @return array Ref => text.
	 */
	private static function taxonomy_options( array $chosen ) {
		$options = array();
		$names   = array();

		foreach ( self::TAXONOMIES as $taxonomy ) {
			$object             = get_taxonomy( $taxonomy );
			$names[ $taxonomy ] = $object ? $object->labels->singular_name : $taxonomy;

			foreach ( self::terms( $taxonomy ) as $term ) {
				$options[ $taxonomy . ':' . $term->term_id ] = $names[ $taxonomy ] . ': ' . $term->name;
			}
		}

		foreach ( $chosen as $ref ) {
			if ( ! isset( $options[ $ref ] ) ) {
				list( $taxonomy, $id ) = explode( ':', $ref );
				$term                  = get_term( (int) $id, $taxonomy );
				$options[ $ref ]       = is_object( $term ) && isset( $term->name ) ? ( $names[ $taxonomy ] ?? $taxonomy ) . ': ' . $term->name : $ref;
			}
		}

		return $options;
	}

	/**
	 * FluentCart's product categories for the quantity list.
	 *
	 * @param int[] $chosen Chosen category ids.
	 * @return array Id => name.
	 */
	private static function category_options( array $chosen ) {
		$options = array();

		foreach ( self::terms( 'product-categories' ) as $term ) {
			$options[ (int) $term->term_id ] = $term->name;
		}

		foreach ( array_diff( $chosen, array_keys( $options ) ) as $id ) {
			$term = get_term( $id, 'product-categories' );

			if ( is_object( $term ) && isset( $term->name ) ) {
				$options[ $id ] = $term->name;
			}
		}

		return $options;
	}

	/**
	 * The terms of a taxonomy for a list: the first LIMIT by name.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return object[]
	 */
	private static function terms( $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::LIMIT,
				'orderby'    => 'name',
			)
		);

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * FluentCart's products for the quantity list: the first LIMIT by title, with any chosen one beyond them.
	 *
	 * @param int[] $chosen Chosen product ids.
	 * @return array Id => title.
	 */
	private static function product_options( array $chosen ) {
		$options = array();

		if ( ! class_exists( '\FluentCart\App\CPT\FluentProducts' ) ) {
			return $options;
		}

		foreach ( get_posts(
			array(
				'post_type'      => \FluentCart\App\CPT\FluentProducts::CPT_NAME,
				'post_status'    => 'publish',
				'posts_per_page' => self::LIMIT,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		) as $post ) {
			$options[ (int) $post->ID ] = $post->post_title;
		}

		foreach ( array_diff( $chosen, array_keys( $options ) ) as $id ) {
			if ( \FluentCart\App\CPT\FluentProducts::CPT_NAME === get_post_type( $id ) ) {
				$options[ $id ] = get_the_title( $id );
			}
		}

		return $options;
	}

	// ---------- Saving ----------

	/**
	 * Admin-post: saves the rules of one coupon and goes back to its form. The coupon right, then the nonce
	 * of that coupon; every value is sanitized and cleaned to the known keys by Rules::clean().
	 */
	public static function save() {
		if ( ! self::may() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$id     = isset( $_POST['nashenski_coupon'] ) ? absint( wp_unslash( $_POST['nashenski_coupon'] ) ) : 0;
		$coupon = $id && class_exists( '\FluentCart\App\Models\Coupon' ) ? \FluentCart\App\Models\Coupon::find( $id ) : null;

		if ( ! $coupon ) {
			wp_die( esc_html__( 'Coupon not found.', 'nashenski-commerce' ), 404 );
		}

		$names = array( 'over', 'payment', 'shipping', 'roles', 'roles_not', 'orders_op', 'orders_n', 'new_only', 'emails_not', 'with', 'without', 'where', 'towns', 'postcodes', 'attr', 'attr_not', 'qty_in', 'qty_min', 'qty_max', 'qty_products', 'qty_cats' );

		for ( $i = 1; $i <= Rules::MAX_ROWS; $i++ ) {
			array_push( $names, "row_{$i}_op", "row_{$i}_terms" );
		}

		$raw = array();

		foreach ( $names as $name ) {
			$raw[ $name ] = isset( $_POST[ self::FIELD . $name ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD . $name ] ), 'sanitize_text_field' ) : '';
		}

		// Only values that exist: attribute values of FluentCart, terms of its product taxonomies, its categories and products.
		foreach ( array( 'attr', 'attr_not' ) as $key ) {
			$raw[ $key ] = array_filter( (array) $raw[ $key ], array( __CLASS__, 'is_attribute_term' ) );
		}
		$raw['qty_cats']     = array_filter( (array) $raw['qty_cats'], array( __CLASS__, 'is_category' ) );
		$raw['qty_products'] = array_filter( (array) $raw['qty_products'], array( __CLASS__, 'is_product' ) );

		for ( $i = 1; $i <= Rules::MAX_ROWS; $i++ ) {
			$raw['rows'][] = array(
				'op'    => $raw[ "row_{$i}_op" ],
				'terms' => array_filter( (array) $raw[ "row_{$i}_terms" ], array( __CLASS__, 'is_product_term' ) ),
			);
		}

		// Only coupons of the list can be combined.
		foreach ( array( 'with', 'without' ) as $key ) {
			$raw[ $key ] = self::existing( (array) $raw[ $key ] );
		}

		$before = self::rules_of( $coupon );
		$after  = Rules::clean( $raw, $id );

		self::store( $coupon, $after );
		self::mirror( $id, $before, $after );

		wp_safe_redirect(
			Request::notice_url(
				self::url(
					array(
						'nashenski_coupon' => $id,
						'nashenski_saved'  => 1,
					)
				)
			)
		);
		exit;
	}

	/**
	 * Whether a posted term ref (taxonomy:term id) names a term of FluentCart's product categories or brands.
	 *
	 * @param mixed $ref Posted value.
	 * @return bool
	 */
	private static function is_product_term( $ref ) {
		$parts = explode( ':', (string) $ref, 2 );

		return 2 === count( $parts ) && in_array( $parts[0], self::TAXONOMIES, true ) && (bool) term_exists( (int) $parts[1], $parts[0] );
	}

	/**
	 * Whether a posted value is a category of FluentCart's products.
	 *
	 * @param mixed $id Posted value.
	 * @return bool
	 */
	private static function is_category( $id ) {
		return (bool) term_exists( (int) $id, 'product-categories' );
	}

	/**
	 * Whether a posted value is the id of a published FluentCart product.
	 *
	 * @param mixed $id Posted value.
	 * @return bool
	 */
	private static function is_product( $id ) {
		return class_exists( '\FluentCart\App\CPT\FluentProducts' ) && \FluentCart\App\CPT\FluentProducts::CPT_NAME === get_post_type( (int) $id ) && 'publish' === get_post_status( (int) $id );
	}

	/**
	 * Whether a posted term ref (fct_attr_ and a group id, a colon, a term id) names a value of that attribute group.
	 *
	 * @param mixed $ref Posted value.
	 * @return bool
	 */
	private static function is_attribute_term( $ref ) {
		$parts = explode( ':', (string) $ref, 2 );

		return 2 === count( $parts ) && 1 === preg_match( '/^' . self::ATTR . '(\d+)$/', $parts[0], $group )
			&& class_exists( '\FluentCart\App\Models\AttributeTerm' )
			&& (bool) \FluentCart\App\Models\AttributeTerm::query()->where( 'id', (int) $parts[1] )->where( 'group_id', (int) $group[1] )->first();
	}

	/**
	 * The ids among the given ones that are coupons of the FluentCart list.
	 *
	 * @param array $ids Posted ids.
	 * @return int[]
	 */
	private static function existing( array $ids ) {
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );

		if ( ! $ids ) {
			return array();
		}

		$found = array();

		// An expired coupon or a draft is no coupon to combine with, as on WooCommerce (published promo coupons only).
		foreach ( \FluentCart\App\Models\Coupon::query()->whereIn( 'id', $ids )->whereIn( 'status', self::LIVE )->get() as $coupon ) {
			$found[] = (int) $coupon->id;
		}

		return $found;
	}

	/**
	 * Writes the rules to a coupon's meta, or removes the meta when nothing is left.
	 *
	 * @param object $coupon FluentCart's coupon.
	 * @param array  $rules  Rules.
	 */
	private static function store( $coupon, array $rules ) {
		if ( $rules ) {
			$coupon->updateMeta( Rules::META, $rules );
		} else {
			\FluentCart\App\Models\Meta::query()->where( 'object_type', 'coupon' )->where( 'object_id', (int) $coupon->id )->where( 'meta_key', Rules::META )->delete();
		}

		unset( self::$rules[ (int) $coupon->id ] );
	}

	/**
	 * Keeps "does not work with" two-way, as on WooCommerce: a coupon added to this one's list gets this one in its
	 * own list, a coupon taken off loses it. "Works with" is never mirrored: it is the other coupon's own choice,
	 * and Rules::conflict() reads both coupons both ways.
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
	 * rest of that coupon's rules as they are.
	 *
	 * @param int  $other_id The other coupon's id.
	 * @param int  $id       The coupon to put in or take out.
	 * @param bool $add      True to put it in, false to take it out.
	 */
	private static function mirror_one( $other_id, $id, $add ) {
		$other = \FluentCart\App\Models\Coupon::find( $other_id );

		if ( ! $other ) {
			return;
		}

		$rules = $other->getMeta( Rules::META, array() );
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
