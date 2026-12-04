<?php
/**
 * Checkout fields section: the order notes switch, the minimum order amount and the company lookup.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Checkout\Field_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * The field table itself is Field_Editor::settings(); this tab adds the order notes choice and the minimum order.
 */
class Checkout_Schema extends Area_Schema {

	const AREA = 'checkout';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Checkout fields', 'nashenski-commerce' ), 'fields' );
	}

	/**
	 * One select in the classic checkout group, one amount in the minimum order group.
	 */
	public function build_fields() {
		$notes = array(
			'type'    => 'select',
			'title'   => __( 'Order notes', 'nashenski-commerce' ),
			'desc'    => __( 'Classic checkout only. In the block checkout, turn order notes on or off in the Checkout block settings.', 'nashenski-commerce' ),
			'choices' => array(
				'default' => __( 'Default (as WooCommerce shows it)', 'nashenski-commerce' ),
				'hidden'  => __( 'Hidden', 'nashenski-commerce' ),
			),
		);

		// Read by Minimum_Order; empty or 0 is off.
		$minimum = array(
			'type'  => 'number',
			'title' => __( 'Minimum order amount', 'nashenski-commerce' ),
			'desc'  => __( 'Orders whose products cost less, with VAT and after coupons, cannot be placed. Delivery does not count. Leave empty or 0 for no minimum.', 'nashenski-commerce' ),
			'wc'    => array(
				'custom_attributes' => array(
					'min'  => '0',
					'step' => 'any',
				),
			),
		);

		// Read by Company_Lookup: on only with a key; the key is a secret (Catalog::is_secret()).
		$lookup = array(
			'company_lookup'  => array(
				'type'    => 'check',
				'title'   => __( 'Fill in company details from the register', 'nashenski-commerce' ),
				'desc'    => __( 'When a customer types the EIK at checkout, the company name, MOL, address and VAT number are filled in from CompanyBook. The customer can change them.', 'nashenski-commerce' ),
				'default' => 'no',
			),
			'companybook_key' => array(
				'type'  => 'password',
				'title' => __( 'CompanyBook API key', 'nashenski-commerce' ),
				'desc'  => __( 'Get a free key at companybook.bg (100 lookups a day).', 'nashenski-commerce' ),
			),
		);

		$this->fields = apply_filters(
			'nashenski_settings_schema',
			self::build(
				array(
					Field_Editor::GROUP_CLASSIC => array( 'classic_order_comments' => $notes ),
					'minimum_order'             => array( 'minimum_order' => $minimum ),
					'company_lookup'            => $lookup,
				)
			),
			'checkout'
		);
	}

	/**
	 * Box titles (no filter).
	 *
	 * @return array
	 */
	public function section_titles() {
		return array(
			Field_Editor::GROUP_CLASSIC => array(
				'title' => __( 'Order notes', 'nashenski-commerce' ),
				'desc'  => __( 'The box where customers can leave a note with the order.', 'nashenski-commerce' ),
			),
			'minimum_order'             => array(
				'title' => __( 'Minimum order', 'nashenski-commerce' ),
				'desc'  => __( 'Customers see how much more they need to add, in the cart, at checkout and in the quick order form.', 'nashenski-commerce' ),
			),
			'company_lookup'            => array(
				'title' => __( 'Company lookup', 'nashenski-commerce' ),
				'desc'  => __( 'Off by default. Only the EIK the customer types is sent, and only to CompanyBook.', 'nashenski-commerce' ),
			),
		);
	}
}
