<?php
/**
 * Packs items into fixed boxes.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * Splits items over the smallest boxes that hold them, by size and weight.
 * Sizes are cm, weights are kg.
 */
class Locker_Packer {
	/**
	 * Work charged per unit of a set for one box test: six ways to stand, three moves each.
	 */
	const WORK_PER_UNIT = 18;

	const SIDES = array(
		'length' => array( 'length', 'l', 'L', 'depth' ),
		'width'  => array( 'width', 'w', 'W' ),
		'height' => array( 'height', 'h', 'H' ),
	);

	/**
	 * Volumetric weight divisor, 0 when off.
	 *
	 * @var float
	 */
	private $divisor;

	/**
	 * Work limits, or null for none.
	 *
	 * @var Budget|null
	 */
	private $budget;

	/**
	 * Set up the packer.
	 *
	 * @param mixed       $volumetric_weight_divisor Cubic cm per kg. Anything not above zero turns it off.
	 * @param Budget|null $budget                    Work limits.
	 */
	public function __construct( $volumetric_weight_divisor = null, ?Budget $budget = null ) {
		$this->divisor = is_numeric( $volumetric_weight_divisor ) && $volumetric_weight_divisor > 0 ? (float) $volumetric_weight_divisor : 0.0;
		$this->budget  = $budget;
	}

	/**
	 * Pack the products.
	 *
	 * @param array $products  Products: sizes, weight, quantity, name.
	 * @param array $box_sizes Boxes: sizes, max weight, name.
	 * @return array[] Parcels, each with box, weight, products, placements and fill_rate.
	 * @throws \InvalidArgumentException When a product or a box is not usable.
	 * @throws \RuntimeException When one item fits no box.
	 */
	public function pack_items( array $products, array $box_sizes ): array {
		$units = $this->units( $products );
		if ( ! $units ) {
			return array();
		}

		$boxes = array();
		foreach ( $box_sizes as $key => $box ) {
			$boxes[] = self::box( $key, $box );
		}
		if ( ! $boxes ) {
			throw new \InvalidArgumentException( 'Box sizes list cannot be empty.' );
		}

		// Smallest first. PHP sorts are stable, so equal ones keep their input order.
		usort(
			$units,
			function ( $a, $b ) {
				return array( $a['volume'], $a['longest'] ) <=> array( $b['volume'], $b['longest'] );
			}
		);
		usort(
			$boxes,
			function ( $a, $b ) {
				return array( $a['volume'], $a['longest'], $a['max_weight'] ) <=> array( $b['volume'], $b['longest'], $b['max_weight'] );
			}
		);

		$parcels = array();
		$open    = null;

		foreach ( $units as $unit ) {
			$grown = $this->grow( $open, $unit, $boxes );
			if ( null === $grown && null !== $open ) {
				$parcels[] = self::parcel( $open, $boxes );
				$grown     = $this->grow( null, $unit, $boxes );
			}
			if ( null === $grown ) {
				throw new \RuntimeException( esc_html( sprintf( 'Product "%s" does not fit in any of the available boxes.', $unit['item']['name'] ) ) );
			}
			$open = $grown;
		}

		$parcels[] = self::parcel( $open, $boxes );

		return $parcels;
	}

	/**
	 * Add a unit to the open parcel, in its box or the next larger one that takes the whole set.
	 *
	 * @param array|null $open  The open parcel, null to start one.
	 * @param array      $unit  The unit to add.
	 * @param array[]    $boxes Boxes, smallest first.
	 * @return array|null The parcel with the unit in it, or null when no box takes it.
	 */
	private function grow( ?array $open, array $unit, array $boxes ): ?array {
		$set    = $open ? $open['units'] : array();
		$set[]  = $unit;
		$volume = ( $open ? $open['volume'] : 0.0 ) + $unit['volume'];
		$load   = ( $open ? $open['load'] : 0.0 ) + $unit['load'];
		$count  = count( $boxes );

		for ( $at = $open ? $open['at'] : 0; $at < $count; $at++ ) {
			$box = $boxes[ $at ];

			// Charged as a full layout of the set, so the limit does not depend on the shortcut below.
			if ( $this->budget ) {
				$this->budget->spend( self::WORK_PER_UNIT * count( $set ) );
			}
			if ( $volume > $box['volume'] || $load > $box['max_weight'] ) {
				continue;
			}

			if ( $open && $at === $open['at'] ) {
				// Same box: the units already placed stay, only the new one is added.
				$layout = clone $open['layout'];
				$fits   = $layout->place( $unit['turns'] );
			} else {
				$layout = new Shelf_Layout( $box['length'], $box['width'], $box['height'] );
				$fits   = true;
				foreach ( $set as $member ) {
					if ( ! $layout->place( $member['turns'] ) ) {
						$fits = false;
						break;
					}
				}
			}

			if ( $fits ) {
				return array(
					'units'  => $set,
					'volume' => $volume,
					'load'   => $load,
					'at'     => $at,
					'layout' => $layout,
				);
			}
		}

		return null;
	}

