<?php
/**
 * Checkbox setting, saved as yes or no.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: name, title, help text, rules, description (the label next to the box).
 */
class Toggle_Def extends Field_Def {

	const TYPE = 'true_false';
}
