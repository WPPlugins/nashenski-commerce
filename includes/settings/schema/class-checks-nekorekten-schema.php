<?php
/**
 * Customer check by nekorekten.com: API key, number of reports for a warning, gateways to hide.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Checks\Nekorekten_Api;
use Nashenski\Checks\Phone_Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Unlike the other checks, the key is a password input and the box title has no filter.
 */
class Checks_Nekorekten_Schema extends Area_Schema {

	const AREA = 'checks';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'nekorekten.com', 'nashenski-commerce' ), 'nekorekten' );
	}

	/**
	 * Key, reports for a warning (default 1), gateways to hide.
	 */
	public function build_fields() {
		$nekorekten = array(
			'nekorekten_key'            => array(
				'type'  => 'password',
				'title' => __( 'Nekorekten API key', 'nashenski-commerce' ),
				'rules' => 'required',
				/* translators: %s: link to nekorekten.com */
				'desc'  => sprintf( __( 'Create a key in your %s profile under "API keys" and allow your server\'s IP address.', 'nashenski-commerce' ), '<a href="https://nekorekten.com/" target="_blank" rel="noopener noreferrer">nekorekten.com</a>' ),
			),
			'nekorekten_warn_level'     => array(
				'type'    => 'number',
				'title'   => __( 'Reports for a warning', 'nashenski-commerce' ),
				'help'    => __( 'Number of reports', 'nashenski-commerce' ),
				'rules'   => 'required',
				'desc'    => __( 'From how many reports about a phone number the order shows a warning and cash on delivery is turned off at checkout.', 'nashenski-commerce' ),
				'default' => '1',
			),
			'nekorekten_block_gateways' => array(
				'type'    => 'methods',
				'title'   => __( 'Hide these payment methods', 'nashenski-commerce' ),
				'help'    => __( 'The checked payment methods are not offered to a customer that this service flags at the level of warning above.', 'nashenski-commerce' ),
				'choices' => Phone_Checks::payment_method_choices(),
				'wc'      => Phone_Checks::methods_row_extras(),
			),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'nekorekten' => $nekorekten ) ), 'checks' );
	}

	/**
	 * Box title (no filter).
	 *
	 * @return array
	 */
	public function section_titles() {
		return array( 'nekorekten' => array( 'title' => __( 'nekorekten.com', 'nashenski-commerce' ) ) );
	}

	/**
	 * Says what is wrong with the key: missing, or refused by nekorekten.com.
	 *
	 * @return string Notice HTML, '' when the key works.
	 */
	public function test_login() {
		$client = new Nekorekten_Api();

		if ( '' === $client->api_key() ) {
			return wpautop( __( 'Enter your nekorekten.com API key.', 'nashenski-commerce' ) );
		}

		return $client->check_login() ? '' : wpautop( __( 'nekorekten.com did not accept the API key. Check the key and the allowed IP addresses in your nekorekten.com profile.', 'nashenski-commerce' ) );
	}
}
