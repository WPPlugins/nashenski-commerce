<?php
/**
 * Speedy's place lists and the shop's Speedy contract clients.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Speedy;

use Nashenski\Courier\Place_List;
use Nashenski\Core\Registry;
use Nashenski\Core\Cache_Files;
use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Everything Speedy lists (LISTS): the countries and the towns of a country as CSV files, the
 * towns of a region cut from that CSV, the offices of a town, and the name searches for streets
 * and quarters; and the contract clients of the login (option nashenski_state_account_speedy)
 * with their full records (nashenski_state_senders_speedy, by client id).
 */
class Places extends Place_List {
	use \Nashenski\Courier\Account {
		account_data as private chosen_account;
	}

	/**
	 * Key of the client list in the account data.
	 */
	private const ACCOUNT_ROWS = 'clients';

	const PATH_ACCOUNT   = 'client/contract';
	const PATH_SENDER    = 'client/';
	const PATH_TOWNS     = 'location/site/csv/';
	const PATH_OFFICES   = 'location/office/';
	const PATH_STREETS   = 'location/street';
	const PATH_QUARTERS  = 'location/complex/';
	const PATH_COUNTRIES = 'location/country/csv/';

	/**
	 * List => API path, and the reply key of the list or, for a CSV, the transient that pauses
	 * new requests for 5 minutes after a failed one (the towns add the country id to both). The
	 * cache file names stay written out where each list is read: the contract scan
	 * (tests/lib/surface.php) reads them there.
	 */
	private const LISTS = array(
		'countries' => array( self::PATH_COUNTRIES, 'nashenski_speedy_countries_failed' ),
		'towns'     => array( self::PATH_TOWNS, 'nashenski_speedy_cities_failed_' ),
		'offices'   => array( self::PATH_OFFICES, 'offices' ),
		'streets'   => array( self::PATH_STREETS, 'streets' ),
		'quarters'  => array( self::PATH_QUARTERS, 'complexes' ),
	);

	/**
	 * Part => registry id. The registry still has an id per 0.21 class; one id for this class
	 * replaces the table (16A lane 3F).
	 */
	private const IDS = array(
		'api'       => Registry::SPEEDY_API,
		'account'   => Registry::SPEEDY_ACCOUNT,
		'countries' => Registry::SPEEDY_COUNTRY_LIST,
		'towns'     => Registry::SPEEDY_TOWN_LIST,
		'offices'   => Registry::SPEEDY_OFFICE_LIST,
		'streets'   => Registry::SPEEDY_STREET_LIST,
		'quarters'  => Registry::SPEEDY_QUARTER_LIST,
	);

	/**
	 * All rows of the country CSV, loaded once per page.
	 *
	 * @var array|null
	 */
	private $countries;

	/**
	 * Towns loaded in this page, by region name.
	 *
	 * @var array
	 */
	private $by_region = array();

	/**
	 * Settings group and the courier part of the option and transient names.
	 *
	 * @var string
	 */
	private $courier = 'speedy';

	/**
	 * Full client records by client id, as saved.
	 *
	 * @var mixed
	 */
	private $senders = array();

	/**
	 * The Speedy module's one read of the service registry: the service that answers for a part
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
	 * Rows of a CSV list, from its cache file or from Speedy.
	 *
	 * @param string     $name Key of LISTS: countries or towns.
	 * @param string     $file CSV file.
	 * @param int|string $id   Speedy country id for the towns.
	 * @return array|null Null when Speedy did not answer.
	 */
	private function csv( $name, $file, $id = '' ) {
		list( $path, $miss ) = self::LISTS[ $name ];

		$path  .= $id;
		$speedy = self::of( 'api', $this->services );

		return self::csv_rows(
			$file,
			function () use ( $speedy, $path ) {
				return $speedy->send_request( $path, array(), true );
			},
			$miss . $id
		);
	}

