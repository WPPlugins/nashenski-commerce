<?php
/**
 * BOX NOW API: the access token, requests and BOX NOW's error codes.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Boxnow;

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the live BOX NOW API or its stage system, as the settings say.
 */
class Api extends \Nashenski\Courier\Json_Api {
	use \Nashenski\Courier\Http_Client {
		empty_cache as private clear_courier_folder;
	}

	const URL_LIVE            = 'https://api-production.boxnow.bg';
	const URL_TEST            = 'https://api-stage.boxnow.bg';
	const PATH_LOGIN          = '/api/v1/auth-sessions';
	const PATH_WAYBILL_CREATE = '/api/v1/delivery-requests';
	const CACHE_NAME          = 'places-boxnow';
	const AREA                = 'courier_boxnow';
	const KEYS                = array(
		'env'           => 'mode',
		'client_id'     => 'account_id',
		'client_secret' => 'account_secret',
	);
	const SETTINGS            = array( 'env', 'client_id', 'client_secret' );

	/**
	 * Reads the saved login, picks the system and gets a token (cached, or one login request).
	 */
	public function __construct() {
		parent::__construct();
		$this->read_access_token();
	}

	/**
	 * One request to BOX NOW with the token. GET sends $args as the query, any other method is a POST
	 * with a JSON body. An error reply (one with "code") gets a readable "message".
	 *
	 * @param string $endpoint     Path, starting with a slash.
	 * @param array  $args         Query or body.
	 * @param string $method       GET, or anything else for POST.
	 * @param bool   $return_plain Return the raw body (a label PDF) instead of decoded JSON.
	 * @return mixed Decoded reply; null without a token or JSON, false without an answer. In plain mode
	 *               the body of a 200 reply, else '' (null without a token).
	 */
	public function send_request( $endpoint, $args, $method = 'POST', $return_plain = false ) {
		$token = $this->access_token();
		if ( ! $token ) {
			return null;
		}

		$response = self::send( $this->base . $endpoint, $args, $method, array( 'headers' => array( 'Authorization' => 'Bearer ' . $token ) ) );
		if ( ! $return_plain ) {
			return self::answer( $response );
		}

		return 200 === self::status( $response ) ? wp_remote_retrieve_body( $response ) : '';
	}

	/**
	 * What a BOX NOW error code means (integration manual v1.69), or '' for a code without a text.
	 *
	 * @param mixed $code Error code.
	 * @return string
	 */
	public static function error_text( $code ) {
		if ( ! is_scalar( $code ) ) {
			return '';
		}

		$texts = array(
			'P400' => __( 'BOX NOW did not accept some of the label data.', 'nashenski-commerce' ),
			'P401' => __( 'BOX NOW does not know this sender location. Pick one from the list.', 'nashenski-commerce' ),
			'P402' => __( 'BOX NOW does not know this locker. Pick a locker from the list.', 'nashenski-commerce' ),
			'P403' => __( 'Sending from any locker (AnyAPM) is not on for your account. Ask BOX NOW to turn it on.', 'nashenski-commerce' ),
			'P405' => __( 'Enter the phone number in full international form, like +359 88 123 4567.', 'nashenski-commerce' ),
			'P406' => __( 'Pick the box size: small, medium or large.', 'nashenski-commerce' ),
			'P407' => __( 'BOX NOW does not accept this country code.', 'nashenski-commerce' ),
			'P408' => __( 'Cash on delivery must be above 0 and below 5000.', 'nashenski-commerce' ),
			'P410' => __( 'This order number already has a BOX NOW label.', 'nashenski-commerce' ),
			'P411' => __( 'Cash on delivery is not on for your account. Ask BOX NOW to turn it on.', 'nashenski-commerce' ),
			'P413' => __( 'BOX NOW does not know this return warehouse.', 'nashenski-commerce' ),
			'P415' => __( 'Delivery to an address is not on for your account. Ask BOX NOW to turn it on.', 'nashenski-commerce' ),
			'P416' => __( 'Cash on delivery to an address is not on for your account. Ask BOX NOW to turn it on.', 'nashenski-commerce' ),
			'P420' => __( 'It is too late to cancel this parcel.', 'nashenski-commerce' ),
			'P421' => __( 'BOX NOW does not accept this parcel weight.', 'nashenski-commerce' ),
			'P466' => __( 'Your BOX NOW account has an unpaid bill, so no new labels can be made.', 'nashenski-commerce' ),
			'P600' => __( 'The locker is offline right now. Try again later.', 'nashenski-commerce' ),
		);

		return $texts[ (string) $code ] ?? '';
	}

	/**
	 * Gets the access token: the cached one of this system and login, else one login request. A failed
	 * login is not tried again for 5 minutes, unless forced.
	 *
	 * @param bool $forced Read the saved login again and forget an earlier failure.
	 */
	public function read_access_token( $forced = false ) {
		if ( $forced ) {
			$this->reload( 'client_id' );
			$this->reload( 'client_secret' );
			delete_transient( $this->failure_key() );
		}

		$cached = get_transient( $this->token_key() );
		$this->remember( 'token', $cached ? $cached : $this->log_in() );
	}

