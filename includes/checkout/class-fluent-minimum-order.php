<?php
/**
 * Minimum order amount at the FluentCart cart and checkout.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

use FluentCart\App\Helpers\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart's side of Minimum_Order (docs/plans/fluentcart.md, F4): the same setting and text. The goods
 * count as paid: products after coupons, with VAT (FluentCart adds VAT on top only when the shop enters
 * prices without it), without delivery, all in cents. The cart page, the cart drawer and the checkout
 * summary say what is missing; Place Order is refused.
 */
class Fluent_Minimum_Order {

	/**
	 * Hooks FluentCart's cart and checkout.
	 */
	public static function start() {
		add_filter( 'fluent_cart/checkout/validate_before_process', array( __CLASS__, 'validate' ) );
		// The summary is drawn again when a coupon or a quantity changes; so is the cart page's after-items box.
		add_action( 'fluent_cart/checkout/before_summary_total', array( __CLASS__, 'summary_line' ) );
		add_action( 'fluent_cart/cart_page/after_items', array( __CLASS__, 'cart_notice' ) );
		add_action( 'fluent_cart/cart_drawer/after_items', array( __CLASS__, 'cart_notice' ) );
	}

	/**
	 * The goods of a cart in cents: each line's price less its discount, plus the VAT FluentCart adds on top.
	 *
	 * @param object $cart FluentCart cart.
	 * @return int
	 */
	public static function goods( $cart ) {
		$goods = 0;

		// As FluentCart's OrderService::getItemsAmountTotal() counts them.
		foreach ( (array) $cart->cart_data as $item ) {
			$goods += (int) round( (float) ( $item['subtotal'] ?? 0 ) - (float) ( $item['discount_total'] ?? 0 ) );
		}

		// Products only: shipping and fee taxes are kept apart (TaxCalculator::getExclusiveTaxTotal()).
		return $goods + (int) ( ( (array) $cart->checkout_data )['tax_data']['exclusive_tax_total'] ?? 0 );
	}

	/**
	 * The refusal for a cart; '' for no cart, an empty one, or with no minimum.
	 *
	 * @param mixed $cart FluentCart cart.
	 * @return string Plain text.
	 */
	public static function for_cart( $cart ) {
		$minimum = (int) round( Minimum_Order::amount() * 100 );

		if ( $minimum <= 0 || ! is_object( $cart ) || empty( $cart->cart_data ) ) {
			return '';
		}

		$short = $minimum - self::goods( $cart );

		return $short > 0 ? Minimum_Order::message( self::price( $short ), self::price( $minimum ) ) : '';
	}

	/**
	 * Filter fluent_cart/checkout/validate_before_process: Place Order stops with the text.
	 *
	 * @param mixed $valid True or an earlier WP_Error.
	 * @return mixed
	 */
	public static function validate( $valid ) {
		if ( is_wp_error( $valid ) || ! class_exists( \FluentCart\App\Helpers\CartHelper::class ) ) {
			return $valid;
		}

		$message = self::for_cart( \FluentCart\App\Helpers\CartHelper::getCart() );

		return '' === $message ? $valid : new \WP_Error( 'nashenski_minimum_order', $message );
	}

	/**
	 * Action fluent_cart/checkout/before_summary_total: the text above the total.
	 *
	 * @param mixed $data cart.
	 */
	public static function summary_line( $data ) {
		$message = self::for_cart( ( (array) $data )['cart'] ?? null );

		if ( '' !== $message ) {
			printf( '<li class="nashenski-minimum-order"><div class="fct-alert" role="status">%s</div></li>', esc_html( $message ) );
		}
	}

	/**
	 * Actions fluent_cart/cart_page/after_items and fluent_cart/cart_drawer/after_items: the text under the items.
	 *
	 * @param mixed $data cart.
	 */
	public static function cart_notice( $data ) {
		$message = self::for_cart( ( (array) $data )['cart'] ?? null );

		if ( '' !== $message ) {
			printf( '<div class="fct-alert nashenski-minimum-order" role="status">%s</div>', esc_html( $message ) );
		}
	}

	/**
	 * Cents as FluentCart writes a price, plain text (it writes some currency signs as HTML entities).
	 *
	 * @param int $cents Amount in cents.
	 * @return string
	 */
	private static function price( $cents ) {
		return html_entity_decode( wp_strip_all_tags( Helper::toDecimal( $cents ) ), ENT_QUOTES, 'UTF-8' );
	}
}
