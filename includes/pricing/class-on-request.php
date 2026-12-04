<?php
/**
 * Delivery prices to be agreed with the customer.
 *
 * @package Nashenski
 */

namespace Nashenski\Pricing;

use Nashenski\Courier\Fee;

defined( 'ABSPATH' ) || exit;

/**
 * A courier option the courier cannot price (owner, 2026-11-18): the order still goes through
 * with delivery 0 and the shop agrees the price with the customer. A parcel too big for the
 * courier's automatic price (SIZE), a courier that cannot price a delivery abroad (ABROAD). A
 * parcel locker that cannot take the cart (LOCKER) shows why and stops the order instead.
 */
class On_Request {
	/** Rate and shipping line meta: the reason. */
	const META = 'nashenski_on_request';

	const SIZE   = 'size';
	const ABROAD = 'abroad';
	const LOCKER = 'locker';
	/** The courier could not price or carry the parcel, but the shop's own price stands: only the shop is told. */
	const SHOP_PRICE = 'shop_price';

	/**
	 * The text in place of the price.
	 *
	 * @param string $reason SIZE, ABROAD or LOCKER.
	 * @return string
	 */
	public static function short( $reason ) {
		return self::LOCKER === $reason ? __( 'Too big for a parcel locker', 'nashenski-commerce' ) : _x( 'Price to be agreed', 'delivery price', 'nashenski-commerce' );
	}

	/**
	 * What the buyer reads under the option.
	 *
	 * @param string $reason SIZE, ABROAD or LOCKER.
	 * @return string
	 */
	public static function text( $reason ) {
		if ( self::LOCKER === $reason ) {
			return __( 'This order does not fit a parcel locker. Choose an office or address delivery.', 'nashenski-commerce' );
		}

		if ( self::ABROAD === $reason ) {
			return __( 'The shop will contact you by email or phone about the delivery price abroad. Please check that your email and phone are correct.', 'nashenski-commerce' );
		}

		return __( 'The courier needs a custom quote for a parcel of this size. The shop will contact you with the delivery price.', 'nashenski-commerce' );
	}

	/**
	 * A rate made a price-on-request rate: costs 0, with no courier error, free, fixed or courier
	 * price. A price the shop set itself (free delivery or its own fixed price) stands instead: the
	 * buyer keeps it, and a parcel too big is only marked for the shop (SHOP_PRICE).
	 *
	 * @param array  $rate     Rate arguments for add_rate().
	 * @param string $reason   SIZE, ABROAD or LOCKER.
	 * @param bool   $complete Whether the shopper's choice is complete; a LOCKER rate never is.
	 * @return array
	 */
	public static function rate( array $rate, $reason, $complete = false ) {
		$meta = (array) ( $rate['meta_data'] ?? array() );
		// The courier gave no price, so a cost here is the shop's own fixed price.
		$shop = self::LOCKER !== $reason && ( ! empty( $meta['free_shipping'] ) || (float) ( $rate['cost'] ?? 0 ) > 0 );

		unset( $meta['errors'], $meta[ Fee::FEE_META ], $meta[ Fee::PAYER_META ], $meta[ Fee::CURRENCY_META ] );

		if ( self::LOCKER === $reason ) {
			$meta['validated'] = false;
		} elseif ( $complete ) {
			$meta['validated'] = true;
		}

		if ( ! $shop ) {
			unset( $rate['taxes'], $meta['free_shipping'], $meta['nashenski_free_over'] );
			$meta[ self::META ] = $reason;
			$rate['cost']       = 0;
		} elseif ( self::SIZE === $reason ) {
			$meta[ self::META ] = self::SHOP_PRICE;
		}

		$rate['meta_data'] = $meta;

		return $rate;
	}

	/**
	 * The rate of a cart a courier (Econt, Speedy, Pigeon Express) cannot take as it is: packing
	 * limits, weight, size.
	 *
	 * @param \WC_Shipping_Method $method   The courier method: title, delivery_type, cookie_data.
	 * @param string              $reason   SIZE, or LOCKER for a parcel locker.
	 * @param bool                $complete Whether the shopper chose this method and a whole place.
	 * @return array
	 */
	public static function too_big( $method, $reason, $complete ) {
		$meta = array(
			'_nashenski_delivery' => $method->delivery_type,
			'validated'           => false,
			'_nashenski_pickup'   => $method->cookie_data,
		);

		// Abroad the address comes first, as on every rate there.
		if ( ! $complete && method_exists( $method, 'courier_country' ) && 'BG' !== $method->courier_country() ) {
			$meta['address_missing'] = true;
		}

		return self::rate(
			array(
				'label'     => $method->title,
				'meta_data' => $meta,
			),
			$reason,
			$complete
		);
	}

	/**
	 * Whether an order's delivery price is still to be agreed, or the courier could not price or
	 * carry its parcel, so no waybill is made at checkout: the shop checks with the customer or the
	 * courier first.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function in_order( $order ) {
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( $item->get_meta( self::META ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The reason of a quote that still has errors after the public price list: in Bulgaria the list
	 * has no price for the parcel, abroad the courier could not price it. The shopper no longer
	 * reads the courier's words, so the shop finds them in the WooCommerce log (FluentCart's log on a shop without WooCommerce).
	 *
	 * @param string $courier econt, speedy or pigeon.
	 * @param string $country Country the courier prices for.
	 * @param mixed  $errors  The courier's errors.
	 * @return string SIZE or ABROAD.
	 */
	public static function failed( $courier, $country, $errors ) {
		$text = sprintf( '%s could not price a delivery to %s: %s', $courier, $country, wp_json_encode( $errors ) );

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $text, array( 'source' => 'nashenski-commerce' ) );
		} else {
			// A FluentCart-only shop: FluentCart's log.
			\Nashenski\Store\Shop::log( $text );
		}

		return 'BG' === $country ? self::SIZE : self::ABROAD;
	}
}
