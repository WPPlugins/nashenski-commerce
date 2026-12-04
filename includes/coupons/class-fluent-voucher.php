<?php
/**
 * PDF vouchers on FluentCart (docs/plans/coupons.md, C2 and C8).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Settings;
use Nashenski\Documents\Storage;
use Nashenski\Store\Fluent_Gateways;
use Nashenski\Store\Fluent_Line;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * A FluentCart product with the Voucher flag (its Voucher tab, Fluent_Voucher_Product; a product ticked in
 * the old "Voucher products" setting still counts) sells vouchers: when its order is paid each unit
 * makes a store credit (Fluent_Credit) with the voucher mark, and one PDF with all of them is mailed to the
 * customer. Spending is not a discount. The typed code comes in through resolve_coupons as a coupon worth 0
 * (a code FluentCart's coupon box accepts and shows with its Remove link), the paid part comes off the
 * total after VAT, and the order keeps it as a post-tax adjustment, the way FluentCart keeps a prorate
 * credit: in manual_discount_total, with total_amount lowered. FluentCart's DiscountService refuses a
 * coupon that discounts nothing (no_discount_applied) and then forgets its code, so keep() puts the code back.
 */
class Fluent_Voucher {

	/**
	 * Setting key of the old checkbox list (a JSON list of product ids): no longer shown, still honoured.
	 */
	const PRODUCTS = 'fluent_voucher_products';

	/**
	 * Order meta: the reasons (short, looks, off, vat) whose note about the vouchers of the order is written,
	 * so a paid event that fires again does not write one twice.
	 */
	const NOTED = '_nashenski_voucher_noted';

	/**
	 * FluentCart's tax calculator: its constructor loads the variations that no_tax() flags.
	 */
	const TAX_CALCULATOR = 'FluentCart\App\Modules\Tax\TaxCalculator';

	/**
	 * A product name that reads like a voucher: a product that sells one but is not flagged gets a note.
	 */
	const LOOKS = '/voucher|ваучер|gift\s*card|подаръчн/iu';

	/**
	 * FluentCart's cash method (its "Cash"), the one that settles on delivery.
	 */
	const COD = 'offline_payment';

	/**
	 * The admin-post action of "Send the vouchers again".
	 */
	const RESEND = 'nashenski_fluent_voucher_resend';

	/**
	 * Voucher codes FluentCart was asked to apply to a cart in this request, until keep() has run.
	 *
	 * @var string[]
	 */
	private static $wanted = array();

	/**
	 * What the vouchers pay of a cart's total, as the last total worked out: cart hash => code => amount.
	 *
	 * @var array
	 */
	private static $paid = array();

	/**
	 * What the order being placed pays with vouchers, in cents: code => cents, until the order exists.
	 *
	 * @var array
	 */
	private static $placing = array();

	/**
	 * Whether a product sells vouchers, for this request: product id => bool (set_product() clears it).
	 *
	 * @var bool[]
	 */
	private static $products = array();

	/**
	 * The customer's orders that made vouchers, for this request: customer id => order views (forget_orders() clears it).
	 *
	 * @var array
	 */
	private static $sold = array();

	/**
	 * Hooks in (called when FluentCart is active and the coupon module runs).
	 */
	public static function start() {
		add_filter( 'fluent_cart/cart/estimated_total', array( __CLASS__, 'cart_total' ), 20, 2 );
		add_action( 'fluent_cart/checkout/cart_amount_updated', array( __CLASS__, 'keep' ) );
		add_action( 'fluent_cart/checkout/before_summary_total', array( __CLASS__, 'summary_rows' ) );
		add_filter( 'fluent_cart/checkout/order_data', array( __CLASS__, 'order_data' ), 20, 2 );
		add_action( 'fluent_cart/order/after_items_calculated', array( __CLASS__, 'keep_payments' ) );
		// Before FluentCart's own handler (priority 10): an order paid in full by vouchers posts no payment method.
		foreach ( array( 'wp_ajax_fluent_cart_place_order', 'wp_ajax_nopriv_fluent_cart_place_order' ) as $action ) {
			add_action( $action, array( __CLASS__, 'pay_method' ), 1 );
		}
		// A voucher is prepaid money: no cash with one in the cart. FluentCart applies this filter to the list at checkout
		// (CheckoutRenderer.php 906, ModalCheckoutRenderer.php 673) and to the posted method in the place-order request
		// (PaymentHelper::validateAndGetPayMethod(), line 200, called from CheckoutApi.php 243), so a forced post is refused there.
		add_filter( 'fluent_cart/checkout_active_payment_methods', array( __CLASS__, 'payment_methods' ), 10, 2 );
		// And a sentence above the payment methods says so: FluentCart fires this action in the page checkout, the modal
		// checkout and its checkout block (CheckoutRenderer.php 314, ModalCheckoutRenderer.php 636, InnerBlocks.php 719).
		add_action( 'fluent_cart/before_payment_methods', array( __CLASS__, 'payment_notice' ) );
		// The method FluentCart rendered as checked is the one saved with the cart: when that is Cash, no radio is checked
		// (CheckoutRenderer.php 926, ModalCheckoutRenderer.php 701), so the first of the others is.
		add_filter( 'fluent_cart/checkout/selected_payment_method', array( __CLASS__, 'selected_method' ), 10, 2 );
		add_action( 'fluent_cart/order_paid', array( __CLASS__, 'make_codes' ), 5 );
		Fluent_Voucher_Product::start();
		add_action( 'fluent_cart/order_status_changed_to_canceled', array( __CLASS__, 'close' ) );
		add_action( 'fluent_cart/order_fully_refunded', array( __CLASS__, 'close' ) );
		add_filter( 'fluent_cart/widgets/single_order_page_main', array( __CLASS__, 'order_widget' ), 30, 2 );
		add_action( 'admin_post_' . self::RESEND, array( __CLASS__, 'resend' ) );

		// FluentCart has no filter for a line's tax; its calculator reads the variation's own "Tax exempt" flag from the model.
		if ( class_exists( '\FluentCart\App\Models\ProductVariation' ) ) {
			\FluentCart\App\Models\ProductVariation::retrieved( array( __CLASS__, 'no_tax' ) );
		}
	}

