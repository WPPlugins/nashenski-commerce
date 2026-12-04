<?php
/**
 * Plugin settings by area and key (docs/rewrite/16a-scheme.md, "Settings accessor").
 *
 * Each area is one array option nashenski_{area} (one level of keys, autoloaded); counters and state
 * are single options nashenski_{name}. Forms, tests and WP-CLI write a setting nashenski_{area}[{key}],
 * which WooCommerce's settings API saves into the array itself.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's settings.
 */
class Settings {

	/**
	 * Settings areas.
	 */
	const AREAS = array( 'store', 'documents', 'nra', 'modules', 'checks', 'shipping', 'checkout', 'courier_econt', 'courier_speedy', 'courier_boxnow', 'courier_pigeon', 'carts', 'quick_order', 'coupons' );

	/**
	 * A saved setting, or $fallback when it was never saved (false by default, as 0.21 read it).
	 *
	 * @param string $area     Area, for example "modules".
	 * @param string $key      Key, for example "econt".
	 * @param mixed  $fallback Value for a setting never saved.
	 * @return mixed
	 */
	public static function get( string $area, string $key, $fallback = false ) {
		$values = self::stored( $area );

		return array_key_exists( $key, $values ) ? $values[ $key ] : $fallback;
	}

	/**
	 * Saves a setting.
	 *
	 * @param string $area  Area.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return bool Whether the stored value changed.
	 */
	public static function set( string $area, string $key, $value ): bool {
		return self::replace( $area, array( $key => $value ) );
	}

	/**
	 * Every setting of an area: key => value, the schema defaults under the saved values.
	 *
	 * @param string $area Area.
	 * @return array
	 */
	public static function all( string $area ): array {
		return self::stored( $area ) + \Nashenski\Settings\Catalog::defaults( $area );
	}

	/**
	 * Saves several settings of an area in one write; the other keys stay.
	 *
	 * @param string $area   Area.
	 * @param array  $values Key => value.
	 * @return bool Whether the stored value changed.
	 */
	public static function replace( string $area, array $values ): bool {
		return update_option( self::option_name( $area ), array_replace( self::stored( $area ), $values ), true );
	}

	/**
	 * Removes a setting, so it reads as never saved.
	 *
	 * @param string $area Area.
	 * @param string $key  Key.
	 * @return bool Whether the stored value changed.
	 */
	public static function forget( string $area, string $key ): bool {
		$values = self::stored( $area );
		if ( ! array_key_exists( $key, $values ) ) {
			return false;
		}
		unset( $values[ $key ] );

		return update_option( self::option_name( $area ), $values, true );
	}

	/**
	 * A value by its form id: nashenski_{area}[{key}] reads the area array, any other id its own option.
	 *
	 * @param string $id       Form id or option name.
	 * @param mixed  $fallback Value when never saved.
	 * @return mixed
	 */
	public static function by_id( string $id, $fallback = false ) {
		return preg_match( '/^nashenski_([a-z0-9_]+)\[([^\]]+)\]$/', $id, $part ) ? self::get( $part[1], $part[2], $fallback ) : get_option( $id, $fallback );
	}

	/**
	 * The saved array of an area, array() when never saved.
	 *
	 * @param string $area Area.
	 * @return array
	 */
	private static function stored( string $area ): array {
		$values = get_option( self::option_name( $area ), array() );

		return is_array( $values ) ? $values : array();
	}

	/**
	 * A setting of a courier's area (courier_{courier}).
	 *
	 * @param string $courier  Courier slug.
	 * @param string $key      Key.
	 * @param mixed  $fallback Value for a setting never saved.
	 * @return mixed
	 */
	public static function courier( string $courier, string $key, $fallback = false ) {
		return self::get( 'courier_' . $courier, $key, $fallback );
	}

	/**
	 * The saved choice when it is one of the choices, else the first choice.
	 *
	 * @param string $area    Area.
	 * @param string $key     Key.
	 * @param array  $choices Choices: key => label.
	 * @return mixed The key (null for no choices).
	 */
	public static function choice( string $area, string $key, array $choices ) {
		$saved = self::get( $area, $key );

		return $saved && isset( $choices[ $saved ] ) ? $saved : array_key_first( $choices );
	}

	/**
	 * Whether any courier is turned on.
	 *
	 * @return bool
	 */
	public static function any_courier(): bool {
		return array() !== array_filter( Commerce::COURIERS, fn( $slug ) => 'yes' === self::get( 'modules', $slug ) );
	}

	/**
	 * A single option of the plugin (counters, state, price lists): nashenski_{name}.
	 *
	 * @param string $name     Name without the prefix, for example "counter_invoice".
	 * @param mixed  $fallback Value when the option does not exist.
	 * @return mixed
	 */
	public static function single( string $name, $fallback = false ) {
		return get_option( self::option_name( $name ), $fallback );
	}

	/**
	 * Saves a single option of the plugin.
	 *
	 * @param string    $name     Name without the prefix.
	 * @param mixed     $value    Value.
	 * @param bool|null $autoload Autoload; null leaves it to WordPress.
	 * @return bool Whether the stored value changed.
	 */
	public static function set_single( string $name, $value, ?bool $autoload = null ): bool {
		return update_option( self::option_name( $name ), $value, $autoload );
	}

	/**
	 * The option that holds an area.
	 *
	 * @param string $area Area.
	 * @return string
	 */
	public static function option_name( string $area ): string {
		return 'nashenski_' . $area;
	}

	/**
	 * The id of a setting in forms, tests and WP-CLI: nashenski_{area}[{key}].
	 *
	 * @param string $area Area.
	 * @param string $key  Key.
	 * @return string
	 */
	public static function field_id( string $area, string $key ): string {
		return self::option_name( $area ) . '[' . $key . ']';
	}
}
