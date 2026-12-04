<?php
/**
 * FluentCart's payment methods, for the NRA settings and the audit file.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The FluentCart payment methods that are turned on. Their NRA settings rows are named with PREFIX,
 * so FluentCart's stripe never shares a row with WooCommerce's stripe on a site with both shops.
 */
class Fluent_Gateways {

	/** Prefix of a FluentCart payment method in the NRA settings keys (payment_, pos_, provider_). */
	const PREFIX = 'fluent_';

	/**
	 * Slug => title of FluentCart's payment methods that are turned on; empty without FluentCart.
	 *
	 * @return string[]
	 */
	public static function enabled() {
		$manager = '\FluentCart\App\Modules\PaymentMethods\Core\GatewayManager';

		if ( ! class_exists( $manager ) ) {
			return array();
		}

		$methods = array();

		try {
			foreach ( $manager::getInstance()->enabled() as $slug => $gateway ) {
				$methods[ (string) $slug ] = (string) $gateway->getMeta( 'title' );
			}
		} catch ( \Throwable $e ) {
			Shop::log( 'FluentCart payment methods could not be read: ' . $e->getMessage() );
		}

		return $methods;
	}
}