	/**
	 * Model event "retrieved" of a FluentCart variation: a voucher is sold with no VAT. FluentCart's tax
	 * calculator (Modules/Tax/TaxCalculator.php, getTaxClassByLineItem(), line 971) skips a variation whose
	 * other_info.tax_exempt is "yes" and applies no filter on the way. It reads the variations its own
	 * constructor loads (line 99), so the flag is set on the model only while a TaxCalculator is loading it,
	 * for the voucher products, and marked as not changed. A variation loaded anywhere else (the product
	 * editor, bulk edit, bundle children, a duplicated product) never sees the flag, so FluentCart cannot
	 * save it back into the product. It cannot reach a category tax override (TaxCalculator.php 613 to 626,
	 * 721 to 805), which can still add VAT; make_codes() writes a note when a voucher line has tax.
	 *
	 * @param object $variation FluentCart's ProductVariation model.
	 */
	public static function no_tax( $variation ) {
		$info = (array) $variation->other_info;

		// Cheapest first, so a listing screen pays almost nothing: the model's own value, whether the calculator class was ever loaded,
		// the call stack (some 7 microseconds at 45 frames, no I/O), and last the product (a post meta read the first time it is seen).
		if ( 'yes' === ( $info['tax_exempt'] ?? '' ) || ! class_exists( self::TAX_CALCULATOR, false ) || ! self::in_tax_calculator() || ! self::is_product( $variation->post_id ) ) {
			return;
		}

		$variation->other_info = array_merge( $info, array( 'tax_exempt' => 'yes' ) );
		$variation->syncOriginalAttribute( 'other_info' );
	}

