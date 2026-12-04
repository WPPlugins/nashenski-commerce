<?php
/**
 * BOX NOW courier settings: client id and secret, sender and hand-over place, checkout price.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Login fields first; the fields filter adds the sender box and the price box at 20. There is
 * no after-save check: the login is tested when the screen is drawn.
 */
class Boxnow_Schema extends Area_Schema {

	const AREA = 'courier_boxnow';

	/**
	 * The key of each price table by its pricing choice (the saved value keeps its 0.21 shape).
	 */
	const PRICE_KEYS = array(
		'from_to_kg'                 => 'prices_by_kg',
		'from_to_order_total'        => 'prices_by_total',
		'from_to_kg_and_order_total' => 'prices_by_kg_and_total',
	);

	/**
	 * Plugin container (BOX NOW clients).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Names the tab and hooks its sender and price boxes.
	 */
	public function __construct() {
		$this->name_tab( __( 'BOX NOW', 'nashenski-commerce' ), 'boxnow' );
		$this->services = nashenski()->services();

		add_filter( 'nashenski_settings_schema', array( $this, 'append_sender_fields' ), 20, 2 );
	}

	/**
	 * Environment (unsaved: demo), client id and secret, then the filter.
	 */
	public function build_fields() {
		$login = array(
			'mode'           => array(
				'type'    => 'select',
				'title'   => __( 'Connection mode', 'nashenski-commerce' ),
				'desc'    => __( 'Pick the test or the real server.', 'nashenski-commerce' ),
				'choices' => array(
					'demo' => __( 'Test mode', 'nashenski-commerce' ),
					'live' => __( 'Live mode', 'nashenski-commerce' ),
				),
			),
			'account_id'     => array(
				'title' => __( 'BOX NOW client ID', 'nashenski-commerce' ),
				'help'  => __( 'The client ID that BOX NOW gave you.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'account_secret' => array(
				'type'  => 'password',
				'title' => __( 'BOX NOW client secret', 'nashenski-commerce' ),
				'help'  => __( 'The client secret that BOX NOW gave you.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'boxnow' => $login ) ), 'boxnow' );
	}

	/**
	 * The sender box (locker origins only while the login works) and the price box, whose
	 * price table follows the saved price type: weight bands when none is saved, no table for
	 * an unknown type.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_sender_fields( $fields, $area = 'boxnow' ) {
		if ( 'boxnow' !== $area ) {
			return $fields;
		}
		$sender = self::courier_options( 'sender_name', 'sender_phone' ) + array(
			'sender_email'  => array( 'title' => __( 'E-mail', 'nashenski-commerce' ) ),
			'sender_locker' => array(
				'type'    => 'select',
				'title'   => __( 'Dispatch point', 'nashenski-commerce' ),
				'choices' => $this->connected() ? $this->services->get( Registry::BOXNOW_ORIGIN_LIST )->origin_choices() : array(),
			),
			'returns'       => array( 'check', __( 'Accept returns', 'nashenski-commerce' ) ),
		) + self::courier_options( 'auto_waybill' );

		$price_type = \Nashenski\Core\Settings::get( 'courier_boxnow', 'pricing' );
		$price_type = $price_type ? $price_type : 'from_to_kg';
		$tables     = self::price_tables();
		$price      = array(
			'pricing' => array(
				'type'    => 'select',
				'title'   => __( 'Pricing', 'nashenski-commerce' ),
				'desc'    => __( 'Save after you change this to see the matching price fields.', 'nashenski-commerce' ),
				'choices' => array_map(
					function ( $table ) {
						return $table['title'];
					},
					$tables
				),
			),
		);

		if ( isset( $tables[ $price_type ] ) ) {
			$price[ self::PRICE_KEYS[ $price_type ] ] = $tables[ $price_type ];
		}

		$price += array(
			'hide_over_total' => array(
				'type'  => 'number',
				'title' => __( 'Hide this delivery above a cart total', 'nashenski-commerce' ),
				'desc'  => __( 'When set, the method is hidden for carts above this total.', 'nashenski-commerce' ),
			),
			'free_over'       => array(
				'type'  => 'number',
				'title' => __( 'Free delivery for orders over', 'nashenski-commerce' ),
				'help'  => __( 'Free shipping at or above total cart price.', 'nashenski-commerce' ),
			),
			'default_box'     => array(
				'type'    => 'select',
				'title'   => __( 'Compartment size', 'nashenski-commerce' ),
				'desc'    => __( 'Box used by default', 'nashenski-commerce' ),
				'choices' => array(
					'auto'   => __( 'Fit the products into boxes for me', 'nashenski-commerce' ),
					'small'  => __( 'Size 1 (small)', 'nashenski-commerce' ),
					'medium' => __( 'Size 2 (medium)', 'nashenski-commerce' ),
					'large'  => __( 'Size 3 (large)', 'nashenski-commerce' ),
				),
			),
		);

		return array_merge(
			$fields,
			self::build(
				array(
					'boxnow_send_from' => $sender,
					'boxnow_price'     => $price,
				)
			)
		);
	}

	/**
	 * The three price tables by price type; each type's title is also its choice label.
	 *
	 * @return array
	 */
	private static function price_tables() {
		$currency = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : ( class_exists( '\FluentCart\Api\CurrencySettings' ) ? (string) \FluentCart\Api\CurrencySettings::get( 'currency_sign' ) : '' );
		$texts    = array(
			'separator_text' => ' ' . _x( 'up to', 'between the two numbers of a range', 'nashenski-commerce' ) . ' ',
			'price_text'     => __( 'Price', 'nashenski-commerce' ),
			'add_row_text'   => __( '+ Add a row', 'nashenski-commerce' ),
			'currency'       => $currency,
		);
		$weight   = array(
			'type' => __( 'kg', 'nashenski-commerce' ),
			'max'  => 20,
			'step' => 0.001,
		);
		$two      = array(
			'type'       => __( 'kg', 'nashenski-commerce' ),
			'type2'      => $currency,
			'and_text'   => __( 'and also', 'nashenski-commerce' ),
			'max_type1'  => 20,
			'step_type1' => 0.001,
			'step_type2' => 0.001,
		);

		return array(
			'from_to_kg'                 => array(
				'type'   => 'multi',
				'title'  => __( 'By weight (kg)', 'nashenski-commerce' ),
				'rules'  => 'required',
				'config' => $weight + $texts,
			),
			'from_to_order_total'        => array(
				'type'   => 'multi',
				'title'  => __( 'By order total', 'nashenski-commerce' ),
				'rules'  => 'required',
				'config' => array( 'type' => $currency ) + $texts,
			),
			'from_to_kg_and_order_total' => array(
				'type'   => 'multi_two',
				'title'  => __( 'By weight and order total', 'nashenski-commerce' ),
				'rules'  => 'required',
				'config' => $two + $texts,
			),
		);
	}

	/**
	 * Whether BOX NOW gave an access token.
	 *
	 * @return bool
	 */
	public function connected() {
		return (bool) $this->services->get( Registry::BOXNOW_API )->access_token();
	}

	/**
	 * Box titles.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array(
			'boxnow'           => array(
				'title' => __( 'BOX NOW account', 'nashenski-commerce' ),
				'desc'  => __( 'Client ID and secret from your BOX NOW e-shop account. The other options unlock once BOX NOW accepts them.', 'nashenski-commerce' ),
			),
			'boxnow_send_from' => array(
				'title' => __( 'Where you hand over parcels', 'nashenski-commerce' ),
				'desc'  => self::sender_box()['desc'],
			),
			'boxnow_price'     => array(
				'title' => __( 'What customers pay', 'nashenski-commerce' ),
				'desc'  => __( 'How Nashenski Commerce calculates the BOX NOW price at checkout.', 'nashenski-commerce' ),
			),
		);

		return apply_filters( 'nashenski_settings_sections', $titles, 'boxnow' );
	}

	/**
	 * Asks BOX NOW for a fresh token, then empties the client cache so that forced token is
	 * not kept.
	 *
	 * @return string Notice HTML, '' when the login works.
	 */
	public function test_login() {
		$client = $this->services->get( Registry::BOXNOW_API );

		$client->read_access_token( true );
		$error = $client->access_token() ? '' : __( 'BOX NOW did not accept the client ID or secret.', 'nashenski-commerce' );
		$client::empty_cache();

		return wpautop( $error );
	}
}
