<?php
/**
 * Price table: rows of a range and a price.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: table texts and limits (type, separator_text, price_text, add_row_text,
 * currency, max, step and so on), name, title, help text, rules, description.
 */
class Rows_Def extends Field_Def {

	const TYPE = 'multi';
	const ARGS = array( 'fields_types', 'name', 'title', 'help_text', 'validation_rules', 'desc' );

	/**
	 * The table texts and limits, untouched.
	 *
	 * @return mixed
	 */
	public function row_field_kinds() {
		return $this->argument( 'fields_types' );
	}
}
