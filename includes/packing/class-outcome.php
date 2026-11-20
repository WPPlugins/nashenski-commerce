<?php
/**
 * Result of the carton search.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * The carton found, in mm.
 */
class Outcome {
	/**
	 * Keep the carton.
	 *
	 * @param int    $length     Length.
	 * @param int    $width      Width.
	 * @param int    $height     Height.
	 * @param Slot[] $placements Where each unit sits. Empty for a plain grid of equal units.
	 * @param float  $fill_rate  Part of the carton the units fill, 0 to 1.
	 */
	public function __construct(
		public int $length,
		public int $width,
		public int $height,
		public array $placements,
		public float $fill_rate
	) {}
}
