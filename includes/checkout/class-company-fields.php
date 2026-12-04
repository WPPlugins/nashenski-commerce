<?php
/**
 * Company fields.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * Company invoice fields at checkout: "I want an invoice for a company", then company name, EIK,
 * VAT number, MOL, town and address. Loaded while "Enable invoices" is on (Invoice\Mode::enabled()).
 * Classic field keys are billing_nashenski_*, order meta _billing_nashenski_* (16A, Q4); the block ids stay.
 *
 * - Classic and page builder checkouts: the fields come from Company (billing fields). When a
 *   builder checkout is made of single field elements and the template has none of them, the
 *   script places them after the billing fields.
 * - Block checkout: the same fields through WooCommerce's additional checkout fields, shown only
 *   when the box is ticked, and saved into the same order data, so documents read them the same way.
 */
class Company_Fields {
	/**
	 * Block checkout field ID => order meta (or "company" for the billing company name).
	 */
	const BLOCK_FIELDS = array(
		'nashenski/to-company'         => '_billing_nashenski_is_company',
		'nashenski/company-name'       => 'company',
		'nashenski/company-eik'        => '_billing_nashenski_company_id',
		'nashenski/company-vat'        => '_billing_vat_number',
		'nashenski/company-mol'        => '_billing_nashenski_manager',
		'nashenski/company-settlement' => '_billing_nashenski_company_town',
		'nashenski/company-address'    => '_billing_nashenski_company_address',
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		new Company_Billing();

		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_fields' ) );
		add_action( 'woocommerce_set_additional_field_value', array( __CLASS__, 'save_block_field' ), 10, 4 );
		add_action( 'wp_footer', array( __CLASS__, 'print_template' ) );
	}

	/**
	 * JSON Schema rule: the "company invoice" box is ticked.
	 */
	private static function when_ticked() {
		return array(
			'checkout' => array(
				'properties' => array(
					'additional_fields' => array(
						'required'   => array( 'nashenski/to-company' ),
						'properties' => array(
							'nashenski/to-company' => array( 'const' => true ),
						),
					),
				),
			),
		);
	}

	/**
	 * When not ticked.
	 *
	 * @return array Result.
	 */
	private static function when_not_ticked() {
		return array(
			'checkout' => array(
				'properties' => array(
					'additional_fields' => array(
						'properties' => array(
							'nashenski/to-company' => array( 'not' => array( 'const' => true ) ),
						),
					),
				),
			),
		);
	}

