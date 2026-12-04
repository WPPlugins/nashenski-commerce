<?php
/**
 * Packs a WooCommerce shipping package into fixed boxes.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the cart rows of a package into packer items and asks APSPacker. A row's product may be a
 * Store\Fluent_Line (a FluentCart cart line, already in kg and cm).
 */
class Locker_Parcel {
	/**
	 * Pack a package into the boxes.
	 *
	 * @param mixed       $package                   WooCommerce shipping package.
	 * @param array       $box_sizes                 Boxes in cm and kg.
	 * @param mixed       $volumetric_weight_divisor Cubic cm per kg, or null.
	 * @param Budget|null $budget                    Work limits.
	 * @return array[] Parcels as APSPacker::pack_items() gives them. Empty when a row has no product.
	 */
	public static function pack_parcel( $package, array $box_sizes, $volumetric_weight_divisor = null, ?Budget $budget = null ): array {
		$items = self::items( $package, $budget );

		return $items ? ( new Locker_Packer( $volumetric_weight_divisor, $budget ) )->pack_items( $items, $box_sizes ) : array();
	}

	/**
	 * Does the whole package go into one box, the largest.
	 *
	 * @param mixed       $package                   WooCommerce shipping package.
	 * @param array       $box_sizes                 Boxes in cm and kg.
	 * @param mixed       $volumetric_weight_divisor Cubic cm per kg, or null.
	 * @param Budget|null $budget                    Work limits.
	 * @return bool
	 */
	public static function fits_largest_box( $package, array $box_sizes, $volumetric_weight_divisor = null, ?Budget $budget = null ): bool {
		$items = self::items( $package, $budget );

		return ! $items || self::is_one_parcel( new Locker_Packer( $volumetric_weight_divisor, $budget ), $items, self::largest( $box_sizes ) );
	}

	/**
	 * Does each product fit the largest box, one unit at a time.
	 * The total weight and the quantities are not judged here.
	 *
	 * @param mixed       $package   WooCommerce shipping package.
	 * @param array       $box_sizes Boxes in cm and kg.
	 * @param Budget|null $budget    Work limits.
	 * @return bool
	 * @throws Limit_Exceeded When a quantity is not finite or a limit is crossed.
	 */
	public static function items_fit_largest_box( $package, array $box_sizes, ?Budget $budget = null ): bool {
		if ( $budget ) {
			$rows = self::rows( $package );
			$budget->check_units( count( $rows ) );
			$budget->spend( count( $rows ) );

			foreach ( $rows as $row ) {
				$quantity = is_array( $row ) ? ( $row['quantity'] ?? 1 ) : 1;
				if ( is_numeric( $quantity ) && ! is_finite( (float) $quantity ) ) {
					throw new Limit_Exceeded( 'Shipping quantity must be finite.' );
				}
			}
		}

		$packer  = new Locker_Packer( null, $budget );
		$largest = self::largest( $box_sizes );

		foreach ( self::items( $package, null, false ) as $item ) {
			$item['quantity'] = 1;
			if ( ! self::is_one_parcel( $packer, array( $item ), $largest ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Do the items pack into exactly one parcel.
	 *
	 * @param Locker_Packer $packer Packer.
	 * @param array[]       $items  Items.
	 * @param array[]       $boxes  Boxes.
	 * @return bool False also when the packer refuses the items or the boxes.
	 * @throws Limit_Exceeded When a limit is crossed.
	 */
	private static function is_one_parcel( Locker_Packer $packer, array $items, array $boxes ): bool {
		try {
			return 1 === count( $packer->pack_items( $items, $boxes ) );
		} catch ( Limit_Exceeded $limit ) {
			throw $limit;
		} catch ( \Throwable $problem ) {
			return false;
		}
	}

	/**
	 * The box with the most volume, as a list of one. Of equal boxes the last one.
	 *
	 * @param array $box_sizes Boxes.
	 * @return array[]
	 */
	private static function largest( array $box_sizes ): array {
		$largest = array();
		$most    = -INF;

		foreach ( $box_sizes as $box ) {
			$volume = (float) ( $box['length'] ?? 0 ) * (float) ( $box['width'] ?? 0 ) * (float) ( $box['height'] ?? 0 );
			if ( $volume >= $most ) {
				$most    = $volume;
				$largest = $box;
			}
		}

		return array( $largest );
	}

	/**
	 * The cart rows of a package.
	 *
	 * @param mixed $package WooCommerce shipping package.
	 * @return array
	 */
	private static function rows( $package ): array {
		$rows = is_array( $package ) ? ( $package['contents'] ?? null ) : null;

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Packer items for the rows of a package, in cm and kg.
	 *
	 * Rows without usable sizes are not items. Their weight rides on the first item, so it
	 * still counts toward the box limit. When no row has sizes, one default package of
	 * 20 x 20 x 20 cm carries all the weight.
	 *
	 * @param mixed       $package WooCommerce shipping package.
	 * @param Budget|null $budget  Work limits.
	 * @param bool        $carry   Add the weight of rows without sizes to the first item.
	 * @return array[] Empty when a row has no product.
	 */
	private static function items( $package, ?Budget $budget, bool $carry = true ): array {
		$rows = self::rows( $package );
		if ( $budget ) {
			$budget->check_units( count( $rows ) );
			$budget->spend( count( $rows ) );
		}

		$unit  = get_option( 'woocommerce_dimension_unit', 'cm' );
		$items = array();
		$loose = 0.0;

		foreach ( $rows as $row ) {
			$product = is_array( $row ) ? ( $row['data'] ?? null ) : null;
			if ( ! is_object( $product ) ) {
				return array();
			}

			$quantity = $row['quantity'] ?? 1;
			$sized    = null !== Box_Size::sides_mm( $product );
			if ( $sized && $budget ) {
				$budget->check_units( '' === $quantity ? 1 : $quantity );
			}

			$weight = $product->get_weight() ? Shop::kg( $product ) : 0.0;
			$count  = 1;
			if ( $quantity ) {
				$count = is_numeric( $quantity ) && is_finite( (float) $quantity ) ? (int) $quantity : 0;
			}

			if ( ! $sized ) {
				$loose += $weight * $count;
				continue;
			}

			$items[] = array(
				'name'     => $product->get_name(),
				'length'   => Shop::cm( $product->get_length(), $product, $unit ),
				'width'    => Shop::cm( $product->get_width(), $product, $unit ),
				'height'   => Shop::cm( $product->get_height(), $product, $unit ),
				'weight'   => $weight,
				'quantity' => $count,
			);
		}

		if ( ! $items ) {
			return array(
				array(
					'name'     => 'Default package',
					'length'   => 20,
					'width'    => 20,
					'height'   => 20,
					'weight'   => $loose > 0 ? $loose : 1,
					'quantity' => 1,
				),
			);
		}

		if ( $carry && $loose > 0 ) {
			// Spread over the units of the first item, so the parcels still add up to the cart weight.
			$items[0]['weight'] += $loose / max( 1, $items[0]['quantity'] );
		}

		return $items;
	}
}
