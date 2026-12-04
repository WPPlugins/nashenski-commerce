<?php
/**
 * Pigeon Express at the checkout: the picker lists, the locker boxes and the parcels.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Pigeon;

use Nashenski\Core\Cache_Files;
use Nashenski\Core\Transliterator;
use Nashenski\Checkout\Pickers;
use Nashenski\Courier\Picker_Lists;
use Nashenski\Packing\Box_Packer;
use Nashenski\Packing\Box_Size;
use Nashenski\Packing\Budget;
use Nashenski\Packing\Item;
use Nashenski\Packing\Limit_Exceeded;
use Nashenski\Packing\Locker_Parcel;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the checkout picker and the order screen box over AJAX: the streets of a Pigeon town
 * that match what was typed (Pigeon searches its streets by name; town names and typed streets
 * are read as Cyrillic, so Latin typing finds them too), and the offices or lockers of a town.
 * With a login those come from the Pigeon API for the matched town; without one from the list
 * Pigeon publishes on its website, kept in a file of the cache folder. Guests ask too, so there
 * is no capability check; each handler checks the nonce first (wp_verify_nonce, picker
 * or order screen action).
 *
 * It also sizes the price request. With "auto size" on, a delivery to a locker is priced with one
 * package per locker box the packer fills. For an office or an address the cart's units go into
 * parcels in cart order, each parcel up to 30 kg and 200 cm a side, sized by the carton search;
 * when that cannot be done (an item too big or too heavy, an item without a usable size, a search
 * that runs out of work) the cart weight is split into 30 kg parcels of the biggest size instead.
 */
class Checkout {

	/**
	 * Pigeon's public list of offices and lockers (no login).
	 */
	const PUBLIC_URL = 'https://pigeonexpress.com/api/locations';

	/**
	 * Transient set for 5 minutes after the public list could not be fetched.
	 */
	private const PUBLIC_FAILED = 'nashenski_pigeon_public_failed';

	/**
	 * Pigeon setting that turns the locker packing on.
	 */
	const SIZE_SETTING = 'locker_size';

	/**
	 * Heaviest cart a locker takes, kg.
	 */
	const LOCKER_MAX_KG = 30;

	/**
	 * The locker boxes: name, length, width, height (cm), heaviest load (kg).
	 */
	private const SIZES = array(
		array( 'S', 61, 44, 8, 30 ),
		array( 'M', 61, 44, 18, 30 ),
		array( 'L', 61, 44, 37, 30 ),
	);

	// A parcel is at most 200 cm a side and 30 kg; a shipment at most 400 kg; a missing side is 20 cm.
	const LIMIT_LENGTH    = 200;
	const LIMIT_WIDTH     = self::LIMIT_LENGTH;
	const LIMIT_HEIGHT    = self::LIMIT_LENGTH;
	const FALLBACK_SIZE   = self::LIMIT_LENGTH / 10;
	const PARCEL_MAX_KG   = 30;
	const SHIPMENT_MAX_KG = 400;

	/**
	 * The biggest parcel for the carton search, mm.
	 */
	private const CARTON_MM = array(
		'length' => self::LIMIT_LENGTH * 10.0,
		'width'  => self::LIMIT_WIDTH * 10.0,
		'height' => self::LIMIT_HEIGHT * 10.0,
	);

