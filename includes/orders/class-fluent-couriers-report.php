<?php
/**
 * The Couriers report of FluentCart: WooCommerce > Analytics > Couriers for FluentCart's orders.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use FluentCart\App\Helpers\Helper;
use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart's Reports screen is fixed code with no place for a report of a plugin, so the same numbers as
 * WooCommerce's Couriers report (Analytics_Report::build()) are on a screen of our own under the FluentCart menu,
 * drawn in PHP, with a link in the "More" menu of FluentCart's top bar. Both ask for FluentCart's right to see reports.
 */
class Fluent_Couriers_Report {

	/**
	 * Slug of the screen.
	 */
	const SLUG = 'nashenski-couriers-report';

	/**
	 * Start of the transient that keeps a range's numbers five minutes; not the WooCommerce report's.
	 */
	const CACHE_PREFIX = 'nashenski_courier_report_fluent_';

	/**
	 * Hook suffix of the screen, set when the menu is added.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks the menu, the screen's styles and the top bar link.
	 */
	public static function start() {
		add_action( 'fluent_cart/admin_submenu_added', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_filter( 'fluent_cart/global_admin_menu_more_items', array( __CLASS__, 'more_item' ) );
	}

	/**
	 * Whether the screen is on: a courier is on and the user may see FluentCart's reports (what its Reports menu asks).
	 *
	 * @return bool
	 */
	private static function on() {
		return Settings::any_courier() && class_exists( '\FluentCart\App\Services\Permission\PermissionManager' ) && \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'reports/view' );
	}

