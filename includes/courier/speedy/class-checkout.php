<?php
/**
 * Speedy at the checkout: the picker lists of the checkout and of the Speedy waybill box.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Speedy;

use Nashenski\Courier\Picker_Lists;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the picker over AJAX. Speedy searches its streets and quarters by name, so each typed
 * text is a lookup at Speedy; the answer is ordered here, and a quarter takes the place of a
 * street with the same bare name. The offices or automats (APT) of a town come as one list.
 * Guests ask too, so there is no capability check; each handler checks the nonce first
 * (wp_verify_nonce, picker or order screen action).
 */
class Checkout {

	/**
	 * Speedy's id of Greece: it has no towns there, so town 0 asks for every Greek office.
	 */
	private const GREECE = '300';

	/**
	 * Hooks the three lookups.
	 */
	public function __construct() {
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_streets_speedy', array( __CLASS__, 'send_streets' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_search_speedy', array( __CLASS__, 'send_address_matches' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_offices_speedy', array( __CLASS__, 'send_offices' ) );
		}
	}

	/**
	 * AJAX: the streets and quarters matching the typed text (ids are the keys), or the towns
	 * of the region.
	 */
	public static function send_address_matches() {
		// The checkout pickers send their own nonce, the order screen sends the label one.
		$nonce    = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		$verified = false;
		foreach ( array( 'nashenski_pickers', 'nashenski_waybill' ) as $action ) {
			if ( wp_verify_nonce( $nonce, $action ) ) {
				$verified = true;
				break;
			}
		}
		if ( ! $verified ) {
			wp_send_json_error( Picker_Lists::expired(), 403 );
		}

		// Each text is a request to Speedy and a cache file: two letters at least, as the picker asks.
		if ( mb_strlen( trim( (string) Picker_Lists::field( 'query' ) ) ) < 2 ) {
			wp_send_json_success( array( 'streets' => array() ) );
		}

		$country = Places::of( 'countries' )->country_id( Picker_Lists::field( 'country' ) );
		$query   = Picker_Lists::typed_street( Picker_Lists::field( 'query' ), '100' === (string) $country );
		$found   = self::find_town( $country );

		if ( ! Picker_Lists::known( $found ) ) {
			wp_send_json_success( array( 'cities' => \Nashenski\Core\Lists::select_rows( $found['cities_only_names'], 1, array( 'type' => 'city' ) ) ) );
		}

		wp_send_json_success( self::choices( $found['cities'][ $found['city_key'] ]['id'], $query, 0 ) );
	}

	/**
	 * AJAX: the streets and quarters of the town (ids are the names), or the towns of the region.
	 */
	public static function send_streets() {
		// The checkout pickers send their own nonce, the order screen sends the label one.
		$nonce    = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		$verified = false;
		foreach ( array( 'nashenski_pickers', 'nashenski_waybill' ) as $action ) {
			if ( wp_verify_nonce( $nonce, $action ) ) {
				$verified = true;
				break;
			}
		}
		if ( ! $verified ) {
			wp_send_json_error( Picker_Lists::expired(), 403 );
		}

		$found = self::find_town( Places::of( 'countries' )->country_id( Picker_Lists::field( 'country' ) ) );

		if ( ! Picker_Lists::known( $found ) ) {
			wp_send_json_success(
				array(
					'cities' => \Nashenski\Core\Lists::select_rows( $found['cities_only_names_dropdowns'], 1, array( 'type' => 'city' ) ),
					'status' => 'invalid-city',
				)
			);
		}

		// Speedy needs some text to search: one space asks for the whole town.
		wp_send_json_success( self::choices( $found['cities'][ $found['city_key'] ]['id'], ' ', 1 ) + array( 'status' => 'valid-city' ) );
	}

	/**
	 * The streets of a Speedy town for a typed text, best first.
	 *
	 * @param mixed  $city_id Speedy site id.
	 * @param string $query   Typed text.
	 * @return array street-<id> => name.
	 */
	public static function streets_matching( $city_id, $query ) {
		$streets = Places::of( 'streets' );
		$found   = $streets->streets_in_town( $city_id, $query );

		return empty( $found ) ? array() : self::rank( $streets->shape_streets( $found, $city_id, $query ), $query );
	}

	/**
	 * The quarters of a Speedy town for a typed text, best first.
	 *
	 * @param mixed  $city_id Speedy site id.
	 * @param string $query   Typed text.
	 * @return array qtr-<id> => name.
	 */
	public static function quarters_matching( $city_id, $query ) {
		$quarters = Places::of( 'quarters' );
		$found    = $quarters->quarters_in_town( $city_id, $query );

		return empty( $found ) ? array() : self::rank( $quarters->shape_quarters( $found, $city_id, $query ), $query );
	}

