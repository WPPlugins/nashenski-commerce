<?php
/**
 * Shared parts of the Econt and Speedy place lists.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier;

use Nashenski\Core\Registry;
use Nashenski\Core\Cache_Files;
use Nashenski\Core\Transliterator;

defined( 'ABSPATH' ) || exit;

/**
 * Base of the country, city, office, street and quarter lists of Econt and Speedy. A list comes
 * from this page's memory, else from its JSON file in the courier's cache folder, else from the
 * courier. A lookup of one place that gave nothing is not repeated for 5 minutes, so a courier
 * that is down does not slow every checkout page.
 */
abstract class Place_List {

	/**
	 * The plugin's container; the courier clients come from it.
	 *
	 * @var \Nashenski\Core\Registry
	 */
	protected $services;

	/**
	 * Lists loaded in this page, by name.
	 *
	 * @var array
	 */
	private $loaded = array();

	/**
	 * Keeps the container.
	 *
	 * @param \Nashenski\Core\Registry $container Services.
	 */
	public function __construct( $container ) {
		$this->services = $container;
	}

	/**
	 * The list kept in $file: from this page, else from the file, else from $fetch.
	 *
	 * @param string   $file  Cache file (JSON); its name is the list's name in this page.
	 * @param callable $fetch Asks the courier: the data to keep, or null when there is none.
	 * @param string   $miss  Transient that stops new requests for 5 minutes after a failed one, or ''.
	 * @return array|null
	 */
	protected function remember( $file, $fetch, $miss = '' ) {
		$name = basename( $file );
		if ( empty( $this->loaded[ $name ] ) ) {
			$this->loaded[ $name ] = self::read_or_fetch( $file, $fetch, $miss );
		}

		return $this->loaded[ $name ];
	}

	/**
	 * The decoded cache file; when it is missing or empty, what $fetch gives, written to the file.
	 *
	 * @param string   $file  Cache file.
	 * @param callable $fetch Asks the courier.
	 * @param string   $miss  Failure transient, or ''.
	 * @return array|null
	 */
	private static function read_or_fetch( $file, $fetch, $miss ) {
		$json = Cache_Files::fetch_file( $file );
		if ( is_string( $json ) && '' !== $json ) {
			return json_decode( $json, true );
		}
		if ( $miss && get_transient( $miss ) ) {
			return null;
		}

		$data = $fetch();
		if ( null === $data ) {
			if ( $miss ) {
				set_transient( $miss, 1, 5 * MINUTE_IN_SECONDS );
			}
			return null;
		}
		wp_mkdir_p( dirname( $file ) );
		Cache_Files::write( $file, wp_json_encode( $data ) );

		return $data;
	}

	/**
	 * Drops a list from this page's memory (the file stays).
	 *
	 * @param string $name Cache file name of the list.
	 */
	protected function forget( $name ) {
		unset( $this->loaded[ $name ] );
	}

	/**
	 * The list of one place, kept in $file, with a miss marker per file.
	 *
	 * @param string   $file  Cache file.
	 * @param callable $fetch Asks the courier.
	 * @return array|null
	 */
	protected function place_list( $file, $fetch ) {
		return $this->remember( $file, $fetch, 'nashenski_miss_' . md5( $file ) );
	}

	/**
	 * Asks a courier client.
	 *
	 * @param string $client   Container id of the courier client.
	 * @param string $endpoint API path.
	 * @param array  $args     Request body.
	 * @param string $list_key Reply key that must hold a non-empty list, or '' for none.
	 * @return array|null The reply, or null when the login failed, the courier gave an error or the list is empty.
	 */
	protected function ask( $client, $endpoint, $args, $list_key = '' ) {
		$courier = $this->services->get( $client );
		$reply   = $courier->send_request( $endpoint, $args );

		if ( ! $courier::check_login( $reply ) || ( '' !== $list_key && empty( $reply[ $list_key ] ) ) ) {
			return null;
		}

		return $reply;
	}

	/**
	 * A Speedy name search in one town, cached in $file. Speedy matches Latin names, so the text
	 * goes in Latin letters.
	 *
	 * @param string $file     Cache file of this town and text.
	 * @param string $endpoint API path.
	 * @param string $list_key Reply key of the list.
	 * @param mixed  $city_id  Speedy site id.
	 * @param string $query    Typed text, already cut to 64 letters.
	 * @return array|null The list only.
	 */
	protected function speedy_search( $file, $endpoint, $list_key, $city_id, $query ) {
		$args = array(
			'siteId' => $city_id,
			'name'   => Transliterator::to_latin( $query ),
		);

		return $this->place_list(
			$file,
			function () use ( $endpoint, $args, $list_key ) {
				$reply = $this->ask( Registry::SPEEDY_API, $endpoint, $args, $list_key );
				return null === $reply ? null : $reply[ $list_key ];
			}
		);
	}

	/**
	 * Select choices of a Speedy search: '<prefix><id>' => '<type> <Name In Title Case>'.
	 *
	 * @param string $prefix Key prefix.
	 * @param array  $rows   Rows from speedy_search().
	 * @return array
	 */
	protected static function speedy_choices( $prefix, $rows ) {
		return self::choices(
			$rows,
			$prefix,
			function ( $row ) {
				return $row['type'] . ' ' . \Nashenski\Core\Text::title( (string) $row['name'] );
			}
		);
	}

	/**
	 * Select choices '<prefix><id>' => label, in list order.
	 *
	 * @param array    $rows   Records with an id.
	 * @param string   $prefix Key prefix.
	 * @param callable $label  Label of a record.
	 * @return array
	 */
	protected static function choices( $rows, $prefix, $label ) {
		$choices = array();
		foreach ( (array) $rows as $row ) {
			$choices[ $prefix . $row['id'] ] = $label( $row );
		}

		return $choices;
	}

