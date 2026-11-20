<?php
/**
 * Checkbox list of payment methods.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: gateway id => title, name, title, help text, rules, description. Saved as a JSON
 * list of the ticked gateway ids.
 */
class Methods_Def extends Field_Def {

	const TYPE = 'methods';
	const ARGS = array( 'choices', 'name', 'title', 'help_text', 'validation_rules', 'desc' );

	/**
	 * Gateway id => title.
	 *
	 * @return array
	 */
	public function get_choices() {
		return $this->argument( 'choices' );
	}
}
