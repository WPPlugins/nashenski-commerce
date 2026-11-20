<?php
/**
 * Bulgarisation Import.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Upgrade;

defined( 'ABSPATH' ) || exit;

/**
 * One-click import of settings, shipping zones and order data saved by
 * Bulgarisation for WooCommerce (4.x and 5.x).
 *
 * Old data uses the "woo_bg" prefix (up to 4.x) or "bulgarisation" (5.0 on). The upgrade engine runs
 * it with the source woo_bg: the prefix becomes ours, then the legacy name file gives the 16A name.
 * Settings and order meta are copied (the old rows stay). Shipping zone methods and the method ID
 * stored on old orders' shipping lines are switched to our IDs, so existing zones and labels keep working.
 */
class Bulgarisation_Import {
	const OLD         = array( 'woo_bg', 'bulgarisation' );
	const NEW         = 'nashenski';
	const DONE_OPTION = 'nashenski_migrated_from_woo_bg';
	const ACTION      = 'nashenski_import_woo_bg';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Has old data.
	 *
	 * @return string Result.
	 */
	public static function has_old_data() {
		global $wpdb;

		$found = wp_cache_get( 'has_old_data', 'nashenski' );

		if ( false === $found ) {
			$found = 'no';

			foreach ( self::OLD as $old ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- options by name prefix; no WordPress API lists them.
				if ( $wpdb->get_var( $wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name LIKE %s LIMIT 1', $wpdb->options, $wpdb->esc_like( $old . '_settings_' ) . '%' ) ) ) {
					$found = 'yes';
					break;
				}
			}

			wp_cache_set( 'has_old_data', $found, 'nashenski', HOUR_IN_SECONDS );
		}

		return 'yes' === $found;
	}

	/**
	 * Notice.
	 */
	public static function notice() {
		// WooCommerce hides admin notices on its own pages, so our settings page renders this inside its content.
		if ( \Nashenski\Settings\Page_Links::is_current() ) {
			return;
		}

		self::render();
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$done = get_option( self::DONE_OPTION );

		if ( $done && \Nashenski\Core\Request::notice_arg( 'nashenski_imported' ) && ! empty( $done['report'] ) ) {
			$r = $done['report'];
			?>
			<div class="notice notice-success is-dismissible">
				<p>
					<?php
					echo esc_html(
						sprintf(
						/* translators: 1: settings, 2: shipping method settings, 3: shipping zone methods, 4: order shipping lines, 5: order data rows */
							__( 'Import finished: %1$d settings, %2$d shipping method settings, %3$d shipping zone methods, %4$d order shipping lines and %5$d order data rows.', 'nashenski-commerce' ),
							$r['settings'] ?? 0,
							$r['shipping_options'] ?? 0,
							$r['zone_methods'] ?? 0,
							$r['order_shipping_lines'] ?? 0,
							$r['order_meta'] ?? Upgrade::state()['rows'] // Order data is copied in the background: rows so far.
						)
					);
					?>
				</p>
			</div>
			<?php
			return;
		}

		// Data still to import is listed in the import notice (Import_Sources) and on the Help page.
	}

	/**
	 * Handle.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );

		// The import would replace the running data update and leave the orders after its cursor uncopied.
		if ( ! Upgrade::ready() ) {
			wp_die(
				esc_html( Upgrade::blocked_notice() ),
				'',
				array(
					'response'  => 503,
					'back_link' => true,
				)
			);
		}

		// A second run would overwrite options such as the next invoice numbers.
		if ( ! get_option( self::DONE_OPTION ) ) {
			try {
				$report = Upgrade::begin( 'woo_bg' );
				// The old plugin's documents sit in a public folder; move them into the private one.
				\Nashenski\Documents\Storage::schedule_migration( true );
				update_option(
					self::DONE_OPTION,
					array(
						'time'   => time(),
						'report' => $report,
					),
					false
				);
			} catch ( \RuntimeException $e ) {
				Engine::log( $e->getMessage(), 'error' );
			}
		}

		$back = wp_get_referer() ? wp_get_referer() : \Nashenski\Settings\Page_Links::url();
		wp_safe_redirect( \Nashenski\Core\Request::notice_url( add_query_arg( 'nashenski_imported', 1, $back ) ) );
		exit;
	}

	/**
	 * Bulgarisation for WooCommerce and its Pro add-on, wherever they are installed: file => name.
	 *
	 * @return array
	 */
	public static function plugin_files() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins = array();

		foreach ( get_plugins() as $file => $plugin ) {
			if ( in_array( $plugin['Name'], array( 'Bulgarisation for WooCommerce', 'Bulgarisation for WooCommerce - Pro' ), true ) ) {
				$plugins[ $file ] = $plugin['Name'];
			}
		}

		return $plugins;
	}

