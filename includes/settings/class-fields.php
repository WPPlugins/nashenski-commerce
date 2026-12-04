<?php
/**
 * Setting rows printed and saved without WooCommerce.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Prints and saves setting rows in WooCommerce's settings format on shops without WooCommerce
 * (Fluent_Page). Only the row types the Nashenski screens make: title, sectionend, text, password,
 * number, email, color, select, checkbox (also in a checkboxgroup) and the custom types of
 * Screen::FIELD_TYPES. The markup keeps WooCommerce's classes (form-table, titledesc, forminp), which
 * admin.css and the scripts read. Saving follows WC_Admin_Settings::save_fields(), then Screen's
 * sanitizers.
 */
class Fields {

	/**
	 * Prints the rows.
	 *
	 * @param array $rows Setting rows.
	 */
	public static function output( array $rows ) {
		foreach ( $rows as $row ) {
			if ( ! isset( $row['type'] ) ) {
				continue;
			}

			$row += array(
				'id'          => '',
				'title'       => '',
				'desc'        => '',
				'desc_tip'    => false,
				'default'     => '',
				'class'       => '',
				'css'         => '',
				'placeholder' => '',
			);

			if ( in_array( $row['type'], Screen::FIELD_TYPES, true ) ) {
				Screen::output_field( $row );
			} elseif ( 'title' === $row['type'] ) {
				self::title( $row );
			} elseif ( 'sectionend' === $row['type'] ) {
				echo '</table>';
			} elseif ( 'checkbox' === $row['type'] ) {
				self::checkbox( $row );
			} elseif ( 'select' === $row['type'] ) {
				self::select( $row );
			} elseif ( in_array( $row['type'], array( 'text', 'password', 'number', 'email', 'color' ), true ) ) {
				self::input( $row );
			}
		}
	}

	/**
	 * Saves the posted rows as WooCommerce would: rows that are no option or are disabled are skipped,
	 * name[key] rows go into the array option name, merged into what is stored, a checkbox saves yes or
	 * no, text is cleaned, then Screen's sanitizers run and each option is written once.
	 *
	 * @param array $rows Setting rows.
	 * @param array $data Posted data, unslashed (Fluent_Page reads the named keys of $_POST).
	 */
	public static function save( array $rows, array $data ) {
		$update   = array();
		$autoload = array();

		foreach ( $rows as $row ) {
			if ( ! isset( $row['id'], $row['type'] ) || false === ( $row['is_option'] ?? true ) || ! empty( $row['custom_attributes']['disabled'] ) ) {
				continue;
			}

			$name = (string) $row['id'];
			$key  = '';

			if ( preg_match( '/^([^\[]+)\[([^\]]+)\]$/', $name, $part ) ) {
				list( , $name, $key ) = $part;
			}

			$raw   = '' === $key ? ( $data[ $name ] ?? null ) : ( $data[ $name ][ $key ] ?? null );
			$value = Screen::sanitize_value( self::value( $row, $raw ), $row, $raw );

			if ( null === $value ) {
				continue;
			}

			if ( '' === $key ) {
				$update[ $name ] = $value;
			} else {
				$update[ $name ] ??= get_option( $name, array() );
				$update[ $name ]   = is_array( $update[ $name ] ) ? $update[ $name ] : array();

				$update[ $name ][ $key ] = $value;
			}

			$autoload[ $name ] = isset( $row['autoload'] ) ? (bool) $row['autoload'] : true;
		}

		foreach ( $update as $name => $value ) {
			update_option( $name, $value, $autoload[ $name ] );
		}
	}

	/**
	 * The posted value in the form of its type, as WooCommerce reads it; null leaves the option as it is.
	 *
	 * @param array $row Setting row.
	 * @param mixed $raw Posted value, unslashed.
	 * @return mixed
	 */
	private static function value( array $row, $raw ) {
		switch ( $row['type'] ) {
			case 'checkbox':
				return '1' === $raw || 'yes' === $raw ? 'yes' : 'no';

			case 'select':
				$allowed = array_map( 'strval', array_keys( (array) ( $row['options'] ?? array() ) ) );

				if ( empty( $row['default'] ) && ! $allowed ) {
					return null;
				}

				return in_array( $raw, $allowed, true ) ? $raw : ( empty( $row['default'] ) ? $allowed[0] : $row['default'] );

			case 'password':
				// A password keeps every character; only the spaces around go.
				return is_string( $raw ) ? trim( $raw ) : null;

			case 'textarea':
				// Lines stay lines.
				return is_scalar( $raw ) ? sanitize_textarea_field( (string) $raw ) : self::clean( $raw );

			default:
				return self::clean( $raw );
		}
	}

	/**
	 * Cleans text as wc_clean() does: arrays item by item, other values as one line of text.
	 *
	 * @param mixed $raw Value.
	 * @return mixed
	 */
	private static function clean( $raw ) {
		if ( is_array( $raw ) ) {
			return array_map( array( self::class, 'clean' ), $raw );
		}

		return is_scalar( $raw ) ? sanitize_text_field( $raw ) : $raw;
	}