	/**
	 * The result row of a finished parcel.
	 *
	 * @param array   $open  The parcel.
	 * @param array[] $boxes Boxes, smallest first.
	 * @return array
	 */
	private static function parcel( array $open, array $boxes ): array {
		$box        = $boxes[ $open['at'] ];
		$products   = array_column( $open['units'], 'item' );
		$placements = array();

		foreach ( $open['layout']->placed() as $index => $place ) {
			$item         = $products[ $index ];
			$placements[] = array(
				'name'           => $item['name'],
				'source_index'   => $item['source_index'],
				'quantity_index' => $item['quantity_index'],
				'weight'         => $item['weight'],
				'dimensions'     => array_combine( array( 'length', 'width', 'height' ), $place['dims'] ),
				'origin'         => array_combine( array( 'x', 'y', 'z' ), array_map( 'floatval', $place['origin'] ) ),
				'shelf_index'    => $place['shelf'],
				'row_index'      => $place['row'],
			);
		}

		return array(
			'box'        => array_intersect_key( $box, array_flip( array( 'name', 'index', 'length', 'width', 'height', 'max_weight' ) ) ),
			'weight'     => (float) array_sum( array_column( $products, 'weight' ) ),
			'products'   => $products,
			'placements' => $placements,
			'fill_rate'  => $open['volume'] / $box['volume'],
		);
	}

	/**
	 * Read the products into single units.
	 *
	 * @param array $products Products.
	 * @return array[] Units, in input order.
	 * @throws \InvalidArgumentException When a product is not usable.
	 */
	private function units( array $products ): array {
		$units = array();

		foreach ( $products as $key => $product ) {
			$label = 'Product #' . $key;
			$count = $this->quantity( self::find( $product, array( 'quantity', 'qty' ) ) );
			$part  = self::size_part( $product );
			$sides = self::sides( $part, $label );
			$found = self::filled( self::find( $product, array( 'weight', 'kg' ) ) ) ?? self::find( $part, array( 'weight', 'kg' ) );
			$kg    = $found[0] ?? null;

			if ( null === $kg || '' === $kg ) {
				$kg = 0;
			} elseif ( ! is_numeric( $kg ) || $kg < 0 ) {
				throw new \InvalidArgumentException( esc_html( $label . ' has invalid weight.' ) );
			}

			if ( $this->budget ) {
				$this->budget->check_units( count( $units ) + $count );
				$this->budget->spend( $count );
			}

			$volume = $sides['length'] * $sides['width'] * $sides['height'];
			$unit   = array(
				'item'    => array(
					'name'           => self::name( $product, $label ),
					'source_index'   => (int) $key,
					'quantity_index' => 0,
					'weight'         => (float) $kg,
				) + $sides,
				'volume'  => $volume,
				'longest' => max( $sides ),
				'load'    => $this->divisor > 0 ? max( (float) $kg, $volume / $this->divisor ) : (float) $kg,
				'turns'   => self::turns( $sides['length'], $sides['width'], $sides['height'] ),
			);

			for ( $number = 1; $number <= $count; $number++ ) {
				$unit['item']['quantity_index'] = $number;
				$units[]                        = $unit;
			}
		}

		return $units;
	}

	/**
	 * How many units a quantity field means.
	 *
	 * @param array|null $found The field as find() gave it.
	 * @return int
	 * @throws \InvalidArgumentException When it is not a positive number.
	 */
	private function quantity( ?array $found ): int {
		$raw = $found[0] ?? null;
		if ( null === $raw || '' === $raw ) {
			return 1;
		}

		if ( $this->budget ) {
			$this->budget->check_units( $raw );
		}

		// A float past the int range would not survive the cast.
		$count = is_numeric( $raw ) && ( is_int( $raw ) || abs( (float) $raw ) < PHP_INT_MAX ) ? (int) $raw : 0;
		if ( $count <= 0 ) {
			throw new \InvalidArgumentException( 'Product quantity must be a positive number.' );
		}

		return $count;
	}

