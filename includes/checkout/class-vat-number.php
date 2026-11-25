<?php
/**
 * EU VAT number at checkout.
 *
 * @package Nashenski
 */

namespace Nashenski\Checkout;

use Ddeboer\Vatin\Exception\MaxConcurrentRequestsException;
use Ddeboer\Vatin\Exception\MaxConcurrentStateRequestsException;
use Ddeboer\Vatin\Exception\ServiceUnavailableException;
use Ddeboer\Vatin\Exception\ServiceUnreachableException;
use Ddeboer\Vatin\Exception\StateServiceUnavailableException;
use Ddeboer\Vatin\Exception\TimeoutException;
use Ddeboer\Vatin\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * The billing_vat_number field: its check (the number's pattern, or the EU VIES service), the VAT
 * exemption of a company buyer from another EU country, the order data and the REST field.
 */
class Vat_Number {
	/**
	 * Country prefixes the check knows (EL is Greece).
	 */
	const PREFIXES = array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'GB', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK' );

	/**
	 * VIES faults that mean the service is down: no new call for that country for a while.
	 */
	const OUTAGES = array( ServiceUnreachableException::class, ServiceUnavailableException::class, StateServiceUnavailableException::class, TimeoutException::class );

	/**
	 * The number checked in this request (vat_number) and its result (validation: valid true, false or
	 * null, error message or false); null before a check.
	 *
	 * @var array|null
	 */
	private static $checked = null;

	/**
	 * Country codes treated as the EU, built once per request.
	 *
	 * @var string[]|null
	 */
	private static $eu = null;

	/**
	 * The shopper's country by IP, looked up once per request.
	 *
	 * @var string|false|null
	 */
	private static $geo_country = null;

	/**
	 * Hooks into the classic and block checkouts, orders, refunds, taxes and the REST API.
	 */
	public function __construct() {
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'check_vat_at_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'check_block_order' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_draft', array( __CLASS__, 'refresh_block_totals' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'store_block_vat' ), 10, 2 );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'flag_totals_refresh' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'store_vat_on_order' ) );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'vat_field' ) );
		add_action( 'woocommerce_create_refund', array( __CLASS__, 'store_vat_on_refund' ) );
		add_filter( 'woocommerce_get_tax_location', array( __CLASS__, 'tax_place' ), 10, 2 );

		foreach ( array( 'woocommerce_api_order_response', 'woocommerce_rest_prepare_shop_order' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'expose_vat_number' ) );
		}

		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( __CLASS__, 'expose_vat_number' ), 10, 2 );
	}

	/**
	 * Country codes treated as the EU (GB, IM and MC included on purpose).
	 *
	 * @return string[]
	 */
	public static function eu_country_codes() {
		if ( null === self::$eu ) {
			self::$eu = apply_filters(
				'nashenski_vat_eu_countries',
				array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'IM', 'MC' )
			);
		}

		return self::$eu;
	}

	/**
	 * The customer pays VAT again and nothing is kept from an earlier check.
	 */
	public static function clear_vat_state() {
		$customer = WC()->customer;

		if ( $customer ) {
			$customer->set_is_vat_exempt( false );
		}

		self::$checked = null;
	}

	/**
	 * The billing field.
	 *
	 * @param array $fields Checkout fields.
	 * @return array
	 */
	public static function vat_field( $fields ) {
		$field = array(
			'label'    => __( 'VAT number', 'nashenski-commerce' ),
			'required' => 'yes' === \Nashenski\Core\Settings::get( 'store', 'vat_number_required' ),
			'class'    => array( 'form-row-first', 'nashenski-company__details' ),
			'id'       => 'nashenski_eu_vat_number',
			'priority' => 120,
		);

		// Replaces a field of the same key in its place, else comes last.
		return array_merge( $fields, array( 'billing' => array_merge( $fields['billing'] ?? array(), array( 'billing_vat_number' => $field ) ) ) );
	}

	/**
	 * The VAT number prefix of a country: Greece is EL, the Isle of Man GB, Monaco FR.
	 *
	 * @param string $country Country code.
	 * @return string
	 */
	public static function vat_prefix( $country ) {
		$own = array(
			'GR' => 'EL',
			'IM' => 'GB',
			'MC' => 'FR',
		);

		return $own[ $country ] ?? $country;
	}

	/**
	 * A number in capitals without separators and without a leading EU country prefix.
	 *
	 * @param string $vat VAT number.
	 * @return string
	 */
	public static function clean_vat_number( $vat ) {
		$vat = str_replace( array( ' ', '-', '_', '.' ), '', strtoupper( (string) $vat ) );

		return in_array( substr( $vat, 0, 2 ), array_merge( self::eu_country_codes(), array( 'EL' ) ), true ) ? substr( $vat, 2 ) : $vat;
	}

	/**
	 * The shopper's country from WooCommerce's own IP database (no outside service), or false.
	 *
	 * @return string|false
	 */
	public static function geo_country() {
		return self::$geo_country ??= \WC_Geolocation::geolocate_ip( '', false, false )['country'];
	}

	/**
	 * Checks a number against its country's pattern, and with VIES on also against
	 * the EU register. Answers are kept for a week; after an outage VIES is not asked for 5 minutes.
	 *
	 * @param string $vat_number Number as typed.
	 * @param string $country    Billing country.
	 * @return bool|\WP_Error
	 */
	public static function is_number_valid( $vat_number, $country ) {
		// Not empty(): the number "0" must be checked, not waved through.
		if ( '' === trim( (string) $vat_number ) && 'yes' !== \Nashenski\Core\Settings::get( 'store', 'vat_number_required' ) ) {
			return true;
		}

		$prefix = self::vat_prefix( $country );
		$vatin  = $prefix . self::bare_number( $vat_number, $prefix, $country );
		$vies   = self::vies_on();
		$cache  = 'nashenski_vat_number_' . md5( ( $vies ? 'vies' : 'local' ) . '|' . $vatin );
		$known  = get_transient( $cache );

		if ( false !== $known ) {
			return 'yes' === $known;
		}

		if ( ! in_array( $prefix, self::PREFIXES, true ) ) {
			return new \WP_Error( 'api', __( 'VAT numbers of this country cannot be checked.', 'nashenski-commerce' ) );
		}

		$down = 'nashenski_vies_failed_' . strtolower( $prefix );

		if ( $vies && get_transient( $down ) ) {
			return self::no_answer();
		}

		try {
			$valid = ( new Validator( new Vies_Client() ) )->isValid( $vatin, $vies );
		} catch ( \Exception $fault ) {
			if ( in_array( get_class( $fault ), self::OUTAGES, true ) ) {
				set_transient( $down, 1, 5 * MINUTE_IN_SECONDS );
			}

			// Only an outage or a busy VIES is worth asking again later; a refused request stays an error.
			return self::no_answer( in_array( get_class( $fault ), array_merge( self::OUTAGES, array( MaxConcurrentRequestsException::class, MaxConcurrentStateRequestsException::class ) ), true ) );
		}

		set_transient( $cache, $valid ? 'yes' : 'no', WEEK_IN_SECONDS );

		return $valid;
	}

	/**
	 * Whether numbers are asked in VIES: the setting is on.
	 *
	 * @return bool
	 */
	public static function vies_on() {
		return 'yes' === \Nashenski\Core\Settings::get( 'documents', 'vies_check' );
	}

	/**
	 * Runs the check and keeps the number and its result for the order.
	 *
	 * @param string $vat_number      Number as typed.
	 * @param string $billing_country Billing country.
	 */
	public static function check_number( $vat_number, $billing_country ) {
		$result = self::is_number_valid( $vat_number, $billing_country );
		$failed = is_wp_error( $result );

		self::$checked = array(
			'vat_number' => $vat_number,
			'validation' => array(
				'valid' => $failed ? null : $result,
				'error' => $failed ? $result->get_error_message() : false,
			),
			'down'       => $failed && 'vies_down' === $result->get_error_data(),
		);
	}

	/**
	 * Why a number was refused: it carries another country's prefix, VIES does not know a well-formed
	 * number, or it is not a number of the billing country.
	 *
	 * @param string $number  Number as typed.
	 * @param string $country Billing country.
	 * @return string
	 */
	private static function refused_text( $number, $country ) {
		$start = strtoupper( substr( trim( (string) $number ), 0, 2 ) );

		if ( in_array( $start, self::PREFIXES, true ) && self::vat_prefix( $country ) !== $start ) {
			/* translators: 1: the number typed, 2: billing country code */
			return sprintf( __( 'The VAT number %1$s does not match the billing country %2$s.', 'nashenski-commerce' ), $number, $country );
		}

		$prefix = self::vat_prefix( $country );
		// The format check is local: only a well-formed number was refused by VIES itself.
		if ( self::vies_on() && ( new Validator() )->isValid( $prefix . self::bare_number( $number, $prefix, $country ), false ) ) {
			/* translators: %s: the number typed */
			return sprintf( __( 'The EU VAT register (VIES) does not recognise the VAT number %s. Check the number and try again.', 'nashenski-commerce' ), $number );
		}

		/* translators: 1: the number typed, 2: billing country code */
		return sprintf( __( 'The VAT number %1$s is not a valid VAT number for %2$s.', 'nashenski-commerce' ), $number, $country );
	}

	/**
	 * Whether a confirmed number takes the VAT off: VIES is on and the billing country is another EU country.
	 *
	 * @param string $billing_country Billing country.
	 * @return bool
	 */
	public static function may_exempt( $billing_country ) {
		return self::vies_on() && in_array( $billing_country, self::eu_country_codes(), true ) && ! self::is_home_country( $billing_country );
	}

	/**
	 * Whether the order being placed waits for VIES (it did not answer): VAT is charged, checked again later.
	 *
	 * @return bool
	 */
	public static function vies_pending() {
		return ! empty( self::$checked['down'] );
	}

	/**
	 * The shopper's text when VIES did not answer: VAT is charged and refunded once VIES confirms.
	 *
	 * @return string
	 */
	public static function down_text() {
		return __( 'The EU VIES service did not answer, so your VAT number could not be checked and VAT is charged. We will check the number again and refund the VAT once VIES confirms it.', 'nashenski-commerce' );
	}

	/**
	 * Whether the billing country is the shop's own (Great Britain and the Isle of Man count as one).
	 *
	 * @param string $billing_country Country code.
	 * @return bool
	 */
	public static function is_home_country( $billing_country ) {
		$one = array( 'IM' => 'GB' );
		$own = WC()->countries->get_base_country();

		return ( $one[ $own ] ?? $own ) === ( $one[ $billing_country ] ?? $billing_country );
	}

	/**
	 * Sets the VAT exemption for a buyer outside the shop's country; the filter may decide otherwise.
	 *
	 * @param bool   $exempt           Exempt or not.
	 * @param string $billing_country  Billing country.
	 * @param string $shipping_country Shipping country.
	 */
	public static function apply_vat_exemption( $exempt, $billing_country, $shipping_country ) {
		if ( self::is_home_country( $billing_country ) ) {
			return;
		}

		WC()->customer->set_is_vat_exempt( apply_filters( 'nashenski_vat_exempt', $exempt, false, $billing_country, $shipping_country ) );
	}

	/**
	 * Classic place order: the checks of check_order_number() on the posted form; a refused number
	 * stops the order with a notice.
	 */
	public static function check_vat_at_checkout() {
		$country  = \Nashenski\Core\Request::checkout( 'billing_country' );
		$shipping = \Nashenski\Core\Request::checkout( 'ship_to_different_address' ) ? (string) \Nashenski\Core\Request::checkout( 'shipping_country' ) : '';
		$error    = self::check_order_number( \Nashenski\Core\Request::checkout( 'billing_vat_number' ), $country, (bool) \Nashenski\Core\Request::checkout( 'billing_nashenski_is_company' ), '' === $shipping ? $country : $shipping );

		if ( '' !== $error ) {
			wc_add_notice( $error, 'error' );
		}
	}

	/**
	 * Place order, both checkouts: a company order with a wrong number, or a check that could not run,
	 * gets the reason back. A number VIES confirms takes the VAT off again (clear_vat_state() put it back
	 * on); when VIES does not answer the order goes through with VAT and Vies_Recheck asks again later.
	 * Nothing is reported while the check is switched off ("no").
	 *
	 * @param string $number   Number as typed.
	 * @param string $country  Billing country.
	 * @param bool   $company  The "invoice for a company" box is ticked.
	 * @param string $shipping Shipping country.
	 * @return string Why the order stops, or ''.
	 */
	private static function check_order_number( $number, $country, $company, $shipping ) {
		self::clear_vat_state();
		self::check_number( $number, $country );

		if ( 'no' === \Nashenski\Core\Settings::get( 'documents', 'vies_check' ) || ! $company || '' === $number ) {
			// A private buyer's hidden field is still posted: no refund to promise.
			self::$checked['down'] = false;
			return '';
		}

		$result = self::$checked['validation'];

		if ( false === $result['valid'] ) {
			return self::refused_text( $number, $country );
		}

		if ( self::$checked['down'] ) {
			// The thank-you page and the emails tell the shopper (Vies_Recheck); a notice here would show on a later page.
			// A company of the shop's own country pays VAT anyway: nothing to check again.
			self::$checked['down'] = self::may_exempt( $country );
		} elseif ( $result['error'] ) {
			return $result['error'];
		} elseif ( true === $result['valid'] && self::may_exempt( $country ) ) {
			self::apply_vat_exemption( true, $country, $shipping );
		}

		return '';
	}

	/**
	 * Block checkout, place order: the classic check on the order's company fields. It runs before the
	 * totals are calculated, so the order is made without the VAT a confirmed number takes off; a
	 * refused number stops the order. Paying an order placed earlier (checkout/{id}) keeps its VAT data.
	 *
	 * @param \WC_Customer     $customer Customer.
	 * @param \WP_REST_Request $request  Store API request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the number is refused or cannot be checked.
	 */
	public static function check_block_order( $customer, $request ) {
		if ( isset( $request->get_url_params()['id'] ) ) {
			return;
		}

		$error = self::check_block_request( $request );

		if ( '' !== $error ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'nashenski_vat_number', esc_html( $error ), 400 );
		}
	}

	/**
	 * Block checkout, a form update: the same check sets the VAT exemption and the cart is calculated
	 * again, so the totals shown are the order's. Nothing is reported here; placing the order does.
	 *
	 * @param \WP_REST_Request $request Store API request.
	 * @param \WC_Order|null   $order   The order the update reached, or null when it only updated the customer.
	 */
	public static function refresh_block_totals( $request, $order = null ) {
		if ( ! WC()->customer || ! WC()->cart ) {
			return;
		}

		self::check_block_request( $request, $order ? $order : WC()->customer );
		// The exemption stays in the session, so the next cart update shows the same totals.
		WC()->customer->save();
		WC()->cart->calculate_totals();
	}

	/**
	 * Block checkout: the order's VAT data as in the classic checkout. A form update that reaches an
	 * order (WooCommerce before 10.8, or an unpaid order paid again) only refreshes the totals.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Store API request.
	 */
	public static function store_block_vat( $order, $request ) {
		if ( 'POST' !== $request->get_method() ) {
			self::refresh_block_totals( $request, $order );
		} elseif ( null !== self::$checked ) {
			self::store_vat_on_order( $order );
		}
	}

	/**
	 * The place order check on a Store API request: the company box and VAT number among its additional
	 * fields, the countries from the customer it updated.
	 *
	 * @param \WP_REST_Request            $request Store API request.
	 * @param \WC_Customer|\WC_Order|null $saved   Where WooCommerce saved the fields a form update leaves out.
	 * @return string Why the order stops, or ''.
	 */
	private static function check_block_request( $request, $saved = null ) {
		$fields = (array) ( $request['additional_fields'] ?? array() );

		// A form update sends only the fields that changed; the others are as WooCommerce saved them.
		if ( $saved && 'POST' !== $request->get_method() ) {
			$checkout_fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );

			foreach ( array( 'nashenski/to-company', 'nashenski/company-vat' ) as $key ) {
				if ( ! array_key_exists( $key, $fields ) ) {
					$fields[ $key ] = $checkout_fields->get_field_from_object( $key, $saved, 'other' );
				}
			}
		}

		$company  = ! empty( $fields['nashenski/to-company'] );
		$country  = (string) WC()->customer->get_billing_country();
		$shipping = (string) WC()->customer->get_shipping_country();
		// A hidden field may still be posted; WooCommerce saves it empty, so the check reads it empty too.
		$number = $company ? sanitize_text_field( (string) ( $fields['nashenski/company-vat'] ?? '' ) ) : '';

		return self::check_order_number( $number, $country, $company, '' === $shipping ? $country : $shipping );
	}

	/**
	 * Totals refresh: a number VIES confirms for a company in another EU country takes the VAT off (a
	 * format check alone never does); a wrong one or a check that could not run says so. When VIES
	 * does not answer, VAT stays and the shopper is told it is refunded once VIES confirms.
	 *
	 * @param string $form_data The checkout form as a query string.
	 * @return string|null The form unchanged when the cart needs no payment.
	 */
	public static function flag_totals_refresh( $form_data ) {
		if ( WC()->cart && ! WC()->cart->needs_payment() ) {
			return $form_data;
		}

		parse_str( (string) $form_data, $form );
		$form = map_deep( $form, 'sanitize_text_field' );

		self::clear_vat_state();

		$billing = $form['billing_country'] ?? '';
		$number  = $form['billing_vat_number'] ?? '';

		if ( '' === $billing && empty( $form['shipping_country'] ) ) {
			return null;
		}

		if ( empty( $form['billing_nashenski_is_company'] ) || 'no' === \Nashenski\Core\Settings::get( 'documents', 'vies_check' ) || '' === $number || ! in_array( $billing, self::eu_country_codes(), true ) ) {
			return null;
		}

		self::check_number( $number, $billing );

		$result = self::$checked['validation'];

		if ( true === $result['valid'] && self::vies_on() ) {
			self::apply_vat_exemption( true, $billing, empty( $form['ship_to_different_address'] ) || empty( $form['shipping_country'] ) ? $billing : $form['shipping_country'] );
		} elseif ( false === $result['valid'] ) {
			wc_add_notice( self::refused_text( $number, $billing ), 'error' );
		} elseif ( self::$checked['down'] && self::may_exempt( $billing ) ) {
			wc_add_notice( self::down_text(), 'notice' );
		} elseif ( null === $result['valid'] && ! self::$checked['down'] ) {
			wc_add_notice( $result['error'], 'error' );
		}

		return null;
	}

	/**
	 * Whether the cart holds something that is not shipped.
	 *
	 * @return bool
	 */
	public static function basket_is_digital() {
		$digital = false;

		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $line ) {
			if ( ! $line['data']->needs_shipping() ) {
				$digital = true;
				break;
			}
		}

		return apply_filters( 'nashenski_vat_basket_is_digital', $digital );
	}

	/**
	 * Digital goods are taxed where the buyer lives: the tax class chosen for them uses the billing address.
	 *
	 * @param array  $location  Country, state, postcode, city.
	 * @param string $tax_class Tax class ('' is the standard class, which never matches: see BUG 11).
	 * @return array
	 */
	public static function tax_place( $location, $tax_class = '' ) {
		$customer = WC()->customer;
		$digital  = $customer && \Nashenski\Core\Settings::get( 'documents', 'digital_tax_classes' ) === sanitize_title( $tax_class );

		return $digital ? array( $customer->get_billing_country(), $customer->get_billing_state(), $customer->get_billing_postcode(), $customer->get_billing_city() ) : $location;
	}

	/**
	 * Adds vat_number to an order in the REST and legacy API answers.
	 *
	 * @param \WP_REST_Response|array $response Answer.
	 * @param \WC_Order|null          $order    Order, when the route passes it.
	 * @return \WP_REST_Response|array
	 */
	public static function expose_vat_number( $response, $order = null ) {
		$rest = $response instanceof \WP_REST_Response;

		if ( ! $order instanceof \WC_Order ) {
			$data  = $rest ? $response->get_data() : $response;
			$order = wc_get_order( $data['id'] ?? 0 );
		}

		$vat = $order ? $order->get_meta( '_billing_vat_number' ) : null;

		if ( null !== $vat && $rest ) {
			$response->data['vat_number'] = $vat;
		} elseif ( null !== $vat ) {
			$response['vat_number'] = $vat;
		}

		return $response;
	}

	/**
	 * New order: the number as typed (false when no check ran in this request), the check's answer,
	 * a VIES check still to make (VIES did not answer) and the shopper's IP country.
	 *
	 * @param \WC_Order $order Order being created.
	 */
	public static function store_vat_on_order( $order ) {
		$order->update_meta_data( '_billing_vat_number', self::$checked['vat_number'] ?? false );

		$valid = self::$checked['validation']['valid'] ?? null;

		if ( null !== $valid ) {
			$order->update_meta_data( '_nashenski_vat_number_is_validated', 'true' );
			$order->update_meta_data( '_nashenski_vat_number_is_valid', true === $valid ? 'true' : 'false' );
		}

		if ( self::vies_pending() ) {
			$order->update_meta_data( \Nashenski\Orders\Vies_Recheck::PENDING, 'yes' );
		} else {
			// WooCommerce reuses an unpaid order on a retry: an earlier wait no longer holds.
			$order->delete_meta_data( \Nashenski\Orders\Vies_Recheck::PENDING );
		}

		$country = self::geo_country();

		if ( false !== $country ) {
			$order->update_meta_data( '_customer_ip_country', $country );
			$order->update_meta_data( '_customer_self_declared_country', null !== \Nashenski\Core\Request::checkout( 'location_confirmation', null ) ? 'true' : 'false' );
		}
	}

	/**
	 * A refund carries the number of the order it refunds.
	 *
	 * @param \WC_Order_Refund $refund Refund being created.
	 */
	public static function store_vat_on_refund( $refund ) {
		$refund->update_meta_data( '_billing_vat_number', \Nashenski\Core\Vat::order_vat_number( wc_get_order( $refund->get_parent_id() ) ) );
	}

	/**
	 * The number without separators and without its country prefix at the start (Greek numbers
	 * may start with EL or GR).
	 *
	 * @param string $vat_number Number as typed.
	 * @param string $prefix     VAT prefix of the country.
	 * @param string $country    Billing country.
	 * @return string
	 */
	private static function bare_number( $vat_number, $prefix, $country ) {
		$number = str_replace( array( ' ', '.', '-', ',' ), '', strtoupper( trim( (string) $vat_number ) ) );

		foreach ( 'GR' === $country ? array( 'EL', 'GR' ) : array( $prefix ) as $start ) {
			if ( '' !== $start && 0 === strpos( $number, $start ) ) {
				return substr( $number, strlen( $start ) );
			}
		}

		return $number;
	}

	/**
	 * The answer when VIES could not be asked; data 'vies_down' when it is worth asking again later.
	 *
	 * @param bool $down VIES is down or busy (not a refused request).
	 * @return \WP_Error
	 */
	private static function no_answer( $down = true ) {
		return new \WP_Error( 'api', __( 'The VAT number check service did not answer. Please try again in a few minutes.', 'nashenski-commerce' ), $down ? 'vies_down' : '' );
	}
}
