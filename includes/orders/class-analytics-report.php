<?php
/**
 * WooCommerce > Analytics > Couriers: orders per courier, waybills, deliveries, returns, cash on
 * delivery and abandoned carts brought back, for the date range picked in Analytics. Built on
 * WooCommerce's own report menu and components; the numbers come from one REST route.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Automattic\WooCommerce\Admin\PageController;
use Nashenski\Carts\Tracker;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * The report menu item, its script and its data route.
 */
class Analytics_Report {

	/**
	 * Report id in the Analytics menu and its path.
	 */
	const REPORT = 'nashenski-couriers';

	/**
	 * Longest date range of one report, in days.
	 */
	const MAX_DAYS = 366;

	/**
	 * Hooks.
	 */
	public function __construct() {
		add_filter( 'woocommerce_analytics_report_menu_items', array( __CLASS__, 'menu_item' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_script' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'route' ) );
	}

	/**
	 * Courier names by shipping method id.
	 *
	 * @return string[]
	 */
	public static function courier_names() {
		return array(
			'nashenski_econt'  => 'Econt',
			'nashenski_speedy' => 'Speedy',
			'nashenski_boxnow' => 'BOX NOW',
			'nashenski_pigeon' => 'Pigeon Express',
		);
	}

	/**
	 * Adds "Couriers" to WooCommerce > Analytics.
	 *
	 * @param array $items Menu items.
	 * @return array
	 */
	public static function menu_item( $items ) {
		$items[] = array(
			'id'         => 'nashenski-analytics-couriers',
			'title'      => __( 'Couriers', 'nashenski-commerce' ),
			'parent'     => 'woocommerce-analytics',
			'path'       => '/analytics/' . self::REPORT,
			// The script and the route need it too; without it a reports-only user gets an empty page.
			'capability' => 'manage_woocommerce',
		);

		return $items;
	}

	/**
	 * The report script, only on WooCommerce's admin pages where Analytics lives.
	 */
	public static function load_script() {
		$wc_admin = class_exists( PageController::class ) && PageController::is_admin_page();
		if ( ! $wc_admin || ! current_user_can( 'manage_woocommerce' ) || ! wp_script_is( 'wc-components', 'registered' ) ) {
			return;
		}
		$deps = array( 'wp-hooks', 'wp-element', 'wp-api-fetch', 'wp-url', 'wc-components' );
		if ( wp_script_is( 'wc-date', 'registered' ) ) {
			$deps[] = 'wc-date';
		}
		wp_enqueue_script( 'nashenski-analytics', nashenski()->base_url() . 'assets/js/analytics.js', $deps, \Nashenski\Core\Commerce::RELEASE, true );
		wp_localize_script(
			'nashenski-analytics',
			'nashenskiAnalytics',
			array(
				'report' => self::REPORT,
				'route'  => '/nashenski/v1/reports/couriers',
				'text'   => array(
					'title'      => __( 'Couriers', 'nashenski-commerce' ),
					'orders'     => __( 'Courier orders', 'nashenski-commerce' ),
					'waybills'   => __( 'Waybills made', 'nashenski-commerce' ),
					'delivered'  => __( 'Delivered', 'nashenski-commerce' ),
					'back'       => __( 'Came back', 'nashenski-commerce' ),
					'returnRate' => __( 'Return rate', 'nashenski-commerce' ),
					'cod'        => __( 'Collected on delivery', 'nashenski-commerce' ),
					'cost'       => __( 'Delivery charged', 'nashenski-commerce' ),
					'courier'    => __( 'Courier', 'nashenski-commerce' ),
					'byCourier'  => __( 'By courier', 'nashenski-commerce' ),
					'carts'      => __( 'Abandoned carts', 'nashenski-commerce' ),
					'cartsSaved' => __( 'Carts saved', 'nashenski-commerce' ),
					'recovered'  => __( 'Carts brought back', 'nashenski-commerce' ),
					'recValue'   => __( 'Value brought back', 'nashenski-commerce' ),
					'none'       => __( 'No courier orders in this period.', 'nashenski-commerce' ),
					'failed'     => __( 'The report could not be loaded. Reload the page and try again.', 'nashenski-commerce' ),
					'note'       => __( 'Delivered and returned parcels are known for Econt, Speedy and BOX NOW with their login.', 'nashenski-commerce' ),
				),
			)
		);
	}

	/**
	 * The data route.
	 */
	public static function route() {
		register_rest_route(
			'nashenski/v1',
			'/reports/couriers',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'data' ),
				'permission_callback' => fn() => current_user_can( 'manage_woocommerce' ),
				'args'                => array(
					'after'  => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( __CLASS__, 'valid_date' ),
					),
					'before' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => array( __CLASS__, 'valid_date' ),
					),
				),
			)
		);
	}

	/**
	 * A local date and time as Analytics sends it: "Y-m-d" or "Y-m-d\TH:i:s".
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function valid_date( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2})?$/', $value );
	}

	/**
	 * Order statuses left out of the report: the ones WooCommerce Analytics leaves out, plus drafts.
	 *
	 * @return string[] With the "wc-" prefix.
	 */
	public static function skipped_statuses() {
		$excluded = (array) get_option( 'woocommerce_excluded_report_order_statuses', array( 'pending', 'failed', 'cancelled' ) );
		$skipped  = array_map( fn( $status ) => 'wc-' . sanitize_key( $status ), $excluded );

		return array_values( array_unique( array_merge( $skipped, array( 'wc-checkout-draft', 'trash', 'auto-draft', 'draft' ) ) ) );
	}

	/**
	 * Builds the report from the summary of the period.
	 *
	 * @param array       $couriers Per method, from Shipping_Stats::summarize().
	 * @param array|null  $carts    Cart totals or null when abandoned carts are off.
	 * @param string|null $currency Money in this currency through Store\Shop::price() (FluentCart); null for WooCommerce's wc_price().
	 * @return array
	 */
	public static function build( $couriers, $carts, $currency = null ) {
		$names  = self::courier_names();
		$totals = array_fill_keys( array( 'orders', 'waybills', 'delivered', 'back', 'cod', 'cost' ), 0 );
		$rows   = array();
		foreach ( $names as $method => $name ) {
			if ( empty( $couriers[ $method ] ) ) {
				continue;
			}
			$row = $couriers[ $method ];
			foreach ( $totals as $key => $value ) {
				$totals[ $key ] = $value + $row[ $key ];
			}
			$rows[] = self::with_display( array( 'courier' => $name ) + $row, $currency );
		}

		return array(
			'totals'   => self::with_display( $totals, $currency ),
			'couriers' => $rows,
			'carts'    => $carts ? array(
				'saved'           => (int) $carts['saved'],
				'recovered'       => (int) $carts['recovered'],
				'recovered_value' => (float) $carts['recovered_value'],
				'display'         => array(
					'recovered_value' => self::money( (float) $carts['recovered_value'], $currency ),
				),
			) : null,
		);
	}

	/**
	 * Adds the return rate and money shown as text in the shop currency.
	 *
	 * @param array       $row      Counts and sums.
	 * @param string|null $currency As in build().
	 * @return array
	 */
	private static function with_display( $row, $currency ) {
		$finished           = $row['delivered'] + $row['back'];
		$row['return_rate'] = $finished ? round( 100 * $row['back'] / $finished, 1 ) : 0;
		$row['display']     = array(
			'cod'         => self::money( $row['cod'], $currency ),
			'cost'        => self::money( $row['cost'], $currency ),
			'return_rate' => number_format_i18n( $row['return_rate'], 1 ) . '%',
		);

		return $row;
	}

	/**
	 * An amount as plain text: WooCommerce's shop currency, or the currency given.
	 *
	 * @param float       $amount   Amount.
	 * @param string|null $currency As in build().
	 * @return string
	 */
	private static function money( $amount, $currency ) {
		return null === $currency ? html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) : Shop::price( $amount, $currency );
	}

	/**
	 * The GMT bounds of a range of local dates as Analytics sends them (a bare end date is the whole day), or null over MAX_DAYS.
	 *
	 * @param string $after  Local start, "Y-m-d" or "Y-m-d\TH:i:s".
	 * @param string $before Local end, the same.
	 * @return string[]|null GMT start (inclusive) and end (exclusive).
	 */
	public static function gmt_range( $after, $before ) {
		$after  = get_gmt_from_date( str_replace( 'T', ' ', $after ) );
		$before = str_replace( 'T', ' ', $before );
		// A bare date as the end means the whole day.
		$before = get_gmt_from_date( 10 === strlen( $before ) ? $before . ' 23:59:59' : $before );
		$until  = gmdate( 'Y-m-d H:i:s', strtotime( $before . ' UTC' ) + 1 );

		// Every order of the range is read, so the range has a cap.
		return strtotime( $until . ' UTC' ) - strtotime( $after . ' UTC' ) > self::MAX_DAYS * DAY_IN_SECONDS ? null : array( $after, $until );
	}

	/**
	 * The report of the date range.
	 *
	 * @param \WP_REST_Request $request Request with after and before (local site time).
	 * @return \WP_REST_Response
	 */
	public static function data( $request ) {
		$range = self::gmt_range( (string) $request['after'], (string) $request['before'] );
		if ( ! $range ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Pick a period of one year or less.', 'nashenski-commerce' ), array( 'status' => 400 ) );
		}
		// The result is kept 5 minutes.
		list( $after, $until ) = $range;
		$skipped               = self::skipped_statuses();
		$key                   = 'nashenski_courier_report_' . md5( $after . '|' . $until . '|' . implode( ',', $skipped ) );
		$couriers              = get_transient( $key );
		if ( ! is_array( $couriers ) ) {
			$couriers = Shipping_Stats::summarize( Shipping_Stats::rows( $after, $until, $skipped ) )['couriers'];
			set_transient( $key, $couriers, 5 * MINUTE_IN_SECONDS );
		}

		return rest_ensure_response( self::build( $couriers, self::carts( $after, $until ) ) );
	}

	/**
	 * Carts saved in the range and how many came back as an order, or null when the feature is off. The table holds
	 * WooCommerce's and FluentCart's carts, so on a shop with both the Couriers report of each shows the same numbers.
	 *
	 * @param string $since GMT, inclusive.
	 * @param string $until GMT, exclusive.
	 * @return array|null
	 */
	public static function carts( $since, $until ) {
		global $wpdb;
		if ( ! Tracker::enabled() ) {
			return null;
		}
		$cache = 'report:' . md5( $since . '|' . $until ) . ':' . wp_cache_get_last_changed( Tracker::CACHE_GROUP );
		$row   = wp_cache_get( $cache, Tracker::CACHE_GROUP );
		if ( false === $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS saved, SUM( status = 'recovered' ) AS recovered, SUM( CASE WHEN status = 'recovered' THEN cart_total ELSE 0 END ) AS recovered_value FROM %i WHERE created_at >= %s AND created_at < %s", Tracker::table(), $since, $until ), ARRAY_A );
			wp_cache_set( $cache, $row, Tracker::CACHE_GROUP, Tracker::CACHE_TTL );
		}

		return is_array( $row ) ? $row : array(
			'saved'           => 0,
			'recovered'       => 0,
			'recovered_value' => 0,
		);
	}
}