	/**
	 * Read one box.
	 *
	 * @param int|string   $key Its key in the input.
	 * @param array|object $box The box.
	 * @return array
	 * @throws \InvalidArgumentException When a side or the max weight is not usable.
	 */
	private static function box( $key, $box ): array {
		$label = 'Box #' . $key;
		$part  = self::size_part( $box );
		$sides = self::sides( $part, $label );
		$keys  = array( 'max_weight', 'maxWeight', 'max_weight_kg', 'maxWeightKg', 'weight', 'kg' );
		$found = self::filled( self::find( $box, $keys ) ) ?? self::find( $part, $keys );
		$limit = $found[0] ?? null;

		if ( ! is_numeric( $limit ) || $limit <= 0 ) {
			throw new \InvalidArgumentException( esc_html( $label . ' has invalid max weight.' ) );
		}

		return array(
			'name'       => self::name( $box, $label ),
			'index'      => (int) $key,
			'max_weight' => (float) $limit,
			'volume'     => $sides['length'] * $sides['width'] * $sides['height'],
			'longest'    => max( $sides ),
		) + $sides;
	}

	/**
	 * The part of an item that holds its sides.
	 *
	 * @param mixed $item Product or box.
	 * @return mixed
	 */
	private static function size_part( $item ) {
		$found = self::find( $item, array( 'size', 'dimensions' ) );

		return null !== ( $found[0] ?? null ) ? $found[0] : $item;
	}

	/**
	 * A found value only when it holds something, so an empty field falls back to the nested size entry.
	 *
	 * @param array|null $found What find() gave.
	 * @return array|null
	 */
	private static function filled( $found ) {
		return null === ( $found[0] ?? null ) || '' === $found[0] ? null : $found;
	}

	/**
	 * Read the three sides as floats.
	 *
	 * @param mixed  $part  Where the sides are.
	 * @param string $label Name for the error.
	 * @return float[] Keys length, width, height.
	 * @throws \InvalidArgumentException When a side is not a number above zero.
	 */
	private static function sides( $part, string $label ): array {
		$sides = array();

		foreach ( self::SIDES as $side => $keys ) {
			$value = self::find( $part, $keys )[0] ?? null;
			if ( ! is_numeric( $value ) || $value <= 0 ) {
				throw new \InvalidArgumentException( esc_html( "$label has invalid $side." ) );
			}
			$sides[ $side ] = (float) $value;
		}

		return $sides;
	}

	/**
	 * The name of a product or a box.
	 *
	 * @param mixed  $item     Product or box.
	 * @param string $fallback Used when it has no name.
	 * @return string
	 */
	private static function name( $item, string $fallback ): string {
		$name = self::find( $item, array( 'name', 'id', 'label' ) )[0] ?? null;

		return null === $name || '' === $name ? $fallback : (string) $name;
	}

	/**
	 * First of the keys an item has.
	 * An array key counts when it exists, an object property only when it is not null.
	 *
	 * @param mixed    $item Array or object.
	 * @param string[] $keys Keys to try, in order.
	 * @return array|null The value in a one item list, or null when no key is there.
	 */
	private static function find( $item, array $keys ): ?array {
		$listed = is_array( $item );
		foreach ( $keys as $key ) {
			$there = $listed ? array_key_exists( $key, $item ) : is_object( $item ) && isset( $item->$key );
			if ( $there ) {
				return array( $listed ? $item[ $key ] : $item->$key );
			}
		}

		return null;
	}

	/**
	 * The six ways a unit can stand. The box itself is never turned.
	 *
	 * @param float $l Length.
	 * @param float $w Width.
	 * @param float $h Height.
	 * @return array[] Lists of x, y, z.
	 */
	private static function turns( float $l, float $w, float $h ): array {
		return array(
			array( $l, $w, $h ),
			array( $l, $h, $w ),
			array( $w, $l, $h ),
			array( $w, $h, $l ),
			array( $h, $l, $w ),
			array( $h, $w, $l ),
		);
	}
}
