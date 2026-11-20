<?php
/**
 * EU VAT number in wp-admin.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Settings\Field\Choice_Def;
use Nashenski\Settings\Field\Toggle_Def;
use Nashenski\Checkout\Vat_Number as Checkout_Vat;

defined( 'ABSPATH' ) || exit;

/**
 * Two Documents settings (VIES, the digital goods tax class), the VAT number field of the order
 * screen and, under the billing address, the check's answer or, without a number, the IP country.
 */
class Vat_Number_Box {
	/**
	 * Hooks into the settings and the order screen; the digital goods class starts as "standard".
	 */
	public function __construct() {
		add_filter( 'nashenski_settings_schema', array( __CLASS__, 'register_vat_settings' ), 10, 2 );
		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'extend_admin_billing' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'print_vat_line' ) );

		// Saved once: the settings screen and the tax location read it from then on.
		if ( '' === (string) \Nashenski\Core\Settings::get( 'documents', 'digital_tax_classes' ) ) {
			\Nashenski\Core\Settings::set( 'documents', 'digital_tax_classes', 'standard' );
		}
	}

	/**
	 * Adds the two settings to the Documents tab's invoice group.
	 *
	 * @param array  $fields Settings by group.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public static function register_vat_settings( $fields, $area = 'documents' ) {
		if ( 'documents' !== $area ) {
			return $fields;
		}
		$vies = array(
			( new Toggle_Def(
				name: 'vies_check',
				title: __( 'Check VAT numbers in VIES', 'nashenski-commerce' ),
				validation_rules: null,
				desc: __( 'Asks the EU VIES service whether the number exists. VAT comes off only for a company in another EU country whose number VIES confirms; unticked, VAT is always charged.', 'nashenski-commerce' )
			) )->set_area( 'documents' ),
		);

		$digital = ( new Choice_Def(
			options: \Nashenski\Core\Lists::tax_classes(),
			name: 'digital_tax_classes',
			title: __( 'Tax class taxed where the buyer lives', 'nashenski-commerce' ),
			validation_rules: null,
			desc: __( 'Products of this tax class are taxed at the buyer\'s billing address, as EU rules require for digital goods since 1 January 2015.', 'nashenski-commerce' )
		) )->set_area( 'documents' );

		return array_merge( $fields, array( 'invoice' => array_merge( $fields['invoice'], $vies, array( $digital ) ) ) );
	}

	/**
	 * The VAT number field of the order screen's billing form (not printed in the address).
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public static function extend_admin_billing( $fields ) {
		$order = self::screen_order();

		return array_merge(
			$fields,
			array(
				'vat_number' => array(
					'label' => __( 'VAT number', 'nashenski-commerce' ),
					'show'  => false,
					'id'    => '_billing_vat_number',
					'value' => $order ? \Nashenski\Core\Vat::order_vat_number( $order ) : '',
				),
			)
		);
	}

	/**
	 * Under the billing address, for an EU billing country: the VAT number with the check's answer as
	 * a pill or, without a number, one line on where the buyer's IP points.
	 *
	 * @param \WC_Order $order Order (or subscription).
	 */
	public static function print_vat_line( $order ) {
		if ( ! $order instanceof \WC_Order || ! in_array( $order->get_billing_country(), Checkout_Vat::eu_country_codes(), true ) ) {
			return;
		}

		$number = \Nashenski\Core\Vat::order_vat_number( $order );

		if ( ! $number ) {
			$text = self::ip_text( $order );

			if ( '' !== $text ) {
				echo '<p class="nashenski-note">' . esc_html( $text ) . '</p>';
			}

			return;
		}

		// Orders made before 0.21.10 keep the answer under the older meta names.
		$own     = $order->meta_exists( '_nashenski_vat_number_is_valid' );
		$checked = wc_string_to_bool( $order->get_meta( $own ? '_nashenski_vat_number_is_validated' : '_vat_number_is_validated' ) );
		$valid   = wc_string_to_bool( $order->get_meta( $own ? '_nashenski_vat_number_is_valid' : '_vat_number_is_valid' ) );
		$pill    = array( '', __( 'Not checked', 'nashenski-commerce' ), __( 'The number could not be checked', 'nashenski-commerce' ) );

		if ( $checked ) {
			$pill = $valid ? array( ' nashenski-pill--done', __( 'Valid', 'nashenski-commerce' ), '' ) : array( ' nashenski-pill--bad', __( 'Not valid', 'nashenski-commerce' ), '' );
		}

		printf(
			'<p class="nashenski-vat-line"><strong>%1$s:</strong> %2$s <span class="nashenski-pill%3$s" title="%5$s">%4$s</span></p>',
			esc_html__( 'VAT number', 'nashenski-commerce' ),
			esc_html( $number ),
			esc_attr( $pill[0] ),
			esc_html( $pill[1] ),
			esc_attr( $pill[2] )
		);
	}

	/**
	 * Where the buyer's IP points compared with the billing country, or '' when it is not known.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function ip_text( $order ) {
		$by_ip = (string) $order->get_meta( '_customer_ip_country' );

		if ( '' === $by_ip ) {
			return '';
		}

		$names = WC()->countries->get_countries();
		$name  = $names[ $by_ip ] ?? $by_ip;

		if ( $by_ip === $order->get_billing_country() ) {
			/* translators: %s: country */
			return sprintf( __( 'IP points to %s, the billing country.', 'nashenski-commerce' ), $name );
		}

		if ( wc_string_to_bool( $order->get_meta( '_customer_self_declared_country' ) ) ) {
			/* translators: %s: country */
			return sprintf( __( 'IP points to %s. The customer confirmed the billing country.', 'nashenski-commerce' ), $name );
		}

		/* translators: %s: country */
		return sprintf( __( 'IP points to %s, not the billing country.', 'nashenski-commerce' ), $name );
	}

	/**
	 * The order of the screen being shown, or null.
	 *
	 * @return \WC_Order|null
	 */
	private static function screen_order() {
		return isset( $GLOBALS['theorder'] ) && is_object( $GLOBALS['theorder'] ) ? $GLOBALS['theorder'] : null;
	}
}
