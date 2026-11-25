<?php
/**
 * Customer checks: what Connectix, NepoStop and nekorekten.com know about a phone number.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Nashenski\Settings\Page_Links;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the services turned on in Customer checks about the customer's phone: a Reports box and a
 * status line on the order, a column in the orders list, and at checkout hidden payment methods or
 * a blocked cash on delivery.
 */
class Phone_Checks {
	/**
	 * Session key of the answers at checkout: md5( phone ) => provider class => report texts.
	 */
	const SESSION_KEY = 'nashenski_checks_result';

	/**
	 * Order meta: when every service was last asked (a Unix time).
	 */
	const CHECKED_META = '_nashenski_checks_time';

	/**
	 * Order action that asks every service again.
	 */
	const ACTION = 'nashenski_checks_refresh';

	/**
	 * Checkout lookups one visitor (IP address and session) may cause per hour.
	 */
	const LOOKUPS_PER_HOUR = 20;

	/**
	 * Checkout lookups one IP address may cause per hour, whatever the session (a call without a cookie gets a new one).
	 */
	const LOOKUPS_PER_ADDRESS = 60;

	/**
	 * Service slug => array( login name in 0.21 (the checks key is {slug}_token or {slug}_key), provider class ).
	 */
	const SERVICES = array(
		'connectix'  => array( 'token', Connectix_Check::class ),
		'nepostop'   => array( 'api_key', Nepostop_Check::class ),
		'nekorekten' => array( 'api_key', Nekorekten_Check::class ),
	);

