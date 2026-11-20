<?php
/**
 * One unit for the carton packer.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * A name and a size.
 */
class Item {
	/**
	 * Keep the name and the size.
	 *
	 * @param string   $name Name.
	 * @param Box_Size $box  Size.
	 */
	public function __construct( public string $name, public Box_Size $box ) {}
}
