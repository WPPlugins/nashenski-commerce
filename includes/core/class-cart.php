<?php
/**
 * Cart and checkout values the shipping methods read: package total, chosen rate, picker cookie,
 * and the label saved with the order.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

use Nashenski\Courier\Fee;
use Nashenski\Courier\Pigeon\Payment;

defined( 'ABSPATH' ) || exit;

/**
 * Cart and checkout helpers.
 */
class Cart {

	/**
	 * Whether a valid coupon in the cart gives free shipping.
	 *
	 * @return bool
	 */
	public static function free_shipping_coupon() {
		return array() !== array_filter( WC()->cart->get_coupons(), fn( $coupon ) => $coupon->is_valid() && $coupon->get_free_shipping() );
	}

	/**
	 * Works out the cart fees and their taxes now, so the fee totals exist before the cart totals
	 * do. A call made while it runs (a fee callback asking for the package total) returns at once.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function settle_fees( \WC_Cart $cart ) {
		static $busy = false;
		if ( $busy ) {
			return;
		}
		$busy = true;
		try {
			$cart->fees_api()->remove_all_fees();
			$cart->calculate_fees();
			$fees = $cart->get_fees();
			foreach ( $fees as $fee ) {
				$fee->tax_data = self::fee_taxes( $fee, $cart->get_customer() );
				$fee->total    = wc_format_decimal( (float) $fee->amount );
				$fee->tax      = wc_format_decimal( array_sum( $fee->tax_data ) );
			}
			$merged = array();
			foreach ( array_column( $fees, 'tax_data' ) as $taxes ) {
				$merged = wc_array_merge_recursive_numeric( $merged, $taxes );
			}
			$cart->set_fee_total( (float) array_sum( array_map( 'floatval', array_column( $fees, 'amount' ) ) ) );
			$cart->set_fee_tax( (float) array_sum( array_map( 'array_sum', array_column( $fees, 'tax_data' ) ) ) );
			$cart->set_fee_taxes( $merged );
		} finally {
			$busy = false;
		}
	}

	/**
	 * The cart total the delivery prices see: contents with tax, plus fees with tax unless a filter
	 * leaves them out.
	 *
	 * @return mixed A decimal text, or what the filter returns.
	 */
	public static function package_total() {
		$cart  = WC()->cart;
		$total = (float) $cart->get_cart_contents_total() + (float) $cart->get_cart_contents_tax();
		if ( apply_filters( 'nashenski_rate_basket_with_fees', true ) ) {
			self::settle_fees( $cart );
			$total += (float) $cart->get_fee_total() + (float) $cart->get_fee_tax();
		}

		return apply_filters( 'nashenski_rate_basket_total', wc_format_decimal( $total, wc_get_price_decimals() ) );
	}

	/**
	 * The chosen rate of a package: from the session, else from the packages WooCommerce built
	 * (the session copy can be cleared while the checkout is validated).
	 *
	 * @param mixed  $key     Package key.
	 * @param string $rate_id Rate id.
	 * @return \WC_Shipping_Rate|null
	 */
	public static function chosen_rate( $key, $rate_id ) {
		$session = WC()->session;
		$rate    = $session ? ( $session->get( 'shipping_for_package_' . $key )['rates'][ $rate_id ] ?? null ) : null;

		return $rate ?? WC()->shipping()->get_packages()[ $key ]['rates'][ $rate_id ] ?? null;
	}

	/**
	 * The office, locker or address a checkout picker saved in its cookie, or '' when there is none.
	 * The picker writes <, > and % as JSON escapes, so the text is sanitized before it is decoded.
	 *
	 * @param string $name Cookie name.
	 * @return array|string
	 */
	public static function picker_cookie( $name ) {
		$json   = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		$choice = json_decode( $json, true );

		return is_array( $choice ) ? map_deep( $choice, 'sanitize_text_field' ) : '';
	}

	/**
	 * After checkout: saves the courier label the checkout prepared, and the picker's choice, on the
	 * order's first delivery line of that courier.
	 *
	 * @param int    $order_id Order id.
	 * @param string $courier  Courier slug.
	 */
	public static function keep_checkout_label( $order_id, $courier ) {
		$order = wc_get_order( $order_id );
		$lines = array_filter( $order->get_items( 'shipping' ), fn( $line ) => 'nashenski_' . $courier === $line->get_method_id() );
		$line  = reset( $lines );
		if ( ! $line ) {
			return;
		}
		$label = WC()->session->get( 'nashenski_waybill_draft_' . $courier );
		if ( 'speedy' === $courier && isset( $label['service']['additionalServices']['cod']['amount'] ) && $line->get_meta( Fee::PAYER_META ) ) {
			// A delivery the shop collects is part of the cash on delivery amount.
			$label['service']['additionalServices']['cod']['amount'] = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		}
		if ( $label ) {
			$order->update_meta_data( '_nashenski_waybill_' . $courier, self::label_filter( $courier, $label, $order ) );
			WC()->session->__unset( 'nashenski_waybill_draft_' . $courier );
		}
		$picked = $line->get_meta( '_nashenski_pickup' );
		if ( $picked ) {
			$order->update_meta_data( '_nashenski_pickup_' . $courier, 'pigeon' === $courier ? Payment::cookie( $picked ) : $picked );
		}
		$order->save();
	}

	/**
	 * The taxes of one fee: none with taxes off, for a VAT exempt customer, or for a fee that is
	 * not taxable or not above zero.
	 *
	 * @param object $fee      Fee.
	 * @param mixed  $customer Customer.
	 * @return array Rate id => amount.
	 */
	private static function fee_taxes( $fee, $customer ) {
		$amount = (float) $fee->amount;
		if ( ! wc_tax_enabled() || ( $customer && $customer->get_is_vat_exempt() ) || ! $fee->taxable || $amount <= 0 ) {
			return array();
		}

		return array_map( 'wc_round_tax_total', \WC_Tax::calc_tax( $amount, \WC_Tax::get_rates( $fee->tax_class, $customer ), false ) );
	}

	/**
	 * The courier's public filter on a label about to be saved at checkout.
	 *
	 * @param string $courier Courier slug.
	 * @param array  $label   Label.
	 * @param mixed  $order   Order.
	 * @return mixed
	 */
	private static function label_filter( $courier, $label, $order ) {
		return in_array( $courier, Commerce::COURIERS, true ) ? apply_filters( 'nashenski_waybill_draft', $label, $order, $courier ) : $label;
	}
}
