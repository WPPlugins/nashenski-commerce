<?php
/**
 * Econt at the checkout: the picker lists, the address detail line and the automat parcels.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Econt;

use Nashenski\Courier\Picker_Lists;
use Nashenski\Packing\Locker_Parcel;
use Nashenski\Packing\Budget;
use Nashenski\Packing\Limit_Exceeded;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the checkout picker and the order screen box over AJAX: the streets and quarters of an
 * Econt town (all of them, or those that match what was typed; Econt's lists are not searched at
 * Econt, the whole list of the town is filtered here), the towns of the region when the typed
 * town is not one of them, and the offices or automats of a town (Econt publishes the list, so no
 * login is needed). Guests ask too, so there is no capability check; each handler
 * checks the nonce first (wp_verify_nonce, picker or order screen action).
 *
 * With "auto size" on, a delivery to an Econt automat is priced with the parcels the packer makes
 * from the cart, one pack per automat box.
 */
class Checkout {

	/**
	 * The address detail fields of the picker, in their waybill order.
	 */
	private const DETAILS = array( 'blockNumber', 'entranceNumber', 'floorNumber', 'apartmentNumber' );

	/**
	 * Econt setting that turns the automat packing on.
	 */
	const SIZE_SETTING = 'locker_size';

	/**
	 * The automat boxes: name, length, width, height (cm), heaviest load (kg). Pigeon's lockers are
	 * the same boxes turned.
	 */
	private const SIZES = array(
		array( 'small', 44, 61, 8, 4.99 ),
		array( 'medium', 44, 61, 18, 30.5 ),
		array( 'big', 44, 61, 37, 30.5 ),
	);

	/**
	 * Hooks the three lookups, and the price request when the automat packing is on.
	 */
	public function __construct() {
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_streets_econt', array( __CLASS__, 'send_streets' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_search_econt', array( __CLASS__, 'send_address_matches' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_offices_econt', array( __CLASS__, 'send_offices' ) );
		}
		if ( 'yes' === \Nashenski\Core\Settings::courier( 'econt', self::SIZE_SETTING ) ) {
			add_filter( 'nashenski_rate_request', array( __CLASS__, 'apply_to_quote' ), 20, 3 );
		}
	}

