<?php
/**
 * Econt courier settings: login, profile, label options and where parcels leave from.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * The login fields come from build_fields(); the rest join through the fields filter (priority 10
 * profile and options, 20 the sender box), so a filter in between sees a partial list. Lists
 * from Econt are fetched only while the login works.
 */
class Econt_Schema extends Area_Schema {

	const AREA = 'courier_econt';

	/**
	 * Plugin container (Econt clients).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Names the tab and hooks its field parts and the login check after a save.
	 */
	public function __construct() {
		$this->name_tab( __( 'Econt', 'nashenski-commerce' ), 'econt' );
		$this->services = nashenski()->services();

		add_action( 'nashenski_settings_saved', array( $this, 'refresh_after_save' ) );
		add_filter( 'nashenski_settings_schema', array( $this, 'append_account_fields' ), 10, 2 );
		add_filter( 'nashenski_settings_schema', array( $this, 'append_sender_fields' ), 20, 2 );
	}

	/**
	 * Environment (unsaved: demo), user and password, then the filter.
	 */
	public function build_fields() {
		$register = '<a target="_blank" href="' . esc_url( 'https://login.econt.com/register/' ) . '">Econt Delivery</a>';
		$login    = array(
			'mode'             => array(
				'type'    => 'select',
				'title'   => __( 'Connection mode', 'nashenski-commerce' ),
				/* translators: %s: link to the Econt registration page */
				'desc'    => sprintf( __( 'Pick the test or the real server. For tests, log in as "iasp-dev" with the password "1Asp-dev". For real shipments, use your own login or sign up at %s', 'nashenski-commerce' ), $register ),
				'choices' => array(
					'demo' => __( 'Test mode', 'nashenski-commerce' ),
					'live' => __( 'Live mode', 'nashenski-commerce' ),
				),
			),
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

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'econt' => $login ) ), 'econt' );
	}

	/**
	 * Profile, sender name and phone, label options, the cash on delivery agreement and how
	 * Econt is paid (only once an agreement is saved), and the send-from choice.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_account_fields( $fields, $area = 'econt' ) {
		if ( 'econt' !== $area ) {
			return $fields;
		}
		$works    = $this->connected();
		$profile  = $this->services->get( Registry::ECONT_ACCOUNT );
		$settings = array(
			'sender_profile' => array(
				'type'    => 'select',
				'title'   => __( 'Courier profile', 'nashenski-commerce' ),
				'desc'    => __( 'Pick a profile and save. The other options then appear or update.', 'nashenski-commerce' ),
				'choices' => $works ? $profile->account_choices() : array(),
			),
		) + self::courier_options( 'sender_name', 'sender_phone', 'variations_in_contents', 'auto_waybill', 'insure', 'locker_size' );

		$settings['cod_agreement'] = array(
			'type'    => 'select',
			'title'   => __( 'Agreement for cash on delivery', 'nashenski-commerce' ),
			'desc'    => __( 'The agreement Econt uses for your cash on delivery money.', 'nashenski-commerce' ),
			'choices' => $works ? $this->agreements() : array(),
		);

		// Read from the saved option, so these appear after a save with an agreement.
		$agreement = \Nashenski\Core\Settings::get( 'courier_econt', 'cod_agreement' );

		if ( $agreement && 'no' !== $agreement ) {
			$settings['sender_pay_method'] = array(
				'type'    => 'select',
				'title'   => __( 'How you pay for shipping', 'nashenski-commerce' ),
				'desc'    => __( 'Pay the courier in cash, or on credit if you have a credit agreement with Econt. A cash on delivery agreement alone is not enough.', 'nashenski-commerce' ),
				'choices' => array(
					'credit' => __( 'On a credit agreement with Econt', 'nashenski-commerce' ),
					'cash'   => __( 'In cash', 'nashenski-commerce' ),
				),
			);
			$settings['paper_document']    = array(
				'type'    => 'select',
				'title'   => __( 'Waybill shows', 'nashenski-commerce' ),
				'desc'    => __( 'Choose what the waybill carries: the contents list or the invoice number.', 'nashenski-commerce' ),
				'choices' => array(
					'invoice'      => __( 'Invoice number', 'nashenski-commerce' ),
					'packing_list' => __( 'Contents list', 'nashenski-commerce' ),
				),
			);
		}

		$settings['sender_kind'] = array(
			'type'    => 'select',
			'title'   => __( 'Ship from', 'nashenski-commerce' ),
			'desc'    => __( 'Choose where your parcels leave from, then save to see more options.', 'nashenski-commerce' ),
			'choices' => array(
				'office'  => __( 'Office', 'nashenski-commerce' ),
				'address' => __( 'Address', 'nashenski-commerce' ),
			),
		);

		$fields['econt'] = array_merge( $fields['econt'] ?? array(), self::build( array( 'econt' => $settings ) )['econt'] );

		return $fields;
	}

	/**
	 * The sender box: profile address, city and office (shops, then lockers). While the login
	 * fails each list shows empty; once it works a list shows only when Econt returned entries.
	 *
	 * @param array  $fields Fields so far.
	 * @param string $area   Settings area the fields belong to.
	 * @return array
	 */
	public function append_sender_fields( $fields, $area = 'econt' ) {
		if ( 'econt' !== $area ) {
			return $fields;
		}
		$works   = $this->connected();
		$offices = array();

		if ( $works ) {
			$found   = $this->services->get( Registry::ECONT_OFFICE_LIST )->office_choices( \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office_town' ) );
			$offices = array_merge( $found['shops'] ?? array(), $found['aps'] ?? array() );
		}

		$lists = array(
			'sender_address'     => array(
				'type'    => 'select',
				'title'   => __( 'Sender address', 'nashenski-commerce' ),
				'choices' => $works ? $this->services->get( Registry::ECONT_ACCOUNT )->address_choices() : array(),
			),
			'sender_office_town' => array(
				'type'    => 'select',
				'title'   => __( 'City', 'nashenski-commerce' ),
				'choices' => $works ? $this->services->get( Registry::ECONT_TOWN_LIST )->town_choices() : array(),
			),
			'sender_office'      => array(
				'type'    => 'select',
				'title'   => __( 'Office', 'nashenski-commerce' ),
				'desc'    => __( 'Pick a city and save to see its offices.', 'nashenski-commerce' ),
				'choices' => $offices,
			),
		);

		$shown = array_filter(
			$lists,
			function ( $spec ) use ( $works ) {
				return ! $works || $spec['choices'];
			}
		);

		// The whole group is set here, replacing anything an earlier callback put in it.
		$fields['econt_send_from'] = self::build( array( 'econt_send_from' => $shown ) )['econt_send_from'];

		return $fields;
	}

	/**
	 * Cash on delivery agreements of the profile: "no" first, then each agreement number.
	 *
	 * @return array
	 */
	private function agreements() {
		$choices = array( 'no' => __( 'No agreement used', 'nashenski-commerce' ) );
		$data    = $this->services->get( Registry::ECONT_ACCOUNT )->account_data();

		foreach ( (array) ( $data['cdPayOptions'] ?? array() ) as $option ) {
			if ( isset( $option['num'] ) ) {
				$choices[ $option['num'] ] = (string) $option['num'];
			}
		}

		return $choices;
	}

	/**
	 * Whether the login works and Econt returned at least one profile.
	 *
	 * @return bool
	 */
	public function connected() {
		$profile = $this->services->get( Registry::ECONT_ACCOUNT );

		return $profile->has_valid_account( true ) && ! empty( $profile->account_choices() );
	}

	/**
	 * Box titles.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array(
			'econt'           => array(
				'title' => __( 'Econt account', 'nashenski-commerce' ),
				'desc'  => __( 'Use the user and password of an Econt e-shop integration. The other options unlock once Econt accepts the login.', 'nashenski-commerce' ),
			),
			'econt_send_from' => self::sender_box(),
		);

		return apply_filters( 'nashenski_settings_sections', $titles, 'econt' );
	}

	/**
	 * After its area was saved: stores whether the login works and, when it does, fills an
	 * empty sender name and phone from the Econt profile.
	 *
	 * @param string $area Saved settings area.
	 */
	public function refresh_after_save( $area = '' ) {
		if ( static::AREA !== $area ) {
			return;
		}

		self::store_login(
			'econt',
			$this->services->get( Registry::ECONT_ACCOUNT ),
			function () {
				$client = $this->services->get( Registry::ECONT_ACCOUNT )->account_data( 1 )['client'] ?? array();

				return array(
					'sender_name'  => $client['molName'] ?? '',
					'sender_phone' => $client['phones'][0] ?? '',
				);
			}
		);
	}

	/**
	 * Why the login does not work, as HTML; '' when it works.
	 *
	 * @return string
	 */
	public function test_login() {
		$profile = $this->services->get( Registry::ECONT_ACCOUNT );

		if ( ! $profile->has_valid_account( true ) ) {
			return wpautop( __( 'Username and password are incorrect. Create API keys in your Econt account under "Integration for online shops".', 'nashenski-commerce' ) );
		}

		$said = $profile->download_account()['message'] ?? null;

		return is_scalar( $said ) ? wpautop( 'API: ' . $said ) : ( empty( $profile->account_choices() ) ? wpautop( __( 'This Econt account has no profiles. Please contact Econt.', 'nashenski-commerce' ) ) : '' );
	}
}
