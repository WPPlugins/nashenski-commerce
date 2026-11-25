<?php
/**
 * Company invoice fields of the classic checkout and the order screen.
 *
 * @package Nashenski
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * The "invoice for a company" box and the company's fields at checkout (the checkout script shows
 * them by the class nashenski-company__details), their order screen fields, and two Bulgarian locale
 * touches. Field keys billing_nashenski_*, order and customer meta _billing_nashenski_* (16A, Q4).
 */
class Company_Billing {
	/**
	 * Checkout company fields after the box: key => element id, column class.
	 */
	const COMPANY_FIELDS = array(
		'billing_nashenski_manager'         => array( 'nashenski-billing-company-mol', 'form-row-first' ),
		'billing_nashenski_company_id'      => array( 'nashenski-billing-company-eik', 'form-row-last' ),
		'billing_nashenski_company_town'    => array( 'nashenski-billing-company-settlement', 'form-row-first' ),
		'billing_nashenski_company_address' => array( 'nashenski-billing-company-address', 'form-row-last' ),
	);

	/**
	 * Place of the company fields in the billing form, right after the box (119) and the VAT number (120).
	 */
	const PRIORITY = 121;

	/**
	 * Fields whose "required" error does not count while the box is unticked.
	 */
	const ONLY_FOR_COMPANIES = array( 'billing_company', 'billing_nashenski_company_id', 'billing_nashenski_manager', 'billing_nashenski_company_town', 'billing_nashenski_company_address', 'billing_vat_number' );

	/**
	 * Hooks into the checkout fields, their check, the order screen and the Bulgarian locale.
	 */
	public function __construct() {
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'vat_field' ), 20 );
		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'extend_admin_billing' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'check_company_fields' ), 5, 2 );
		add_filter( 'woocommerce_states', array( __CLASS__, 'sort_bg_regions' ) );
		add_filter( 'woocommerce_get_country_locale', array( __CLASS__, 'adjust_bg_locale' ) );
		add_filter( 'woocommerce_form_field_checkbox', array( __CLASS__, 'checkbox_without_optional' ), 10, 2 );
	}

	/**
	 * The box and the company fields of the billing section.
	 *
	 * @param array $fields Checkout fields.
	 * @return array
	 */
	public static function vat_field( $fields ) {
		$billing = &$fields['billing'];

		// The WooCommerce EU VAT Number plugin owns its field; it only joins the company group.
		if ( class_exists( 'WC_EU_VAT_Number_Init' ) && isset( $billing['billing_vat_number'] ) ) {
			$billing['billing_vat_number']['class'][]  = 'nashenski-company__details form-row-first';
			$billing['billing_vat_number']['required'] = 'yes' === \Nashenski\Core\Settings::get( 'store', 'vat_number_required' );
		}

		// A company field the shop already has keeps its own settings but joins the group; a new one
		// keeps its class as one string, as it always had.
		$own     = isset( $billing['billing_company'] );
		$company = $own ? $billing['billing_company'] : array(
			'label'        => __( 'Company name', 'nashenski-commerce' ),
			'autocomplete' => 'organization',
		);

		$column = $own ? array( 'class' => array( 'nashenski-company__details form-row-last' ) ) : array( 'class' => 'nashenski-company__details form-row-last' );

		$billing['billing_company'] = array_merge(
			$company,
			array(
				'priority' => self::PRIORITY,
				'required' => true,
			),
			$column
		);

		$billing['billing_nashenski_is_company'] = array(
			'type'     => 'checkbox',
			'label'    => __( 'I want an invoice for a company', 'nashenski-commerce' ),
			'class'    => array( 'form-row-wide' ),
			'id'       => 'nashenski-company-toggle',
			'priority' => 119,
		);

		$labels = array(
			'billing_nashenski_manager'         => __( 'MOL (responsible person)', 'nashenski-commerce' ),
			'billing_nashenski_company_id'      => __( 'EIK', 'nashenski-commerce' ),
			'billing_nashenski_company_town'    => __( 'Registered town', 'nashenski-commerce' ),
			'billing_nashenski_company_address' => __( 'Registered address', 'nashenski-commerce' ),
		);

		foreach ( self::COMPANY_FIELDS as $key => $field ) {
			$billing[ $key ] = array(
				'label'    => $labels[ $key ],
				'required' => true,
				'class'    => array( $field[1], 'nashenski-company__details' ),
				'id'       => $field[0],
				'priority' => self::PRIORITY,
			);
		}

		$billing['billing_nashenski_company_address']['show'] = false;

		return $fields;
	}

	/**
	 * Drops WooCommerce's "(optional)" from the company box: a checkbox is never required.
	 *
	 * @param string $field Field HTML.
	 * @param string $key   Field key.
	 * @return string
	 */
	public static function checkbox_without_optional( $field, $key ) {
		return 'billing_nashenski_is_company' === $key ? preg_replace( '#\s*<span class="optional">.*?</span>#', '', $field ) : $field;
	}

	/**
	 * The company fields of the order screen's billing form, in half-width columns.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public static function extend_admin_billing( $fields ) {
		unset( $fields['company'] );

		$added   = array(
			'nashenski_is_company' => array(
				'label' => __( 'Invoice to a company', 'nashenski-commerce' ),
				'show'  => false,
			),
		);
		$columns = array(
			'company'                   => array( __( 'Company', 'nashenski-commerce' ), '_billing_address_2_field' ),
			'nashenski_manager'         => array( __( 'MOL', 'nashenski-commerce' ), '_billing_address_1_field' ),
			'nashenski_company_id'      => array( __( 'EIK', 'nashenski-commerce' ), '_billing_address_2_field' ),
			'nashenski_company_town'    => array( __( 'Town of the registered office', 'nashenski-commerce' ), '_billing_address_1_field' ),
			'nashenski_company_address' => array( __( 'Address of the registered office', 'nashenski-commerce' ), '_billing_address_2_field' ),
		);

		foreach ( $columns as $key => $column ) {
			$added[ $key ] = array(
				'label'         => $column[0],
				'show'          => true,
				'wrapper_class' => $column[1],
			);
		}

		return array_merge( $fields, $added );
	}

	/**
	 * With the box unticked, the company fields may stay empty: their "required" errors go. With it
	 * ticked, the EIK is checked as in the block checkout.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function check_company_fields( $data, $errors ) {
		if ( ! empty( $data['billing_nashenski_is_company'] ) ) {
			$eik = Company_Fields::validate_eik( $data['billing_nashenski_company_id'] ?? '' );

			if ( is_wp_error( $eik ) ) {
				$errors->add( 'billing_nashenski_company_id_validation', $eik->get_error_message(), array( 'id' => 'billing_nashenski_company_id' ) );
			}

			return;
		}

		foreach ( self::ONLY_FOR_COMPANIES as $key ) {
			$errors->remove( $key . '_required' );
		}
	}

	/**
	 * Bulgaria's regions in alphabetical order.
	 *
	 * @param array $states States by country.
	 * @return array
	 */
	public static function sort_bg_regions( $states ) {
		if ( isset( $states['BG'] ) && is_array( $states['BG'] ) ) {
			asort( $states['BG'] );
		}

		return $states;
	}

	/**
	 * The region is required for Bulgarian addresses.
	 *
	 * @param array $fields Locale fields by country.
	 * @return array
	 */
	public static function adjust_bg_locale( $fields ) {
		// Only a Bulgarian locale that already says whether the region is required is changed.
		return isset( $fields['BG']['state']['required'] ) ? array_replace_recursive( $fields, array( 'BG' => array( 'state' => array( 'required' => true ) ) ) ) : $fields;
	}
}
