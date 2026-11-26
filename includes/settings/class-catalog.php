<?php
/**
 * Every setting the screens show, by area and key: the WooCommerce setting of each field, its
 * defaults, which ones are secrets, the checks of a value and what runs after a save. The settings
 * page, WP-CLI and Nashenski Pro read the settings through it.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Works outside the settings screen too (admin-ajax, WP-CLI): it builds the screen parts itself.
 */
class Catalog {

	/**
	 * Shown in place of a saved login, key or secret, so the page source never holds it. Posting it back keeps the saved value.
	 */
	const SECRET_MASK = '********';

	/**
	 * Setting types that are headings and boxes, not values.
	 */
	const HEADINGS = array( 'title', 'sectionend', 'info', 'nashenski_box', 'nashenski_cols', 'nashenski_more' );

	/**
	 * Every setting: form id => the WooCommerce setting plus area, key, screen (the screen part's
	 * slug) and secret. All screen parts are read, also those of features that are off.
	 *
	 * @return array
	 */
	public static function all(): array {
		$rows = array();

		foreach ( array_keys( Screens::parts() ) as $class ) {
			$part = Screens::part( $class );
			if ( ! method_exists( $part, 'build_fields' ) ) {
				continue;
			}
			$part->build_fields();
			foreach ( (array) $part->fields() as $box => $fields ) {
				foreach ( (array) $fields as $field ) {
					$rows = self::add( $rows, self::setting( $field, (string) $box ), $part->screen_slug() );
				}
			}
		}

		// Settings the screens take from other parts of the plugin, by the slug of the part they sit with.
		$lists = array(
			array( 'fields', \Nashenski\Checkout\Field_Editor::settings() ),
			array( 'fields', \Nashenski\Checkout\Appearance::settings() ),
			array( 'fields', \Nashenski\Checkout\Withdrawal::settings() ),
			array( 'settings', \Nashenski\Courier\Automation::settings() ),
		);
		foreach ( $lists as list( $screen, $settings ) ) {
			foreach ( $settings as $setting ) {
				if ( self::place( $setting['id'] ?? '' ) && ! in_array( $setting['type'] ?? '', self::HEADINGS, true ) ) {
					$rows = self::add( $rows, $setting, $screen );
				}
			}
		}

		return $rows;
	}

	/**
	 * Adds one setting to the rows with its area, key, screen and secret.
	 *
	 * @param array  $rows    Rows so far.
	 * @param array  $setting WooCommerce setting.
	 * @param string $screen  Screen part slug.
	 * @return array
	 */
	private static function add( array $rows, array $setting, $screen ) {
		list( $area, $key ) = self::place( $setting['id'] ) ?? array( '', '' );

		$rows[ $setting['id'] ] = $setting + array(
			'area'   => $area,
			'key'    => $key,
			'screen' => $screen,
			'secret' => self::is_secret( $area, $key, (string) ( $setting['type'] ?? '' ) ),
		);

		return $rows;
	}

	/**
	 * Area and key of a form id: nashenski_{area}[{key}], or array( '', name ) for a single option
	 * nashenski_{name}; null for any other id.
	 *
	 * @param string $id Form id.
	 * @return array|null
	 */
	public static function place( $id ) {
		if ( preg_match( '/^nashenski_([a-z0-9_]+)\[([^\]]+)\]$/', (string) $id, $part ) ) {
			return array( $part[1], $part[2] );
		}

		return 0 === strpos( (string) $id, 'nashenski_' ) ? array( '', substr( (string) $id, strlen( 'nashenski_' ) ) ) : null;
	}

	/**
	 * The form id of a setting: nashenski_{area}[{key}], or nashenski_{key} for a single option.
	 *
	 * @param string $area Area, '' for a single option.
	 * @param string $key  Key.
	 * @return string
	 */
	public static function id( $area, $key ) {
		return '' === $area ? Settings::option_name( $key ) : Settings::field_id( $area, $key );
	}

	/**
	 * The defaults the screens give an area: key => default.
	 *
	 * @param string $area Area.
	 * @return array
	 */
	public static function defaults( string $area ): array {
		static $defaults = null;
		if ( null === $defaults ) {
			$defaults = array();
			foreach ( self::all() as $row ) {
				if ( '' !== $row['area'] && array_key_exists( 'default', $row ) ) {
					$defaults[ $row['area'] ][ $row['key'] ] = $row['default'];
				}
			}
		}

		return $defaults[ $area ] ?? array();
	}

