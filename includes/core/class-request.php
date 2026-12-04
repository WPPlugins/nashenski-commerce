<?php
/**
 * Request readers: a request value is read only after its nonce checks out, and comes back as
 * sanitized text all the way down.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Nonce-checked request values.
 */
class Request {

	/**
	 * The checkout form handed over by "update order review", kept for this request.
	 *
	 * @var array
	 */
	private static $review_form = array();

	/**
	 * Label request fields renamed in 0.22 => their 0.21 names (the compat series reads them too).
	 */
	const OLD_LABEL_FIELDS = array(
		'waybill_order' => array( 'orderId', 'order-id' ),
		'door_street'   => array( 'street' ),
		// Print links of BOX NOW parcels saved in emails or exports before 0.23.6.
		'parcel_id'     => array( 'parcel' ),
	);

	/**
	 * A request value, read only when the nonce in $field is valid for one of $actions. The nonce
	 * check and the read stay together here.
	 *
	 * @param string|null     $key      Request key (null: none, so the fallback).
	 * @param mixed           $fallback What comes back without a valid nonce or value.
	 * @param string          $field    Request key of the nonce.
	 * @param string|string[] $actions  Nonce action or actions.
	 * @return mixed Sanitized text, or the same shape of array.
	 */
	public static function checked( $key, $fallback, $field, $actions ) {
		$nonce = isset( $_REQUEST[ $field ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce itself, checked below.
		$valid = false;
		foreach ( (array) $actions as $action ) {
			if ( wp_verify_nonce( $nonce, $action ) ) {
				$valid = true;
				break;
			}
		}
		if ( ! $valid ) {
			return $fallback;
		}
		if ( null === $key || ! isset( $_REQUEST[ $key ] ) ) {
			return $fallback;
		}

		return map_deep( wp_unslash( $_REQUEST[ $key ] ), 'sanitize_text_field' );
	}

	/**
	 * A value of a courier label request (nonce nashenski_waybill). When the caller expects an
	 * array, anything else comes back as that fallback.
	 *
	 * @param string|null $key      Request key.
	 * @param mixed       $fallback Fallback.
	 * @return mixed
	 */
	public static function label( $key = null, $fallback = '' ) {
		$value = self::checked( $key, $fallback, 'nonce', 'nashenski_waybill' );

		// A field under its 0.21 name, as the AJAX aliases of includes/compat/ still receive it.
		foreach ( $value === $fallback ? self::OLD_LABEL_FIELDS[ $key ] ?? array() : array() as $old ) {
			$value = $value === $fallback ? self::checked( $old, $fallback, 'nonce', 'nashenski_waybill' ) : $value;
		}

		return is_array( $fallback ) && ! is_array( $value ) ? $fallback : $value;
	}

	/**
	 * Ends a label request that lacks what it needs (HTTP 400).
	 */
	public static function incomplete() {
		wp_send_json_error( array( 'message' => __( 'The request is not complete. Reload the page and try again.', 'nashenski-commerce' ) ), 400 );
	}

	/**
	 * The order a label request is about (a FluentCart order's id is fc-{id}); the request ends when there
	 * is none.
	 *
	 * @return \WC_Order|\Nashenski\Store\Fluent_Order
	 */
	public static function label_order() {
		$id    = self::label( 'waybill_order', 0 );
		$order = is_scalar( $id ) ? \Nashenski\Store\Orders::get( \Nashenski\Store\Orders::from_request( $id ) ) : false;
		if ( ! \Nashenski\Store\Orders::is_order( $order ) ) {
			self::incomplete();
		}

		return $order;
	}

	/**
	 * A text value of a checkout picker request (nonce of the pickers or of the label box).
	 *
	 * @param string $key      Request key.
	 * @param mixed  $fallback Fallback, also for an array value.
	 * @return mixed
	 */
	public static function picker( $key, $fallback = '' ) {
		$value = self::checked( $key, $fallback, 'nonce', array( 'nashenski_pickers', 'nashenski_waybill' ) );

		return is_array( $value ) ? $fallback : $value;
	}

	/**
	 * A text value of the classic checkout form, checked against WooCommerce's checkout nonce.
	 *
	 * @param string $key      Request key.
	 * @param mixed  $fallback Fallback, also for an array value.
	 * @return mixed
	 */
	public static function checkout( $key, $fallback = '' ) {
		$value = self::checked( $key, $fallback, 'woocommerce-process-checkout-nonce', 'woocommerce-process_checkout' );

		return is_array( $value ) ? $fallback : $value;
	}

	/**
	 * Adds the notice nonce to an address the plugin redirects to.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	public static function notice_url( $url ) {
		return add_query_arg( '_nashenski_notice', wp_create_nonce( 'nashenski_notice' ), $url );
	}

	/**
	 * A notice value from the address bar, read only with a valid notice nonce. Never changes data.
	 *
	 * @param string $key      Query key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public static function notice_arg( $key, $fallback = '' ) {
		if ( ! isset( $_GET['_nashenski_notice'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_notice'] ) ), 'nashenski_notice' ) ) {
			return $fallback;
		}
		if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
			return $fallback;
		}

		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	/**
	 * The named fields of the classic checkout form of "update order review". A form text replaces
	 * the kept one; each value is sanitized after decoding, so percent-encoded letters survive.
	 *
	 * @param array       $keys Field names.
	 * @param string|null $form Form text to keep, or null to read the kept one.
	 * @return array
	 */
	public static function review_form( array $keys, $form = null ) {
		if ( is_string( $form ) ) {
			parse_str( $form, $fields );
			self::$review_form = map_deep( $fields, 'sanitize_text_field' );
		}

		return array_intersect_key( self::$review_form, array_flip( $keys ) );
	}

	/**
	 * Keeps the classic checkout form WooCommerce hands to "update order review".
	 *
	 * @param mixed $form Form text.
	 */
	public static function keep_review_form( $form ) {
		self::review_form( array(), is_string( $form ) ? $form : '' );
	}
}
