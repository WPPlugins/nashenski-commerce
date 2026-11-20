<?php
/**
 * The Econt API client: login, demo or live server, requests and labels.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Econt;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to Econt's e-shop API. The option econt_env picks the server: exactly "live" is the
 * live one, anything else the demo one.
 */
class Api {

	use \Nashenski\Courier\Http_Client;

	const URL_LIVE               = 'https://ee.econt.com/services/';
	const URL_TEST               = 'https://demo.econt.com/ee/services/';
	const LABELS_ENDPOINT        = 'Shipments/LabelService.createLabel.json';
	const UPDATE_LABELS_ENDPOINT = 'Shipments/LabelService.updateLabel.json';
	const DELETE_LABELS_ENDPOINT = 'Shipments/LabelService.deleteLabels.json';
	const PATH_TRACKING          = 'Shipments/ShipmentService.getShipmentStatuses.json';
	const CACHE_NAME             = 'places-econt';

	/**
	 * Cache files the weekly clean-up keeps (the Bulgarian city list is big and rarely changes).
	 *
	 * @var string[]
	 */
	public static $fresh = array( 'towns-BG.json' );

	/**
	 * Saved environment.
	 *
	 * @var mixed
	 */
	private $mode;

	/**
	 * API user.
	 *
	 * @var mixed
	 */
	private $username;

	/**
	 * API password.
	 *
	 * @var mixed
	 */
	private $pass;

	/**
	 * Server URL with a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Reads the saved environment and login.
	 */
	public function __construct() {
		$this->reload_settings();
	}

	/**
	 * Reads the saved environment and login again, then the server URL that goes with them.
	 */
	public function reload_settings() {
		$saved = array(
			'mode'     => 'mode',
			'username' => 'account_user',
			'pass'     => 'account_password',
		);
		foreach ( $saved as $name => $key ) {
			$this->$name = \Nashenski\Core\Settings::courier( 'econt', $key );
		}

		$this->read_base_url();
	}

