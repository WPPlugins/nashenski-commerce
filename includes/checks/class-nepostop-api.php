<?php
/**
 * NepoStop API: phone checks and label uploads.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to NepoStop (one live system).
 */
class Nepostop_Api extends \Nashenski\Courier\Json_Api {
	const URL_LIVE   = 'https://nepostop.com/api/';
	const PATH_SHARE = 'v1/shipments';
	const PATH_CHECK = 'v1/phone-check';
	const AREA       = 'checks';
	const KEYS       = array( 'api_key' => 'nepostop_key' );
	const SETTINGS   = array( 'api_key' );

	/**
	 * One POST with a JSON body.
	 *
	 * @param string $endpoint Path without a leading slash.
	 * @param array  $args     Body.
	 * @return array|null Null without a key. The decoded reply when it is an array, whatever the status.
	 *                    Otherwise array( 'success' => false, 'found' => false, 'error' => <reason> ).
	 */
	public function send_request( $endpoint, $args ) {
		if ( empty( $this->value( 'api_key' ) ) ) {
			return null;
		}

		$response = $this->post( $endpoint, $args );
		$reply    = self::json( $response );
		if ( is_array( $reply ) ) {
			return $reply;
		}

		return array(
			'success' => false,
			'found'   => false,
			'error'   => is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . self::status( $response ),
		);
	}

	/**
	 * Whether NepoStop answers a check of a made-up number with 200. Always asks, also without a key.
	 *
	 * @return bool
	 */
	public function check_login() {
		return 200 === self::status( $this->post( self::PATH_CHECK, array( 'phone_number' => '0888000001' ) ) );
	}

	/**
	 * Reads the saved key again.
	 */
	public function read_api_key() {
		$this->reload( 'api_key' );
	}

	/**
	 * Key as saved.
	 *
	 * @return mixed
	 */
	public function api_key() {
		return $this->value( 'api_key' );
	}

	/**
	 * Sends a request with the key.
	 *
	 * @param string $endpoint Path.
	 * @param array  $args     Body.
	 * @return array|\WP_Error
	 */
	private function post( $endpoint, $args ) {
		$headers = array(
			'Accept'    => 'application/json',
			'X-API-Key' => $this->value( 'api_key' ),
		);

		return self::send( $this->base . $endpoint, $args, 'POST', array( 'headers' => $headers ) );
	}
}
