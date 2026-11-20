<?php
/**
 * What the courier label boxes of the order screen share on the server.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * The checks every label request passes first. The nonce travels in the request field "nonce".
 */
class Waybill_Box {
	/**
	 * Nonce of the label boxes.
	 */
	const NONCE = 'nashenski_waybill';

	/**
	 * Ends an AJAX action with a JSON error unless the nonce is good and the user has the right.
	 *
	 * @param bool $may Whether the user has the capability the action needs.
	 */
	public static function check_ajax( $may ) {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload it and try again.', 'nashenski-commerce' ) ) );
		}

		if ( ! $may ) {
			wp_send_json_error( array( 'message' => __( 'Your account may not make or change labels.', 'nashenski-commerce' ) ) );
		}
	}

	/**
	 * Ends a label file request with an error page unless the nonce is good and the user has the right.
	 *
	 * @param bool $may Whether the user has the capability the file needs.
	 */
	public static function check_download( $may ) {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_die( esc_html__( 'This link has expired. Reload the order page and try again.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		if ( ! $may ) {
			wp_die( esc_html__( 'Your account may not open label files.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Ends a label file request: the courier sent no file.
	 *
	 * @param string $courier Courier name.
	 */
	public static function no_file( $courier ) {
		/* translators: %s: courier name */
		wp_die( esc_html( sprintf( __( '%s sent no label file. Try again in a minute.', 'nashenski-commerce' ), $courier ) ), '', array( 'response' => 502 ) );
	}
}
