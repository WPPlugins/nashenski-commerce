<?php
/**
 * Hides wallet express buttons (Apple Pay, Google Pay, Link) when the order would go by courier.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Wallet express buttons skip the checkout form, so the courier picker (office, locker, address)
 * never runs and the order is refused at the end. The buttons are hidden when the cart, or the
 * product on a product page, needs shipping and the store has an enabled courier method in any
 * shipping zone. The zone level is on purpose: the wallet sheet lets the buyer change the address,
 * so the courier rates can appear after the button was shown. Only the gateways' own filters are
 * used; a filter of a gateway that is not active never runs.
 */
class Express_Buttons {

	/**
	 * Action name nobody fires: a PayPal Payments button moved here is never printed.
	 */
	const NOWHERE = 'nashenski_express_buttons_hidden';

	/**
	 * Whether the store has an enabled courier method, worked out once per request.
	 *
	 * @var bool|null
	 */
	private static $store_has_courier = null;

	/**
	 * Hooks the gateways' express button filters.
	 */
	public function __construct() {
		// WooCommerce Stripe Gateway (also the block cart and checkout: shouldShowExpressCheckoutButton).
		add_filter( 'wc_stripe_hide_payment_request_on_product_page', array( __CLASS__, 'hide_on_product' ), 20 );
		add_filter( 'wc_stripe_show_payment_request_on_cart', array( __CLASS__, 'show_for_cart' ), 20 );
		add_filter( 'wc_stripe_show_payment_request_on_checkout', array( __CLASS__, 'show_for_cart' ), 20 );
		// WooPayments.
		add_filter( 'wcpay_payment_request_is_product_supported', array( __CLASS__, 'show_for_product' ), 20, 2 );
		add_filter( 'wcpay_payment_request_is_cart_supported', array( __CLASS__, 'show_for_cart' ), 20 );
		// WooCommerce PayPal Payments: Apple Pay and Google Pay on the product page, cart and mini cart.
		add_filter( 'woocommerce_paypal_payments_applepay_render_hook_product', array( __CLASS__, 'product_hook' ), 20 );
		add_filter( 'woocommerce_paypal_payments_googlepay_single_product_button_render_hook', array( __CLASS__, 'product_hook' ), 20 );
		add_filter( 'woocommerce_paypal_payments_applepay_cart_button_render_hook', array( __CLASS__, 'cart_hook' ), 20 );
		add_filter( 'woocommerce_paypal_payments_googlepay_cart_button_render_hook', array( __CLASS__, 'cart_hook' ), 20 );
		add_filter( 'woocommerce_paypal_payments_applepay_minicart_button_render_hook', array( __CLASS__, 'cart_hook' ), 20 );
		add_filter( 'woocommerce_paypal_payments_googlepay_minicart_button_render_hook', array( __CLASS__, 'cart_hook' ), 20 );
	}

	/**
	 * Whether the express buttons are hidden: the product (or the cart, without a product) needs
	 * shipping and the store has an enabled courier method.
	 *
	 * @param \WC_Product|null|false $product The product of a product page; anything else checks the cart.
	 * @return bool
	 */
	public static function hide( $product = null ) {
		$is_product = $product instanceof \WC_Product;
		$ships      = $is_product ? $product->needs_shipping() : ( WC()->cart && WC()->cart->needs_shipping() );

		/**
		 * Whether wallet express buttons (Apple Pay, Google Pay, Link) are hidden. False shows them
		 * again, for example for a store that delivers such orders some other way.
		 *
		 * @param bool             $hide    True when the order needs shipping and the store has a courier method.
		 * @param \WC_Product|null $product The product of a product page, or null for the cart.
		 */
		return (bool) apply_filters( 'nashenski_hide_express_buttons', $ships && self::store_has_courier(), $is_product ? $product : null );
	}

	/**
	 * Whether any shipping zone, or the "rest of the world" zone, has an enabled courier method.
	 *
	 * @return bool
	 */
	public static function store_has_courier() {
		if ( null === self::$store_has_courier ) {
			self::$store_has_courier = false;
			if ( ! \Nashenski\Core\Settings::any_courier() ) {
				return false;
			}
			// The zones' method rows only: building every method (as WC_Shipping_Zones::get_zones() does) costs too much on each page.
			$store = \WC_Data_Store::load( 'shipping-zone' );
			$ids   = array_merge( array( 0 ), array_map( fn( $zone ) => (int) $zone->zone_id, $store->get_zones() ) );

			foreach ( $ids as $id ) {
				foreach ( $store->get_methods( $id, true ) as $row ) {
					$courier = Pickers::courier_of( $row->method_id );
					if ( $courier && 'yes' === \Nashenski\Core\Settings::get( 'modules', $courier ) ) {
						self::$store_has_courier = true;
						break 2;
					}
				}
			}
		}

		return self::$store_has_courier;
	}

	/**
	 * Stripe: hides the buttons on a product page.
	 *
	 * @param bool $hide Whether Stripe hides them.
	 * @return bool
	 */
	public static function hide_on_product( $hide ) {
		return $hide || self::hide( wc_get_product() );
	}

	/**
	 * WooPayments: the product page buttons.
	 *
	 * @param bool             $show    Whether the product is supported.
	 * @param \WC_Product|null $product Product.
	 * @return bool
	 */
	public static function show_for_product( $show, $product = null ) {
		return $show && ! self::hide( $product );
	}

	/**
	 * Stripe and WooPayments: the cart and checkout buttons.
	 *
	 * @param bool $show Whether the gateway shows them.
	 * @return bool
	 */
	public static function show_for_cart( $show ) {
		return $show && ! self::hide();
	}

	/**
	 * PayPal Payments: the action that prints the product page button.
	 *
	 * @param string $hook Action name.
	 * @return string
	 */
	public static function product_hook( $hook ) {
		return self::hide( wc_get_product() ) ? self::NOWHERE : $hook;
	}

	/**
	 * PayPal Payments: the action that prints the cart or mini cart button.
	 *
	 * @param string $hook Action name.
	 * @return string
	 */
	public static function cart_hook( $hook ) {
		return self::hide() ? self::NOWHERE : $hook;
	}
}
