<?php
/**
 * The Speedy API client: login, requests and labels.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Speedy;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to Speedy's API v1. There is one server for everyone; tests use a Speedy test login.
 * The login goes in every JSON body.
 */
class Api {

	use \Nashenski\Courier\Http_Client;

	const URL_BASE               = 'https://api.speedy.bg/v1/';
	const PATH_QUOTE             = 'calculate';
	const PATH_WAYBILL_CREATE    = 'shipment';
	const UPDATE_LABELS_ENDPOINT = 'shipment/update';
	const DELETE_LABELS_ENDPOINT = 'shipment/cancel';
	const PATH_WAYBILL_PRINT     = 'print';
	const PATH_TRACKING          = 'track';
	const CACHE_NAME             = 'places-speedy';

	/**
	 * Cache files the weekly clean-up keeps: the town lists of Bulgaria, Romania and Greece.
	 *
	 * @var string[]
	 */
	public static $fresh = array( 'towns-100.csv', 'towns-642.csv', 'towns-300.csv' );

	/**
	 * Speedy user name.
	 *
	 * @var mixed
	 */
	private $username;

	/**
	 * Speedy password.
	 *
	 * @var mixed
	 */
	private $pass;

	/**
	 * Reads the saved login.
	 */
	public function __construct() {
		$this->reload_login();
	}

	/**
	 * Reads the saved user name and password again.
	 */
	public function reload_login() {
		$saved = array(
			'username' => 'account_user',
			'pass'     => 'account_password',
		);
		foreach ( $saved as $name => $key ) {
			$this->$name = \Nashenski\Core\Settings::courier( 'speedy', $key );
		}
	}

	/**
	 * Posts the login and $args as JSON to an API path.
	 *
	 * Plain mode is for CSV lists and label PDFs: the raw body, or '' for anything that is not a
	 * 200 answer or looks like an HTML page or a JSON error, so an error never becomes a cache
	 * file or a PDF.
	 *
	 * @param string $endpoint     Path after BASE_ENDPOINT.
	 * @param array  $args         Request body; the login is added in front.
	 * @param bool   $return_plain Return the raw body.
	 * @return mixed Decoded JSON (null when the answer is no JSON or there is no connection), or the raw body.
	 */
	public function send_request( $endpoint, $args, $return_plain = false ) {
		if ( '' === trim( (string) $this->username ) || '' === trim( (string) $this->pass ) ) {
			return $return_plain ? '' : array(
				'error' => array(
					'code'    => 1,
					'message' => __( 'The Speedy user or password is missing.', 'nashenski-commerce' ),
				),
			);
		}

		$login    = array(
			'userName' => $this->username,
			'password' => $this->pass,
		);
		$response = wp_remote_post(
			self::URL_BASE . $endpoint,
			array(
				'timeout' => 30,
				'headers' => array( 'content-type' => 'application/json' ),
				'body'    => wp_json_encode( array_merge( $login, (array) $args ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $return_plain ? '' : null;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		if ( ! $return_plain ) {
			// Speedy sends errors as JSON with HTTP 200 (error.code and error.message), which callers read.
			return json_decode( $body, true );
		}
		$refused = 200 !== $status || preg_match( '/^\s*(?:<|\{\s*"error)/i', $body );

		return $refused ? '' : $body;
	}

	/**
	 * Calculates, creates, updates or cancels a shipment. The body is sent as it is.
	 *
	 * @param string $type         calculate, create, update or delete.
	 * @param array  $request_body Shipment request.
	 * @return mixed The send_request() answer; null without a login or for another type.
	 */
	public function send_waybill( $type, $request_body ) {
		$endpoints = array(
			'calculate' => self::PATH_QUOTE,
			'create'    => self::PATH_WAYBILL_CREATE,
			'update'    => self::UPDATE_LABELS_ENDPOINT,
			'delete'    => self::DELETE_LABELS_ENDPOINT,
		);
		if ( empty( $this->username ) || empty( $this->pass ) || ! isset( $endpoints[ $type ] ) ) {
			return null;
		}

		return $this->send_request( $endpoints[ $type ], $request_body );
	}

	/**
	 * Whether an answer shows a working login. Speedy refuses a login with error code 1 (the
	 * number); send_request() uses the same code when no login is saved.
	 *
	 * @param mixed $api_call An send_request() answer.
	 * @return bool
	 */
	public static function check_login( $api_call ) {
		return is_array( $api_call ) && ! ( isset( $api_call['error']['code'] ) && 1 === $api_call['error']['code'] );
	}

	/**
	 * Reads the saved user again.
	 */
	public function read_username() {
		$this->username = \Nashenski\Core\Settings::get( 'courier_speedy', 'account_user' );
	}

	/**
	 * Reads the saved password again.
	 */
	public function read_password() {
		$this->pass = \Nashenski\Core\Settings::get( 'courier_speedy', 'account_password' );
	}

	/**
	 * The user name (false when none is saved).
	 *
	 * @return mixed
	 */
	public function username() {
		return $this->username;
	}

	/**
	 * The password (false when none is saved).
	 *
	 * @return mixed
	 */
	public function password() {
		return $this->pass;
	}

	/**
	 * Forgets the saved profile and client records, so the next use asks Speedy again.
	 */
	public static function forget_account() {
		\Nashenski\Core\Settings::set_single( 'state_account_speedy', '' );
		\Nashenski\Core\Settings::set_single( 'state_senders_speedy', '' );
	}
}
