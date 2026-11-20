<?php
/**
 * Checkout settings that apply to every courier: countries, transliteration, logos.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Group checkout. The Checkout section shows it first, then the field table, then order notes.
 */
class Shipping_Schema extends Area_Schema {

	const AREA = 'checkout';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Shipping', 'nashenski-commerce' ), 'shipping' );
	}

	/**
	 * Countries, address transliteration and courier logos. Unsaved selects show their first choice.
	 */
	public function build_fields() {
		$checkout = array(
			'countries'       => array(
				'type'    => 'select',
				'title'   => __( 'Customer countries', 'nashenski-commerce' ),
				'desc'    => __( 'With Bulgaria only, every order is for Bulgaria and customers do not see the country field.', 'nashenski-commerce' ),
				'choices' => array(
					'bg'          => __( 'Bulgaria only (country field hidden)', 'nashenski-commerce' ),
					'bg_gr_ro'    => __( 'Bulgaria, Greece and Romania', 'nashenski-commerce' ),
					'woocommerce' => __( 'As set in WooCommerce > Settings > General', 'nashenski-commerce' ),
				),
			),
			'latin_addresses' => array(
				'type'    => 'select',
				'title'   => __( 'Transliterate addresses', 'nashenski-commerce' ),
				'desc'    => __( 'Converts the address when the order is placed, for example "Ruse, ul. Tsar Osvoboditel" to "Русе, ул. Цар Освободител". Waybills use the converted address.', 'nashenski-commerce' ),
				'choices' => array(
					'off'      => __( 'Do not convert', 'nashenski-commerce' ),
					'cyrillic' => __( 'Bulgarian addresses in Cyrillic', 'nashenski-commerce' ),
					'auto'     => __( 'Cyrillic in Bulgaria, Latin abroad', 'nashenski-commerce' ),
				),
			),
			'latin_names'     => array( 'check', __( 'Transliterate names too', 'nashenski-commerce' ), __( 'Also convert first and last names.', 'nashenski-commerce' ) ),
			'courier_logos'   => array(
				'type'    => 'check',
				'title'   => __( 'Courier logos', 'nashenski-commerce' ),
				'desc'    => __( 'Show the courier logo next to each shipping option at checkout and in the cart.', 'nashenski-commerce' ),
				'default' => 'yes',
			),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'checkout' => $checkout ) ), 'shipping' );
	}

	/**
	 * Box title.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array(
			'checkout' => array(
				'title' => __( 'Countries and delivery', 'nashenski-commerce' ),
				'desc'  => __( 'Where you deliver and how addresses reach the courier. Applies to every checkout.', 'nashenski-commerce' ),
			),
		);

		return apply_filters( 'nashenski_settings_sections', $titles, 'shipping' );
	}
}
