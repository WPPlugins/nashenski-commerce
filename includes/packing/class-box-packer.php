<?php
/**
 * Finds the smallest carton around a set of units.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * Tries a plain grid (equal units) and shelf layouts on a list of base
 * rectangles, and keeps the carton with the least volume. Sizes are whole mm.
 */
class Box_Packer {
	/**
	 * Work charged per unit for one base: six ways to stand, three moves each.
	 */
	const WORK_PER_UNIT = 18;

	/**
	 * Base shapes tried, as length to width.
	 */
	const RATIOS = array( 1, 4 / 3, 3 / 2, 16 / 10, 2, 5 / 3, 3, 16 / 9 );

	/**
	 * Work limits, or null for none.
	 *
	 * @var Budget|null
	 */
	private $budget;

	/**
	 * Set up the packer.
	 *
	 * @param Budget|null $budget Work limits.
	 */
	public function __construct( ?Budget $budget = null ) {
		$this->budget = $budget;
	}

	/**
	 * Find the smallest carton that holds the units.
	 *
	 * @param Item[] $products One entry per unit.
	 * @param array  $cartons  Optional: one carton or a list of cartons the result must fit in.
	 * @return Outcome
	 * @throws \InvalidArgumentException When there are no units.
	 * @throws \RuntimeException When nothing fits.
	 */
	public function pick_box( array $products, array $cartons = array() ): Outcome {
		$count = count( $products );
		if ( $this->budget ) {
			$this->budget->check_units( $count );
			$this->budget->spend( $count );
		}
		if ( ! $count ) {
			throw new \InvalidArgumentException( 'Products list cannot be empty.' );
		}

		$limits = self::limits( $cartons );
		$best   = $this->grid( $products, $limits );
		$bases  = $this->bases( $products, $limits );

		// Longest units first; equal ones keep their order.
		usort(
			$products,
			function ( $a, $b ) {
				return max( $b->box->length, $b->box->width, $b->box->height ) <=> max( $a->box->length, $a->box->width, $a->box->height );
			}
		);
		$turns = array();
		foreach ( $products as $product ) {
			$turns[] = $product->box->rotations();
		}

		foreach ( $bases as $base ) {
			$this->spend( self::WORK_PER_UNIT * $count );

			$layout = new Shelf_Layout( $base[0], $base[1] );
			foreach ( $turns as $unit_turns ) {
				if ( ! $layout->place( $unit_turns ) ) {
					continue 2;
				}
			}

			$sides = array( $base[0], $base[1], $layout->height() );
			if ( ! self::fits( $sides, $limits ) ) {
				continue;
			}

			// Less volume wins, then a lower carton, then a shorter one.
			$rank = array( $sides[0] * $sides[1] * $sides[2], $sides[2], $sides[0] );
			if ( null === $best || $rank < array( $best['volume'], $best['sides'][2], $best['sides'][0] ) ) {
				$best = array(
					'sides'  => $sides,
					'volume' => $rank[0],
					'layout' => $layout,
				);
			}
		}

		if ( null === $best ) {
			throw new \RuntimeException( $limits ? 'Failed to pack inside the supplied carton size.' : 'Failed to pack with generated candidates. Try increasing slack or check items.' );
		}

		$placements = array();
		foreach ( isset( $best['layout'] ) ? $best['layout']->placed() : array() as $index => $place ) {
			$placements[] = new Slot( $products[ $index ]->name, $place['dims'], $place['origin'], $place['shelf'], $place['row'] );
		}

		$filled = 0;
		foreach ( $products as $product ) {
			$filled += $product->box->cubic();
		}

		return new Outcome( $best['sides'][0], $best['sides'][1], $best['sides'][2], $placements, $filled / $best['volume'] );
	}

	/**
	 * Equal units in a plain grid: columns by rows by layers.
	 *
	 * @param Item[]  $products Units.
	 * @param array[] $limits   Cartons the result must fit in.
	 * @return array|null The best grid carton, or null when the units differ or none fits.
	 */
	private function grid( array $products, array $limits ): ?array {
		$shapes = array_unique( array_map( self::ascending( ... ), array_column( $products, 'box' ) ), SORT_REGULAR );
		$winner = null;

		foreach ( 1 === count( $shapes ) ? self::stacks( $products[0]->box, count( $products ) ) : array() as $sides ) {
			$this->spend( 1 );

			// Less volume wins, then a shorter longest side, then a shorter shortest side.
			$rank = array( array_product( $sides ), $sides[0], $sides[2] );
			if ( self::fits( $sides, $limits ) && ( ! $winner || $rank < $winner['rank'] ) ) {
				$winner = array(
					'sides'  => $sides,
					'volume' => $rank[0],
					'rank'   => $rank,
				);
			}
		}

		return $winner;
	}

	/**
	 * Every plain grid of equal units: per way to stand, then columns, then rows.
	 *
	 * @param Box_Size $size  One unit.
	 * @param int      $count Units.
	 * @return \Generator Carton sides, longest first.
	 */
	private static function stacks( Box_Size $size, int $count ): \Generator {
		foreach ( array_unique( $size->rotations(), SORT_REGULAR ) as list( $x, $y, $z ) ) {
			foreach ( range( 1, $count ) as $columns ) {
				foreach ( range( 1, (int) ceil( $count / $columns ) ) as $rows ) {
					$sides = array( $columns * $x, $rows * $y, (int) ceil( $count / ( $columns * $rows ) ) * $z );
					rsort( $sides );
					yield $sides;
				}
			}
		}
	}