	/**
	 * Every town of a country from its CSV (towns-<country id>.csv, kept by the weekly clean-up).
	 *
	 * @param int|string $country_id Speedy country id.
	 * @return array|null Null when Speedy did not answer.
	 */
	private function country_rows( $country_id ) {
		return $this->csv( 'towns', self::of( 'api', $this->services )::cache_folder() . 'towns-' . $country_id . '.csv', $country_id );
	}

	/**
	 * Speedy has no full street or quarter list, only a name search; each town and text (cut to
	 * 64 letters) is cached in its own file (the list only).
	 *
	 * @param string     $name    Key of LISTS: streets or quarters.
	 * @param string     $file    Cache file of this town and text.
	 * @param int|string $city_id Speedy site id.
	 * @param string     $query   Typed text, cut to 64 letters (' ' asks for all).
	 * @return array|null A list of records, null when none.
	 */
	private function search( $name, $file, $city_id, $query ) {
		list( $path, $key ) = self::LISTS[ $name ];

		return $this->speedy_search( $file, $path, $key, $city_id, $query );
	}

	/**
	 * Picker choices '<prefix><id>' => '<type> <Name>' of a search.
	 *
	 * @param string      $prefix Key prefix.
	 * @param array       $rows   From search().
	 * @param string|null $forget Cache file name of the search to drop from this page's memory, or null.
	 * @return array
	 */
	private function named( $prefix, $rows, $forget ) {
		if ( null !== $forget ) {
			$this->forget( $forget );
		}

		return self::speedy_choices( $prefix, $rows );
	}

	/**
	 * CSV rows of a country, keyed by row number.
	 *
	 * @param string $country ISO alpha-2 code, exact case.
	 * @return array
	 */
	public function countries_by_latin_name( $country ) {
		if ( empty( $this->countries ) ) {
			$file            = self::of( 'api', $this->services )::cache_folder() . 'country-list.csv';
			$this->countries = $this->csv( 'countries', $file );
		}

		return array_filter(
			(array) $this->countries,
			function ( $row ) use ( $country ) {
				return ( $row['isoAlpha2'] ?? null ) === $country;
			}
		);
	}

	/**
	 * The Speedy id of a country (BG is 100), as text (callers compare it with '100' and '300').
	 *
	 * @param string $key ISO alpha-2 code.
	 * @return string|null Null when the code is unknown or Speedy did not answer.
	 */
	public function country_id( $key ) {
		$rows = $this->countries_by_latin_name( $key );

		return $rows ? reset( $rows )['id'] : null;
	}

	/**
	 * Towns of a region: CSV rows (id, name, regionEn and the other columns, all text), kept in
	 * towns-<country id>-region-<REGION>.json.
	 *
	 * @param string     $region     Region name as in regions(), such as RUSE.
	 * @param int|string $country_id Speedy country id.
	 * @return array A list; empty when the region has none or Speedy did not answer.
	 */
	public function towns( $region, $country_id = '100' ) {
		if ( empty( $this->by_region[ $region ] ) ) {
			$file = self::of( 'api', $this->services )::cache_folder() . 'towns-' . $country_id . '-region-' . $region . '.json';

			$this->by_region[ $region ] = file_exists( $file ) ? json_decode( (string) Cache_Files::fetch_file( $file ), true ) : $this->cut_region( $region, $country_id, $file );
		}

		return is_array( $this->by_region[ $region ] ) ? $this->by_region[ $region ] : array();
	}

	/**
	 * Cuts a region's towns from the country CSV and keeps them in $file, also when there are none.
	 *
	 * @param string     $region     Region name (upper case).
	 * @param int|string $country_id Speedy country id.
	 * @param string     $file       Region file.
	 * @return array
	 */
	private function cut_region( $region, $country_id, $file ) {
		$rows = $this->country_rows( $country_id );
		if ( null === $rows ) {
			return array();
		}

		// Speedy writes regionEn in mixed case, such as "Sofia (stolitsa)".
		$towns = array_values(
			array_filter(
				$rows,
				function ( $row ) use ( $region ) {
					return mb_strtoupper( $row['regionEn'] ?? '' ) === $region;
				}
			)
		);
		Cache_Files::write( $file, wp_json_encode( $towns ) );

		return $towns;
	}

