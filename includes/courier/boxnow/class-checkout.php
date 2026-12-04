<?php
/**
 * BOX NOW at the checkout: the lockers for the picker.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Boxnow;

use Nashenski\Courier\Picker_Lists;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Answers the picker with the BOX NOW lockers of a country that take the cart's biggest item.
 * Guests ask too, so there is no capability check; each handler checks the nonce first
 * (wp_verify_nonce, picker or order screen action).
 */
class Checkout {

	/**
	 * Hooks the lookup.
	 */
	public function __construct() {
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'nashenski_places_lockers_boxnow', array( __CLASS__, 'send_lockers' ) );
		}
	}

	/**
	 * AJAX: the lockers of the requested country for the size of the current cart.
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

		$country = Picker_Lists::field( 'country' );
		$size    = array( 'max_size' => '0' );

		// A shop with both shops has an empty WooCommerce cart at the FluentCart checkout.
		if ( function_exists( 'WC' ) && WC()->cart && ! WC()->cart->is_empty() ) {
			$size = Rates::allowed_locker_size();
		} elseif ( class_exists( \FluentCart\App\Helpers\CartHelper::class ) ) {
			// The FluentCart checkout's cart, never a new one: its lines sized by their shipping package.
			$cart = \FluentCart\App\Helpers\CartHelper::getCart();
			$size = $cart ? self::package_size( \Nashenski\Store\Fluent_Line::package( (array) $cart->cart_data ) ) : $size;
		}

		$found = Places::of( 'lockers' )->locker_list( $size['max_size'] );
		$apms  = array_filter(
			is_array( $found ) ? $found : array(),
			function ( $apm ) use ( $country ) {
				return '' !== $country && is_array( $apm ) && isset( $apm['country'] ) && $country === $apm['country'];
			}
		);

		wp_send_json_success( array( 'apms' => apply_filters( 'nashenski_places_list', array_values( $apms ), 'locker', 'boxnow' ) ) );
	}

	/**
	 * Whether a package needs more than the largest locker (BOX NOW collects cash for one parcel only).
	 * Works on volumes, never per unit.
	 *
	 * @param mixed $package WooCommerce package; its products may be FluentCart lines (Store\Fluent_Line, in cm).
	 * @return bool
	 */
	public static function needs_many_boxes( $package ) {
		$unit     = get_option( 'woocommerce_dimension_unit' );
		$capacity = array_product( Waybill::LOCKERS[3] );
		$filled   = 0;

		foreach ( $package['contents'] ?? array() as $line ) {
			$quantity = $line['quantity'] ?? 1;

			if ( ! is_numeric( $quantity ) || ! is_finite( (float) $quantity ) ) {
				return true;
			}

			if ( $quantity <= 0 ) {
				continue;
			}

			// A side the product does not have counts as the smallest locker's.
			$sides = array( $line['data']->get_height(), $line['data']->get_width(), $line['data']->get_length() );

			foreach ( $sides as $index => $side ) {
				$sides[ $index ] = (float) $side ? Shop::cm( (float) $side, $line['data'], $unit ) : Waybill::LOCKERS[1][ $index ];
			}

			$item    = Waybill::item_box_size( ...$sides );
			$filled += $item['volume'] * ceil( (float) $quantity );

			if ( $item['oversize'] || ! is_finite( $filled ) || max( $item['volume'], $filled ) > $capacity ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The largest locker size the items of a package need, and whether one of them fits no locker.
	 *
	 * @param mixed $package WooCommerce package; its products may be FluentCart lines (Store\Fluent_Line, in cm).
	 * @return array max_size, has_oversize_item.
	 */
	public static function package_size( $package ) {
		$unit   = get_option( 'woocommerce_dimension_unit' );
		$needed = array(
			'max_size'          => '0',
			'has_oversize_item' => false,
		);

		foreach ( (array) ( $package['contents'] ?? array() ) as $line ) {
			$product = $line['data'];
			$item    = Waybill::item_box_size(
				Shop::cm( (float) $product->get_height(), $product, $unit ),
				Shop::cm( (float) $product->get_width(), $product, $unit ),
				Shop::cm( (float) $product->get_length(), $product, $unit )
			);

			$needed['max_size']          = max( $needed['max_size'], $item['size'] );
			$needed['has_oversize_item'] = $needed['has_oversize_item'] || $item['oversize'];
		}

		return $needed;
	}
}
