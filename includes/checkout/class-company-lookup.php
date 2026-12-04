<?php
/**
 * Company details from the Bulgarian register (CompanyBook) at checkout.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in (docs/plans/company-lookup.md): when the customer types the company's EIK, the checkout asks
 * CompanyBook through the route nashenski/v1/company and fills the company fields it finds empty. Off, or
 * with no key: no route, no script, no request leaves the site. The key never reaches the browser; answers
 * are kept 7 days per EIK ("not found" 1 day) and each visitor may ask 10 times in 10 minutes.
 */
class Company_Lookup {
	/** CompanyBook's company endpoint; the EIK follows. */
	const API = 'https://api.companybook.bg/api/companies/';

	/** Lookups per visitor in RATE_WINDOW seconds. */
	const RATE_LIMIT  = 10;
	const RATE_WINDOW = 600;

	/** CompanyBook's legalForm (always the full name, lower case here) => the short form an invoice uses. */
	const LEGAL_FORMS = array(
		'еднолично дружество с ограничена отговорност' => 'ЕООД',
		'дружество с ограничена отговорност'           => 'ООД',
		'акционерно дружество'                         => 'АД',
		'еднолично акционерно дружество'               => 'ЕАД',
		'едноличен търговец'                           => 'ЕТ',
		'събирателно дружество'                        => 'СД',
		'командитно дружество'                         => 'КД',
		'командитно дружество с акции'                 => 'КДА',
		'дружество с променлив капитал'                => 'ДПК',
		'еднолично дружество с променлив капитал'      => 'ЕДПК',
		'акционерно дружество със специална инвестиционна цел' => 'АДСИЦ',
	);

	/**
	 * Whether the shop turned the lookup on and saved a key.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === Settings::get( 'checkout', 'company_lookup' ) && '' !== self::key();
	}

	/**
	 * The shop's CompanyBook key.
	 *
	 * @return string
	 */
	private static function key() {
		return trim( (string) Settings::get( 'checkout', 'companybook_key' ) );
	}

	/**
	 * Hooks the route and the checkout scripts, only while the lookup is on.
	 */
	public static function start() {
		if ( ! self::enabled() ) {
			return;
		}

		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_woo' ), 25 );
		// FluentCart enqueues its checkout script in the footer (see Fluent_Pickers::enqueue()).
		add_action( 'wp_footer', array( __CLASS__, 'enqueue_fluent' ), 15 );
	}

