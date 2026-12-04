<?php
/**
 * The plugin's one global function. It has a file of its own: PHP declares a top-level function when it
 * compiles the file that holds it, so in the main file a second copy of the plugin would fail on it before
 * the check at the top of that file could stop the copy. The main file loads this file after that check.
 *
 * @package Nashenski_Commerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin; it starts when it has not yet (null when it cannot start).
 *
 * @return mixed
 */
function nashenski() {
	try {
		return \Nashenski\Core\Commerce::app();
	} catch ( \Exception $not_started ) {
		return \Nashenski\Core\Commerce::start();
	}
}
