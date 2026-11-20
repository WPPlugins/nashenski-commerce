<?php
/**
 * Econt's place lists and the shop's Econt client profiles.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Econt;

use Nashenski\Courier\Place_List;
use Nashenski\Core\Registry;
use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Everything Econt lists: countries, the towns of a country, and the offices, streets and quarters
 * of a town, each kept in a JSON file of the cache folder as Econt sent it (LISTS); and the client
 * profiles of the login, saved whole in the option nashenski_state_account_econt.
 */
class Places extends Place_List {
	use \Nashenski\Courier\Account;

	/**
	 * Key of the profile list in the account data.
	 */
	private const ACCOUNT_ROWS = 'profiles';

	const PATH_ACCOUNT   = 'Profile/ProfileService.getClientProfiles.json';
	const PATH_COUNTRIES = 'Nomenclatures/NomenclaturesService.getCountries.json';
	const PATH_TOWNS     = 'Nomenclatures/NomenclaturesService.getCities.json';
	const PATH_OFFICES   = 'Nomenclatures/NomenclaturesService.getOffices.json';
	const PATH_STREETS   = 'Nomenclatures/NomenclaturesService.getStreets.json';
	const PATH_QUARTERS  = 'Nomenclatures/NomenclaturesService.getQuarters.json';

	/**
	 * List => API path, reply key that must hold the list ('' for none), request field of the
	 * country code or town id ('' for none). The cache file names stay written out where each
	 * list is read: the contract scan (tests/lib/surface.php) reads them there.
	 */
	private const LISTS = array(
		'countries' => array( self::PATH_COUNTRIES, '', '' ),
		'towns'     => array( self::PATH_TOWNS, 'cities', 'countryCode' ),
		'offices'   => array( self::PATH_OFFICES, 'offices', 'cityID' ),
		'streets'   => array( self::PATH_STREETS, 'streets', 'cityID' ),
		'quarters'  => array( self::PATH_QUARTERS, 'quarters', 'cityID' ),
	);

	/**
	 * Part => registry id. The registry still has an id per 0.21 class; one id for this class
	 * replaces the table (16A lane 3F).
	 */
	private const IDS = array(
		'api'       => Registry::ECONT_API,
		'account'   => Registry::ECONT_ACCOUNT,
		'countries' => Registry::ECONT_COUNTRY_LIST,
		'towns'     => Registry::ECONT_TOWN_LIST,
		'offices'   => Registry::ECONT_OFFICE_LIST,
		'streets'   => Registry::ECONT_STREET_LIST,
		'quarters'  => Registry::ECONT_QUARTER_LIST,
	);

	/**
	 * Settings group and the courier part of the option and transient names.
	 *
	 * @var string
	 */
	private $courier = 'econt';

	/**
	 * The Econt module's one read of the service registry: the service that answers for a part
	 * (this class, or the API client for 'api').
	 *
	 * @param string $part     Key of IDS.
	 * @param mixed  $services Registry to read; the plugin's when null.
	 * @return object|null Null when the registry has no such service.
	 */
	public static function of( $part, $services = null ) {
		$services = $services ?? nashenski()->services();
		$id       = self::IDS[ $part ];

		// The registry of lane 3F has get() and has(); the container before it, and test arrays, are read by key.
		if ( is_object( $services ) && method_exists( $services, 'get' ) ) {
			return $services->has( $id ) ? $services->get( $id ) : null;
		}

		return $services[ $id ] ?? null;
	}

	/**
	 * A list from this page, else from its cache file, else from Econt.
	 *
	 * @param string      $name    Key of LISTS.
	 * @param string      $file    Cache file (JSON).
	 * @param int|string  $id      Country code or town id ('' for the country list).
	 * @param string|null $miss    Transient that pauses new requests after a failed one, '' for none, null for one per file.
	 * @param string      $country Country code for the office request filter.
	 * @return array|null
	 */
	private function load( $name, $file, $id = '', $miss = null, $country = '' ) {
		$fetch = function () use ( $name, $id, $country ) {
			return $this->download( $name, $id, $country );
		};

		return null === $miss ? $this->place_list( $file, $fetch ) : $this->remember( $file, $fetch, $miss );
	}

