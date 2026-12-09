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
	 * Admin-post action and nonce of the "Clear these errors" link.
	 */
	const ACTION = 'nashenski_clear_quote_errors';

	/**
	 * Hooks the "Clear these errors" link, with any shop.
	 */
	public static function start() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'clear' ) );
	}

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
	 * @param string $back    Page the Clear link returns to; '' is the page it was clicked on.
	 */
	public static function print_notice( $courier, $back = '' ) {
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

		echo '</ul>';

		// Only for staff who may clear: the FluentCart label box also shows to order staff without that right.
		if ( current_user_can( \Nashenski\Store\Shops::capability() ) ) {
			$args = array(
				'action'  => self::ACTION,
				'courier' => rawurlencode( $courier ),
			);
			if ( '' !== $back ) {
				// Browsers leave a #fragment (FluentCart's order view) out of the Referer; wp_get_referer() reads this first.
				$args['_wp_http_referer'] = rawurlencode( $back );
			}
			echo '<p><a href="' . esc_url( wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::ACTION ) ) . '">' . esc_html__( 'Clear these errors', 'nashenski-commerce' ) . '</a></p>';
		}

		echo '</div>';
	}

	/**
	 * Clear link: empties one courier's list, then back to the page it was clicked on.
	 */
	public static function clear() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( \Nashenski\Store\Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$courier = is_string( $_GET['courier'] ?? null ) ? sanitize_key( wp_unslash( $_GET['courier'] ) ) : '';

		$all = get_option( self::OPTION, array() );
		if ( is_array( $all ) && isset( $all[ $courier ] ) ) {
			unset( $all[ $courier ] );
			update_option( self::OPTION, $all, false );
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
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
