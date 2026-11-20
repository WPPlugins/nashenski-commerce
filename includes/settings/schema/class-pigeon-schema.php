<?php
/**
 * Pigeon Express courier settings: API key and secret, sender city and office, label services.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Login fields first; the fields filter adds the sender box at 10 and the label options and
 * services at 20, which keeps the group order account, sender, services.
 */
class Pigeon_Schema extends Area_Schema {

	const AREA = 'courier_pigeon';

	/**
	 * Plugin container (Pigeon clients).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Names the tab and hooks its field parts and the login check after a save.
	 */
	public function __construct() {
		$this->name_tab( __( 'Pigeon Express', 'nashenski-commerce' ), 'pigeon' );
		$this->services = nashenski()->services();

		add_action( 'nashenski_settings_saved', array( $this, 'refresh_after_save' ) );
		add_filter( 'nashenski_settings_schema', array( $this, 'append_sender_fields' ), 10, 2 );
		add_filter( 'nashenski_settings_schema', array( $this, 'append_service_fields' ), 20, 2 );
	}

	/**
	 * Environment (unsaved: sandbox, as the client), API key and secret, then the filter.
	 */
	public function build_fields() {
		$login = array(
			'mode'           => array(
				'type'    => 'select',
				'title'   => __( 'Connection mode', 'nashenski-commerce' ),
				'desc'    => __( 'Pick the test or the real server.', 'nashenski-commerce' ),
				'choices' => array(
					'live'    => __( 'Live mode', 'nashenski-commerce' ),
					'sandbox' => __( 'Test mode', 'nashenski-commerce' ),
				),
				'default' => 'sandbox',
			),
			'account_key'    => array(
				'title' => __( 'Pigeon API key', 'nashenski-commerce' ),
				'help'  => __( 'The API key that Pigeon gave you.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'account_secret' => array(
				'type'  => 'password',
				'title' => __( 'Pigeon API secret', 'nashenski-commerce' ),
				'help'  => __( 'The API secret that Pigeon gave you.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'pigeon' => $login ) ), 'pigeon' );
	}

	/**
	 * The sender box: city with the street address, and the offices of the saved city. While
	 * the login fails all show (lists empty); once it works each part needs entries.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_sender_fields( $fields, $area = 'pigeon' ) {
		if ( 'pigeon' !== $area ) {
			return $fields;
		}
		$works   = $this->connected();
		$cities  = $works ? $this->services->get( Registry::PIGEON_TOWN_LIST )->town_choices() : array();
		$offices = $works ? $this->services->get( Registry::PIGEON_OFFICE_LIST )->office_choices( \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_town' ) ) : array();
		$sender  = array();

		if ( ! $works || $cities ) {
			$sender['sender_town']    = array(
				'type'    => 'select',
				'title'   => __( 'City', 'nashenski-commerce' ),
				'choices' => $cities,
			);
			$sender['sender_address'] = array(
				'title' => __( 'Address', 'nashenski-commerce' ),
				'help'  => __( 'The street address you send from.', 'nashenski-commerce' ),
			);
		}

		if ( ! $works || $offices ) {
			$sender['sender_office'] = array(
				'type'    => 'select',
				'title'   => __( 'Office', 'nashenski-commerce' ),
				'desc'    => __( 'Pick a city and save to see its offices.', 'nashenski-commerce' ),
				'choices' => $offices,
			);
		}

		// The whole group is set here, replacing anything an earlier callback put in it.
		$fields['pigeon_send_from'] = self::build( array( 'pigeon_send_from' => $sender ) )['pigeon_send_from'];

		return $fields;
	}

	/**
	 * Label options and the send-from choice in the account box, then the extra services box.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_service_fields( $fields, $area = 'pigeon' ) {
		if ( 'pigeon' !== $area ) {
			return $fields;
		}
		$options                = self::courier_options( 'auto_waybill', 'locker_size' );
		$options['sender_kind'] = array(
			'type'    => 'select',
			'title'   => __( 'Ship from', 'nashenski-commerce' ),
			'desc'    => __( 'Choose where your parcels leave from, then save to see more options.', 'nashenski-commerce' ),
			'choices' => array(
				'office'  => __( 'Office', 'nashenski-commerce' ),
				'address' => __( 'Address', 'nashenski-commerce' ),
			),
		);

		$services = array(
			'service_pos_payment'   => array( 'check', __( 'POS terminal on delivery', 'nashenski-commerce' ), __( 'The courier brings a card terminal.', 'nashenski-commerce' ) ),
			'service_insure'        => self::courier_options( 'insure' )['insure'],
			'service_paper_receipt' => array( 'check', __( 'Return receipt on paper', 'nashenski-commerce' ), __( 'The recipient signs a paper receipt that comes back to you.', 'nashenski-commerce' ) ),
			'service_receipt'       => array( 'check', __( 'Electronic return receipt', 'nashenski-commerce' ), __( 'You get the signed receipt as a file.', 'nashenski-commerce' ) ),
			'service_return_papers' => array( 'check', __( 'Documents back to sender', 'nashenski-commerce' ), __( 'The recipient signs the documents and the courier brings the originals back to you.', 'nashenski-commerce' ) ),
			'service_id_check'      => array( 'check', __( 'ID check and e-signature', 'nashenski-commerce' ), __( 'The courier checks the recipient\'s ID and the documents are signed electronically.', 'nashenski-commerce' ) ),
			'service_cod_card_fee'  => array( 'check', __( 'Card fee on cash on delivery', 'nashenski-commerce' ), __( 'Adds a fee when the cash on delivery is paid by card.', 'nashenski-commerce' ) ),
		);

		$more = self::build(
			array(
				'pigeon'          => $options,
				'pigeon_services' => $services,
			)
		);

		$fields['pigeon']          = array_merge( $fields['pigeon'] ?? array(), $more['pigeon'] );
		$fields['pigeon_services'] = $more['pigeon_services'];

		return $fields;
	}

	/**
	 * Whether Pigeon Express accepts the key and secret.
	 *
	 * @return bool
	 */
	public function connected() {
		return (bool) $this->services->get( Registry::PIGEON_API )->has_valid_login( true );
	}

	/**
	 * Box titles.
	 *
	 * @return array
	 */
	public function section_titles() {
		$prices = '<a href="' . esc_url( 'https://pigeonexpress.com/prices-and-taxes/' ) . '" target="_blank">' . esc_html__( 'Pigeon Express website', 'nashenski-commerce' ) . '</a>';
		$titles = array(
			'pigeon'           => array(
				'title' => __( 'Pigeon Express account', 'nashenski-commerce' ),
				'desc'  => __( 'The API key and secret Pigeon Express gave you. The other options unlock once Pigeon Express accepts them.', 'nashenski-commerce' ),
			),
			'pigeon_send_from' => self::sender_box(),
			'pigeon_services'  => array(
				'title' => __( 'Extra services on labels', 'nashenski-commerce' ),
				/* translators: %s: link to the Pigeon Express price page */
				'desc'  => sprintf( __( 'You can see the current prices on the %s or according to your agreed upon terms.', 'nashenski-commerce' ), $prices ),
			),
		);

		return apply_filters( 'nashenski_settings_sections', $titles, 'pigeon' );
	}

	/**
	 * After its area was saved: stores whether the key and secret work.
	 *
	 * @param string $area Saved settings area.
	 */
	public function refresh_after_save( $area = '' ) {
		if ( static::AREA === $area ) {
			\Nashenski\Core\Settings::set_single( 'state_login_pigeon', $this->services->get( Registry::PIGEON_API )->verify_login() );
		}
	}

	/**
	 * Why the login does not work, as HTML; '' when it works.
	 *
	 * @return string
	 */
	public function test_login() {
		return $this->connected() ? '' : wpautop( __( 'Pigeon did not accept the API key and secret.', 'nashenski-commerce' ) );
	}
}
