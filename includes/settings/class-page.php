<?php
/**
 * Settings page.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Nashenski settings as a native tab in WooCommerce > Settings.
 *
 * The screen itself (sections, cards, notes, field types, sanitizers) is Screen; this tab hosts it,
 * and WooCommerce renders and saves the rows with its own settings API. The public methods stay
 * here for Nashenski Pro and older callers.
 */
class Page extends \WC_Settings_Page {
	const TAB    = Page_Links::TAB;
	const RELOAD = Screen::RELOAD;

	/**
	 * Courier options shown under "More options" (closed): keys by box.
	 */
	const MORE_OPTIONS = Screen::MORE_OPTIONS;

	/**
	 * Sender details built with the courier account box; shown in the "Where you send from" box.
	 */
	const SENDER_FIELDS = Screen::SENDER_FIELDS;

	/**
	 * Shown in place of a saved login, key or secret (Catalog::SECRET_MASK).
	 */
	const SECRET_MASK = Catalog::SECRET_MASK;

	/**
	 * The screen this tab shows, made on first use.
	 *
	 * @var Screen|null
	 */
	private $screen = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id    = self::TAB;
		$this->label = __( 'Nashenski Commerce', 'nashenski-commerce' );

		parent::__construct();

		foreach ( Screen::FIELD_TYPES as $type ) {
			add_action( 'woocommerce_admin_field_' . $type, array( Screen::class, 'output_field' ) );
		}

		foreach ( Screen::SANITIZERS as list( $priority, $sanitizer ) ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option', $sanitizer, $priority, 3 );
		}
	}

	/**
	 * The screen.
	 *
	 * @return Screen
	 */
	private function screen() {
		$this->screen ??= new Screen();

		return $this->screen;
	}

	/**
	 * Get own sections.
	 *
	 * @return mixed Result.
	 */
	protected function get_own_sections() {
		return $this->screen()->sections();
	}

	/**
	 * Get settings for section core.
	 *
	 * @param mixed $section_id Section id.
	 * @return mixed Result.
	 */
	protected function get_settings_for_section_core( $section_id ) {
		return $this->screen()->settings( $section_id );
	}

	/**
	 * Output more.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_more( $value ) {
		Screen::output_more( $value );
	}

	/**
	 * Output cols.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_cols( $value ) {
		Screen::output_cols( $value );
	}

	/**
	 * Opens a card with its head, or closes it.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_box( $value ) {
		Screen::output_box( $value );
	}

	/**
	 * Brand strip, flag line and the section tabs: WooCommerce's sections (Nashenski Pro's too) and links.
	 */
	public function output_sections() {
		global $current_section;

		$this->screen()->header(
			$this->get_sections(),
			(string) $current_section,
			function ( $id ) {
				return admin_url( 'admin.php?page=wc-settings&tab=' . $this->id . '&section=' . sanitize_title( $id ) );
			}
		);
	}

	/**
	 * Output.
	 */
	public function output() {
		global $current_section;

		$fields = function () {
			parent::output();
		};

		if ( ! $this->screen()->body( (string) $current_section, $fields ) ) {
			$GLOBALS['hide_save_button'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own switch for its Save button.
		}
	}

	/**
	 * Save.
	 */
	public function save() {
		global $current_section;

		$store = function () {
			parent::save();
		};

		$this->screen()->save( (string) $current_section, $store );
	}

	/**
	 * Editable price list.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_price_list_field( $value ) {
		Screen::output_price_list( $value );
	}

	/**
	 * A login, key or secret: the mask posted back unchanged keeps the saved value.
	 *
	 * @param mixed $value     Value.
	 * @param array $option    Setting definition.
	 * @param mixed $raw_value Raw value.
	 * @return mixed
	 */
	public static function keep_secret( $value, $option, $raw_value ) {
		return Screen::keep_secret( $value, $option, $raw_value );
	}

	/**
	 * Server-side check of what a text field declares.
	 *
	 * @param mixed $value     Value.
	 * @param array $option    Setting definition.
	 * @param mixed $raw_value Raw value.
	 * @return mixed
	 */
	public static function sanitize_rules_field( $value, $option, $raw_value ) {
		return Screen::sanitize_rules_field( $value, $option, $raw_value );
	}

	/**
	 * Runs the sanitizers the settings screen runs on save.
	 *
	 * @param mixed $value  Value to clean.
	 * @param array $option Setting definition.
	 * @return mixed
	 */
	public static function sanitize_value( $value, $option ) {
		return Screen::sanitize_value( $value, $option );
	}

	/**
	 * Sanitize price list field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_price_list_field( $value, $option, $raw_value ) {
		return Screen::sanitize_price_list_field( $value, $option, $raw_value );
	}

	/**
	 * Price table field.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_rows_field( $value ) {
		Screen::output_rows( $value );
	}

	/**
	 * Sanitize rows field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_rows_field( $value, $option, $raw_value ) {
		return Screen::sanitize_rows_field( $value, $option, $raw_value );
	}

	/**
	 * Choices with a checkbox each.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_methods_field( $value ) {
		Screen::output_methods( $value );
	}

	/**
	 * Sanitize methods field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_methods_field( $value, $option, $raw_value ) {
		return Screen::sanitize_methods_field( $value, $option, $raw_value );
	}

	/**
	 * Image from the media library.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_image_field( $value ) {
		Screen::output_image( $value );
	}

	/**
	 * Sanitize image field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_image_field( $value, $option, $raw_value ) {
		return Screen::sanitize_image_field( $value, $option, $raw_value );
	}
}
