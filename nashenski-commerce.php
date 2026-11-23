<?php
/**
 * Nashenski Commerce main file: constants, bundled translations and plugin start.
 *
 * @package Nashenski_Commerce
 */

/*
Plugin Name:  Nashenski Commerce
Plugin URI:   https://nashenski.com/manual/
Description:  WooCommerce for Bulgaria: Econt, Speedy, BOX NOW and Pigeon shipping, invoices and Ordinance N-18 documents.
Requires Plugins: woocommerce
Author:       PristaDigital
Author URI:   https://pristadigital.com/
Version:      0.23.3
Requires at least: 6.5
Requires PHP: 8.2
WC requires at least: 9.4.0
WC tested up to: 11.3
Text Domain:  nashenski-commerce
Domain Path:  /languages
License:      GPLv3 or later
License URI:  https://www.gnu.org/licenses/gpl-3.0.html
*/

// This file loads before any version check, so it keeps to PHP 7.0 syntax: the "too old" notice must show.
defined( 'ABSPATH' ) || exit;

defined( 'NASHENSKI_PHP_MINIMUM_VERSION' ) || define( 'NASHENSKI_PHP_MINIMUM_VERSION', '8.2' );
defined( 'NASHENSKI_WP_MINIMUM_VERSION' ) || define( 'NASHENSKI_WP_MINIMUM_VERSION', '6.5' );
// The API Nashenski Pro talks to (Core\Pro_Handshake): 2 since the 16A names; 0.21 had none.
define( 'NASHENSKI_COMMERCE_API', 2 );

// Turned off: the jobs would fail without their callbacks, so they stop; nothing is deleted (uninstall.php does that).
register_deactivation_hook(
	__FILE__,
	function () {
		// The places cache job is scheduled once per courier, with the courier as its argument.
		foreach ( array( 'boxnow', 'econt', 'pigeon', 'speedy' ) as $courier ) {
			wp_clear_scheduled_hook( 'nashenski_job_places_cache', array( $courier ) );
		}
		foreach ( array( 'nashenski_job_prices_check', 'nashenski_delete_export_files', 'nashenski_job_delivery_line_removal' ) as $job ) {
			wp_clear_scheduled_hook( $job );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'nashenski' );
		}
		// The flags that make the carts tracker and the documents migration schedule their jobs again.
		delete_option( 'nashenski_carts_db_version' );
		delete_option( 'nashenski_documents_migration_version' );
	}
);

// Turned on again: the one-off 0.21.8 job comes back while it is still due (a site below 0.21.8 leaves it to the upgrade).
register_activation_hook(
	__FILE__,
	function () {
		if ( false === \Nashenski\Core\Settings::get( 'documents', 'delivery_line_removed', false ) || version_compare( (string) get_option( 'nashenski_version' ), '0.21.8', '<' ) || wp_next_scheduled( 'nashenski_job_delivery_line_removal' ) ) {
			return;
		}
		wp_schedule_single_event( time(), 'nashenski_job_delivery_line_removal' );
	}
);

require_once __DIR__ . '/includes/autoload.php';
// The 0.21 global functions, deprecated (compat series: the next minor release deletes this line with the folder).
require_once __DIR__ . '/includes/compat/deprecated-functions.php';

add_action( 'plugins_loaded', 'Nashenski\\Core\\Commerce::start', 1, 0 );

// The plugin works with WooCommerce's own order tables (HPOS).
add_action(
	'before_woocommerce_init',
	function () {
		$features = 'Automattic\WooCommerce\Utilities\FeaturesUtil';
		if ( class_exists( $features ) ) {
			$features::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * The plugin; it starts when it has not yet (null when it cannot start).
 *
 * @return mixed
 */
function nashenski() {
	try {
		return \Nashenski\Core\Commerce::app();
	} catch ( \Exception $not_started ) {
		return \Nashenski\Core\Commerce::start();
	}
}