	/**
	 * Forgets this page's copy of a region.
	 *
	 * @param string $region Region name.
	 */
	public function drop_towns( $region ) {
		unset( $this->by_region[ $region ] );
	}

	/**
	 * Every town of the country's regions for the "send from" select, sorted by label:
	 * 'cityID-<id>' => id and '<REGION> - <town>'.
	 *
	 * @param int|string $country_id Speedy country id.
	 * @return array
	 */
	public function town_choices( $country_id = '100' ) {
		$choices = array();
		foreach ( $this->regions( $country_id ) as $region ) {
			foreach ( $this->towns( $region, $country_id ) as $town ) {
				$id             = 'cityID-' . $town['id'];
				$choices[ $id ] = array(
					'id'    => $id,
					'label' => $region . ' - ' . $town['name'],
				);
			}
			$this->drop_towns( $region );
		}

		return self::by_label( $choices );
	}

	/**
	 * Towns of a region by its WooCommerce state code.
	 *
	 * @param string     $region_code State code, such as BG-18.
	 * @param int|string $country_id  Speedy country id.
	 * @return array A list; empty for an unknown code or a country without regions.
	 */
	public function towns_in_region( $region_code, $country_id = 100 ) {
		$region = $this->regions( $country_id )[ (string) $region_code ] ?? '';

		return '' === $region ? array() : array_values( $this->towns( $region, $country_id ) );
	}

	/**
	 * The typed town matched against the towns of a region, see Place_List::match_town(). Orders
	 * may hold the region by name or not at all: then the town is looked for in every region, and
	 * when no region has it the result is empty.
	 *
	 * @param string     $city       Typed town.
	 * @param string     $state      State code (or a region name, or nothing).
	 * @param int|string $country_id Speedy country id.
	 * @param string     $postcode   The buyer's post code (countries without a region table).
	 * @return array
	 */
	public function towns_filtered( $city, $state, $country_id = 100, $postcode = '' ) {
		$cyrillic = '100' === (string) $country_id;
		$regions  = $this->regions( $country_id );

		// Abroad there is no region table: the town by name in the whole country, a shared name by the post code.
		if ( ! $regions && $country_id ) {
			return self::match_unique_town( $city, array_values( (array) $this->country_rows( $country_id ) ), 'name', $postcode );
		}

		$match = self::match_town( $city, $this->towns_in_region( $state, $country_id ), 'name', $cyrillic );
		if ( empty( $match['cities'] ) && ! isset( $regions[ (string) $state ] ) ) {
			foreach ( array_keys( $regions ) as $code ) {
				$found = self::match_town( $city, $this->towns_in_region( $code, $country_id ), 'name', $cyrillic );
				if ( false !== $found['city_key'] ) {
					return $found;
				}
			}
		}

		return $match;
	}

	/**
	 * Region names as Speedy writes them in upper case, by WooCommerce state code (filter
	 * nashenski_places_regions, keyed by Speedy country id; only Bulgaria by default).
	 *
	 * @param int|string|null $country_id Speedy country id.
	 * @return array
	 */
	public function regions( $country_id = 100 ) {
		$names   = array( 'BLAGOEVGRAD', 'BURGAS', 'VARNA', 'VELIKO TARNOVO', 'VIDIN', 'VRATSA', 'GABROVO', 'DOBRICH', 'KARDZHALI', 'KYUSTENDIL', 'LOVECH', 'MONTANA', 'PAZARDZHIK', 'PERNIK', 'PLEVEN', 'PLOVDIV', 'RAZGRAD', 'RUSE', 'SILISTRA', 'SLIVEN', 'SMOLYAN', 'SOFIA (STOLITSA)', 'SOFIA', 'STARA ZAGORA', 'TARGOVISHTE', 'HASKOVO', 'SHUMEN', 'YAMBOL' );
		$codes   = array_keys( array_filter( \Nashenski\Core\Lists::provinces() ) );
		$regions = apply_filters( 'nashenski_places_regions', array( 100 => array_combine( $codes, $names ) ), 'speedy' );

		return null === $country_id ? array() : ( $regions[ $country_id ] ?? array() );
	}

