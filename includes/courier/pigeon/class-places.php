<?php
/**
 * Pigeon Express place lists: towns, offices, parcel lockers and streets.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Pigeon;

use Nashenski\Core\Registry;
use Nashenski\Core\Cache_Files;
use Nashenski\Core\Transliterator;

defined( 'ABSPATH' ) || exit;

/**
 * Everything Pigeon lists (LISTS). A list is read page by page and kept in the Pigeon cache
 * folder and, for the request, in memory: every town in towns-<country>.json, a town search in
 * city-search-<md5>.json, the offices of a town in office-list-<town id>.json, its lockers in
 * lockers-<town id>.json (Pigeon lists them as offices of type "locker") and its streets that
 * match a text in street-list-<town id>-<md5 of the text>.json.
 */
class Places {

	const PATH_TOWNS   = '/cities';
	const PATH_OFFICES = '/offices';
	const PATH_LOCKERS = self::PATH_OFFICES;
	const PATH_STREETS = '/cities/{cityID}/streets';

	/**
	 * A list never asks for more pages than this.
	 */
	const PAGE_LIMIT = 200;

	/**
	 * List => API path, Pigeon's type of the points ('' when the list has none), start of the
	 * cache file name.
	 */
	private const LISTS = array(
		'towns'   => array( self::PATH_TOWNS, '', 'towns-' ),
		'offices' => array( self::PATH_OFFICES, 'office', 'office-list-' ),
		'lockers' => array( self::PATH_LOCKERS, 'locker', 'lockers-' ),
		'streets' => array( self::PATH_STREETS, '', 'street-list-' ),
	);

	/**
	 * Part => registry id.
	 */
	private const IDS = array(
		'api'     => Registry::PIGEON_API,
		'towns'   => Registry::PIGEON_TOWN_LIST,
		'offices' => Registry::PIGEON_OFFICE_LIST,
		'lockers' => Registry::PIGEON_LOCKER_LIST,
		'streets' => Registry::PIGEON_STREET_LIST,
	);

	/**
	 * Pigeon's district names of Bulgaria in the order of their ISO codes: the first is BG-01.
	 */
	const DISTRICTS_BG = array(
		'Благоевград',
		'Бургас',
		'Варна',
		'Велико Търново',
		'Видин',
		'Враца',
		'Габрово',
		'Добрич',
		'Кърджали',
		'Кюстендил',
		'Ловеч',
		'Монтана',
		'Пазарджик',
		'Перник',
		'Плевен',
		'Пловдив',
		'Разград',
		'Русе',
		'Силистра',
		'Сливен',
		'Смолян',
		'София (столица)',
		'София',
		'Стара Загора',
		'Търговище',
		'Хасково',
		'Шумен',
		'Ямбол',
	);

	/**
	 * Street types as Pigeon writes them => the short form shown before the name.
	 */
	const SHORT_TYPES = array(
		'улица'             => 'ул.',
		'булевард'          => 'бул.',
		'площад'            => 'пл.',
		'жилищен комплекс'  => 'ж.к.',
		'квартал'           => 'кв.',
		'район'             => 'р-н',
		'курортен комплекс' => 'к.к.',
	);

	/**
	 * The registry with the Pigeon client.
	 *
	 * @var \Nashenski\Core\Registry
	 */
	private $services;

	/**
	 * Lists of this request by cache file name; empty lists are not kept.
	 *
	 * @var array
	 */
	private $kept = array();

	/**
	 * Keeps the registry.
	 *
	 * @param \Nashenski\Core\Registry $services Services.
	 */
	public function __construct( $services ) {
		$this->services = $services;
	}

	/**
	 * The Pigeon module's read of the service registry: the service that answers for a part
	 * (this class, or the API client for 'api').
	 *
	 * @param string $part     Key of IDS.
	 * @param mixed  $services Registry to read; the plugin's when null.
	 * @return object|null Null when the registry has no such service.
	 */
	public static function of( $part, $services = null ) {
		$services = $services ?? nashenski()->services();
		$id       = self::IDS[ $part ];

		return $services->has( $id ) ? $services->get( $id ) : null;
	}

