<?php
/**
 * BOX NOW at the checkout: the lockers for the picker.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Boxnow;

use Nashenski\Courier\Picker_Lists;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the picker with the BOX NOW lockers of a country that take the cart's biggest item.
 * Guests ask too, so there is no capability check; Picker_Lists::verify() checks the nonce first
 * (wp_verify_nonce, picker or order screen action).
 */
class Checkout {

	/**
	 * Hooks the lookup.
	 */
	public function __construct() {
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_lockers_boxnow', array( __CLASS__, 'send_lockers' ) );
		}
	}

	/**
	 * AJAX: the lockers of the requested country for the size of the current cart.
	 */
	public static function send_lockers() {
		Picker_Lists::verify();

		$country = Picker_Lists::field( 'country' );
		$size    = Rates::allowed_locker_size();
		$found   = Places::of( 'lockers' )->locker_list( $size['max_size'] );
		$apms    = array_filter(
			is_array( $found ) ? $found : array(),
			function ( $apm ) use ( $country ) {
				return '' !== $country && is_array( $apm ) && isset( $apm['country'] ) && $country === $apm['country'];
			}
		);

		wp_send_json_success( array( 'apms' => apply_filters( 'nashenski_places_list', array_values( $apms ), 'locker', 'boxnow' ) ) );
	}
}
