<?php
/**
 * Which shop plugins are active: WooCommerce, FluentCart or both.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin runs with WooCommerce, with FluentCart, or with both. Parts that need one shop start only
 * with it; ask here, never test for the shop classes elsewhere.
 */
class Shops {

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function has_woo() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Whether FluentCart is active (its main file defines the constant when it loads).
	 *
	 * @return bool
	 */
	public static function has_fluent() {
		return defined( 'FLUENTCART_VERSION' );
	}

	/**
	 * Whether at least one shop the plugin works with is active.
	 *
	 * @return bool
	 */
	public static function any() {
		return self::has_woo() || self::has_fluent();
	}

	/**
	 * Whether FluentCart is the only shop: the plugin's screens then live under the FluentCart menu.
	 *
	 * @return bool
	 */
	public static function fluent_only() {
		return self::has_fluent() && ! self::has_woo();
	}

	/**
	 * The capability the plugin's admin screens ask for: WooCommerce's, or on a FluentCart-only shop
	 * the one FluentCart's own menu asks for.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::fluent_only() ? 'manage_options' : 'manage_woocommerce';
	}
}