	/**
	 * Start once WordPress is loaded.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'start' ) );
	}

	/**
	 * Hooks in when at least one service is turned on, with or without its login.
	 */
	public function start() {
		// The filter runs here too, so a provider an add-on adds alone still switches the checks on.
		if ( ! self::service_list() && ! self::services( false ) ) {
			return;
		}

		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'hide_payment_methods' ), 20 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( Nekorekten_Check::class, 'handle_form' ), 70 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'shopper_status' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'list_order_action' ) );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( __CLASS__, 'check_again' ) );

		if ( 'yes' === \Nashenski\Core\Settings::get( 'checks', 'orders_column' ) ) {
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'store_shopper_status' ) );
			// Classic orders list (cells get the post id), then the HPOS list (cells get the order).
			add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'add_list_column' ), 11 );
			add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'print_list_column' ), 11, 2 );
			add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'add_list_column' ), 11 );
			add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'print_list_column' ), 11, 2 );
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'checks', 'at_checkout' ) ) {
			add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'limit_gateways' ) );
			add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_cod' ), 10, 2 );
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'clear_session_result' ), 30 );
		}
	}

	/**
	 * Names of the services turned on without a login (escaped).
	 *
	 * @return string[]
	 */
	public static function missing_logins() {
		return array_map(
			static function ( $provider ) {
				return $provider->service_name();
			},
			self::services( false )
		);
	}

	/**
	 * The services turned on with a login, after the nashenski_checks_services filter; anything the
	 * filter adds that is not a provider is dropped (keys are kept).
	 *
	 * @return Service[]
	 */
	public static function service_list() {
		$providers = apply_filters( 'nashenski_checks_services', self::services( true ) );

		return array_filter(
			(array) $providers,
			static function ( $provider ) {
				return $provider instanceof Service;
			}
		);
	}

	/**
	 * Adds the Reports box to the side of the order screens (and subscriptions).
	 */
	public static function register_boxes() {
		$screens = OrderUtil::custom_orders_table_usage_is_enabled()
			? array( wc_get_page_screen_id( 'shop-order' ), wc_get_page_screen_id( 'shop_subscription' ) )
			: array( 'shop_order', 'shop_subscription' );

		add_meta_box( 'nashenski_customer_reports', __( 'Customer reports', 'nashenski-commerce' ), array( __CLASS__, 'print_box' ), array_values( array_filter( $screens ) ), 'side', 'default' );
	}

	/**
	 * The Reports box: a row per service (name, its answer, a pill), the time of the last check and
	 * where to check again. The pill follows the answer in the markup and sits beside the name.
	 *
	 * @param \WC_Order|\WP_Post $post_or_order Order (HPOS) or its post.
	 */
	public static function print_box( $post_or_order ) {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order );

		if ( ! $order ) {
			return;
		}

		echo '<ul class="nashenski-checks">';

		$missing = self::missing_logins();

		if ( $missing ) {
			$settings = sprintf( '<a href="%s">%s</a>', esc_url( Page_Links::url( 'checks' ) ), esc_html__( 'Customer checks', 'nashenski-commerce' ) );

			// The names are escaped already (set_name()); wp_kses_post() keeps their entities as they are.
			echo '<li><strong class="nashenski-checks__name">' . wp_kses_post( implode( ', ', $missing ) ) . '</strong><div class="nashenski-checks__detail">';
			/* translators: %s: link to the Customer checks settings */
			echo '<p>' . wp_kses_post( sprintf( esc_html__( 'Not checked: turned on without an API key or token. Add it in %s, or turn the service off there.', 'nashenski-commerce' ), $settings ) ) . '</p>';
			echo '</div>' . wp_kses_post( self::pill( 0, false ) ) . '</li>';
		}

		foreach ( self::service_list() as $provider ) {
			echo '<li><strong class="nashenski-checks__name">' . wp_kses_post( $provider->service_name() ) . '</strong><div class="nashenski-checks__detail">';
			// Asks the service when nothing is saved yet; the pill then reads the saved answer.
			$provider->print_answers( $order );
			echo '</div>' . wp_kses_post( self::pill( count( (array) ( $provider::saved_answers( $order )['reports'] ?? array() ) ), true ) ) . '</li>';
		}

		echo '</ul>';

		$checked = (int) $order->get_meta( self::CHECKED_META );
		$where   = '<a href="#woocommerce-order-actions">' . esc_html__( 'Order actions', 'nashenski-commerce' ) . '</a>';

		echo '<p class="nashenski-note">';

		if ( $checked ) {
			/* translators: %s: date and time */
			echo esc_html( sprintf( __( 'Checked %s.', 'nashenski-commerce' ), wp_date( wc_date_format() . ' ' . wc_time_format(), $checked ) ) ) . ' ';
		}

		/* translators: %s: link to the Order actions box */
		echo wp_kses_post( sprintf( esc_html__( 'To check again, use %s.', 'nashenski-commerce' ), $where ) ) . '</p>';
	}

	/**
	 * Adds "Check customer reports again" to the order actions.
	 *
	 * @param array $actions Order actions.
	 * @return array
	 */
	public static function list_order_action( $actions ) {
		return self::service_list() ? array_merge( (array) $actions, array( self::ACTION => __( 'Check customer reports again', 'nashenski-commerce' ) ) ) : $actions;
	}

	/**
	 * The order action: asks every service again. WooCommerce checked the order screen's nonce.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function check_again( $order ) {
		if ( $order instanceof \WC_Order && current_user_can( 'manage_woocommerce' ) ) {
			self::all_answers( $order, true );
		}
	}

	/**
	 * The status line under the order details, only when the customer has reports.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function shopper_status( $order ) {
		$count = count( self::all_answers( $order ) );

		if ( ! $count ) {
			return;
		}

		printf(
			'<p class="form-field form-field-wide nashenski-reports-status">%s <a href="#nashenski_customer_reports">%s</a></p>',
			wp_kses_post( self::pill( $count, true ) ),
			esc_html__( 'Customer has reports for refused parcels. See the Reports box.', 'nashenski-commerce' )
		);
	}

	/**
	 * The report count as a pill: "Not checked", "No reports", or "N reports".
	 *
	 * @param int  $count   Number of reports.
	 * @param bool $checked Whether any service answered.
	 * @return string HTML.
	 */
	public static function pill( $count, $checked ) {
		if ( ! $checked ) {
			return '<span class="nashenski-pill">' . esc_html__( 'Not checked', 'nashenski-commerce' ) . '</span>';
		}

		if ( ! $count ) {
			return '<span class="nashenski-pill nashenski-pill--done">' . esc_html__( 'No reports', 'nashenski-commerce' ) . '</span>';
		}

		/* translators: %d: number of reports */
		return '<span class="nashenski-pill nashenski-pill--bad">' . esc_html( sprintf( _n( '%d report found', '%d reports found', $count, 'nashenski-commerce' ), $count ) ) . '</span>';
	}

	/**
	 * A new order: asks every service again and saves the answers.
	 *
	 * @param int $order_id Order id.
	 */
	public static function store_shopper_status( $order_id ) {
		self::all_answers( wc_get_order( $order_id ), true );
	}

	/**
	 * Every report text of every service for an order, asking a service when needed.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $force Ask every service again.
	 * @return string[]
	 */
	public static function all_answers( $order, $force = false ) {
		$answers = self::collect(
			static function ( $provider ) use ( $order, $force ) {
				return $provider::all_answers( $order, $force );
			}
		);

		// The Reports box shows when every service was last asked.
		if ( $force && self::service_list() ) {
			$order->update_meta_data( self::CHECKED_META, time() );
			$order->save();
		}

		return $answers;
	}

	/**
	 * Every report text saved on an order; no service is asked.
	 *
	 * @param \WC_Order $order Order.
	 * @return string[]
	 */
	public static function saved_answers( $order ) {
		return self::collect(
			static function ( $provider ) use ( $order ) {
				return $provider::saved_answers( $order );
			}
		);
	}

	/**
	 * Joins the report texts every service gives back for one question.
	 *
	 * @param callable $ask Takes a provider, returns its answer array.
	 * @return string[]
	 */
	private static function collect( $ask ) {
		$lists = array_map( static fn( $answer ) => (array) ( $answer['reports'] ?? array() ), array_map( $ask, array_values( self::service_list() ) ) );

		return $lists ? array_merge( ...$lists ) : array();
	}

	/**
	 * Adds the Reports column after Ship to.
	 *
	 * @param array $columns Column key => title.
	 * @return array
	 */
	public static function add_list_column( $columns ) {
		$at = array_search( 'shipping_address', array_keys( $columns ), true );

		if ( false === $at ) {
			return $columns;
		}

		return array_slice( $columns, 0, $at + 1, true ) + array( 'order_reports' => __( 'Customer reports', 'nashenski-commerce' ) ) + array_slice( $columns, $at + 1, null, true );
	}

	/**
	 * The Reports cell: a red dot and the saved report count, empty without reports.
	 *
	 * @param string        $column Column key.
	 * @param int|\WC_Order $order  Order id (classic list) or order (HPOS list).
	 */
	public static function print_list_column( $column, $order ) {
		$order = 'order_reports' === $column ? wc_get_order( $order ) : null;
		$count = $order ? count( self::saved_answers( $order ) ) : 0;

		if ( $count ) {
			/* translators: %d: number of reports */
			echo '<span class="nashenski-checks__dot" aria-hidden="true"></span>' . esc_html( sprintf( _n( '%d report found', '%d reports found', $count, 'nashenski-commerce' ), $count ) );
		}
	}

	/**
	 * Checkout: takes away cash on delivery when any service reports the phone typed.
	 *
	 * @param array $available_gateways Gateway id => gateway.
	 * @return array
	 */
	public static function limit_gateways( $available_gateways ) {
		if ( is_admin() || ! isset( $available_gateways['cod'] ) ) {
			return $available_gateways;
		}

		$phone = self::checkout_phone();

		if ( '' !== $phone && self::read_session_result( $phone ) ) {
			unset( $available_gateways['cod'] );
		}

		return $available_gateways;
	}

	/**
	 * Checkout validation: refuses cash on delivery when any service reports the phone.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function validate_cod( $data, $errors ) {
		$phone = $data['billing_phone'] ?? '';

		if ( 'cod' !== ( $data['payment_method'] ?? '' ) || empty( $phone ) || ! WC()->session ) {
			return;
		}

		if ( self::read_session_result( $phone ) ) {
			WC()->session->set( 'refresh_totals', true );
			$errors->add( 'validation', __( 'Cash on delivery is not available for this order. Please choose another payment method.', 'nashenski-commerce' ) );
		}
	}

	/**
	 * Report texts of every service for a phone, each service asked at most once per session.
	 *
	 * @param string $phone Phone number.
	 * @return string[]
	 */
	public static function read_session_result( $phone ) {
		$texts = array();

		foreach ( self::service_list() as $provider ) {
			$texts = array_merge( $texts, self::lookup_once( $provider, $phone ) );
		}

		return $texts;
	}

	/**
	 * The phone typed at checkout: the classic form ("update order review", then the placed order), else
	 * the customer during a Store API request.
	 *
	 * @return string
	 */
	public static function checkout_phone() {
		$phone = \Nashenski\Core\Request::review_form( array( 'billing_phone' ) )['billing_phone'] ?? '';

		// Placing a classic order sends the form itself, not through "update order review".
		if ( empty( $phone ) ) {
			$phone = \Nashenski\Core\Request::checkout( 'billing_phone' );
		}

		if ( empty( $phone ) && method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request() && WC()->customer ) {
			$phone = WC()->customer->get_billing_phone();
		}

		return (string) $phone;
	}

	/**
	 * Checkout: hides the payment methods a service lists in its settings when that service reports
	 * the phone typed.
	 *
	 * @param array $gateways Gateway id => gateway.
	 * @return array
	 */
	public static function hide_payment_methods( $gateways ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! WC()->session ) {
			return $gateways;
		}

		$phone = self::checkout_phone();

		if ( '' === $phone ) {
			return $gateways;
		}

		$hidden = array();

		foreach ( self::SERVICES as $slug => $service ) {
			$ids = self::hidden_payments( $slug );

			if ( $ids && self::is_ready( $slug, $service[0] ) && self::lookup_once( new $service[1](), $phone ) ) {
				$hidden = array_merge( $hidden, $ids );
			}
		}

		return array_diff_key( $gateways, array_flip( $hidden ) );
	}

	/**
	 * The payment methods a service hides (its {slug}_block_gateways setting, a JSON list of gateway ids).
	 *
	 * @param string $slug Service slug.
	 * @return string[]
	 */
	public static function hidden_payments( $slug ) {
		$ids = json_decode( (string) \Nashenski\Core\Settings::get( 'checks', $slug . '_block_gateways' ), true );

		return is_array( $ids ) ? array_values( $ids ) : array();
	}

	/**
	 * Enabled payment gateways for the "hide payment methods" settings: id => title.
	 *
	 * @return array
	 */
	public static function payment_method_choices() {
		$choices = array();

		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$choices[ $id ] = $gateway->get_title();
			}
		}

		return $choices;
	}

	/**
	 * Forgets the checkout answers once the order is placed.
	 */
	public static function clear_session_result() {
		if ( WC()->session ) {
			WC()->session->__unset( self::SESSION_KEY );
		}
	}

	/**
	 * Providers of the services turned on: with a login ($with_login true) or without one.
	 *
	 * @param bool $with_login Which ones.
	 * @return Service[]
	 */
	private static function services( $with_login ) {
		$providers = array();

		foreach ( self::SERVICES as $slug => $service ) {
			$on = 'yes' === \Nashenski\Core\Settings::get( 'checks', $slug );

			if ( $on && self::is_ready( $slug, $service[0] ) === $with_login ) {
				$providers[] = new $service[1]();
			}
		}

		return $providers;
	}

	/**
	 * Whether a service turned on has a login that is not blank.
	 *
	 * @param string $slug  Service slug.
	 * @param string $login Option name of its login.
	 * @return bool
	 */
	private static function is_ready( $slug, $login ) {
		return 'yes' === \Nashenski\Core\Settings::get( 'checks', $slug ) && '' !== trim( (string) \Nashenski\Core\Settings::get( 'checks', $slug . '_' . str_replace( 'api_', '', $login ) ) );
	}

	/**
	 * One service's report texts for a phone, kept in the session so a price update does not ask
	 * again. A number that is not a full phone number yet is not asked. A new lookup counts against the
	 * hourly limits per visitor (address and session) and per address; over one nothing is asked or kept,
	 * and the phone counts as reported, so the limit cannot open cash on delivery.
	 *
	 * @param Service $provider Provider.
	 * @param string  $phone    Phone number.
	 * @return string[]
	 */
	private static function lookup_once( $provider, $phone ) {
		$session = WC()->session;
		$found   = $session ? (array) $session->get( self::SESSION_KEY ) : array();
		$phone_k = md5( $phone );
		$class   = get_class( $provider );

		if ( isset( $found[ $phone_k ][ $class ] ) ) {
			return $found[ $phone_k ][ $class ];
		}

		// The block checkout sends the phone while it is typed ("0888"): those do not use up lookups.
		if ( '' === \Nashenski\Checkout\Quick_Order::normalize_phone( $phone ) ) {
			return array();
		}

		// The session is part of the visitor key, so shoppers behind one shared address do not use up each other's lookups;
		// the address cap stops calls that start a new session each time.
		// shortcut: read and write of the counters are not atomic, so parallel requests can pass the limit by a few; a real lock if that matters.
		$ip           = \Nashenski\Checkout\Quick_Order::client_ip();
		$visitor      = 'nashenski_lookups_' . md5( $ip . '|' . ( $session ? $session->get_customer_id() : '' ) );
		$address      = 'nashenski_lookups_ip_' . md5( $ip );
		$used_visitor = (int) get_transient( $visitor );
		$used_address = (int) get_transient( $address );

		if ( $used_visitor >= self::LOOKUPS_PER_HOUR || $used_address >= self::LOOKUPS_PER_ADDRESS ) {
			return array( 'lookup limit reached' );
		}

		set_transient( $visitor, $used_visitor + 1, HOUR_IN_SECONDS );
		set_transient( $address, $used_address + 1, HOUR_IN_SECONDS );

		$texts                       = (array) $provider::screen_checkout_phone( $phone );
		$found[ $phone_k ][ $class ] = $texts;

		if ( $session ) {
			$session->set( self::SESSION_KEY, $found );
		}

		return $texts;
	}
}
