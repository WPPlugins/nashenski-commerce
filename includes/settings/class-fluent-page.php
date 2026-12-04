<?php
/**
 * The settings page under the FluentCart menu.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The Nashenski settings on shops without WooCommerce: a page under the FluentCart menu with the same
 * header, sections, cards, jump menu and save bar as the WooCommerce tab (Screen), in the same
 * wrapper (#mainform, p.submit, .woocommerce-save-button) that admin.css and the scripts read. Fields
 * prints and saves the rows.
 */
class Fluent_Page {
	const SLUG  = 'nashenski-commerce';
	const NONCE = 'nashenski_fluent_settings';

	/**
	 * The screen this page shows.
	 *
	 * @var Screen
	 */
	private $screen;

	/**
	 * Hooks the menu item.
	 */
	public function __construct() {
		$this->screen = new Screen( false );

		// FluentCart fires it right after its own menu, so its parent item exists.
		add_action( 'fluent_cart/admin_submenu_added', array( $this, 'add_page' ) );
		// After WordPress checked access to the page and before it prints.
		add_action( 'admin_init', array( $this, 'load' ) );
	}

	/**
	 * Adds the page under FluentCart.
	 */
	public function add_page() {
		add_submenu_page( 'fluent-cart', __( 'Nashenski Commerce', 'nashenski-commerce' ), __( 'Nashenski Commerce', 'nashenski-commerce' ), $this->screen->capability(), self::SLUG, array( $this, 'output' ) );
	}

	/**
	 * The section on screen, from the address; one this shop does not show (or none) is the Overview.
	 *
	 * @return string
	 */
	private function section() {
		// Only picks what to show, nothing is changed; the form's nonce guards the save. Links from notices, the Help page and bookmarks carry no nonce.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks what to show.

		return array_key_exists( $section, $this->screen->sections() ) ? $section : '';
	}

	/**
	 * Before the page prints: the body class admin.css reads, and the save of a posted form.
	 */
	public function load() {
		if ( ! Page_Links::is_current() ) {
			return;
		}

		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'color_picker' ) );

		// Only a posted form saves; its nonce is checked below before anything is read or saved.
		if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return;
		}

		if ( ! current_user_can( $this->screen->capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$section = $this->section();
		$rows    = $this->screen->settings( $section );
		$posted  = array();

		// Only the keys the rows name are read, unslashed and cleaned by the type of the row, as WooCommerce's save_fields() does; Fields::save() then cleans the value again by its type.
		foreach ( $rows as $row ) {
			$id   = (string) ( $row['id'] ?? '' );
			$name = (string) strtok( $id, '[' );
			$key  = preg_match( '/\[([^\]]+)\]$/', $id, $part ) ? $part[1] : '';
			$type = (string) ( $row['type'] ?? '' );

			if ( '' === $name || ! isset( $_POST[ $name ] ) || ( '' !== $key && ! isset( $_POST[ $name ][ $key ] ) ) ) {
				continue;
			}

			if ( 'password' === $type ) {
				// A password keeps every character and is only trimmed (class-wc-admin-settings.php, case 'password'): sanitize_text_field would change a secret with < or %41 in it.
				$value = wp_unslash( '' === $key ? $_POST[ $name ] : $_POST[ $name ][ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is trimmed and kept whole, as WooCommerce does.
				$value = is_string( $value ) ? trim( $value ) : null;
			} elseif ( 'textarea' === $type ) {
				$value = map_deep( wp_unslash( '' === $key ? $_POST[ $name ] : $_POST[ $name ][ $key ] ), 'sanitize_textarea_field' );
			} else {
				$value = map_deep( wp_unslash( '' === $key ? $_POST[ $name ] : $_POST[ $name ][ $key ] ), 'sanitize_text_field' );
			}

			if ( '' === $key ) {
				$posted[ $name ] = $value;
			} else {
				$posted[ $name ][ $key ] = $value;
			}
		}

		$store = function () use ( $rows, $posted ) {
			Fields::save( $rows, $posted );
		};

		$this->screen->save( $section, $store );
		Screen::add_message( __( 'Your settings have been saved.', 'nashenski-commerce' ) );
	}

	/**
	 * WordPress's own colour picker for the colour fields (WooCommerce brings its own on its screen).
	 */
	public static function color_picker() {
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		// A pick of another colour fires a native input event, so the save bar (settings-layout.js) sees it;
		// the picker also reports a change when it starts, which must not count.
		wp_add_inline_script( 'wp-color-picker', 'jQuery( function ( $ ) { $( ".colorpick" ).wpColorPicker( { change: function ( e, ui ) { if ( ui.color.toString().toLowerCase() !== String( e.target.defaultValue ).toLowerCase() ) { e.target.dispatchEvent( new Event( "input", { bubbles: true } ) ); } } } ); } );' );
	}

	/**
	 * Marks the page for admin.css.
	 *
	 * @param string $classes Body classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		return $classes . ' nashenski-settings-page';
	}

	/**
	 * The page: header and section tabs, the notes of a save, the section and the Save button.
	 */
	public function output() {
		$section = $this->section();
		$fields  = function () use ( $section ) {
			Fields::output( $this->screen->settings( $section ) );
		};
		?>
		<div class="wrap">
			<form method="post" id="mainform" action="" enctype="multipart/form-data" data-nashenski-own-save>
				<h1 class="screen-reader-text"><?php esc_html_e( 'Nashenski Commerce', 'nashenski-commerce' ); ?></h1>
				<?php
				$this->screen->header( $this->screen->sections(), $section, array( Page_Links::class, 'url' ) );

				foreach ( Screen::notes() as $kind => $texts ) {
					foreach ( $texts as $text ) {
						echo '<div class="' . esc_attr( $kind ) . ' inline"><p><strong>' . esc_html( $text ) . '</strong></p></div>';
					}
				}

				$save = $this->screen->body( $section, $fields );

				wp_nonce_field( self::NONCE );

				// WordPress's own button in p.submit, with the class the save bar looks for (settings-layout.js).
				if ( $save ) {
					submit_button( __( 'Save changes', 'nashenski-commerce' ), 'primary woocommerce-save-button', 'save' );
				}
				?>
			</form>
		</div>
		<?php
	}
}
