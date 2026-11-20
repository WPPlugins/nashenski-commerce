<?php
/**
 * Where one unit sits in a carton.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * One placed unit, in mm.
 */
class Slot {
	/**
	 * Keep the place.
	 *
	 * @param string $name        Product name.
	 * @param int[]  $dims        Size as placed: x, y, z.
	 * @param int[]  $origin      Corner: x, y, z.
	 * @param int    $shelf_index Layer, from 0.
	 * @param int    $row_index   Row in the layer, from 0.
	 */
	public function __construct(
		public string $name,
		public array $dims,
		public array $origin,
		public int $shelf_index,
		public int $row_index
	) {}
}
