<?php
/**
 * The 0.21 WooCommerce session keys and picker cookies, read for the compat series.
 *
 * @package Nashenski
 */

namespace Nashenski\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * A shopper who started checkout before the update still has values under the 0.21 names: they move to
 * the 16A names at the start of the request (legacy-names.php, session), so every reader finds them.
 */
class Session_Keys {

	/**
	 * Moves the cookies now and the session values once WooCommerce has loaded the session.
	 */
	public static function start() {
		// The plugin starts on plugins_loaded, before wp_magic_quotes() slashes $_COOKIE: a copy made then got slashed twice.
		if ( did_action( 'sanitize_comment_cookies' ) ) {
			self::move_cookies();
		} else {
			add_action( 'sanitize_comment_cookies', array( __CLASS__, 'move_cookies' ) );
		}
		add_action( 'wp_loaded', array( __CLASS__, 'move_session' ) );
	}

	/**
	 * Copies a picker cookie under its 0.21 name to the 16A name when the shopper has no 16A cookie yet.
	 * Runs after wp_magic_quotes(), so the values are slashed as WordPress gives them.
	 */
	public static function move_cookies() {
		foreach ( self::names() as $old => $row ) {
			if ( 'cookie' === ( $row['store'] ?? '' ) && isset( $_COOKIE[ $old ] ) && ! isset( $_COOKIE[ $row['new'] ] ) ) {
				// Sanitized here and slashed again, the form WordPress gives $_COOKIE values in.
				$_COOKIE[ $row['new'] ] = wp_slash( sanitize_text_field( wp_unslash( $_COOKIE[ $old ] ) ) );
			}
		}
	}

	/**
	 * Session values under a 0.21 key go to the 16A key when that is empty; the old key is emptied, so
	 * a value the plugin later removes does not come back.
	 */
	public static function move_session() {
		$session = function_exists( 'WC' ) ? WC()->session : null;
		if ( ! $session ) {
			return;
		}
		foreach ( self::names() as $old => $row ) {
			if ( isset( $row['store'] ) || null === $session->get( $old ) ) {
				continue;
			}
			if ( null === $session->get( $row['new'] ) ) {
				$session->set( $row['new'], $session->get( $old ) );
			}
			$session->__unset( $old );
		}
	}

	/**
	 * 0.21 key => array( new, store ).
	 *
	 * @return array
	 */
	private static function names() {
		return ( require dirname( __DIR__ ) . '/upgrade/legacy-names.php' )['session'];
	}
}
