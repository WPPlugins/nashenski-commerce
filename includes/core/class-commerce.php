<?php
/**
 * The plugin: starts every part, keeps the stored data up to date, and loads the admin scripts.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
class Commerce {

	const RELEASE = '0.26.5';

	/**
	 * WP-Cron job of the 0.21.8 step that reads the order lines.
	 */
	const REMOVE_SHIPPING_JOB = 'nashenski_job_delivery_line_removal';

	/**
	 * Courier slugs, in display order.
	 */
	const COURIERS = array( 'econt', 'speedy', 'boxnow', 'pigeon' );

	/**
	 * The plugin.
	 *
	 * @var Commerce|null
	 */
	protected static $instance = null;

	/**
	 * The courier and customer-check clients.
	 *
	 * @var Registry
	 */
	protected $services;

	/**
	 * Keeps the registry.
	 *
	 * @param Registry $services Services.
	 */
	public function __construct( Registry $services ) {
		$this->services = $services;
	}

	/**
	 * The plugin, made on the first call (which needs the registry).
	 *
	 * @param Registry|null $services Services.
	 * @return Commerce
	 * @throws \Exception On a first call without a registry.
	 */
	public static function app( ?Registry $services = null ) {
		if ( null === self::$instance ) {
			if ( null === $services ) {
				throw new \Exception( 'The plugin has not started' );
			}
			self::$instance = new self( $services );
		}

		return self::$instance;
	}

	/**
	 * Services.
	 *
	 * @return Registry
	 */
	public function services() {
		return $this->services;
	}

	/**
	 * Address of the plugin folder, with a trailing slash.
	 *
	 * @return string
	 */
	public function base_url() {
		return plugin_dir_url( dirname( __DIR__, 2 ) . '/nashenski-commerce.php' );
	}

	/**
	 * Path of the plugin folder, with a trailing slash.
	 *
	 * @return string
	 */
	public function base_path() {
		return plugin_dir_path( dirname( __DIR__, 2 ) . '/nashenski-commerce.php' );
	}

	/**
	 * Starts the plugin.
	 */
	public function boot() {
		if ( \Nashenski\Store\Shops::has_woo() ) {
			$this->boot_woo();
		} else {
			$this->boot_fluent();
		}
		if ( \Nashenski\Store\Shops::has_fluent() ) {
			// FluentCart runs its own checkout, so its courier carriers come in beside WooCommerce too.
			add_filter( 'fluent_cart/shipping/carrier_providers', array( \Nashenski\Courier\Fluent_Carrier::class, 'register' ) );
			add_filter( 'fluent_cart/shipping/available_rates', array( \Nashenski\Courier\Fluent_Carrier::class, 'order_rates' ) );
			\Nashenski\Checkout\Fluent_Pickers::start();
			\Nashenski\Checkout\Fluent_Look::start();
			\Nashenski\Courier\Fluent_Waybills::start();
			\Nashenski\Courier\Fluent_Fee::start();
			\Nashenski\Checkout\Fluent_Minimum_Order::start();
			add_action( 'admin_init', array( Text::class, 'shop_ajax_locale' ) );
			\Nashenski\Carts\Fluent_Carts::start();
			\Nashenski\Checkout\Fluent_Company::start();
			\Nashenski\Documents\Fluent_Documents::start();
			\Nashenski\Documents\Fluent_Rebuild::start();
			\Nashenski\Checks\Fluent_Phone_Checks::start();
			\Nashenski\Orders\Courier_Info::start_fluent();
			\Nashenski\Orders\Cancel_Note::start_fluent();
			\Nashenski\Pricing\Fluent_Price_Fix::start();
			\Nashenski\Orders\Fluent_Waybill_List::start();
			\Nashenski\Orders\Fluent_Couriers_Report::start();
			\Nashenski\Orders\Fluent_Delivery_Filter::start();
			if ( \Nashenski\Documents\Mode::enabled() ) {
				\Nashenski\Orders\Fluent_Vies_Recheck::start();
			}
		}
		// Opt-in: nothing is hooked until the shop turns it on and saves a key.
		\Nashenski\Checkout\Company_Lookup::start();
		// With any shop. On a shop without WooCommerce (FluentCart only) the settings and the carriers start so
		// far: the other FluentCart parts come in with their phases (docs/plans/fluentcart.md). The public
		// `nashenski_services_ready` and `nashenski_modules_started` actions fire only with WooCommerce,
		// because Nashenski Pro listens to them and needs it.
		\Nashenski\Coupons\Credit::start();
		Pro_Handshake::start();
		\Nashenski\Courier\Quote_Errors::start();
		add_filter( 'robots_txt', array( __CLASS__, 'hide_documents_from_robots' ), 99, 1 );
		add_filter( 'rest_attachment_query', array( __CLASS__, 'hide_pdfs_in_rest' ), 10, 1 );
	}

	/**
	 * Starts the WooCommerce parts, the 16A data update (it reads WooCommerce orders) and the 0.21 upgrade steps.
	 */
	private function boot_woo() {
		// The 16A data update first: its sync step must run before anything below writes settings.
		\Nashenski\Upgrade\Upgrade::start();
		// Before WooCommerce's own handlers, so the posted form is kept for the shipping methods.
		add_action( 'woocommerce_checkout_update_order_review', array( Request::class, 'keep_review_form' ), -1 );
		add_action( 'nashenski_job_delivery_line_removal', array( __CLASS__, 'upgrade_remove_shipping' ) );

		$stored = get_option( 'nashenski_version' );
		$this->maybe_upgrade();
		\Nashenski\Documents\Mode::upgrade( $stored ); // Not tied to a version change: early 0.21.10 builds need it too.
		\Nashenski\Coupons\Voucher_Style::adopt_invoice_look( $stored ); // Once, with a flag, not tied to a version change; before the defaults below, which mark a shop as not new.
		$this->settings_defaults();
		\Nashenski\Compat\Hook_Bridge::start(); // The compat series: the next minor release deletes this line with includes/compat/.
		$this->start_parts();

		add_filter( 'plugin_action_links_' . plugin_basename( nashenski()->base_path() . 'nashenski-commerce.php' ), array( __CLASS__, 'row_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_admin_assets' ) );
	}

	/**
	 * A shop without WooCommerce (FluentCart only): the settings page and the setup under the FluentCart
	 * menu, their scripts, the price check of the carriers' price lists, abandoned carts, the NRA monthly
	 * mail and data exports, the waybill sharing with Connectix and NepoStop, the Plugins row link and
	 * the settings command.
	 */
	private function boot_fluent() {
		\Nashenski\Settings\Page_Links::use_fluent();
		\Nashenski\Coupons\Voucher_Style::adopt_invoice_look( get_option( 'nashenski_version' ) ); // As in boot_woo(), before the defaults.
		$this->settings_defaults();
		// With WooCommerce this runs from Settings\Screens on the same hook; boot() calls only one of the two boots.
		add_action( 'wp_loaded', array( \Nashenski\Courier\Waybill_Sharing::class, 'start' ) );

		add_filter( 'plugin_action_links_' . plugin_basename( nashenski()->base_path() . 'nashenski-commerce.php' ), array( __CLASS__, 'row_links' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_admin_assets' ) );
		// The "Check the courier website" button and the weekly price check.
		new \Nashenski\Pricing\Updater();
		// Abandoned carts: the table, the reminder and clean-up jobs, the email links and the privacy tools (FluentCart's carts come in through Fluent_Carts).
		new \Nashenski\Carts\Tracker();
		// The NRA audit file to the accountant on the 1st (wp_mail here).
		new \Nashenski\Accounting\Nra\Monthly_Mail();

		if ( is_admin() ) {
			new \Nashenski\Settings\Fluent_Page();
			new \Nashenski\Settings\Setup_Wizard();
			new \Nashenski\Carts\Admin_Page();
			// The Data exports buttons: the NRA audit file, the invoice archive and the Delta file.
			\Nashenski\Accounting\Export_Screen::hook_requests();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nashenski setting', \Nashenski\Cli\Settings_Command::class );
		}
	}

	/**
	 * Starts the plugin, or says why it cannot (PHP or WordPress too old, Bulgarisation for WooCommerce
	 * active, no WooCommerce and no FluentCart, Composer files missing).
	 *
	 * @return Commerce|null
	 */
	public static function start() {
		// The texts load even when the plugin stays off: the notices are translated.
		add_action( 'init', array( Text::class, 'load_bundled' ), 0 );
		add_action( 'change_locale', array( Text::class, 'load_bundled' ) );

		$composer = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$stop     = '';
		if ( version_compare( PHP_VERSION, NASHENSKI_PHP_MINIMUM_VERSION ) < 0 || version_compare( get_bloginfo( 'version' ), NASHENSKI_WP_MINIMUM_VERSION ) < 0 ) {
			$stop = 'versions';
		} elseif ( function_exists( 'woo_bg_init' ) || function_exists( 'bulgarisation_init' ) ) {
			// Bulgarisation for WooCommerce is active: both would number the same documents.
			$stop = 'paused';
		} elseif ( ! \Nashenski\Store\Shops::any() ) {
			$stop = 'shop';
		} elseif ( ! file_exists( $composer ) ) {
			$stop = 'composer';
		}
		if ( '' !== $stop ) {
			add_action(
				'admin_notices',
				function () use ( $stop ) {
					if ( ! self::start_notice() ) {
						return;
					}
					if ( 'versions' === $stop ) {
						/* translators: 1: lowest PHP version, 2: lowest WordPress version. */
						$text = sprintf( esc_html__( 'Nashenski Commerce is off: it needs PHP %1$s or newer and WordPress %2$s or newer.', 'nashenski-commerce' ), NASHENSKI_PHP_MINIMUM_VERSION, NASHENSKI_WP_MINIMUM_VERSION );
					} elseif ( 'paused' === $stop ) {
						$text = esc_html__( 'Nashenski Commerce is paused: please deactivate Bulgarisation for WooCommerce first. Your settings and orders can be imported afterwards.', 'nashenski-commerce' );
					} elseif ( 'shop' === $stop ) {
						$text = esc_html__( 'Nashenski Commerce is off: install and activate WooCommerce or FluentCart to use it.', 'nashenski-commerce' );
					} else {
						$text = esc_html__( 'Nashenski Commerce is off: its libraries are missing. Run `composer install` in its plugin folder.', 'nashenski-commerce' );
					}
					echo wp_kses_post( '<div class="notice notice-error">' . wpautop( $text ) . '</div>' );
				}
			);
			return null;
		}

		require_once $composer;
		$services  = new Registry();
		$nashenski = self::app( $services );
		$nashenski->boot();
		do_action( 'nashenski_loaded', $nashenski, $services );

		return $nashenski;
	}

	/**
	 * Whether a start notice belongs on this screen: for users who manage plugins, on the Dashboard,
	 * Plugins, order and WooCommerce screens.
	 *
	 * @return bool
	 */
	public static function start_notice() {
		if ( ! current_user_can( 'activate_plugins' ) || ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! isset( $screen->id ) ) {
			return false;
		}

		return in_array( $screen->id, array( 'dashboard', 'plugins', 'edit-shop_order', 'shop_order' ), true ) || false !== strpos( $screen->id, 'woocommerce' ) || false !== strpos( $screen->id, 'fluent-cart' );
	}

	/**
	 * The Settings link first in the plugin's row of the Plugins screen.
	 *
	 * @param array $actions Links.
	 * @return array
	 */
	public static function row_links( $actions ) {
		$link = '<a href="' . esc_url( \Nashenski\Settings\Page_Links::url() ) . '">' . esc_html__( 'Change settings', 'nashenski-commerce' ) . '</a>';

		return array_merge( array( 'settings' => $link ), $actions );
	}

	/**
	 * Keeps crawlers out of the uploads folder documents were public in before 0.11.1.
	 *
	 * @param string $output robots.txt.
	 * @return string
	 */
	public static function hide_documents_from_robots( $output ) {
		$uploads = (string) wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH );

		return $output . "\nDisallow: " . trailingslashit( $uploads ) . \Nashenski\Documents\Storage::LEGACY_SUBDIR . "/\n";
	}

	/**
	 * Keeps stored documents out of the media library's REST answers.
	 *
	 * @param array $args Query arguments.
	 * @return array
	 */
	public static function hide_pdfs_in_rest( $args ) {
		return \Nashenski\Documents\Storage::hide_from_media_grid( $args );
	}

	/**
	 * Scripts and styles of the plugin's settings tab, the setup wizard (its price check) and of the
	 * order and product screens.
	 */
	public static function load_admin_assets() {
		global $plugin_page;
		self::email_edit_script();
		$assets = nashenski()->base_url() . 'assets/';
		// Colour tokens and shared pieces (cards, pills, tiles, steps) for every screen below.
		wp_register_style( 'nashenski-admin-base', $assets . 'css/admin-base.css', array(), self::RELEASE );

		if ( \Nashenski\Settings\Page_Links::is_current() || \Nashenski\Settings\Setup_Wizard::SLUG === $plugin_page ) {
			self::settings_scripts( $assets );
			return;
		}

		if ( \Nashenski\Carts\Admin_Page::SLUG === $plugin_page ) {
			wp_enqueue_style( 'nashenski-admin-base' );
			// For its data-nashenski-confirm helper (Delete asks first).
			wp_enqueue_script( 'nashenski-orders-tools', $assets . 'js/orders-tools.js', array( 'jquery' ), self::RELEASE, true );
			return;
		}

		$screen = get_current_screen();
		$id     = $screen ? $screen->id : '';
		$ours   = array( 'shop_order', 'edit-shop_order', 'shop_subscription', 'edit-shop_subscription', 'product', 'edit-product', 'product_page_' . \Nashenski\Pricing\Price_Fix::SCREEN );
		if ( ! in_array( $id, $ours, true ) && 0 !== strpos( $id, 'woocommerce_page_wc-orders' ) ) {
			return;
		}

		self::label_assets( $assets );
	}

	/**
	 * The styles and scripts of the label boxes. WooCommerce's order screen prints its boxes with the
	 * page, so their courier scripts load with it; FluentCart's order screen draws them later
	 * (Courier\Fluent_Waybills), which loads the courier scripts itself.
	 *
	 * @param string $assets   Address of the assets folder.
	 * @param bool   $couriers Load the courier scripts.
	 */
	public static function label_assets( $assets, $couriers = true ) {
		wp_enqueue_style( 'nashenski-orders', $assets . 'css/orders.css', array( 'nashenski-admin-base' ), self::RELEASE );
		wp_enqueue_script( 'nashenski-orders-tools', $assets . 'js/orders-tools.js', array( 'jquery' ), self::RELEASE, true );
		wp_enqueue_style( 'nashenski-admin-screens', $assets . 'css/admin-screens.css', array(), self::RELEASE );
		wp_register_script( 'nashenski-waybill-box', $assets . 'js/waybill-box.js', array( 'jquery', 'nashenski-orders-tools' ), self::RELEASE, true );
		wp_localize_script( 'nashenski-waybill-box', 'nashenskiWaybillBoxText', array( 'error' => __( 'The request failed. Reload the page and try again.', 'nashenski-commerce' ) ) );
		wp_register_script( 'nashenski-courier-pdf', $assets . 'js/courier-pdf.js', array(), self::RELEASE, true );
		foreach ( self::COURIERS as $slug ) {
			if ( $couriers && 'yes' === \Nashenski\Core\Settings::get( 'modules', $slug ) ) {
				$needs = 'econt' === $slug ? array( 'nashenski-waybill-box', 'nashenski-courier-pdf' ) : array( 'nashenski-waybill-box' );
				wp_enqueue_script( 'nashenski-waybill-' . $slug, $assets . 'js/waybill-' . $slug . '.js', $needs, self::RELEASE, true );
			}
		}
	}

	/**
	 * The 0.21.8 step for the courier methods in the shipping zones: "Customer pays the courier"
	 * gets cash on delivery for every courier method (Pigeon Express always, Econt and Speedy when
	 * marked as a courier), so the money flow stays as it was. The order lines are left to a job.
	 */
	public static function upgrade_fee_payer() {
		global $wpdb;
		// A one-time upgrade read of the zone methods table.
		$methods = $wpdb->get_results( $wpdb->prepare( 'SELECT method_id, instance_id FROM %i WHERE method_id IN (%s, %s, %s)', $wpdb->prefix . 'woocommerce_shipping_zone_methods', 'nashenski_econt', 'nashenski_speedy', 'nashenski_pigeon' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time upgrade read; the shipping methods are not registered yet.
		foreach ( $methods as $method ) {
			$option   = 'woocommerce_' . $method->method_id . '_' . $method->instance_id . '_settings';
			$settings = get_option( $option, array() );
			$settings = is_array( $settings ) ? $settings : array();
			$pays     = $settings[ \Nashenski\Courier\Fee::FIELD ] ?? array();
			if ( 'nashenski_pigeon' === $method->method_id || 'yes' === \Nashenski\Core\Settings::get( 'shipping', 'courier_service_' . $method->method_id ) ) {
				$pays = array_values( array_unique( array_merge( (array) $pays, array( 'cod' ) ) ) );
			}
			$settings[ \Nashenski\Courier\Fee::FIELD ] = $pays;
			update_option( $option, $settings );
		}
		if ( ! wp_next_scheduled( self::REMOVE_SHIPPING_JOB ) ) {
			wp_schedule_single_event( time(), self::REMOVE_SHIPPING_JOB );
		}
	}

	/**
	 * The 0.21.8 background step: with "Remove delivery from documents" on, every delivery method in
	 * a zone or on an order is marked as a courier, so old orders print as before. The retired
	 * option goes.
	 */
	public static function upgrade_remove_shipping() {
		// The order lines are read by meta while the data update copies them: ask again in an hour.
		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			if ( ! wp_next_scheduled( self::REMOVE_SHIPPING_JOB ) ) {
				wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::REMOVE_SHIPPING_JOB );
			}
			return;
		}
		if ( 'yes' === \Nashenski\Core\Settings::get( 'documents', 'delivery_line_removed' ) ) {
			global $wpdb;
			// A one-time read of every method id in a zone or on an order.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT method_id FROM %i UNION SELECT meta_value FROM %i WHERE meta_key = %s', $wpdb->prefix . 'woocommerce_shipping_zone_methods', $wpdb->prefix . 'woocommerce_order_itemmeta', 'method_id' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time read in a background job.
			foreach ( $ids as $id ) {
				$id = (string) $id;
				if ( '' !== $id && strlen( $id ) <= 100 ) {
					\Nashenski\Core\Settings::set( 'shipping', 'courier_service_' . $id, 'yes' );
				}
			}
		}
		\Nashenski\Core\Settings::forget( 'documents', 'delivery_line_removed' );
	}

	/**
	 * One-time clean-ups when the stored version is not this one.
	 */
	private function maybe_upgrade() {
		$stored = get_option( 'nashenski_version' );
		if ( self::RELEASE === $stored ) {
			return;
		}
		global $wpdb;
		// 0.2.0 dropped the dual prices, 0.17.0 the CVC courier: their settings go (one-time clean-ups).
		$dual_prices = $wpdb->esc_like( 'nashenski_settings_multi_currency_' ) . '%';
		$cvc         = $wpdb->esc_like( 'nashenski_settings_' ) . '%cvc%'; // Its 0.21 settings only: the import writes nashenski_courier_cvc and nashenski_state_account_cvc.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name = %s', $wpdb->options, $dual_prices, 'nashenski_settings_apis_enable_multi_currency' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time clean-up of retired options.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $cvc ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time clean-up of retired options.
		// 0.23.0 to 0.23.5 saved four suggested settings as options named after their form ids; the real values live in nashenski_checkout.
		foreach ( array( 'countries', 'courier_logos', 'latin_addresses', 'field_postcode' ) as $key ) {
			delete_option( \Nashenski\Core\Settings::field_id( 'checkout', $key ) );
		}
		// The cache folder before 0.21.7, shared by every site of a network.
		$files = Cache_Files::filesystem();
		$files->rmdir( $files->wp_content_dir() . 'cache/nashenski', true );
		wp_set_option_autoload( 'nashenski_documents_migration_version', true );
		if ( version_compare( (string) $stored, '0.21.8', '<' ) ) {
			self::upgrade_fee_payer();
		}
		update_option( 'nashenski_version', self::RELEASE );
	}

	/**
	 * Settings that need a value before the first save of the settings page.
	 */
	private function settings_defaults() {
		if ( ! \Nashenski\Core\Settings::get( 'modules', 'documents' ) ) {
			$trigger   = \Nashenski\Core\Settings::get( 'documents', 'issue_on' );
			$documents = 'disabled' === $trigger ? 'no' : 'yes';
			\Nashenski\Core\Settings::set( 'modules', 'documents', $documents );
			\Nashenski\Core\Settings::set( 'nra', 'audit_file', $documents );
			if ( 'yes' === $documents ) {
				\Nashenski\Core\Settings::set( 'documents', 'issue_on', $trigger );
			}
			add_action(
				'admin_notices',
				function () {
					// Only for users who manage plugins, on the screens where our other start notices show.
					if ( ! self::start_notice() ) {
						return;
					}
					$link = '<a href="' . esc_url( \Nashenski\Settings\Page_Links::url() ) . '">' . esc_html__( 'Change settings', 'nashenski-commerce' ) . '</a>';
					/* translators: %s: link to the plugin settings. */
					$text = sprintf( esc_html__( 'Nashenski Commerce: check the options and save them. %s', 'nashenski-commerce' ), $link );
					echo wp_kses_post( '<div class="notice notice-warning">' . wpautop( $text ) . '</div>' );
				}
			);
		}
		if ( \Nashenski\Core\Settings::get( 'checks', 'connectix' ) && ! \Nashenski\Core\Settings::get( 'checks', 'connectix_warn_level' ) ) {
			\Nashenski\Core\Settings::set( 'checks', 'connectix_warn_level', 'high' );
		}
		if ( \Nashenski\Core\Settings::get( 'checks', 'nepostop' ) && ! \Nashenski\Core\Settings::get( 'checks', 'nepostop_warn_level' ) ) {
			\Nashenski\Core\Settings::set( 'checks', 'nepostop_warn_level', '20' );
		}
	}

	/**
	 * Builds the parts of the plugin; each registers its own hooks.
	 */
	private function start_parts() {
		$admin = is_admin();
		do_action( 'nashenski_services_ready', $this, $this->services );

		self::build( array( \Nashenski\Settings\Screens::class, \Nashenski\Orders\List_Columns::class ) );
		// Always on with the plugin: shipping tiles above the orders list and WooCommerce > Analytics > Couriers.
		self::build( array( \Nashenski\Orders\Shipping_Stats::class, \Nashenski\Orders\Analytics_Report::class, \Nashenski\Orders\Cancel_Note::class ) );
		// Documents of an earlier N-18 plugin stay on the customer's order page after the import.
		add_action( 'woocommerce_order_details_after_customer_details', array( \Nashenski\Settings\Import_Sources::class, 'customer_documents' ), 20 );
		if ( $admin ) {
			self::build( array( \Nashenski\Upgrade\Bulgarisation_Import::class, \Nashenski\Settings\Import_Sources::class, \Nashenski\Settings\Import_Checkout_Fields::class, \Nashenski\Settings\Help_Text::class, \Nashenski\Settings\Changelog::class, \Nashenski\Carts\Admin_Page::class, \Nashenski\Settings\Recommended::class, \Nashenski\Settings\Setup_Wizard::class, \Nashenski\Accounting\Builder\Screen::class, \Nashenski\Settings\Admin_Menu::class ) );
		}
		// The order document is made for every order, also with documents off.
		self::build( array( \Nashenski\Documents\Storage::class, \Nashenski\Orders\Document_Actions::class, \Nashenski\Orders\Documents_Box::class ) );
		if ( 'yes' === \Nashenski\Core\Settings::get( 'modules', 'documents' ) ) {
			self::build( array( \Nashenski\Documents\Email_Attachments::class, \Nashenski\Orders\Renewal_Numbers::class ) );
			if ( 'yes' === \Nashenski\Core\Settings::get( 'store', 'vat_exempt_113_9' ) && ! wc_tax_enabled() ) {
				new \Nashenski\Documents\Vat_Exemption();
			}
			if ( 'yes' === \Nashenski\Core\Settings::get( 'nra', 'audit_file' ) ) {
				new \Nashenski\Pricing\Price_Fix();
			}
		}
		if ( \Nashenski\Documents\Mode::enabled() ) {
			new \Nashenski\Checkout\Company_Fields();
			if ( ! class_exists( 'WC_EU_VAT_Number_Init' ) ) {
				self::build( array( \Nashenski\Checkout\Vat_Number::class, \Nashenski\Orders\Vat_Number_Box::class, \Nashenski\Orders\Vies_Recheck::class ) );
			}
		}
		new \Nashenski\Courier\Method_Loader( $this->services );
		self::build( array( \Nashenski\Courier\Fee::class, \Nashenski\Courier\Automation::class, \Nashenski\Accounting\Nra\Monthly_Mail::class, \Nashenski\Courier\Rate_Layout::class, \Nashenski\Checkout\Latin_Address::class, \Nashenski\Checkout\Field_Editor::class, \Nashenski\Checkout\Sell_Countries::class, \Nashenski\Checkout\Block_Checkout::class, \Nashenski\Checkout\Pickers::class, \Nashenski\Checkout\Express_Buttons::class, \Nashenski\Checkout\Withdrawal::class, \Nashenski\Checkout\Quick_Order::class, \Nashenski\Checkout\Minimum_Order::class ) );
		if ( $admin ) {
			self::build( array( \Nashenski\Orders\Delivery_Box::class, \Nashenski\Orders\Courier_Info::class ) );
		}
		self::build( array( \Nashenski\Carts\Tracker::class, \Nashenski\Pricing\Updater::class, \Nashenski\Checks\Phone_Checks::class, \Nashenski\Coupons\Woo_Credit::class, \Nashenski\Coupons\Woo_Voucher::class, \Nashenski\Coupons\Woo_Rules::class, \Nashenski\Coupons\Woo_Fixed_Over::class ) );
		if ( $admin ) {
			new \Nashenski\Coupons\Smart_Coupons();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'nashenski setting', \Nashenski\Cli\Settings_Command::class );
			\WP_CLI::add_command( 'nashenski courier', \Nashenski\Cli\Courier_Command::class );
			\WP_CLI::add_command( 'nashenski upgrade', \Nashenski\Cli\Upgrade_Command::class );
		}

		do_action( 'nashenski_modules_started' );
	}

	/**
	 * Makes one object of each class, in order.
	 *
	 * @param string[] $classes Class names.
	 */
	private static function build( $classes ) {
		foreach ( $classes as $class_name ) {
			new $class_name();
		}
	}

	/**
	 * WooCommerce's Emails list opens only block e-mails; this sends the Edit button of the abandoned
	 * cart reminder (a classic e-mail) to its own page.
	 */
	private static function email_edit_script() {
		global $plugin_page, $current_tab;
		if ( 'wc-settings' !== $plugin_page || 'email' !== $current_tab ) {
			return;
		}
		wp_enqueue_script( 'nashenski-email-edit', nashenski()->base_url() . 'assets/js/email-edit.js', array( 'wp-api-fetch' ), self::RELEASE, true );
		wp_localize_script( 'nashenski-email-edit', 'nashenskiEmailEdit', array( 'url' => admin_url( 'admin.php?page=wc-settings&tab=email&section=nashenski_abandoned_cart' ) ) );
	}

	/**
	 * The settings tab: plain WooCommerce settings plus our small readable scripts.
	 *
	 * @param string $assets Address of the assets folder.
	 */
	private static function settings_scripts( $assets ) {
		global $current_section;
		wp_enqueue_media();
		wp_enqueue_style( 'nashenski-admin', $assets . 'css/admin.css', array( 'nashenski-admin-base' ), self::RELEASE );
		wp_enqueue_script( 'nashenski-settings-page', $assets . 'js/settings.js', array(), self::RELEASE, true );
		wp_localize_script(
			'nashenski-settings-page',
			'nashenskiSettings',
			array(
				'downloaded'    => __( 'The file was downloaded.', 'nashenski-commerce' ),
				'failed'        => __( 'Something went wrong. Please try again.', 'nashenski-commerce' ),
				'removeRow'     => __( 'Remove row', 'nashenski-commerce' ),
				'restored'      => __( 'Published prices filled in. Save to keep them.', 'nashenski-commerce' ),
				'pricesSame'    => __( 'Your prices match the courier website.', 'nashenski-commerce' ),
				'pricesChanged' => __( 'The courier website has different prices:', 'nashenski-commerce' ),
				'now'           => __( 'Now', 'nashenski-commerce' ),
				'website'       => __( 'Website', 'nashenski-commerce' ),
				'useThese'      => __( 'Use these prices', 'nashenski-commerce' ),
				'filled'        => __( 'New prices filled in. Check them and save.', 'nashenski-commerce' ),
				'taken'         => __( 'These prices are saved when you finish the setup.', 'nashenski-commerce' ),
			)
		);
		if ( \Nashenski\Settings\Page_Links::is_current() ) {
			// Balanced card columns, the menu of card titles and the save bar.
			wp_enqueue_script( 'nashenski-settings-screen', $assets . 'js/settings-layout.js', array(), self::RELEASE, true );
			wp_localize_script(
				'nashenski-settings-screen',
				'nashenskiLayout',
				array(
					'jump'    => __( 'On this screen', 'nashenski-commerce' ),
					'unsaved' => __( 'Unsaved changes', 'nashenski-commerce' ),
				)
			);
		}
		if ( 'exports' === $current_section ) {
			wp_enqueue_script( 'nashenski-export-builder', $assets . 'js/export-builder.js', array(), self::RELEASE, true );
			wp_localize_script( 'nashenski-export-builder', 'nashenskiExportBuilder', \Nashenski\Accounting\Builder\Screen::script_data() );
		}
	}
}
