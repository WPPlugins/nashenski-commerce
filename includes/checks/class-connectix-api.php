<?php
/**
 * Connectix API: customer checks, tracking numbers and the shop's registration.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the live Connectix API or its sandbox, as the settings say.
 */
class Connectix_Api extends \Nashenski\Courier\Json_Api {
	const URL_LIVE         = 'https://api.connectix.bg/';
	const URL_SANDBOX      = 'https://api-sandbox.connectix.bg/';
	const PATH_INTEGRATION = 'integration/register';
	const PATH_CHECK       = 'shopper/check';
	const PATH_TRACKING    = 'trackings';
	const AREA             = 'checks';
	const KEYS             = array(
		'env'   => 'connectix_mode',
		'token' => 'connectix_token',
	);
	const SETTINGS         = array( 'env', 'token' );

	/**
	 * One POST with a JSON body.
	 *
	 * @param string $endpoint Path without a leading slash.
	 * @param array  $args     Body.
	 * @return mixed Null without a token. The decoded reply when it is an array or a non-empty text (the
	 *               customer check answers with a bare level such as "high"), whatever the status.
	 *               Otherwise array( 'success' => false, 'error' => <reason> ).
	 */
	public function send_request( $endpoint, $args ) {
		$token = $this->value( 'token' );
		if ( empty( $token ) ) {
			return null;
		}

		$response = self::send( $this->base . $endpoint, $args, 'POST', array( 'headers' => array( 'Authorization' => $token ) ) );
		$reply    = self::json( $response );
		if ( is_array( $reply ) || ( is_string( $reply ) && '' !== $reply ) ) {
			return $reply;
		}

		return array(
			'success' => false,
			'error'   => is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . self::status( $response ),
		);
	}

	/**
	 * Registers the shop with Connectix; true when the answer has a token, which is then kept.
	 *
	 * @return bool
	 */
	public function check_login() {
		$body  = array(
			'type'     => 'ecommerce',
			'platform' => 'Nashenski Commerce',
			'secret'   => $this->secret(),
		);
		$reply = $this->send_request( self::PATH_INTEGRATION, $body );
		$token = is_array( $reply ) && ! empty( $reply['token'] ) ? $reply['token'] : '';
		if ( $token ) {
			$this->remember( 'integration', $token );
		}

		return (bool) $token;
	}

	/**
	 * Token of the shop's registration; registers first when there is none yet. '' when that fails.
	 *
	 * @return string
	 */
	public function integration_token() {
		if ( ! $this->value( 'integration' ) && ! $this->check_login() ) {
			return '';
		}

		return (string) $this->value( 'integration' );
	}

	/**
	 * The risk levels Connectix answers with, lowest first: key and label.
	 *
	 * @return array
	 */
	public static function risk_levels() {
		$labels = array(
			'no_info'    => __( 'No data', 'nashenski-commerce' ),
			'low'        => __( 'Unlikely', 'nashenski-commerce' ),
			'medium'     => __( 'Possible', 'nashenski-commerce' ),
			'high'       => __( 'Likely', 'nashenski-commerce' ),
			'ultra_high' => __( 'Very likely', 'nashenski-commerce' ),
		);

		$levels = array();
		foreach ( $labels as $key => $label ) {
			$levels[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}

		return $levels;
	}

	/**
	 * Reads the saved token again.
	 */
	public function read_token() {
		$this->reload( 'token' );
	}

	/**
	 * Picks the system. An environment never saved counts as Live, as the settings tab shows it.
	 */
	public function read_base_url() {
		$env = $this->mode();
		$this->use_base_url( false === $env || 'live' === $env ? self::URL_LIVE : self::URL_SANDBOX );
	}

	/**
	 * Token as saved.
	 *
	 * @return mixed
	 */
	public function token() {
		return $this->value( 'token' );
	}

	/**
	 * The shop's secret for the registration, made and saved on first use.
	 *
	 * @return string
	 */
	public function secret() {
		if ( empty( \Nashenski\Core\Settings::get( 'checks', 'connectix_secret' ) ) ) {
			\Nashenski\Core\Settings::set( 'checks', 'connectix_secret', wp_generate_password( 32, false ) );
		}

		return \Nashenski\Core\Settings::get( 'checks', 'connectix_secret' );
	}
}
