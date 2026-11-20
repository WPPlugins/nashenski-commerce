<?php
/**
 * Free text, number or password input.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: name, title, help text, rules, description, subtype (text, number or password).
 */
class Text_Def extends Field_Def {

	const TYPE     = 'text';
	const ARGS     = array( 'name', 'title', 'help_text', 'validation_rules', 'desc', 'subtype' );
	const DEFAULTS = array( 'subtype' => 'text' );

	/**
	 * Input kind: text, number or password.
	 *
	 * @return string
	 */
	public function input_kind() {
		return $this->argument( 'subtype' );
	}
}