	/**
	 * Offices for the selects, in the courier's order: lockers under 'aps', the rest under 'shops'.
	 * Label: '<name> (<full address>)'.
	 *
	 * @param array    $offices   Office records.
	 * @param string   $id_key    Key of the office id.
	 * @param string   $address   Key of the full address under 'address'.
	 * @param callable $is_locker Whether an office is a locker.
	 * @return array
	 */
	protected static function offices_as_choices( $offices, $id_key, $address, $is_locker ) {
		$choices = array(
			'shops' => array(),
			'aps'   => array(),
		);
		foreach ( (array) $offices as $office ) {
			$id = 'officeID-' . $office[ $id_key ];

			$choices[ $is_locker( $office ) ? 'aps' : 'shops' ][ $id ] = array(
				'id'    => $id,
				'label' => $office['name'] . ' (' . $office['address'][ $address ] . ')',
			);
		}

		return $choices;
	}

	/**
	 * Choices sorted by label, byte order, keys kept.
	 *
	 * @param array $choices id => array( id, label ).
	 * @return array
	 */
	protected static function by_label( $choices ) {
		uasort(
			$choices,
			function ( $a, $b ) {
				return strcmp( $a['label'], $b['label'] );
			}
		);

		return $choices;
	}

	/**
	 * Rows of a CSV kept in the cache folder. $fetch gives the text when the file is missing or
	 * empty; with no usable text, no request is made again for 5 minutes ($miss).
	 *
	 * @param string   $file  CSV file.
	 * @param callable $fetch Asks the courier: CSV text, '' on any error.
	 * @param string   $miss  Transient name.
	 * @return array|null Rows as header => value, null when there is no CSV.
	 */
	protected static function csv_rows( $file, $fetch, $miss ) {
		$usable = function () use ( $file ) {
			return is_file( $file ) && filesize( $file ) > 0;
		};

		if ( ! $usable() ) {
			if ( get_transient( $miss ) ) {
				return null;
			}
			$csv = $fetch();
			if ( '' !== trim( (string) $csv ) ) {
				wp_mkdir_p( dirname( $file ) );
				Cache_Files::write( $file, $csv );
			}
			clearstatcache();
			if ( ! $usable() ) {
				wp_delete_file( $file );
				set_transient( $miss, 1, 5 * MINUTE_IN_SECONDS );
				return null;
			}
		}

		return \Nashenski\Core\Lists::csv_rows( $file );
	}

	/**
	 * The typed town matched against the candidate cities. Callers test
	 * in_array( city, cities_only_names ), read cities[ city_key ] and show
	 * cities_only_names_dropdowns as suggestions.
	 *
	 * @param string $typed      Town as typed.
	 * @param array  $candidates City records (a list).
	 * @param string $field      Key of the name to compare.
	 * @param bool   $cyrillic   Whether Latin typing is turned into Cyrillic (Bulgaria).
	 * @return array
	 */
	protected static function match_town( $typed, $candidates, $field, $cyrillic ) {
		$match = array(
			'city'                        => self::town_key( $typed, $cyrillic ),
			'cities'                      => $candidates,
			'cities_only_names'           => array(),
			'cities_search_names'         => array(),
			'cities_only_names_dropdowns' => array(),
		);
		foreach ( $candidates as $row ) {
			$shown         = $row[ $field ] ?? null;
			$row[ $field ] = self::town_key( $shown, $cyrillic );

			$match['cities_only_names'][]           = $row[ $field ];
			$match['cities_search_names'][]         = $row;
			$match['cities_only_names_dropdowns'][] = $shown;
		}
		$match['city_key'] = array_search( $match['city'], $match['cities_only_names'], true );

		return $match;
	}

	/**
	 * Like match_town(), but abroad, where one name can be several places: a name the candidates share is
	 * taken only when the buyer's post code leaves one of them, never the first of several.
	 *
	 * @param string $typed      Town as typed.
	 * @param array  $candidates City records (a list) with the courier's postCode.
	 * @param string $field      Key of the name to compare.
	 * @param string $postcode   The buyer's post code, or ''.
	 * @return array
	 */
	protected static function match_unique_town( $typed, $candidates, $field, $postcode ) {
		$match = self::match_town( $typed, $candidates, $field, false );
		$keys  = array_keys( $match['cities_only_names'], $match['city'], true );
		$code  = preg_replace( '/\s+/u', '', (string) $postcode );

		if ( count( $keys ) > 1 ) {
			$keys = array_filter(
				$keys,
				function ( $key ) use ( $match, $code ) {
					return '' !== $code && preg_replace( '/\s+/u', '', (string) ( $match['cities_search_names'][ $key ]['postCode'] ?? '' ) ) === $code;
				}
			);
		}
		$match['city_key'] = 1 === count( $keys ) ? reset( $keys ) : false;

		return $match;
	}

	/**
	 * A town name as the pickers compare it: no prefix such as "гр.", Cyrillic for Bulgaria,
	 * lower case, single spaces, no dots, commas or dashes at the ends.
	 *
	 * @param string|null $name     Town name.
	 * @param bool        $cyrillic Whether to turn Latin letters into Cyrillic.
	 * @return string
	 */
	protected static function town_key( $name, $cyrillic ) {
		$name = \Nashenski\Core\Text::bare_town( $name );
		if ( $cyrillic ) {
			$name = Transliterator::latin_to_cyrillic( $name );
		}

		return trim( preg_replace( '/[\s\p{Zs}]+/u', ' ', mb_strtolower( $name ) ), " \t\n\r\0\x0B.,-" );
	}
}