	/**
	 * Hooks the four lookups and the two steps of the price request: the locker boxes when the
	 * setting is on, then the parcels.
	 */
	public function __construct() {
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_streets_pigeon', array( __CLASS__, 'send_streets' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_search_pigeon', array( __CLASS__, 'send_address_matches' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_offices_pigeon', array( __CLASS__, 'send_offices' ) );
		}
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_lockers_pigeon', array( __CLASS__, 'send_lockers' ) );
		}
		if ( 'yes' === \Nashenski\Core\Settings::courier( 'pigeon', self::SIZE_SETTING ) ) {
			add_filter( 'nashenski_rate_request', array( __CLASS__, 'apply_to_quote' ), 20, 3 );
		}
		add_filter( 'nashenski_rate_request', array( __CLASS__, 'split_into_parcels' ), 21, 3 );
	}

	/**
	 * AJAX: the streets matching the typed text (ids are the keys), or the towns of the region.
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

		// Each text is a request to Pigeon and a cache file: two letters at least, as the picker asks.
		if ( mb_strlen( trim( (string) Picker_Lists::field( 'query' ) ) ) < 2 ) {
			wp_send_json_success( array( 'streets' => array() ) );
		}

		$query = Picker_Lists::typed_street( Picker_Lists::field( 'query' ), true );
		$found = self::find_town();

		if ( ! Picker_Lists::known( $found ) ) {
			wp_send_json_success( array( 'cities' => \Nashenski\Core\Lists::select_rows( $found['cities_only_names'], 1, array( 'type' => 'city' ) ) ) );
		}

		$city_id = $found['cities_search_names'][ $found['city_key'] ]['id'];

		wp_send_json_success(
			array(
				'streets' => \Nashenski\Core\Lists::select_rows( self::streets_matching( $city_id, $query ), 0, array( 'type' => 'streets' ) ),
				'has_any' => ! empty( self::streets_matching( $city_id, '' ) ),
				'status'  => 'valid-city',
			)
		);
	}

	/**
	 * AJAX: every street of the town (ids are the names), or the towns of the region.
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

		$found = self::find_town();

		if ( ! Picker_Lists::known( $found ) ) {
			wp_send_json_success(
				array(
					'cities' => \Nashenski\Core\Lists::select_rows( $found['cities_only_names_dropdowns'], 1, array( 'type' => 'city' ) ),
					'status' => 'invalid-city',
				)
			);
		}

		$city_id = $found['cities_search_names'][ $found['city_key'] ]['id'];

		wp_send_json_success(
			array(
				'streets' => \Nashenski\Core\Lists::select_rows( self::streets_matching( $city_id, '' ), 1, array( 'type' => 'streets' ) ),
				'has_any' => ! empty( self::streets_matching( $city_id, '' ) ),
				'status'  => 'valid-city',
			)
		);
	}

	/**
	 * The streets of a Pigeon town for a typed text, best first.
	 *
	 * @param mixed  $city_id Pigeon city id.
	 * @param string $query   Typed text ('' for all).
	 * @return array street-<id> => name.
	 */
	public static function streets_matching( $city_id, $query ) {
		$streets = Places::of( 'streets' );
		$found   = $streets->streets_in_town( $city_id, $query );

		return empty( $found ) ? array() : Picker_Lists::rank( $streets->shape_streets( $found ), $query, array( Picker_Lists::class, 'match_text' ), true, false );
	}

	/**
	 * The town match of the request's town (read as Cyrillic) and region code.
	 *
	 * @return array
	 */
	private static function find_town() {
		return Places::of( 'towns' )->towns_filtered( Transliterator::latin_to_cyrillic( Picker_Lists::field( 'city' ) ), Picker_Lists::field( 'state' ) );
	}

	/**
	 * AJAX: the offices of the town.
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

		list( $offices, $before ) = self::places( 'office' );

		wp_send_json_success(
			$before + array(
				'offices' => apply_filters( 'nashenski_places_list', $offices, 'office', 'pigeon' ),
				'status'  => 'valid-city',
			)
		);
	}

	/**
	 * The offices or lockers of the request's town, and the reply keys that go before the list (an
	 * error when the API has none). Answers and stops when the town cannot be used.
	 *
	 * @param string $type 'office' or 'locker'.
	 * @return array array( places, reply keys ).
	 */
	public static function places( $type ) {
		$typed = Picker_Lists::field( 'city' );

		// Without a login nothing says "none": the public list is all there is.
		if ( ! Pickers::connected( 'pigeon' ) ) {
			return array( self::public_list( $type, $typed ), array() );
		}

		$cities = Places::of( 'towns' );
		$state  = Picker_Lists::field( 'state' );
		$region = $cities->regions()[ $state ] ?? '';
		$town   = Transliterator::latin_to_cyrillic( $typed );
		$found  = $cities->towns_filtered( $town, $state );

		if ( empty( $town ) || ! Picker_Lists::known( $found ) ) {
			Picker_Lists::invalid( $region, $town );
		}

		$city_id = $found['cities_search_names'][ $found['city_key'] ]['id'];
		$list    = 'locker' === $type
			? Places::of( 'lockers' )->lockers( $city_id )
			: Places::of( 'offices' )->offices( $city_id );
		$list    = empty( $list ) ? array() : $list;

		return array( $list, Picker_Lists::none( $list, $type, $town ) );
	}

	/**
	 * The places of one type in a town from Pigeon's public list. The list is fetched once and kept
	 * in the cache folder; a failed fetch is not tried again for 5 minutes.
	 *
	 * @param string $type 'office' or 'locker'.
	 * @param string $city Town, Latin or Cyrillic, with or without "гр.".
	 * @return array
	 */
	public static function public_list( $type, $city ) {
		$folder = Places::of( 'api' )::cache_folder();
		$file   = $folder . 'public-locations.json';
		$list   = json_decode( (string) Cache_Files::fetch_file( $file ), true );

		if ( ! $list && ! get_transient( self::PUBLIC_FAILED ) ) {
			$list = self::fetch_public();

			if ( $list ) {
				wp_mkdir_p( $folder );
				Cache_Files::write( $file, wp_json_encode( $list ) );
			} else {
				set_transient( self::PUBLIC_FAILED, 1, 5 * MINUTE_IN_SECONDS );
			}
		}

		$town = mb_strtolower( trim( \Nashenski\Core\Text::bare_town( Transliterator::latin_to_cyrillic( (string) $city ) ) ) );

		if ( '' === $town ) {
			return array();
		}

		return array_values(
			array_filter(
				(array) $list,
				function ( $place ) use ( $type, $town ) {
					return is_array( $place ) && ( $place['type'] ?? '' ) === $type && mb_strtolower( trim( (string) ( $place['city'] ?? '' ) ) ) === $town;
				}
			)
		);
	}

	/**
	 * The places of Pigeon's website, or an empty list when it does not answer with them.
	 *
	 * @return array
	 */
	private static function fetch_public() {
		$reply = wp_remote_get(
			self::PUBLIC_URL,
			array(
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $reply ) || 200 !== (int) wp_remote_retrieve_response_code( $reply ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $reply ), true );

		return is_array( $body ) && ! empty( $body['locations'] ) ? (array) $body['locations'] : array();
	}

	/**
	 * AJAX: the lockers of the town.
	 */
	public static function send_lockers() {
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

		list( $lockers, $before ) = self::places( 'locker' );

		wp_send_json_success(
			$before + array(
				'lockers' => apply_filters( 'nashenski_places_list', $lockers, 'locker', 'pigeon' ),
				'status'  => 'valid-city',
			)
		);
	}

	/**
	 * The label of a locker delivery with one package per packed box. A cart the boxes cannot take
	 * keeps the label as the method made it; only a work limit escapes.
	 *
	 * @param array  $label  Pigeon label.
	 * @param object $method The shipping method.
	 * @param string $courier Courier the hook fired for.
	 * @return array
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	public static function apply_to_quote( $label, $method, $courier = 'pigeon' ) {
		if ( 'pigeon' !== $courier ) {
			return $label;
		}
		$parcels = 'locker' === ( $method->delivery_type ?? null ) && ! empty( $method->package ) ? self::locker_parcels( $method ) : array();

		if ( $parcels ) {
			$label['packages'] = array_map( array( __CLASS__, 'locker_package' ), $parcels );
		}

		return $label;
	}

	/**
	 * Whether each product of the cart, one unit at a time, fits the biggest locker box.
	 *
	 * @param mixed       $package WooCommerce package.
	 * @param Budget|null $budget  Work limits.
	 * @return bool
	 * @throws Limit_Exceeded When the cart is too big to check safely.
	 */
	public static function fits_largest_locker( $package, ?Budget $budget = null ) {
		return Locker_Parcel::items_fit_largest_box( $package, self::locker_boxes(), $budget );
	}

	/**
	 * Whether the cart weighs no more than a locker takes.
	 *
	 * @param mixed $package WooCommerce package; its products may be FluentCart lines (Store\Fluent_Line).
	 * @return bool
	 * @throws Limit_Exceeded When a quantity or the weight is not a finite number.
	 */
	public static function kg_fits_locker( $package ) {
		$kg = 0;

		foreach ( empty( $package['contents'] ) ? array() : $package['contents'] as $line ) {
			$product = $line['data'] ?? null;

			if ( ( is_a( $product, 'WC_Product' ) || $product instanceof \Nashenski\Store\Fluent_Line ) && $product->get_weight() ) {
				$count = $line['quantity'] ?? 1;

				if ( is_numeric( $count ) && ! is_finite( (float) $count ) ) {
					throw new Limit_Exceeded( 'Shipping quantity must be finite.' );
				}

				$kg += \Nashenski\Store\Shop::kg( $product ) * ( empty( $count ) ? 1 : absint( $count ) );
			}
		}

		if ( ! is_finite( (float) $kg ) ) {
			throw new Limit_Exceeded( 'Shipping weight must be finite.' );
		}

		return self::LOCKER_MAX_KG >= $kg;
	}

	/**
	 * The locker boxes as the packer reads them.
	 *
	 * @return array[]
	 */
	private static function locker_boxes() {
		return array_map(
			function ( $size ) {
				return array_combine( array( 'name', 'length', 'width', 'height', 'max_weight' ), $size );
			},
			self::SIZES
		);
	}

	/**
	 * The packed boxes of the cart; none when the boxes cannot take it.
	 *
	 * @param object $method The shipping method, with the cart package.
	 * @return array[]
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	private static function locker_parcels( $method ) {
		try {
			return Locker_Parcel::pack_parcel( $method->package, self::locker_boxes(), null, $method instanceof Rates ? $method->packing_budget() : new Budget() );
		} catch ( Limit_Exceeded $limit ) {
			throw $limit;
		} catch ( \Throwable $failure ) {
			return array();
		}
	}

	/**
	 * A label package of a packed box: its weight (1 kg when unknown, at least 100 g) and box size.
	 *
	 * @param array $parcel Parcel from the packer.
	 * @return array
	 */
	private static function locker_package( $parcel ) {
		$kg = empty( $parcel['weight'] ) ? 1 : $parcel['weight'];

		return array( 'weight' => $kg > 0 && $kg < 0.1 ? 0.1 : $kg ) + array_combine( array( 'width', 'length', 'height' ), array( $parcel['box']['width'], $parcel['box']['length'], $parcel['box']['height'] ) );
	}

	/**
	 * The label of an office or address delivery with its parcels.
	 *
	 * @param array  $label  Pigeon label.
	 * @param object $method The shipping method.
	 * @param string $courier Courier the hook fired for.
	 * @return array
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	public static function split_into_parcels( $label, $method, $courier = 'pigeon' ) {
		if ( 'pigeon' !== $courier ) {
			return $label;
		}
		// Lockers are the locker boxes' job (apply_to_quote()).
		if ( isset( $method->delivery_type ) && 'locker' !== $method->delivery_type && ! empty( $method->package ) ) {
			$budget = $method instanceof Rates ? $method->packing_budget() : new Budget();

			try {
				$parcels = self::make_parcels( $method->package, $method, $budget );
			} catch ( Limit_Exceeded $limit ) {
				throw $limit;
			} catch ( \Throwable $failure ) {
				$parcels = self::split_kg( self::parcel_kg( $method->package, $method ) );
			}

			if ( $parcels ) {
				// A limit crossed on the shared budget earlier still stops the rate.
				$budget->spend( 0 );
				$label['packages'] = $parcels;
			}
		}

		return $label;
	}

	/**
	 * Whether the cart weighs no more than one Pigeon shipment takes.
	 *
	 * @param mixed       $package WooCommerce package.
	 * @param object|null $method  The shipping method, for the weight filter.
	 * @return bool
	 * @throws Limit_Exceeded When the weight is not a finite number.
	 */
	public static function kg_fits_parcel( $package, $method = null ) {
		return self::SHIPMENT_MAX_KG >= self::parcel_kg( $package, $method );
	}

	/**
	 * Rejects a cart with too many lines or units before anything is packed.
	 *
	 * @param mixed       $package WooCommerce package.
	 * @param Budget|null $budget  Work limits.
	 * @throws Limit_Exceeded When a limit is crossed or a quantity is not a number.
	 */
	public static function validate_package( $package, ?Budget $budget = null ): void {
		$budget = $budget ?? new Budget();
		$lines  = (array) ( $package['contents'] ?? array() );
		$units  = 0;

		$budget->spend( count( $lines ) );

		foreach ( $lines as $line ) {
			if ( is_a( $line['data'] ?? null, 'WC_Product' ) ) {
				$quantity = self::item_count( $line, $budget );
				$units   += self::units( $quantity );
				$budget->check_units( $units );
			}
		}
	}

	/**
	 * Parcels of grouped units, or the weight split when the units cannot be grouped.
	 *
	 * @param mixed  $package WooCommerce package.
	 * @param object $method  The shipping method.
	 * @param Budget $budget  Work limits of the method.
	 * @return array
	 * @throws Limit_Exceeded When the cart is too big to pack safely.
	 */
	private static function make_parcels( $package, $method, Budget $budget ) {
		$units   = self::product_lines( $package, $budget );
		$parcels = null;

		try {
			// The carton search has its own budget: a cart it cannot finish in time is priced by weight.
			$parcels = $units ? self::group( $units, new Box_Packer( new Budget() ) ) : null;
		} catch ( Limit_Exceeded $limit ) {
			$parcels = null;
		}

		return $parcels ?? self::split_kg( self::parcel_kg( $package, $method ) );
	}

	/**
	 * The units in parcels, in cart order: a unit joins the open parcel while it still fits.
	 *
	 * @param array      $units  Units: product and weight.
	 * @param Box_Packer $packer Carton search.
	 * @return array|null Parcels, or null when a unit fits no parcel.
	 * @throws Limit_Exceeded When the search or the parcel count runs over its limit.
	 */
	private static function group( array $units, Box_Packer $packer ) {
		$closed   = array();
		$products = array();
		$kg       = 0.0;

		foreach ( $units as $unit ) {
			if ( self::fits( $packer, array_merge( $products, array( $unit['product'] ) ), $kg + $unit['weight'] ) ) {
				$products[] = $unit['product'];
				$kg        += $unit['weight'];
			} elseif ( $products && self::fits( $packer, array( $unit['product'] ), $unit['weight'] ) ) {
				Budget::check_parcels( count( $closed ) + 1 );
				$closed[] = array( $products, $kg );
				$products = array( $unit['product'] );
				$kg       = $unit['weight'];
			} else {
				// A unit that fits no parcel on its own: the cart goes by weight.
				return null;
			}
		}

		if ( $products ) {
			Budget::check_parcels( count( $closed ) + 1 );
			$closed[] = array( $products, $kg );
		}

		Budget::check_parcels( count( $closed ) );

		return array_map(
			function ( $parcel ) use ( $packer ) {
				$carton = $packer->pick_box( $parcel[0], self::CARTON_MM );

				return array( 'weight' => self::clean_kg( $parcel[1] ) ) + array_map(
					function ( $mm ) {
						return wc_get_dimension( $mm, 'cm', 'mm' );
					},
					array(
						'width'  => $carton->width,
						'length' => $carton->length,
						'height' => $carton->height,
					)
				);
			},
			$closed
		);
	}

	/**
	 * Whether units make one parcel: up to 30 kg, and the carton search finds them a carton of at
	 * most 200 cm a side.
	 *
	 * @param Box_Packer $packer   Carton search.
	 * @param array      $products Products.
	 * @param float      $kg       Their weight.
	 * @return bool
	 * @throws Limit_Exceeded When the search runs over its limit.
	 */
	private static function fits( Box_Packer $packer, array $products, $kg ) {
		try {
			return self::PARCEL_MAX_KG >= $kg && (bool) $packer->pick_box( $products, self::CARTON_MM );
		} catch ( Limit_Exceeded $limit ) {
			throw $limit;
		} catch ( \Throwable $failure ) {
			return false;
		}
	}

	/**
	 * One entry per unit of the cart: the product with its size in whole mm (20 cm for a missing
	 * side) and its weight in kg. The product is read once per cart line.
	 *
	 * @param mixed       $package WooCommerce package.
	 * @param Budget|null $budget  Work limits.
	 * @return array
	 * @throws Limit_Exceeded When a limit is crossed or a number is not finite.
	 */
	private static function product_lines( $package, $budget = null ) {
		$budget = $budget ?? new Budget();

		self::validate_package( $package, $budget );

		$units = array();
		$store = get_option( 'woocommerce_dimension_unit' );
		$lines = array_filter(
			empty( $package['contents'] ) ? array() : $package['contents'],
			function ( $line ) {
				return is_a( $line['data'] ?? null, 'WC_Product' );
			}
		);

		foreach ( $lines as $line ) {
			$product = $line['data'];
			$count   = self::item_count( $line, $budget );
			$label   = \Nashenski\Core\Text::for_label( $product->get_name() );
			$mm      = array();

			foreach ( array( $product->get_length(), $product->get_width(), $product->get_height() ) as $side ) {
				$mm[] = (int) ceil( $side ? wc_get_dimension( $side, 'mm', $store ) : wc_get_dimension( self::FALLBACK_SIZE, 'mm', 'cm' ) );
			}

			$kg = $product->get_weight() ? wc_get_weight( $product->get_weight(), 'kg' ) : 0;

			if ( ! is_finite( (float) $kg ) ) {
				throw new Limit_Exceeded( 'Shipping weight must be finite.' );
			}

			$budget->spend( self::units( $count ) );

			// A quantity under 1 counts down from 1 to 0: two units.
			foreach ( range( 1, $count ) as $ignored ) {
				$units[] = array(
					'product' => new Item( $label, new Box_Size( ...$mm ) ),
					'weight'  => (float) $kg,
				);
			}
		}

		return $units;
	}

	/**
	 * The units a cart line quantity counts as (a quantity under 1 counts as 2, as range() makes).
	 *
	 * @param int $quantity Whole quantity.
	 * @return int
	 */
	private static function units( $quantity ) {
		return $quantity > 0 ? $quantity : 2;
	}

	/**
	 * A cart line quantity as a whole number: 1 when empty, the absolute value cut to a whole.
	 *
	 * @param array       $line   Cart line.
	 * @param Budget|null $budget Work limits that check the count.
	 * @return int
	 * @throws Limit_Exceeded When the quantity is not a finite number or over the limit.
	 */
	private static function item_count( $line, $budget = null ) {
		$quantity = $line['quantity'] ?? 1;

		if ( empty( $quantity ) ) {
			return 1;
		}

		if ( ! is_numeric( $quantity ) || ! is_finite( (float) $quantity ) ) {
			throw new Limit_Exceeded( 'Shipping quantity must be finite.' );
		}

		if ( $budget ) {
			$budget->check_units( abs( (float) $quantity ) );
		}

		return absint( $quantity );
	}

	/**
	 * The cart weight in kg; a weightless cart takes the weight of the nashenski_rate_default_weight
	 * filter (1 kg).
	 *
	 * @param mixed       $package WooCommerce package.
	 * @param object|null $method  The shipping method.
	 * @return float
	 * @throws Limit_Exceeded When the weight is not a finite number.
	 */
	private static function parcel_kg( $package, $method = null ) {
		$kg = 0;

		foreach ( empty( $package['contents'] ) ? array() : $package['contents'] as $line ) {
			$product = $line['data'] ?? null;

			if ( is_a( $product, 'WC_Product' ) && $product->get_weight() ) {
				$kg += wc_get_weight( $product->get_weight(), 'kg' ) * self::item_count( $line );
			}
		}

		$kg = $kg ? $kg : apply_filters( 'nashenski_rate_default_weight', 1, $package, $method, 'pigeon' );

		if ( ! is_numeric( $kg ) || ! is_finite( (float) $kg ) ) {
			throw new Limit_Exceeded( 'Shipping weight must be finite.' );
		}

		return floatval( $kg );
	}

	/**
	 * A weight as parcels of the biggest size: 30 kg each, the rest in the last one.
	 *
	 * @param mixed $weight Weight in kg.
	 * @return array
	 * @throws Limit_Exceeded When the weight is not finite or needs too many parcels.
	 */
	private static function split_kg( $weight ) {
		if ( ! is_numeric( $weight ) || ! is_finite( (float) $weight ) ) {
			throw new Limit_Exceeded( 'Shipping weight must be finite.' );
		}

		$left = max( self::clean_kg( $weight ), 0.1 );

		Budget::check_parcels( ceil( $left / self::PARCEL_MAX_KG ) );

		$parcels = array();

		for ( ; $left > self::PARCEL_MAX_KG; $left -= self::PARCEL_MAX_KG ) {
			$parcels[] = self::biggest_parcel( self::PARCEL_MAX_KG );
		}

		$parcels[] = self::biggest_parcel( $left );

		return $parcels;
	}

	/**
	 * A parcel of the biggest size.
	 *
	 * @param float $weight Weight in kg.
	 * @return array
	 */
	private static function biggest_parcel( $weight ) {
		return array( 'weight' => self::clean_kg( $weight ) ) + array_combine( array( 'width', 'length', 'height' ), array( self::LIMIT_WIDTH, self::LIMIT_LENGTH, self::LIMIT_HEIGHT ) );
	}

	/**
	 * A parcel weight: at least 100 g when above 0, to the gram.
	 *
	 * @param mixed $weight Weight in kg.
	 * @return float
	 */
	private static function clean_kg( $weight ) {
		$kg = floatval( $weight );

		return $kg > 0 && $kg < 0.1 ? 0.1 : round( $kg, 3 );
	}
}
