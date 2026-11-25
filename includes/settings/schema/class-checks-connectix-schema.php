<?php
/**
 * Connectix customer check: token, warning level, tracking upload.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * No connected() here, so the screen never greys these fields out.
 */
class Checks_Connectix_Schema extends Area_Schema {

	const AREA = 'checks';

	/**
	 * Plugin container (Connectix client).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Connectix', 'nashenski-commerce' ), 'connectix' );
		$this->services = nashenski()->services();
	}

	/**
	 * Environment (first choice Live), token, warning level, tracking upload.
	 */
	public function build_fields() {
		$connectix = array(
			'connectix_mode'           => array(
				'type'    => 'select',
				'title'   => __( 'Connection mode', 'nashenski-commerce' ),
				'desc'    => __( 'Pick the test or the real server.', 'nashenski-commerce' ),
				'choices' => array(
					'live'    => __( 'Live mode', 'nashenski-commerce' ),
					'sandbox' => __( 'Test mode', 'nashenski-commerce' ),
				),
			),
			'connectix_token'          => array(
				'title' => __( 'Connectix token', 'nashenski-commerce' ),
				'rules' => 'required',
				'desc'  => __( 'The token you got from connectix.bg.', 'nashenski-commerce' ),
			),
			'connectix_warn_level'     => array(
				'type'    => 'select',
				'title'   => __( 'Alert threshold', 'nashenski-commerce' ),
				'desc'    => __( 'From this level on, you get a warning or cash on delivery is turned off.', 'nashenski-commerce' ),
				'choices' => array(
					'low'        => __( 'Unlikely', 'nashenski-commerce' ),
					'medium'     => __( 'Possible', 'nashenski-commerce' ),
					'high'       => __( 'Likely', 'nashenski-commerce' ),
					'ultra_high' => __( 'Very likely', 'nashenski-commerce' ),
				),
				'default' => 'high',
			),
			'connectix_share_waybills' => array( 'check', __( 'Share tracking numbers', 'nashenski-commerce' ), __( 'Sends your Speedy and Econt tracking numbers to Connectix.bg, which helps the service.', 'nashenski-commerce' ) ),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'connectix' => $connectix ) ), 'checks' );
	}

	/**
	 * Box title.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array( 'connectix' => array( 'title' => __( 'Connectix', 'nashenski-commerce' ) ) );

		return apply_filters( 'nashenski_settings_sections', $titles, 'checks' );
	}

	/**
	 * Asks Connectix whether the token works.
	 *
	 * @return string Notice HTML, '' when the token works.
	 */
	public function test_login() {
		return wpautop( $this->services->get( Registry::CONNECTIX_API )->check_login() ? '' : __( 'Connectix did not accept this token.', 'nashenski-commerce' ) );
	}
}
