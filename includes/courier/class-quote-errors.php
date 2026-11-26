<?php
/**
 * The couriers' own words when they could not price a delivery at checkout, for the shop owner: a
 * few recent ones per courier, shown in the label box and on the courier's settings tab. Shoppers
 * never see them.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps and prints the last price errors of each courier.
 */
class Quote_Errors {

	/**
	 * Option: courier => the newest errors first, each with time and text. Not autoloaded.
	 */
	const OPTION = 'nashenski_quote_errors';

	/**
	 * Errors kept per courier.
	 */
	const KEEP = 5;

	/**
	 * Remembers why a courier could not price a delivery, in its own words.
	 *
	 * @param string $courier Courier slug.
	 * @param mixed  $errors  The courier's errors: a text, an Econt error (message, innerErrors) or a list.
	 */
	public static function record( $courier, $errors ) {
		// Kept as the courier wrote it; print_notice() escapes it.
		$text = mb_substr( implode( ' ', self::words( $errors ) ), 0, 300 );

		if ( '' === $text || '' === (string) $courier ) {
			return;
		}

		$all  = get_option( self::OPTION, array() );
		$all  = is_array( $all ) ? $all : array();
		$rows = is_array( $all[ $courier ] ?? null ) ? array_values( $all[ $courier ] ) : array();

		// Every refresh of the checkout asks again: the same words within a minute are not written again.
		if ( ( $rows[0]['text'] ?? '' ) === $text && time() - (int) ( $rows[0]['time'] ?? 0 ) < MINUTE_IN_SECONDS ) {
			return;
		}

		$rows = array_filter( $rows, fn( $row ) => is_array( $row ) && ( $row['text'] ?? '' ) !== $text );
		array_unshift(
			$rows,
			array(
				'time' => time(),
				'text' => $text,
			)
		);
		$all[ $courier ] = array_slice( $rows, 0, self::KEEP );

		update_option( self::OPTION, $all, false );
	}

	/**
	 * The courier's errors of the last seven days, newest first.
	 *
	 * @param string $courier Courier slug.
	 * @return array
	 */
	public static function recent( $courier ) {
		$all  = get_option( self::OPTION, array() );
		$rows = is_array( $all ) && is_array( $all[ $courier ] ?? null ) ? $all[ $courier ] : array();

		return array_values( array_filter( $rows, fn( $row ) => is_array( $row ) && (int) ( $row['time'] ?? 0 ) > time() - WEEK_IN_SECONDS && is_string( $row['text'] ?? null ) ) );
	}

	/**
	 * Prints the courier's recent errors for the shop owner (label box, courier settings tab).
	 *
	 * @param string $courier Courier slug.
	 */
	public static function print_notice( $courier ) {
		$rows = self::recent( $courier );

		if ( ! $rows ) {
			return;
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: %s: courier name */
				__( 'Recent price errors from %s at checkout. Shoppers do not see these.', 'nashenski-commerce' ),
				\Nashenski\Core\Lists::couriers()[ $courier ] ?? $courier
			)
		) . '</p><ul>';

		foreach ( $rows as $row ) {
			echo '<li>' . esc_html( wp_date( $format, (int) $row['time'] ) . ': ' . $row['text'] ) . '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * The texts of a courier's errors: Econt's message and then its inner errors, any other list
	 * value by value.
	 *
	 * @param mixed $errors Errors.
	 * @return string[]
	 */
	private static function words( $errors ) {
		if ( is_string( $errors ) ) {
			return '' === trim( $errors ) ? array() : array( trim( $errors ) );
		}

		if ( ! is_array( $errors ) ) {
			return array();
		}

		if ( isset( $errors['message'] ) ) {
			return array_merge( self::words( $errors['message'] ), self::words( $errors['innerErrors'] ?? array() ) );
		}

		return array_merge( array(), ...array_map( array( __CLASS__, 'words' ), array_values( $errors ) ) );
	}
}
