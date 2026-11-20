<?php
/**
 * The 0.21 names of the front-end picker AJAX actions, answered for the compat series.
 *
 * @package Nashenski
 */

namespace Nashenski\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Checkout pages cached before the update (or kept by a CDN) still post the 0.21 action names: each old
 * name gets the handler of its new name, for guests and logged-in shoppers, when that courier has it.
 */
class Ajax_Aliases {

	/**
	 * 0.21 action => 16A action and its handler (16a-map.json, names.ajax, families ajax_places_*).
	 */
	const ACTIONS = array(
		'nashenski_econt_load_offices'    => array( 'nashenski_places_offices_econt', 'Nashenski\Courier\Econt\Checkout', 'send_offices' ),
		'nashenski_speedy_load_offices'   => array( 'nashenski_places_offices_speedy', 'Nashenski\Courier\Speedy\Checkout', 'send_offices' ),
		'nashenski_pigeon_load_offices'   => array( 'nashenski_places_offices_pigeon', 'Nashenski\Courier\Pigeon\Checkout', 'send_offices' ),
		'nashenski_econt_load_streets'    => array( 'nashenski_places_streets_econt', 'Nashenski\Courier\Econt\Checkout', 'send_streets' ),
		'nashenski_speedy_load_streets'   => array( 'nashenski_places_streets_speedy', 'Nashenski\Courier\Speedy\Checkout', 'send_streets' ),
		'nashenski_pigeon_load_streets'   => array( 'nashenski_places_streets_pigeon', 'Nashenski\Courier\Pigeon\Checkout', 'send_streets' ),
		'nashenski_econt_search_address'  => array( 'nashenski_places_search_econt', 'Nashenski\Courier\Econt\Checkout', 'send_address_matches' ),
		'nashenski_speedy_search_address' => array( 'nashenski_places_search_speedy', 'Nashenski\Courier\Speedy\Checkout', 'send_address_matches' ),
		'nashenski_pigeon_search_address' => array( 'nashenski_places_search_pigeon', 'Nashenski\Courier\Pigeon\Checkout', 'send_address_matches' ),
		'nashenski_pigeon_load_lockers'   => array( 'nashenski_places_lockers_pigeon', 'Nashenski\Courier\Pigeon\Checkout', 'send_lockers' ),
		'nashenski_boxnow_load_apms'      => array( 'nashenski_places_lockers_boxnow', 'Nashenski\Courier\Boxnow\Checkout', 'send_lockers' ),
	);

	/**
	 * Adds the old actions once the couriers have hooked theirs (admin-ajax.php runs admin_init first).
	 */
	public static function start() {
		add_action( 'admin_init', array( __CLASS__, 'add_old_names' ), PHP_INT_MAX );
	}

	/**
	 * Hooks each handler a courier registered under its new action to the old action too.
	 */
	public static function add_old_names() {
		foreach ( self::ACTIONS as $old => list( $new, $class, $method ) ) {
			foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
				if ( false !== has_action( $prefix . $new, array( $class, $method ) ) ) {
					add_action( $prefix . $old, array( $class, $method ) );
				}
			}
		}
	}
}