	/**
	 * The route the checkout script asks.
	 */
	public static function register_route() {
		register_rest_route(
			'nashenski/v1',
			'/company',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest' ),
				'permission_callback' => array( __CLASS__, 'may_ask' ),
				'args'                => array(
					'id' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Guests too: the checkout's wp_rest nonce, sent as _wpnonce (WordPress reads it there too), so only a
	 * page of this shop asks.
	 *
	 * @return bool
	 */
	public static function may_ask() {
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wp_rest' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * GET nashenski/v1/company?id=: the company's details and the line the customer reads, or an error with it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest( $request ) {
		$found = self::lookup( (string) $request['id'], Quick_Order::client_ip() );

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		/* translators: %s: company name */
		$message = sprintf( __( 'Found: %s. Check the details and change them if needed.', 'nashenski-commerce' ), $found['name'] );

		if ( ! $found['active'] ) {
			$message .= ' ' . __( 'The register shows this company as not active.', 'nashenski-commerce' );
		}

		$response = new \WP_REST_Response(
			array(
				'company' => $found,
				'message' => $message,
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * The company of an EIK: from the cache, else from CompanyBook.
	 *
	 * @param string $id Typed EIK, with or without BG and spaces.
	 * @param string $ip Visitor's address, for the rate limit.
	 * @return array|\WP_Error Keys of map_reply(), or an error whose message the customer reads.
	 */
	public static function lookup( $id, $ip ) {
		$eik = strtoupper( (string) preg_replace( '/\s+/', '', $id ) );
		$eik = 0 === strpos( $eik, 'BG' ) ? substr( $eik, 2 ) : $eik;

		if ( ! Company_Fields::is_eik( $eik ) ) {
			return new \WP_Error( 'nashenski_invalid_eik', __( 'This EIK is not valid. Please check the number.', 'nashenski-commerce' ), array( 'status' => 400 ) );
		}

		$rate = 'nashenski_company_rate_' . md5( wp_salt( 'nonce' ) . $ip );
		$used = (int) get_transient( $rate );

		if ( $used >= self::RATE_LIMIT ) {
			return new \WP_Error( 'nashenski_company_limit', __( 'Too many lookups. Type the details yourself or try again in a few minutes.', 'nashenski-commerce' ), array( 'status' => 429 ) );
		}

		set_transient( $rate, $used + 1, self::RATE_WINDOW );

		$cache  = 'nashenski_company_' . $eik;
		$cached = get_transient( $cache );

		if ( ! is_array( $cached ) ) {
			$cached = self::ask( $eik );

			if ( is_array( $cached ) ) {
				set_transient( $cache, $cached, $cached ? 7 * DAY_IN_SECONDS : DAY_IN_SECONDS );
			}
		}

		if ( is_array( $cached ) && $cached ) {
			return $cached;
		}

		return is_array( $cached ) ? new \WP_Error( 'nashenski_company_not_found', __( 'No company with this EIK in the register. Type the details yourself.', 'nashenski-commerce' ), array( 'status' => 404 ) ) : self::unavailable();
	}

	/**
	 * One request to CompanyBook.
	 *
	 * @param string $eik Valid EIK.
	 * @return array|null The mapped company, an empty array for "not found", null when there is no answer.
	 */
	private static function ask( $eik ) {
		$reply = wp_safe_remote_get(
			self::API . rawurlencode( $eik ) . '?with_data=true',
			array(
				'timeout' => 5,
				'headers' => array(
					'X-API-Key' => self::key(),
					'Accept'    => 'application/json',
				),
			)
		);

		if ( is_wp_error( $reply ) ) {
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $reply );

		if ( 404 === $code ) {
			return array();
		}

		$body = 200 === $code ? json_decode( wp_remote_retrieve_body( $reply ), true ) : null;

		// 401 bad key, 429 the shop's daily limit, 5xx or no answer: the customer types the details.
		if ( ! is_array( $body ) ) {
			return null;
		}

		$company = self::map_reply( $body );

		return '' === $company['name'] ? array() : $company;
	}

	/**
	 * The error the customer reads when the register cannot be asked.
	 *
	 * @return \WP_Error
	 */
	private static function unavailable() {
		return new \WP_Error( 'nashenski_company_unavailable', __( 'The company lookup is not available right now. Type the details yourself.', 'nashenski-commerce' ), array( 'status' => 503 ) );
	}

	/**
	 * CompanyBook's reply in the fields the checkout fills. Only these leave the server.
	 *
	 * @param array $body Decoded reply: { company: { companyName, legalForm, status, seat, managers, registerInfo } }.
	 * @return array name, mol, address, city, postcode, vat (strings) and active (bool).
	 */
	public static function map_reply( array $body ) {
		$company = isset( $body['company'] ) && is_array( $body['company'] ) ? $body['company'] : $body;
		$text    = static fn( $value ) => is_scalar( $value ) ? trim( (string) $value ) : '';

		$name = $company['companyName'] ?? ( $company['name'] ?? '' );
		$name = $text( is_array( $name ) ? ( $name['name'] ?? '' ) : $name );
		$form = self::LEGAL_FORMS[ mb_strtolower( $text( $company['legalForm'] ?? '' ) ) ] ?? '';

		// The register keeps the name without its form; an invoice names "ПРИМЕР ЕООД", or "ЕТ ИВАН ИВАНОВ".
		if ( '' !== $name && '' !== $form && ! preg_match( '/(^|\s)' . preg_quote( $form, '/' ) . '($|\s)/u', $name ) ) {
			$name = 'ЕТ' === $form ? $form . ' ' . $name : $name . ' ' . $form;
		}

		$seat = isset( $company['seat'] ) && is_array( $company['seat'] ) ? $company['seat'] : array();

		if ( isset( $seat['address'] ) && ! isset( $seat['street'] ) ) {
			// The docs' second shape: { country, address } with the address as one line.
			$address = $text( $seat['address'] );
		} else {
			// Register data is Bulgarian, so are the abbreviations of the address parts.
			$parts = array(
				$text( $seat['area'] ?? '' ),
				trim( $text( $seat['street'] ?? '' ) . ' ' . $text( $seat['streetNumber'] ?? '' ) ),
			);
			$marks = array(
				'block'     => 'бл.',
				'entrance'  => 'вх.',
				'floor'     => 'ет.',
				'apartment' => 'ап.',
			);

			foreach ( $marks as $key => $mark ) {
				$parts[] = '' === $text( $seat[ $key ] ?? '' ) ? '' : $mark . ' ' . $text( $seat[ $key ] );
			}

			$address = implode( ', ', array_filter( $parts, 'strlen' ) );
		}

		// The MOL: the first manager; a company without managers (an АД) has representatives, a sole trader is the person.
		$mol = '';

		foreach ( array( 'managers', 'representatives', 'physicalPersonTrader', 'boardOfDirectors' ) as $list ) {
			$person = $company[ $list ] ?? null;
			$person = is_array( $person ) && isset( $person[0] ) ? $person[0] : $person;
			$mol    = is_array( $person ) ? $text( $person['name'] ?? '' ) : '';

			if ( '' !== $mol ) {
				break;
			}
		}

		$info = isset( $company['registerInfo'] ) && is_array( $company['registerInfo'] ) ? $company['registerInfo'] : array();
		$vat  = strtoupper( (string) preg_replace( '/\s+/', '', $text( $info['vat'] ?? '' ) ) );

		return array(
			'name'     => $name,
			'mol'      => $mol,
			'address'  => $address,
			// "гр. София" is София to couriers and documents.
			'city'     => (string) preg_replace( '/^(гр|с)\.\s*/u', '', $text( $seat['settlement'] ?? '' ) ),
			'postcode' => $text( $seat['postCode'] ?? '' ),
			// Only a number: a bare one gets the BG prefix; a yes/no flag fills nothing.
			'vat'      => preg_match( '/^(BG)?\d{9,10}$/', $vat ) ? 'BG' . preg_replace( '/^BG/', '', $vat ) : '',
			// L struck off, C wound up; N and E are active, an unknown status warns no one.
			'active'   => ! in_array( $text( $company['status'] ?? '' ), array( 'L', 'C' ), true ),
		);
	}

	/**
	 * Action wp_enqueue_scripts: the script on the WooCommerce checkout, while its company fields are on.
	 */
	public static function enqueue_woo() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! \Nashenski\Documents\Mode::enabled() ) {
			return;
		}

		self::enqueue( Pickers::is_block_checkout() ? 'block' : 'classic' );
	}

	/**
	 * Action wp_footer: the script wherever FluentCart loads its checkout script.
	 */
	public static function enqueue_fluent() {
		if ( wp_script_is( Fluent_Pickers::FLUENT_SCRIPT ) ) {
			self::enqueue( 'fluent' );
		}
	}

	/**
	 * The script and what it needs.
	 *
	 * @param string $mode classic, block or fluent.
	 */
	private static function enqueue( $mode ) {
		$file = 'assets/js/company-lookup.js';
		$deps = 'block' === $mode ? array( 'wp-data', 'wc-blocks-data-store' ) : array();

		wp_enqueue_script( 'nashenski-company-lookup', nashenski()->base_url() . $file, $deps, Commerce::RELEASE . '-' . filemtime( nashenski()->base_path() . $file ), true );
		wp_localize_script(
			'nashenski-company-lookup',
			'nashenskiCompanyLookup',
			array(
				'mode'        => $mode,
				'url'         => esc_url_raw( rest_url( 'nashenski/v1/company' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'unavailable' => __( 'The company lookup is not available right now. Type the details yourself.', 'nashenski-commerce' ),
			)
		);
	}
}
