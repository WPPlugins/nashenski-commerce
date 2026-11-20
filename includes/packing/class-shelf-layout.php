<?php
/**
 * Shelf layout shared by the two packers.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * Fills a base in layers (shelves), each layer in rows, each row from x 0 up.
 * Units come one at a time and are never moved again, so a layout can be
 * cloned and continued. Works with ints and floats alike.
 */
final class Shelf_Layout {
	const SAME_ROW  = 0;
	const NEW_ROW   = 1;
	const NEW_SHELF = 2;

	/**
	 * Base length, base width, and the height limit (null: no limit).
	 *
	 * @var array
	 */
	private $box;

	/**
	 * Height of the finished shelves.
	 *
	 * @var int|float
	 */
	private $below = 0;

	/**
	 * Height of the open shelf.
	 *
	 * @var int|float
	 */
	private $tall = 0;

	/**
	 * Depth of the finished rows of the open shelf.
	 *
	 * @var int|float
	 */
	private $behind = 0;

	/**
	 * Depth of the open row.
	 *
	 * @var int|float
	 */
	private $deep = 0;

	/**
	 * Length used in the open row.
	 *
	 * @var int|float
	 */
	private $used = 0;

	/**
	 * Number of the open shelf.
	 *
	 * @var int
	 */
	private $shelf = 0;

	/**
	 * Number of the open row.
	 *
	 * @var int
	 */
	private $row = 0;

	/**
	 * Placed units, in placing order.
	 *
	 * @var array[]
	 */
	private $placed = array();

	/**
	 * Start an empty layout.
	 *
	 * @param int|float      $length Base length.
	 * @param int|float      $width  Base width.
	 * @param int|float|null $height Height limit, null for none.
	 */
	public function __construct( $length, $width, $height = null ) {
		$this->box = array( $length, $width, $height );
	}

	/**
	 * Place one more unit where it costs least.
	 *
	 * @param array[] $turns The ways the unit can stand, lists of x, y, z.
	 * @return bool False when it fits nowhere. The layout is then unchanged.
	 */
	public function place( array $turns ): bool {
		$pick = null;

		foreach ( $turns as $turn ) {
			foreach ( $this->moves( $turn[0], $turn[1], $turn[2] ) as $move => $cost ) {
				// The first of equal costs stays.
				if ( null === $pick || $cost < $pick[0] ) {
					$pick = array( $cost, $move, $turn );
				}
			}
		}

		if ( null === $pick ) {
			return false;
		}

		list( , $move, $turn ) = $pick;
		list( $x, $y, $z )     = $turn;

		if ( self::NEW_SHELF === $move ) {
			$this->below += $this->tall;
			$this->tall   = 0;
			$this->behind = 0;
			$this->row    = 0;
			++$this->shelf;
		} elseif ( self::NEW_ROW === $move ) {
			$this->behind += $this->deep;
			++$this->row;
		}
		if ( self::SAME_ROW !== $move ) {
			$this->deep = 0;
			$this->used = 0;
		}

		$this->placed[] = array(
			'dims'   => $turn,
			'origin' => array( $this->used, $this->behind, $this->below ),
			'shelf'  => $this->shelf,
			'row'    => $this->row,
		);

		$this->used += $x;
		$this->deep  = max( $this->deep, $y );
		$this->tall  = max( $this->tall, $z );

		return true;
	}

	/**
	 * Height of the whole stack.
	 *
	 * @return int|float
	 */
	public function height() {
		return $this->below + $this->tall;
	}

	/**
	 * Placed units, in placing order.
	 *
	 * @return array[] Each has dims, origin, shelf and row.
	 */
	public function placed(): array {
		return $this->placed;
	}

	/**
	 * The moves open to a unit standing as x, y, z, each with its cost.
	 * A taller shelf costs most, then a deeper row, then length left unused.
	 *
	 * @param int|float $x Along the length.
	 * @param int|float $y Along the width.
	 * @param int|float $z Up.
	 * @return array Move => cost.
	 */
	private function moves( $x, $y, $z ): array {
		list( $length, $width, $limit ) = $this->box;

		if ( $x > $length || $y > $width ) {
			return array();
		}

		$moves = array();
		$top   = max( $this->tall, $z );
		$rise  = 1000 * ( $top - $this->tall );

		if ( null === $limit || $this->below + $top <= $limit ) {
			$depth = max( $this->deep, $y );
			if ( $this->used + $x <= $length && $this->behind + $depth <= $width ) {
				$moves[ self::SAME_ROW ] = $rise + 10 * ( $depth - $this->deep ) + ( $length - ( $this->used + $x ) );
			}
			if ( $this->behind + $this->deep + $y <= $width ) {
				$moves[ self::NEW_ROW ] = $rise + 10 * $y + ( $length - $x ) + 500;
			}
		}

		if ( null === $limit ) {
			$moves[ self::NEW_SHELF ] = 1000 * $z + 10 * $y + 5000;
		} elseif ( $this->below + $this->tall + $z <= $limit ) {
			$moves[ self::NEW_SHELF ] = 1000 * $z + 10 * $y + ( $length - $x ) + 5000;
		}

		return $moves;
	}
}
