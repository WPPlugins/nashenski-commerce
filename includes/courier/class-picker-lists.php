<?php
/**
 * What the checkout picker lists share.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier;

use Nashenski\Core\Transliterator;

defined( 'ABSPATH' ) || exit;

/**
 * The picker lists answer the checkout pickers and the order screen boxes over AJAX (guest and
 * logged in). They share the nonce check, the request fields, the courier clients, the town
 * check and its error texts, and the ranking of street names against what the customer typed.
 */
class Picker_Lists {

	/**
	 * The JSON error (sent with HTTP 403) of a picker request without a valid nonce.
	 *
	 * @return array
	 */
	public static function expired() {
		return array( 'error' => __( 'This page has expired. Reload it and try again.', 'nashenski-commerce' ) );
	}

	/**
	 * A text field of the picker request.
	 *
	 * @param string $key      Field.
	 * @param string $fallback Value when the field is missing.
	 * @return string
	 */
	public static function field( $key, $fallback = '' ) {
		return (string) \Nashenski\Core\Request::picker( $key, $fallback );
	}

	/**
	 * A courier client of the plugin's container.
	 *
	 * @param string $id Service id (Core\Registry).
	 * @return mixed
	 */
	public static function client( $id ) {
		return nashenski()->services()->get( $id );
	}

	/**
	 * Whether a town match of a courier client found the typed town, and only one place of that name.
	 *
	 * @param array $found The client's towns_filtered() result.
	 * @return bool
	 */
	public static function known( $found ) {
		return in_array( $found['city'] ?? null, (array) ( $found['cities_only_names'] ?? array() ), true ) && false !== ( $found['city_key'] ?? false );
	}

	/**
	 * Answers that the town cannot be used, saying what is missing, and stops.
	 *
	 * @param string $region Region name, '' when none is known.
	 * @param string $town   The town as the customer typed it.
	 */
	public static function invalid( $region, $town ) {
		if ( '' === (string) $region ) {
			$error = __( 'Choose your region first.', 'nashenski-commerce' );
		} elseif ( empty( $town ) ) {
			$error = __( 'Type your town or village first.', 'nashenski-commerce' );
		} else {
			/* translators: 1: town, 2: region */
			$error = sprintf( __( 'The %2$s region has no place called %1$s.', 'nashenski-commerce' ), $town, $region );
		}

		wp_send_json_success(
			array(
				'status' => 'invalid-city',
				'error'  => $error,
			)
		);
	}

	/**
	 * The reply keys before the list: an error when the list is empty.
	 *
	 * @param array  $found What the courier has in the town.
	 * @param string $kind  'automat', 'locker' or anything else for offices.
	 * @param string $town  Town name for the text.
	 * @return array
	 */
	public static function none( $found, $kind, $town ) {
		if ( $found ) {
			return array();
		}

		if ( 'automat' === $kind ) {
			/* translators: %s: town */
			$text = __( 'The courier has no parcel locker in %s.', 'nashenski-commerce' );
		} elseif ( 'locker' === $kind ) {
			/* translators: %s: town */
			$text = __( 'The courier has no locker in %s.', 'nashenski-commerce' );
		} else {
			/* translators: %s: town */
			$text = __( 'The courier has no office in %s.', 'nashenski-commerce' );
		}

		return array( 'error' => sprintf( $text, $town ) );
	}

	/**
	 * A typed street as the couriers search it: no prefix, Latin letters as Cyrillic when asked,
	 * one space between words. Case is kept.
	 *
	 * @param string $text              Typed text.
	 * @param bool   $latin_to_cyrillic Read Latin typing as Cyrillic.
	 * @return string
	 */
	public static function typed_street( $text, $latin_to_cyrillic ) {
		return trim( preg_replace( '/[\s\p{Zs}]+/u', ' ', self::bare( trim( (string) $text ), $latin_to_cyrillic ) ) );
	}

