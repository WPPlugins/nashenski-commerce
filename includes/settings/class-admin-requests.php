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
		\Nashenski\Accounting\Export_Screen::hook_requests();
		add_action( 'wp_ajax_nashenski_orders_create_waybill', array( \Nashenski\Orders\List_Waybills::class, 'handle_list_create' ) );
		add_action( 'wp_ajax_nashenski_pricefix_scan', array( \Nashenski\Pricing\Price_Fix::class, 'handle_scan' ) );
		add_action( 'wp_ajax_nashenski_pricefix_apply', array( \Nashenski\Pricing\Price_Fix::class, 'handle_fix' ) );
	}
}
