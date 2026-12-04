<?php
/**
 * Helpers for the Nashenski settings screen that are safe on every screen.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers for the Nashenski settings screen that are safe on every screen: the WooCommerce > Settings >
 * Nashenski tab, or on shops without WooCommerce the page under the FluentCart menu (Fluent_Page).
 * (Settings_Page extends WC_Settings_Page, which WooCommerce loads only on its settings screens.)
 */
class Page_Links {
	const TAB = 'nashenski';

	/**
	 * Whether the settings are on the FluentCart page: Commerce says so when it starts without WooCommerce.
	 *
	 * @var bool
	 */
	private static $fluent = false;

	/**
	 * The settings live on the FluentCart page from now on (a shop without WooCommerce).
	 */
	public static function use_fluent() {
		self::$fluent = true;
	}

	/**
	 * Admin URL of the Nashenski settings, or of one of their sections.
	 *
	 * @param string $section Section slug, empty for the first section.
	 *
	 * @return string
	 */
	public static function url( $section = '' ) {
		$page = self::$fluent ? 'admin.php?page=' . Fluent_Page::SLUG : 'admin.php?page=wc-settings&tab=' . self::TAB;

		return admin_url( $page . ( $section ? '&section=' . $section : '' ) );
	}

	/**
	 * Link to one courier of the Couriers section. Its nonce lets the settings page take the courier
	 * from the address.
	 *
	 * @param string $courier Courier slug.
	 * @return string
	 */
	public static function courier_url( $courier ) {
		return add_query_arg(
			array(
				'courier'            => $courier,
				'_nashenski_courier' => wp_create_nonce( 'nashenski_courier' ),
			),
			self::url( 'couriers' )
		);
	}

	/**
	 * Whether the current request is the Nashenski settings screen. WordPress sets $plugin_page before
	 * admin_init and WooCommerce sets $current_tab on wp_loaded, so this works from admin_init on.
	 *
	 * @return bool
	 */
	public static function is_current() {
		global $plugin_page, $current_tab;

		if ( self::$fluent ) {
			return is_admin() && Fluent_Page::SLUG === $plugin_page;
		}

		return is_admin() && 'wc-settings' === $plugin_page && self::TAB === $current_tab;
	}
}
