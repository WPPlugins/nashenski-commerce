<?php
/**
 * Common part of the settings tabs: name, slug, fields and the field table builder.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Settings\Field\Color_Def;
use Nashenski\Settings\Field\Image_Def;
use Nashenski\Settings\Field\Methods_Def;
use Nashenski\Settings\Field\Rows_Def;
use Nashenski\Settings\Field\Paired_Rows_Def;
use Nashenski\Settings\Field\Choice_Def;
use Nashenski\Settings\Field\Text_Def;
use Nashenski\Settings\Field\Toggle_Def;

defined( 'ABSPATH' ) || exit;

/**
 * A screen part describes its settings as a table (box => key => spec) and builds the field
 * objects with build(); each field carries its area and key. The page and Catalog read fields()
 * after build_fields().
 */
abstract class Area_Schema {

	/**
	 * Settings area of the fields; a spec may name another (key area), or '' for a single option.
	 */
	const AREA = '';

	/**
	 * Field class by spec type; text, number and password are Text_Field subtypes.
	 */
	private const KINDS = array(
		'check'     => Toggle_Def::class,
		'select'    => Choice_Def::class,
		'methods'   => Methods_Def::class,
		'multi'     => Rows_Def::class,
		'multi_two' => Paired_Rows_Def::class,
		'color'     => Color_Def::class,
		'image'     => Image_Def::class,
	);

	/**
	 * Tab name, escaped.
	 *
	 * @var string
	 */
	protected $tab_name = '';

	/**
	 * Tab slug: the key Settings_Page files the tab under.
	 *
	 * @var string
	 */
	protected $slug = '';

	/**
	 * Box => list of fields, filled by build_fields().
	 *
	 * @var array
	 */
	protected $fields = array();

	/**
	 * Tab name.
	 *
	 * @return string
	 */
	public function screen_title() {
		return $this->tab_name;
	}

	/**
	 * Tab slug.
	 *
	 * @return string
	 */
	public function screen_slug() {
		return $this->slug;
	}

	/**
	 * Box => list of fields; empty until build_fields() ran.
	 *
	 * @return array
	 */
	public function fields() {
		return $this->fields;
	}

	/**
	 * Names the tab.
	 *
	 * @param string $name Shown name.
	 * @param string $slug Slug.
	 */
	protected function name_tab( $name, $slug ) {
		$this->tab_name = esc_html( $name );
		$this->slug     = rawurlencode( $slug );
	}

	/**
	 * Field objects from a table: box => key => spec. A spec is either a short list
	 * ( type, title, description ) or keys: type (check, select, methods, multi, multi_two,
	 * color, image, or text, number, password; text when left out), title, help, desc,
	 * rules, choices (select and methods), config (multi), default, wc, area (static::AREA
	 * when left out; '' for a single option nashenski_{key}).
	 *
	 * @param array $table Groups of specs.
	 * @return array Box => list of fields.
	 */
	protected static function build( array $table ) {
		$groups = array();

		foreach ( $table as $group => $specs ) {
			$groups[ $group ] = array();

			foreach ( $specs as $name => $spec ) {
				$groups[ $group ][] = self::make( (string) $name, $spec )->set_area( $spec['area'] ?? static::AREA );
			}
		}

		return $groups;
	}

	/**
	 * One field object from its spec.
	 *
	 * @param string $name Key.
	 * @param array  $spec Spec.
	 * @return \Nashenski\Settings\Field\Field_Def
	 */
	private static function make( $name, array $spec ) {
		if ( isset( $spec[0] ) ) {
			$spec += array(
				'type'  => $spec[0],
				'title' => $spec[1],
				'desc'  => $spec[2] ?? '',
			);
		}

		$type  = $spec['type'] ?? 'text';
		$class = self::KINDS[ $type ] ?? Text_Def::class;
		$args  = array(
			'name'             => $name,
			'title'            => $spec['title'],
			'help_text'        => $spec['help'] ?? '',
			'validation_rules' => $spec['rules'] ?? '',
			'desc'             => $spec['desc'] ?? '',
			'options'          => $spec['choices'] ?? array(),
			'choices'          => $spec['choices'] ?? array(),
			'fields_types'     => $spec['config'] ?? array(),
			'subtype'          => $type,
		);
		$field = new $class( ...array_intersect_key( $args, array_flip( $class::ARGS ) ) );

		if ( array_key_exists( 'default', $spec ) ) {
			$field->set_default( $spec['default'] );
		}

		return isset( $spec['wc'] ) ? $field->set_wc( $spec['wc'] ) : $field;
	}

