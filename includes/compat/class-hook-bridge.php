<?php
/**
 * The 0.21 hook names, deprecated for the compat series: callbacks on an old name still run, first.
 *
 * @package Nashenski
 */

namespace Nashenski\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * One callback per renamed hook, at PHP_INT_MIN, that runs the old names (hook-names.php) through
 * apply_filters_deprecated() or do_action_deprecated(). A merged family's old name runs only for its own
 * courier, area or kind, with its old arguments in their old order. The next minor release deletes
 * includes/compat/ and the start lines in Core\Commerce and the main file, and turns the heard() calls
 * back into has_filter().
 */
class Hook_Bridge {

	/**
	 * The release that renamed the hooks and functions.
	 */
	const RENAMED_IN = '0.23.0';

	/**
	 * Array keys 16A renamed inside an argument, given back under their 0.21 name to old listeners:
	 * old hook => argument => new key => 0.21 key.
	 */
	const OLD_KEYS = array(
		'nashenski_admin_econt_price_for_update' => array(
			'payer' => array( 'fee_payer' => 'paymentBy' ),
		),
	);

	/**
	 * Adds the bridges, and the other parts of the compat series.
	 */
	public static function start() {
		foreach ( self::names() as $hook => $row ) {
			add_filter(
				$hook,
				static function ( ...$args ) use ( $hook, $row ) {
					return self::run( $hook, $row, $args );
				},
				PHP_INT_MIN,
				99
			);
		}
		Ajax_Aliases::start();
		Session_Keys::start();
	}

	/**
	 * Whether a hook has a real listener: has_filter() is always true on a bridged hook, so the
	 * bridge's own callback at PHP_INT_MIN does not count, a callback on one of its old names does.
	 *
	 * @param string $hook New name.
	 * @return bool
	 */
	public static function heard( $hook ) {
		global $wp_filter;
		foreach ( array_keys( self::names()[ $hook ]['old'] ?? array() ) as $old ) {
			if ( has_filter( $old ) ) {
				return true;
			}
		}
		if ( ! isset( self::names()[ $hook ] ) || ! isset( $wp_filter[ $hook ] ) ) {
			return (bool) has_filter( $hook );
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			if ( PHP_INT_MIN !== $priority || count( $callbacks ) > 1 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * New hook => kind, argument names, old names.
	 *
	 * @return array
	 */
	public static function names() {
		static $names = null;
		if ( null === $names ) {
			$names = require __DIR__ . '/hook-names.php';
		}

		return $names;
	}

	/**
	 * Runs the old names of one new hook: a filter returns the value the old callbacks made.
	 *
	 * @param string $hook New name.
	 * @param array  $row  Its hook-names.php row.
	 * @param array  $args The new hook's arguments.
	 * @return mixed
	 */
	public static function run( $hook, $row, $args ) {
		$filter = 'filter' === $row['kind'];
		foreach ( $row['old'] as $old => $member ) {
			$named = array_combine( array_slice( $row['args'], 0, count( $args ) ), array_slice( $args, 0, count( $row['args'] ) ) );
			if ( ! self::matches( $member['when'] ?? array(), $named ) ) {
				continue;
			}
			foreach ( self::OLD_KEYS[ $old ] ?? array() as $name => $keys ) {
				foreach ( is_array( $named[ $name ] ?? null ) ? $keys : array() as $new_key => $old_key ) {
					if ( array_key_exists( $new_key, $named[ $name ] ) ) {
						$named[ $name ][ $old_key ] = $named[ $name ][ $new_key ];
						unset( $named[ $name ][ $new_key ] );
					}
				}
			}
			$old_args = isset( $member['args'] ) ? array_map( fn( $name ) => $named[ $name ] ?? null, $member['args'] ) : $args;
			if ( $filter ) {
				$value = apply_filters_deprecated( $old, $old_args ? $old_args : array( null ), self::RENAMED_IN, $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the 0.21 nashenski_ names of hook-names.php.
				// The value is the first argument of both lists; the next old name sees the change.
				$first           = $row['args'][0] ?? null;
				$args[0]         = $value;
				$named[ $first ] = $value;
			} else {
				// Like do_action(), old callbacks get one empty string when there is nothing to pass.
				do_action_deprecated( $old, $old_args ? $old_args : array( '' ), self::RENAMED_IN, $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the 0.21 nashenski_ names of hook-names.php.
			}
		}

		return $args[0] ?? null;
	}

	/**
	 * Whether the bound arguments of a family member match: a list matches any of its values, '*' any
	 * value. A settings area matches with or without its courier_ prefix (the areas 3C names).
	 *
	 * @param array $when  Bound argument => value.
	 * @param array $named The new hook's arguments by name.
	 * @return bool
	 */
	private static function matches( $when, $named ) {
		foreach ( $when as $name => $want ) {
			$have = $named[ $name ] ?? null;
			if ( 'area' === $name && is_string( $have ) ) {
				$have = preg_replace( '/^courier_/', '', $have );
			}
			if ( '*' !== $want && ! in_array( $have, (array) $want, true ) ) {
				return false;
			}
		}

		return true;
	}
}
