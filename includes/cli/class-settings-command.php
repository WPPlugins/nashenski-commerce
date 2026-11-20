<?php
/**
 * Settings Command.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Cli;

use Nashenski\Core\Settings;
use Nashenski\Settings\Catalog;
use Nashenski\Settings\Page;
use Nashenski\Pricing\Price_Lists;

defined( 'ABSPATH' ) || exit;

/**
 * The command `wp nashenski setting list|get|set|reset`: every setting the admin shows, by area and key
 * (`modules.econt`, also `nashenski_modules[econt]`), or by name for a single option (`price_list_econt`).
 * A 0.21 name (`apis_enable_econt`, `nashenski_settings_apis_enable_econt` or `apis/enable_econt`) still
 * works for the compat series, with a warning.
 */
class Settings_Command {

	/** Types whose value is a JSON document, sanitized by the same filter the admin uses. */
	const JSON_TYPES = array( 'nashenski_price_list', 'nashenski_rows', 'nashenski_methods', 'nashenski_field_layout' );

	/**
	 * List the settings, with their current value.
	 *
	 * ## OPTIONS
	 *
	 * [--tab=<tab>]
	 * : Only one screen part, for example econt, speedy, boxnow, pigeon, fields, documents, nekorekten.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp nashenski setting list --tab=econt
	 *     wp nashenski setting list --format=json
	 *
	 * @subcommand list
	 *
	 * @param mixed $args Args.
	 * @param mixed $assoc Assoc.
	 */
	public function list_( $args, $assoc ) {
		$rows = array();

		foreach ( self::all() as $setting ) {
			if ( ! empty( $assoc['tab'] ) && $assoc['tab'] !== $setting['screen'] ) {
				continue;
			}

			$value = Settings::by_id( $setting['id'] );

			$rows[] = array(
				'name'    => self::name( $setting ),
				'tab'     => $setting['screen'],
				'type'    => $setting['type'],
				'value'   => self::is_secret( $setting ) ? self::masked( $value ) : self::show( $value ),
				'default' => self::show( $setting['default'] ?? '' ),
			);
		}

		if ( ! $rows ) {
			\WP_CLI::error( 'No setting matches --tab=' . ( $assoc['tab'] ?? '' ) . '.' );
		}

		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'name', 'tab', 'type', 'value', 'default' ) );
	}

	/**
	 * Print one setting's value.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Setting: area.key (modules.econt), nashenski_modules[econt], or a single option (price_list_econt).
	 *
	 * ## EXAMPLES
	 *
	 *     wp nashenski setting get modules.econt
	 *
	 * @param mixed $args Args.
	 */
	public function get( $args ) {
		$setting = self::find( $args[0] );

		\WP_CLI::line( self::get_line( $setting, Settings::by_id( $setting['id'] ) ) );
	}

	/**
	 * What `get` prints: a login, key or secret only as "(set)" or "(empty)", as `list` shows it.
	 *
	 * @param array $setting Setting.
	 * @param mixed $value   Saved value.
	 */
	private static function get_line( $setting, $value ) {
		if ( self::is_secret( $setting ) ) {
			return self::masked( $value );
		}

		return is_scalar( $value ) || null === $value ? (string) $value : wp_json_encode( $value );
	}

	/**
	 * Refuse a value the settings screen would not save: "required", "email", "digits", a number from zero up.
	 *
	 * @param array $setting Setting.
	 * @param mixed $value   Parsed value.
	 */
	private static function check_rules( $setting, $value ) {
		if ( ! Catalog::valid( $value, $setting ) ) {
			\WP_CLI::error( 'The value is not valid, so the earlier one stays.' );
		}
	}

	/**
	 * A secret as "(set)" or "(empty)".
	 *
	 * @param mixed $value Saved value.
	 */
	private static function masked( $value ) {
		return '' === (string) $value ? '(empty)' : '(set)';
	}

	/**
	 * Save one setting, the way the settings page does.
	 *
	 * Plain values are checked against the type the admin uses (yes or no for a checkbox, one of the
	 * listed choices for a select, a valid email, a number). Table settings (price lists, rows, methods,
	 * field layout) take JSON. Pass `-` as the value to read it from standard input, so a key or password
	 * does not end up in the shell history.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Setting, as `setting list` names it.
	 *
	 * <value>
	 * : The new value. Use `-` to read it from standard input.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nashenski setting set modules.econt yes
	 *     wp nashenski setting set courier_econt.account_user iasp-dev
	 *     echo "$ECONT_PASSWORD" | wp nashenski setting set courier_econt.account_password -
	 *     wp nashenski setting set courier_boxnow.prices_by_kg '[{"from":"0","to":"5","price":"4.50"}]'
	 *
	 * @param mixed $args Args.
	 */
	public function set( $args ) {
		$setting = self::find( $args[0] );
		$raw     = $args[1] ?? '';

		if ( '-' === $raw ) {
			$raw = rtrim( (string) stream_get_contents( STDIN ), "\r\n" );
		}

		$value = self::parse( $setting, $raw );

		self::check_rules( $setting, $value );

		if ( 0 === strpos( $setting['type'], 'nashenski_' ) ) {
			// The same sanitizers the settings page runs on save (price lists, rows, methods, layout, style, image).
			$value = Page::sanitize_value( $value, $setting );
		}

		self::store( $setting, $value );
		self::after_save( $setting );

		\WP_CLI::success( sprintf( '%s saved (%s).', self::name( $setting ), self::is_secret( $setting ) ? 'hidden' : self::show( $value ) ) );
	}

	/**
	 * Put one setting back to its default.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Setting, as `setting list` names it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nashenski setting reset modules.econt
	 *
	 * @param mixed $args Args.
	 */
	public function reset( $args ) {
		$setting = self::find( $args[0] );
		$default = $setting['default'] ?? null;

		if ( null !== $default ) {
			self::store( $setting, $default );
		} elseif ( '' === $setting['area'] ) {
			delete_option( $setting['id'] );
		} else {
			Settings::forget( $setting['area'], $setting['key'] );
		}

		self::after_save( $setting );

		\WP_CLI::success( sprintf( '%s reset to its default.', self::name( $setting ) ) );
	}

	/**
	 * Saves a value where the setting lives: its area array, or its single option.
	 *
	 * @param array $setting Setting.
	 * @param mixed $value   Value.
	 */
	private static function store( $setting, $value ) {
		if ( '' === $setting['area'] ) {
			update_option( $setting['id'], $value );
		} else {
			Settings::set( $setting['area'], $setting['key'], $value );
		}
	}

	/**
	 * Every setting, keyed by form id: the catalog and the public price lists.
	 */
	private static function all() {
		static $all = null;

		if ( null !== $all ) {
			return $all;
		}

		if ( ! class_exists( 'WC_Settings_Page', false ) ) {
			require_once WC_ABSPATH . 'includes/admin/settings/class-wc-settings-page.php';
		}

		$all = Catalog::all();

		// Public price lists: one table per courier that has a list (always used, no switch).
		foreach ( Price_Lists::COURIERS as $courier ) {
			$id         = Price_Lists::option_name( $courier );
			$all[ $id ] = array(
				'id'      => $id,
				'type'    => 'nashenski_price_list',
				'courier' => $courier,
				'default' => null,
				'title'   => 'Public prices, ' . $courier,
				'area'    => '',
				'key'     => substr( $id, strlen( 'nashenski_' ) ),
				'screen'  => 'prices',
				'secret'  => false,
			);
		}

		ksort( $all );

		return $all;
	}

	/**
	 * The name the command shows: area.key, or the single option's name without nashenski_.
	 *
	 * @param array $setting Setting.
	 * @return string
	 */
	private static function name( $setting ) {
		return '' === $setting['area'] ? $setting['key'] : $setting['area'] . '.' . $setting['key'];
	}

	/**
	 * A setting by the name the command line gave. A 0.21 name is translated through the legacy name
	 * file, with a warning.
	 *
	 * @param mixed $name Name.
	 */
	private static function find( $name ) {
		$all  = self::all();
		$name = (string) $name;
		$ids  = array( $name, 'nashenski_' . $name );

		if ( preg_match( '/^([a-z0-9_]+)\.([^.]+)$/', $name, $part ) ) {
			$ids[] = Settings::field_id( $part[1], $part[2] );
		}

		foreach ( $ids as $id ) {
			if ( isset( $all[ $id ] ) ) {
				return $all[ $id ];
			}
		}

		$old   = 'nashenski_settings_' . str_replace( '/', '_', preg_replace( '/^nashenski_settings_/', '', $name ) );
		$place = \Nashenski\Upgrade\Engine::setting_place( $old );
		$id    = null === $place ? '' : ( null === $place[1] ? $place[0] : $place[0] . '[' . $place[1] . ']' );

		if ( isset( $all[ $id ] ) ) {
			\WP_CLI::warning( sprintf( '"%1$s" is a 0.21 name; use %2$s.', $name, self::name( $all[ $id ] ) ) );
			return $all[ $id ];
		}

		\WP_CLI::error( sprintf( 'Unknown setting "%s". See: wp nashenski setting list', $name ) );
	}

	/**
	 * The stored value for a setting, from the text the command line gave.
	 *
	 * @param mixed $setting Setting.
	 * @param mixed $raw Raw.
	 */
	private static function parse( $setting, $raw ) {
		$raw = (string) $raw;

		if ( in_array( $setting['type'], self::JSON_TYPES, true ) ) {
			$data = json_decode( $raw, true );

			if ( null === $data && 'null' !== trim( $raw ) ) {
				\WP_CLI::error( 'This setting takes JSON. Check the quotes and brackets.' );
			}

			return (array) $data;
		}

		switch ( $setting['type'] ) {
			case 'checkbox':
				$word = strtolower( trim( $raw ) );

				if ( in_array( $word, array( 'yes', 'true', '1', 'on' ), true ) ) {
					return 'yes';
				}
				if ( in_array( $word, array( 'no', 'false', '0', 'off' ), true ) ) {
					return 'no';
				}

				\WP_CLI::error( 'Use yes or no.' );

				// No break: WP_CLI::error() ends the command.
			case 'select':
				$keys = array_map( 'strval', array_keys( (array) ( $setting['options'] ?? array() ) ) );

				if ( $keys && ! in_array( $raw, $keys, true ) ) {
					\WP_CLI::error( 'Use one of: ' . implode( ', ', $keys ) . '.' );
				}

				return $raw;

			case 'number':
				if ( ! is_numeric( $raw ) ) {
					\WP_CLI::error( 'Use a number.' );
				}

				return $raw;

			case 'email':
				if ( '' !== $raw && ! is_email( $raw ) ) {
					\WP_CLI::error( 'Use a valid email address.' );
				}

				return sanitize_email( $raw );

			case 'color':
				$color = sanitize_hex_color( $raw );

				if ( '' !== $raw && null === $color ) {
					\WP_CLI::error( 'Use a hex colour, for example #1d4ed8.' );
				}

				return (string) $color;

			case 'nashenski_image':
				return absint( $raw );

			case 'nashenski_style':
				return $raw;

			default:
				return sanitize_text_field( $raw );
		}
	}

	/**
	 * Whether the command hides the value: the secrets the screen masks.
	 *
	 * @param mixed $setting Setting.
	 */
	private static function is_secret( $setting ) {
		$place = Catalog::place( $setting['id'] ?? '' );

		return null !== $place && Catalog::is_secret( $place[0], $place[1], (string) ( $setting['type'] ?? '' ) );
	}

	/**
	 * Show.
	 *
	 * @param mixed $value Value.
	 */
	private static function show( $value ) {
		if ( is_array( $value ) ) {
			return wp_json_encode( $value );
		}

		return null === $value || false === $value ? '' : (string) $value;
	}

	/**
	 * What saving the settings page does after the values change: rebuild the courier clients and let the
	 * screen parts of the area check their login or fill their profile data.
	 *
	 * @param mixed $setting Setting.
	 */
	private static function after_save( $setting ) {
		nashenski()->services()->reset();

		if ( '' !== $setting['area'] ) {
			Catalog::saved( array( $setting['area'] ) );
		}
	}
}