	/**
	 * Specs of the waybill options the couriers share, in the order asked for.
	 *
	 * @param string ...$names Keys: sender_name, sender_phone, variations_in_contents, auto_waybill, insure, locker_size.
	 * @return array Key => spec.
	 */
	protected static function courier_options( ...$names ) {
		$all = array(
			'sender_name'            => array( 'title' => __( 'Name', 'nashenski-commerce' ) ),
			'sender_phone'           => array( 'title' => __( 'Phone', 'nashenski-commerce' ) ),
			'variations_in_contents' => array( 'check', __( 'Variation details on the waybill', 'nashenski-commerce' ), __( 'Adds the variation details to the waybill. Use it only when the printed waybill lacks them.', 'nashenski-commerce' ) ),
			'auto_waybill'           => array( 'check', __( 'Create the waybill when the order is placed', 'nashenski-commerce' ), __( 'Tries to create the waybill right after checkout and adds the tracking number to the order email.', 'nashenski-commerce' ) ),
			'insure'                 => array( 'check', __( 'Declared value for COD orders', 'nashenski-commerce' ), __( 'Puts a declared value on the waybill of cash on delivery orders.', 'nashenski-commerce' ) ),
			'locker_size'            => array( 'check', __( 'Calculate the box size', 'nashenski-commerce' ), __( 'Works out the length, width and height of the parcel box.', 'nashenski-commerce' ) ),
		);

		return array_merge( array_flip( $names ), array_intersect_key( $all, array_flip( $names ) ) );
	}

	/**
	 * Specs of another area than static::AREA.
	 *
	 * @param string $area  Area, '' for single options.
	 * @param array  $specs Key => spec.
	 * @return array
	 */
	protected static function in_area( $area, array $specs ) {
		return array_map( fn( $spec ) => array( 'area' => $area ) + $spec, $specs );
	}

	/**
	 * Title of a courier's sender box.
	 *
	 * @return array
	 */
	protected static function sender_box() {
		return array(
			'title' => __( 'Where you send from', 'nashenski-commerce' ),
			'desc'  => __( 'The sender details on your labels and the place you send parcels from.', 'nashenski-commerce' ),
		);
	}

	/**
	 * Marks a run of checkboxes as one row on the screen (WooCommerce checkboxgroup).
	 *
	 * @param array $specs Key => spec.
	 * @return array
	 */
	protected static function checkbox_row( array $specs ) {
		$first = array_key_first( $specs );
		$last  = array_key_last( $specs );

		foreach ( $specs as $name => $spec ) {
			$place                = $name === $first ? 'start' : ( $name === $last ? 'end' : '' );
			$specs[ $name ]['wc'] = array( 'checkboxgroup' => $place );
		}

		return $specs;
	}

	/**
	 * Saves whether a courier login works and, when it does, fills the sender fields that are still empty.
	 *
	 * @param string   $courier   Courier.
	 * @param object   $profile   Profile client of the courier.
	 * @param callable $sender    Gives key => value in the courier's area; asked only when the login works.
	 * @param bool     $blank_too Also write a value that is empty.
	 */
	protected static function store_login( $courier, $profile, $sender, $blank_too = false ) {
		$works = $profile->verify_login( true );

		\Nashenski\Core\Settings::set_single( 'state_login_' . $courier, $works );

		$fill = $works ? array_filter(
			$sender(),
			static fn( $value, $key ) => empty( \Nashenski\Core\Settings::courier( $courier, $key ) ) && ( $blank_too || ! empty( $value ) ),
			ARRAY_FILTER_USE_BOTH
		) : array();

		array_walk( $fill, static fn( $value, $key ) => \Nashenski\Core\Settings::set( 'courier_' . $courier, $key, $value ) );
	}
}
