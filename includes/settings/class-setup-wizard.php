<?php
/**
 * Setup wizard.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * First-run setup on one screen: company details, VAT, shipping methods, a check of the couriers'
 * public prices, the checkout look and, if wanted, the recommended settings. It can be run again; it never adds a rate or method twice.
 */
class Setup_Wizard {
	const SLUG           = 'nashenski-setup';
	const ACTION         = 'nashenski_setup';
	const NONCE          = 'nashenski_setup_nonce';
	const DISMISS        = 'nashenski_setup_dismiss';
	const DONE_OPTION    = 'nashenski_setup_done';
	const DISMISS_OPTION = 'nashenski_setup_dismissed';
	const REDUCED        = 'reduced-rate';

	/** Courier => its first login field: empty means no login yet. */
	const LOGIN = array(
		'econt'  => 'account_user',
		'speedy' => 'account_user',
		'boxnow' => 'account_id',
		'pigeon' => 'account_key',
	);

	/** Courier => wizard delivery type => the courier method's delivery_type. BOX NOW has one type. */
	const TYPES = array(
		'econt'  => array(
			'office'  => 'office',
			'locker'  => 'automat',
			'address' => 'address',
		),
		'speedy' => array(
			'office'  => 'office',
			'locker'  => 'automat',
			'address' => 'address',
		),
		'boxnow' => array( 'locker' => '' ),
		'pigeon' => array(
			'office'  => 'office',
			'locker'  => 'locker',
			'address' => 'address',
		),
	);

	/** Company keys of the store area the wizard asks for, in form order. */
	const STORE_KEYS = array( 'company_name', 'manager', 'company_id', 'vat_number', 'phone', 'town', 'address', 'email', 'domain' );

	/**
	 * Construct.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_head', array( __CLASS__, 'hide_menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * The wizard screen.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Set up Nashenski Commerce', 'nashenski-commerce' ), __( 'Set up Nashenski Commerce', 'nashenski-commerce' ), 'manage_woocommerce', self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * The page is reached from links only, so it stays out of the menu (removed after the access check).
	 */
	public static function hide_menu() {
		remove_submenu_page( 'woocommerce', self::SLUG );
	}

	/**
	 * Courier names.
	 *
	 * @return array
	 */
	private static function couriers() {
		return array(
			'econt'  => __( 'Econt', 'nashenski-commerce' ),
			'speedy' => __( 'Speedy', 'nashenski-commerce' ),
			'boxnow' => __( 'BOX NOW', 'nashenski-commerce' ),
			'pigeon' => __( 'Pigeon Express', 'nashenski-commerce' ),
		);
	}

	/**
	 * Labels of the company fields.
	 *
	 * @return array
	 */
	private static function store_labels() {
		return array(
			'company_name' => __( 'Company Name', 'nashenski-commerce' ),
			'manager'      => __( 'MOL', 'nashenski-commerce' ),
			'company_id'   => __( 'EIK', 'nashenski-commerce' ),
			'vat_number'   => __( 'VAT Number', 'nashenski-commerce' ),
			'phone'        => __( 'Company phone Number', 'nashenski-commerce' ),
			'town'         => __( 'Town or village', 'nashenski-commerce' ),
			'address'      => __( 'Registered address', 'nashenski-commerce' ),
			'email'        => __( 'Shop contact email', 'nashenski-commerce' ),
			'domain'       => __( 'Shop website', 'nashenski-commerce' ),
		);
	}

	/**
	 * Method title that names the courier and the delivery type.
	 *
	 * @param string $courier Courier slug.
	 * @param string $type    Courier delivery type.
	 * @return string
	 */
	private static function title( $courier, $type ) {
		if ( 'office' === $type ) {
			/* translators: %s: courier name */
			$format = __( '%s to an office', 'nashenski-commerce' );
		} elseif ( 'address' === $type ) {
			/* translators: %s: courier name */
			$format = __( '%s to an address', 'nashenski-commerce' );
		} else {
			/* translators: %s: courier name */
			$format = __( '%s to a parcel locker', 'nashenski-commerce' );
		}

		return sprintf( $format, self::couriers()[ $courier ] );
	}

	/* ---------- notice ---------- */