	/**
	 * Asks Econt for a list.
	 *
	 * @param string     $name    Key of LISTS.
	 * @param int|string $id      Country code or town id.
	 * @param string     $country Country code for the office request filter.
	 * @return array|null The whole reply, null when the login failed, Econt gave an error or the list is empty.
	 */
	private function download( $name, $id, $country ) {
		list( $path, $key, $field ) = self::LISTS[ $name ];

		$args = $field ? array( $field => $id ) : array( 'GetCountriesRequest' => '' );
		if ( 'offices' === $name ) {
			// The request is for Bulgaria; the filter gets the country of the order.
			$args = apply_filters( 'nashenski_places_query', array( 'countryCode' => 'BGR' ) + $args, $id, $country, 'office', 'econt' );
		}

		$reply = $this->ask( self::IDS['api'], $path, $args, $key );
		if ( 'towns' === $name && null !== $reply ) {
			// Waybills send a cached town back to Econt whole, so only the long office list is cut.
			foreach ( $reply['cities'] as $at => $town ) {
				unset( $reply['cities'][ $at ]['servingOffices'] );
			}
		}

		return $reply;
	}

	/**
	 * The country list (normally with the key countries), or null when Econt gave none.
	 *
	 * @return array|null
	 */
	public function all_countries() {
		$file = self::of( 'api', $this->services )::cache_folder() . 'country-list.json';

		return $this->load( 'countries', $file, '', '' );
	}

	/**
	 * The town list of a country (key cities), or null when it could not be loaded.
	 *
	 * @param string $country_code Two capital letters; it goes into a file name, so nothing else is taken.
	 * @return array|null
	 */
	public function towns( $country_code = 'BG' ) {
		if ( ! is_string( $country_code ) || ! preg_match( '/^[A-Z]{2}\z/', $country_code ) ) {
			return null;
		}

		$file = self::of( 'api', $this->services )::cache_folder() . 'towns-' . $country_code . '.json';

		return $this->load( 'towns', $file, $country_code, 'nashenski_econt_cities_failed_' . $country_code );
	}

	/**
	 * Forgets this page's copy of a country's towns.
	 *
	 * @param string $country_code Country code.
	 */
	public function drop_towns( $country_code = 'BG' ) {
		$this->forget( 'towns-' . $country_code . '.json' );
	}

	/**
	 * Towns with a name and a region for the "send from" select, sorted by label:
	 * 'cityID-<id>' => id and '<region> - <town>' (only the town when both are the same).
	 *
	 * @param string $country_code Country code.
	 * @return array
	 */
	public function town_choices( $country_code = 'BG' ) {
		$choices = array();
		foreach ( $this->towns( $country_code )['cities'] ?? array() as $city ) {
			if ( empty( $city['name'] ) || empty( $city['regionName'] ) ) {
				continue;
			}
			$id             = 'cityID-' . ( $city['id'] ?? '' );
			$choices[ $id ] = array(
				'id'    => $id,
				'label' => $city['regionName'] === $city['name'] ? $city['name'] : $city['regionName'] . ' - ' . $city['name'],
			);
		}
		$this->drop_towns( $country_code );

		return self::by_label( $choices );
	}

	/**
	 * Towns whose region name, Bulgarian or Latin, is $region or one of a list (any case). An empty
	 * region gives the towns without one, which is how countries without regions still get towns.
	 *
	 * @param string|string[]|null $region       Region name, or several.
	 * @param string               $country_code Country code.
	 * @return array A list.
	 */
	public function towns_in_region( $region, $country_code = 'BG' ) {
		$data = $this->towns( $country_code );
		if ( empty( $data ) ) {
			return array();
		}
		$wanted = array_map( 'mb_strtolower', (array) ( $region ?? '' ) );

		return array_values(
			array_filter(
				$data['cities'] ?? array(),
				function ( $city ) use ( $wanted ) {
					return in_array( mb_strtolower( $city['regionName'] ?? '' ), $wanted, true ) || in_array( mb_strtolower( $city['regionNameEn'] ?? '' ), $wanted, true );
				}
			)
		);
	}

