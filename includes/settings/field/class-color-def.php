<?php
/**
 * Colour picker setting.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: name, title, help text, description. No rules, so the rules stay null.
 */
class Color_Def extends Field_Def {

	const TYPE = 'color';
	const ARGS = array( 'name', 'title', 'help_text', 'desc' );
}
