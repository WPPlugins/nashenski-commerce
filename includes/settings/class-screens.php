<?php
/**
 * Routes the settings screen: the WooCommerce settings tab, its tab objects, old addresses.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Built on every request by Plugin::load_classes(). It adds no menu of its own: the settings
 * live in WooCommerce > Settings > Nashenski Commerce (Settings_Page), which checks the
 * capability itself.
 */
class Screens {

	/**
	 * Tab objects made in this request, by class. A tab hooks its own field parts when built,
	 * so a second object would add its fields twice.
	 *
	 * @var array
	 */
	private static $made = array();

	/**
	 * Hooks the settings page, the AJAX handlers and the redirects of old addresses.
	 */
	public function __construct() {
		add_action( 'wp_loaded', array( self::class, 'on_theme_ready' ) );
		add_filter( 'woocommerce_get_settings_pages', array( self::class, 'add_settings_page' ) );
		// WordPress refuses an unknown admin page before admin_init, so the old page is caught here.
		add_action( 'admin_page_access_denied', array( self::class, 'redirect_old_page' ) );
		// Before WooCommerce warns about an unknown tab.
		add_action( 'admin_init', array( self::class, 'redirect_wrong_tab' ) );
		add_filter( 'admin_footer_text', array( self::class, 'rating_text' ), 99 );
	}

	/**
	 * On wp_loaded (the name is older than the hook): the AJAX handlers, and the Connectix and
	 * NepoStop uploads when they are turned on.
	 */
	public static function on_theme_ready() {
		new Admin_Requests();

		if ( 'yes' === \Nashenski\Core\Settings::get( 'checks', 'connectix_share_waybills' ) ) {
			new \Nashenski\Checks\Connectix_Sharing();
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'checks', 'nepostop_share_waybills' ) ) {
			new \Nashenski\Checks\Nepostop_Sharing();
		}
	}

	/**
	 * Adds the Nashenski Commerce tab to WooCommerce > Settings.
	 *
	 * @param array $pages Settings pages.
	 * @return array
	 */
	public static function add_settings_page( $pages ) {
		$pages[] = new Page();

		return $pages;
	}

	/**
	 * The screen parts of the features that are on, in screen order, one object per class in
	 * a request. Only the string "yes" turns a feature on.
	 *
	 * @return array
	 */
	public static function screens() {
		return apply_filters( 'nashenski_settings_areas', array_map( array( self::class, 'part' ), array_keys( array_filter( self::parts() ) ) ) );
	}

	/**
	 * The one object of a screen part class in this request.
	 *
	 * @param string $name Class.
	 * @return object
	 */
	public static function part( $name ) {
		self::$made[ $name ] ??= new $name();

		return self::$made[ $name ];
	}

	/**
	 * Every screen part class, in screen order, and whether its feature is on.
	 *
	 * @return array Class => bool.
	 */
	public static function parts() {
		$documents = 'yes' === \Nashenski\Core\Settings::get( 'modules', 'documents' );

		return array(
			\Nashenski\Settings\Schema\Modules_Schema::class => true,
			\Nashenski\Settings\Schema\Documents_Schema::class => $documents,
			\Nashenski\Accounting\Export_Screen::class     => $documents,
			// Customer countries applies with or without a courier, so its screen is always there.
			\Nashenski\Settings\Schema\Shipping_Schema::class => true,
			\Nashenski\Settings\Schema\Checkout_Schema::class => true,
			\Nashenski\Settings\Schema\Econt_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'modules', 'econt' ),
			\Nashenski\Settings\Schema\Speedy_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'modules', 'speedy' ),
			\Nashenski\Settings\Schema\Boxnow_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'modules', 'boxnow' ),
			\Nashenski\Settings\Schema\Pigeon_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'modules', 'pigeon' ),
			\Nashenski\Settings\Schema\Checks_Connectix_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'checks', 'connectix' ),
			\Nashenski\Settings\Schema\Checks_Nepostop_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'checks', 'nepostop' ),
			\Nashenski\Settings\Schema\Checks_Nekorekten_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'checks', 'nekorekten' ),
			\Nashenski\Settings\Schema\Quick_Order_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'modules', 'quick_order' ),
			\Nashenski\Settings\Schema\Carts_Schema::class => 'yes' === \Nashenski\Core\Settings::get( 'modules', 'carts' ),
		);
	}

	/**
	 * The settings tab was called nashenski_commerce; its links go to the new tab, same section.
	 */
	public static function redirect_wrong_tab() {
		global $plugin_page, $current_tab, $current_section;

		if ( 'wc-settings' !== $plugin_page || 'nashenski_commerce' !== $current_tab ) {
			return;
		}

		wp_safe_redirect( Page_Links::url( sanitize_key( (string) $current_section ) ) );
		exit;
	}

	/**
	 * The settings were once their own page (admin.php?page=nashenski); its links go to the tab.
	 */
	public static function redirect_old_page() {
		global $plugin_page;

		if ( 'nashenski' === $plugin_page ) {
			wp_safe_redirect( Page_Links::url() );
			exit;
		}
	}

	/**
	 * On our settings screen the footer asks for a rating.
	 *
	 * @param string $footer_text WordPress footer text.
	 * @return string
	 */
	public static function rating_text( $footer_text ) {
		if ( ! Page_Links::is_current() ) {
			return $footer_text;
		}

		$stars = sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer" class="nashenski-rate-us" aria-label="%s">%s</a>',
			esc_url( 'https://wordpress.org/support/plugin/nashenski-commerce/reviews?rate=5#new-post' ),
			esc_attr__( 'five star', 'nashenski-commerce' ),
			esc_html( '★★★★★' )
		);

		/* translators: 1: plugin name, 2: link with five stars */
		return sprintf( esc_html__( 'Enjoying %1$s? A %2$s review helps us a lot. Thank you!', 'nashenski-commerce' ), '<strong>' . esc_html__( 'Nashenski Commerce', 'nashenski-commerce' ) . '</strong>', $stars );
	}

	/**
	 * Prints a view of includes/orders/views with $data and $order set; nothing when the
	 * part does not exist. Callers buffer the output.
	 *
	 * @param string $fragment Part name, such as waybill-column.
	 * @param array  $atts     Keys data and order.
	 */
	public static function print_part( $fragment, $atts = array() ) {
		$file = dirname( __DIR__ ) . '/orders/views/' . sanitize_key( $fragment ) . '.php';

		if ( ! is_readable( $file ) ) {
			return;
		}

		$data  = $atts['data'] ?? array();
		$order = $atts['order'] ?? null;

		include $file;
	}
}
