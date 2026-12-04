<?php
/**
 * The Waybills screen of FluentCart and the tiles on its dashboard.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce's orders list has a waybill column, a documents column, a "New waybill" link and four tiles with a
 * filter. FluentCart's orders list has no place for a column, a cell or a bulk action, so the same things are
 * on a screen of our own under the FluentCart menu: its orders that ship with one of our couriers, each with
 * the waybill cell (Views waybill-column, which makes the label from the row) and the document chips, the
 * tiles above it, a tile filtering the rows as on WooCommerce. The tiles are also a widget on FluentCart's
 * dashboard. Everything asks for FluentCart's right to see orders; the label request asks for the right to
 * change them (List_Waybills).
 */
class Fluent_Waybill_List {

	/**
	 * Slug of the screen.
	 */
	const SLUG = 'nashenski-waybills';

	/**
	 * Orders on a page.
	 */
	const PER_PAGE = 20;

	/**
	 * Hook suffix of the screen, set when the menu is added.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks the menu, the screen's scripts, the dashboard widget and the label request (WooCommerce's
	 * Admin_Requests registers the same one; the same callback is hooked once).
	 */
	public static function start() {
		// FluentCart fires it right after its own menu, so the parent item exists.
		add_action( 'fluent_cart/admin_submenu_added', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 );
		add_filter( 'fluent_cart/widgets/dashboard_stats_widget', array( __CLASS__, 'widget' ) );
		add_action( 'wp_ajax_nashenski_orders_create_waybill', array( List_Waybills::class, 'handle_list_create' ) );

		if ( is_admin() ) {
			// A label made from the screen or from the order page moves the tiles at once, as on WooCommerce.
			add_action( 'nashenski_waybill_created', array( Shipping_Stats::class, 'forget' ) );
		}
	}

	/**
	 * Whether the screen and the tiles are on: a courier is on and the user may see FluentCart's orders.
	 *
	 * @return bool
	 */
	private static function on() {
		return Settings::any_courier() && Orders::may_view_fluent();
	}

