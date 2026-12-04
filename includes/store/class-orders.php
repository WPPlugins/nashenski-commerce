<?php
/**
 * Finds an order of either shop by its id.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The label code's wc_get_order(): a FluentCart order id is fc-{id}, anything else is WooCommerce's.
 * An id with fc- never reaches WooCommerce, and a plain number never loads a FluentCart order, so a site
 * with both shops cannot mix up two orders of the same number.
 */
class Orders {
	/** Start of a FluentCart order id. */
	const PREFIX = 'fc-';

	/**
	 * The order, read again from the database (as wc_get_order() does), or false.
	 *
	 * @param mixed $ref Order id, fc-{id}, fc-{id}-r{refund}, a WooCommerce order or a FluentCart order or refund (returned as it is).
	 * @return \WC_Order|\WC_Order_Refund|Fluent_Order|Fluent_Refund|false
	 */
	public static function get( $ref ) {
		if ( $ref instanceof Fluent_Order || $ref instanceof Fluent_Refund ) {
			return $ref;
		}

		if ( is_string( $ref ) && 0 === strpos( $ref, self::PREFIX ) ) {
			if ( ! Shops::has_fluent() || ! preg_match( '/^fc-([1-9][0-9]*)(?:-r([1-9][0-9]*))?$/', $ref, $match ) ) {
				return false;
			}

			return isset( $match[2] ) ? Fluent_Refund::load( (int) $match[1], (int) $match[2] ) : Fluent_Order::load( (int) $match[1] );
		}

		return function_exists( 'wc_get_order' ) ? wc_get_order( $ref ) : false;
	}

	/**
	 * The order id a request sent: fc-{id} as it is (a refund's fc-{id}-r{refund} too when asked), anything
	 * else as a whole number (0 when it is none).
	 *
	 * @param mixed $value   Request value.
	 * @param bool  $refunds Accept FluentCart refund ids (document links; the label code takes orders only).
	 * @return int|string
	 */
	public static function from_request( $value, $refunds = false ) {
		$pattern = $refunds ? '/^fc-[1-9][0-9]*(?:-r[1-9][0-9]*)?$/' : '/^fc-[1-9][0-9]*$/';

		return is_string( $value ) && preg_match( $pattern, $value ) ? $value : absint( $value );
	}

	/**
	 * Whether this is a refund of either shop.
	 *
	 * @param mixed $thing Anything.
	 * @return bool
	 */
	public static function is_refund( $thing ) {
		return $thing instanceof \WC_Order_Refund || $thing instanceof Fluent_Refund;
	}

	/**
	 * Whether this is an order of either shop.
	 *
	 * @param mixed $thing Anything.
	 * @return bool
	 */
	public static function is_order( $thing ) {
		return $thing instanceof \WC_Order || $thing instanceof Fluent_Order;
	}

	/**
	 * Whether this is a FluentCart order or its id.
	 *
	 * @param mixed $thing Order or id.
	 * @return bool
	 */
	public static function is_fluent( $thing ) {
		return $thing instanceof Fluent_Order || $thing instanceof Fluent_Refund || ( is_string( $thing ) && 0 === strpos( $thing, self::PREFIX ) );
	}

	/**
	 * Whether the user may see FluentCart orders: FluentCart's right "orders/view". FluentCart's widget route
	 * lets "customers/view" alone through for the side column of its order page, so the widgets we add there ask here.
	 *
	 * @return bool
	 */
	public static function may_view_fluent() {
		return class_exists( '\FluentCart\App\Services\Permission\PermissionManager' ) && \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'orders/view' );
	}
}