	/**
	 * Streets and quarters in one list: a quarter whose bare name equals a street's takes that
	 * street's place (the street names are compared as they came in), the others go at the end.
	 *
	 * @param array $streets  Picker items of streets.
	 * @param array $quarters Picker items of quarters.
	 * @return array
	 */
	public static function combine_choices( $streets, $quarters ) {
		$names  = array_map(
			function ( $street ) {
				return Picker_Lists::match_text( $street['label'] );
			},
			$streets
		);
		$merged = $streets;

		foreach ( $quarters as $item ) {
			$same = array_search( Picker_Lists::match_text( $item['label'] ), $names, true );

			if ( false === $same ) {
				$merged[] = $item;
			} else {
				$merged[ $same ] = $item;
			}
		}

		return $merged;
	}

	/**
	 * The town match of the request's town and region code.
	 *
	 * @param mixed $country Speedy country id.
	 * @return array
	 */
	private static function find_town( $country ) {
		return Places::of( 'towns' )->towns_filtered( Picker_Lists::field( 'city' ), Picker_Lists::field( 'state' ), $country, Picker_Lists::field( 'postcode' ) );
	}

	/**
	 * The picker reply of a town: its streets and quarters in one list, and whether it has any.
	 *
	 * @param mixed  $city_id     Speedy site id.
	 * @param string $query       Typed text.
	 * @param int    $label_as_id 1: the item id is the name; 0: the key.
	 * @return array
	 */
	private static function choices( $city_id, $query, $label_as_id ) {
		$streets  = \Nashenski\Core\Lists::select_rows( self::streets_matching( $city_id, $query ), $label_as_id, array( 'type' => 'streets' ) );
		$quarters = \Nashenski\Core\Lists::select_rows( self::quarters_matching( $city_id, $query ), $label_as_id, array( 'type' => 'quarters' ) );
		$reply    = array( 'streets' => self::combine_choices( $streets, $quarters ) );

		// Whether the town has streets, not whether this text found some: a typo shows "No match".
		// One space asks for the whole town, as send_streets() does.
		$reply['has_any'] = $streets || $quarters || ( ' ' !== $query && ( self::streets_matching( $city_id, ' ' ) || self::quarters_matching( $city_id, ' ' ) ) );

		return $reply;
	}

	/**
	 * Names ordered by the query; nothing is left out.
	 *
	 * @param array  $names Key => name.
	 * @param string $query Typed text.
	 * @return array
	 */
	private static function rank( array $names, $query ) {
		return Picker_Lists::rank( $names, $query, array( Picker_Lists::class, 'match_text' ), false, false );
	}


	/**
	 * AJAX: the offices (delivery type office), the automats (automat) or both (any other type).
	 */
	public static function send_offices() {
		// The checkout pickers send their own nonce, the order screen sends the label one.
		$nonce    = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		$verified = false;
		foreach ( array( 'nashenski_pickers', 'nashenski_waybill' ) as $action ) {
			if ( wp_verify_nonce( $nonce, $action ) ) {
				$verified = true;
				break;
			}
		}
		if ( ! $verified ) {
			wp_send_json_error( Picker_Lists::expired(), 403 );
		}

		$type    = Picker_Lists::field( 'delivery_type', 'office' );
		$town    = Picker_Lists::field( 'city' );
		$state   = Picker_Lists::field( 'state' );
		$country = Places::of( 'countries' )->country_id( Picker_Lists::field( 'country' ) );
		$cities  = Places::of( 'towns' );
		$region  = $cities->regions( $country )[ $state ] ?? '';
		$found   = $cities->towns_filtered( $town, $state, $country, Picker_Lists::field( 'postcode' ) );
		$greece  = self::GREECE === $country;

		if ( empty( $town ) || ! ( $greece || Picker_Lists::known( $found ) ) ) {
			Picker_Lists::invalid( $region, $town );
		}

		$city_id = $greece ? '' : $found['cities'][ $found['city_key'] ]['id'];
		$reply   = Places::of( 'offices' )->offices( $greece ? 0 : $city_id, $country );
		$offices = empty( $reply ) ? array() : (array) ( $reply['offices'] ?? array() );

		if ( in_array( $type, array( 'office', 'automat' ), true ) ) {
			$offices = array_values(
				array_filter(
					$offices,
					function ( $office ) use ( $type ) {
						return ( 'automat' === $type ) === ( 'APT' === ( $office['type'] ?? '' ) );
					}
				)
			);
		}

		wp_send_json_success(
			Picker_Lists::none( $offices, $type, $town ) + array(
				'offices' => apply_filters( 'nashenski_places_list', $offices, 'office', 'speedy' ),
				'status'  => 'valid-city',
				'cityId'  => $city_id,
			)
		);
	}
}
