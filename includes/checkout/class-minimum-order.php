<?php
/**
 * Minimum order amount.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * One shop-wide minimum (Checkout settings, checkout.minimum_order; empty or 0 is off). The goods count
 * as paid: products with VAT, after coupons, without delivery. The cart, the classic and the block
 * checkout show what is missing and refuse the order; Quick_Order refuses with the same text.
 */
class Minimum_Order {

	/**
	 * Hooks the cart and classic checkout (notices) and the block cart and checkout (Store API errors).
	 */
	public function __construct() {
		// Cart page, classic checkout page and classic checkout submit (WC_Checkout::validate_checkout()).
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart' ) );
		// The classic checkout swaps its form for "There are some issues with the items in your cart": the reason shows there too.
		add_action( 'woocommerce_cart_has_errors', array( self::class, 'show_on_checkout' ) );
		add_action( 'woocommerce_store_api_cart_errors', array( self::class, 'check_store_api' ), 10, 2 );
	}

	/**
	 * The minimum, 0.0 when off.
	 *
	 * @return float
	 */
	public static function amount() {
		$amount = \Nashenski\Core\Settings::get( 'checkout', 'minimum_order', '' );

		return is_numeric( $amount ) && (float) $amount > 0 ? (float) $amount : 0.0;
	}

	/**
	 * What the shopper reads when goods of this value are under the minimum, '' when they are not (or it is off).
	 *
	 * @param float $goods Products with VAT, after coupons.
	 * @return string Plain text.
	 */
	public static function refusal( $goods ) {
		$minimum = self::amount();
		// In cents (or the shop's smallest unit), so no two floats are compared.
		$scale = 10 ** wc_get_price_decimals();
		$short = (int) round( $minimum * $scale ) - (int) round( (float) $goods * $scale );

		if ( $minimum <= 0 || $short <= 0 ) {
			return '';
		}

		return self::message( self::price( $short / $scale ), self::price( $minimum ) );
	}

	/**
	 * The refusal text from two prices already formatted (shared with Fluent_Minimum_Order).
	 *
	 * @param string $short   What is missing.
	 * @param string $minimum The minimum.
	 * @return string
	 */
	public static function message( $short, $minimum ) {
		/* translators: 1: amount still missing, 2: minimum order amount */
		return sprintf( __( 'Add %1$s more to place an order. The minimum order is %2$s.', 'nashenski-commerce' ), $short, $minimum );
	}

	/**
	 * The refusal for a cart; '' for an empty cart or with no minimum.
	 *
	 * @param mixed $cart Cart.
	 * @return string
	 */
	public static function for_cart( $cart ) {
		if ( ! $cart instanceof \WC_Cart || $cart->is_empty() || self::amount() <= 0 ) {
			return '';
		}

		// shortcut: the cart total is compared as if it were in the shop currency; convert the minimum when a shop runs a currency switcher.
		return self::refusal( (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax() );
	}

	/**
	 * The refusal for a quantity of one product (the quick order from a product page).
	 *
	 * @param \WC_Product $product  Product.
	 * @param int         $quantity Quantity.
	 * @return string
	 */
	public static function for_product( $product, $quantity ) {
		return self::amount() > 0 ? self::refusal( wc_get_price_including_tax( $product, array( 'qty' => $quantity ) ) ) : '';
	}

	/**
	 * Cart and classic checkout: an error notice, which stops the classic checkout.
	 */
	public static function check_cart() {
		$message = self::for_cart( WC()->cart );

		if ( '' !== $message ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Prints the notices on the classic checkout's cart errors screen, when the minimum is one of them.
	 */
	public static function show_on_checkout() {
		if ( '' !== self::for_cart( WC()->cart ) ) {
			wc_print_notices();
		}
	}

	/**
	 * Block cart and checkout: a cart error, which WooCommerce shows and will not place.
	 *
	 * @param \WP_Error $errors Cart errors.
	 * @param \WC_Cart  $cart   Cart.
	 */
	public static function check_store_api( $errors, $cart ) {
		$message = self::for_cart( $cart );

		if ( '' !== $message && $errors instanceof \WP_Error ) {
			$errors->add( 'nashenski_minimum_order', $message );
		}
	}

	/**
	 * A price as plain text (the block checkout and the quick order form show text, not HTML).
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function price( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