	/**
	 * Whether FluentCart's tax calculator is on the call stack (its constructor loads the variations).
	 *
	 * @return bool
	 */
	private static function in_tax_calculator() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- FluentCart has no hook at this point; the stack tells who loads the variation.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( isset( $frame['class'] ) && is_a( $frame['class'], self::TAX_CALCULATOR, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Ids in the old "Voucher products" setting.
	 *
	 * @return int[]
	 */
	public static function product_ids() {
		$ids = json_decode( (string) Settings::get( 'coupons', self::PRODUCTS, '[]' ), true );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Whether a FluentCart product sells vouchers: its own Voucher flag (post meta, as WooCommerce's product box)
	 * or its id in the old setting.
	 *
	 * @param mixed $id Product id (the post).
	 * @return bool
	 */
	public static function is_product( $id ) {
		$id = (int) $id;

		if ( ! isset( self::$products[ $id ] ) ) {
			self::$products[ $id ] = $id > 0 && ( 'yes' === get_post_meta( $id, Voucher::META, true ) || in_array( $id, self::product_ids(), true ) );
		}

		return self::$products[ $id ];
	}

	/**
	 * Sets a product's Voucher flag. The old setting then stops deciding for it, so unticking works.
	 *
	 * @param int  $id Product id.
	 * @param bool $on Whether it sells vouchers.
	 */
	public static function set_product( $id, $on ) {
		$id  = (int) $id;
		$old = self::product_ids();

		update_post_meta( $id, Voucher::META, $on ? 'yes' : 'no' );
		self::$products = array();

		if ( in_array( $id, $old, true ) ) {
			Settings::set( 'coupons', self::PRODUCTS, wp_json_encode( array_values( array_diff( $old, array( $id ) ) ) ) );
		}
	}

	/**
	 * Whether an order line is a voucher bought (a line of a voucher product).
	 *
	 * @param mixed $item Order line.
	 * @return bool
	 */
	public static function is_line( $item ) {
		return $item instanceof Fluent_Line && 'line_item' === $item->get_type() && self::is_product( $item['product_id'] );
	}

	/**
	 * Whether a FluentCart order sold vouchers: it made some (Voucher::CODES) or has a voucher line.
	 *
	 * @param int $order_id FluentCart order id.
	 * @return bool
	 */
	public static function sells( $order_id ) {
		$view = Orders::get( Orders::PREFIX . (int) $order_id );

		return $view && Voucher::sold( $view );
	}

	/**
	 * A voucher pays a one-time order: a cart with a subscription takes none.
	 *
	 * @param object|null $cart FluentCart's cart.
	 * @return bool
	 */
	public static function usable( $cart ) {
		return ! ( is_object( $cart ) && method_exists( $cart, 'hasSubscription' ) && $cart->hasSubscription() );
	}

	/**
	 * Whether cart lines include a voucher product.
	 *
	 * @param array $items FluentCart cart lines (post_id is the product).
	 * @return bool
	 */
	public static function buys_voucher( array $items ) {
		foreach ( $items as $item ) {
			if ( self::is_product( $item['post_id'] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Filter fluent_cart/checkout_active_payment_methods: no cash (FluentCart's "Cash", offline_payment) while the
	 * cart buys a voucher. Only the checkout asks this with a cart: a payment an admin marks as paid, and the
	 * zero-total payment of an order paid in full by vouchers (order_data(); FluentCart skips this filter there,
	 * PaymentHelper.php 199) do not pass here, and a cart that spends a voucher cannot buy one.
	 *
	 * @param mixed $methods Payment method objects.
	 * @param mixed $data    cart.
	 * @return mixed
	 */
	public static function payment_methods( $methods, $data = array() ) {
		$cart = is_array( $data ) ? ( $data['cart'] ?? null ) : null;

		if ( ! is_array( $methods ) || ! is_object( $cart ) || ! self::buys_voucher( (array) $cart->cart_data ) ) {
			return $methods;
		}

		return array_filter( $methods, fn( $method ) => ! is_object( $method ) || ! method_exists( $method, 'getMeta' ) || self::COD !== $method->getMeta( 'slug' ) );
	}

	/**
	 * Action fluent_cart/before_payment_methods: the sentence above the payment methods while the cart buys a voucher,
	 * as FluentCart's own alert. FluentCart has no bank transfer method of its own (its Cash method is the one taken
	 * away), so card and the other online methods are what is left. It is written when the checkout loads.
	 *
	 * Shortcut: the sentence is not redrawn when the cart changes without a reload (a coupon applied or removed over AJAX),
	 * so it can show late or stay a moment; the methods themselves are always right, as the server filters them on every
	 * request. Upgrade only if FluentCart gets a hook that fires on a cart refresh.
	 *
	 * @param mixed $data cart (and context, in the modal).
	 */
	public static function payment_notice( $data = array() ) {
		$cart = is_array( $data ) ? ( $data['cart'] ?? null ) : null;

		if ( is_object( $cart ) && self::buys_voucher( (array) $cart->cart_data ) ) {
			echo '<div class="fct-alert nashenski-voucher-notice" role="status">' . esc_html__( 'Your cart contains a voucher. A voucher is paid in advance, so cash on delivery is not available. Choose card or another online payment.', 'nashenski-commerce' ) . '</div>';
		}
	}

	/**
	 * Filter fluent_cart/checkout/selected_payment_method: a cart that buys a voucher whose saved method is Cash (chosen
	 * before the voucher went in) gets the first method still offered, so the page does not arrive with none checked. Any
	 * other route is left alone: an add-on may return its own, outside the list, on purpose.
	 *
	 * @param mixed $selected Route of the method to check.
	 * @param mixed $data     cart and payment_methods (the list shown).
	 * @return mixed
	 */
	public static function selected_method( $selected, $data = array() ) {
		$cart = is_array( $data ) ? ( $data['cart'] ?? null ) : null;
		$list = is_array( $data ) && is_array( $data['payment_methods'] ?? null ) ? $data['payment_methods'] : array();

		if ( self::COD !== $selected || ! is_object( $cart ) || ! $list || ! self::buys_voucher( (array) $cart->cart_data ) ) {
			return $selected;
		}

		$first = reset( $list );

		return is_object( $first ) && method_exists( $first, 'getMeta' ) ? (string) $first->getMeta( 'route' ) : $selected;
	}

	/**
	 * The coupon a typed voucher code becomes: fixed, worth 0, last in order, stackable, for whoever holds the code.
	 *
	 * @param string $code Code as typed.
	 * @return array
	 */
	public static function coupon_data( $code ) {
		return array(
			'title'      => Credit::label(),
			'code'       => $code,
			'type'       => 'fixed',
			'amount'     => 0,
			'status'     => 'active',
			'stackable'  => 'yes',
			'priority'   => 999,
			'conditions' => array(),
		);
	}

	/**
	 * What Fluent_Credit::resolve() found: remembers the voucher codes FluentCart is applying to a cart now
	 * (keep() puts them back), and lets a voucher step aside beside another coupon. FluentCart keeps the
	 * coupons after the first one only when the first is stackable and they are too, so a voucher typed
	 * first would send a later promo code away. A voucher marked expired is left out of that check (and
	 * would be left out anyway, worth 0); it still shows in the cart. Alone it must stay valid: FluentCart
	 * answers a cart with no valid coupon with an error and never reaches keep().
	 *
	 * A cart that buys a voucher is refused every voucher and store credit (Fluent_Credit::refuse_when_buying()),
	 * so no code is kept for it.
	 *
	 * @param \FluentCart\App\Models\Coupon[] $vouchers Voucher coupons made now, by code as typed.
	 * @param int                             $others   Coupons that are not vouchers.
	 * @param object|null                     $cart     The cart whose coupons these are; null for the coupons of an order.
	 */
	public static function settle( array $vouchers, $others, $cart ) {
		$buying       = is_object( $cart ) && self::buys_voucher( (array) $cart->cart_data );
		self::$wanted = is_object( $cart ) && ! $buying ? array_keys( $vouchers ) : array();

		// A voucher that is refused for buying one says so, not that it expired.
		foreach ( $vouchers as $coupon ) {
			$coupon->status = $others && ! $buying ? 'expired' : 'active';
		}
	}

	/**
	 * What an order paid with vouchers: code => amount (order meta, set when the order was made).
	 *
	 * @param object $order FluentCart's order model.
	 * @return float[]
	 */
	public static function paid( $order ) {
		$map = is_object( $order ) && method_exists( $order, 'getMeta' ) ? $order->getMeta( Voucher::MAP, array() ) : array();

		return array_filter( array_map( 'floatval', is_array( $map ) ? $map : array() ) );
	}

	/**
	 * The usable vouchers among some codes: stored code => balance.
	 *
	 * @param array $codes Codes.
	 * @return float[]
	 */
	private static function balances( array $codes ) {
		$balances = array();

		foreach ( $codes as $code ) {
			$credit = Fluent_Credit::find( (string) $code );

			if ( $credit && $credit['voucher'] && $credit['balance'] > 0 && ! $credit['expired'] ) {
				$balances[ $credit['code'] ] = $credit['balance'];
			}
		}

		return $balances;
	}

	/**
	 * Action fluent_cart/checkout/cart_amount_updated, fired after FluentCart applied, removed or checked
	 * the coupons of a cart: puts back the voucher codes it just forgot (a coupon worth 0 is refused). A
	 * code the customer removed is not among the codes FluentCart applied, so it stays removed.
	 *
	 * @param array $data The cart under "cart".
	 */
	public static function keep( $data ) {
		$cart         = is_array( $data ) ? ( $data['cart'] ?? null ) : null;
		$wanted       = array_map( 'strval', self::$wanted );
		self::$wanted = array();

		if ( ! $wanted || ! is_object( $cart ) ) {
			return;
		}

		$have = array_map( 'strtolower', (array) $cart->coupons );
		$add  = array_filter( $wanted, fn( $code ) => ! in_array( strtolower( $code ), $have, true ) );

		if ( $add ) {
			$cart->coupons = array_merge( (array) $cart->coupons, $add );
			$cart->save();
		}
	}

	/**
	 * Filter fluent_cart/cart/estimated_total, after FluentCart's tax (priority 10): the vouchers of the
	 * cart pay part of the total with VAT, each at most its balance and what the vouchers before it left.
	 *
	 * @param int   $total Total in cents.
	 * @param array $data  The cart under "cart".
	 * @return int
	 */
	public static function cart_total( $total, $data ) {
		$cart = is_array( $data ) ? ( $data['cart'] ?? null ) : null;

		if ( ! is_object( $cart ) ) {
			return $total;
		}

		$hash                = (string) $cart->cart_hash;
		self::$paid[ $hash ] = self::would_pay( $cart, $total );

		if ( ! self::$paid[ $hash ] ) {
			return $total;
		}

		return (int) $total - (int) round( array_sum( self::$paid[ $hash ] ) * 100 );
	}

	/**
	 * What the vouchers of a cart would pay of an amount, worked out as cart_total() works it out (each voucher at
	 * most its balance and what the vouchers before it left; none for a cart with a subscription or one that buys
	 * a voucher) and kept nowhere.
	 *
	 * @param object $cart  FluentCart's cart.
	 * @param int    $cents Amount to pay, in cents, after VAT.
	 * @return float[] Code => amount paid, only the vouchers that pay something.
	 */
	public static function would_pay( $cart, $cents ) {
		if ( ! is_object( $cart ) || ! (array) $cart->coupons || $cents <= 0 || ! self::usable( $cart ) || self::buys_voucher( (array) $cart->cart_data ) ) {
			return array();
		}

		return array_filter( Voucher::split( $cents / 100, self::balances( (array) $cart->coupons ) ) );
	}

	/**
	 * Action fluent_cart/checkout/before_summary_total: a row for each voucher, as FluentCart draws its own
	 * post-tax rows (prorate credit, manual discount).
	 *
	 * @param array $data The cart under "cart".
	 */
	public static function summary_rows( $data ) {
		$cart = is_array( $data ) ? ( $data['cart'] ?? null ) : null;

		if ( ! is_object( $cart ) || ! (array) $cart->coupons ) {
			return;
		}

		$cart->getEstimatedTotal();

		foreach ( self::$paid[ (string) $cart->cart_hash ] ?? array() as $code => $amount ) {
			echo '<li><span class="fct_summary_label">' . esc_html( Voucher::paid_label( $code ) ) . '</span><span class="fct_summary_value">-' . esc_html( \FluentCart\App\Helpers\Helper::toDecimal( (int) round( $amount * 100 ) ) ) . '</span></li>';
		}
	}

	/**
	 * Filter fluent_cart/checkout/order_data, after FluentCart worked the totals out: what the vouchers pay
	 * goes into manual_discount_total (a post-tax adjustment, the VAT stays on the full price) and
	 * total_amount drops by it; the codes and amounts stay in the order's config. An order that is paid in
	 * full by vouchers goes through FluentCart's offline payment, which settles a total of 0 without a gateway.
	 *
	 * @param array $order_data Prepared order data.
	 * @param array $context    items and args (the cart's coupons under args.applied_coupons).
	 * @return array
	 */
	public static function order_data( $order_data, $context = array() ) {
		self::$placing = array();
		$total         = (int) ( $order_data['total_amount'] ?? 0 );
		$codes         = array_keys( (array) ( ( (array) ( $context['args'] ?? array() ) )['applied_coupons'] ?? array() ) );
		$balances      = $total > 0 && 'payment' === ( $order_data['type'] ?? 'payment' ) ? self::balances( $codes ) : array();
		$cents         = array_filter( array_map( fn( $amount ) => (int) round( $amount * 100 ), Voucher::split( $total / 100, $balances ) ) );

		if ( ! $cents ) {
			return $order_data;
		}

		$order_data['total_amount']                 = $total - array_sum( $cents );
		$order_data['manual_discount_total']        = (int) ( $order_data['manual_discount_total'] ?? 0 ) + array_sum( $cents );
		$order_data['config']                       = (array) ( $order_data['config'] ?? array() );
		$order_data['config']['nashenski_vouchers'] = $cents;
		self::$placing                              = $cents;

		if ( $order_data['total_amount'] <= 0 ) {
			$order_data['payment_method']       = 'offline_payment';
			$order_data['payment_method_title'] = class_exists( '\FluentCart\App\Services\Payments\PaymentHelper' ) ? \FluentCart\App\Services\Payments\PaymentHelper::getGatewayTitle( 'offline_payment' ) : '';
		}

		return $order_data;
	}

	/**
	 * Actions wp_ajax(_nopriv)_fluent_cart_place_order, before FluentCart's handler: when vouchers pay the
	 * whole cart, FluentCart's checkout page shows a total of 0 and hides the payment methods, so the order
	 * is posted without one, and PaymentHelper::validateAndGetPayMethod() (it decides a zero payment from
	 * the items and delivery, not from our post-tax part) answers "No valid payment method found". The
	 * request gets a method FluentCart accepts: its zero-payment one when that is turned on, else the first
	 * that is. order_data() then moves the order to the offline payment, which settles a total of 0.
	 */
	public static function pay_method() {
		$app  = '\FluentCart\App\App';
		$cart = class_exists( '\FluentCart\App\Helpers\CartHelper' ) ? \FluentCart\App\Helpers\CartHelper::getCart() : null;

		if ( ! class_exists( $app ) || ! is_object( $cart ) || '' !== (string) $app::request()->get( '_fct_pay_method' ) ) {
			return;
		}

		// The total as the customer saw it: after our part, which is then kept for this cart.
		if ( $cart->getEstimatedTotal() > 0 || ! ( self::$paid[ (string) $cart->cart_hash ] ?? array() ) ) {
			return;
		}

		$enabled = Fluent_Gateways::enabled();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- FluentCart's own filter, applied as its checkout applies it.
		$method = (string) apply_filters( 'fluent_cart/default_payment_method_for_zero_payment', 'offline_payment', array() );
		$method = isset( $enabled[ $method ] ) ? $method : (string) array_key_first( $enabled );

		if ( '' !== $method ) {
			$app::request()->set( '_fct_pay_method', $method );
		}
	}

	/**
	 * Action fluent_cart/order/after_items_calculated: the order exists, so what it paid with vouchers goes
	 * to its meta (Voucher::MAP), where the documents, the NRA file and Fluent_Credit::spend() read it.
	 *
	 * @param array $data The order under "order".
	 */
	public static function keep_payments( $data ) {
		$order         = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$cents         = self::$placing;
		self::$placing = array();

		// An order without vouchers gets no meta, unless an earlier attempt of it (a retried payment) had some.
		if ( is_object( $order ) && method_exists( $order, 'updateMeta' ) && ( $cents || $order->getMeta( Voucher::MAP ) ) ) {
			$order->updateMeta( Voucher::MAP, array_map( fn( $paid ) => number_format( $paid / 100, 2, '.', '' ), $cents ) );
		}
	}

	/**
	 * Our view of the FluentCart order in event data.
	 *
	 * @param mixed $data Event data (the order model under "order").
	 * @return \Nashenski\Store\Fluent_Order|false
	 */
	private static function view( $data ) {
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$id    = is_object( $model ) ? (int) ( $model->id ?? 0 ) : 0;

		return $id > 0 ? Orders::get( Orders::PREFIX . $id ) : false;
	}

	/**
	 * The vouchers an order made (Voucher::CODES), an empty list for an order that made none.
	 *
	 * @param \Nashenski\Store\Fluent_Order $view Order.
	 * @return array[]
	 */
	private static function codes( $view ) {
		$codes = $view->get_meta( Voucher::CODES );

		return is_array( $codes ) ? $codes : array();
	}

	/**
	 * Action fluent_cart/order_paid (also an order an admin marked paid later): makes the voucher credits
	 * of the order once, one for each unit of a voucher line, and their PDF. It runs before FluentCart's
	 * paid email (priority 999), and Documents\Fluent_Customer::attach() puts the PDF on that email. Only
	 * when the shop has turned the paid email off is the PDF mailed here. A line that should have made
	 * vouchers and did not, a product that looks like a voucher but is not set as one, or a voucher line that
	 * was charged VAT, gets an order note (the voucher amounts do not change).
	 *
	 * @param array $data The order under "order".
	 */
	public static function make_codes( $data ) {
		self::forget_orders();

		$view = self::view( $data );

		if ( ! $view || $view->get_meta( Voucher::CODES ) || 'canceled' === $view->get_status() ) {
			return;
		}

		$until = Voucher::valid_until( time() );
		$made  = array();
		$want  = 0;
		$seen  = false;
		$taxed = 0.0;

		try {
			foreach ( $view->get_items() as $line ) {
				if ( ! self::is_line( $line ) ) {
					continue;
				}

				$seen    = true;
				$taxed  += (float) $line->get_total_tax();
				$amounts = Voucher::unit_amounts( (float) $line->get_total() + (float) $line->get_total_tax(), abs( (int) $line->get_quantity() ) );
				$want   += count( $amounts );

				foreach ( $amounts as $amount ) {
					$credit = Fluent_Credit::find( Fluent_Credit::create( $amount, '', $until, 'VC' ) );

					if ( ! $credit ) {
						continue;
					}

					update_post_meta( $credit['id'], Voucher::META, $view->meta_owner() );
					$made[] = array(
						'id'     => $credit['id'],
						'code'   => strtoupper( $credit['code'] ),
						'amount' => $amount,
						'until'  => $until,
					);
				}
			}
		} catch ( \Throwable $e ) {
			Shop::log( sprintf( 'The vouchers of order #%s were not all made: %s', $view->get_order_number(), $e->getMessage() ) );
		}

		if ( $made ) {
			$view->update_meta_data( Voucher::CODES, $made );
			$view->save();
			/* translators: %s: voucher codes */
			$view->add_order_note( sprintf( __( 'Vouchers made: %s.', 'nashenski-commerce' ), implode( ', ', array_column( $made, 'code' ) ) ) );

			if ( self::write_file( $view ) && ! self::paid_mail_on() ) {
				self::send( $view, false );
			}
		}

		if ( count( $made ) < $want ) {
			/* translators: 1: vouchers made, 2: vouchers the order should have made */
			self::note_once( $view, 'short', sprintf( __( 'Not all vouchers were made: %1$d of %2$d. The reason is in the logs, under Nashenski Commerce.', 'nashenski-commerce' ), count( $made ), $want ) );
		}

		// The no-VAT mark can fail without a sign (FluentCart changes, or a category tax override applies): say so, without naming a cause.
		if ( $taxed > 0 && self::note_once( $view, 'vat', __( 'VAT was charged on a voucher line of this order, but vouchers are sold without VAT. Check the product\'s tax settings and any FluentCart category tax override.', 'nashenski-commerce' ) ) ) {
			Shop::log( sprintf( 'VAT was charged on a voucher line of order #%s. Check the product\'s tax settings and any FluentCart category tax override.', $view->get_order_number() ) );
		}

		$tax = $seen ? null : self::looks_like_voucher( $view );

		if ( null !== $tax ) {
			self::note_once(
				$view,
				'looks',
				$tax > 0
					? __( 'This order has a product that looks like a voucher, but the product is not set to sell vouchers, so no voucher was made and VAT was charged. Open the product, its Voucher tab, and tick "This product sells vouchers".', 'nashenski-commerce' )
					: __( 'This order has a product that looks like a voucher, but the product is not set to sell vouchers, so no voucher was made. Open the product, its Voucher tab, and tick "This product sells vouchers".', 'nashenski-commerce' )
			);
		}
	}

	/**
	 * Action fluent_cart/order_paid with the module off (the other hooks here do not run): an order of a
	 * voucher product gets a note that no voucher was made.
	 *
	 * @param array $data The order under "order".
	 */
	public static function off_note( $data ) {
		$view = Credit::enabled() ? false : self::view( $data );

		foreach ( $view ? $view->get_items() : array() as $line ) {
			if ( self::is_line( $line ) ) {
				self::note_once( $view, 'off', __( 'This order has a voucher product, but the Extended Coupons module is off, so no voucher was made. Turn the module on in the Nashenski Commerce settings.', 'nashenski-commerce' ) );
				return;
			}
		}
	}

	/**
	 * Writes an order note about the vouchers of an order, once per order and reason: a paid event that
	 * fires again (a retried payment) does not write it twice, and a second reason still gets its note.
	 *
	 * @param \Nashenski\Store\Fluent_Order $view   Order.
	 * @param string                        $reason short, looks, off or vat.
	 * @param string                        $note   Note.
	 * @return bool Whether the note was written now (false: this reason was noted before).
	 */
	private static function note_once( $view, $reason, $note ) {
		$noted = (array) $view->get_meta( self::NOTED );

		if ( in_array( $reason, $noted, true ) ) {
			return false;
		}

		$noted[] = $reason;
		$view->update_meta_data( self::NOTED, array_values( array_filter( $noted ) ) );
		$view->save();
		$view->add_order_note( $note );

		return true;
	}

	/**
	 * The tax of the order's product lines that are not voucher products but are named like one.
	 *
	 * @param \Nashenski\Store\Fluent_Order $view Order.
	 * @return float|null Null when no line is named like a voucher.
	 */
	private static function looks_like_voucher( $view ) {
		$tax = null;

		foreach ( $view->get_items() as $line ) {
			if ( 'line_item' === $line->get_type() && 1 === preg_match( self::LOOKS, (string) $line->get_name() ) ) {
				$tax = (float) $tax + (float) $line->get_total_tax();
			}
		}

		return $tax;
	}

	/**
	 * Whether FluentCart sends its "paid" email to the customer, the one that carries the voucher PDF. With
	 * a FluentCart that cannot tell, yes (the PDF is then never mailed twice).
	 *
	 * @return bool
	 */
	private static function paid_mail_on() {
		$class = '\FluentCart\App\Services\Email\EmailNotifications';

		return ! method_exists( $class, 'activeNotificationNamesOfEvent' ) || in_array( 'order_paid_customer', $class::activeNotificationNamesOfEvent( 'order_paid' ), true );
	}

	/**
	 * The vouchers a FluentCart customer bought: the credits their own selling orders made (Voucher::CODES).
	 * A voucher is a bearer code, so this is for the buyer's own page only. Only a credit whose own mark names
	 * the order that lists it counts.
	 *
	 * @param int $customer_id FluentCart customer id.
	 * @return array[] Rows as Fluent_Credit::row().
	 */
	public static function bought_by( $customer_id ) {
		$rows = array();

		foreach ( self::orders_with_vouchers( $customer_id ) as $order_id => $view ) {
			foreach ( self::codes( $view ) as $code ) {
				$credit = (int) ( $code['id'] ?? 0 );

				if ( Fluent_Credit::TYPE === get_post_type( $credit ) && 'publish' === get_post_status( $credit ) ) {
					$row = Fluent_Credit::row( $credit );

					if ( $row['voucher'] === $order_id ) {
						$rows[ $credit ] = $row;
					}
				}
			}
		}

		return $rows;
	}

	/**
	 * The voucher PDFs a FluentCart customer can download: one entry (Voucher::pdf_entry()) for each of their own
	 * orders that made vouchers, newest first, for the customer's portal page.
	 *
	 * @param int $customer_id FluentCart customer id.
	 * @return array[]
	 */
	public static function pdf_entries( $customer_id ) {
		return array_values( array_filter( array_map( array( Voucher::class, 'pdf_entry' ), self::orders_with_vouchers( $customer_id ) ) ) );
	}

	/**
	 * A FluentCart customer's own orders that made vouchers (Voucher::CODES is set), newest first, as order views. The
	 * query keeps the orders that have the meta, so the newest 100 of them are read whatever else the customer bought,
	 * as on WooCommerce (Woo_Voucher::orders_with_vouchers()). Read once a request: the portal page asks for the
	 * credits and for the PDFs of the same orders (forget_orders() makes it read again).
	 *
	 * Only the newest 100 are read (a shortcut: upgrade when a customer buys more than that).
	 *
	 * @param int $customer_id FluentCart customer id.
	 * @return \Nashenski\Store\Fluent_Order[] By FluentCart order id.
	 */
	private static function orders_with_vouchers( $customer_id ) {
		$id = (int) $customer_id;

		if ( $id < 1 || ! class_exists( '\FluentCart\App\Models\Order' ) ) {
			return array();
		}

		if ( ! isset( self::$sold[ $id ] ) ) {
			$views = array();
			$found = \FluentCart\App\Models\Order::query()
				->where( 'customer_id', $id )
				->whereHas(
					'orderMeta',
					function ( $meta ) {
						$meta->where( 'meta_key', Voucher::CODES );
					}
				)
				->orderBy( 'id', 'DESC' )
				->limit( 100 )
				->get();

			foreach ( $found as $order ) {
				$view = Orders::get( Orders::PREFIX . (int) $order->id );

				if ( $view ) {
					$views[ (int) $order->id ] = $view;
				}
			}

			krsort( $views );
			self::$sold[ $id ] = $views;
		}

		return self::$sold[ $id ];
	}

	/**
	 * The orders of a customer that made vouchers are read again by the next ask (an order was paid, closed or changed).
	 */
	public static function forget_orders() {
		self::$sold = array();
	}

	/**
	 * Makes the PDF of the order's vouchers; a failure is logged and noted, never thrown.
	 *
	 * @param \Nashenski\Store\Fluent_Order $view Selling order.
	 * @return bool
	 */
	private static function write_file( $view ) {
		$rows = array();

		foreach ( self::codes( $view ) as $row ) {
			$rows[] = array(
				'code'   => $row['code'],
				'amount' => Shop::price( $row['amount'], $view->get_currency() ),
				'until'  => '' !== $row['until'] ? Voucher_Style::date( $row['until'] ) : '',
			);
		}

		try {
			return (bool) Voucher::write_pdf( $view, $rows );
		} catch ( \Throwable $e ) {
			Shop::log( sprintf( 'The voucher PDF of order #%s was not made: %s', $view->get_order_number(), $e->getMessage() ) );
			/* translators: %s: the error */
			$view->add_order_note( sprintf( __( 'The voucher PDF was not made: %s. Use "Send the vouchers again" to try once more.', 'nashenski-commerce' ), $e->getMessage() ) );

			return false;
		}
	}

	/**
	 * Actions fluent_cart/order_status_changed_to_canceled and fluent_cart/order_fully_refunded: a cancelled or
	 * fully refunded selling order takes back what its vouchers have left; what was spent stays spent.
	 *
	 * @param array $data The order under "order".
	 */
	public static function close( $data ) {
		self::forget_orders();

		$view   = self::view( $data );
		$closed = array();

		foreach ( $view ? self::codes( $view ) : array() as $row ) {
			$id = (int) ( $row['id'] ?? 0 );

			if ( Fluent_Credit::TYPE === get_post_type( $id ) && (float) get_post_meta( $id, Fluent_Credit::BALANCE, true ) > 0 ) {
				update_post_meta( $id, Fluent_Credit::BALANCE, 0 );
				$closed[] = $row['code'];
			}
		}

		if ( $closed ) {
			/* translators: %s: voucher codes */
			$view->add_order_note( sprintf( __( 'The order was cancelled or refunded, so what is left on its vouchers is 0: %s.', 'nashenski-commerce' ), implode( ', ', $closed ) ) );
		}
	}

	/**
	 * The link to the PDF on the thank-you page and in the customer portal. Storage::download() checks the
	 * nonce and that the logged-in customer owns the order (a guest needs the signed link).
	 *
	 * @param \Nashenski\Store\Fluent_Order $view Order.
	 * @return string HTML, '' without a file.
	 */
	public static function download_link( $view ) {
		if ( ! $view->get_meta( Voucher::FILE ) ) {
			return '';
		}

		return '<p><a target="_blank" href="' . esc_url( Storage::order_document_url( $view, Voucher::FILE ) ) . '" class="nashenski-ui button nashenski-docs__button">' . esc_html__( 'Download the vouchers', 'nashenski-commerce' ) . '</a></p>';
	}

	/**
	 * FluentCart order screen: the vouchers the order made, with a button to send them again. FluentCart
	 * draws the widget with innerHTML, so a plain form posts to admin-post.php.
	 *
	 * @param mixed $widgets Widgets.
	 * @param array $data    order_id and order (FluentCart's order).
	 * @return array
	 */
	public static function order_widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$view    = current_user_can( Shops::capability() ) ? self::view( $data ) : false;
		$codes   = $view ? self::codes( $view ) : array();

		if ( ! $codes ) {
			return $widgets;
		}

		$list = '';

		foreach ( $codes as $row ) {
			$list .= '<li><code>' . esc_html( $row['code'] ) . '</code> ' . esc_html( Shop::price( $row['amount'], $view->get_currency() ) ) . '</li>';
		}

		$widgets[] = array(
			'type'    => 'html',
			'title'   => __( 'Vouchers', 'nashenski-commerce' ),
			'content' => '<ul>' . $list . '</ul><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="' . esc_attr( self::RESEND ) . '">'
				. '<input type="hidden" name="nashenski_voucher_order" value="' . esc_attr( (string) $view->meta_owner() ) . '">'
				. wp_nonce_field( self::RESEND, '_wpnonce', true, false )
				. '<p><button type="submit" class="el-button el-button--small">' . esc_html__( 'Send the vouchers again', 'nashenski-commerce' ) . '</button></p></form>',
		);

		return $widgets;
	}

	/**
	 * The widget's button: makes the PDF again and mails it to the customer.
	 */
	public static function resend() {
		if ( ! current_user_can( Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ) );
		}
		check_admin_referer( self::RESEND );

		$order_id = isset( $_POST['nashenski_voucher_order'] ) ? absint( $_POST['nashenski_voucher_order'] ) : 0;

		$view = Orders::get( Orders::PREFIX . $order_id );

		if ( $view && $view->get_meta( Voucher::CODES ) && self::write_file( $view ) ) {
			self::send( $view );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=fluent-cart#/orders/' . $order_id . '/view' ) );
		exit;
	}

	/**
	 * Mails the voucher PDF to the order's customer (site language).
	 *
	 * @param \Nashenski\Store\Fluent_Order $view  Selling order.
	 * @param bool                          $again Whether this is a second mailing (the admin's button).
	 * @return bool Whether wp_mail took it.
	 */
	private static function send( $view, $again = true ) {
		$to   = $view->get_billing_email();
		$path = get_attached_file( (int) $view->get_meta( Voucher::FILE ) );

		if ( ! is_email( $to ) || ! is_string( $path ) || ! file_exists( $path ) ) {
			$view->add_order_note( __( 'The vouchers were not sent: the order has no customer email or no PDF.', 'nashenski-commerce' ) );

			return false;
		}

		$sent = \Nashenski\Core\Text::in_locale(
			get_locale(),
			function () use ( $view, $to, $path ) {
				$number = $view->get_order_number();
				/* translators: 1: site title, 2: order number */
				$subject = sprintf( __( '%1$s: the vouchers of order #%2$s', 'nashenski-commerce' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ), $number );
				/* translators: %s: order number */
				$body = sprintf( __( 'The vouchers of order #%s are attached.', 'nashenski-commerce' ), $number );
				$name = \Nashenski\Documents\File_Name::for_record( $view, Voucher::FILE );

				return wp_mail( $to, $subject, $body, array(), '' !== $name ? array( $name => $path ) : array( $path ) );
			}
		);

		if ( $sent ) {
			$view->add_order_note( $again ? __( 'Vouchers sent to the customer again.', 'nashenski-commerce' ) : __( 'Vouchers sent to the customer.', 'nashenski-commerce' ) );
		}

		return (bool) $sent;
	}
}
