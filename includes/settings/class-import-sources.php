<?php
/**
 * Import Sources.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One-click import from the other Bulgarian shipping and N-18 plugins, then the owner is asked to
 * deactivate the old plugin. Bulgarisation for WooCommerce has its own import (Migration).
 *
 * Taken over: courier logins that work with Nashenski Commerce, sender name and phone, the
 * waybill numbers of old orders (so tracking, status checks and courier requests work),
 * shipping zone methods (one Nashenski method per delivery type, the old one is turned off),
 * the mreja.net free shipping totals, and from the N-18 plugin the company details, whether
 * invoices are on and the document numbers.
 */
class Import_Sources {
	const ACTION         = 'nashenski_import_source';
	const DONE_OPTION    = 'nashenski_imported_sources';
	const DISMISS        = 'nashenski_import_dismiss';
	const DISMISS_OPTION = 'nashenski_import_notice_dismissed';

	/**
	 * Autoloaded, so document paths read it for free. "first": the N-18 plugin left documents a new number
	 * could clash with, or is active, and its import is not done; "again": it was active again after its import, which must run again;
	 * "done": imported; "none": nothing to fear from it. Set by n18_refresh() and by the import.
	 */
	const N18_STATE = 'nashenski_n18_state';

	/** The same state for BulCommerce. */
	const BULCOM_STATE = 'nashenski_bulcom_state';

	/**
	 * Sources that give out document numbers of their own: imported only while off, and documents pause while a
	 * new number could clash with theirs. Slug => its documents table (with an id column) and the constant of
	 * the active plugin. Their states are N18_STATE and BULCOM_STATE.
	 */
	const NUMBERING = array(
		'mreja_n18'   => array( 'notasupto_documents', 'NOTASUPTO_VERSION_NUM' ),
		'bulcommerce' => array( 'bulcom_documents', 'BULCOMMERCE_VERSION' ),
	);

	/** BulCommerce's shipping methods => our courier and delivery type. */
	const BULCOM_METHODS = array(
		'bulcom_econt_office'   => array( 'econt', 'office' ),
		'bulcom_econt_locker'   => array( 'econt', 'automat' ),
		'bulcom_econt_address'  => array( 'econt', 'address' ),
		'bulcom_speedy_office'  => array( 'speedy', 'office' ),
		'bulcom_speedy_locker'  => array( 'speedy', 'automat' ),
		'bulcom_speedy_address' => array( 'speedy', 'address' ),
		'bulcom_pigeon_office'  => array( 'pigeon', 'office' ),
		'bulcom_pigeon_locker'  => array( 'pigeon', 'locker' ),
		'bulcom_pigeon_address' => array( 'pigeon', 'address' ),
		'bulcom_boxnow_locker'  => array( 'boxnow', '' ),
	);

	/** BulCommerce's company details on orders: our key => its classic checkout meta, its block checkout meta. */
	const BULCOM_COMPANY = array(
		'is_company'                         => array( '_bulcom_wants_invoice', '_wc_other/bulcom/wants-invoice' ),
		'company'                            => array( '_bulcom_company_name', '_wc_other/bulcom/company-name' ),
		'_billing_nashenski_company_id'      => array( '_bulcom_eik', '_wc_other/bulcom/eik' ),
		'_billing_vat_number'                => array( '_bulcom_vat_number', '_wc_other/bulcom/vat-number' ),
		'_billing_nashenski_manager'         => array( '_bulcom_mol', '_wc_other/bulcom/mol' ),
		'_billing_nashenski_company_address' => array( '_bulcom_company_address', '_wc_other/bulcom/company-address' ),
	);

	/** The N-18 plugin's document types by the sequence of ours that continues them (its document_number()). */
	const N18_SEQUENCES = array(
		'purchase_order'        => 'next_invoice_number',
		'purchase_order_cancel' => 'next_invoice_number',
		'invoice'               => 'next_invoice_separate_number',
		'credit_note'           => 'next_invoice_separate_number',
		'debit_note'            => 'next_invoice_separate_number',
	);

	/** Order data of the old plugin kept on each order, shown in "From earlier plugins". */
	const LEGACY_META = '_nashenski_legacy';

	/** What each plugin leaves on orders: meta key prefixes and its own tables (with an order_id column). */
	const KEEP = array(
		'mreja_econt'     => array(
			'meta'   => array( 'Econt_' ),
			'tables' => array( 'econt_loading', 'econt_order' ),
		),
		'mreja_boxnow'    => array( 'meta' => array( '_boxnow_', 'boxnow_' ) ),
		'mreja_n18'       => array( 'tables' => array( 'notasupto_documents', 'notasupto_document_products' ) ),
		'drusoft_econt'   => array( 'meta' => array( '_drushfe_' ) ),
		'drusoft_speedy'  => array( 'meta' => array( '_drushfo_' ) ),
		'econt_delivery'  => array( 'meta' => array( '_order_waybill_id', '_customer_info_id', '_sync_error', 'price_cod' ) ),
		'speedy_official' => array( 'meta' => array( 'shipping_speedy_', '_speedy_' ) ),
		'bulcommerce'     => array(
			'meta'   => array( '_bulcom_', '_wc_other/bulcom/' ),
			'tables' => array( 'bulcom_documents' ),
		),
	);

	/** Plugin name in its header => source. */
	const PLUGINS = array(
		'Econt Express WooCommerce shipping method'      => 'mreja_econt',
		'BOX NOW Delivery'                               => 'mreja_boxnow',
		'WooCommerce Наредба Н-18 облекчен режим плъгин' => 'mreja_n18',
		'Change Speedy and Econt Shipping Methods v2'    => 'mreja_buttons',
		'MrejaNet Checkout'                              => 'mreja_buttons', // The same plugin from 0.1.7 on.
		'Drusoft Shipping for Econt'                     => 'drusoft_econt',
		'Drusoft Shipping for Speedy'                    => 'drusoft_speedy',
		'Econt Delivery'                                 => 'econt_delivery',
		'Econt Delivery OneCheckout'                     => 'econt_delivery',
		'Speedy Shipping WooCommerce Plugin'             => 'speedy_official',
		'WooCommerce Speedy Offices'                     => 'speedy_offices',
		'BulCommerce'                                    => 'bulcommerce',
		'BulCommerce Pro'                                => 'bulcommerce',
	);

	/** Settings a source leaves behind, so its data is found after the plugin was deleted. */
	const DATA = array(
		'mreja_econt'     => 'woocommerce_econt_shipping_method_settings',
		'mreja_boxnow'    => 'boxnowoptions',
		'mreja_n18'       => 'notasuptooptions',
		'mreja_speedy'    => 'woocommerce_speedy_shipping_method_settings',
		'mreja_pigeon'    => 'woocommerce_pigeon_express_shipping_settings',
		'econt_delivery'  => 'delivery-with-econt',
		'speedy_official' => 'woocommerce_speedy_shipping_settings',
		'bulcommerce'     => 'bulcom_settings',
	);

