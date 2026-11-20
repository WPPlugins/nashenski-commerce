<?php
/**
 * Speedy courier settings: login, profile, cash on delivery and label options, sender office.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Built like the Econt tab: login fields first, the rest through the fields filter (10
 * profile and options, 20 the sender box). Speedy has no environment choice.
 */
class Speedy_Schema extends Area_Schema {

	const AREA = 'courier_speedy';

	/**
	 * Plugin container (Speedy clients).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Names the tab and hooks its field parts and the login check after a save.
	 */
	public function __construct() {
		$this->name_tab( __( 'Speedy', 'nashenski-commerce' ), 'speedy' );
		$this->services = nashenski()->services();

		add_action( 'nashenski_settings_saved', array( $this, 'refresh_after_save' ) );
		add_filter( 'nashenski_settings_schema', array( $this, 'append_account_fields' ), 10, 2 );
		add_filter( 'nashenski_settings_schema', array( $this, 'append_sender_fields' ), 20, 2 );
	}

	/**
	 * User and password, then the filter.
	 */
	public function build_fields() {
		$login = array(
			'account_user'     => array(
				'title' => __( 'Username', 'nashenski-commerce' ),
				'help'  => __( 'The username of your courier account.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'account_password' => array(
				'type'  => 'password',
				'title' => __( 'Password', 'nashenski-commerce' ),
				'help'  => __( 'The password of your courier account.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'speedy' => $login ) ), 'speedy' );
	}

	/**
	 * Profile, sender name and phone, cash on delivery kinds, label options, send-from choice.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_account_fields( $fields, $area = 'speedy' ) {
		if ( 'speedy' !== $area ) {
			return $fields;
		}
		$profiles = $this->connected() ? $this->services->get( Registry::SPEEDY_ACCOUNT )->account_choices() : array();
		$profile  = array(
			'type'    => 'select',
			'title'   => __( 'Courier profile', 'nashenski-commerce' ),
			'desc'    => __( 'Pick a profile and save. The other options then appear or update.', 'nashenski-commerce' ),
			'choices' => $profiles,
		);
		$cod      = array(
			'cod_postal_transfer' => array( 'check', __( 'Pay out cash on delivery as a postal money transfer.', 'nashenski-commerce' ) ),
			'cod_cash_receipt'    => array( 'check', __( 'Speedy issues a cash receipt for cash on delivery.', 'nashenski-commerce' ) ),
			'admin_fee'           => array( 'check', __( 'Include the administrative fee in prices', 'nashenski-commerce' ), __( 'Speedy adds this fee when your contract has it. Otherwise it has no effect.', 'nashenski-commerce' ) ),
		);
		$settings = array( 'sender_profile' => $profile ) + self::courier_options( 'sender_name', 'sender_phone' ) + $cod + self::courier_options( 'variations_in_contents', 'auto_waybill', 'insure', 'locker_size' );

		$settings['sender_kind'] = array(
			'type'    => 'select',
			'title'   => __( 'Ship from', 'nashenski-commerce' ),
			'desc'    => __( 'Choose where your parcels leave from, then save to see more options.', 'nashenski-commerce' ) . ' ' . __( 'With "Address", parcels leave from the address in your profile.', 'nashenski-commerce' ),
			'choices' => array(
				'office'  => __( 'Office', 'nashenski-commerce' ),
				'address' => __( 'Address', 'nashenski-commerce' ),
			),
		);

		$fields['speedy'] = array_merge( $fields['speedy'] ?? array(), self::build( array( 'speedy' => $settings ) )['speedy'] );

		return $fields;
	}

	/**
	 * The sender box: city, and the offices of the saved city. While the login fails both show
	 * empty; once it works the office list shows only for a saved city with offices.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_sender_fields( $fields, $area = 'speedy' ) {
		if ( 'speedy' !== $area ) {
			return $fields;
		}
		$works   = $this->connected();
		$city    = \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_town' );
		$offices = $works && $city ? ( $this->services->get( Registry::SPEEDY_OFFICE_LIST )->office_choices( $city )['shops'] ?? array() ) : array();
		$sender  = array(
			'sender_town' => array(
				'type'    => 'select',
				'title'   => __( 'City', 'nashenski-commerce' ),
				'choices' => $works ? $this->services->get( Registry::SPEEDY_TOWN_LIST )->town_choices() : array(),
			),
		);

		if ( ! $works || $offices ) {
			$sender['sender_office'] = array(
				'type'    => 'select',
				'title'   => __( 'Office', 'nashenski-commerce' ),
				'desc'    => __( 'Pick a city and save to see its offices.', 'nashenski-commerce' ),
				'choices' => $offices,
			);
		}

		// The whole group is set here, replacing anything an earlier callback put in it.
		$fields['speedy_send_from'] = self::build( array( 'speedy_send_from' => $sender ) )['speedy_send_from'];

		return $fields;
	}

	/**
	 * Whether the login works and Speedy returned at least one profile.
	 *
	 * @return bool
	 */
	public function connected() {
		$profile = $this->services->get( Registry::SPEEDY_ACCOUNT );

		return $profile->has_valid_account( true ) && ! empty( $profile->account_choices() );
	}

	/**
	 * Box titles.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array(
			'speedy'           => array(
				'title' => __( 'Speedy account', 'nashenski-commerce' ),
				'desc'  => __( 'The user and password of your Speedy API account. The other options unlock once Speedy accepts the login.', 'nashenski-commerce' ),
			),
			'speedy_send_from' => self::sender_box(),
		);

		return apply_filters( 'nashenski_settings_sections', $titles, 'speedy' );
	}

	/**
	 * After its area was saved: stores whether the login works and, when it does, fills an
	 * empty sender name and phone from the client of the profile (null when Speedy has none).
	 *
	 * @param string $area Saved settings area.
	 */
	public function refresh_after_save( $area = '' ) {
		if ( static::AREA !== $area ) {
			return;
		}

		self::store_login(
			'speedy',
			$this->services->get( Registry::SPEEDY_ACCOUNT ),
			function () {
				$profile = $this->services->get( Registry::SPEEDY_ACCOUNT );
				$clients = $profile->sender_profiles();
				$id      = $profile->account_data( 1 )['clientId'] ?? null;
				$client  = null === $id ? null : ( $clients[ $id ] ?? null );

				return array(
					'sender_name'  => $client['contactName'] ?? null,
					'sender_phone' => $client['phones'][0]['number'] ?? null,
				);
			},
			true
		);
	}

	/**
	 * Why the login does not work, as HTML; '' when it works.
	 *
	 * @return string
	 */
	public function test_login() {
		$profile = $this->services->get( Registry::SPEEDY_ACCOUNT );

		if ( ! $profile->has_valid_account( true ) ) {
			return wpautop( __( 'Speedy did not accept the username and password.', 'nashenski-commerce' ) );
		}

		return empty( $profile->account_choices() ) ? wpautop( __( 'This Speedy account has no profiles. Please contact Speedy.', 'nashenski-commerce' ) ) : '';
	}
}