	/**
	 * The typed town matched against the towns of a region, see Place_List::match_town().
	 * Bulgaria compares the Bulgarian names, other countries the Latin ones. For Greece the
	 * region may list several names separated by commas. Abroad a name several places share
	 * needs the buyer's post code to pick one; without it the town stays unknown.
	 *
	 * @param string      $city         Typed town.
	 * @param string|null $state        Region name (not the code).
	 * @param string      $country_code Country code.
	 * @param string      $postcode     The buyer's post code (abroad only).
	 * @return array
	 */
	public function towns_filtered( $city, $state, $country_code = 'BG', $postcode = '' ) {
		if ( 'BG' === $country_code ) {
			return self::match_town( $city, $this->towns_in_region( $state, $country_code ), 'name', true );
		}

		// The region as regions() names it, and WooCommerce's name of that state in the site language.
		$regions = 'GR' === $country_code ? explode( ',', (string) $state ) : array( (string) $state );
		$code    = array_search( (string) $state, $this->regions( $country_code ), true );
		$local   = false === $code ? '' : (string) $this->province_name( $code, $country_code );
		if ( '' !== $local ) {
			$regions[] = $local;
		}

		$found = self::match_unique_town( $city, $this->towns_in_region( $regions, $country_code ), 'nameEn', $postcode );

		// A region can miss (an unknown state, a name Econt writes otherwise): the name in the whole country.
		if ( false === $found['city_key'] ) {
			$found = self::match_unique_town( $city, $this->towns( $country_code )['cities'] ?? array(), 'nameEn', $postcode );
		}

		return $found;
	}