	/**
	 * A list from memory, else its cache file, else Pigeon. $fetch returns array( list, complete ); only a
	 * complete list is written to the file. With $note_miss an empty answer is remembered for 5 minutes
	 * (transient nashenski_miss_<md5 of the file path>), so a miss does not ask Pigeon on every request.
	 *
	 * @param string   $name      Cache file name.
	 * @param callable $fetch     Asks Pigeon.
	 * @param bool     $note_miss Remember an empty answer.
	 * @return array|null
	 */
	private function remembered( $name, callable $fetch, $note_miss = false ) {
		if ( ! empty( $this->kept[ $name ] ) ) {
			return $this->kept[ $name ];
		}

		$path = self::of( 'api', $this->services )::cache_folder() . $name;
		$list = json_decode( (string) Cache_Files::fetch_file( $path ), true );
		if ( empty( $list ) || ! is_array( $list ) ) {
			$miss = 'nashenski_miss_' . md5( $path );
			if ( $note_miss && get_transient( $miss ) ) {
				return null;
			}

			list( $list, $complete ) = $fetch();
			if ( $list && $complete ) {
				wp_mkdir_p( dirname( $path ) );
				Cache_Files::write( $path, wp_json_encode( $list ) );
			} elseif ( ! $list && $note_miss ) {
				set_transient( $miss, 1, 5 * MINUTE_IN_SECONDS );
			}
		}
		$this->kept[ $name ] = $list ? $list : null;

		return $this->kept[ $name ];
	}

	/**
	 * The records of every page of a list. A page that is not a good answer ends the list unfinished.
	 *
	 * @param string $name    Key of LISTS.
	 * @param array  $query   Query; "page" is set for each page and keeps its place when present.
	 * @param mixed  $town_id Pigeon town id for the street path.
	 * @return array array( records, whether the last page was reached ).
	 */
	private function all_pages( $name, array $query, $town_id = '' ) {
		$records = array();
		for ( $page = 1; $page <= self::PAGE_LIMIT; $page++ ) {
			$reply = $this->fetch_page( $name, $page, $query, $town_id );
			if ( empty( $reply['success'] ) || ! isset( $reply['data'] ) || ! is_array( $reply['data'] ) ) {
				return array( $records, false );
			}
			$records = array_merge( $records, $reply['data'] );
			if ( $page >= (int) ( $reply['meta']['last_page'] ?? 1 ) ) {
				return array( $records, true );
			}
		}

		return array( $records, false );
	}

	/**
	 * One page of a list, as Pigeon answered.
	 *
	 * @param string $name    Key of LISTS.
	 * @param int    $page    Page.
	 * @param array  $query   Query; "page" is added, or keeps its place when present.
	 * @param mixed  $town_id Pigeon town id for the street path.
	 * @return mixed
	 */
	public function fetch_page( $name, $page = 1, $query = array(), $town_id = '' ) {
		$path = str_replace( '{cityID}', $town_id, self::LISTS[ $name ][0] );

		return self::of( 'api', $this->services )->send_request( $path, array_merge( (array) $query, array( 'page' => $page ) ), 'GET' );
	}

	/**
	 * The towns Pigeon finds for a text (its first 64 characters; first page only), or null.
	 *
	 * @param mixed $query Text.
	 * @return array|null
	 */
	public function locate_town( $query ) {
		$text = mb_substr( (string) $query, 0, 64 );

		// A town has two letters at least: a shorter text asks nothing and leaves no file or marker.
		if ( mb_strlen( trim( $text ) ) < 2 ) {
			return null;
		}

		$ask = function () use ( $text ) {
			$reply = $this->fetch_page( 'towns', 1, array( 'page' => 1 ) + array( 'name' => $text ) );
			$towns = empty( $reply['success'] ) || ! isset( $reply['data'] ) || ! is_array( $reply['data'] ) ? array() : $reply['data'];
			return array( $towns ? $towns : null, true );
		};

		return $this->remembered( 'city-search-' . md5( $text ) . '.json', $ask, true );
	}

	/**
	 * Every town, as array( 'cities' => records ), or null. The request has no country: the code only
	 * names the cache file.
	 *
	 * @param string $country_code Country.
	 * @return array|null
	 */
	public function towns( $country_code = 'BG' ) {
		$ask = function () {
			list( $towns, $complete ) = $this->all_pages( 'towns', array() );
			return array( $towns ? array( 'cities' => $towns ) : null, $complete );
		};

		return $this->remembered( 'towns-' . $country_code . '.json', $ask );
	}

	/**
	 * Drops the town list of a country from memory; the next read uses the file.
	 *
	 * @param string $country_code Country.
	 */
	public function drop_towns( $country_code = 'BG' ) {
		unset( $this->kept[ 'towns-' . $country_code . '.json' ] );
	}

	/**
	 * Choices for the "send from" town: "cityID-<id>" => id and "<region> - <town>" (just the town when it is
	 * named like its region), sorted by label. Towns without a name or a region are left out.
	 *
	 * @param string $country_code Country.
	 * @return array
	 */
	public function town_choices( $country_code = 'BG' ) {
		$towns   = (array) ( $this->towns( $country_code )['cities'] ?? array() );
		$towns   = array_filter( $towns, fn( $town ) => ! empty( $town['name'] ) && ! empty( $town['district'] ) );
		$choices = array();
		foreach ( $towns as $town ) {
			$choices[ 'cityID-' . $town['id'] ] = array(
				'id'    => 'cityID-' . $town['id'],
				'label' => $town['district'] === $town['name'] ? $town['name'] : $town['district'] . ' - ' . $town['name'],
			);
		}
		uasort( $choices, fn( $a, $b ) => strcmp( $a['label'], $b['label'] ) );
		$this->drop_towns( $country_code );

		return $choices;
	}