	/**
	 * Address of the screen.
	 *
	 * @return string
	 */
	public static function url() {
		return add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );
	}

	/**
	 * Adds "Couriers report" under the FluentCart menu, with the capability FluentCart's own items ask.
	 */
	public static function add_menu() {
		if ( ! self::on() ) {
			return;
		}

		$capability = current_user_can( 'manage_options' ) ? 'manage_options' : 'fluent_cart_admin';
		$title      = __( 'Couriers report', 'nashenski-commerce' );
		self::$hook = (string) add_submenu_page( 'fluent-cart', $title, $title, $capability, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Action admin_enqueue_scripts (after the plugin registered its base styles): the tile styles, on this screen only.
	 *
	 * @param string $hook Hook suffix of the admin page.
	 */
	public static function assets( $hook ) {
		if ( '' !== self::$hook && self::$hook === $hook ) {
			wp_enqueue_style( 'nashenski-admin-base' );
		}
	}

	/**
	 * Filter fluent_cart/global_admin_menu_more_items: a link to the screen in the top bar's "More" menu. FluentCart's desktop
	 * menu checks the item's permission, its mobile menu does not, so the item is added only for users who may see the screen.
	 *
	 * @param mixed $items Items by key.
	 * @return array
	 */
	public static function more_item( $items ) {
		$items = is_array( $items ) ? $items : array();

		if ( self::on() ) {
			$items['nashenski_couriers_report'] = array(
				'label'      => __( 'Couriers report', 'nashenski-commerce' ),
				'link'       => self::url(),
				'permission' => array( 'reports/view' ),
			);
		}

		return $items;
	}

	/**
	 * The local dates of the form, each a real "Y-m-d" date, else WooCommerce Analytics' default: this month so far.
	 * A start after the end gives the default for both.
	 *
	 * @return string[] Start and end, local "Y-m-d".
	 */
	public static function dates() {
		$today = current_time( 'Y-m-d' );
		$dates = array( substr( $today, 0, 8 ) . '01', $today );

		foreach ( array( 'nashenski_after', 'nashenski_before' ) as $at => $field ) {
			$value = isset( $_GET[ $field ] ) ? sanitize_text_field( wp_unslash( $_GET[ $field ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the dates shown.
			$date  = \DateTime::createFromFormat( '!Y-m-d', $value );

			if ( $date && $date->format( 'Y-m-d' ) === $value ) {
				$dates[ $at ] = $value;
			}
		}

		return $dates[0] > $dates[1] ? array( substr( $today, 0, 8 ) . '01', $today ) : $dates;
	}

	/**
	 * The numbers of a GMT range, as Analytics_Report::build() gives them, in FluentCart's shop currency; the courier rows are kept five minutes.
	 *
	 * @param string $after GMT, inclusive.
	 * @param string $until GMT, exclusive.
	 * @return array
	 */
	public static function report( $after, $until ) {
		$currency = (string) Helper::shopConfig( 'currency' );
		// The rows count cash and delivery in the shop currency only, so a currency change starts a new key.
		$key      = self::CACHE_PREFIX . md5( $after . '|' . $until . '|' . $currency );
		$couriers = get_transient( $key );

		if ( ! is_array( $couriers ) ) {
			$couriers = Shipping_Stats::summarize( Shipping_Stats::fluent_rows( $after, $until ) )['couriers'];
			set_transient( $key, $couriers, 5 * MINUTE_IN_SECONDS );
		}

		// The carts table holds both shops' carts, so these numbers are the WooCommerce report's too on a shop with both.
		return Analytics_Report::build( $couriers, Analytics_Report::carts( $after, $until ), $currency );
	}

	/**
	 * The screen: the date form, the totals, the table per courier, the carts and the note.
	 */
	public static function render() {
		if ( ! self::on() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		list( $start, $end ) = self::dates();

		echo '<div class="wrap"><h1>' . esc_html__( 'Couriers report', 'nashenski-commerce' ) . '</h1>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><p>';
		echo '<label for="nashenski-report-after">' . esc_html__( 'Start date', 'nashenski-commerce' ) . '</label> <input type="date" id="nashenski-report-after" name="nashenski_after" value="' . esc_attr( $start ) . '"> ';
		echo '<label for="nashenski-report-before">' . esc_html__( 'End date', 'nashenski-commerce' ) . '</label> <input type="date" id="nashenski-report-before" name="nashenski_before" value="' . esc_attr( $end ) . '"> ';
		echo '<input type="submit" class="button" value="' . esc_attr__( 'Show', 'nashenski-commerce' ) . '"></p></form>';

		$range = Analytics_Report::gmt_range( $start, $end );

		if ( ! $range ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Pick a period of one year or less.', 'nashenski-commerce' ) . '</p></div></div>';
			return;
		}

		$report = self::report( $range[0], $range[1] );
		$totals = $report['totals'];

		self::tiles(
			array(
				__( 'Courier orders', 'nashenski-commerce' ) => number_format_i18n( $totals['orders'] ),
				__( 'Waybills made', 'nashenski-commerce' ) => number_format_i18n( $totals['waybills'] ),
				__( 'Delivered', 'nashenski-commerce' )   => number_format_i18n( $totals['delivered'] ),
				__( 'Came back', 'nashenski-commerce' )   => number_format_i18n( $totals['back'] ),
				__( 'Return rate', 'nashenski-commerce' ) => $totals['display']['return_rate'],
				__( 'Collected on delivery', 'nashenski-commerce' ) => $totals['display']['cod'],
				__( 'Delivery charged', 'nashenski-commerce' ) => $totals['display']['cost'],
			)
		);

		echo '<h2>' . esc_html__( 'By courier', 'nashenski-commerce' ) . '</h2><table class="widefat striped"><thead><tr>';

		foreach ( array( __( 'Courier', 'nashenski-commerce' ), __( 'Courier orders', 'nashenski-commerce' ), __( 'Waybills made', 'nashenski-commerce' ), __( 'Delivered', 'nashenski-commerce' ), __( 'Came back', 'nashenski-commerce' ), __( 'Return rate', 'nashenski-commerce' ), __( 'Collected on delivery', 'nashenski-commerce' ), __( 'Delivery charged', 'nashenski-commerce' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $report['couriers'] as $row ) {
			$cells = array( $row['courier'], number_format_i18n( $row['orders'] ), number_format_i18n( $row['waybills'] ), number_format_i18n( $row['delivered'] ), number_format_i18n( $row['back'] ), $row['display']['return_rate'], $row['display']['cod'], $row['display']['cost'] );
			echo '<tr><td>' . implode( '</td><td>', array_map( 'esc_html', $cells ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every cell is escaped.
		}

		if ( ! $report['couriers'] ) {
			echo '<tr><td colspan="8">' . esc_html__( 'No courier orders in this period.', 'nashenski-commerce' ) . '</td></tr>';
		}

		echo '</tbody></table>';

		if ( $report['carts'] ) {
			echo '<h2>' . esc_html__( 'Abandoned carts', 'nashenski-commerce' ) . '</h2>';
			self::tiles(
				array(
					__( 'Carts saved', 'nashenski-commerce' )        => number_format_i18n( $report['carts']['saved'] ),
					__( 'Carts brought back', 'nashenski-commerce' ) => number_format_i18n( $report['carts']['recovered'] ),
					__( 'Value brought back', 'nashenski-commerce' ) => $report['carts']['display']['recovered_value'],
				)
			);
		}

		echo '<p class="description">' . esc_html__( 'Delivered and returned parcels are known for Econt, Speedy and BOX NOW with their login.', 'nashenski-commerce' ) . '</p></div>';
	}

	/**
	 * Prints a row of number tiles, the base styles' tiles without a link.
	 *
	 * @param string[] $tiles Value by label.
	 */
	private static function tiles( $tiles ) {
		echo '<div class="nashenski-tiles">';

		foreach ( $tiles as $label => $value ) {
			echo '<div class="nashenski-tile"><span class="nashenski-tile__label">' . esc_html( $label ) . '</span><span class="nashenski-tile__number">' . esc_html( $value ) . '</span></div>';
		}

		echo '</div>';
	}
}