	/**
	 * Region names as Econt writes them, by WooCommerce state code (filter
	 * nashenski_places_regions, keyed by country).
	 *
	 * @param string $country_code Country code.
	 * @return array
	 */
	public function regions( $country_code = 'BG' ) {
		$table = array( 'BG' => array_filter( \Nashenski\Core\Lists::provinces() ) );
		// Abroad Econt writes regions in Latin letters without accents: WooCommerce's English names
		// (a Bulgarian site has them in Cyrillic) read without accents (RO "București" is "Bucuresti").
		if ( 'BG' !== $country_code && is_string( $country_code ) && class_exists( '\WC_Countries' ) ) {
			$switched = switch_to_locale( 'en_US' );
			try {
				$table[ $country_code ] = array_map( 'remove_accents', (array) ( new \WC_Countries() )->get_states( $country_code ) );
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}
		$regions = apply_filters( 'nashenski_places_regions', $table, 'econt' );

		return $regions[ $country_code ] ?? array();
	}

	/**
	 * WooCommerce's name of a state.
	 *
	 * @param string $state_code   State code, such as BG-18.
	 * @param string $country_code Country code.
	 * @return string|null
	 */
	public function province_name( $state_code, $country_code = 'BG' ) {
		return ( new \WC_Countries() )->get_states( $country_code )[ $state_code ] ?? null;
	}

	/**
	 * The offices and automats of a town (key offices), or null when there are none. The records
	 * stay as Econt sent them: the pickers read the Latin names for other languages.
	 *
	 * @param int|string $city_id      Econt town id.
	 * @param string     $country_code Country code, passed to the request filter only.
	 * @return array|null
	 */
	public function offices( $city_id, $country_code = 'BG' ) {
		$file = self::of( 'api', $this->services )::cache_folder() . 'office-list-' . $city_id . '.json';

		return $this->load( 'offices', $file, $city_id, null, $country_code );
	}

	/**
	 * Offices of a town for the selects, split into 'shops' and 'aps' (automats).
	 *
	 * @param string $city         'cityID-<id>' or the id.
	 * @param string $country_code Country code.
	 * @return array
	 */
	public function office_choices( $city, $country_code = 'BG' ) {
		$city_id = str_replace( 'cityID-', '', (string) $city );
		$choices = self::offices_as_choices(
			$this->offices( $city_id, $country_code )['offices'] ?? array(),
			'code',
			'fullAddress',
			function ( $office ) {
				return ! empty( $office['isAPS'] );
			}
		);
		$this->forget( 'office-list-' . $city_id . '.json' );

		return $choices;
	}

	/**
	 * The streets of a town (key streets), or null when there are none.
	 *
	 * @param int|string $city_id Econt town id.
	 * @return array|null
	 */
	public function streets_in_town( $city_id ) {
		$file = self::of( 'api', $this->services )::cache_folder() . 'street-list-' . $city_id . '.json';

		return $this->load( 'streets', $file, $city_id );
	}

	/**
	 * The quarters of a town (residential complexes and districts, key quarters), or null when
	 * there are none.
	 *
	 * @param int|string $city_id Econt town id.
	 * @return array|null
	 */
	public function quarters_in_town( $city_id ) {
		$file = self::of( 'api', $this->services )::cache_folder() . 'quarter-list-' . $city_id . '.json';

		return $this->load( 'quarters', $file, $city_id );
	}

	/**
	 * Streets for the picker: 'street-<id>' => name as Econt writes it.
	 *
	 * @param array    $streets The streets list.
	 * @param int|null $city_id Town whose list is dropped from this page's memory, or null.
	 * @return array
	 */
	public function shape_streets( $streets, $city_id = null ) {
		return $this->named( 'street-', $streets, null === $city_id ? null : 'street-list-' . $city_id . '.json' );
	}

	/**
	 * Quarters for the picker: 'qtr-<id>' => name as Econt writes it. The checkout shows them with
	 * the streets; the key prefix tells them apart.
	 *
	 * @param array    $quarters The quarters list.
	 * @param int|null $city_id  Town whose list is dropped from this page's memory, or null.
	 * @return array
	 */
	public function shape_quarters( $quarters, $city_id = null ) {
		return $this->named( 'qtr-', $quarters, null === $city_id ? null : 'quarter-list-' . $city_id . '.json' );
	}

	/**
	 * Picker choices '<prefix><id>' => name of a town's streets or quarters.
	 *
	 * @param string      $prefix Key prefix.
	 * @param array       $rows   Records with id and name.
	 * @param string|null $forget Cache file name of the list to drop from this page's memory, or null.
	 * @return array
	 */
	private function named( $prefix, $rows, $forget ) {
		if ( null !== $forget ) {
			$this->forget( $forget );
		}

		return self::choices(
			$rows,
			$prefix,
			function ( $row ) {
				return $row['name'];
			}
		);
	}

	/**
	 * Asks Econt with the saved environment and login (also when the client object is older
	 * than a login saved a moment ago) and saves the answer when the login works.
	 *
	 * @return array Econt's answer.
	 */
	public function download_account() {
		$this->read_account();
		$econt = self::of( 'api', $this->services );
		$econt->reload_settings();

		$reply = $econt->send_request( self::PATH_ACCOUNT, array( 'GetClientProfilesRequest' => '' ) );
		if ( $econt::check_login( $reply ) ) {
			$this->keep_account( $reply );
		}

		return $reply;
	}

	/**
	 * Whether Econt accepts the saved login (asks Econt).
	 *
	 * @return bool
	 */
	public function verify_login() {
		return (bool) self::of( 'api', $this->services )::check_login( $this->download_account() );
	}

	/**
	 * Sender addresses of the chosen profile for the select: key => id and the address in one line
	 * (town, quarter, street, number, other, joined by single spaces).
	 *
	 * @return array
	 */
	public function address_choices() {
		$choices = array();
		foreach ( $this->account_data()['addresses'] ?? array() as $key => $place ) {
			$parts           = array( $place['city']['name'] ?? '', $place['quarter'] ?? '', $place['street'] ?? '', $place['num'] ?? '', $place['other'] ?? '' );
			$choices[ $key ] = array(
				'id'    => $key,
				'label' => implode( ' ', $parts ),
			);
		}

		return $choices;
	}

	/**
	 * Profiles of the saved data for the select: key => id and the client name. Empty when the
	 * login gave no profile.
	 *
	 * @return array
	 */
	public function account_choices() {
		$this->read_account();
		$choices = array();
		foreach ( Settings::single( 'state_account_econt' )['profiles'] ?? array() as $key => $profile ) {
			$choices[ $key ] = array(
				'id'    => $key,
				'label' => $profile['client']['name'] ?? '',
			);
		}

		return $choices;
	}

	/**
	 * Who pays Econt for the shipment: the saved sender payment type when a cash on delivery
	 * agreement is chosen, else cash.
	 *
	 * @return string
	 */
	public static function sender_pay_method() {
		$agreement = Settings::get( 'courier_econt', 'cod_agreement' );
		$type      = Settings::get( 'courier_econt', 'sender_pay_method' );

		return $agreement && 'no' !== $agreement && $type ? $type : 'cash';
	}
}
