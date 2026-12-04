<?php
/**
 * Item size in whole millimetres.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * Three sides of one item, in mm.
 */
class Box_Size {
	/**
	 * Longest side the packer accepts: 100 m. Keeps every volume inside an int.
	 */
	const MAX_SIDE = 100000;

	/**
	 * Length.
	 *
	 * @var int
	 */
	public int $length;

	/**
	 * Width.
	 *
	 * @var int
	 */
	public int $width;

	/**
	 * Height.
	 *
	 * @var int
	 */
	public int $height;

	/**
	 * Set the sides.
	 *
	 * @param int $l Length.
	 * @param int $w Width.
	 * @param int $h Height.
	 * @throws \InvalidArgumentException When a side is not above zero or is over 100 m.
	 */
	public function __construct( int $l, int $w, int $h ) {
		if ( min( $l, $w, $h ) <= 0 ) {
			throw new \InvalidArgumentException( 'Dimensions must be positive.' );
		}
		if ( max( $l, $w, $h ) > self::MAX_SIDE ) {
			throw new \InvalidArgumentException( 'Dimensions are too large.' );
		}

		$this->length = $l;
		$this->width  = $w;
		$this->height = $h;
	}

	/**
	 * Read a product's sides in whole mm.
	 *
	 * @param object $product Anything with get_length(), get_width() and get_height(); a Store\Fluent_Line is in cm.
	 * @return int[]|null Length, width, height, or null when a side is missing or absurd.
	 */
	public static function sides_mm( $product ) {
		$unit = get_option( 'woocommerce_dimension_unit' );
		$mm   = array();

		foreach ( array( $product->get_length(), $product->get_width(), $product->get_height() ) as $side ) {
			$side = $product instanceof \Nashenski\Store\Fluent_Line ? (float) $side * 10 : wc_get_dimension( (float) $side, 'mm', $unit );
			if ( ! is_finite( $side ) || $side < 1 || $side > self::MAX_SIDE ) {
				return null;
			}
			$mm[] = (int) $side;
		}

		return $mm;
	}

	/**
	 * The six ways the item can stand.
	 *
	 * @return array[] Lists of x, y, z.
	 */
	public function rotations() {
		$turns = array();
		$side  = array(
			'l' => $this->length,
			'w' => $this->width,
			'h' => $this->height,
		);

		foreach ( array( 'lwh', 'lhw', 'wlh', 'whl', 'hlw', 'hwl' ) as $order ) {
			$turns[] = array( $side[ $order[0] ], $side[ $order[1] ], $side[ $order[2] ] );
		}

		return $turns;
	}

	/**
	 * Area of the smallest face.
	 *
	 * @return int
	 */
	public function smallest_face(): int {
		$sides = $this->sorted();

		return $sides[0] * $sides[1];
	}

	/**
	 * The shortest base that can hold the item: its middle side.
	 *
	 * @return int
	 */
	public function base_side_bound(): int {
		return $this->sorted()[1];
	}

	/**
	 * Volume in cubic mm.
	 *
	 * @return int
	 */
	public function cubic(): int {
		return $this->length * $this->width * $this->height;
	}

	/**
	 * The sides, shortest first.
	 *
	 * @return int[]
	 */
	private function sorted(): array {
		$sides = array( $this->length, $this->width, $this->height );
		sort( $sides );

		return $sides;
	}
}