	/**
	 * Construct.
	 */
	public function __construct() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'dismiss' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_legacy_box' ), 10, 2 );
	}

	/**
	 * Names.
	 */
	private static function names() {
		return array(
			'mreja_econt'     => __( 'Econt Express shipping method (mreja.net)', 'nashenski-commerce' ),
			'mreja_boxnow'    => __( 'BOX NOW Delivery (mreja.net)', 'nashenski-commerce' ),
			'mreja_n18'       => __( 'Ordinance N-18 light regime (mreja.net)', 'nashenski-commerce' ),
			'mreja_speedy'    => __( 'Speedy shipping method (mreja.net)', 'nashenski-commerce' ),
			'mreja_pigeon'    => __( 'Pigeon Express shipping (mreja.net)', 'nashenski-commerce' ),
			'mreja_buttons'   => __( 'Change Speedy and Econt Shipping Methods (mreja.net)', 'nashenski-commerce' ),
			'drusoft_econt'   => __( 'Drusoft Shipping for Econt', 'nashenski-commerce' ),
			'drusoft_speedy'  => __( 'Drusoft Shipping for Speedy', 'nashenski-commerce' ),
			'econt_delivery'  => __( 'Econt Delivery (Econt)', 'nashenski-commerce' ),
			'speedy_official' => __( 'Speedy Shipping (Speedy)', 'nashenski-commerce' ),
			'speedy_offices'  => __( 'WooCommerce Speedy Offices', 'nashenski-commerce' ),
			'bulcommerce'     => __( 'BulCommerce', 'nashenski-commerce' ),
		);
	}

	/**
	 * Sources on this site: slug => array( name, plugins (file => name), done ).
	 */
	public static function sources() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$found = array();

		foreach ( get_plugins() as $file => $plugin ) {
			if ( isset( self::PLUGINS[ $plugin['Name'] ] ) ) {
				$found[ self::PLUGINS[ $plugin['Name'] ] ][ $file ] = $plugin['Name'];
			}
		}

		foreach ( self::DATA as $slug => $option ) {
			if ( get_option( $option ) && ! isset( $found[ $slug ] ) ) {
				$found[ $slug ] = array();
			}
		}

		// Their documents alone can be imported, also with their files and settings deleted.
		foreach ( array_keys( self::NUMBERING ) as $slug ) {
			if ( ! isset( $found[ $slug ] ) && self::n18_has_data( $slug ) ) {
				$found[ $slug ] = array();
			}
		}

		$done    = (array) get_option( self::DONE_OPTION, array() );
		$names   = self::names();
		$sources = array();

		foreach ( $found as $slug => $plugins ) {
			$sources[ $slug ] = array(
				'name'    => $names[ $slug ],
				'plugins' => $plugins,
				'done'    => $done[ $slug ] ?? null,
			);
		}

		return $sources;
	}

	/**
	 * The notice on the dashboard and Plugins screens.
	 */
	public static function notice() {
		// Only where you look after plugins and orders; the settings pages and Help show it themselves.
		$screen = get_current_screen();

		if ( $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			self::render();
		} elseif ( $screen && in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' ), true ) ) {
			// The orders list and the order screen: where documents would be made.
			self::n18_refresh();
			self::n18_notice();
		}
	}

	/**
	 * The error while documents are paused for the N-18 plugin or BulCommerce (n18_paused()), with a link to the
	 * Plugins screen.
	 */
	public static function n18_notice() {
		$slug = current_user_can( 'manage_woocommerce' ) ? self::paused_source() : '';

		if ( '' === $slug ) {
			return;
		}

		if ( ! self::n18_active( $slug ) ) {
			$action = '<a href="' . esc_url( Page_Links::url( 'help' ) . '#import' ) . '">' . esc_html__( 'Go to the import', 'nashenski-commerce' ) . '</a>';
		} elseif ( current_user_can( 'activate_plugins' ) ) {
			$action = '<a href="' . esc_url( self::n18_plugins_url( $slug ) ) . '">' . esc_html__( 'Go to Plugins', 'nashenski-commerce' ) . '</a>';
		} else {
			$action = esc_html__( 'Ask an administrator to deactivate it.', 'nashenski-commerce' );
		}

		printf( '<div class="notice notice-error"><p>%s %s</p></div>', esc_html( self::paused_reason() ), wp_kses( $action, array( 'a' => array( 'href' => array() ) ) ) );
	}

	/**
	 * The notice: the report of the last import, or the sources still to import.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		self::n18_refresh();

		$sources  = self::sources();
		$imported = sanitize_key( (string) \Nashenski\Core\Request::notice_arg( 'nashenski_source_imported' ) );

		if ( $imported && ! empty( $sources[ $imported ]['done']['report'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html(
				sprintf(
				/* translators: %s: plugin name */
					__( 'Imported from %s:', 'nashenski-commerce' ),
					$sources[ $imported ]['name']
				)
			) . '</strong><br>' . wp_kses_post( implode( '<br>', array_map( 'esc_html', $sources[ $imported ]['done']['report'] ) ) ) . '</p></div>';
		}

		// Until the owner deactivates them, the imported plugins would run beside this one. The N-18 plugin and
		// BulCommerce are never imported while active; active again after their import, documents pause and
		// n18_notice() says so.
		$old_plugins = get_option( \Nashenski\Upgrade\Bulgarisation_Import::DONE_OPTION ) ? \Nashenski\Upgrade\Bulgarisation_Import::plugin_files() : array();
		foreach ( $sources as $slug => $source ) {
			if ( $source['done'] && ! isset( self::NUMBERING[ $slug ] ) ) {
				$old_plugins += $source['plugins'];
			}
		}
		self::n18_notice();
		self::ask_to_deactivate( $old_plugins );

		$open = self::open_names();

		// Dismissed: back only when another plugin turns up.
		if ( ! array_diff( array_keys( $open ), (array) get_option( self::DISMISS_OPTION, array() ) ) ) {
			return;
		}
		?>
		<div class="notice notice-info">
			<p>
				<?php
				echo esc_html(
					sprintf(
					/* translators: %s: plugin names */
						__( 'Nashenski Commerce can take over the data of %s.', 'nashenski-commerce' ),
						implode( ', ', $open )
					)
				);
				foreach ( array_keys( self::NUMBERING ) as $slug ) {
					if ( isset( $open[ $slug ] ) && self::n18_active( $slug ) ) {
						echo ' ' . wp_kses_post( self::n18_first_html( $slug ) );
					}
				}
				?>
				<a href="<?php echo esc_url( Page_Links::url( 'help' ) . '#import' ); ?>"><?php esc_html_e( 'Review and import', 'nashenski-commerce' ); ?></a>
				|
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ); ?>"><?php esc_html_e( 'Dismiss', 'nashenski-commerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Plugins still to import: slug => name (Bulgarisation included).
	 */
	public static function open_names() {
		$names = array();

		if ( \Nashenski\Upgrade\Bulgarisation_Import::has_old_data() && ! get_option( \Nashenski\Upgrade\Bulgarisation_Import::DONE_OPTION ) ) {
			$names['bulgarisation'] = __( 'Bulgarisation for WooCommerce', 'nashenski-commerce' );
		}

		foreach ( self::sources() as $slug => $source ) {
			// The N-18 plugin or BulCommerce was active again after its import: a new run takes over its new numbers.
			if ( ! $source['done'] || ( isset( self::NUMBERING[ $slug ] ) && 'again' === self::n18_state( $slug ) ) ) {
				$names[ $slug ] = $source['name'];
			}
		}

		return $names;
	}

	/**
	 * Dismiss.
	 */
	public static function dismiss() {
		check_admin_referer( self::DISMISS );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		update_option( self::DISMISS_OPTION, array_keys( self::open_names() ), false );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Url.
	 *
	 * @param mixed $slug Slug.
	 */
	public static function url( $slug ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&source=' . $slug ), self::ACTION );
	}

	/**
	 * Handle.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );
		// The import link carries this nonce (url()), checked on the line above.
		$slug = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '';

		// While the N-18 plugin or BulCommerce is active, both would give out the same numbers after the import.
		if ( isset( self::NUMBERING[ $slug ] ) && self::n18_active( $slug ) ) {
			wp_die(
				wp_kses_post( self::n18_first_html( $slug ) ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}

		// The import finds the old plugin's orders by meta and writes ours, which the data update is still copying.
		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			wp_die(
				esc_html( \Nashenski\Upgrade\Upgrade::blocked_notice() ),
				'',
				array(
					'response'  => 503,
					'back_link' => true,
				)
			);
		}

		if ( isset( self::sources()[ $slug ] ) ) {
			self::import( $slug );
		}

		$back = wp_get_referer() ? wp_get_referer() : Page_Links::url();
		wp_safe_redirect( \Nashenski\Core\Request::notice_url( add_query_arg( 'nashenski_source_imported', $slug, $back ) ) );
		exit;
	}

	/* ---------- import ---------- */

	/**
	 * Import one source. Returns the lines of the report.
	 *
	 * @param mixed $slug Slug.
	 */
	public static function import( $slug ) {
		if ( isset( self::NUMBERING[ $slug ] ) && self::n18_active( $slug ) ) {
			return array( self::first_text( $slug ) );
		}

		// A shop with thousands of old orders must not stop halfway: documents stay paused until the import ends. Ten minutes, not unlimited.
		wc_set_time_limit( 600 );

		$count  = array(
			'settings'  => 0,
			'waybills'  => 0,
			'zones'     => 0,
			'documents' => 0,
			'skipped'   => 0,
			'kept'      => 0,
			'companies' => 0,
		);
		$notes  = array();
		$source = self::sources()[ $slug ] ?? array( 'plugins' => array() );

		switch ( $slug ) {
			case 'mreja_econt':
				$s = (array) get_option( 'woocommerce_econt_shipping_method_settings', array() );
				self::login(
					'econt',
					array(
						'account_user'     => $s['username'] ?? '',
						'account_password' => $s['password'] ?? '',
						'mode'             => '1' === (string) ( $s['live'] ?? '' ) ? 'live' : 'demo',
					),
					$count
				);
				self::fill( 'courier_econt', 'sender_name', ! empty( $s['name'] ) ? $s['name'] : ( $s['company'] ?? '' ), $count );
				self::fill( 'courier_econt', 'sender_phone', $s['phone'] ?? '', $count );

				foreach ( self::table_rows( 'econt_loading' ) as $row ) {
					self::waybill( $row['order_id'], 'econt', array( $row['loading_num'] ), $row['pdf_url'], array( 'econt_shipping_method' ), $count );
				}

				// From 1.9 the plugin can sit in shipping zones; before, it is one method for every zone.
				$zoned = ! empty( $s['shipping_zones_support'] );

				if ( $zoned || 'yes' === ( $s['enabled'] ?? '' ) ) {
					// Free shipping per delivery type from 1.9 (econt_free_shipping_v2); before, one sum for all types.
					$v2    = get_option( 'econt_free_shipping_v2' );
					$free  = self::free_over(
						array(
							'office'  => $v2 ? get_option( 'econt_free_shipping_sum_office' ) : '',
							'automat' => $v2 ? get_option( 'econt_free_shipping_sum_aps' ) : '',
							'address' => $v2 ? get_option( 'econt_free_shipping_sum_address' ) : '',
						),
						$v2 ? '' : ( get_option( 'econt_free_shipping_sum' ) ? get_option( 'econt_free_shipping_sum' ) : ( $s['free_shipping_sum'] ?? '' ) ),
						get_option( 'econt_free_shipping_sum_to_office' ),
						get_option( 'econt_shipping_payments' ),
						array(
							'office'  => 'receiver_amount_office',
							'automat' => 'receiver_amount_aps',
							'address' => 'receiver_amount',
						)
					);
					$types = array_keys(
						array_filter(
							array(
								'office'  => $s['send_to_office'] ?? '1',
								'automat' => $s['send_to_machine'] ?? '1',
								'address' => $s['send_to_door'] ?? '1',
							),
							function ( $on ) {
								return '0' !== (string) $on;
							}
						)
					);
					// Without zones Nashenski adds its methods to the zone of Bulgaria.
					self::zones( $zoned ? 'econt_shipping_method' : null, 'econt', $types, $count, $free );
				}
				break;

			case 'mreja_boxnow':
				$o = (array) get_option( 'boxnowoptions', array() );
				self::login(
					'boxnow',
					array(
						'account_id'     => $o['client_id'] ?? '',
						'account_secret' => $o['client_secret'] ?? '',
						'mode'           => false !== strpos( (string) ( $o['api_url'] ?? '' ), 'stage' ) ? 'demo' : 'live',
					),
					$count
				);

				if ( ! empty( $o['warehouses'][0]['id'] ) ) {
					self::fill( 'courier_boxnow', 'sender_locker', 'originID-' . $o['warehouses'][0]['id'], $count );
				}

				foreach ( self::orders_with( '_boxnow_parcel_ids' ) as $order ) {
					self::waybill( $order, 'boxnow', (array) $order->get_meta( '_boxnow_parcel_ids' ), '', array( 'boxnow_delivery' ), $count );
				}

				// A price row where the customer pays nothing from an order total up is free shipping over that total.
				$free = array_filter(
					array_map(
						function ( $row ) {
							return isset( $row['receiver_amount'] ) && '' !== $row['receiver_amount'] && ! (float) $row['receiver_amount'] ? max( 0.01, (float) ( $row['order_min_price'] ?? 0 ) ) : 0;
						},
						self::free_rows( $o['shipping_payments'] ?? array() )
					)
				);
				self::fill( 'courier_boxnow', 'free_over', $free ? (string) min( $free ) : '', $count );

				self::zones( 'boxnow_delivery', 'boxnow', array( '' ), $count );
				break;

			case 'mreja_n18':
				self::n18( (array) get_option( 'notasuptooptions', array() ), $count, $notes, self::rerun_after( $slug ) );
				break;

			case 'bulcommerce':
				self::bulcommerce( $count, $notes, self::rerun_after( $slug ) );
				break;

			case 'mreja_speedy':
				$s = (array) get_option( 'woocommerce_speedy_shipping_method_settings', array() );
				self::login(
					'speedy',
					array(
						'account_user'     => $s['api_username'] ?? '',
						'account_password' => $s['api_password'] ?? '',
					),
					$count
				);
				self::fill( 'courier_speedy', 'sender_name', $s['contact_name'] ?? '', $count );
				self::fill( 'courier_speedy', 'sender_phone', $s['phone1'] ?? '', $count );
				self::fill( 'courier_speedy', 'sender_office', ! empty( $s['dropoff_office_id'] ) ? 'officeID-' . $s['dropoff_office_id'] : '', $count );
				self::fill( 'courier_speedy', 'sender_kind', strtolower( $s['send_from'] ?? '' ), $count );
				$o = (array) get_option( 'speedy_shipping_method_options', array() );
				self::zones(
					'speedy_shipping_method',
					'speedy',
					array( 'office', 'automat', 'address' ),
					$count,
					self::free_over(
						array(
							'office'  => get_option( 'speedy_free_shipping_sum_office' ),
							'automat' => get_option( 'speedy_free_shipping_sum_apt' ),
							'address' => get_option( 'speedy_free_shipping_sum_address' ),
						),
						get_option( 'speedy_free_shipping_sum' ),
						get_option( 'speedy_free_shipping_sum_to_office' ),
						$o['speedy_shipping_payments'] ?? ( $o['shipping_payments'] ?? array() ),
						array(
							'office'  => 'receiver_amount_office',
							'automat' => 'receiver_amount_apt',
							'address' => 'receiver_amount',
						)
					)
				);
				break;

			case 'mreja_pigeon':
				// Nashenski's Pigeon sender is an office or an address and has no name or phone field, so the contact details stay on the old plugin.
				$s = (array) get_option( 'woocommerce_pigeon_express_shipping_settings', array() );
				$o = (array) get_option( 'pigeon_express_options', array() );
				self::login(
					'pigeon',
					array(
						'account_key'    => $s['api_key'] ?? '',
						'account_secret' => $s['api_secret'] ?? '',
						'mode'           => in_array( (string) ( $s['live'] ?? '' ), array( '1', 'yes' ), true ) ? 'live' : 'sandbox',
					),
					$count
				);
				self::fill( 'courier_pigeon', 'sender_office', ! empty( $o['pickup_office_id'] ) ? 'officeID-' . $o['pickup_office_id'] : '', $count );
				self::fill( 'courier_pigeon', 'sender_kind', strtolower( $s['send_from'] ?? '' ), $count );
				self::zones(
					'pigeon_express_shipping',
					'pigeon',
					array( 'office', 'locker', 'address' ),
					$count,
					self::free_over(
						array(
							'office'  => $o['pigeon_free_shipping_sum_office'] ?? '',
							'locker'  => $o['pigeon_free_shipping_sum_locker'] ?? '',
							'address' => $o['pigeon_free_shipping_sum_address'] ?? '',
						),
						$o['pigeon_free_shipping_sum'] ?? '',
						$o['pigeon_free_shipping_sum_to_office'] ?? '',
						$o['pigeon_shipping_payments'] ?? array(),
						array(
							'office'  => 'receiver_amount_office',
							'locker'  => 'receiver_amount_locker',
							'address' => 'receiver_amount',
						)
					)
				);
				break;

			case 'drusoft_econt':
				foreach ( self::orders_with( '_drushfe_waybill_id' ) as $order ) {
					$response = (array) $order->get_meta( '_drushfe_waybill_response' );
					self::waybill( $order, 'econt', array( ! empty( $response['shipmentNumber'] ) ? $response['shipmentNumber'] : $order->get_meta( '_drushfe_waybill_id' ) ), $response['pdfURL'] ?? '', array( 'drushfe_econt' ), $count );
				}

				self::zones( 'drushfe_econt', 'econt', array( 'office', 'automat', 'address' ), $count );
				$notes[] = __( 'The Econt key of that plugin works only with Econt\'s "Deliver with Econt" service. Enter your Econt username and password in Couriers > Econt.', 'nashenski-commerce' );
				break;

			case 'drusoft_speedy':
				$s = self::instance_settings( 'drushfo_speedy' );
				self::login(
					'speedy',
					array(
						'account_user'     => $s['speedy_username'] ?? '',
						'account_password' => $s['speedy_password'] ?? '',
					),
					$count
				);
				self::fill( 'courier_speedy', 'sender_name', $s['sender_name'] ?? '', $count );
				self::fill( 'courier_speedy', 'sender_phone', $s['sender_phone'] ?? '', $count );

				foreach ( self::orders_with( '_drushfo_waybill_id' ) as $order ) {
					self::waybill( $order, 'speedy', array( $order->get_meta( '_drushfo_waybill_id' ) ), '', array( 'drushfo_speedy' ), $count );
				}

				self::zones( 'drushfo_speedy', 'speedy', array( 'office', 'automat', 'address' ), $count );
				break;

			case 'econt_delivery':
				foreach ( self::orders_with( '_order_waybill_id' ) as $order ) {
					self::waybill( $order, 'econt', array( $order->get_meta( '_order_waybill_id' ) ), '', array( 'delivery_with_econt' ), $count );
				}

				self::zones( 'delivery_with_econt', 'econt', array( 'office', 'automat', 'address' ), $count );
				$notes[] = __( 'The Econt key of that plugin works only with Econt\'s "Deliver with Econt" service. Enter your Econt username and password in Couriers > Econt.', 'nashenski-commerce' );
				break;

			case 'speedy_official':
				$s = (array) get_option( 'woocommerce_speedy_shipping_settings', array() );
				self::login(
					'speedy',
					array(
						'account_user'     => $s['speedy_name'] ?? '',
						'account_password' => $s['speedy_password'] ?? '',
					),
					$count
				);

				foreach ( self::orders_with( 'shipping_speedy_waybill' ) as $order ) {
					$waybill = json_decode( (string) $order->get_meta( 'shipping_speedy_waybill' ), true );
					$parcels = wp_list_pluck( (array) ( $waybill['parcels'] ?? array() ), 'id' );
					self::waybill( $order, 'speedy', $parcels ? $parcels : array( $waybill['id'] ?? '' ), '', array( 'speedy_shipping' ), $count );
				}

				self::zones( 'speedy_shipping', 'speedy', array( 'office', 'automat', 'address' ), $count );
				break;
		}

		$report = array(
			/* translators: %d: number */
			sprintf( _n( '%d option', '%d options', $count['settings'], 'nashenski-commerce' ), $count['settings'] ),
			/* translators: %d: number */
			sprintf( _n( '%d order waybill', '%d order waybills', $count['waybills'], 'nashenski-commerce' ), $count['waybills'] ),
			/* translators: %d: number */
			sprintf( _n( '%d shipping zone method', '%d shipping zone methods', $count['zones'], 'nashenski-commerce' ), $count['zones'] ),
		);

		if ( $count['documents'] ) {
			/* translators: %d: number */
			$report[] = sprintf( _n( '%d document number', '%d document numbers', $count['documents'], 'nashenski-commerce' ), $count['documents'] );
		}

		if ( $count['skipped'] ) {
			/* translators: %d: number */
			$report[] = sprintf( _n( '%d document number skipped (conflict)', '%d document numbers skipped (conflict)', $count['skipped'], 'nashenski-commerce' ), $count['skipped'] );
		}

		if ( $count['companies'] ) {
			/* translators: %d: number of orders */
			$report[] = sprintf( _n( '%d order with company details', '%d orders with company details', $count['companies'], 'nashenski-commerce' ), $count['companies'] );
		}

		if ( $count['kept'] ) {
			/* translators: %d: number of settings */
			$report[] = sprintf( __( 'Already set, kept as it is: %d', 'nashenski-commerce' ), $count['kept'] );
		}

		$kept = self::keep( $slug );

		if ( $kept ) {
			/* translators: %d: number of orders */
			$report[] = sprintf( _n( '%d order keeps everything the old plugin saved on it (see "From earlier plugins" on the order)', '%d orders keep everything the old plugin saved on them (see "From earlier plugins" on the order)', $kept, 'nashenski-commerce' ), $kept );
		}

		$report = array_merge( $report, $notes );

		$done          = (array) get_option( self::DONE_OPTION, array() );
		$done[ $slug ] = array(
			'time'   => time(),
			'report' => $report,
		);
		if ( isset( self::NUMBERING[ $slug ] ) ) {
			$done[ $slug ]['last_id'] = self::n18_last_id( $slug ); // n18_refresh() compares it: a larger table means the plugin ran again.
		}
		update_option( self::DONE_OPTION, $done, false );
		if ( isset( self::NUMBERING[ $slug ] ) ) {
			self::n18_set_state( 'done', $slug );
		}
		wp_cache_flush();

		return $report;
	}

	/**
	 * After an import, asks the owner to deactivate the old plugins that are still active, with a
	 * link to the Plugins screen. A plugin must not change the state of other plugins.
	 *
	 * @param array $plugins Plugin file => name.
	 */
	public static function ask_to_deactivate( $plugins ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$names   = array();
		$network = false;

		foreach ( $plugins as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$names[] = $name;
				// A network-activated plugin is deactivated on the network Plugins screen.
				$network = $network || ( is_multisite() && is_plugin_active_for_network( $file ) );
			}
		}

		if ( ! $names || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: plugin names */
					__( 'The import is done. Please deactivate %s: Nashenski Commerce does its work now.', 'nashenski-commerce' ),
					implode( ', ', $names )
				)
			),
			esc_url( $network ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ),
			esc_html__( 'Go to Plugins', 'nashenski-commerce' )
		);
	}

	/**
	 * "Фактури?" of the N-18 plugin (notasuptooptions[document_type]: "invoice" or "purchase_order")
	 * as "Enable invoices" and "How to issue invoices". Its invoiced orders were all in its NRA file.
	 * "Издаване на фактури" (manual_invoice: every order, by hand, or orders with invoice details)
	 * has no setting here: the invoice is made when the customer asks for one.
	 *
	 * @param array $o The plugin's options.
	 * @return array enabled (yes or no) and mode.
	 */
	public static function n18_invoices( $o ) {
		return \Nashenski\Documents\Mode::from_old( 'invoice' === ( $o['document_type'] ?? '' ) ? 'only_for_company' : 'disable', true );
	}

	/**
	 * Company details, invoice settings and document numbers of the N-18 plugin.
	 *
	 * @param mixed $o     O.
	 * @param mixed $count Count.
	 * @param array $notes Lines added to the report.
	 * @param int   $after Rows after this id are new since the last import and get notes on a clash; -1 for none.
	 */
	private static function n18( $o, &$count, &$notes = array(), $after = -1 ) {
		$map = array(
			'store'     => array(
				'company_name'    => 'seller_company_name',
				'company_id'      => 'seller_company_id',
				'vat_number'      => 'seller_company_vat_num',
				'manager'         => 'seller_company_mol',
				'address'         => 'seller_company_address',
				'town'            => 'seller_company_city',
				'email'           => 'seller_company_email',
				'phone'           => 'seller_company_phone',
				'nra_shop_number' => 'shop_nap_id',
				'domain'          => 'shop_domain_name',
			),
			'documents' => array(
				'author'           => 'invoice_doccreator',
				'footer'           => 'document_footer',
				'accountant_email' => 'notasupto_xml_send_emails',
			),
		);

		foreach ( $map as $area => $fields ) {
			foreach ( $fields as $ours => $theirs ) {
				self::fill( $area, $ours, is_string( $o[ $theirs ] ?? null ) ? $o[ $theirs ] : '', $count );
			}
		}

		self::invoices_on( self::n18_invoices( $o ), $count );

		// Order documents keep their numbers; the next numbers continue after the highest one.
		self::n18_numbers( self::table_rows( 'notasupto_documents' ), $count, $notes, $after );

		$count['settings'] += (int) \Nashenski\Documents\Numbering::continue_after(
			function () {
				return self::n18_highest();
			}
		);
	}

	/**
	 * "Enable invoices" and "How to issue invoices" from another plugin: only turned on, never off, so a
	 * choice already made in Nashenski stays.
	 *
	 * @param array $pair  From Documents\Mode::from_old().
	 * @param array $count Counters of the report.
	 */
	private static function invoices_on( $pair, &$count ) {
		if ( 'yes' === $pair['enabled'] && 'yes' === \Nashenski\Core\Settings::get( 'documents', 'invoices' ) ) {
			++$count['kept'];
		} elseif ( 'yes' === $pair['enabled'] ) {
			\Nashenski\Documents\Mode::save( $pair );
			$count['settings'] += 2;
		}
	}

	/**
	 * Order documents and invoices of the N-18 plugin keep their numbers on their orders (import_numbers()).
	 *
	 * @param array $rows  Rows of its documents table.
	 * @param array $count Counters of the report.
	 * @param array $notes Lines added to the report.
	 * @param int   $after Rows after this id get a note on a clash (new since the last import); -1 for none.
	 */
	private static function n18_numbers( $rows, &$count, &$notes = array(), $after = -1 ) {
		$keys  = array(
			'purchase_order' => '_nashenski_receipt_number',
			'invoice'        => '_nashenski_invoice_number',
		);
		$items = array();

		foreach ( $rows as $row ) {
			if ( isset( $keys[ $row['type'] ] ) ) {
				$items[] = array(
					'id'     => $row['id'],
					'order'  => $row['order_id'],
					'record' => $row['order_id'],
					'meta'   => $keys[ $row['type'] ],
					'number' => $row['num'],
					'option' => 'purchase_order' === $row['type'] ? 'next_invoice_number' : 'next_invoice_separate_number',
				);
			}
		}

		self::import_numbers( $items, $count, $notes, $after, 'mreja_n18' );
	}

	/**
	 * Document numbers of another plugin, kept on their orders and refunds. A record that already has a
	 * number keeps it (import_number()), so running it twice is harmless.
	 *
	 * On a rerun, the plugin was active again and may have reused numbers Nashenski Commerce gave out
	 * meanwhile: each order whose number clashes gets a note, and the report lists them to correct.
	 *
	 * @param iterable $items Numbers: id (of its row), order, record (the order or refund that gets it), meta,
	 *                        number, option (the sequence) and more (meta saved with an imported number).
	 * @param array    $count Counters of the report.
	 * @param array    $notes Lines added to the report.
	 * @param int      $after Rows after this id get a note on a clash (new since the last import); -1 for none.
	 * @param string   $slug  Source.
	 */
	private static function import_numbers( $items, &$count, &$notes, $after, $slug ) {
		$clashes = array();
		$seen    = 0;

		foreach ( $items as $item ) {
			++$seen;
			if ( 0 === $seen % 100 ) {
				wp_cache_flush_runtime(); // As orders_with(): the order cache would grow with every order.
			}
			$record = wc_get_order( $item['record'] );

			if ( ! $record ) {
				continue;
			}

			try {
				if ( \Nashenski\Documents\Numbering::import_number( $record, $item['meta'], $item['number'], $item['option'] ) ) {
					++$count['documents'];

					if ( ! empty( $item['more'] ) ) {
						foreach ( $item['more'] as $key => $value ) {
							$record->update_meta_data( $key, $value );
						}
						$record->save();
					}
					continue;
				}
				// The record already has a number: a clash only when it is another one.
				$clash = (int) $record->get_meta( $item['meta'] ) !== (int) $item['number'];
			} catch ( \RuntimeException $e ) {
				// A duplicate, empty or locked number: that record stays as it is and is reported.
				++$count['skipped'];
				$clash = true;
			}

			$order = $clash && $after >= 0 && (int) $item['id'] > $after ? wc_get_order( $item['order'] ) : null;

			if ( $order ) {
				$number = str_pad( (string) $item['number'], 10, '0', STR_PAD_LEFT );
				$order->add_order_note(
					'bulcommerce' === $slug
						/* translators: %s: document number */
						? sprintf( __( 'BulCommerce gave this order document number %s, which clashes with a number Nashenski Commerce already gave out. Correct the documents of this order.', 'nashenski-commerce' ), $number )
						/* translators: %s: document number */
						: sprintf( __( 'The old N-18 plugin gave this order document number %s, which clashes with a number Nashenski Commerce already gave out. Correct the documents of this order.', 'nashenski-commerce' ), $number )
				);
				$clashes[] = '#' . $order->get_order_number();
			}
		}

		if ( $clashes ) {
			$list    = implode( ', ', array_unique( $clashes ) );
			$notes[] = 'bulcommerce' === $slug
				/* translators: %s: order numbers */
				? sprintf( __( 'Orders whose BulCommerce number clashes; correct their documents: %s', 'nashenski-commerce' ), $list )
				/* translators: %s: order numbers */
				: sprintf( __( 'Orders whose N-18 number clashes; correct their documents: %s', 'nashenski-commerce' ), $list );
		}
	}

	/**
	 * Rows of a numbering source after this id are new since its last import and get a note on a clash.
	 * A first import notes them all when documents were paused for it ("first": the plugin may have reused
	 * our numbers), else none (-1).
	 *
	 * @param string $slug Source.
	 * @return int
	 */
	private static function rerun_after( $slug ) {
		$before = ( (array) get_option( self::DONE_OPTION, array() ) )[ $slug ] ?? null;

		return null === $before ? ( 'first' === self::n18_state( $slug ) ? 0 : -1 ) : (int) ( $before['last_id'] ?? 0 );
	}

	/**
	 * BulCommerce: its settings, couriers and shipping zones, its document numbers and the data on its
	 * orders. Its licence key, Stripe settings, BOX NOW webhook key and backup token are never read.
	 *
	 * @param array $count Counters of the report.
	 * @param array $notes Lines added to the report.
	 * @param int   $after Rows after this id get a note on a clash (new since the last import); -1 for none.
	 */
	private static function bulcommerce( &$count, &$notes, $after ) {
		global $wpdb;

		self::bulcom_settings( $count );
		self::bulcom_cod( self::bulcom_zones( $count, self::bulcom_couriers( $count, $notes ) ), $count );
		self::bulcom_numbers( $count, $notes, $after );

		// The same order can come up under several keys: bulcom_order() changes only what is not ours yet.
		foreach ( array( '_bulcom_delivery', '_bulcom_waybill', '_bulcom_wants_invoice', '_wc_other/bulcom/wants-invoice' ) as $key ) {
			foreach ( self::orders_with( $key ) as $order ) {
				self::bulcom_order( $order, $count );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import; no WordPress API searches post content.
		$page = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_status = %s AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 1', $wpdb->posts, 'publish', '%' . $wpdb->esc_like( '[bulcommerce_tracking' ) . '%', '%' . $wpdb->esc_like( '[bulcommerce_withdrawal' ) . '%' ) );

		if ( $page ) {
			$notes[] = __( 'A published page uses the [bulcommerce_tracking] or [bulcommerce_withdrawal] shortcode, which stops working without BulCommerce. Replace it on that page.', 'nashenski-commerce' );
		}
	}

	/**
	 * BulCommerce's company, document, NRA, accountant and NepoStop settings.
	 *
	 * @param array $count Counters of the report.
	 */
	private static function bulcom_settings( &$count ) {
		$s = get_option( 'bulcom_settings' );

		if ( is_array( $s ) ) {
			// Its defaults where it saved no value.
			$s   = array_map( fn( $value ) => is_scalar( $value ) ? trim( (string) $value ) : '', $s ) + array(
				'documents'             => 'yes',
				'seller_vat_registered' => 'yes',
				'issue_on_status'       => 'completed',
				'nra_audit'             => 'yes',
				'vies_check'            => 'yes',
			);
			$map = array(
				'store'     => array(
					'company_name'        => 'seller_name',
					'company_id'          => 'seller_eik',
					'manager'             => 'seller_mol',
					'vat_number'          => 'seller_vat_number',
					'town'                => 'seller_city',
					'address'             => 'seller_address',
					'phone'               => 'seller_phone',
					'email'               => 'seller_email',
					'vat_number_required' => 'vat_number_required',
				),
				'documents' => array(
					'author'       => 'document_author',
					'author_code'  => 'document_id_code',
					'footer'       => 'document_footer',
					'pdf_logo'     => 'document_logo',
					'amount_words' => 'amount_in_words',
					'vies_check'   => 'vies_check',
				),
				'nra'       => array( 'audit_file' => 'nra_audit' ),
			);

			foreach ( $map as $area => $fields ) {
				foreach ( $fields as $ours => $theirs ) {
					self::fill( $area, $ours, $s[ $theirs ] ?? '', $count );
				}
			}

			self::fill( 'store', 'vat_exempt_113_9', 'no' === $s['seller_vat_registered'] ? 'yes' : 'no', $count );
			self::fill( 'documents', 'due_days', preg_replace( '/\D/', '', $s['payment_due_days'] ?? '' ), $count );
			self::fill(
				'documents',
				'issue_on',
				array(
					'placed'    => 'order_created',
					'completed' => 'order_completed',
				)[ $s['issue_on_status'] ] ?? '',
				$count
			);

			// Its invoices were in its NRA audit file.
			if ( 'yes' === $s['documents'] ) {
				self::fill( 'modules', 'documents', 'yes', $count );
				self::invoices_on( \Nashenski\Documents\Mode::from_old( 'only_for_company', true ), $count );
			}
		}

		$nra = get_option( 'bulcom_nra' );

		if ( is_array( $nra ) ) {
			self::fill( 'store', 'nra_shop_number', is_scalar( $nra['e_shop_n'] ?? null ) ? $nra['e_shop_n'] : '', $count );
			self::fill( 'store', 'domain', is_scalar( $nra['domain_name'] ?? null ) ? $nra['domain_name'] : '', $count );

			// Payment types 1 to 6 are the same codes; 0 means it chose none.
			foreach ( (array) ( $nra['gateways'] ?? array() ) as $id => $gateway ) {
				$id = sanitize_key( (string) $id );
				if ( is_array( $gateway ) && '' !== $id ) {
					self::fill( 'nra', 'payment_' . $id, (int) ( $gateway['paym'] ?? 0 ) ? (int) $gateway['paym'] : '', $count );
					self::fill( 'nra', 'pos_' . $id, is_scalar( $gateway['pos_n'] ?? null ) ? $gateway['pos_n'] : '', $count );
					self::fill( 'nra', 'provider_' . $id, is_scalar( $gateway['proc_id'] ?? null ) ? $gateway['proc_id'] : '', $count );
					self::fill( 'nra', 'refund_' . $id, self::bulcommerce_refund_way( $id, $gateway ), $count );
				}
			}
		}

		$accountant = get_option( 'bulcom_accountant' );

		if ( is_array( $accountant ) ) {
			self::fill( 'documents', 'accountant_email', is_scalar( $accountant['emails'] ?? null ) ? $accountant['emails'] : '', $count );
			// Its monthly email carries the NRA audit file unless that was turned off.
			self::fill( 'nra', 'monthly_email', 'yes' === ( $accountant['enabled'] ?? '' ) && 'no' !== ( $accountant['nra'] ?? '' ) ? 'yes' : '', $count );
			self::fill( 'documents', 'copies', 'yes' === ( $accountant['copy_invoice'] ?? '' ) || 'yes' === ( $accountant['copy_credit_note'] ?? '' ) ? 'yes' : '', $count );
		}

		$risk = get_option( 'bulcom_risk' );

		if ( is_array( $risk ) && is_string( $risk['api_key'] ?? null ) && '' !== trim( $risk['api_key'] ) ) {
			$risk += array(
				'enabled'     => 'no',
				'action'      => 'warn',
				'min_percent' => '30',
				'report'      => 'yes',
			);
			self::fill( 'checks', 'nepostop_key', $risk['api_key'], $count );
			self::fill( 'checks', 'nepostop', 'yes' === $risk['enabled'] ? 'yes' : '', $count );
			self::fill( 'checks', 'nepostop_warn_level', is_scalar( $risk['min_percent'] ) ? $risk['min_percent'] : '', $count );
			self::fill( 'checks', 'nepostop_share_waybills', 'yes' === $risk['report'] ? 'yes' : '', $count );

			// "Block": no cash on delivery at checkout for a flagged phone.
			if ( 'block' === $risk['action'] ) {
				self::fill( 'checks', 'nepostop_block_gateways', wp_json_encode( array( 'cod' ) ), $count );
				self::fill( 'checks', 'at_checkout', 'yes', $count );
			}
		}
	}

	/**
	 * BulCommerce's courier settings (bulcom_courier_{courier}). Returns courier => the payment methods for
	 * which the customer pays the courier on its new shipping methods (BOX NOW has none).
	 *
	 * @param array $count Counters of the report.
	 * @param array $notes Lines added to the report.
	 * @return array
	 */
	private static function bulcom_couriers( &$count, &$notes ) {
		$pays  = array();
		$fixed = array();
		$names = array(
			'econt'  => __( 'Econt', 'nashenski-commerce' ),
			'speedy' => __( 'Speedy', 'nashenski-commerce' ),
			'boxnow' => __( 'BOX NOW', 'nashenski-commerce' ),
			'pigeon' => __( 'Pigeon Express', 'nashenski-commerce' ),
		);

		foreach ( $names as $courier => $name ) {
			$c = get_option( 'bulcom_courier_' . $courier );

			if ( ! is_array( $c ) ) {
				continue;
			}

			// Its defaults where it saved no value.
			$c      = array_map( fn( $value ) => is_scalar( $value ) ? trim( (string) $value ) : '', $c ) + array(
				'environment'  => '',
				'origin_type'  => 'office',
				'payer'        => 'receiver',
				'allow_return' => 'yes',
				'base_url'     => '',
			);
			$yes    = fn( $on ) => $on ? 'yes' : '';
			$office = '' !== ( $c['sender_office_code'] ?? '' ) ? 'officeID-' . $c['sender_office_code'] : '';
			$auto   = $yes( 'placed' === ( $c['auto_create_status'] ?? '' ) );
			$size   = $yes( 'yes' === ( $c['auto_dimensions'] ?? '' ) );
			$insure = $yes( in_array( $c['declared_value'] ?? '', array( 'cod', 'yes' ), true ) );

			switch ( $courier ) {
				case 'econt':
				case 'speedy':
					$login  = array(
						'account_user'     => $c['username'] ?? '',
						'account_password' => $c['password'] ?? '',
					);
					$fields = array(
						'sender_name'            => $c['sender_name'] ?? '',
						'sender_phone'           => $c['sender_phone'] ?? '',
						'sender_kind'            => $c['origin_type'],
						'sender_office'          => $office,
						'variations_in_contents' => $yes( 'yes' === ( $c['variant_attributes'] ?? '' ) ),
						'auto_waybill'           => $auto,
						'insure'                 => $insure,
						'locker_size'            => $size,
					);

					if ( 'econt' === $courier ) {
						$login['mode']               = 'production' === $c['environment'] ? 'live' : 'demo';
						$fields['sender_pay_method'] = $c['sender_payment_method'] ?? '';
						$fields['cod_agreement']     = $c['cod_payout_template'] ?? '';
					} else {
						$fields['cod_postal_transfer'] = $yes( 'POSTAL_MONEY_TRANSFER' === ( $c['cod_processing'] ?? '' ) );
						$fields['cod_cash_receipt']    = $yes( 'yes' === ( $c['cod_fiscal_receipt'] ?? '' ) );
					}
					break;

				case 'boxnow':
					$login  = array(
						'account_id'     => $c['client_id'] ?? '',
						'account_secret' => $c['client_secret'] ?? '',
						'mode'           => 'production' === $c['environment'] ? 'live' : 'demo',
					);
					$fields = array(
						'sender_name'   => $c['sender_name'] ?? '',
						'sender_phone'  => $c['sender_phone'] ?? '',
						'sender_email'  => $c['sender_email'] ?? '',
						'sender_locker' => '' !== ( $c['origin_location_id'] ?? '' ) ? 'originID-' . $c['origin_location_id'] : '',
						'returns'       => $yes( 'no' !== $c['allow_return'] ),
						'auto_waybill'  => $auto,
					);
					break;

				default:
					// Our Pigeon Express sender has no name or phone field.
					$login  = array(
						'account_key'    => $c['api_key'] ?? '',
						'account_secret' => $c['api_secret'] ?? '',
						'mode'           => false !== strpos( $c['base_url'], 'api-demo' ) ? 'sandbox' : 'live',
					);
					$fields = array(
						'sender_kind'    => $c['origin_type'],
						'sender_office'  => $office,
						'sender_town'    => '' !== ( $c['sender_city_id'] ?? '' ) ? 'cityID-' . $c['sender_city_id'] : '',
						'sender_address' => $c['sender_address_line'] ?? '',
						'auto_waybill'   => $auto,
						'locker_size'    => $size,
						'service_insure' => $insure,
					);
			}

			self::login( $courier, $login, $count );

			foreach ( $fields as $key => $value ) {
				self::fill( 'courier_' . $courier, $key, $value, $count );
			}

			if ( 'yes' === ( $c['enabled'] ?? '' ) ) {
				self::fill( 'modules', $courier, 'yes', $count );
			}

			if ( 'boxnow' !== $courier ) {
				$pays[ $courier ] = 'sender' === $c['payer'] ? array() : array( 'cod' );
			}

			if ( 'receiver_fixed' === $c['payer'] ) {
				$fixed[] = $name;
			}
		}

		if ( $fixed ) {
			/* translators: %s: courier names */
			$notes[] = sprintf( __( '%s: in BulCommerce the customer paid a fixed delivery price. The new shipping methods have the customer pay the courier on cash on delivery orders. Check "Customer pays the courier" on them.', 'nashenski-commerce' ), implode( ', ', $fixed ) );
		}

		return $pays;
	}

	/**
	 * Our methods (one per BulCommerce method) in every zone that has an enabled BulCommerce method, with its
	 * title and free shipping total; the BulCommerce method is turned off. Returns its id and instance (and
	 * its id alone) => ours, for the cash on delivery methods list.
	 *
	 * @param array $count Counters of the report.
	 * @param array $pays  Courier => payment methods for which the customer pays the courier.
	 * @return array
	 */
	private static function bulcom_zones( &$count, $pays ) {
		global $wpdb;

		$table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
		$moved = array();

		foreach ( self::BULCOM_METHODS as $old => list( $courier, $type ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import; no WordPress API lists zone methods by ID.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT zone_id, instance_id FROM %i WHERE method_id = %s AND is_enabled = 1', $table, $old ), ARRAY_A );

			foreach ( $rows as $row ) {
				$s        = (array) get_option( "woocommerce_{$old}_{$row['instance_id']}_settings", array() );
				$free     = str_replace( ',', '.', is_scalar( $s['free_over'] ?? null ) ? trim( (string) $s['free_over'] ) : '' );
				$settings = array(
					'title'     => is_scalar( $s['title'] ?? null ) ? (string) $s['title'] : '',
					'free_over' => is_numeric( $free ) && (float) $free > 0 ? $free : '',
				);

				if ( isset( $pays[ $courier ] ) ) {
					$settings[ \Nashenski\Courier\Fee::FIELD ] = $pays[ $courier ];
				}

				$zone            = new \WC_Shipping_Zone( (int) $row['zone_id'] );
				$count['zones'] += count( self::add_methods( $zone, $courier, array( $type ), array( $type => $settings ) ) );

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the old method is turned off, not deleted.
				$wpdb->update( $table, array( 'is_enabled' => 0 ), array( 'instance_id' => (int) $row['instance_id'] ) );

				foreach ( $zone->get_shipping_methods() as $instance => $method ) {
					if ( 'nashenski_' . $courier === $method->id && $type === (string) $method->get_option( 'delivery' ) ) {
						$moved[ $old . ':' . $row['instance_id'] ] = 'nashenski_' . $courier . ':' . $instance;
					}
				}
			}
		}

		\WC_Cache_Helper::get_transient_version( 'shipping', true );

		return $moved;
	}

	/**
	 * Cash on delivery limited to some BulCommerce methods ("bulcom_econt_office:5") is limited to our methods
	 * that replace them.
	 *
	 * @param array $moved Its method and instance => ours (bulcom_zones()).
	 * @param array $count Counters of the report.
	 */
	private static function bulcom_cod( $moved, &$count ) {
		$cod = get_option( 'woocommerce_cod_settings' );

		if ( ! $moved || ! is_array( $cod ) || empty( $cod['enable_for_methods'] ) || ! is_array( $cod['enable_for_methods'] ) ) {
			return;
		}

		// A bare method id ("bulcom_econt_office", any instance) becomes each of our instances that replace one of
		// its instances: our bare id would also allow the courier's other delivery types.
		$methods = array();
		foreach ( $cod['enable_for_methods'] as $method ) {
			$ours = isset( $moved[ $method ] ) ? array( $moved[ $method ] ) : array();
			foreach ( $moved as $old => $new ) {
				if ( ! str_contains( (string) $method, ':' ) && str_starts_with( (string) $old, $method . ':' ) ) {
					$ours[] = $new;
				}
			}
			$methods = array_merge( $methods, $ours ? $ours : array( $method ) );
		}
		$methods = array_values( array_unique( $methods ) );

		if ( $methods !== $cod['enable_for_methods'] ) {
			$cod['enable_for_methods'] = $methods;
			update_option( 'woocommerce_cod_settings', $cod );
			++$count['settings'];
		}
	}

	/**
	 * The numbers of BulCommerce's sales documents, invoices and credit notes on their orders and refunds.
	 * Its series are separate: sales documents continue our NRA document counter, invoices and credit notes
	 * our invoice counter. The counters move first, so the invoice counter is set before its invoices come
	 * in (import_number() would take an empty one as shared numbering). Annulled documents keep their numbers
	 * only in "From earlier plugins", as do proforma invoices, confirmations, annulments and credit notes of
	 * a separate series.
	 *
	 * @param array $count Counters of the report.
	 * @param array $notes Lines added to the report.
	 * @param int   $after Rows after this id get a note on a clash (new since the last import); -1 for none.
	 */
	private static function bulcom_numbers( &$count, &$notes, $after ) {
		global $wpdb;

		$table = self::n18_table( 'bulcommerce' );

		if ( ! $table ) {
			return;
		}

		$count['settings'] += (int) \Nashenski\Documents\Numbering::continue_after(
			function () {
				return self::bulcom_highest();
			}
		);

		self::import_numbers( self::bulcom_items( $table ), $count, $notes, $after, 'bulcommerce' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import from another plugin's own table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE series = %s LIMIT 1', $table, 'credit_note' ) ) ) {
			$notes[] = __( 'BulCommerce numbered its credit notes apart from its invoices. Those credit notes keep their numbers in "From earlier plugins" on their orders. New invoices and credit notes continue after both.', 'nashenski-commerce' );
		}
	}

	/**
	 * The BulCommerce numbers to import (import_numbers()), from its documents of WooCommerce orders that
	 * were not annulled, 500 rows at a time without their content.
	 *
	 * @param string $table Its documents table.
	 * @return \Generator
	 */
	private static function bulcom_items( $table ) {
		global $wpdb;

		$last = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import from another plugin's own table, page by page.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, doc_type, series, number, order_id, refund_id, issued_at FROM %i WHERE shop = %s AND id > %d AND doc_type IN (%s, %s, %s) AND id NOT IN (SELECT related_id FROM %i WHERE doc_type = %s AND related_id IS NOT NULL) ORDER BY id LIMIT 500', $table, 'woocommerce', $last, 'receipt', 'invoice', 'credit_note', $table, 'annulment' ), ARRAY_A );

			foreach ( $rows as $row ) {
				$last = (int) $row['id'];
				$item = array(
					'id'     => $row['id'],
					'order'  => $row['order_id'],
					'record' => $row['order_id'],
					'number' => $row['number'],
					'meta'   => '_nashenski_invoice_number',
					'option' => 'next_invoice_separate_number',
				);
				$date = ( new \DateTimeImmutable( (string) $row['issued_at'] ) )->format( 'd-m-Y' );

				if ( 'receipt' === $row['doc_type'] ) {
					yield array(
						'meta'   => '_nashenski_receipt_number',
						'option' => 'next_invoice_number',
					) + $item;
				} elseif ( 'invoice' === $row['doc_type'] ) {
					yield $item + array( 'more' => array( '_nashenski_invoice_date' => $date ) );
				} elseif ( 'invoice' === $row['series'] && $row['refund_id'] ) {
					// A credit note in the invoice series, on its refund.
					yield array(
						'record' => $row['refund_id'],
						'more'   => array( '_nashenski_credit_note_date' => $date ),
					) + $item;
				}
			}
			$full = 500 === count( $rows );
		} while ( $full );
	}

	/**
	 * The highest numbers BulCommerce gave out, by the sequence of ours that continues them: its documents
	 * of every shop (its FluentCart orders share the series) and where a series was set to start (its next
	 * number). Proforma invoices, confirmations and annulments have no sequence here.
	 *
	 * @return array Sequence setting => highest number.
	 */
	private static function bulcom_highest() {
		global $wpdb;

		$table   = self::n18_table( 'bulcommerce' );
		$highest = array(
			'next_invoice_number'          => 0,
			'next_invoice_separate_number' => 0,
		);
		$options = array(
			'receipt'     => 'next_invoice_number',
			'invoice'     => 'next_invoice_separate_number',
			'credit_note' => 'next_invoice_separate_number',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's own table, one grouped query.
		$rows = $table ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT series, MAX(number) AS number FROM %i GROUP BY series', $table ), ARRAY_A ) : array();

		foreach ( self::table_rows( 'bulcom_sequences' ) as $row ) {
			$rows[] = array(
				'series' => $row['series'],
				'number' => (int) $row['next_number'] - 1,
			);
		}

		foreach ( $rows as $row ) {
			if ( isset( $options[ $row['series'] ] ) ) {
				$highest[ $options[ $row['series'] ] ] = max( $highest[ $options[ $row['series'] ] ], (int) $row['number'] );
			}
		}

		return $highest;
	}

	/**
	 * A BulCommerce order in the form Nashenski reads: its courier shipping lines (method, who pays the
	 * courier and the fee), the company details with their VIES check, and its waybill. What is ours
	 * already stays, so running it twice changes nothing.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $count Counters of the report.
	 */
	private static function bulcom_order( $order, &$count ) {
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$method = self::BULCOM_METHODS[ $item->get_method_id() ] ?? null;

			if ( ! $method ) {
				continue;
			}

			$item->set_method_id( 'nashenski_' . $method[0] );

			// BOX NOW cannot charge the customer.
			if ( 'boxnow' !== $method[0] && '' !== (string) $item->get_meta( '_bulcom_receiver_pays' ) ) {
				$customer = 'yes' === $item->get_meta( '_bulcom_receiver_pays' );
				$item->update_meta_data( \Nashenski\Courier\Fee::PAYER_META, $customer ? 'customer' : 'shop' );

				if ( $customer && '' !== (string) $item->get_meta( '_bulcom_courier_fee' ) ) {
					$item->update_meta_data( \Nashenski\Courier\Fee::FEE_META, (string) $item->get_meta( '_bulcom_courier_fee' ) );
				}
			}

			$item->save();
		}

		// The block checkout keeps the details in WooCommerce's own fields, which win when they are there.
		$block  = (int) $order->meta_exists( self::BULCOM_COMPANY['is_company'][1] );
		$values = array();

		foreach ( self::BULCOM_COMPANY as $ours => $keys ) {
			$value           = $order->get_meta( $keys[ $block ] );
			$values[ $ours ] = is_scalar( $value ) ? trim( (string) $value ) : '';
		}

		// Block checkout values are as typed: cleaned as BulCommerce cleans them before its VIES check
		// (EikValidator::normalize, VatNumber::parse), so its answer matches the number.
		if ( $block ) {
			$values['_billing_nashenski_company_id'] = (string) preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', $values['_billing_nashenski_company_id'] );
			$vat                                     = strtoupper( (string) preg_replace( '/[\s\x{00A0}\x{202F}.\-]+/u', '', $values['_billing_vat_number'] ) );
			$vat                                     = preg_match( '/^\d{9,10}$/', $vat ) ? 'BG' . $vat : $vat;
			$values['_billing_vat_number']           = str_starts_with( $vat, 'GR' ) ? 'EL' . substr( $vat, 2 ) : $vat;
		}

		if ( '1' !== (string) $order->get_meta( '_billing_nashenski_is_company' ) && in_array( strtolower( $values['is_company'] ), array( '1', 'yes', 'true', 'on' ), true ) ) {
			$order->update_meta_data( '_billing_nashenski_is_company', '1' );

			if ( '' === $order->get_billing_company() ) {
				$order->set_billing_company( $values['company'] );
			}

			foreach ( array_slice( $values, 2 ) as $key => $value ) {
				if ( '' !== $value && '' === (string) $order->get_meta( $key ) ) {
					$order->update_meta_data( $key, $value );
				}
			}

			// A VIES answer counts only for the number it was asked about.
			$vies = $order->get_meta( '_bulcom_vies' );

			if ( is_array( $vies ) && in_array( $vies['status'] ?? '', array( 'valid', 'invalid' ), true ) && (string) ( $vies['number'] ?? $values['_billing_vat_number'] ) === $values['_billing_vat_number'] && '' === (string) $order->get_meta( '_nashenski_vat_number_is_validated' ) ) {
				$order->update_meta_data( '_nashenski_vat_number_is_validated', 'true' );
				$order->update_meta_data( '_nashenski_vat_number_is_valid', 'valid' === $vies['status'] ? 'true' : 'false' );
			}

			$order->save();
			++$count['companies'];
		}

		$waybill = $order->get_meta( '_bulcom_waybill' );

		if ( is_array( $waybill ) && in_array( $waybill['courier'] ?? '', array( 'econt', 'speedy', 'boxnow', 'pigeon' ), true ) ) {
			// Every parcel's number when the courier gave each one (the first is the waybill's).
			self::waybill( $order, $waybill['courier'], ! empty( $waybill['parcels'] ) ? (array) $waybill['parcels'] : array( $waybill['number'] ?? '' ), is_string( $waybill['label_url'] ?? null ) ? $waybill['label_url'] : '', array(), $count );
		}
	}

	/**
	 * The documents table of the N-18 plugin or BulCommerce, or '' once it is gone.
	 *
	 * @param string $slug Source.
	 * @return string
	 */
	private static function n18_table( $slug = 'mreja_n18' ) {
		global $wpdb;

		$table = $wpdb->prefix . self::NUMBERING[ $slug ][0];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's own table; it can be dropped at any time.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ? $table : '';
	}

	/**
	 * The highest numbers the N-18 plugin gave out, by the sequence setting that continues them: one
	 * grouped query, so its documents are never loaded.
	 *
	 * @return array Sequence setting => highest number.
	 */
	private static function n18_highest() {
		global $wpdb;

		$table   = self::n18_table();
		$shared  = ! \Nashenski\Core\Settings::single( 'counter_receipt' );
		$highest = array( 'next_invoice_number' => 0 );

		if ( ! $shared ) {
			$highest['next_invoice_separate_number'] = 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's own table, read under the numbering lock.
		$rows = $table ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT type, MAX(CAST(num AS UNSIGNED)) AS num FROM %i GROUP BY type', $table ), ARRAY_A ) : array();

		foreach ( $rows as $row ) {
			if ( isset( self::N18_SEQUENCES[ $row['type'] ] ) ) {
				// An empty separate counter means shared numbering: setting it would switch the shop to separate
				// numbering, so the shared counter has to move past the invoice numbers instead.
				$option             = $shared ? 'next_invoice_number' : self::N18_SEQUENCES[ $row['type'] ];
				$highest[ $option ] = max( $highest[ $option ], (int) $row['num'] );
			}
		}

		return $highest;
	}

	/**
	 * Whether the mreja.net N-18 plugin (or BulCommerce) is active. Its import is refused then: both plugins
	 * would give out the same document numbers.
	 *
	 * @param string $slug Source.
	 * @return bool
	 */
	public static function n18_active( $slug = 'mreja_n18' ) {
		return defined( self::NUMBERING[ $slug ][1] );
	}

	/**
	 * Whether Nashenski Commerce makes no documents and takes no numbers because of the mreja.net N-18
	 * plugin or BulCommerce: before its import ("first"), or after it was active again until its import runs
	 * again ("again"). Both would give out the same document numbers. Reads the autoloaded states only; while
	 * a plugin is active it also notices that by itself.
	 *
	 * @return bool
	 */
	public static function n18_paused() {
		return '' !== self::paused_source();
	}

	/**
	 * The source documents are paused for (n18_paused()), or ''.
	 *
	 * @return string
	 */
	private static function paused_source() {
		// Right after an update a state is not stored yet: work them out once, on any request.
		if ( false === get_option( self::N18_STATE, false ) || false === get_option( self::BULCOM_STATE, false ) ) {
			self::n18_refresh();
		}

		foreach ( array_keys( self::NUMBERING ) as $slug ) {
			$state = self::n18_state( $slug );

			if ( self::n18_active( $slug ) && 'first' !== $state && 'again' !== $state ) {
				$done  = (array) get_option( self::DONE_OPTION, array() );
				$state = empty( $done[ $slug ] ) ? 'first' : 'again';
				self::n18_set_state( $state, $slug );
			}

			if ( 'first' === $state || 'again' === $state ) {
				return $slug;
			}
		}

		return '';
	}

	/**
	 * The state of the N-18 plugin or BulCommerce (N18_STATE, BULCOM_STATE).
	 *
	 * @param string $slug Source.
	 * @return string
	 */
	public static function n18_state( $slug = 'mreja_n18' ) {
		return (string) ( 'bulcommerce' === $slug ? get_option( self::BULCOM_STATE, '' ) : get_option( self::N18_STATE, '' ) );
	}

	/**
	 * Saves a state. With "again", the import notice comes back even when it was dismissed.
	 *
	 * @param string $state State.
	 * @param string $slug  Source.
	 */
	private static function n18_set_state( $state, $slug = 'mreja_n18' ) {
		if ( self::n18_state( $slug ) !== $state && 'bulcommerce' === $slug ) {
			update_option( self::BULCOM_STATE, $state, true );
		} elseif ( self::n18_state( $slug ) !== $state ) {
			update_option( self::N18_STATE, $state, true );
		}

		$dismissed = (array) get_option( self::DISMISS_OPTION, array() );
		if ( 'again' === $state && in_array( $slug, $dismissed, true ) ) {
			update_option( self::DISMISS_OPTION, array_values( array_diff( $dismissed, array( $slug ) ) ), false );
		}
	}

	/**
	 * Works out the states of the N-18 plugin and BulCommerce, so document paths only read the flags: on the
	 * screens with their notices, the settings pages, the setup and the first request after an update. A few
	 * cheap reads each: whether its documents table has rows, and its last row id against the one the import kept.
	 */
	public static function n18_refresh() {
		foreach ( array_keys( self::NUMBERING ) as $slug ) {
			$all    = (array) get_option( self::DONE_OPTION, array() );
			$done   = $all[ $slug ] ?? array();
			$active = self::n18_active( $slug );
			$data   = $active || self::n18_has_data( $slug ); // An active plugin makes its documents.

			// An import before 0.21.7 kept no last row: from now on, documents it makes are noticed.
			if ( $done && ! isset( $done['last_id'] ) ) {
				$done['last_id'] = self::n18_last_id( $slug );
				$all[ $slug ]    = $done;
				update_option( self::DONE_OPTION, $all, false );
			}

			if ( ! $done ) {
				// Not imported: a pause only while a number could clash, so the import offer is enough otherwise. Once
				// paused (it was active, and may have reused our numbers) it stays paused until the import, while its
				// documents are there to import.
				$state = $active || ( $data && ( 'first' === self::n18_state( $slug ) || self::n18_could_clash( $slug ) ) ) ? 'first' : 'none';
			} elseif ( ! $data ) {
				$state = 'done'; // Its documents are gone, so a new import is impossible: no pause for ever.
			} elseif ( $active || 'again' === self::n18_state( $slug ) ) {
				$state = 'again';
			} elseif ( self::n18_last_id( $slug ) > (int) $done['last_id'] ) {
				$state = 'again'; // It made documents after the import, also when it was on and off without an admin page.
			} else {
				$state = 'done';
			}

			self::n18_set_state( $state, $slug );
		}
	}

	/**
	 * Whether one of our counters has not passed the highest number the N-18 plugin or BulCommerce gave out
	 * in its sequence: only then could a new number clash with one of its documents.
	 *
	 * @param string $slug Source.
	 * @return bool
	 */
	private static function n18_could_clash( $slug = 'mreja_n18' ) {
		foreach ( 'bulcommerce' === $slug ? self::bulcom_highest() : self::n18_highest() as $option => $highest ) {
			if ( $highest && (int) ( 'next_invoice_number' === $option ? \Nashenski\Core\Settings::single( 'counter_invoice' ) : \Nashenski\Core\Settings::single( 'counter_receipt' ) ) <= $highest ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the N-18 plugin or BulCommerce left documents to import: rows in its documents table. Its
	 * settings alone hold no numbers. Read on admin pages and once after an update.
	 *
	 * @param string $slug Source.
	 * @return bool
	 */
	private static function n18_has_data( $slug = 'mreja_n18' ) {
		global $wpdb;

		$table = self::n18_table( $slug );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- another plugin's own table, read on admin pages only.
		return $table && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table ) );
	}

	/**
	 * The last row id of the documents table of the N-18 plugin or BulCommerce, 0 without it.
	 *
	 * @param string $slug Source.
	 * @return int
	 */
	private static function n18_last_id( $slug = 'mreja_n18' ) {
		global $wpdb;

		$table = self::n18_table( $slug );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one primary key lookup on another plugin's table.
		return $table ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i', $table ) ) : 0;
	}

	/**
	 * Why documents are paused, for notices, notes and the order screen.
	 *
	 * @return string
	 */
	public static function paused_reason() {
		$slug   = self::paused_source();
		$slug   = '' === $slug ? 'mreja_n18' : $slug;
		$active = self::n18_active( $slug );
		$first  = 'first' === self::n18_state( $slug );

		if ( 'bulcommerce' === $slug && $first ) {
			return $active
				? __( 'Nashenski Commerce makes no invoices or other documents yet: BulCommerce has its own document numbers. Deactivate it and run its import from the Help page first; numbering then continues after its numbers. Then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' )
				: __( 'Nashenski Commerce makes no invoices or other documents yet: BulCommerce left its document numbers on this site. Run its import from the Help page first; numbering then continues after its numbers. Then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' );
		}

		if ( 'bulcommerce' === $slug ) {
			return $active
				? __( 'BulCommerce is active again and can reuse numbers Nashenski Commerce already gave out, so invoices and other documents are paused. Deactivate it at once, run its import again from the Help page and correct the orders it lists. Then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' )
				: __( 'Invoices and other documents are paused until the import of BulCommerce is run again from the Help page, because it was active again after its import. Then correct the orders the import lists and use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' );
		}

		if ( $first ) {
			return $active
				? __( 'Nashenski Commerce makes no invoices or other documents yet: the old N-18 plugin has its own document numbers. Deactivate it and run its import from the Help page first; numbering then continues after its numbers. Then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' )
				: __( 'Nashenski Commerce makes no invoices or other documents yet: the old N-18 plugin left its document numbers on this site. Run its import from the Help page first; numbering then continues after its numbers. Then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' );
		}

		return $active
			? __( 'The old N-18 plugin is active again and can reuse numbers Nashenski Commerce already gave out, so invoices and other documents are paused. Deactivate it at once, run its import again from the Help page and correct the orders it lists. Then use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' )
			: __( 'Invoices and other documents are paused until the import of the old N-18 plugin is run again from the Help page, because it was active again after its import. Then correct the orders the import lists and use "Rebuild PDFs" for orders without documents.', 'nashenski-commerce' );
	}

	/**
	 * Why the import of the N-18 plugin or BulCommerce waits.
	 *
	 * @param string $slug Source.
	 * @return string
	 */
	private static function first_text( $slug ) {
		return 'bulcommerce' === $slug
			? __( 'Deactivate BulCommerce first, then import.', 'nashenski-commerce' )
			: __( 'Deactivate the N-18 plugin first, then import.', 'nashenski-commerce' );
	}

	/**
	 * Why the import waits, with a link to the Plugins screen (the network one when the plugin is
	 * network-active) for those who can deactivate it.
	 *
	 * @param string $slug Source.
	 * @return string HTML.
	 */
	public static function n18_first_html( $slug = 'mreja_n18' ) {
		$text = esc_html( self::first_text( $slug ) );

		if ( ! current_user_can( 'activate_plugins' ) ) {
			return $text . ' ' . esc_html__( 'Ask an administrator to deactivate it.', 'nashenski-commerce' );
		}

		return $text . ' <a href="' . esc_url( self::n18_plugins_url( $slug ) ) . '">' . esc_html__( 'Go to Plugins', 'nashenski-commerce' ) . '</a>';
	}

	/**
	 * The Plugins screen where the plugin is deactivated: the network one when it is network-active.
	 *
	 * @param string $slug Source.
	 * @return string
	 */
	private static function n18_plugins_url( $slug = 'mreja_n18' ) {
		if ( is_multisite() ) {
			if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( array_keys( self::sources()[ $slug ]['plugins'] ?? array() ) as $file ) {
				if ( is_plugin_active_for_network( $file ) ) {
					return network_admin_url( 'plugins.php' );
				}
			}
		}

		return admin_url( 'plugins.php' );
	}

	/* ---------- everything the old plugin saved on orders ---------- */

	/**
	 * Copy what the plugin saved on each order (its meta and its own table rows, with tracking
	 * events and document PDF files) to the order, so it stays visible once the plugin is off.
	 * Returns the number of orders.
	 *
	 * @param mixed $slug Slug.
	 */
	public static function keep( $slug ) {
		global $wpdb;

		$spec       = self::KEEP[ $slug ] ?? array();
		$data       = array();
		$hpos       = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$meta_table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;

		foreach ( $spec['meta'] ?? array() as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import; no WordPress API finds meta by key prefix.
			$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key LIKE %s', $hpos ? 'order_id' : 'post_id', $meta_table, $wpdb->esc_like( $prefix ) . '%' ) );

			// Only which orders have such meta is read here. The values come from the order below: WooCommerce has them ready.
			$data += array_fill_keys( $ids, array() );
		}

		$tracking = array();

		foreach ( 'mreja_econt' === $slug ? self::table_rows( 'econt_loading_tracking' ) : array() as $event ) {
			$tracking[ $event['econt_loading_id'] ][] = $event;
		}

		foreach ( $spec['tables'] ?? array() as $table ) {
			// BulCommerce's documents carry their whole content: only their orders here, the rows one order at a time below.
			if ( 'bulcom_documents' === $table ) {
				$documents = self::n18_table( 'bulcommerce' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import from another plugin's own table.
				$data += array_fill_keys( $documents ? (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT order_id FROM %i WHERE shop = %s', $documents, 'woocommerce' ) ) : array(), array() );
				continue;
			}

			foreach ( self::table_rows( $table ) as $row ) {
				if ( empty( $row['order_id'] ) ) {
					continue;
				}

				if ( 'econt_loading' === $table ) {
					$row['tracking'] = $tracking[ $row['econt_loading_id'] ] ?? array();
				} elseif ( 'notasupto_documents' === $table ) {
					$row['pdf'] = self::n18_files( $row );
				} elseif ( 'econt_order' === $table ) {
					$row['data'] = self::safe_unserialize( $row['data'] );
				}

				$data[ $row['order_id'] ][ $table ][] = $row;
			}
		}

		$count = 0;
		$seen  = 0;

		foreach ( $data as $order_id => $values ) {
			++$seen;
			if ( 0 === $seen % 100 ) {
				wp_cache_flush_runtime(); // As orders_with(): the order cache would grow with every order.
			}
			$order = wc_get_order( $order_id );

			// Meta of other posts (products) with the same prefix is not order data.
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}

			$meta = array();

			foreach ( $order->get_meta_data() as $entry ) {
				foreach ( $spec['meta'] ?? array() as $prefix ) {
					// As the LIKE above: the start of the key, in any letter case.
					if ( 0 === stripos( (string) $entry->key, $prefix ) ) {
						$meta[ $entry->key ] = self::plain( $entry->value );
					}
				}
			}

			if ( 'bulcommerce' === $slug ) {
				$values += array_filter( array( 'bulcom_documents' => self::bulcom_documents( $order_id ) ) );
			}

			$legacy          = (array) $order->get_meta( self::LEGACY_META );
			$legacy[ $slug ] = $meta + $values;
			$order->update_meta_data( self::LEGACY_META, $legacy );
			$order->save();
			++$count;
		}

		return $count;
	}

	/**
	 * The PDF files the N-18 plugin saved for a document (uploads/notasupto/Y/m/type-number*.pdf).
	 *
	 * @param mixed $row Row.
	 */
	private static function n18_files( $row ) {
		$upload = wp_upload_dir();
		// "type-number-hash.pdf" (Bulgarian) and "type-number_lang-hash.pdf", so invoice 12 never matches invoice 120.
		$base        = $upload['basedir'] . '/notasupto/*/*/' . str_replace( '/', '-', $row['type'] . '-' . $row['num'] );
		$dashed      = glob( $base . '-*.pdf' );
		$underscored = glob( $base . '_*.pdf' );
		$files       = array_merge( false === $dashed ? array() : $dashed, false === $underscored ? array() : $underscored );

		return array_map(
			function ( $file ) use ( $upload ) {
				return $upload['baseurl'] . str_replace( '\\', '/', substr( $file, strlen( $upload['basedir'] ) ) );
			},
			$files
		);
	}

	/**
	 * BulCommerce's documents of one WooCommerce order, with their content (it stored no PDF files).
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	private static function bulcom_documents( $order_id ) {
		global $wpdb;

		$table = self::n18_table( 'bulcommerce' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import from another plugin's own table.
		$rows = $table ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE shop = %s AND order_id = %d ORDER BY id', $table, 'woocommerce', $order_id ), ARRAY_A ) : array();

		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['payload'] = json_decode( (string) ( $row['payload'] ?? '' ), true );
		}

		return $rows;
	}

	/**
	 * Add legacy box.
	 *
	 * @param mixed $type Type.
	 * @param mixed $source Order or post.
	 */
	public static function add_legacy_box( $type, $source = null ) {
		$order = $source instanceof \WC_Order ? $source : ( isset( $source->ID ) ? wc_get_order( $source->ID ) : null );

		if ( $order && $order->get_meta( self::LEGACY_META ) ) {
			add_meta_box( 'nashenski_legacy', __( 'From earlier plugins', 'nashenski-commerce' ), array( __CLASS__, 'legacy_box' ), $type, 'normal', 'low' );
		}
	}

	/**
	 * Legacy box.
	 *
	 * @param mixed $source Order or post.
	 */
	public static function legacy_box( $source ) {
		$order = $source instanceof \WC_Order ? $source : wc_get_order( $source->ID );
		$names = self::names();

		echo '<p class="description">' . esc_html__( 'What the earlier plugins saved on this order, kept when their data was imported.', 'nashenski-commerce' ) . '</p>';

		foreach ( (array) $order->get_meta( self::LEGACY_META ) as $slug => $values ) {
			echo '<h4>' . esc_html( $names[ $slug ] ?? $slug ) . '</h4>';
			echo wp_kses_post( self::table( $values ) );
		}
	}

	/**
	 * Nested key / value table; addresses become links.
	 *
	 * @param mixed $values Values.
	 */
	private static function table( $values ) {
		$rows = '';

		foreach ( (array) $values as $key => $value ) {
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}

			if ( is_array( $value ) || is_object( $value ) ) {
				$cell = self::table( (array) $value );
			} elseif ( is_string( $value ) && preg_match( '#^https?://#', $value ) ) {
				$cell = '<a href="' . esc_url( $value ) . '" target="_blank" rel="noopener">' . esc_html( $value ) . '</a>';
			} else {
				$cell = nl2br( esc_html( (string) $value ) );
			}

			$rows .= '<tr><th>' . esc_html( (string) $key ) . '</th><td>' . $cell . '</td></tr>';
		}

		return $rows ? '<table class="nashenski-legacy"><tbody>' . $rows . '</tbody></table>' : '';
	}

	/**
	 * Customer order page: the documents the N-18 plugin made for this order.
	 *
	 * @param mixed $order Order.
	 */
	public static function customer_documents( $order ) {
		$legacy = (array) $order->get_meta( self::LEGACY_META );
		$types  = array(
			'purchase_order'        => __( 'Order document', 'nashenski-commerce' ),
			'invoice'               => __( 'Invoice', 'nashenski-commerce' ),
			'credit_note'           => __( 'Credit note', 'nashenski-commerce' ),
			'purchase_order_cancel' => __( 'Cancelled order document', 'nashenski-commerce' ),
		);
		$links  = array();

		foreach ( $legacy['mreja_n18']['notasupto_documents'] ?? array() as $document ) {
			foreach ( (array) ( $document['pdf'] ?? array() ) as $url ) {
				$label   = ( $types[ $document['type'] ] ?? $document['type'] ) . ' ' . $document['num'] . ( false !== strpos( basename( $url ), '_en' ) ? ' (EN)' : '' );
				$links[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $label ) . '</a>';
			}
		}

		if ( $links ) {
			echo '<p class="nashenski-legacy-documents">' . wp_kses_post( implode( ' | ', $links ) ) . '</p>';
		}
	}

	/* ---------- helpers ---------- */

	/**
	 * The refund way (r_paym, 1 to 4) BulCommerce wrote for a payment method. Its 0 is not a store default:
	 * BulCommerce 1.6.4 then takes 1 for cash on delivery and bank transfer, 4 for cheque, else 2 for card
	 * and payment provider payments and 4 for the rest (AuditSettings::gateway()). '' when it wrote none.
	 *
	 * @param string $id      Payment method id.
	 * @param array  $gateway Its BulCommerce row.
	 * @return int|string
	 */
	private static function bulcommerce_refund_way( $id, $gateway ) {
		$way   = (int) ( $gateway['r_paym'] ?? 0 );
		$known = array(
			'cod'             => array( 3, 1 ),
			'offline_payment' => array( 3, 1 ),
			'bacs'            => array( 1, 1 ),
			'cheque'          => array( 5, 4 ),
		);
		$paym  = (int) ( $gateway['paym'] ?? 0 ) ? (int) $gateway['paym'] : ( $known[ $id ][0] ?? 0 );

		if ( $way >= 1 && $way <= 4 ) {
			return $way;
		}

		if ( $paym < 1 || $paym > 6 ) {
			return '';
		}

		return $known[ $id ][1] ?? ( 2 === $paym || 4 === $paym ? 2 : 4 );
	}

	/**
	 * Fill an empty Nashenski setting.
	 *
	 * @param string $area  Area.
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param mixed  $count Count.
	 */
	private static function fill( $area, $key, $value, &$count ) {
		$value = trim( (string) $value );

		if ( '' !== $value && '' === trim( (string) \Nashenski\Core\Settings::get( $area, $key ) ) ) {
			\Nashenski\Core\Settings::set( $area, $key, $value );
			++$count['settings'];
		} elseif ( '' !== $value ) {
			++$count['kept'];
		}
	}

	/**
	 * A courier login, taken only when Nashenski has none yet; the environment goes with it.
	 *
	 * @param string $courier Courier.
	 * @param array  $fields  Keys of its area => values.
	 * @param mixed  $count   Count.
	 */
	private static function login( $courier, $fields, &$count ) {
		$keys = array_diff( array_keys( $fields ), array( 'mode' ) );

		foreach ( $keys as $key ) {
			if ( '' !== trim( (string) \Nashenski\Core\Settings::courier( $courier, $key ) ) ) {
				++$count['kept'];
				return;
			}

			if ( '' === trim( (string) $fields[ $key ] ) ) {
				return;
			}
		}

		foreach ( $fields as $key => $value ) {
			\Nashenski\Core\Settings::set( 'courier_' . $courier, $key, $value );
			++$count['settings'];
		}
	}

	/**
	 * The econt_order.data column of the old Econt plugin, which it stored serialized: read as
	 * plain data only. A damaged row, or one with an object in it, comes back as false.
	 *
	 * @param mixed $value Column value.
	 * @return mixed
	 */
	private static function safe_unserialize( $value ) {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}

		$limits = array(
			'allowed_classes' => false,
			'max_depth'       => 64,
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- a column the old plugin stored serialized; no class is built and the nesting is capped, and plain() drops whatever is not plain data.
		return self::plain( unserialize( trim( $value ), $limits ) );
	}

	/**
	 * The value when it is plain data (null, booleans, numbers, strings and arrays of them), else
	 * false: an object, also the placeholder PHP makes for a class it may not build, is never
	 * copied to the order.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function plain( $value ) {
		$left = array( $value );

		while ( $left ) {
			$item = array_pop( $left );

			if ( is_array( $item ) ) {
				$left = array_merge( $left, array_values( $item ) );
			} elseif ( null !== $item && ! is_scalar( $item ) ) {
				return false;
			}
		}

		return $value;
	}

	/**
	 * All rows of another plugin's own table (one-time import), or array() without the table.
	 *
	 * @param mixed $table Table.
	 */
	private static function table_rows( $table ) {
		global $wpdb;

		$table = $wpdb->prefix . $table;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import from another plugin's own table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import from another plugin's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A );
	}

	/**
	 * Orders with a meta key, one at a time, so a large store does not hold them all in memory.
	 *
	 * @param mixed $meta_key Meta key.
	 * @return \Generator
	 */
	private static function orders_with( $meta_key ) {
		$page = 0;

		// 500 IDs a query, page after page, until a page comes back short: the import keeps the meta key, so the pages do not shift.
		do {
			$found = wc_get_orders(
				array(
					'limit'        => 500,
					'paged'        => ++$page,
					'orderby'      => 'ID',
					'order'        => 'ASC',
					'return'       => 'ids',
					'meta_key'     => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the one-time import finds the old plugin's orders by the meta key it left; an admin starts it by hand.
					'meta_compare' => 'EXISTS',
				)
			);

			foreach ( $found as $index => $id ) {
				$order = wc_get_order( $id );

				if ( $order ) {
					yield $order;
				}

				if ( 99 === $index % 100 ) {
					wp_cache_flush_runtime();
				}
			}
			$full = 500 === count( $found );
		} while ( $full );
	}

	/**
	 * Settings of the first zone instance of a shipping method.
	 *
	 * @param mixed $method_id Method id.
	 */
	private static function instance_settings( $method_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import; no WordPress API lists zone methods by ID.
		$instance = $wpdb->get_var( $wpdb->prepare( 'SELECT instance_id FROM %i WHERE method_id = %s ORDER BY is_enabled DESC LIMIT 1', $wpdb->prefix . 'woocommerce_shipping_zone_methods', $method_id ) );

		return $instance ? (array) get_option( "woocommerce_{$method_id}_{$instance}_settings", array() ) : array();
	}

	/**
	 * Waybill numbers of an old order, in the form Nashenski reads, and its shipping line switched
	 * to the Nashenski method. Orders that already have a Nashenski waybill are left alone.
	 *
	 * @param mixed $order Order.
	 * @param mixed $courier Courier.
	 * @param mixed $numbers Numbers.
	 * @param mixed $pdf Pdf.
	 * @param mixed $old_methods Old methods.
	 * @param mixed $count Count.
	 */
	private static function waybill( $order, $courier, $numbers, $pdf, $old_methods, &$count ) {
		$order   = is_object( $order ) ? $order : wc_get_order( $order );
		$numbers = array_values( array_filter( array_map( 'strval', (array) $numbers ), 'strlen' ) );

		if ( ! $order || ! $numbers ) {
			return;
		}

		$parcels = array_map(
			function ( $number ) {
				return array( 'id' => $number );
			},
			$numbers
		);
		$meta    = array(
			'econt'  => array(
				'_nashenski_waybill_econt'  => array( 'label' => array( 'shipmentNumber' => $numbers[0] ) ),
				'_nashenski_tracking_econt' => array(
					'label' => array(
						'shipmentNumber' => $numbers[0],
						'pdfURL'         => \Nashenski\Courier\Pdf_Proxy::url( $pdf ),
					),
				),
			),
			'speedy' => array(
				'_nashenski_waybill_speedy'  => array( 'id' => $numbers[0] ),
				'_nashenski_tracking_speedy' => array(
					'id'      => $numbers[0],
					'parcels' => $parcels,
				),
			),
			'boxnow' => array(
				'_nashenski_tracking_boxnow' => array( 'parcels' => $parcels ),
			),
			'pigeon' => array(
				'_nashenski_tracking_pigeon' => array(
					'success' => true,
					'data'    => array( 'reference_number' => $numbers[0] ),
				),
			),
		)[ $courier ];

		if ( $order->get_meta( array_key_first( $meta ) ) ) {
			return;
		}

		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( in_array( $item->get_method_id(), $old_methods, true ) ) {
				$item->set_method_id( 'nashenski_' . $courier );
				$item->save();
			}
		}

		$order->save();
		++$count['waybills'];
	}

	/**
	 * The price rows of an old plugin that apply to every order in Bulgaria: no country other than
	 * Bulgaria, no shipping class, no weight limits, no top total, and shipping not added to the COD.
	 *
	 * @param mixed $rows Rows.
	 * @return array
	 */
	private static function free_rows( $rows ) {
		return array_filter(
			is_array( $rows ) ? $rows : array(),
			function ( $row ) {
				return is_array( $row )
					&& in_array( strtoupper( (string) ( $row['country_id'] ?? '' ) ), array( '', 'BG', 'BGR' ), true )
					&& in_array( (string) ( $row['type'] ?? '' ), array( '', 'shared' ), true )
					&& '' === (string) ( $row['class'] ?? '' )
					&& ! (float) ( $row['order_min_weight'] ?? 0 )
					&& ! (float) ( $row['order_max_weight'] ?? 0 )
					&& ! (float) ( $row['order_max_price'] ?? 0 );
			}
		);
	}

	/**
	 * Free shipping totals of a mreja.net courier as settings of the new methods, per delivery type.
	 * Its sum per type wins; with none, its one old sum counts for every type (not addresses when it
	 * was "to office only"). A price row where the customer pays nothing lowers the total of its type.
	 *
	 * @param array $sums Nashenski delivery type => the old plugin's sum for it.
	 * @param mixed $legacy The old single sum.
	 * @param mixed $office_only The old "to office only" flag.
	 * @param mixed $rows The old price rows: order_amount and the customer's price per type.
	 * @param array $row_keys Nashenski delivery type => the row key of the customer's price.
	 * @return array Type => array( 'free_over' => total ), or array() for no free shipping.
	 */
	private static function free_over( $sums, $legacy, $office_only, $rows, $row_keys ) {
		$positive = function ( $value ) {
			return max( 0.0, (float) $value );
		};
		$over     = array_map( $positive, $sums );

		if ( ! array_filter( $over ) && $positive( $legacy ) ) {
			$over = array_fill_keys( array_keys( $sums ), $positive( $legacy ) );

			if ( ! empty( $office_only ) ) {
				$over['address'] = 0.0;
			}
		}

		foreach ( self::free_rows( $rows ) as $row ) {
			// A free row from 0 is free for every order: 0.01 keeps that, as 0 means no free shipping.
			$amount = max( 0.01, $positive( $row['order_amount'] ?? 0 ) );

			foreach ( $row_keys as $type => $key ) {
				// A missing locker price is the office price, as in the old plugins.
				$price = $row[ $key ] ?? ( 'receiver_amount' === $key ? null : $row['receiver_amount_office'] ?? null );

				if ( null !== $price && '' !== $price && ! (float) $price && ( ! $over[ $type ] || $amount < $over[ $type ] ) ) {
					$over[ $type ] = $amount;
				}
			}
		}

		return array_map(
			function ( $total ) {
				return $total ? array( 'free_over' => (string) $total ) : array();
			},
			$over
		);
	}

	/**
	 * Add the Nashenski methods (one per delivery type) to every zone that has the old method,
	 * and turn the old one off. $old_method null: a method for all zones; the zone of Bulgaria gets them.
	 *
	 * @param mixed $old_method Old method.
	 * @param mixed $courier Courier.
	 * @param mixed $types Types.
	 * @param mixed $count Count.
	 * @param array $settings Type => more settings for its new method (free_over()).
	 */
	private static function zones( $old_method, $courier, $types, &$count, $settings = array() ) {
		global $wpdb;

		$table = $wpdb->prefix . 'woocommerce_shipping_zone_methods';

		if ( null === $old_method ) {
			$rows = array(
				array(
					'zone_id'     => self::bulgaria_zone()->get_id(),
					'instance_id' => 0,
				),
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time import; no WordPress API lists zone methods by ID.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT zone_id, instance_id FROM %i WHERE method_id = %s AND is_enabled = 1', $table, $old_method ), ARRAY_A );
		}

		foreach ( $rows as $row ) {
			$count['zones'] += count( self::add_methods( new \WC_Shipping_Zone( (int) $row['zone_id'] ), $courier, $types, $settings ) );

			if ( $row['instance_id'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the old method is turned off, not deleted.
				$wpdb->update( $table, array( 'is_enabled' => 0 ), array( 'instance_id' => (int) $row['instance_id'] ) );
			}
		}

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	/**
	 * The shipping zone a customer in Bulgaria falls in (id 0 is "rest of the world").
	 *
	 * @return \WC_Shipping_Zone
	 */
	public static function bulgaria_zone() {
		return \WC_Shipping_Zones::get_zone_matching_package(
			array(
				'destination' => array(
					'country'  => 'BG',
					'state'    => '',
					'postcode' => '',
					'city'     => '',
					'address'  => '',
				),
			)
		);
	}

	/**
	 * Add one Nashenski method per delivery type the zone does not have yet. Returns the types added.
	 *
	 * @param \WC_Shipping_Zone $zone     Zone.
	 * @param string            $courier  Courier slug.
	 * @param array             $types    Delivery types ('' for BOX NOW).
	 * @param array             $settings Type => more settings for its new method; a title here replaces the default one.
	 * @return array
	 */
	public static function add_methods( $zone, $courier, $types, $settings = array() ) {
		$titles = array(
			'office'  => __( 'To an office', 'nashenski-commerce' ),
			'automat' => __( 'To a parcel locker', 'nashenski-commerce' ),
			'locker'  => __( 'To a parcel locker', 'nashenski-commerce' ),
			'address' => __( 'To an address', 'nashenski-commerce' ),
			''        => 'BOX NOW',
		);
		$have   = array();
		$added  = array();
		$class  = 'Nashenski\\Courier\\' . \Nashenski\Courier\Method_Loader::COURIERS[ $courier ][0] . '\\Rates';

		// WooCommerce adds only registered methods, and a courier turned on just now is registered from the next request.
		\Nashenski\Core\Settings::set( 'modules', $courier, 'yes' );
		add_filter(
			'woocommerce_shipping_methods',
			function ( $methods ) use ( $courier, $class ) {
				return $methods + array( 'nashenski_' . $courier => $class );
			}
		);

		foreach ( $zone->get_shipping_methods() as $method ) {
			if ( 'nashenski_' . $courier === $method->id ) {
				$have[] = (string) $method->get_option( 'delivery' );
			}
		}

		foreach ( array_diff( $types, $have ) as $type ) {
			$instance = $zone->add_shipping_method( 'nashenski_' . $courier );

			if ( ! $instance ) {
				continue;
			}

			$more   = $settings[ $type ] ?? array();
			$values = array_filter(
				array_merge(
					array(
						'title'    => $titles[ $type ],
						'delivery' => $type,
					),
					array_diff_key( $more, array( \Nashenski\Courier\Fee::FIELD => true ) )
				),
				'strlen'
			);

			// Cash on delivery customers pay the courier, as on any new method, unless the import says who pays (BOX NOW cannot charge them).
			if ( 'boxnow' !== $courier ) {
				$values[ \Nashenski\Courier\Fee::FIELD ] = $more[ \Nashenski\Courier\Fee::FIELD ] ?? array( 'cod' );
			}

			update_option( "woocommerce_nashenski_{$courier}_{$instance}_settings", $values );
			$added[] = $type;
		}

		return $added;
	}
}
