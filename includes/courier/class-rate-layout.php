<?php
/**
 * The heading of the shipping section at checkout.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * Every shipping package of the cart is headed "Shipping".
 */
class Rate_Layout {

	/**
	 * Hooks the package heading.
	 */
	public function __construct() {
		add_filter( 'woocommerce_shipping_package_name', array( __CLASS__, 'rename_package' ), 10, 2 );
	}

	/**
	 * The heading, whatever WooCommerce would show.
	 *
	 * @return string
	 */
	public static function rename_package() {
		return __( 'Shipping', 'nashenski-commerce' );
	}
}
