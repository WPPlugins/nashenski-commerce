<?php
/**
 * What the courier label boxes of the order screen share on the server.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use Nashenski\Store\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * What the label requests share. The nonce travels in the request field "nonce"; each handler checks
 * it and the capability (cap()) itself, first.
 */
class Waybill_Box {
	/**
	 * Nonce of the label boxes.
	 */
	const NONCE = 'nashenski_waybill';

	/**
	 * The JSON error of a label request whose nonce is not good.
	 *
	 * @return array
	 */
	public static function expired() {
		return array( 'message' => __( 'This page has expired. Reload it and try again.', 'nashenski-commerce' ) );
	}

	/**
	 * The JSON error of a label request the user may not make.
	 *
	 * @return array
	 */
	public static function no_right() {
		return array( 'message' => __( 'Your account may not make or change labels.', 'nashenski-commerce' ) );
	}

	/**
	 * The capability a label request needs, for current_user_can(): $woo for a WooCommerce order. For a
	 * FluentCart order (waybill_order fc-{id}) FluentCart's own right to write shipments decides, as its
	 * staff rights live in user meta: "exist" when the user has it, else "do_not_allow".
	 *
	 * @param string $woo Capability for a WooCommerce order.
	 * @return string
	 */
	public static function cap( $woo ) {
		if ( ! Orders::is_fluent( \Nashenski\Core\Request::label( 'waybill_order' ) ) ) {
			return $woo;
		}

		return self::fluent_may( 'orders/manage_statuses' ) ? 'exist' : 'do_not_allow';
	}

	/**
	 * Ends a label file request with an error page unless the user has the right; the caller checked the
	 * nonce. A FluentCart order's file needs FluentCart's right to view orders; a file of no order (a
	 * parcel print) passes with the right of either shop.
	 *
	 * @param bool $may Whether the user has the capability the file needs.
	 */
	public static function check_download( $may ) {
		$order = \Nashenski\Core\Request::label( 'waybill_order' );

		if ( Orders::is_fluent( $order ) ) {
			$may = self::fluent_may( 'orders/view' );
		} elseif ( '' === $order ) {
			$may = $may || self::fluent_may( 'orders/view' );
		}

		if ( ! $may ) {
			wp_die( esc_html__( 'Your account may not open label files.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Whether the user has a FluentCart right (WordPress administrators have them all), for a request of a
	 * courier whose label code reads FluentCart orders.
	 *
	 * @param string $right FluentCart permission.
	 * @return bool
	 */
	private static function fluent_may( $right ) {
		if ( ! \Nashenski\Store\Shops::has_fluent() ) {
			return false;
		}

		// Only the label requests of the couriers of Fluent_Waybills::COURIERS (the action ends with the slug) read a FluentCart order; any other request is refused.
		$action  = (string) \Nashenski\Core\Request::label( 'action' );
		$courier = substr( $action, (int) strrpos( $action, '_' ) + 1 );

		return ( 'nashenski_waybill_checked' === $action || in_array( $courier, Fluent_Waybills::COURIERS, true ) )
			&& \FluentCart\App\Services\Permission\PermissionManager::hasPermission( $right );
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
