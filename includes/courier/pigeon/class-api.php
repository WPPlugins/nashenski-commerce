<?php
/**
 * Pigeon Express API: login, requests and the login check.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Pigeon;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the live Pigeon Express API or its sandbox, as the settings say.
 */
class Api extends \Nashenski\Courier\Json_Api {
	use \Nashenski\Courier\Http_Client;

	const URL_LIVE            = 'https://api.pigeonexpress.com/v1';
	const URL_TEST            = 'https://api-demo.pigeonexpress.com/v1';
	const PATH_WAYBILL_CREATE = '/shipments';
	const PATH_QUOTE          = '/shipments/calculate';
	const CACHE_NAME          = 'places-pigeon';
	const AREA                = 'courier_pigeon';
	const KEYS                = array(
		'env'        => 'mode',
		'api_key'    => 'account_key',
		'api_secret' => 'account_secret',
	);
	const SETTINGS            = array( 'env', 'api_key', 'api_secret', 'is_valid_access' );

	/**
	 * Cache files the weekly clean-up keeps.
	 *
	 * @var array
	 */
	public static $fresh = array( 'towns-BG.json' );

	/**
	 * One request to Pigeon. GET sends $args as the query, any other method is a POST with a JSON body.
	 *
	 * @param string $endpoint Path, starting with a slash.
	 * @param array  $args     Query or body.
	 * @param string $method   GET, or anything else for POST.
	 * @param bool   $plain    Return the raw body (a label PDF) instead of decoded JSON.
	 * @return mixed Decoded reply, or null with no login, no answer or no JSON. In plain mode the body of
	 *               a 200 reply, else '' (null with no login).
	 */
	public function send_request( $endpoint, $args, $method = 'GET', $plain = false ) {
		if ( ! $this->has_login() ) {
			return null;
		}

		$headers  = $this->login_headers() + array( 'X-Platform' => 'WordPress Nashenski' );
		$response = self::send( $this->base . $endpoint, $args, $method, array( 'headers' => $headers ) );
		if ( ! $plain ) {
			return self::json( $response );
		}

		return 200 === self::status( $response ) ? wp_remote_retrieve_body( $response ) : '';
	}

	/**
	 * Whether Pigeon accepts the saved key and secret. Without valid keys Pigeon may send its website
	 * (a 200 HTML page), so redirects are not followed and only a JSON answer counts.
	 *
	 * @return bool
	 */
	public function verify_login() {
		if ( ! $this->has_login() ) {
			return false;
		}

		$response = self::send(
			$this->base . Places::PATH_TOWNS . '/759',
			array(),
			'GET',
			array(
				'redirection' => 0,
				'headers'     => $this->login_headers(),
			)
		);

		return 200 === self::status( $response ) && is_array( self::json( $response ) );
	}

	/**
	 * Reads one setting again; the result of the last login check is the option nashenski_state_login_pigeon.
	 *
	 * @param string $name Setting.
	 */
	protected function reload( $name ) {
		if ( 'is_valid_access' === $name ) {
			$this->remember( $name, \Nashenski\Core\Settings::single( 'state_login_pigeon' ) );
			return;
		}
		parent::reload( $name );
	}

	/**
	 * The saved result of the last login check, as read when the client was made or again when forced.
	 *
	 * @param bool $forced Read the setting again.
	 * @return bool
	 */
	public function has_valid_login( $forced = false ) {
		if ( $forced ) {
			$this->reload( 'is_valid_access' );
		}

		return filter_var( $this->value( 'is_valid_access' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Reads the saved API key again.
	 */
	public function read_api_key() {
		$this->reload( 'api_key' );
	}

	/**
	 * Reads the saved API secret again.
	 */
	public function read_api_secret() {
		$this->reload( 'api_secret' );
	}

	/**
	 * API key as saved.
	 *
	 * @return mixed
	 */
	public function api_key() {
		return $this->value( 'api_key' );
	}

	/**
	 * API secret as saved.
	 *
	 * @return mixed
	 */
	public function api_secret() {
		return $this->value( 'api_secret' );
	}

	/**
	 * Whether both the key and the secret are filled in.
	 *
	 * @return bool
	 */
	private function has_login() {
		return ! empty( $this->value( 'api_key' ) ) && ! empty( $this->value( 'api_secret' ) );
	}

	/**
	 * The login headers every request carries.
	 *
	 * @return array
	 */
	private function login_headers() {
		return array(
			'X-API-Key'    => $this->value( 'api_key' ),
			'X-API-Secret' => $this->value( 'api_secret' ),
		);
	}
}
