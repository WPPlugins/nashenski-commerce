<?php
/**
 * Checkout fields section: the order notes switch.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Checkout\Field_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * The field table itself is Field_Editor::settings(); this tab adds only the order notes choice.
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
	 * One select in the classic checkout group.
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

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( Field_Editor::GROUP_CLASSIC => array( 'classic_order_comments' => $notes ) ) ), 'checkout' );
	}

	/**
	 * Box title (no filter).
	 *
	 * @return array
	 */
	public function section_titles() {
		return array(
			Field_Editor::GROUP_CLASSIC => array(
				'title' => __( 'Order notes', 'nashenski-commerce' ),
				'desc'  => __( 'The box where customers can leave a note with the order.', 'nashenski-commerce' ),
			),
		);
	}
}
