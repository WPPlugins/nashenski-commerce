<?php
/**
 * Settings named by their 0.21 group and name, for the deprecated global functions (compat series).
 *
 * @package Nashenski
 */

namespace Nashenski\Compat;

use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * 0.21 group and name to 16A area and key, read from includes/upgrade/legacy-names.php.
 */
class Old_Settings {

	/**
	 * Where a 0.21 setting lives now: array( area, key ), or array( '', name ) for a single option
	 * nashenski_{name}; null when the map has no entry. Exact names first, then the pattern with the
	 * longest literal text.
	 *
	 * @param string $group 0.21 settings group.
	 * @param string $name  0.21 setting name.
	 * @return array|null
	 */
	public static function place( $group, $name ) {
		static $settings = null;
		if ( null === $settings ) {
			$settings = ( require dirname( __DIR__ ) . '/upgrade/legacy-names.php' )['settings'];
		}
		$old   = $group . '/' . $name;
		$entry = $settings[ $old ] ?? null;
		$star  = '';
		if ( null === $entry ) {
			$best = -1;
			foreach ( $settings as $pattern => $row ) {
				$literal = strlen( str_replace( '*', '', $pattern ) );
				if ( ! empty( $row['pattern'] ) && $literal > $best && preg_match( '#^' . str_replace( '\*', '(.+)', preg_quote( $pattern, '#' ) ) . '$#', $old, $found ) ) {
					list( $entry, $star, $best ) = array( $row, $found[1], $literal );
				}
			}
		}
		if ( null === $entry ) {
			return null;
		}
		if ( isset( $entry['option'] ) ) {
			return array( '', substr( str_replace( '*', $star, $entry['option'] ), strlen( 'nashenski_' ) ) );
		}

		return array( str_replace( '*', $star, $entry['area'] ), str_replace( '*', $star, $entry['key'] ) );
	}

	/**
	 * A 0.21 setting, read where it lives now (false when never saved or unknown).
	 *
	 * @param string $group 0.21 settings group.
	 * @param string $name  0.21 setting name.
	 * @return mixed
	 */
	public static function get( $group, $name ) {
		$place = self::place( $group, $name );
		if ( null === $place ) {
			return false;
		}

		return '' === $place[0] ? Settings::single( $place[1] ) : Settings::get( $place[0], $place[1] );
	}

	/**
	 * Saves a 0.21 setting where it lives now.
	 *
	 * @param string $group 0.21 settings group.
	 * @param string $name  0.21 setting name.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public static function set( $group, $name, $value ) {
		$place = self::place( $group, $name );
		if ( null === $place ) {
			return false;
		}

		return '' === $place[0] ? Settings::set_single( $place[1], $value ) : Settings::set( $place[0], $place[1], $value );
	}

	/**
	 * A 0.21 setting when it is a key of the choices, else the first key (as Settings::choice()).
	 *
	 * @param string $group   0.21 settings group.
	 * @param string $name    0.21 setting name.
	 * @param array  $choices Value => label.
	 * @return mixed
	 */
	public static function choice( $group, $name, $choices ) {
		$saved = self::get( $group, $name );

		return $saved && isset( $choices[ $saved ] ) ? $saved : array_key_first( $choices );
	}
}