	/**
	 * AJAX: the streets and quarters matching the typed text, or the towns of the region.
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

		$country = Picker_Lists::field( 'country' );
		$query   = self::normalise( Picker_Lists::field( 'query' ), 'BG' === $country );
		$found   = self::find_town( $country );

		if ( ! Picker_Lists::known( $found ) ) {
			wp_send_json_success( array( 'cities' => \Nashenski\Core\Lists::select_rows( self::towns_matching( $query, $found['cities_only_names'] ), 1 ) ) );
		}

		wp_send_json_success( array( 'streets' => self::choices( $query, $found ) ) );
	}

	/**
	 * AJAX: every street and quarter of the town, or the towns of the region.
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

		$found = self::find_town( Picker_Lists::field( 'country' ) );

		if ( ! Picker_Lists::known( $found ) ) {
			wp_send_json_success(
				array(
					'cities' => \Nashenski\Core\Lists::select_rows( $found['cities_only_names_dropdowns'], 1, array( 'type' => 'city' ) ),
					'status' => 'invalid-city',
				)
			);
		}

		wp_send_json_success(
			array(
				'streets' => self::choices( '', $found ),
				'status'  => 'valid-city',
			)
		);
	}

	/**
	 * The waybill line of the address details: block, entrance, floor and apartment with their
	 * words, or the old free text when none is filled, then the extra parts; joined with commas.
	 *
	 * @param array $address_data     Cookie data of the picker.
	 * @param array $additional_parts More texts for the end of the line.
	 * @return string
	 */
	public static function compose_other( $address_data, $additional_parts = array() ) {
		$data  = is_array( $address_data ) ? $address_data : array();
		$words = array( __( 'Block', 'nashenski-commerce' ), __( 'Entrance', 'nashenski-commerce' ), __( 'Floor', 'nashenski-commerce' ), __( 'Apartment', 'nashenski-commerce' ) );
		$parts = array();

		foreach ( array_combine( self::DETAILS, $words ) as $key => $word ) {
			if ( self::filled( $data[ $key ] ?? null ) ) {
				$parts[] = $word . ' ' . sanitize_text_field( $data[ $key ] );
			}
		}

		// The old free text counts only when no detail field is filled.
		if ( ! $parts && self::filled( $data['other'] ?? null ) ) {
			$parts[] = sanitize_text_field( $data['other'] );
		}

		foreach ( (array) $additional_parts as $part ) {
			if ( self::filled( $part ) ) {
				$parts[] = sanitize_text_field( $part );
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Whether the picker data holds any of block, entrance, floor or apartment.
	 *
	 * @param array $address_data Cookie data of the picker.
	 * @return bool
	 */
	public static function has_street_parts( $address_data ) {
		if ( ! is_array( $address_data ) ) {
			return false;
		}

		foreach ( self::DETAILS as $key ) {
			if ( self::filled( $address_data[ $key ] ?? null ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The streets of a town that match the query, best first.
	 *
	 * @param string $query    Typed text ('' for all, in Econt's order).
	 * @param mixed  $city_key Index of the town in $cities.
	 * @param array  $cities   Town records of the town match.
	 * @return array street-<id> => name.
	 */
	public static function streets_matching( $query, $city_key, $cities ) {
		$id      = $cities[ $city_key ]['id'];
		$streets = Places::of( 'streets' );
		$found   = $streets->streets_in_town( $id );

		return empty( $found['streets'] ) ? array() : self::rank( $streets->shape_streets( $found['streets'], $id ), $query );
	}

	/**
	 * The quarters of a town that match the query, best first.
	 *
	 * @param string $query    Typed text ('' for all, in Econt's order).
	 * @param mixed  $city_key Index of the town in $cities.
	 * @param array  $cities   Town records of the town match.
	 * @return array qtr-<id> => name.
	 */
	public static function quarters_matching( $query, $city_key, $cities ) {
		$id       = $cities[ $city_key ]['id'];
		$quarters = Places::of( 'quarters' );
		$found    = $quarters->quarters_in_town( $id );

		return empty( $found['quarters'] ) ? array() : self::rank( $quarters->shape_quarters( $found['quarters'], $id ), $query );
	}

	/**
	 * The town names that match the query, best first.
	 *
	 * @param string $query  Typed text.
	 * @param array  $cities Town names.
	 * @return string[]
	 */
	public static function towns_matching( $query, $cities ) {
		return array_values( self::rank( (array) $cities, $query ) );
	}

	/**
	 * The town match of the request's town and region.
	 *
	 * @param string $country Country code.
	 * @return array
	 */
	private static function find_town( $country ) {
		$cities = Places::of( 'towns' );
		$region = $cities->regions( $country )[ Picker_Lists::field( 'state' ) ] ?? '';

		return $cities->towns_filtered( Picker_Lists::field( 'city' ), $region, $country, Picker_Lists::field( 'postcode' ) );
	}

	/**
	 * Picker items of the town's streets, then its quarters (ids are the names).
	 *
	 * @param string $query Typed text, normalised.
	 * @param array  $found Town match.
	 * @return array
	 */
	private static function choices( $query, $found ) {
		return array_merge(
			\Nashenski\Core\Lists::select_rows( self::streets_matching( $query, $found['city_key'], $found['cities'] ), 1, array( 'type' => 'streets' ) ),
			\Nashenski\Core\Lists::select_rows( self::quarters_matching( $query, $found['city_key'], $found['cities'] ), 1, array( 'type' => 'quarters' ) )
		);
	}

	/**
	 * Names that match the query, best first; the others are left out.
	 *
	 * @param array  $names Key => name.
	 * @param string $query Typed text.
	 * @return array
	 */
	private static function rank( array $names, $query ) {
		return Picker_Lists::rank(
			$names,
			$query,
			function ( $text ) {
				return self::normalise( $text, false );
			},
			true,
			true
		);
	}

	/**
	 * Text for comparing: trimmed, no street prefix, Latin as Cyrillic when asked, lower case,
	 * single spaces for punctuation.
	 *
	 * @param string $text              Text.
	 * @param bool   $latin_to_cyrillic Read Latin letters as Cyrillic.
	 * @return string
	 */
	private static function normalise( $text, $latin_to_cyrillic ) {
		return Picker_Lists::match_text( trim( (string) $text ), $latin_to_cyrillic );
	}

	/**
	 * Whether a detail is filled: a text or number not blank after trimming ('0' counts).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function filled( $value ) {
		return is_scalar( $value ) && '' !== trim( (string) $value );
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
		$country = Picker_Lists::field( 'country' );
		$town    = Picker_Lists::field( 'city' );
		$cities  = Places::of( 'towns' );
		$region  = $cities->regions( $country )[ Picker_Lists::field( 'state' ) ] ?? '';
		$found   = $cities->towns_filtered( $town, $region, $country, Picker_Lists::field( 'postcode' ) );

		if ( empty( $town ) || ! Picker_Lists::known( $found ) ) {
			Picker_Lists::invalid( $region, $town );
		}

		$reply   = Places::of( 'offices' )->offices( $found['cities'][ $found['city_key'] ]['id'], $country );
		$offices = empty( $reply ) ? array() : (array) ( $reply['offices'] ?? array() );

		// isAPS marks an automat; a record without it is neither.
		if ( in_array( $type, array( 'office', 'automat' ), true ) ) {
			$offices = array_values(
				array_filter(
					$offices,
					function ( $office ) use ( $type ) {
						return ( 'automat' === $type ) === ( $office['isAPS'] ?? null );
					}
				)
			);
		}

		wp_send_json_success(
			Picker_Lists::none( $offices, $type, $town ) + array(
				'offices' => apply_filters( 'nashenski_places_list', $offices, 'office', 'econt' ),
				'status'  => 'valid-city',
			)
		);
	}


	/**
	 * The price request of an automat delivery with one pack per packed box. A cart the boxes
	 * cannot take keeps the request as the method made it; only a work limit escapes.
	 *
	 * @param array  $request_body array( 'label' => ..., 'mode' => ... ).
	 * @param object $method       The shipping method.
	 * @param string $courier Courier the hook fired for.
	 * @return array
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	public static function apply_to_quote( $request_body, $method, $courier = 'econt' ) {
		if ( 'econt' !== $courier ) {
			return $request_body;
		}
		$packs = 'automat' === ( $method->delivery_type ?? null ) && ! empty( $method->package ) && ! empty( $request_body['label'] ) ? self::packs( $method ) : array();

		if ( $packs ) {
			// The packs replace the one-parcel size the method sent.
			$request_body['label'] = array_replace(
				array_diff_key( $request_body['label'], array_flip( array( 'shipmentDimensionsW', 'shipmentDimensionsL', 'shipmentDimensionsH' ) ) ),
				array(
					'packCount' => count( $packs ),
					'packs'     => $packs,
				)
			);
		}

		return $request_body;
	}

	/**
	 * Whether the whole cart goes into the biggest automat box.
	 *
	 * @param mixed       $package WooCommerce package.
	 * @param Budget|null $budget  Work limits.
	 * @return bool
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	public static function fits_largest_locker( $package, ?Budget $budget = null ) {
		return Locker_Parcel::fits_largest_box( $package, self::boxes(), null, $budget );
	}

	/**
	 * The automat boxes as the packer reads them.
	 *
	 * @return array[]
	 */
	private static function boxes() {
		return array_map(
			function ( $size ) {
				return array_combine( array( 'name', 'length', 'width', 'height', 'max_weight' ), $size );
			},
			self::SIZES
		);
	}

	/**
	 * The packs of the cart: width, height, length and weight of each packed box. None when the
	 * boxes cannot take the cart.
	 *
	 * @param object $method The shipping method, with the cart package.
	 * @return array[]
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	private static function packs( $method ) {
		try {
			$parcels = Locker_Parcel::pack_parcel( $method->package, self::boxes(), null, $method instanceof Rates ? $method->packing_budget() : new Budget() );
		} catch ( Limit_Exceeded $limit ) {
			throw $limit;
		} catch ( \Throwable $failure ) {
			$parcels = array();
		}

		$made = array();

		foreach ( $parcels as $parcel ) {
			if ( ! empty( $parcel['box'] ) ) {
				$made[] = self::outline( $parcel ) + array( 'weight' => self::weight( $parcel['weight'] ?? 0 ) );
			}
		}

		return $made;
	}

	/**
	 * The size a parcel takes: the box, or the space its goods fill (x runs along the box length,
	 * y along its width, z up).
	 *
	 * @param array $parcel Parcel from the packer.
	 * @return array width, height, length.
	 */
	private static function outline( $parcel ) {
		if ( empty( $parcel['placements'] ) ) {
			$box = $parcel['box'];

			return array_combine( array( 'width', 'height', 'length' ), array( $box['width'], $box['height'], $box['length'] ) );
		}

		$ends = array();

		foreach ( $parcel['placements'] as $place ) {
			$ends['width'][]  = $place['origin']['y'] + $place['dimensions']['width'];
			$ends['height'][] = $place['origin']['z'] + $place['dimensions']['height'];
			$ends['length'][] = $place['origin']['x'] + $place['dimensions']['length'];
		}

		return array_map( 'max', $ends );
	}

	/**
	 * Parcel weight for Econt: 1 kg when unknown, at least 100 g.
	 *
	 * @param mixed $weight Packed weight in kg.
	 * @return mixed
	 */
	private static function weight( $weight ) {
		if ( empty( $weight ) ) {
			return 1;
		}

		return $weight > 0 && $weight < 0.1 ? 0.1 : $weight;
	}
}
