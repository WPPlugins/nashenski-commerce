<?php
/**
 * Logged-in AJAX actions of the admin screens.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Built once per request by Admin_Menus::after_setup_theme(). Each handler checks its own nonce
 * and capability; logged-out requests get the WordPress default reply.
 */
class Admin_Requests {

	/**
	 * Hooks the handlers.
	 */
	public function __construct() {
		add_action( 'wp_ajax_nashenski_export_run_nra', array( \Nashenski\Accounting\Export_Screen::class, 'handle_nra_export' ) );
		add_action( 'wp_ajax_nashenski_export_run_microinvest', array( \Nashenski\Accounting\Export_Screen::class, 'handle_microinvest_export' ) );
		add_action( 'wp_ajax_nashenski_export_run_archive', array( \Nashenski\Accounting\Export_Screen::class, 'handle_archive_export' ) );
		add_action( 'wp_ajax_nashenski_orders_create_waybill', array( \Nashenski\Orders\List_Waybills::class, 'handle_list_create' ) );
		add_action( 'wp_ajax_nashenski_pricefix_scan', array( \Nashenski\Pricing\Price_Fix::class, 'handle_scan' ) );
		add_action( 'wp_ajax_nashenski_pricefix_apply', array( \Nashenski\Pricing\Price_Fix::class, 'handle_fix' ) );
	}
}
