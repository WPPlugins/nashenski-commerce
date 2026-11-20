<?php
/**
 * Drop-down setting.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: choices, name, title, help text, rules, description. A choice is key => label,
 * key => array( label ) or key => array( id, label ), where the id wins over the key.
 */
class Choice_Def extends Field_Def {

	const TYPE = 'select';
	const ARGS = array( 'options', 'name', 'title', 'help_text', 'validation_rules', 'desc' );

	/**
	 * Choices, as given.
	 *
	 * @return array
	 */
	public function choices() {
		return $this->argument( 'options' );
	}
}