	/**
	 * Address of the screen, or of the screen kept to one tile.
	 *
	 * @return string
	 */
	public static function url() {
		return add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );
	}

	/**
	 * Adds "Waybills" under the FluentCart menu. The menu asks what FluentCart's own does (an administrator, or with
	 * FluentCart Pro a store manager); the page asks for the right to see orders too.
	 */
	public static function add_menu() {
		if ( ! self::on() ) {
			return;
		}

		$capability = current_user_can( 'manage_options' ) ? 'manage_options' : 'fluent_cart_admin';
		$title      = __( 'Waybills', 'nashenski-commerce' );
		self::$hook = (string) add_submenu_page( 'fluent-cart', $title, $title, $capability, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Action admin_enqueue_scripts (after the plugin registered its base styles): the styles of the tiles, the pills and the
	 * chips, and the script behind "New waybill", on this screen only.
	 *
	 * @param string $hook Hook suffix of the admin page.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || self::$hook !== $hook ) {
			return;
		}

		$assets = nashenski()->base_url() . 'assets/';

		wp_enqueue_style( 'nashenski-orders', $assets . 'css/orders.css', array( 'nashenski-admin-base' ), Commerce::RELEASE );
		wp_enqueue_script( 'nashenski-orders-tools', $assets . 'js/orders-tools.js', array( 'jquery' ), Commerce::RELEASE, true );
	}

	/**
	 * Filter fluent_cart/widgets/dashboard_stats_widget: the four tiles on FluentCart's dashboard, each a link to the screen.
	 * FluentCart draws the HTML with innerHTML, so the tiles are plain links. FluentCart's widget route lets "customers/view"
	 * alone load this slot, so the tiles ask for the right to see orders.
	 *
	 * @param mixed $widgets Widgets.
	 * @return array
	 */
	public static function widget( $widgets ) {
		$widgets = is_array( $widgets ) ? $widgets : array();

		if ( ! self::on() ) {
			return $widgets;
		}

		ob_start();
		Shipping_Stats::print_fluent_tiles( self::url() );

		$widgets[] = array(
			'type'    => 'html',
			'title'   => __( 'Shipping in the last 30 days', 'nashenski-commerce' ),
			'content' => (string) ob_get_clean(),
		);

		return $widgets;
	}

	/**
	 * The orders of the screen: FluentCart's orders of our carriers, kept to the ids of the tile and to the number searched for.
	 *
	 * @param int[]|null $ids    Ids of the tile, null for all.
	 * @param string     $search Order number, with or without the #.
	 * @return \FluentCart\Framework\Database\Orm\Builder
	 */
	private static function query( $ids, $search ) {
		$query = Order::query()->where( 'config', 'like', Shipping_Stats::FLUENT_CARRIER_LIKE );

		if ( null !== $ids ) {
			$query->whereIn( 'id', $ids );
		}

		if ( '' !== $search ) {
			// FluentCart numbers its orders by id; anything else finds nothing (id 0).
			$query->where( 'id', absint( ltrim( $search, '#' ) ) );
		}

		return $query;
	}

	/**
	 * The screen: the tiles, a search by order number and a page of the orders, newest first.
	 */
	public static function render() {
		if ( ! self::on() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$search = isset( $_GET['nashenski_order'] ) ? sanitize_text_field( wp_unslash( $_GET['nashenski_order'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks what to show.
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks what to show.
		$ids    = Shipping_Stats::fluent_filtered_ids();
		$total  = (int) self::query( $ids, $search )->count();
		$models = self::query( $ids, $search )->orderBy( 'id', 'DESC' )->offset( ( $paged - 1 ) * self::PER_PAGE )->limit( self::PER_PAGE )->get();

		echo '<div class="wrap"><h1>' . esc_html__( 'Waybills', 'nashenski-commerce' ) . '</h1>';

		Shipping_Stats::print_fluent_tiles( remove_query_arg( array( Shipping_Stats::FILTER_ARG, '_nashenski_tile', 'paged' ) ) );

		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><p class="search-box"><label class="screen-reader-text" for="nashenski-waybills-search">' . esc_html__( 'Search by order number', 'nashenski-commerce' ) . '</label><input type="search" id="nashenski-waybills-search" name="nashenski_order" value="' . esc_attr( $search ) . '"> <input type="submit" class="button" value="' . esc_attr__( 'Search', 'nashenski-commerce' ) . '"></p></form>';

		echo '<table class="widefat striped"><thead><tr>';

		foreach ( array( _x( 'Order', 'a store order', 'nashenski-commerce' ), __( 'Customer', 'nashenski-commerce' ), __( 'Date', 'nashenski-commerce' ), __( 'Total', 'nashenski-commerce' ), __( 'Status', 'nashenski-commerce' ), __( 'Waybill', 'nashenski-commerce' ), __( 'Order documents', 'nashenski-commerce' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $models as $model ) {
			self::row( new Fluent_Order( $model ) );
		}

		if ( ! count( $models ) ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No orders with a courier found.', 'nashenski-commerce' ) . '</td></tr>';
		}

		echo '</tbody></table>';

		if ( $total > self::PER_PAGE ) {
			echo '<p class="nashenski-waybills__pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => (int) ceil( $total / self::PER_PAGE ),
					)
				)
			) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * One row: the order's number (a link to its page), customer, date, total, status, waybill cell and document chips.
	 *
	 * @param Fluent_Order $order Order.
	 */
	private static function row( $order ) {
		$id      = (int) $order->model()->id;
		$made    = $order->get_date_created();
		$columns = array(
			$order->get_formatted_billing_full_name(),
			$made ? $made->date_i18n( Shop::date_time_format() ) : '',
			Shop::price( (float) $order->get_total(), $order->get_currency() ),
			Status::getOrderStatusLabel( $order->get_status() ),
		);

		echo '<tr><td><a href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/orders/' . $id . '/view' ) ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';

		foreach ( $columns as $cell ) {
			echo '<td>' . esc_html( $cell ) . '</td>';
		}

		foreach ( array( 'order_label', 'order_docs' ) as $column ) {
			echo '<td>';
			List_Columns::print_list_column( $column, $order );
			echo '</td>';
		}

		echo '</tr>';
	}
}