	/**
	 * The part of the engine's sync step only Bulgarisation has: its shipping method settings under our
	 * method ids, the zone methods and old order lines switched to our ids, its invoice choice. The
	 * settings themselves go through the legacy name file in the engine.
	 *
	 * @param string $old Old prefix.
	 * @return array Counts.
	 */
	public static function sync( $old ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import of the old plugin data; no WordPress API lists options by prefix.
		$names  = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'woocommerce_' . $old . '_' ) . '%' ) );
		$report = array( 'shipping_options' => 0 );

		foreach ( $names as $name ) {
			$value = Engine::swap_prefix( get_option( $name ), $old );

			// Shipping method titles customers see: "Woo BG - Econt" (4.x) or "Българизация - Еконт" (5.x) becomes "Econt".
			if ( is_array( $value ) && isset( $value['title'] ) && is_string( $value['title'] ) ) {
				$value['title'] = preg_replace( '/^(Woo BG|Българизация) - /u', '', $value['title'] );
			}

			// Imported values win over the defaults Nashenski writes on its first start.
			update_option( str_replace( $old, self::NEW, $name ), $value );
			++$report['shipping_options'];
		}

		// Shipping zone methods: woo_bg_econt -> nashenski_econt.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import of the old plugin data; no WordPress API for it.
		$report['zone_methods'] = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET method_id = REPLACE( method_id, %s, %s ) WHERE method_id LIKE %s', $wpdb->prefix . 'woocommerce_shipping_zone_methods', $old . '_', self::NEW . '_', $wpdb->esc_like( $old . '_' ) . '%' ) );

		// Shipping lines of existing orders, so labels can still be made for them (and their meta is ours to move).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import of the old plugin data; no WordPress API for it.
		$report['order_shipping_lines'] = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET meta_value = REPLACE( meta_value, %s, %s ) WHERE meta_key = 'method_id' AND meta_value LIKE %s", $wpdb->prefix . 'woocommerce_order_itemmeta', $old . '_', self::NEW . '_', $wpdb->esc_like( $old . '_' ) . '%' ) );

		self::invoice_settings( $old );

		return $report;
	}

	/**
	 * Bulgarisation's "When to generate invoices?" ({prefix}_settings_invoice_invoices: disable,
	 * only_fields, only_for_company or always) becomes "Enable invoices" and "How to issue invoices".
	 * Its invoiced orders were in the NRA audit file while its "Enable N-18"
	 * ({prefix}_settings_invoice_nra_n18) was on. A prefix that saved no choice changes nothing.
	 *
	 * @param string $old Old prefix.
	 */
	public static function invoice_settings( $old ) {
		$invoices = get_option( $old . '_settings_invoice_invoices' );
		$in_nra   = 'yes' === get_option( $old . '_settings_invoice_nra_n18' );

		if ( false !== $invoices ) {
			\Nashenski\Documents\Mode::save( \Nashenski\Documents\Mode::from_old( $invoices, $in_nra ) );
		}
	}
}
