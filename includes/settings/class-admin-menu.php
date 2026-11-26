<?php
/**
 * The "Nashenski" item in the admin menu: a shortcut to WooCommerce > Settings > Nashenski Commerce.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A top-level admin menu item with the plugin's logo that opens the Nashenski settings tab.
 */
class Admin_Menu {
	/**
	 * Construct.
	 */
	public function __construct() {
		// No parent_file filter: on wc-settings WordPress works the parent out again after it, so WooCommerce stays open (as for its own Payments item).
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
	}

	/**
	 * The menu slug is the settings tab's own address, so WordPress links straight to it.
	 *
	 * @return string
	 */
	public static function slug() {
		return 'admin.php?page=wc-settings&tab=' . Page_Links::TAB;
	}

	/**
	 * Adds the menu item below WooCommerce.
	 */
	public static function add_menu() {
		add_menu_page(
			__( 'Nashenski Commerce', 'nashenski-commerce' ),
			__( 'Nashenski', 'nashenski-commerce' ),
			'manage_woocommerce',
			self::slug(),
			'',
			self::icon(),
			56
		);
	}

	/**
	 * The logo badge as an SVG data URI: WordPress draws it at 20 x 20 and its admin color scheme leaves it as it is.
	 *
	 * @return string
	 */
	public static function icon() {
		$svg = (string) file_get_contents( nashenski()->base_path() . 'assets/images/menu-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a small file of the plugin itself.

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress takes menu icons as base64 data URIs.
		return '' === $svg ? 'dashicons-store' : 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}
}