	/**
	 * The base rectangles to try, longer side first, each one once.
	 *
	 * A table of rules: each row gives pairs of sides and the slack factors tried on every pair,
	 * plain first. The rows run in their pinned order and a repeat still charges its work.
	 *
	 * @param Item[]  $products Units.
	 * @param array[] $limits   Cartons the result must fit in.
	 * @return array[] Pairs of length and width.
	 */
	private function bases( array $products, array $limits ): array {
		$sizes = array_column( $products, 'box' );
		$area  = array_sum( array_map( fn ( Box_Size $size ) => $size->smallest_face(), $sizes ) );
		$reach = max( array_map( fn ( Box_Size $size ) => $size->base_side_bound(), $sizes ) );
		$turns = array_merge( ...array_map( fn ( Box_Size $size ) => $size->rotations(), $sizes ) );

		// The units' area in each shape (length to width), grown to the reach when it falls short.
		$shaped = function ( array $shapes ) use ( $area, $reach ) {
			foreach ( $shapes as $shape ) {
				$width  = ceil( sqrt( $area / $shape ) );
				$length = ceil( $shape * $width );
				$grow   = max( $length, $width ) < $reach ? $reach / max( $length, $width ) : 1;
				yield array( ceil( $length * $grow ), ceil( $width * $grow ) );
			}
		};

		// One to all units in a line along each distinct face, the base holding the units' area.
		$strips = function () use ( $turns, $area, $sizes ) {
			foreach ( array_unique( array_map( fn ( array $turn ) => array_slice( $turn, 0, 2 ), $turns ), SORT_REGULAR ) as $face ) {
				foreach ( range( 1, count( $sizes ) ) as $line ) {
					yield array( $face[0] * $line, ceil( $area / ( $face[0] * $line ) ) );
				}
			}
		};

		// Each carton's three faces.
		$walls = function () use ( $limits ) {
			foreach ( $limits as $limit ) {
				foreach ( array( array( 0, 1 ), array( 0, 2 ), array( 1, 2 ) ) as list( $one, $two ) ) {
					yield array( $limit[ $one ], $limit[ $two ] );
				}
			}
		};

		$rules = array(
			// Common shapes and their inverses, plain and with 10% slack.
			array( $shaped( array_merge( ...array_map( fn ( $ratio ) => array( $ratio, 1 / $ratio ), self::RATIOS ) ) ), array( 1, 1.10 ) ),
			// The square: a repeat of the first shape, so it adds only its work.
			array( $shaped( array( 1 ) ), array( 1 ) ),
			// Every face of every unit, plain and with 5% slack.
			array( $turns, array( 1, 1.05 ) ),
			array( $strips(), array( 1 ) ),
			array( $walls(), array( 1 ) ),
		);

		$bases = array();
		foreach ( $rules as list( $pairs, $slacks ) ) {
			foreach ( $pairs as $pair ) {
				foreach ( $slacks as $slack ) {
					$this->offer( $bases, ceil( $pair[0] * $slack ), ceil( $pair[1] * $slack ) );
				}
			}
		}

		return array_values( $bases );
	}

	/**
	 * Add a base to the list unless it is there already.
	 *
	 * @param array[]   $bases The list, changed in place.
	 * @param int|float $a     One side.
	 * @param int|float $b     The other side.
	 */
	private function offer( array &$bases, $a, $b ): void {
		$this->spend( 1 );

		$base = array( (int) max( $a, $b ), (int) min( $a, $b ) );
		$id   = $base[0] . 'x' . $base[1];
		if ( isset( $bases[ $id ] ) ) {
			return;
		}

		$bases[ $id ] = $base;
		if ( $this->budget ) {
			$this->budget->check_candidates( count( $bases ) );
		}
	}

	/**
	 * Charge work when there is a budget.
	 *
	 * @param int $work Units of work.
	 */
	private function spend( int $work ): void {
		if ( $this->budget ) {
			$this->budget->spend( $work );
		}
	}

	/**
	 * Read the cartons the result must fit in.
	 *
	 * @param array $cartons One carton or a list of cartons.
	 * @return array[] Lists of length, width, height in whole mm. Cartons without three sides are left out.
	 */
	private static function limits( array $cartons ): array {
		if ( array_intersect_key( $cartons, array_flip( array( 'length', 'depth', 'width', 'height' ) ) ) ) {
			$cartons = array( $cartons );
		}

		$names  = array(
			array( 'length', 'depth', 'l', 'L' ),
			array( 'width', 'w', 'W' ),
			array( 'height', 'h', 'H' ),
		);
		$limits = array();

		foreach ( $cartons as $carton ) {
			$sides = array();
			foreach ( is_array( $carton ) ? $names : array() as $keys ) {
				foreach ( $keys as $key ) {
					if ( isset( $carton[ $key ] ) && is_numeric( $carton[ $key ] ) && $carton[ $key ] > 0 ) {
						$sides[] = (int) ceil( (float) $carton[ $key ] );
						break;
					}
				}
			}
			if ( 3 === count( $sides ) ) {
				$limits[] = $sides;
			}
		}

		return $limits;
	}

	/**
	 * Does a carton fit in one of the limits, turned any way.
	 *
	 * @param array   $sides  Three sides.
	 * @param array[] $limits Cartons. None means no limit.
	 * @return bool
	 */
	private static function fits( array $sides, array $limits ): bool {
		if ( ! $limits ) {
			return true;
		}

		sort( $sides );
		foreach ( $limits as $limit ) {
			sort( $limit );
			if ( $sides[0] <= $limit[0] && $sides[1] <= $limit[1] && $sides[2] <= $limit[2] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The sides of a size, shortest first.
	 *
	 * @param Box_Size $size Size.
	 * @return int[]
	 */
	private static function ascending( Box_Size $size ): array {
		$sides = array( $size->length, $size->width, $size->height );
		sort( $sides );

		return $sides;
	}
}