	/**
	 * Region code => name.
	 *
	 * @param string $country_code Country; only BG has regions.
	 * @return array|null
	 */
	public function regions( $country_code = 'BG' ) {
		if ( 'BG' !== $country_code ) {
			return null;
		}
		$codes = array_map( fn( $n ) => sprintf( 'BG-%02d', $n ), range( 1, count( self::DISTRICTS_BG ) ) );

		return array_combine( $codes, self::DISTRICTS_BG );
	}

	/**
	 * Name of a region, or '' for an unknown code.
	 *
	 * @param string $state_code   Region code.
	 * @param string $country_code Country.
	 * @return string
	 */
	public function province_name( $state_code, $country_code = 'BG' ) {
		return $this->regions( $country_code )[ $state_code ] ?? '';
	}

	/**
	 * Matches a typed town against the Pigeon towns of a region.
	 *
	 * Returns city (the typed town, normalised), cities (the search result), cities_only_names (normalised
	 * names of the towns in the region), cities_search_names (those towns with the normalised name),
	 * cities_only_names_dropdowns (their names as Pigeon wrote them) and city_key: the index in
	 * cities_search_names of the town named like the typed one, or false. Without a known region a name
	 * shared by several towns gives false. With no region given nothing is asked.
	 *
	 * @param string $query Typed town.
	 * @param string $state Region code (BG-22) or name.
	 * @return array
	 */
	public function towns_filtered( $query, $state ) {
		$lists = array_fill_keys( array( 'cities', 'cities_only_names', 'cities_search_names', 'cities_only_names_dropdowns' ), array() );
		$none  = array( 'city' => '' ) + $lists + array( 'city_key' => false );

		return empty( $state ) ? $none : $this->match_town( self::town( $query ), $state, $none );
	}

	/**
	 * The match of towns_filtered() for a normalised town.
	 *
	 * @param string $town   Normalised town.
	 * @param string $state  Region code or name.
	 * @param array  $result Empty result.
	 * @return array
	 */
	private function match_town( $town, $state, array $result ) {
		$result['city']   = $town;
		$result['cities'] = $this->locate_town( $town );
		$region           = $this->region_name( $state );
		$in_region        = fn( $found ) => null === $region || self::plain( $found['district'] ?? '' ) === self::plain( $region );
		foreach ( array_filter( (array) $result['cities'], $in_region ) as $found ) {
			$result['cities_only_names_dropdowns'][] = $found['name'] ?? '';
			$found['name']                           = self::town( $found['name'] ?? '' );
			$result['cities_only_names'][]           = $found['name'];
			$result['cities_search_names'][]         = $found;
		}
		$same = array_keys( $result['cities_only_names'], $town, true );
		if ( $same && ( null !== $region || 1 === count( $same ) ) ) {
			$result['city_key'] = $same[0];
		}

		return $result;
	}

	/**
	 * Region name for a code or a name typed in any case, or null.
	 *
	 * @param string $state Region code or name.
	 * @return string|null
	 */
	private function region_name( $state ) {
		$regions = $this->regions();
		if ( isset( $regions[ $state ] ) ) {
			return $regions[ $state ];
		}
		$named = array_filter( $regions, fn( $name ) => self::plain( $name ) === self::plain( $state ) );

		return $named ? reset( $named ) : null;
	}

	/**
	 * A town as compared: no "гр." or similar prefix, Cyrillic, then plain().
	 *
	 * @param mixed $text Town.
	 * @return string
	 */
	private static function town( $text ) {
		return self::plain( Transliterator::latin_to_cyrillic( \Nashenski\Core\Text::bare_town( (string) $text ) ) );
	}

	/**
	 * Lower case, every run of spaces as one space, no dots, commas, dashes or spaces at the ends.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	private static function plain( $text ) {
		$text = preg_replace( '/[\s\p{Zs}]+/u', ' ', mb_strtolower( (string) $text ) );

		return trim( (string) $text, ".,- \t\n\r" );
	}

	/**
	 * Every office of a town, or null when there is none.
	 *
	 * @param mixed  $city_id      Pigeon town id.
	 * @param string $country_code Country, only handed to the query filter.
	 * @return array|null
	 */
	public function offices( $city_id, $country_code = 'BG' ) {
		return $this->points( 'offices', $city_id, $country_code );
	}

