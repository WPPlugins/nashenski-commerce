<?php
/**
 * Price table with two ranges per row (weight and order total).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Same arguments as Multi_Field; the screen shows two range columns.
 */
class Paired_Rows_Def extends Rows_Def {

	const TYPE = 'multi_two';
}
