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

		self::print_rows( $order );

		$where = '<a href="#woocommerce-order-actions">' . esc_html__( 'Order actions', 'nashenski-commerce' ) . '</a>';

		echo '<p class="nashenski-note">' . wp_kses_post( self::checked_text( $order ) );
		/* translators: %s: link to the Order actions box */
		echo wp_kses_post( sprintf( esc_html__( 'To check again, use %s.', 'nashenski-commerce' ), $where ) ) . '</p>';
	}

	/**
	 * The rows of the Reports box, one list item per service: its name, its answer and its pill. Both
	 * shops print them (Fluent_Phone_Checks draws them in FluentCart's order page).
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 */
	public static function print_rows( $order ) {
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
	}

	/**
	 * "Checked {date and time}. " (escaped) once every service was asked, else ''.
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return string
	 */
	public static function checked_text( $order ) {
		$checked = (int) $order->get_meta( self::CHECKED_META );

		if ( ! $checked ) {
			return '';
		}

		/* translators: %s: date and time */
		return esc_html( sprintf( __( 'Checked %s.', 'nashenski-commerce' ), wp_date( \Nashenski\Store\Shop::date_time_format(), $checked ) ) ) . ' ';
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
	 * Checkout and "Pay for order": takes away cash on delivery when any service reports a phone of the order
	 * (billing or shipping, see checkout_phones()). On "Pay for order" WooCommerce then refuses a posted cash on
	 * delivery itself, as a method not in this list.
	 *
	 * @param array $available_gateways Gateway id => gateway.
	 * @return array
	 */
	public static function limit_gateways( $available_gateways ) {
		if ( is_admin() || ! isset( $available_gateways['cod'] ) ) {
			return $available_gateways;
		}

		$phones = self::checkout_phones();

		if ( self::is_reported( $phones ) ) {
			unset( $available_gateways['cod'] );
		}

		return $available_gateways;
	}

	/**
	 * Checkout validation: refuses cash on delivery when any service reports the billing phone or the shipping
	 * phone. The classic checkout posts the shipping phone only with "Ship to a different address", and the block
	 * checkout passes the phone of the order (Block_Checkout::validate()).
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function validate_cod( $data, $errors ) {
		$phones = self::distinct_phones( array( $data['billing_phone'] ?? '', $data['shipping_phone'] ?? '' ) );

		if ( 'cod' !== ( $data['payment_method'] ?? '' ) || ! $phones || ! WC()->session ) {
			return;
		}

		if ( self::is_reported( $phones ) ) {
			WC()->session->set( 'refresh_totals', true );
			$errors->add( 'validation', __( 'Cash on delivery is not available for this order. Please choose another payment method.', 'nashenski-commerce' ) );
		}
	}

	/**
	 * The numbers to ask about out of the phones of one order (billing and shipping), for both shops: blank ones
	 * are dropped and a number written twice counts once, compared as the full number it is ("0888 123 456" and
	 * "+359888123456" are one), so each is asked once. A number that is not complete yet is compared as typed.
	 *
	 * @param array $phones Phone numbers as typed.
	 * @return string[]
	 */
	public static function distinct_phones( $phones ) {
		$distinct = array();

		foreach ( (array) $phones as $phone ) {
			$phone = trim( is_scalar( $phone ) ? (string) $phone : '' );

			if ( '' === $phone ) {
				continue;
			}

			$key = \Nashenski\Checkout\Quick_Order::normalize_phone( $phone );
			$key = '' === $key ? $phone : $key;

			if ( ! isset( $distinct[ $key ] ) ) {
				$distinct[ $key ] = $phone;
			}
		}

		return array_values( $distinct );
	}

	/**
	 * Whether any service reports any of the numbers: asks one service and number at a time and stops at the
	 * first report, so a customer reported on the first number costs one lookup (a lookup counts against the
	 * hourly limits, and over a limit a number counts as reported).
	 *
	 * @param string[] $phones The numbers of one order (see distinct_phones()).
	 * @return bool
	 */
	public static function is_reported( $phones ) {
		foreach ( (array) $phones as $phone ) {
			foreach ( self::service_list() as $provider ) {
				if ( self::lookup_once( $provider, $phone ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Report texts of every service for a phone, each service asked at most once per session and number.
	 *
	 * @param string|string[] $phones Phone number, or the numbers of one order (see distinct_phones()).
	 * @return string[]
	 */
	public static function read_session_result( $phones ) {
		$texts = array();

		foreach ( (array) $phones as $phone ) {
			foreach ( self::service_list() as $provider ) {
				$texts = array_merge( $texts, self::lookup_once( $provider, $phone ) );
			}
		}

		return $texts;
	}

	/**
	 * The phones typed at checkout: on "Pay for order" the order's (see pay_page_phones()), else the classic form
	 * ("update order review", then the placed order), else the customer during a Store API request. The billing
	 * phone, and the shipping phone when it is another number (the classic form's shipping phone counts only with
	 * "Ship to a different address", as WooCommerce reads it).
	 *
	 * @return string[]
	 */
	public static function checkout_phones() {
		$order = self::pay_page_order();

		if ( $order ) {
			return self::distinct_phones( array( $order->get_billing_phone(), $order->get_shipping_phone() ) );
		}

		$keys = array( 'billing_phone', 'shipping_phone', 'ship_to_different_address' );
		$form = \Nashenski\Core\Request::review_form( $keys );

		foreach ( $keys as $key ) {
			// Placing a classic order sends the form itself, not through "update order review".
			if ( empty( $form[ $key ] ) ) {
				$form[ $key ] = \Nashenski\Core\Request::checkout( $key );
			}
		}

		$phones = self::distinct_phones( array( $form['billing_phone'], empty( $form['ship_to_different_address'] ) ? '' : $form['shipping_phone'] ) );

		if ( ! $phones && method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request() && WC()->customer ) {
			$phones = self::distinct_phones( array( WC()->customer->get_billing_phone(), WC()->customer->get_shipping_phone() ) );
		}

		return $phones;
	}

	/**
	 * The order of "Pay for order" (after a failed payment): the page and its form post (woocommerce-pay-nonce,
	 * not the checkout's; WC_Form_Handler::pay_action() runs on the wp action) carry the order's id in the
	 * order-pay endpoint and its key in the address, not the checkout form, and WooCommerce works the payment list
	 * out there too. Only an order that still needs payment (pending or failed, not free) and is no block checkout
	 * draft, whose key matches, counts, as pay_action() checks it. Only on that page and its own form post: an ajax,
	 * Store API or other REST request (the checkout, wc-ajax included; WooCommerce before 11.1 does not call a
	 * ?rest_route= request a Store API one) is checked by the phones it carries, else a crafted request naming an
	 * old clean order would stand for them. Its shipping phone is read as saved: the checkout copies the billing
	 * phone there unless the customer shipped elsewhere, and distinct_phones() drops the same number.
	 *
	 * @return \WC_Order|null
	 */
	private static function pay_page_order() {
		global $wp;

		$id = is_object( $wp ) ? absint( $wp->query_vars['order-pay'] ?? 0 ) : 0;

		if ( ! $id || ! function_exists( 'wc_get_order' ) || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request() ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the credential here, as in WooCommerce.
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = wc_get_order( $id );

		if ( ! $order instanceof \WC_Order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) || ! $order->needs_payment() || $order->has_status( 'checkout-draft' ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Checkout and "Pay for order": hides the payment methods a service lists in its settings when that service
	 * reports a phone of the order (billing or shipping, see checkout_phones()).
	 *
	 * @param array $gateways Gateway id => gateway.
	 * @return array
	 */
	public static function hide_payment_methods( $gateways ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || ! WC()->session ) {
			return $gateways;
		}

		$phones = self::checkout_phones();

		if ( ! $phones ) {
			return $gateways;
		}

		$hidden = self::hidden_payments_for(
			$phones,
			static function ( $provider, $number ) {
				return self::lookup_once( $provider, $number );
			}
		);

		return array_diff_key( $gateways, array_flip( $hidden ) );
	}

	/**
	 * The payment method ids the services hide for the phones of an order: each service with a login and a list
	 * asks $lookup, and its list counts when the service reports any of the phones. Both shops use it, each with
	 * its own ids: FluentCart's carry the prefix of Store\Fluent_Gateways::PREFIX (Fluent_Phone_Checks passes
	 * $fluent), WooCommerce's do not. A list with none of the calling shop's ids asks no service.
	 *
	 * @param string|string[] $phones Phone number, or the numbers of one order (see distinct_phones()).
	 * @param callable        $lookup Takes a provider and a phone, returns its report texts.
	 * @param bool            $fluent Whether the caller is FluentCart.
	 * @return string[]
	 */
	public static function hidden_payments_for( $phones, $lookup, $fluent = false ) {
		$hidden = array();

		foreach ( self::SERVICES as $slug => $service ) {
			$ids = array_values(
				array_filter(
					self::hidden_payments( $slug ),
					static function ( $id ) use ( $fluent ) {
						return ( 0 === strpos( (string) $id, \Nashenski\Store\Fluent_Gateways::PREFIX ) ) === (bool) $fluent;
					}
				)
			);

			if ( ! $ids || ! self::is_ready( $slug, $service[0] ) ) {
				continue;
			}

			foreach ( (array) $phones as $phone ) {
				if ( $lookup( new $service[1](), $phone ) ) {
					$hidden = array_merge( $hidden, $ids );
					break;
				}
			}
		}

		return $hidden;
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
	 * Enabled payment gateways for the "hide payment methods" settings: id => title. WooCommerce's first,
	 * then FluentCart's (id fluent_{slug}, "(FluentCart)" after the name while WooCommerce runs too).
	 *
	 * @return array
	 */
	public static function payment_method_choices() {
		$choices = array();

		// WooCommerce's payment methods; a shop without WooCommerce has none here.
		foreach ( function_exists( 'WC' ) ? WC()->payment_gateways()->payment_gateways() : array() as $id => $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$choices[ $id ] = $gateway->get_title();
			}
		}

		foreach ( \Nashenski\Store\Fluent_Gateways::enabled() as $slug => $title ) {
			$choices[ \Nashenski\Store\Fluent_Gateways::PREFIX . $slug ] = function_exists( 'WC' ) ? $title . ' (FluentCart)' : $title;
		}

		return $choices;
	}

	/**
	 * What the screen row of a "hide payment methods" list needs beyond its choices on a shop without
	 * WooCommerce: the row stays (its list is FluentCart's methods) and an empty list says so for FluentCart.
	 * With WooCommerce nothing is added, so its row is as it was.
	 *
	 * @return array
	 */
	public static function methods_row_extras() {
		if ( \Nashenski\Store\Shops::has_woo() ) {
			return array();
		}

		$empty = __( 'No payment method is turned on in FluentCart yet.', 'nashenski-commerce' );

		return array(
			'nashenski_any_host' => true,
			'nashenski_empty'    => $empty,
		);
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

		return self::lookup_for(
			$provider,
			$phone,
			$session ? (string) $session->get_customer_id() : '',
			static function () use ( $session ) {
				return $session ? (array) $session->get( self::SESSION_KEY ) : array();
			},
			static function ( $found ) use ( $session ) {
				if ( $session ) {
					$session->set( self::SESSION_KEY, $found );
				}
			}
		);
	}

	/**
	 * The lookup of lookup_once() for either shop: WooCommerce keeps the answers in its session,
	 * Fluent_Phone_Checks in a transient of the visitor.
	 *
	 * @param Service  $provider Provider.
	 * @param string   $phone    Phone number.
	 * @param string   $visitor  What tells this visitor from others behind the same address (the customer id of the session, the cart hash).
	 * @param callable $read     Returns the kept answers: md5( phone ) => provider class => report texts.
	 * @param callable $keep     Takes the answers to keep.
	 * @return string[]
	 */
	public static function lookup_for( $provider, $phone, $visitor, $read, $keep ) {
		$found   = (array) $read();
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
		$counter      = 'nashenski_lookups_' . md5( $ip . '|' . $visitor );
		$address      = 'nashenski_lookups_ip_' . md5( $ip );
		$used_visitor = (int) get_transient( $counter );
		$used_address = (int) get_transient( $address );

		if ( $used_visitor >= self::LOOKUPS_PER_HOUR || $used_address >= self::LOOKUPS_PER_ADDRESS ) {
			return array( 'lookup limit reached' );
		}

		set_transient( $counter, $used_visitor + 1, HOUR_IN_SECONDS );
		set_transient( $address, $used_address + 1, HOUR_IN_SECONDS );

		$texts                       = (array) $provider::screen_checkout_phone( $phone );
		$found[ $phone_k ][ $class ] = $texts;
		$keep( $found );

		return $texts;
	}
}