	/**
	 * Every locker of a town, or null when there is none.
	 *
	 * @param mixed  $city_id      Pigeon town id.
	 * @param string $country_code Country, only handed to the query filter.
	 * @return array|null
	 */
	public function lockers( $city_id, $country_code = 'BG' ) {
		return $this->points( 'lockers', $city_id, $country_code );
	}

	/**
	 * Picker choices "officeID-<id>" of a town.
	 *
	 * @param mixed  $city         Town id, with or without "cityID-".
	 * @param string $country_code Country.
	 * @return array
	 */
	public function office_choices( $city, $country_code = 'BG' ) {
		return $this->point_choices( 'offices', $city, $country_code );
	}

	/**
	 * Picker choices "lockerID-<id>" of a town.
	 *
	 * @param mixed  $city         Town id, with or without "cityID-".
	 * @param string $country_code Country.
	 * @return array
	 */
	public function locker_choices( $city, $country_code = 'BG' ) {
		return $this->point_choices( 'lockers', $city, $country_code );
	}

	/**
	 * The offices or lockers of a town, or null. A theme or add-on can change the query of the
	 * request (filter nashenski_places_query, with the type "office" or "locker").
	 *
	 * @param string $name         'offices' or 'lockers'.
	 * @param mixed  $city_id      Pigeon town id.
	 * @param string $country_code Country.
	 * @return array|null
	 */
	private function points( $name, $city_id, $country_code ) {
		list( , $kind, $file ) = self::LISTS[ $name ];

		$ask = function () use ( $name, $kind, $city_id, $country_code ) {
			$query = array(
				'city_id' => $city_id,
				'type'    => $kind,
			);

			return $this->all_pages( $name, (array) apply_filters( 'nashenski_places_query', $query, $city_id, $country_code, $kind, 'pigeon' ) );
		};

		return $this->remembered( $file . $city_id . '.json', $ask );
	}

	/**
	 * Picker choices of a town: "<type>ID-<id>" => id and "Name (address)", in Pigeon's order. The
	 * town's list then leaves memory.
	 *
	 * @param string $name         'offices' or 'lockers'.
	 * @param mixed  $city         Town id, with or without "cityID-".
	 * @param string $country_code Country.
	 * @return array
	 */
	private function point_choices( $name, $city, $country_code ) {
		list( , $kind, $file ) = self::LISTS[ $name ];

		$city_id = str_replace( 'cityID-', '', (string) $city );
		$choices = array();
		foreach ( (array) $this->points( $name, $city_id, $country_code ) as $point ) {
			$key             = $kind . 'ID-' . ( $point['id'] ?? '' );
			$choices[ $key ] = array(
				'id'    => $key,
				'label' => sprintf( '%s (%s)', $point['name'] ?? '', $point['address'] ?? '' ),
			);
		}
		unset( $this->kept[ $file . $city_id . '.json' ] );

		return $choices;
	}

	/**
	 * The streets of a town that match the text (its first 64 characters), or null.
	 *
	 * @param mixed  $city_id Pigeon town id.
	 * @param string $query   Typed text.
	 * @return array|null
	 */
	public function streets_in_town( $city_id, $query ) {
		$query = mb_substr( (string) $query, 0, 64 );

		return $this->remembered(
			'street-list-' . $city_id . '-' . md5( $query ) . '.json',
			fn() => $this->all_pages( 'streets', self::street_query( $city_id, $query ), $city_id ),
			true
		);
	}

	/**
	 * Picker choices "street-<id>" => "<short type> <Name>".
	 *
	 * @param array $streets Streets.
	 * @return array
	 */
	public function shape_streets( $streets ) {
		$choices = array();
		foreach ( (array) $streets as $street ) {
			$choices[ 'street-' . $street['id'] ] = self::shape_kind( $street['type'] ?? '' ) . ' ' . \Nashenski\Core\Text::title( (string) ( $street['name'] ?? '' ) );
		}

		return $choices;
	}

	/**
	 * The short form of a street type; other types stay as Pigeon wrote them.
	 *
	 * @param mixed $type Street type.
	 * @return string
	 */
	public static function shape_kind( $type ) {
		return empty( $type ) ? '' : strtr( $type, self::SHORT_TYPES );
	}

	/**
	 * Query of the street list: the town again, the page in second place, then the text if any.
	 *
	 * @param mixed  $city_id Pigeon town id.
	 * @param string $query   Typed text.
	 * @return array
	 */
	public static function street_query( $city_id, $query ) {
		// No name for an empty text, also for "0".
		return array( 'city_id' => $city_id ) + array( 'page' => 1 ) + ( empty( $query ) ? array() : array( 'name' => $query ) );
	}
}
