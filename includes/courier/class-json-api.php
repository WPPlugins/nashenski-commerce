<?php
/**
 * Shared part of the Pigeon, BOX NOW, Connectix and NepoStop clients: their saved settings and the
 * JSON request they send.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * A client of a JSON web API whose login lives in the settings area AREA (key KEYS[ name ], or the name).
 */
abstract class Json_Api {
	/**
	 * Base URL of the live system.
	 */
	const URL_LIVE = '';

	/**
	 * Settings area of the client's settings.
	 */
	const AREA = '';

	/**
	 * Setting name the client uses => its key in AREA, where they differ.
	 */
	const KEYS = array();

	/**
	 * Settings read when the client is made.
	 */
	const SETTINGS = array();

	/**
	 * Values of this client by name: the settings as saved (false when never saved) and what it learns.
	 *
	 * @var array
	 */
	private $values = array();

	/**
	 * Base URL of the system the client talks to.
	 *
	 * @var string
	 */
	protected $base = '';

	/**
	 * Reads the settings and picks the system.
	 */
	public function __construct() {
		foreach ( static::SETTINGS as $name ) {
			$this->reload( $name );
		}
		$this->read_base_url();
	}

	/**
	 * Picks the system: the one live system unless the client knows a test system too.
	 */
	public function read_base_url() {
		$this->use_base_url( static::URL_LIVE );
	}

	/**
	 * Environment as saved.
	 *
	 * @return mixed
	 */
	public function mode() {
		return $this->value( 'env' );
	}

	/**
	 * Changes the stored environment; the base URL stays as it is.
	 *
	 * @param string $env Environment.
	 */
	public function use_mode( $env ) {
		$this->remember( 'env', $env );
	}

	/**
	 * Base URL of the system the client talks to.
	 *
	 * @return string
	 */
	public function base_url() {
		return $this->base;
	}

	/**
	 * Sets the base URL.
	 *
	 * @param string $url URL.
	 */
	protected function use_base_url( $url ) {
		$this->base = $url;
	}

	/**
	 * Reads one setting again.
	 *
	 * @param string $name Setting.
	 */
	protected function reload( $name ) {
		$this->remember( $name, \Nashenski\Core\Settings::get( static::AREA, static::KEYS[ $name ] ?? $name ) );
	}

	/**
	 * A value of this client, false when unknown.
	 *
	 * @param string $name Name.
	 * @return mixed
	 */
	protected function value( $name ) {
		return array_key_exists( $name, $this->values ) ? $this->values[ $name ] : false;
	}

	/**
	 * Stores a value of this client.
	 *
	 * @param string $name  Name.
	 * @param mixed  $value Value.
	 */
	protected function remember( $name, $value ) {
		$this->values[ $name ] = $value;
	}

	/**
	 * Sends a JSON request: GET puts $args in the query, any other method posts them as the JSON body.
	 * The timeout is 15 seconds unless $request sets one.
	 *
	 * @param string $url     URL.
	 * @param array  $args    Query or body.
	 * @param string $method  GET, or anything else for POST.
	 * @param array  $request More request arguments; its headers come on top of the JSON content type.
	 * @return array|\WP_Error
	 */
	protected static function send( $url, $args, $method, array $request = array() ) {
		$request            += array(
			'timeout' => 15,
			'headers' => array(),
		);
		$request['headers'] += array( 'Content-Type' => 'application/json' );
		if ( 'GET' === $method ) {
			return wp_remote_get( add_query_arg( rawurlencode_deep( $args ), $url ), $request ); // add_query_arg() does not encode values.
		}
		$request['body'] = wp_json_encode( $args );

		return wp_remote_post( $url, $request );
	}

	/**
	 * HTTP status of an answer, 0 when there was none.
	 *
	 * @param array|\WP_Error $response Answer.
	 * @return int
	 */
	protected static function status( $response ) {
		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * The decoded JSON of an answer; null when there was no answer or no JSON.
	 *
	 * @param array|\WP_Error $response Answer.
	 * @return mixed
	 */
	protected static function json( $response ) {
		return is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
	}
}