	/**
	 * Register block fields.
	 */
	public static function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'nashenski/to-company',
				'label'         => __( 'I want an invoice for a company', 'nashenski-commerce' ),
				// A checkbox is never required, so it would read "(optional)".
				'optionalLabel' => __( 'I want an invoice for a company', 'nashenski-commerce' ),
				'location'      => 'order',
				'type'          => 'checkbox',
				'hidden'        => \Nashenski\Coupons\Woo_Voucher::only_vouchers_rule(),
			)
		);

		$vat_required = 'yes' === \Nashenski\Core\Settings::get( 'store', 'vat_number_required' );
		$fields       = array(
			'nashenski/company-name'       => array( __( 'Company name', 'nashenski-commerce' ), true ),
			'nashenski/company-eik'        => array( __( 'EIK', 'nashenski-commerce' ), true ),
			'nashenski/company-vat'        => array( __( 'VAT number', 'nashenski-commerce' ), $vat_required ),
			'nashenski/company-mol'        => array( __( 'MOL (responsible person)', 'nashenski-commerce' ), true ),
			'nashenski/company-settlement' => array( __( 'Registered town', 'nashenski-commerce' ), true ),
			'nashenski/company-address'    => array( __( 'Registered address', 'nashenski-commerce' ), true ),
		);

		foreach ( $fields as $id => $field ) {
			$args = array(
				'id'                => $id,
				'label'             => $field[0],
				'optionalLabel'     => $field[0] . ' ' . __( '(optional)', 'nashenski-commerce' ),
				'location'          => 'order',
				'type'              => 'text',
				'required'          => $field[1] ? self::when_ticked() : false,
				'hidden'            => self::when_not_ticked(),
				'sanitize_callback' => function ( $value ) {
					return sanitize_text_field( (string) $value );
				},
			);

			if ( 'nashenski/company-eik' === $id ) {
				$args['validate_callback'] = array( __CLASS__, 'validate_eik' );
			}

			woocommerce_register_additional_checkout_field( $args );
		}
	}

	/**
	 * Bulgarian EIK: 9 or 13 digits with valid check digits, optionally with the BG prefix. Empty passes.
	 *
	 * @param mixed $value Value.
	 * @return true|\WP_Error
	 */
	public static function validate_eik( $value ) {
		$digits = preg_replace( '/^BG/i', '', preg_replace( '/\s+/', '', (string) $value ) );

		if ( '' === $digits ) {
			return true;
		}

		if ( ! preg_match( '/^(\d{9}|\d{13})$/', $digits ) ) {
			return new \WP_Error( 'nashenski_invalid_eik', __( 'The EIK has 9 or 13 digits.', 'nashenski-commerce' ) );
		}

		return self::is_eik( $digits ) ? true : new \WP_Error( 'nashenski_invalid_eik', __( 'This EIK is not valid. Please check the number.', 'nashenski-commerce' ) );
	}

	/**
	 * Whether digits are a valid EIK (BULSTAT): 9 digits, or 13 for a branch whose first 9 are a valid
	 * EIK themselves, each with the register's check digit. The one rule for every EIK the plugin takes.
	 *
	 * @param mixed $eik Digits only.
	 * @return bool
	 */
	public static function is_eik( $eik ) {
		$eik = (string) $eik;

		if ( ! preg_match( '/^(\d{9}|\d{13})$/', $eik ) || 0 === (int) substr( $eik, 0, 8 ) ) {
			return false;
		}

		$digits = array_map( 'intval', str_split( $eik ) );

		if ( self::check_digit( array_slice( $digits, 0, 8 ), array( 1, 2, 3, 4, 5, 6, 7, 8 ) ) !== $digits[8] ) {
			return false;
		}

		return 9 === count( $digits ) || self::check_digit( array_slice( $digits, 8, 4 ), array( 2, 7, 3, 5 ) ) === $digits[12];
	}

	/**
	 * The weighted sum modulo 11. A remainder of 10 sums again with every weight 2 higher; 10 again gives 0.
	 *
	 * @param int[] $digits  Digits.
	 * @param int[] $weights Weights of the first pass.
	 * @return int
	 */
	private static function check_digit( array $digits, array $weights ) {
		foreach ( array( 0, 2 ) as $shift ) {
			$sum = 0;

			foreach ( $digits as $i => $digit ) {
				$sum += $digit * ( $weights[ $i ] + $shift );
			}

			if ( 10 !== $sum % 11 ) {
				return $sum % 11;
			}
		}

		return 0;
	}

	/**
	 * Block checkout: copy each company field into the order data the documents read.
	 *
	 * @param mixed $key Key.
	 * @param mixed $value Value.
	 * @param mixed $group Group.
	 * @param mixed $wc_object Wc object.
	 */
	public static function save_block_field( $key, $value, $group, $wc_object ) {
		if ( ! isset( self::BLOCK_FIELDS[ $key ] ) || ! $wc_object instanceof \WC_Order ) {
			return;
		}

		$target = self::BLOCK_FIELDS[ $key ];

		if ( 'nashenski/to-company' === $key ) {
			$value = $value ? '1' : '';
		}

		if ( 'company' === $target ) {
			$wc_object->set_billing_company( (string) $value );
		} else {
			$wc_object->update_meta_data( $target, (string) $value );
		}
	}

	/**
	 * Builder checkouts made of single field elements: the company fields, ready for the script to
	 * place after the billing fields when the template does not have them.
	 */
	public static function print_template() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || Pickers::is_block_checkout() || ! WC()->checkout() ) {
			return;
		}

		$fields = WC()->checkout()->get_checkout_fields( 'billing' );
		$keys   = array( 'billing_nashenski_is_company', 'billing_company', 'billing_nashenski_company_id', 'billing_vat_number', 'billing_nashenski_manager', 'billing_nashenski_company_town', 'billing_nashenski_company_address' );

		echo '<template id="nashenski-company-fields" class="nashenski-extra-fields">';

		foreach ( $keys as $key ) {
			if ( isset( $fields[ $key ] ) ) {
				woocommerce_form_field( $key, $fields[ $key ], WC()->checkout()->get_value( $key ) );
			}
		}

		echo '</template>';
	}
}
