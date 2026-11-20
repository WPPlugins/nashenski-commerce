<?php
/**
 * Quick order: where the button shows, which form fields it asks for, the phone country.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Checkout\Quick_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The choice lists come from Front_End\Quick_Order, so a new optional field there gets its
 * own field_<key> switch here without a change.
 */
class Quick_Order_Schema extends Area_Schema {

	const AREA = 'quick_order';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Quick order', 'nashenski-commerce' ), 'quick_order' );
	}

	/**
	 * Button, form and phone settings, then one switch per optional form field.
	 */
	public function build_fields() {
		$form = array(
			'place'         => array(
				'type'    => 'select',
				'title'   => __( 'Where the button shows', 'nashenski-commerce' ),
				'desc'    => __( 'The button opens the form next to the add-to-cart button or the cart totals.', 'nashenski-commerce' ),
				'choices' => Quick_Order::placements(),
			),
			'form_template' => array(
				'type'    => 'select',
				'title'   => __( 'Form template', 'nashenski-commerce' ),
				'desc'    => __( 'A ready-made set of fields. Minimal asks for name, phone and email only. Choose Custom to pick the fields one by one below.', 'nashenski-commerce' ),
				'choices' => Quick_Order::templates(),
			),
			'look'          => array(
				'type'    => 'select',
				'title'   => __( 'How the form appears', 'nashenski-commerce' ),
				'desc'    => __( 'Where the form opens when the shopper presses Quick order.', 'nashenski-commerce' ),
				'choices' => Quick_Order::appearances(),
			),
			'phone_country' => array(
				'type'    => 'select',
				'title'   => __( 'Phone country', 'nashenski-commerce' ),
				'desc'    => __( 'The country the phone numbers are from. It sets the country code the numbers are checked and saved with.', 'nashenski-commerce' ),
				'choices' => self::dial_choices(),
			),
			'phone_format'  => array(
				'type'    => 'select',
				'title'   => __( 'Phone format', 'nashenski-commerce' ),
				'desc'    => __( 'How the shopper types the number. National keeps the leading zero, international adds the country code. Both are saved the same way.', 'nashenski-commerce' ),
				'choices' => Quick_Order::phone_formats(),
			),
			'confirm_email' => array(
				'type'    => 'check',
				'title'   => __( 'Confirmation email', 'nashenski-commerce' ),
				'desc'    => __( 'Send the shopper an email that the quick order was received', 'nashenski-commerce' ),
				'default' => 'no',
			),
		);

		foreach ( Quick_Order::optional_fields() as $key => $label ) {
			$form[ 'field_' . $key ] = array(
				'type'    => 'check',
				'title'   => $label,
				'desc'    => __( 'Show in the form (Custom template)', 'nashenski-commerce' ),
				'default' => 'no',
			);
		}

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'quick_order' => $form ) ), 'quick_order' );
	}

	/**
	 * Country code => "Country (+dial)", sorted by that label. Without WooCommerce the code stands in for the name.
	 *
	 * @return array
	 */
	private static function dial_choices() {
		$names   = function_exists( 'WC' ) && isset( WC()->countries ) ? WC()->countries->get_countries() : array();
		$choices = array();

		foreach ( Quick_Order::dial_codes() as $code => $dial ) {
			$choices[ $code ] = sprintf( '%s (+%s)', $names[ $code ] ?? $code, $dial );
		}

		asort( $choices );

		return $choices;
	}

	/**
	 * Box title (no filter).
	 *
	 * @return array
	 */
	public function section_titles() {
		return array(
			'quick_order' => array(
				'title' => __( 'Quick order', 'nashenski-commerce' ),
				'desc'  => __( 'A short form for shoppers who do not want to check out. The shopper sends name, phone and email, and the order waits for you to confirm it. No stock is reserved until you do. Change the order status to Pending payment to send the payment link.', 'nashenski-commerce' ),
			),
		);
	}
}