	/**
	 * Notice until the setup is done or dismissed, only on the Nashenski settings, Plugins and Dashboard screens.
	 */
	public static function notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || get_option( self::DONE_OPTION ) || get_option( self::DISMISS_OPTION ) ) {
			return;
		}

		$screen = get_current_screen();

		if ( ! Page_Links::is_current() && ! ( $screen && in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) ) {
			return;
		}
		?>
		<div class="notice notice-info">
			<p>
				<?php esc_html_e( 'Set up Nashenski Commerce in a few steps.', 'nashenski-commerce' ); ?>
				<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Start the setup', 'nashenski-commerce' ); ?></a>
				|
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ); ?>"><?php esc_html_e( 'Dismiss', 'nashenski-commerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Dismiss.
	 */
	public static function dismiss() {
		check_admin_referer( self::DISMISS );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		update_option( self::DISMISS_OPTION, 1, false );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/* ---------- saving ---------- */

	/**
	 * Handle the form.
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION, self::NONCE );

		// Every value is plain text; save() also checks each field.
		$input = isset( $_POST['nashenski_setup'] ) && is_array( $_POST['nashenski_setup'] ) ? map_deep( wp_unslash( $_POST['nashenski_setup'] ), 'sanitize_text_field' ) : array();

		update_option( self::DONE_OPTION, self::save( $input ), false );

		wp_safe_redirect( \Nashenski\Core\Request::notice_url( add_query_arg( 'nashenski_setup_saved', 1, self::url() ) ) );
		exit;
	}

	/**
	 * Apply the choices. Returns what the result screen shows.
	 *
	 * @param array $in Unslashed form values.
	 * @return array time, report (lines), errors (lines), couriers (slugs), reduced (bool).
	 */
	public static function save( $in ) {
		$in      = is_array( $in ) ? $in : array();
		$report  = array();
		$errors  = array();
		$changed = 0;
		$invalid = function ( $label ) {
			/* translators: %s: field name */
			return sprintf( __( 'Not saved, please check it: %s', 'nashenski-commerce' ), $label );
		};
		$set     = function ( $option, $value ) use ( &$changed ) {
			if ( (string) get_option( $option ) !== (string) $value ) {
				update_option( $option, $value );
				++$changed;
			}
		};
		$put     = function ( $area, $key, $value ) use ( &$changed ) {
			if ( (string) \Nashenski\Core\Settings::get( $area, $key ) !== (string) $value ) {
				\Nashenski\Core\Settings::set( $area, $key, $value );
				++$changed;
			}
		};
		$text    = function ( $key, $from = null ) use ( $in ) {
			$from = null === $from ? $in : $from;
			return isset( $from[ $key ] ) && is_string( $from[ $key ] ) ? sanitize_text_field( $from[ $key ] ) : '';
		};
		$list    = function ( $key ) use ( $in ) {
			return isset( $in[ $key ] ) && is_array( $in[ $key ] ) ? array_map( 'sanitize_key', array_filter( $in[ $key ], 'is_string' ) ) : array();
		};

		// First, so the VAT choice below decides whether prices are entered with VAT.
		if ( '' !== $text( 'recommended' ) ) {
			// Not the currency: switching it does not convert the prices.
			$applied = Recommended::apply( array_diff( array_keys( Recommended::items() ), array( 'currency' ) ) );
			/* translators: %d: number of settings */
			$report[] = sprintf( _n( '%d recommended setting applied', '%d recommended settings applied', $applied, 'nashenski-commerce' ), $applied );
		}

		// Company.
		$vat    = in_array( $text( 'vat' ), array( 'vat20', 'vat9', 'none' ), true ) ? $text( 'vat' ) : '';
		$store  = isset( $in['store'] ) && is_array( $in['store'] ) ? $in['store'] : array();
		$labels = self::store_labels();

		foreach ( self::STORE_KEYS as $key ) {
			// No VAT number without a VAT registration; an old one is left as it is.
			if ( ! isset( $store[ $key ] ) || ! is_string( $store[ $key ] ) || ( 'vat_number' === $key && ! in_array( $vat, array( 'vat20', 'vat9' ), true ) ) ) {
				continue;
			}

			$value = $text( $key, $store );

			if ( 'email' === $key ) {
				$valid = '' === $value || is_email( $value );
				$value = sanitize_email( $value );
			} elseif ( 'company_id' === $key ) {
				$value = preg_replace( '/\s+/', '', $value );
				$valid = '' === $value || \Nashenski\Checkout\Company_Fields::is_eik( $value );
			} elseif ( 'vat_number' === $key ) {
				$value = strtoupper( preg_replace( '/\s+/', '', $value ) );
				$valid = '' === $value || preg_match( '/^BG\d{9,10}$/', $value );
			} else {
				$valid = true;
			}

			if ( $valid ) {
				$put( 'store', $key, $value );
			} else {
				$errors[] = $invalid( $labels[ $key ] );
			}
		}

		// VAT.
		$taxes_on = 'yes' === get_option( 'woocommerce_calc_taxes' );

		if ( 'none' === $vat ) {
			$set( 'woocommerce_calc_taxes', 'no' );
		} elseif ( $vat ) {
			$set( 'woocommerce_calc_taxes', 'yes' );
			$set( 'woocommerce_prices_include_tax', '' !== $text( 'prices_include_tax' ) ? 'yes' : 'no' );

			// Only when taxes were off: a store that shows prices without VAT keeps its choice.
			if ( ! $taxes_on ) {
				$set( 'woocommerce_tax_display_shop', 'incl' );
				$set( 'woocommerce_tax_display_cart', 'incl' );
			}
			$report[] = self::add_rate( '', '20' );

			if ( 'vat9' === $vat ) {
				$slug = self::reduced_class();

				if ( '' === $slug ) {
					$class = \WC_Tax::create_tax_class( __( 'Reduced rate', 'nashenski-commerce' ), self::REDUCED );

					// Without the class a 9% rate would belong to nothing.
					if ( is_wp_error( $class ) ) {
						$errors[] = $class->get_error_message();
					} else {
						$slug = $class['slug'];
						/* translators: %s: tax class name */
						$report[] = sprintf( __( 'Tax class added: %s', 'nashenski-commerce' ), $class['name'] );
					}
				}

				if ( '' !== $slug ) {
					$report[] = self::add_rate( $slug, '9' );
					$reduced  = self::has_bg_rate( $slug );
				}
			}
		}

		// Documents.
		$invoices = $text( 'invoices' );

		if ( in_array( $invoices, array( 'yes', 'no' ), true ) ) {
			$was = (string) \Nashenski\Core\Settings::get( 'documents', 'invoices' );
			$put( 'documents', 'invoices', $invoices );

			// Invoices are made only while documents are on.
			if ( 'yes' === $invoices && $invoices !== $was && 'yes' !== \Nashenski\Core\Settings::get( 'modules', 'documents' ) ) {
				\Nashenski\Core\Settings::set( 'modules', 'documents', 'yes' );
				$report[] = __( 'Invoices and N-18 documents turned on.', 'nashenski-commerce' );
			}
		}

		// Shipping.
		$couriers = array_values( array_intersect( array_keys( self::TYPES ), $list( 'couriers' ) ) );
		$types    = array_intersect( array( 'office', 'locker', 'address' ), $list( 'types' ) );
		$free     = str_replace( ',', '.', $text( 'free_over' ) );

		if ( '' !== $free && ( ! is_numeric( $free ) || (float) $free < 0 ) ) {
			$errors[] = $invalid( __( 'Free delivery for orders over', 'nashenski-commerce' ) );
			$free     = '';
		} elseif ( '' !== $free ) {
			$free = wc_format_decimal( $free );
		}

		if ( array_diff( $couriers, array( 'boxnow' ) ) && ! $types ) {
			$errors[] = __( 'Choose at least one delivery type to add shipping methods.', 'nashenski-commerce' );
		} elseif ( $couriers ) {
			$report = array_merge( $report, self::shipping( $couriers, $types, $free ) );
		}

		// Public prices the owner took after checking the courier website. The form only names the
		// courier; the prices are read from the website again, never taken from the form.
		$prices = isset( $in['prices'] ) && is_array( $in['prices'] ) ? $in['prices'] : array();
		$names  = self::couriers();

		foreach ( \Nashenski\Pricing\Price_Lists::COURIERS as $courier ) {
			if ( 'website' !== $text( $courier, $prices ) ) {
				continue;
			}

			$new = \Nashenski\Pricing\Updater::fetch( $courier );

			if ( is_wp_error( $new ) ) {
				/* translators: 1: courier name, 2: reason */
				$errors[] = sprintf( __( '%1$s prices not saved: %2$s', 'nashenski-commerce' ), $names[ $courier ], $new->get_error_message() );
				continue;
			}

			\Nashenski\Pricing\Price_Lists::save( $courier, $new );
			\Nashenski\Pricing\Updater::forget( $courier );
			/* translators: 1: courier name, 2: date */
			$report[] = sprintf( __( '%1$s: published prices from %2$s saved', 'nashenski-commerce' ), $names[ $courier ], \Nashenski\Pricing\Price_Lists::date_text( $new ) );
		}

		// Checkout look.
		if ( in_array( $text( 'layout' ), array( 'plain', 'cards', 'buttons' ), true ) ) {
			$put( 'checkout', 'look_layout', $text( 'layout' ) );
		}

		$put( 'checkout', 'look_free_label', '' !== $text( 'free_over_label' ) ? 'yes' : 'no' );
		$put( 'checkout', 'look_free_bar', '' !== $text( 'free_progress' ) ? 'yes' : 'no' );

		if ( $changed ) {
			/* translators: %d: number of settings */
			$report[] = sprintf( _n( '%d setting saved', '%d settings saved', $changed, 'nashenski-commerce' ), $changed );
		}

		return array(
			'time'     => time(),
			'report'   => array_values( array_filter( $report ) ),
			'errors'   => $errors,
			'couriers' => $couriers,
			'reduced'  => ! empty( $reduced ),
		);
	}

	/**
	 * A Bulgarian rate in a tax class, unless the class has one. Returns the report line.
	 *
	 * @param string $tax_class Tax class slug, '' for the standard class.
	 * @param string $rate      Percent.
	 * @return string
	 */
	private static function add_rate( $tax_class, $rate ) {
		if ( self::has_bg_rate( $tax_class ) ) {
			/* translators: %s: VAT percent */
			return sprintf( __( 'A tax rate for Bulgaria was there already, so no %s%% rate was added.', 'nashenski-commerce' ), $rate );
		}

		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'BG',
				'tax_rate_state'    => '',
				'tax_rate'          => $rate,
				'tax_rate_name'     => __( 'VAT', 'nashenski-commerce' ),
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => $tax_class,
			)
		);

		/* translators: %s: VAT percent */
		return sprintf( __( 'Tax rate added: %s%% VAT for Bulgaria', 'nashenski-commerce' ), $rate );
	}

	/**
	 * Turn the couriers on and add their methods to the zone of Bulgaria. Returns the report lines.
	 *
	 * @param string[] $couriers Courier slugs.
	 * @param string[] $types    Wizard delivery types.
	 * @param string   $free     Free shipping total, '' for none.
	 * @return array
	 */
	private static function shipping( $couriers, $types, $free ) {
		$report = array();
		$names  = self::couriers();

		foreach ( $couriers as $courier ) {
			if ( 'yes' !== \Nashenski\Core\Settings::get( 'modules', $courier ) ) {
				\Nashenski\Core\Settings::set( 'modules', $courier, 'yes' );
				/* translators: %s: courier name */
				$report[] = sprintf( __( '%s turned on.', 'nashenski-commerce' ), $names[ $courier ] );
			}
		}

		$zone = Import_Sources::bulgaria_zone();

		if ( ! $zone->get_id() ) {
			$zone = new \WC_Shipping_Zone();
			$zone->set_zone_name( __( 'Bulgaria', 'nashenski-commerce' ) );
			$zone->save();
			$zone->add_location( 'BG', 'country' );
			$zone->save();
			/* translators: %s: zone name */
			$report[] = sprintf( __( 'Shipping zone added: %s', 'nashenski-commerce' ), $zone->get_zone_name() );
		}

		foreach ( $couriers as $courier ) {
			$wanted   = array_values( 'boxnow' === $courier ? self::TYPES['boxnow'] : array_intersect_key( self::TYPES[ $courier ], array_flip( $types ) ) );
			$settings = array();

			foreach ( $wanted as $type ) {
				// BOX NOW's free shipping total is one setting for all its methods.
				$settings[ $type ] = array(
					'title'     => self::title( $courier, $type ),
					'free_over' => 'boxnow' === $courier ? '' : $free,
				);
			}

			foreach ( Import_Sources::add_methods( $zone, $courier, $wanted, $settings ) as $type ) {
				/* translators: %s: shipping method title */
				$report[] = sprintf( __( 'Shipping method added: %s', 'nashenski-commerce' ), self::title( $courier, $type ) );
			}
		}

		if ( '' !== $free && in_array( 'boxnow', $couriers, true ) && '' === trim( (string) \Nashenski\Core\Settings::get( 'courier_boxnow', 'free_over' ) ) ) {
			\Nashenski\Core\Settings::set( 'courier_boxnow', 'free_over', $free );
			/* translators: %s: order total */
			$report[] = sprintf( __( 'BOX NOW free shipping over %s', 'nashenski-commerce' ), html_entity_decode( wp_strip_all_tags( wc_price( (float) $free ) ) ) );
		}

		\WC_Cache_Helper::get_transient_version( 'shipping', true );

		return $report;
	}

	/* ---------- screen ---------- */

	/**
	 * The wizard, or the result after saving.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$done = get_option( self::DONE_OPTION );

		echo '<div class="wrap nashenski-setup"><h1>' . esc_html__( 'Set up Nashenski Commerce', 'nashenski-commerce' ) . '</h1>';

		if ( \Nashenski\Core\Request::notice_arg( 'nashenski_setup_saved' ) && is_array( $done ) ) {
			self::render_result( $done );
		} else {
			self::render_form();
		}

		echo '</div>';
	}

	/**
	 * What changed and what is left to do.
	 *
	 * @param array $done Result of save().
	 */
	private static function render_result( $done ) {
		$names = self::couriers();

		if ( ! empty( $done['errors'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . wp_kses_post( implode( '<br>', array_map( 'esc_html', (array) $done['errors'] ) ) ) . '</p></div>';
		}
		?>
		<div class="nashenski-card">
			<h2 class="nashenski-card__head"><?php esc_html_e( 'What changed', 'nashenski-commerce' ); ?></h2>
			<div class="nashenski-card__body">
				<?php if ( ! empty( $done['report'] ) ) : ?>
					<ul class="ul-disc">
						<?php foreach ( (array) $done['report'] as $line ) : ?>
							<li><?php echo esc_html( $line ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p><?php esc_html_e( 'Nothing needed to change.', 'nashenski-commerce' ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<div class="nashenski-card">
			<h2 class="nashenski-card__head"><?php esc_html_e( 'Next steps', 'nashenski-commerce' ); ?></h2>
			<div class="nashenski-card__body">
				<ol>
					<?php foreach ( (array) ( $done['couriers'] ?? array() ) as $courier ) : ?>
						<?php if ( isset( $names[ $courier ], self::LOGIN[ $courier ] ) && '' === trim( (string) \Nashenski\Core\Settings::courier( $courier, self::LOGIN[ $courier ] ) ) ) : ?>
							<li>
								<a href="<?php echo esc_url( Page_Links::courier_url( $courier ) ); ?>">
									<?php
									/* translators: %s: courier name */
									echo esc_html( sprintf( __( 'Enter your %s login.', 'nashenski-commerce' ), $names[ $courier ] ) );
									?>
								</a>
								<?php esc_html_e( 'The shipping methods cannot calculate prices without it.', 'nashenski-commerce' ); ?>
							</li>
						<?php endif; ?>
					<?php endforeach; ?>
					<?php if ( ! empty( $done['reduced'] ) ) : ?>
						<li>
							<?php esc_html_e( 'Set the tax class "Reduced rate" on the products you sell at 9% VAT.', 'nashenski-commerce' ); ?>
							<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>"><?php esc_html_e( 'Product list', 'nashenski-commerce' ); ?></a>
						</li>
					<?php endif; ?>
					<li>
						<?php esc_html_e( 'Check the other settings and the Help page.', 'nashenski-commerce' ); ?>
						<a href="<?php echo esc_url( Page_Links::url( 'help' ) ); ?>"><?php esc_html_e( 'Help and tips', 'nashenski-commerce' ); ?></a>
					</li>
				</ol>
				<p><a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Run the setup again', 'nashenski-commerce' ); ?></a></p>
			</div>
		</div>
		<?php
	}

	/**
	 * The form.
	 */
	private static function render_form() {
		$store  = array();
		$labels = self::store_labels();
		$host   = wp_parse_url( home_url(), PHP_URL_HOST );
		$taxes  = 'yes' === get_option( 'woocommerce_calc_taxes' );
		$slug   = self::reduced_class();
		$vat    = $taxes ? ( '' !== $slug && self::has_bg_rate( $slug ) ? 'vat9' : 'vat20' ) : 'none';
		$open   = Import_Sources::open_names();
		$zone   = Import_Sources::bulgaria_zone();
		$have   = array();

		// Empty fields start from the WooCommerce store address and the site.
		$fallback = array(
			'address' => trim( get_option( 'woocommerce_store_address' ) . ' ' . get_option( 'woocommerce_store_address_2' ) ),
			'town'    => (string) get_option( 'woocommerce_store_city' ),
			'email'   => (string) get_option( 'admin_email' ),
			'domain'  => is_string( $host ) ? $host : '',
		);

		foreach ( self::STORE_KEYS as $key ) {
			$value         = trim( (string) \Nashenski\Core\Settings::get( 'store', $key ) );
			$store[ $key ] = '' !== $value ? $value : ( $fallback[ $key ] ?? '' );
		}

		foreach ( $zone->get_id() ? $zone->get_shipping_methods() : array() as $method ) {
			if ( 0 === strpos( (string) $method->id, 'nashenski_' ) ) {
				$have[] = $method->get_title();
			}
		}

		$invoices = (string) \Nashenski\Core\Settings::get( 'documents', 'invoices' );
		$invoices = in_array( $invoices, array( 'yes', 'no' ), true ) ? $invoices : (string) \Nashenski\Core\Settings::get( 'modules', 'documents' );
		$layout   = (string) \Nashenski\Core\Settings::get( 'checkout', 'look_layout' );
		$layout   = in_array( $layout, array( 'plain', 'cards', 'buttons' ), true ) ? $layout : \Nashenski\Checkout\Appearance::layout();
		// The numbered cards of the form, and the step list that links to them.
		$steps = array(
			'company'   => __( 'Company', 'nashenski-commerce' ),
			'vat'       => __( 'VAT', 'nashenski-commerce' ),
			'shipping'  => __( 'Shipping', 'nashenski-commerce' ),
			'prices'    => __( 'Public prices', 'nashenski-commerce' ),
			'look'      => __( 'Checkout look', 'nashenski-commerce' ),
			'suggested' => __( 'Suggested settings', 'nashenski-commerce' ),
		);
		?>
		<p><?php esc_html_e( 'Fill in what you know; you can change everything later in the settings. Running the setup again never adds a tax rate or shipping method twice.', 'nashenski-commerce' ); ?></p>

		<?php if ( $open ) : ?>
			<div class="notice notice-info inline">
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: plugin names */
							__( 'Moving from another plugin (%s)? Import first. It brings your courier logins, shipping methods and company details.', 'nashenski-commerce' ),
							implode( ', ', $open )
						)
					);
					?>
					<a href="<?php echo esc_url( Page_Links::url( 'help' ) . '#import' ); ?>"><?php esc_html_e( 'Review and import', 'nashenski-commerce' ); ?></a>
				</p>
			</div>
		<?php endif; ?>

		<?php Import_Sources::n18_refresh(); ?>
		<?php if ( Import_Sources::n18_paused() ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( Import_Sources::paused_reason() ); ?></p></div>
		<?php endif; ?>

		<nav class="nashenski-setup__steps" aria-label="<?php esc_attr_e( 'Setup steps', 'nashenski-commerce' ); ?>">
			<ol>
				<?php foreach ( $steps as $step => $label ) : ?>
					<li><a href="#nashenski-setup-<?php echo esc_attr( $step ); ?>"><?php echo esc_html( $label ); ?></a></li>
				<?php endforeach; ?>
			</ol>
		</nav>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, self::NONCE ); ?>

			<div class="nashenski-card nashenski-setup__card" id="nashenski-setup-company">
				<h2 class="nashenski-card__head"><?php echo esc_html( $steps['company'] ); ?></h2>
				<div class="nashenski-card__body">
					<p><?php esc_html_e( 'Printed on invoices and used in the NRA audit file.', 'nashenski-commerce' ); ?></p>
					<table class="form-table" role="presentation">
						<?php foreach ( self::STORE_KEYS as $name ) : ?>
							<?php
							if ( 'vat_number' === $name ) {
								continue; // Asked in the VAT part.
							}
							?>
							<tr>
								<th scope="row"><label for="nashenski-setup-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $labels[ $name ] ); ?></label></th>
								<td><input type="<?php echo 'email' === $name ? 'email' : 'text'; ?>" class="regular-text" id="nashenski-setup-<?php echo esc_attr( $name ); ?>" name="nashenski_setup[store][<?php echo esc_attr( $name ); ?>]" value="<?php echo esc_attr( $store[ $name ] ); ?>"></td>
							</tr>
						<?php endforeach; ?>
					</table>
				</div>
			</div>

			<div class="nashenski-card nashenski-setup__card" id="nashenski-setup-vat">
				<h2 class="nashenski-card__head"><?php echo esc_html( $steps['vat'] ); ?></h2>
				<div class="nashenski-card__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'VAT registration', 'nashenski-commerce' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'VAT registration', 'nashenski-commerce' ); ?></legend>
									<label><input type="radio" name="nashenski_setup[vat]" value="vat20"<?php checked( 'vat20' === $vat ); ?>> <?php esc_html_e( 'Registered for VAT, 20%', 'nashenski-commerce' ); ?></label><br>
									<label><input type="radio" name="nashenski_setup[vat]" value="vat9"<?php checked( 'vat9' === $vat ); ?>> <?php esc_html_e( 'Registered for VAT, some goods at 9%', 'nashenski-commerce' ); ?></label><br>
									<label><input type="radio" name="nashenski_setup[vat]" value="none"<?php checked( 'none' === $vat ); ?>> <?php esc_html_e( 'Not registered for VAT', 'nashenski-commerce' ); ?></label>
									<p class="description"><?php esc_html_e( 'Registered: WooCommerce taxes are turned on, prices are shown with VAT and a 20% rate for Bulgaria is added. With 9%, the tax class "Reduced rate" also gets a 9% rate. Not registered: taxes are turned off and your tax rates are kept.', 'nashenski-commerce' ); ?></p>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Prices', 'nashenski-commerce' ); ?></th>
							<td><label><input type="checkbox" name="nashenski_setup[prices_include_tax]" value="yes"<?php checked( ! $taxes || 'yes' === get_option( 'woocommerce_prices_include_tax' ) ); ?>> <?php esc_html_e( 'Prices are entered with VAT', 'nashenski-commerce' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="nashenski-setup-dds_number"><?php echo esc_html( $labels['vat_number'] ); ?></label></th>
							<td>
								<input type="text" class="regular-text" id="nashenski-setup-dds_number" name="nashenski_setup[store][vat_number]" value="<?php echo esc_attr( $store['vat_number'] ); ?>" aria-describedby="nashenski-setup-dds_number-description">
								<p class="description" id="nashenski-setup-dds_number-description"><?php esc_html_e( 'Only when registered for VAT, for example BG123456789.', 'nashenski-commerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Issue invoices', 'nashenski-commerce' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Issue invoices', 'nashenski-commerce' ); ?></legend>
									<label><input type="radio" name="nashenski_setup[invoices]" value="yes"<?php checked( 'yes' === $invoices ); ?>> <?php esc_html_e( 'Only when the buyer is a company', 'nashenski-commerce' ); ?></label><br>
									<label><input type="radio" name="nashenski_setup[invoices]" value="no"<?php checked( 'yes' !== $invoices ); ?>> <?php esc_html_e( 'No invoices', 'nashenski-commerce' ); ?></label>
								</fieldset>
							</td>
						</tr>
					</table>
				</div>
			</div>

			<div class="nashenski-card nashenski-setup__card" id="nashenski-setup-shipping">
				<h2 class="nashenski-card__head"><?php echo esc_html( $steps['shipping'] ); ?></h2>
				<div class="nashenski-card__body">
					<p>
						<?php
						if ( ! $zone->get_id() ) {
							esc_html_e( 'No shipping zone covers Bulgaria yet. A zone "Bulgaria" will be added.', 'nashenski-commerce' );
						} elseif ( $have ) {
							/* translators: 1: zone name, 2: shipping method titles */
							echo esc_html( sprintf( __( 'Already in the zone %1$s: %2$s. These are not added again.', 'nashenski-commerce' ), $zone->get_zone_name(), implode( ', ', $have ) ) );
						} else {
							/* translators: %s: zone name */
							echo esc_html( sprintf( __( 'The methods are added to the zone %s.', 'nashenski-commerce' ), $zone->get_zone_name() ) );
						}
						?>
					</p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Couriers', 'nashenski-commerce' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Couriers', 'nashenski-commerce' ); ?></legend>
									<?php foreach ( self::couriers() as $courier => $name ) : ?>
										<label><input type="checkbox" name="nashenski_setup[couriers][]" value="<?php echo esc_attr( $courier ); ?>"<?php checked( ! $have && 'yes' === \Nashenski\Core\Settings::get( 'modules', $courier ) ); ?>> <?php echo esc_html( $name ); ?></label><br>
									<?php endforeach; ?>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Delivery options', 'nashenski-commerce' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Delivery options', 'nashenski-commerce' ); ?></legend>
									<label><input type="checkbox" name="nashenski_setup[types][]" value="office"<?php checked( ! $have ); ?>> <?php esc_html_e( 'To an office', 'nashenski-commerce' ); ?></label><br>
									<label><input type="checkbox" name="nashenski_setup[types][]" value="locker"<?php checked( ! $have ); ?>> <?php esc_html_e( 'To a parcel locker', 'nashenski-commerce' ); ?></label><br>
									<label><input type="checkbox" name="nashenski_setup[types][]" value="address"<?php checked( ! $have ); ?>> <?php esc_html_e( 'To an address', 'nashenski-commerce' ); ?></label>
									<p class="description"><?php esc_html_e( 'One shipping method per courier and type. BOX NOW delivers to parcel lockers only.', 'nashenski-commerce' ); ?></p>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="nashenski-setup-free_over"><?php esc_html_e( 'Free delivery for orders over', 'nashenski-commerce' ); ?></label></th>
							<td>
								<input type="number" min="0" step="0.01" class="small-text" id="nashenski-setup-free_over" name="nashenski_setup[free_over]" value="" aria-describedby="nashenski-setup-free_over-description">
								<p class="description" id="nashenski-setup-free_over-description"><?php esc_html_e( 'Optional. Orders at or above this total ship for free with the new methods. Leave empty for no free shipping.', 'nashenski-commerce' ); ?></p>
							</td>
						</tr>
					</table>
				</div>
			</div>

			<div class="nashenski-card nashenski-setup__card" id="nashenski-setup-prices">
				<h2 class="nashenski-card__head"><?php echo esc_html( $steps['prices'] ); ?></h2>
				<div class="nashenski-card__body">
					<p><?php esc_html_e( 'When a courier is not connected or does not answer, the checkout uses its public prices. They are the courier\'s published prices from the date shown and may be out of date. Check them for each courier you use.', 'nashenski-commerce' ); ?></p>
					<?php foreach ( \Nashenski\Pricing\Price_Lists::COURIERS as $courier ) : ?>
						<div class="nashenski-price-list" data-courier="<?php echo esc_attr( $courier ); ?>">
							<p>
								<strong><?php echo esc_html( \Nashenski\Pricing\Price_Lists::summary( $courier, self::couriers()[ $courier ] ) ); ?></strong>
								<a href="<?php echo esc_url( \Nashenski\Pricing\Price_Lists::get( $courier )['source'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the courier price list', 'nashenski-commerce' ); ?></a>
							</p>
							<p class="nashenski-price-list__actions">
								<button type="button" class="button nashenski-price-list__check" data-nonce="<?php echo esc_attr( wp_create_nonce( 'nashenski_check_prices' ) ); ?>"><?php esc_html_e( 'Check the courier website', 'nashenski-commerce' ); ?></button>
								<span class="spinner"></span>
							</p>
							<input type="hidden" class="nashenski-price-list__take" name="nashenski_setup[prices][<?php echo esc_attr( $courier ); ?>]" value="">
							<div class="nashenski-price-list__result" aria-live="polite"></div>
						</div>
					<?php endforeach; ?>
					<p class="description"><?php esc_html_e( 'Newer prices you take here are saved when you finish. You can also enter your own prices later, for example from a contract price sheet, on the courier page under Public prices.', 'nashenski-commerce' ); ?></p>
				</div>
			</div>

			<div class="nashenski-card nashenski-setup__card" id="nashenski-setup-look">
				<h2 class="nashenski-card__head"><?php echo esc_html( $steps['look'] ); ?></h2>
				<div class="nashenski-card__body">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="nashenski-setup-layout"><?php esc_html_e( 'Shipping options', 'nashenski-commerce' ); ?></label></th>
							<td>
								<select id="nashenski-setup-layout" name="nashenski_setup[layout]">
									<option value="plain"<?php selected( $layout, 'plain' ); ?>><?php esc_html_e( 'Plain: keep the look of the theme or builder', 'nashenski-commerce' ); ?></option>
									<option value="cards"<?php selected( $layout, 'cards' ); ?>><?php esc_html_e( 'Cards: each option in its own box, the chosen one opens its office or address fields', 'nashenski-commerce' ); ?></option>
									<option value="buttons"<?php selected( $layout, 'buttons' ); ?>><?php esc_html_e( 'Side by side: the options as buttons in a row, the fields of the chosen one below them', 'nashenski-commerce' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Free delivery', 'nashenski-commerce' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Free delivery', 'nashenski-commerce' ); ?></legend>
									<label><input type="checkbox" name="nashenski_setup[free_over_label]" value="yes"<?php checked( 'yes' === \Nashenski\Core\Settings::get( 'checkout', 'look_free_label' ) ); ?>> <?php esc_html_e( 'Show "Free delivery for orders over" under each option', 'nashenski-commerce' ); ?></label><br>
									<label><input type="checkbox" name="nashenski_setup[free_progress]" value="yes"<?php checked( 'yes' === \Nashenski\Core\Settings::get( 'checkout', 'look_free_bar' ) ); ?>> <?php esc_html_e( 'Show a free shipping progress bar', 'nashenski-commerce' ); ?></label>
								</fieldset>
							</td>
						</tr>
					</table>
				</div>
			</div>

			<div class="nashenski-card nashenski-setup__card" id="nashenski-setup-suggested">
				<h2 class="nashenski-card__head"><?php echo esc_html( $steps['suggested'] ); ?></h2>
				<div class="nashenski-card__body">
					<p>
						<label><input type="checkbox" name="nashenski_setup[recommended]" value="yes"> <?php esc_html_e( 'Apply the recommended WooCommerce settings', 'nashenski-commerce' ); ?></label>
						<a href="<?php echo esc_url( Page_Links::url( 'help' ) . '#recommended' ); ?>"><?php esc_html_e( 'See the list', 'nashenski-commerce' ); ?></a>
					</p>
				</div>
			</div>

			<?php submit_button( __( 'Save and finish', 'nashenski-commerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Slug of the tax class for the 9% rate, or '' when the store has none.
	 *
	 * @return string
	 */
	private static function reduced_class() {
		// A store installed in Bulgarian may have WooCommerce's "Reduced rate" class under a translated name and slug.
		foreach ( array( array( 'slug', self::REDUCED ), array( 'name', 'Reduced rate' ), array( 'name', __( 'Reduced rate', 'nashenski-commerce' ) ) ) as $by ) {
			$class = \WC_Tax::get_tax_class_by( $by[0], $by[1] );

			if ( $class ) {
				return (string) $class['slug'];
			}
		}

		return '';
	}

	/**
	 * Whether a tax class has a rate for Bulgaria.
	 *
	 * @param string $tax_class Tax class slug.
	 * @return bool
	 */
	private static function has_bg_rate( $tax_class ) {
		return in_array( 'BG', wp_list_pluck( \WC_Tax::get_rates_for_tax_class( $tax_class ), 'tax_rate_country' ), true );
	}
}
