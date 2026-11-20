<?php
/**
 * Media library image setting.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Arguments: name, title, help text, description. No rules, so the rules stay null.
 */
class Image_Def extends Field_Def {

	const TYPE = 'image';
	const ARGS = array( 'name', 'title', 'help_text', 'desc' );
}