	/**
	 * The offices and automats of a town (key offices), or null when there are none. The records
	 * stay as Speedy sent them: the pickers read nameEn and the address strings for other languages.
	 *
	 * @param int|string $city_id    Speedy site id (0 for Greece).
	 * @param int|string $country_id Speedy country id.
	 * @return array|null
	 */
	public function offices( $city_id, $country_id = 100 ) {
		list( $path, $key ) = self::LISTS['offices'];

		// Greece is town 0 of country 300: the country keeps its list apart from any other.
		$file = self::of( 'api', $this->services )::cache_folder() . self::office_file( $city_id, $country_id );

		return $this->place_list(
			$file,
			function () use ( $path, $key, $city_id, $country_id ) {
				$args = array(
					'siteId'    => $city_id,
					'countryId' => $country_id,
				);
				return $this->ask( self::IDS['api'], $path, $args, $key );
			}
		);
	}

	/**
	 * Offices of a town for the selects, split into 'shops' and 'aps' (automats, type APT).
	 *
	 * @param string     $city       'cityID-<id>' or the id.
	 * @param int|string $country_id Speedy country id.
	 * @return array
	 */
	public function office_choices( $city, $country_id = 100 ) {
		$city_id = str_replace( 'cityID-', '', (string) $city );
		$choices = self::offices_as_choices(
			$this->offices( $city_id, $country_id )['offices'] ?? array(),
			'id',
			'fullAddressString',
			function ( $office ) {
				return 'APT' === $office['type'];
			}
		);
		$this->forget( self::office_file( $city_id, $country_id ) );

		return $choices;
	}

	/**
	 * The cache file of a town's offices.
	 *
	 * @param int|string $city_id    Speedy site id.
	 * @param int|string $country_id Speedy country id.
	 * @return string
	 */
	private static function office_file( $city_id, $country_id ) {
		return 'office-list-' . $country_id . '-' . $city_id . '.json';
	}

	/**
	 * Streets of a town that match the text (' ' asks for all of them).
	 *
	 * @param int|string $city_id Speedy site id.
	 * @param string     $query   Typed text.
	 * @return array|null A list of street records, null when none.
	 */
	public function streets_in_town( $city_id, $query ) {
		$query = mb_substr( (string) $query, 0, 64 );
		$file  = self::of( 'api', $this->services )::cache_folder() . 'street-list-' . $city_id . '-' . md5( $query ) . '.json';

		return $this->search( 'streets', $file, $city_id, $query );
	}

	/**
	 * Quarters of a town (residential complexes and districts) that match the text (' ' asks for
	 * all of them).
	 *
	 * @param int|string $city_id Speedy site id.
	 * @param string     $query   Typed text.
	 * @return array|null A list of quarter records, null when none.
	 */
	public function quarters_in_town( $city_id, $query ) {
		$query = mb_substr( (string) $query, 0, 64 );
		$file  = self::of( 'api', $this->services )::cache_folder() . 'quarter-list-' . $city_id . '-' . md5( $query ) . '.json';

		return $this->search( 'quarters', $file, $city_id, $query );
	}

	/**
	 * Streets for the picker: 'street-<id>' => '<type> <Name>'.
	 *
	 * @param array           $streets From streets_in_town().
	 * @param int|string|null $city_id Town whose search is dropped from this page's memory, or null.
	 * @param string          $query   The text of that search.
	 * @return array
	 */
	public function shape_streets( $streets, $city_id = null, $query = '' ) {
		return $this->named( 'street-', $streets, null === $city_id ? null : 'street-list-' . $city_id . '-' . md5( $query ) . '.json' );
	}

