<?php
/**
 * The delivery price both shops charge without asking the courier.
 *
 * @package Nashenski
 */

namespace Nashenski\Pricing;

use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One pricing rule for WooCommerce and FluentCart: the courier's public price list (Econt, Speedy,
 * Pigeon Express) or the shop's BOX NOW price table, free delivery at or over a total, and the name of
 * each delivery. The WooCommerce methods use it beside the courier's live price; the FluentCart
 * carriers (Courier\Fluent_Carrier) price every rate with it. It reads no cart: callers give the
 * weight and the goods.
 */
class Delivery_Price {
	/**
	 * Courier => delivery type the shop offers => the courier's own name for it (the WooCommerce
	 * method setting); BOX NOW delivers to its lockers only.
	 */
	const TYPES = array(
		'econt'  => array(
			'office'  => 'office',
			'locker'  => 'automat',
			'address' => 'address',
		),
		'speedy' => array(
			'office'  => 'office',
			'locker'  => 'automat',
			'address' => 'address',
		),
		'boxnow' => array( 'locker' => '' ),
		'pigeon' => array(
			'office'  => 'office',
			'locker'  => 'locker',
			'address' => 'address',
		),
	);

	/**
	 * Countries outside Bulgaria a courier ships to with "Ship abroad" (the WooCommerce methods and the
	 * FluentCart carriers, filter nashenski_rate_countries); only the courier prices them.
	 */
	const ABROAD = array(
		'econt'  => array( 'RO', 'GR' ),
		'speedy' => array( 'RO', 'GR', 'CY', 'HU', 'CZ', 'HR', 'PL', 'SK', 'SI' ),
	);

	/** Heaviest cart a BOX NOW locker takes, kg. */
	const BOXNOW_MAX_KG = 20;

	/** A BOX NOW band with an empty upper end stops here: weight in kg, total as an amount. */
	private const OPEN_KG    = 20;
	private const OPEN_TOTAL = 999999;

	/**
	 * "Econt to an office": the courier and the delivery type (office, address, or any locker type).
	 *
	 * @param string $courier Courier slug.
	 * @param string $type    Delivery type.
	 * @return string
	 */
	public static function title( $courier, $type ) {
		if ( 'office' === $type ) {
			/* translators: %s: courier name */
			$format = __( '%s to an office', 'nashenski-commerce' );
		} elseif ( 'address' === $type ) {
			/* translators: %s: courier name */
			$format = __( '%s to an address', 'nashenski-commerce' );
		} else {
			/* translators: %s: courier name */
			$format = __( '%s to a parcel locker', 'nashenski-commerce' );
		}

		return sprintf( $format, \Nashenski\Core\Lists::couriers()[ $courier ] ?? $courier );
	}

	/**
	 * Whether the goods are at or over an amount above zero (free delivery over a total, BOX NOW hidden
	 * over a total). An empty, zero or text amount is never reached.
	 *
	 * @param mixed $amount The amount as saved.
	 * @param mixed $goods  Goods with VAT, or a callable that gives them: WooCommerce's cart total works
	 *                      out the fees, so it is asked only when there is an amount.
	 * @return bool
	 */
	public static function reached( $amount, $goods ) {
		return is_numeric( $amount ) && (float) $amount > 0 && (float) self::value( $goods ) >= (float) $amount;
	}

	/**
	 * The price of the first saved band of the shop's BOX NOW price table that holds the cart.
	 *
	 * @param string $type  Table: from_to_kg, from_to_order_total or from_to_kg_and_order_total.
	 * @param mixed  $kg    Weight in kg, or a callable that gives it (asked only when the table has weights).
	 * @param mixed  $goods Goods with VAT, or a callable that gives them (asked only when the table has totals).
	 * @return array|null price (as saved, may be empty) and ends (the band's set upper ends: value, is kg),
	 *                    or null when no band holds the cart.
	 */
	public static function boxnow_band( $type, $kg, $goods ) {
		// The row keys and the open end of the weight and of the total a table reads.
		$weight = array( 'from', 'to', self::OPEN_KG );
		$total  = array( 'from', 'to', self::OPEN_TOTAL );

		if ( 'from_to_kg' === $type ) {
			$saved = Settings::get( 'courier_boxnow', 'prices_by_kg' );
			$total = null;
		} elseif ( 'from_to_order_total' === $type ) {
			$saved  = Settings::get( 'courier_boxnow', 'prices_by_total' );
			$weight = null;
		} elseif ( 'from_to_kg_and_order_total' === $type ) {
			$saved = Settings::get( 'courier_boxnow', 'prices_by_kg_and_total' );
			$total = array( 'from_price', 'to_price', self::OPEN_TOTAL );
		} else {
			return null;
		}

		$rows = json_decode( (string) $saved, true );
		$axes = array();

		if ( $weight ) {
			$axes[] = array_merge( $weight, array( self::value( $kg ), true ) );
		}

		if ( $total ) {
			$axes[] = array_merge( $total, array( self::value( $goods ), false ) );
		}

		foreach ( is_array( $rows ) ? array_filter( $rows ) : array() as $row ) {
			$ends = array();

			foreach ( $axes as list( $from, $to, $open, $value, $is_kg ) ) {
				// The lower end counts, the upper end does not; an empty end is 0 or the open value.
				$low  = empty( $row[ $from ] ) ? 0 : $row[ $from ];
				$high = empty( $row[ $to ] ) ? $open : $row[ $to ];

				if ( $low > $value || $high <= $value ) {
					continue 2;
				}

				if ( ! empty( $row[ $to ] ) ) {
					$ends[] = array( $row[ $to ], $is_kg );
				}
			}

			return array(
				'price' => $row['price'] ?? null,
				'ends'  => $ends,
			);
		}

		return null;
	}

	/**
	 * A delivery in Bulgaria priced without the courier, as the WooCommerce methods price it there:
	 * none when BOX NOW is hidden over a total or its lockers cannot take the weight; free at or over the
	 * courier's free shipping total; else the public price list or the BOX NOW table.
	 *
	 * @param string $courier       Courier slug.
	 * @param string $delivery_type The courier's delivery type (Delivery_Price::TYPES values).
	 * @param float  $kg            Parcel weight in kg.
	 * @param float  $goods         Goods with VAT.
	 * @return float|int|string|null Price with VAT, 0 when free, null when there is no price.
	 */
	public static function price( $courier, $delivery_type, $kg, $goods ) {
		$boxnow = 'boxnow' === $courier;

		if ( $boxnow && ( $kg > self::BOXNOW_MAX_KG || self::reached( Settings::get( 'courier_boxnow', 'hide_over_total' ), $goods ) ) ) {
			return null;
		}

		if ( self::reached( Settings::courier( $courier, 'free_over' ), $goods ) ) {
			return 0;
		}

		if ( ! $boxnow ) {
			return Public_Price::calculate( $courier, Public_Price::kind( $delivery_type ), $kg );
		}

		$price = self::boxnow_band( Settings::get( 'courier_boxnow', 'pricing' ), $kg, $goods )['price'] ?? null;

		// An empty, text or negative price is never a free delivery.
		return is_numeric( $price ) && $price >= 0 ? $price : null;
	}

	/**
	 * A value, or what a callable gives.
	 *
	 * @param mixed $value Value or callable.
	 * @return mixed
	 */
	private static function value( $value ) {
		return is_callable( $value ) ? $value() : $value;
	}
}
