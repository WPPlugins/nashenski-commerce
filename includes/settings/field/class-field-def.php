<?php
/**
 * A setting as data, before the settings screen turns it into a WooCommerce setting.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Field;

defined( 'ABSPATH' ) || exit;

/**
 * Settings\Catalog::setting() reads these objects through their getters. A subclass only
 * names its type and the order of its constructor arguments; the values are cleaned here, once.
 */
abstract class Field_Def {

	/**
	 * Field type, as Settings_Page switches on it.
	 */
	const TYPE = '';

	/**
	 * Constructor arguments, in call order.
	 */
	const ARGS = array( 'name', 'title', 'help_text', 'validation_rules', 'desc' );

	/**
	 * Values a missing argument gets, other than an empty string.
	 */
	const DEFAULTS = array();

	/**
	 * Cleaned arguments by name, and the type. A class with no rules argument keeps rules null.
	 *
	 * @var array
	 */
	private $data = array( 'validation_rules' => null );

	/**
	 * Default value; null means none was given.
	 *
	 * @var mixed
	 */
	private $default_value = null;

	/**
	 * Extra keys merged over the WooCommerce setting (for example checkboxgroup).
	 *
	 * @var array
	 */
	private $wc = array();

	/**
	 * Settings area of the value; '' for a single option nashenski_{name}, null when not set (a field a
	 * filter added by its 0.21 group and name).
	 *
	 * @var string|null
	 */
	private $area = null;

	/**
	 * Takes the arguments in the order of static::ARGS; named arguments work too.
	 *
	 * @param mixed ...$args Arguments.
	 */
	public function __construct( ...$args ) {
		$given = static::DEFAULTS + array_fill_keys( static::ARGS, '' );

		foreach ( $args as $at => $value ) {
			$key = is_int( $at ) ? ( static::ARGS[ $at ] ?? null ) : $at;

			if ( null !== $key && array_key_exists( $key, $given ) ) {
				$given[ $key ] = $value;
			}
		}

		foreach ( $given as $key => $value ) {
			$this->data[ $key ] = self::clean( $key, $value );
		}

		$this->data['type'] = static::TYPE;
	}

	/**
	 * One argument as it is kept. The name is the key of the setting, so it is reduced to a slug; the
	 * title is escaped here, not when shown (WooCommerce does not encode an entity twice).
	 *
	 * @param string $key   Argument name.
	 * @param mixed  $value Value passed.
	 * @return mixed
	 */
	private static function clean( $key, $value ) {
		return match ( $key ) {
			'name', 'subtype'    => sanitize_title_with_dashes( $value ),
			'title'              => esc_html( $value ),
			'help_text', 'desc'  => $value ? wp_kses_post( $value ) : '',
			'options', 'choices' => self::choice_list( $value ),
			default              => $value,
		};
	}

	/**
	 * A choice list; anything else is a TypeError, as a list argument always was.
	 *
	 * @param array $choices Choices.
	 * @return array
	 */
	private static function choice_list( array $choices ) {
		return $choices;
	}

	/**
	 * A kept argument, for the subclasses' own getters.
	 *
	 * @param string $key Argument name.
	 * @return mixed
	 */
	protected function argument( $key ) {
		return $this->data[ $key ] ?? null;
	}

	/**
	 * Field type.
	 *
	 * @return string
	 */
	public function kind() {
		return $this->data['type'];
	}

	/**
	 * Key in the settings area (the option name without nashenski_ for a single option).
	 *
	 * @return string
	 */
	public function field_name() {
		return $this->argument( 'name' );
	}

	/**
	 * Settings area; '' for a single option, null when not set.
	 *
	 * @return string|null
	 */
	public function area() {
		return $this->area;
	}

	/**
	 * Sets the settings area.
	 *
	 * @param string $area Area, '' for a single option.
	 * @return static
	 */
	public function set_area( $area ) {
		$this->area = (string) $area;
		return $this;
	}

	/**
	 * Label, already escaped.
	 *
	 * @return string
	 */
	public function title() {
		return $this->argument( 'title' );
	}

	/**
	 * Tooltip text, '' for none.
	 *
	 * @return string
	 */
	public function help() {
		return $this->argument( 'help_text' );
	}

	/**
	 * Text shown with the input, '' for none.
	 *
	 * @return string
	 */
	public function description_text() {
		return $this->argument( 'desc' );
	}

	/**
	 * Rules as passed (required, email, digits joined with |); null or '' for none.
	 *
	 * @return mixed
	 */
	public function rules() {
		return $this->argument( 'validation_rules' );
	}

	/**
	 * Default value, null when none was given.
	 *
	 * @return mixed
	 */
	public function get_default() {
		return $this->default_value;
	}

	/**
	 * Extra WooCommerce setting keys.
	 *
	 * @return array
	 */
	public function get_wc() {
		return $this->wc;
	}

	/**
	 * Sets the default value.
	 *
	 * @param mixed $value Default.
	 * @return static
	 */
	public function set_default( $value ) {
		$this->default_value = $value;
		return $this;
	}

	/**
	 * Sets extra WooCommerce setting keys.
	 *
	 * @param array $wc Keys and values.
	 * @return static
	 */
	public function set_wc( array $wc ) {
		$this->wc = $wc;
		return $this;
	}
}