	/**
	 * One field as a WooCommerce setting, under its form id. A field without an area (a filter added
	 * it by its 0.21 group and name) is placed through the legacy name file.
	 *
	 * @param \Nashenski\Settings\Field\Field_Def $field Field.
	 * @param string                              $box   Box the field is shown in (its 0.21 group).
	 * @return array
	 */
	public static function setting( $field, $box = '' ) {
		$id = self::id( (string) $field->area(), $field->field_name() );
		if ( null === $field->area() ) {
			$old   = 'nashenski_settings_' . $box . '_' . $field->field_name();
			$place = \Nashenski\Upgrade\Engine::setting_place( $old );
			$id    = null === $place ? $old : ( null === $place[1] ? $place[0] : $place[0] . '[' . $place[1] . ']' );
		}
		$setting = array(
			'id'       => $id,
			'title'    => $field->title(),
			'desc'     => $field->description_text(),
			'desc_tip' => $field->help() ? $field->help() : false,
		);

		switch ( $field->kind() ) {
			case 'true_false':
				$setting['type']    = 'checkbox';
				$setting['default'] = 'yes' === $field->get_default() ? 'yes' : 'no';

				// A checkbox reads best with its explanation as the label next to it.
				if ( '' === $setting['desc'] ) {
					$setting['desc'] = __( 'Enable', 'nashenski-commerce' );
				}
				break;

			case 'select':
				$options = array();

				foreach ( (array) $field->choices() as $key => $option ) {
					$id             = is_array( $option ) && isset( $option['id'] ) ? (string) $option['id'] : (string) $key;
					$options[ $id ] = is_array( $option ) && isset( $option['label'] ) ? wp_strip_all_tags( $option['label'] ) : (string) $option;
				}

				$setting['type']    = 'select';
				$setting['class']   = 'wc-enhanced-select';
				$setting['options'] = $options;
				$setting['default'] = null !== $field->get_default() ? (string) $field->get_default() : (string) array_key_first( $options );
				break;

			case 'color':
				$setting['type']    = 'color';
				$setting['default'] = (string) $field->get_default();
				// Documents that follow TokenForge print its palette: the field shows that colour.
				$shown = 'documents' === $field->area() ? \Nashenski\Documents\Pdf_Style::shown_color( $field->field_name() ) : null;
				if ( null !== $shown ) {
					$setting['value'] = $shown;
				}
				break;

			case 'image':
				$setting['type'] = 'nashenski_image';
				break;

			case 'methods':
				$setting['type']    = 'nashenski_methods';
				$setting['choices'] = (array) $field->get_choices();
				break;

			case 'multi':
			case 'multi_two':
				$setting['type']   = 'nashenski_rows';
				$setting['two']    = 'multi_two' === $field->kind();
				$setting['labels'] = $field->row_field_kinds();
				break;

			default:
				$subtype         = method_exists( $field, 'input_kind' ) ? $field->input_kind() : 'text';
				$rules           = (string) $field->rules();
				$setting['type'] = in_array( $subtype, array( 'password', 'number' ), true ) ? $subtype : ( false !== strpos( $rules, 'email' ) ? 'email' : 'text' );

				if ( null !== $field->get_default() ) {
					$setting['default'] = $field->get_default();
				}

				$setting['nashenski_rules'] = $rules;

				$place = self::place( $id );
				if ( $place && self::is_secret( $place[0], $place[1], $setting['type'] ) && '' !== (string) Settings::by_id( $id, '' ) ) {
					$setting['value'] = self::SECRET_MASK;
				}
				break;
		}

		return array_merge( $setting, $field->get_wc() );
	}

	/**
	 * Whether a setting holds a login, key or secret (the screen shows a mask for it, WP-CLI the
	 * word "set"). A choice is no secret, even when its key reads like one.
	 *
	 * @param string $area Area.
	 * @param string $key  Key.
	 * @param string $type WooCommerce setting type, when known.
	 * @return bool
	 */
	public static function is_secret( string $area, string $key, string $type = '' ): bool {
		if ( '' === $area || in_array( $type, array( 'select', 'multiselect', 'checkbox' ), true ) ) {
			return false;
		}

		return 'password' === $type || (bool) preg_match( '/(key|token|secret|password|account_user|account_id)$/', $key );
	}

	/**
	 * Whether a value passes the rules its setting declares: "required", "email", "digits" and "eik", and a
	 * number field is never negative. A required setting that was never filled in may stay empty;
	 * only wiping a saved value fails, unless it is a secret (a login or key can be cleared on purpose).
	 *
	 * @param mixed $value Value.
	 * @param array $row   Setting, as all() gives it or as the screen has it.
	 * @return bool
	 */
	public static function valid( $value, array $row ): bool {
		$place = self::place( $row['id'] ?? '' );
		if ( null === $place ) {
			return true;
		}

		$rules = array_filter( explode( '|', (string) ( $row['nashenski_rules'] ?? '' ) ) );

		if ( 'number' === ( $row['type'] ?? '' ) ) {
			$rules[] = 'amount';
		}

		if ( ! $rules || ! is_string( $value ) ) {
			return true;
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return ! in_array( 'required', $rules, true ) || self::is_secret( $place[0], $place[1], (string) ( $row['type'] ?? '' ) ) || '' === trim( (string) Settings::by_id( $row['id'], '' ) );
		}

		return ( ! in_array( 'email', $rules, true ) || is_email( $text ) )
			&& ( ! in_array( 'digits', $rules, true ) || ctype_digit( $text ) )
			&& ( ! in_array( 'eik', $rules, true ) || \Nashenski\Checkout\Company_Fields::is_eik( str_replace( ' ', '', $text ) ) )
			&& ( ! in_array( 'amount', $rules, true ) || '' !== \Nashenski\Pricing\Price_Lists::non_negative( $text ) );
	}

	/**
	 * After settings of these areas were saved: the screen parts check their logins and fill
	 * profile data (nashenski_settings_saved, once per area).
	 *
	 * @param array $areas Areas.
	 */
	public static function saved( array $areas ): void {
		// The listeners are the screen parts: build them all, so each one hears its area.
		array_map( array( Screens::class, 'part' ), array_keys( array_filter( Screens::parts() ) ) );

		foreach ( array_unique( $areas ) as $area ) {
			do_action( 'nashenski_settings_saved', $area );
		}
	}
}
