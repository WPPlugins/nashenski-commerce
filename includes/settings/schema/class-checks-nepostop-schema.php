<?php
/**
 * NepoStop customer check: API key, warning percentage, payment methods to hide, label upload.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Core\Registry;
use Nashenski\Checks\Phone_Checks;

defined( 'ABSPATH' ) || exit;

/**
 * The key is a plain text input; the screen still masks it, because its option name ends in "key".
 */
class Checks_Nepostop_Schema extends Area_Schema {

	const AREA = 'checks';

	/**
	 * Plugin container (NepoStop client).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'NepoStop', 'nashenski-commerce' ), 'nepostop' );
		$this->services = nashenski()->services();
	}

	/**
	 * Key, warning level in percent, gateways to hide, label upload. Needs WooCommerce loaded (the gateways).
	 */
	public function build_fields() {
		$nepostop = array(
			'nepostop_key'            => array(
				'title' => __( 'NepoStop API key', 'nashenski-commerce' ),
				'rules' => 'required',
				'desc'  => __( 'The API key you got from nepostop.com.', 'nashenski-commerce' ),
			),
			'nepostop_warn_level'     => array(
				'type'    => 'number',
				'title'   => __( 'Alert threshold', 'nashenski-commerce' ),
				'help'    => __( 'Percent of unclaimed parcels', 'nashenski-commerce' ),
				'rules'   => 'required',
				'desc'    => __( 'From this percent on, you get a warning or cash on delivery is turned off.', 'nashenski-commerce' ),
				'default' => '20',
			),
			'nepostop_block_gateways' => array(
				'type'    => 'methods',
				'title'   => __( 'Hide these payment methods', 'nashenski-commerce' ),
				'help'    => __( 'The checked payment methods are not offered to a customer that this service flags at the level of warning above.', 'nashenski-commerce' ),
				'choices' => Phone_Checks::payment_method_choices(),
				'wc'      => Phone_Checks::methods_row_extras(),
			),
			'nepostop_share_waybills' => array( 'check', __( 'Share waybill numbers with nepostop.com', 'nashenski-commerce' ), __( 'Sends your Speedy and Econt tracking numbers to nepostop.com, where you can follow them. This helps the service.', 'nashenski-commerce' ) ),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'nepostop' => $nepostop ) ), 'checks' );
	}

	/**
	 * Box title.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array( 'nepostop' => array( 'title' => __( 'NepoStop', 'nashenski-commerce' ) ) );

		return apply_filters( 'nashenski_settings_sections', $titles, 'checks' );
	}

	/**
	 * Asks NepoStop whether the key works.
	 *
	 * @return string Notice HTML, '' when the key works.
	 */
	public function test_login() {
		return wpautop( $this->services->get( Registry::NEPOSTOP_API )->check_login() ? '' : __( 'NepoStop did not accept this API key.', 'nashenski-commerce' ) );
	}
}