	/**
	 * The saved value of a row, or its default.
	 *
	 * @param array $row Setting row.
	 * @return mixed
	 */
	private static function current( array $row ) {
		return $row['value'] ?? \Nashenski\Core\Settings::by_id( (string) $row['id'], $row['default'] );
	}

	/**
	 * Prints the extra attributes of a row (disabled, min, step), escaped, inside the tag the caller has open.
	 *
	 * @param array $row Setting row.
	 */
	private static function print_attributes( array $row ) {
		foreach ( (array) ( $row['custom_attributes'] ?? array() ) as $name => $value ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}
	}

	/**
	 * The description and the help of a row as lines under the field. WooCommerce shows the help as a
	 * tooltip icon, which needs its own script; here it is a plain line, readable without a mouse.
	 *
	 * @param array $row Setting row.
	 * @return string
	 */
	private static function help( array $row ) {
		$desc = (string) $row['desc'];
		$tip  = true === $row['desc_tip'] ? $desc : ( empty( $row['desc_tip'] ) ? '' : (string) $row['desc_tip'] );
		$desc = true === $row['desc_tip'] ? '' : $desc;
		$out  = '';

		foreach ( array( $desc, $tip ) as $line ) {
			$out .= '' !== $line ? '<p class="description">' . wp_kses_post( $line ) . '</p>' : '';
		}

		return $out;
	}

	/**
	 * Opens a group: its title (the card head prints it on our screens), its description, the table.
	 *
	 * @param array $row Setting row.
	 */
	private static function title( array $row ) {
		if ( '' !== (string) $row['title'] ) {
			echo '<h2>' . esc_html( $row['title'] ) . '</h2>';
		}

		if ( '' !== (string) $row['desc'] ) {
			echo '<div id="' . esc_attr( sanitize_title( $row['id'] ) ) . '-description">' . wp_kses_post( wpautop( wptexturize( $row['desc'] ) ) ) . '</div>';
		}

		echo '<table class="form-table">';
	}

	/**
	 * A text, password, number, e-mail or colour field.
	 *
	 * @param array $row Setting row.
	 */
	private static function input( array $row ) {
		$color = 'color' === $row['type'];

		printf(
			'<tr><th scope="row" class="titledesc"><label for="%1$s">%2$s</label></th><td class="forminp forminp-%3$s"><input name="%1$s" id="%1$s" type="%4$s" style="%5$s" value="%6$s" class="%7$s" placeholder="%8$s"%9$s',
			esc_attr( $row['id'] ),
			esc_html( $row['title'] ),
			esc_attr( sanitize_title( $row['type'] ) ),
			esc_attr( $color ? 'text' : $row['type'] ),
			esc_attr( $row['css'] ),
			esc_attr( (string) self::current( $row ) ),
			esc_attr( trim( $row['class'] . ( $color ? ' colorpick' : '' ) ) ),
			esc_attr( $row['placeholder'] ),
			$color ? ' dir="ltr"' : ''
		);
		self::print_attributes( $row );
		echo '>' . wp_kses_post( self::help( $row ) ) . '</td></tr>';
	}

	/**
	 * A choice list.
	 *
	 * @param array $row Setting row.
	 */
	private static function select( array $row ) {
		$current = (string) self::current( $row );

		printf(
			'<tr><th scope="row" class="titledesc"><label for="%1$s">%2$s</label></th><td class="forminp forminp-select"><select name="%1$s" id="%1$s" style="%3$s" class="%4$s"',
			esc_attr( $row['id'] ),
			esc_html( $row['title'] ),
			esc_attr( $row['css'] ),
			esc_attr( $row['class'] )
		);
		self::print_attributes( $row );
		echo '>';

		foreach ( (array) ( $row['options'] ?? array() ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $current, (string) $key, false ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>' . wp_kses_post( self::help( $row ) ) . '</td></tr>';
	}

	/**
	 * A checkbox; a checkboxgroup ("start", "", "end") shares one table row.
	 *
	 * @param array $row Setting row.
	 */
	private static function checkbox( array $row ) {
		$group = $row['checkboxgroup'] ?? null;

		echo null === $group || 'start' === $group
			? '<tr><th scope="row" class="titledesc">' . esc_html( $row['title'] ) . '</th><td class="forminp forminp-checkbox"><fieldset>'
			: '<fieldset>';

		if ( '' !== (string) $row['title'] ) {
			echo '<legend class="screen-reader-text"><span>' . esc_html( $row['title'] ) . '</span></legend>';
		}

		$tip = true === $row['desc_tip'] ? (string) $row['desc'] : ( empty( $row['desc_tip'] ) ? '' : (string) $row['desc_tip'] );

		printf(
			'<label for="%1$s"><input name="%1$s" id="%1$s" type="checkbox" class="%2$s" value="1"%3$s',
			esc_attr( $row['id'] ),
			esc_attr( $row['class'] ),
			checked( self::current( $row ), 'yes', false )
		);
		self::print_attributes( $row );
		printf(
			'> %1$s</label>%2$s',
			true === $row['desc_tip'] ? '' : wp_kses_post( $row['desc'] ),
			'' !== $tip ? ' <p class="description">' . wp_kses_post( $tip ) . '</p>' : ''
		);

		echo null === $group || 'end' === $group ? '</fieldset></td></tr>' : '</fieldset>';
	}
}