	/**
	 * Posts JSON to an API path. Lists under Nomenclatures/ are public and go without the login,
	 * because Econt refuses a public list when a wrong login comes with it.
	 *
	 * @param string $endpoint Path after the server URL.
	 * @param array  $args     Request body.
	 * @return array Econt's JSON answer (errors too, whatever the status), or success false with
	 *               the reason when there is no login, no connection or no JSON object.
	 */
	public function send_request( $endpoint, $args ) {
		$headers = array( 'content-type' => 'application/json' );

		if ( ! str_starts_with( (string) $endpoint, 'Nomenclatures/' ) ) {
			if ( empty( $this->username ) || empty( $this->pass ) ) {
				return array( 'success' => false );
			}
			$headers['Authorization'] = 'Basic ' . base64_encode( $this->username . ':' . $this->pass ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic login header.
		}

		$response = wp_remote_post(
			$this->base_url . $endpoint,
			array(
				'timeout' => 60,
				'headers' => $headers,
				'body'    => wp_json_encode( $args ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'error'   => $response->get_error_message(),
			);
		}

		// Econt sends errors as JSON with HTTP 517 and callers read them, so the status only names a reply that is no JSON.
		$status = (int) wp_remote_retrieve_response_code( $response );
		$reply  = json_decode( wp_remote_retrieve_body( $response ), true );

		return is_array( $reply ) ? $reply : array(
			'success' => false,
			'error'   => 'HTTP ' . $status,
		);
	}

	/**
	 * Calculates, creates, updates or deletes a label.
	 *
	 * @param string $type         calculate, create, update or delete.
	 * @param array  $request_body Label request.
	 * @param array  $destination  Receiver city details: country_code, name, post_code (and id).
	 * @return array|null Econt's answer; null without a login or for another type.
	 */
	public function send_waybill( $type, $request_body, $destination = array() ) {
		$endpoints = array(
			'calculate' => self::LABELS_ENDPOINT,
			'create'    => self::LABELS_ENDPOINT,
			'update'    => self::UPDATE_LABELS_ENDPOINT,
			'delete'    => self::DELETE_LABELS_ENDPOINT,
		);
		if ( empty( $this->username ) || empty( $this->pass ) || ! isset( $endpoints[ $type ] ) ) {
			return null;
		}

		if ( self::LABELS_ENDPOINT === $endpoints[ $type ] ) {
			$request_body = self::with_receiver_city( $request_body, (array) $destination );
		}

		return $this->send_request( $endpoints[ $type ], $request_body );
	}

	/**
	 * Outside Bulgaria the receiver has no Econt city id, so Econt finds the city from the country,
	 * the name and the postcode. Each comes from the label's city first, then from $destination,
	 * and is added only where the city has none.
	 *
	 * @param array $body        Label request.
	 * @param array $destination Receiver city details.
	 * @return array
	 */
	private static function with_receiver_city( $body, $destination ) {
		$address = $body['label']['receiverAddress'] ?? null;
		$city    = is_array( $address['city'] ?? null ) ? $address['city'] : array();

		if ( empty( $address ) || ! empty( $city['id'] ?? $destination['id'] ?? null ) ) {
			return $body;
		}

		$country = $city['countryCode'] ?? $city['country']['code2'] ?? $destination['country_code'] ?? null;
		$name    = $city['name'] ?? $city['nameEn'] ?? $destination['name'] ?? null;
		$code    = $city['postCode'] ?? $destination['post_code'] ?? null;

		if ( ! empty( $country ) && empty( $city['country']['code2'] ) ) {
			$city['country'] = array( 'code2' => $country );
		}
		if ( ! empty( $name ) && empty( $city['name'] ) ) {
			$city['name'] = $name;
		}
		if ( ! empty( $code ) && empty( $city['postCode'] ) ) {
			$city['postCode'] = $code;
		}
		$body['label']['receiverAddress']['city'] = $city;

		return $body;
	}

	/**
	 * Whether an answer shows a working login: an array that is neither a failed call
	 * (success false) nor an Econt error (it has a type, such as ExInvalidParam).
	 *
	 * @param mixed $api_call An send_request() answer.
	 * @return bool|null Null when the answer is not an array.
	 */
	public static function check_login( $api_call ) {
		if ( ! is_array( $api_call ) ) {
			return null;
		}

		return ! isset( $api_call['type'] ) && false !== ( $api_call['success'] ?? null );
	}

	/**
	 * Reads the saved user again.
	 */
	public function read_username() {
		$this->username = \Nashenski\Core\Settings::get( 'courier_econt', 'account_user' );
	}

	/**
	 * Reads the saved password again.
	 */
	public function read_password() {
		$this->pass = \Nashenski\Core\Settings::get( 'courier_econt', 'account_password' );
	}

	/**
	 * The API user (false when none is saved).
	 *
	 * @return mixed
	 */
	public function username() {
		return $this->username;
	}

	/**
	 * The API password (false when none is saved).
	 *
	 * @return mixed
	 */
	public function password() {
		return $this->pass;
	}

	/**
	 * The environment; read_base_url() turns it into the server URL.
	 *
	 * @return mixed
	 */
	public function mode() {
		return $this->mode;
	}

	/**
	 * Sets the environment. The server URL changes only with read_base_url().
	 *
	 * @param string $env live or demo.
	 */
	public function use_mode( $env ) {
		$this->mode = $env;
	}

	/**
	 * The server URL in use.
	 *
	 * @return string
	 */
	public function base_url() {
		return $this->base_url;
	}

	/**
	 * Used by Courier_Client::read_base_url().
	 *
	 * @param string $url Server URL.
	 */
	private function use_base_url( $url ) {
		$this->base_url = $url;
	}

	/**
	 * Forgets the saved profile, so the next use asks Econt again.
	 */
	public static function forget_account() {
		\Nashenski\Core\Settings::set_single( 'state_account_econt', '' );
	}
}