	/**
	 * Access token, or null.
	 *
	 * @return string|null
	 */
	public function access_token() {
		$token = $this->value( 'token' );

		return $token ? $token : null;
	}

	/**
	 * Empties the BOX NOW cache folder and the sender address file.
	 *
	 * @param bool $skip_cached_files Unused: BOX NOW keeps no file.
	 */
	public static function empty_cache( $skip_cached_files = false ) {
		self::clear_courier_folder( $skip_cached_files );
		Places::clear_origins();
	}

	/**
	 * Reads the saved client ID again.
	 */
	public function read_client_id() {
		$this->reload( 'client_id' );
	}

	/**
	 * Reads the saved client secret again.
	 */
	public function read_client_secret() {
		$this->reload( 'client_secret' );
	}

	/**
	 * Client ID as saved.
	 *
	 * @return mixed
	 */
	public function client_id() {
		return $this->value( 'client_id' );
	}

	/**
	 * Client secret as saved.
	 *
	 * @return mixed
	 */
	public function client_secret() {
		return $this->value( 'client_secret' );
	}

	/**
	 * One login request. A token is cached until a minute before it ends (at least a minute); any login
	 * without a token, also a 200 reply with an error body, is remembered as failed for 5 minutes.
	 *
	 * @return string|null
	 */
	private function log_in() {
		$id     = $this->value( 'client_id' );
		$secret = (string) $this->value( 'client_secret' );
		if ( empty( $id ) || '' === $secret || get_transient( $this->failure_key() ) ) {
			return null;
		}

		$body     = array(
			'grant_type'    => 'client_credentials',
			'client_id'     => $id,
			'client_secret' => $this->value( 'client_secret' ),
		);
		$response = self::send( $this->base . self::PATH_LOGIN, $body, 'POST' );
		$login    = 200 === self::status( $response ) ? self::json( $response ) : null;
		if ( empty( $login['access_token'] ) || ! is_string( $login['access_token'] ) ) {
			set_transient( $this->failure_key(), 1, 5 * MINUTE_IN_SECONDS );
			return null;
		}

		set_transient( $this->token_key(), $login['access_token'], max( 60, (int) ( $login['expires_in'] ?? 0 ) - 60 ) );

		return $login['access_token'];
	}

	/**
	 * Transient of the token: one per system and login.
	 *
	 * @return string
	 */
	private function token_key() {
		return 'nashenski_boxnow_token_' . md5( $this->base . $this->value( 'client_id' ) . $this->value( 'client_secret' ) );
	}

	/**
	 * Transient that marks a failed login of this system and login.
	 *
	 * @return string
	 */
	private function failure_key() {
		return 'nashenski_boxnow_auth_failed_' . md5( $this->token_key() );
	}

	/**
	 * The decoded reply. A failing status without a code gets the code "HTTP <status>" (any JSON body
	 * kept for its message); a reply with a code gets its message. Anything else comes back as decoded
	 * (null for no JSON, as a good cancel answers); false when BOX NOW did not answer at all (timeout,
	 * DNS, refused connection).
	 *
	 * @param array|\WP_Error $response Answer.
	 * @return mixed
	 */
	private static function answer( $response ) {
		$reply  = self::json( $response );
		$status = self::status( $response );
		if ( 0 === $status ) {
			return false;
		}
		if ( $status >= 400 && ! isset( $reply['code'] ) ) {
			$reply = array( 'code' => 'HTTP ' . $status ) + ( is_array( $reply ) ? $reply : array() );
		}

		return is_array( $reply ) && isset( $reply['code'] ) ? self::with_message( $reply ) : $reply;
	}

	/**
	 * Adds "message" to an error reply: "BOX NOW <code>: <text>", the text from error_text() or else
	 * BOX NOW's own message, then the schema errors.
	 *
	 * @param array $reply Reply with "code".
	 * @return array
	 */
	private static function with_message( array $reply ) {
		$code = $reply['code'];
		$text = self::error_text( $code );
		if ( '' === $text && isset( $reply['message'] ) && is_scalar( $reply['message'] ) ) {
			$text = (string) $reply['message'];
		}
		$reply['message'] = rtrim( 'BOX NOW ' . ( is_scalar( $code ) ? $code : wp_json_encode( $code ) ) . ': ' . $text, ' :' );

		if ( ! empty( $reply['jsonSchemaErrors'] ) && is_array( $reply['jsonSchemaErrors'] ) ) {
			$schema            = array_map( fn( $error ) => is_scalar( $error ) ? (string) $error : wp_json_encode( $error ), $reply['jsonSchemaErrors'] );
			$reply['message'] .= ' ' . implode( '. ', $schema );
		}

		return $reply;
	}
}
