<?php
/**
 * Courier logos and the cart and checkout page test. The logos are placed by assets/js/pickers.js
 * (WooCommerce) and assets/js/pickers-fluent.js (FluentCart).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Courier logos and the cart and checkout page test.
 */
class Courier_Logos {
	/**
	 * Logo URL per courier slug (the part after "nashenski_" in the shipping method ID).
	 */
	public static function get_logos() {
		$dir   = nashenski()->base_path() . 'assets/images/couriers/';
		$url   = nashenski()->base_url() . 'assets/images/couriers/';
		$logos = array();

		foreach ( \Nashenski\Core\Commerce::COURIERS as $courier ) {
			foreach ( array( 'svg', 'png', 'webp' ) as $ext ) {
				if ( file_exists( $dir . $courier . '.' . $ext ) ) {
					$logos[ $courier ] = $url . $courier . '.' . $ext;
					break;
				}
			}
		}

		return apply_filters( 'nashenski_courier_logos', $logos );
	}

	/**
	 * The logos the checkout scripts place: none when the shop turned them off (Checkout > Courier logos).
	 *
	 * @return array Logo URL per courier slug.
	 */
	public static function for_checkout() {
		return 'no' === \Nashenski\Core\Settings::get( 'checkout', 'courier_logos' ) ? array() : self::get_logos();
	}

	/**
	 * Cart and checkout pages, including Cart and Checkout blocks placed on any page.
	 */
	public static function is_cart_or_checkout() {
		if ( is_cart() || is_checkout() ) {
			return true;
		}

		return is_singular() && ( has_block( 'woocommerce/checkout' ) || has_block( 'woocommerce/cart' ) );
	}
}