	/**
	 * Text for comparing names: no street prefix, lower case, each run of other characters than
	 * letters and digits one space.
	 *
	 * @param string $text              Text.
	 * @param bool   $latin_to_cyrillic Read Latin letters as Cyrillic.
	 * @return string
	 */
	public static function match_text( $text, $latin_to_cyrillic = false ) {
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( self::bare( trim( (string) $text ), $latin_to_cyrillic ) ) ) );
	}

	/**
	 * A street line typed without the courier's street list (FluentCart's address field): the words before
	 * the first number, the number (without №) and the rest. "ул. Шипка 12, ет. 3" gives "ул. Шипка", "12",
	 * "ет. 3"; a line without a number is all words.
	 *
	 * @param string $line Address line.
	 * @return string[] Words, number, rest.
	 */
	public static function street_parts( $line ) {
		$line = trim( (string) $line );

		return preg_match( '/^(.*?)[\s,]*(?:№\s*)?(\d[^\s,]*)[\s,]*(.*)$/us', $line, $part ) ? array( trim( $part[1] ), $part[2], trim( $part[3] ) ) : array( $line, '', '' );
	}

	/**
	 * The key of the one street the typed words name: the street named exactly that, else the only one
	 * whose name holds the words. Null when none or several do, so staff choose it.
	 *
	 * @param array  $streets Key => street name.
	 * @param string $words   Typed street words.
	 * @return int|string|null
	 */
	public static function one_street( array $streets, $words ) {
		$typed = self::match_text( $words, true );
		$names = array_map( fn( $name ) => self::match_text( $name, true ), $streets );
		$same  = array_keys( $names, $typed, true );
		$hold  = array_keys( array_filter( $names, fn( $name ) => '' !== $typed && false !== mb_strpos( $name, $typed ) ) );
		$pick  = 1 === count( $same ) ? $same : $hold;

		return '' !== $typed && 1 === count( $pick ) ? $pick[0] : null;
	}

	/**
	 * Names ordered by how well they match the query: equal, starting with it, holding it, holding
	 * each of its words (with $words), then the rest (left out with $drop). Keys stay; names of
	 * one rank keep their order. An empty query gives the names as they are.
	 *
	 * @param array    $names Key => name.
	 * @param string   $query What was typed.
	 * @param callable $plain Turns a name or the query into comparable text.
	 * @param bool     $words Rank names that hold every word of the query.
	 * @param bool     $drop  Leave out the names that match in no way.
	 * @return array
	 */
	public static function rank( array $names, $query, $plain, $words, $drop ) {
		$typed = $plain( $query );
		$order = array();

		foreach ( '' === $typed ? array() : $names as $id => $label ) {
			$text    = $plain( $label );
			$at      = mb_strpos( $text, $typed );
			$missing = array_filter(
				explode( ' ', $typed ),
				function ( $word ) use ( $text ) {
					return false === mb_strpos( $text, $word );
				}
			);

			if ( $text === $typed ) {
				$order[ $id ] = 0;
			} elseif ( false !== $at ) {
				$order[ $id ] = 0 === $at ? 1 : 2;
			} elseif ( $words && ! $missing ) {
				$order[ $id ] = 3;
			} elseif ( ! $drop ) {
				$order[ $id ] = 4;
			}
		}

		// asort() keeps the given order among equal ranks.
		asort( $order );

		return '' === $typed ? $names : array_replace( $order, array_intersect_key( $names, $order ) );
	}

	/**
	 * A text without its street prefix, Latin letters as Cyrillic when asked.
	 *
	 * @param string $text              Text.
	 * @param bool   $latin_to_cyrillic Read Latin letters as Cyrillic.
	 * @return string
	 */
	private static function bare( $text, $latin_to_cyrillic ) {
		$bare = \Nashenski\Core\Text::bare_street( $text );

		return $latin_to_cyrillic ? Transliterator::latin_to_cyrillic( $bare ) : $bare;
	}
}