	/**
	 * Quarters for the picker: 'qtr-<id>' => '<type> <Name>'. The checkout shows them with the
	 * streets; the key prefix tells them apart.
	 *
	 * @param array           $quarters From quarters_in_town().
	 * @param int|string|null $city_id  Town whose search is dropped from this page's memory, or null.
	 * @param string          $query    The text of that search.
	 * @return array
	 */
	public function shape_quarters( $quarters, $city_id = null, $query = '' ) {
		return $this->named( 'qtr-', $quarters, null === $city_id ? null : 'quarter-list-' . $city_id . '-' . md5( $query ) . '.json' );
	}

	/**
	 * The chosen contract client: the one under the setting sender_profile, else the first.
	 *
	 * @param bool $forced Read the saved clients and their records again; ask Speedy when none is saved.
	 * @return array|null
	 */
	public function account_data( $forced = false ) {
		$chosen = $this->chosen_account( $forced );
		if ( $forced ) {
			$this->senders = Settings::single( 'state_senders_speedy' );
		}

		return $chosen;
	}

	/**
	 * A client record from Speedy.
	 *
	 * @param int|string $id Speedy client id; '' asks for the login's own client.
	 * @return array|null Speedy's answer (key client).
	 */
	public function sender_profile( $id ) {
		$this->read_account();

		return self::of( 'api', $this->services )->send_request( self::PATH_SENDER . $id, array() );
	}

	/**
	 * The saved client records by client id.
	 *
	 * @return array
	 */
	public function sender_profiles() {
		$this->read_account();

		return is_array( $this->senders ) ? $this->senders : array();
	}

	/**
	 * Asks Speedy for the contract clients and the record of each, and saves both when at least
	 * one record came back. A login without a contract list gets its own client as the only one.
	 *
	 * @return mixed The contract answer (or the own client list), null when the call failed.
	 */
	public function download_account() {
		$this->read_account();
		$speedy = self::of( 'api', $this->services );
		$speedy->reload_login();

		$data = $speedy->send_request( self::PATH_ACCOUNT, array() );
		if ( ! $speedy::check_login( $data ) ) {
			return $data;
		}

		$ids = array_column( empty( $data['clients'] ) ? array() : $data['clients'], 'clientId' );
		$own = ! $ids;
		if ( $own ) {
			// No contract list: client/ with no id gives the login's own client.
			$ids = array_filter( array( $this->sender_profile( '' )['clientId'] ?? null ) );
		}

		$records = array();
		foreach ( $ids as $id ) {
			$record = $this->sender_profile( $id )['client'] ?? null;
			if ( null !== $record ) {
				$records[ $id ] = $record;
			}
		}
		if ( $own && $records ) {
			$data = array( 'clients' => array_values( $records ) );
		}
		if ( $records ) {
			Settings::set_single( 'state_senders_speedy', $records );
			$this->keep_account( $data );
		}

		return $data;
	}

	/**
	 * Whether Speedy accepts the saved login and lists at least one client (asks Speedy).
	 *
	 * @return bool
	 */
	public function verify_login() {
		$data = $this->download_account();

		return self::of( 'api', $this->services )::check_login( $data ) && ! empty( $data['clients'] );
	}

	/**
	 * Saved contract clients that have a full record, for the select: key => id and
	 * '<name> (ID <client id>)', the name being the object name or else the client name.
	 *
	 * @return array
	 */
	public function account_choices() {
		$records = $this->sender_profiles();
		$choices = array();
		foreach ( Settings::single( 'state_account_speedy' )['clients'] ?? array() as $key => $entry ) {
			$id = $entry['clientId'] ?? null;
			if ( null === $id || ! isset( $records[ $id ] ) ) {
				continue;
			}
			$name            = empty( $records[ $id ]['objectName'] ) ? ( $records[ $id ]['clientName'] ?? '' ) : $records[ $id ]['objectName'];
			$choices[ $key ] = array(
				'id'    => $key,
				'label' => sprintf( '%s (ID %s)', $name, $id ),
			);
		}

		return $choices;
	}
}
