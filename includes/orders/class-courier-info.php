<?php
/**
 * Courier info.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Orders;

use Nashenski\Checkout\Pickers;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * One read-only line under the shipping address of the order screen: the courier, the delivery type
 * and, when the checkout saved it, the chosen office, locker or address. Orders without a courier get
 * no line.
 */
class Courier_Info {
	/**
	 * Shipping line meta only the plugin reads, under its own names: hidden on every line. The courier
	 * fee (Fee::FEE_META) stays: it shows as the readable "Delivery" line.
	 */
	const HIDDEN_ITEM_META = array( '_nashenski_delivery', '_nashenski_pickup', '_nashenski_fee_payer', '_nashenski_fee_basis', '_nashenski_fee_currency', 'nashenski_free_over', 'nashenski_free_upto', 'nashenski_free_left', 'nashenski_pending', 'nashenski_on_request' );

	/**
	 * Shipping line meta of the plugin's couriers under plain names (delivery_type is the 0.21 name):
	 * hidden only on the plugin's own lines, since other plugins may use the same names.
	 */
	const HIDDEN_LINE_META = array( 'validated', 'errors', 'price_source', 'address_missing', 'free_shipping', 'delivery_type' );

	/**
	 * Constructor.
	 */
	public function __construct() {
		// An admin-only hook of WooCommerce's order data box: nothing reaches the customer.
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'render' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_item_meta' ) );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( __CLASS__, 'hide_line_meta' ), 10, 2 );
	}

	/**
	 * Keeps the plugin's own shipping line meta out of the order items, in view and in edit.
	 *
	 * @param array $hidden Meta keys WooCommerce hides.
	 * @return array
	 */
	public static function hide_item_meta( $hidden ) {
		return array_merge( (array) $hidden, self::HIDDEN_ITEM_META );
	}

	/**
	 * Keeps the plain-named meta of a plugin courier's shipping line out of its shown meta.
	 *
	 * @param array  $meta Formatted meta rows (objects with key).
	 * @param object $item Order item.
	 * @return array
	 */
	public static function hide_line_meta( $meta, $item ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_method_id' ) || ! isset( \Nashenski\Courier\Waybills::SAVED_LABEL_META[ (string) $item->get_method_id() ] ) ) {
			return $meta;
		}

		return array_filter( (array) $meta, fn( $row ) => ! in_array( $row->key ?? '', self::HIDDEN_LINE_META, true ) );
	}

	/**
	 * Courier slug and name, delivery type and place of an order, or an empty array when no shipping line is a courier.
	 *
	 * @param \WC_Order|Fluent_Order $order Order of either shop.
	 */
	public static function summary( $order ) {
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$courier = Pickers::courier_of( $item->get_method_id() );

			if ( ! $courier ) {
				continue;
			}

			// BOX NOW only has lockers and keeps no delivery type on the line.
			$type  = 'boxnow' === $courier ? 'apm' : (string) $item->get_meta( '_nashenski_delivery' );
			$types = array(
				'office'  => __( 'To an office', 'nashenski-commerce' ),
				'automat' => __( 'To a parcel locker', 'nashenski-commerce' ),
				'locker'  => __( 'To a parcel locker', 'nashenski-commerce' ),
				'apm'     => __( 'To a parcel locker', 'nashenski-commerce' ),
				'address' => __( 'To an address', 'nashenski-commerce' ),
			);
			$names = \Nashenski\Core\Lists::couriers();

			return array(
				'slug'    => $courier,
				'courier' => $names[ $courier ],
				'type'    => $types[ $type ] ?? '',
				'place'   => Pickers::describe_choice( $item->get_meta( '_nashenski_pickup' ), $type ),
			);
		}

		return array();
	}

	/**
	 * The line's HTML: the courier's logo (its name without one), then the delivery type and the place.
	 *
	 * @param \WC_Order|Fluent_Order $order Order of either shop.
	 * @return string Empty when the order has no courier.
	 */
	public static function line( $order ) {
		$info = self::summary( $order );

		if ( ! $info ) {
			return '';
		}

		$logos = \Nashenski\Checkout\Courier_Logos::get_logos();
		$mark  = isset( $logos[ $info['slug'] ] )
			? sprintf( '<img src="%1$s" alt="%2$s">', esc_url( $logos[ $info['slug'] ] ), esc_attr( $info['courier'] ) )
			: '<strong>' . esc_html( $info['courier'] ) . '</strong>';

		return '<p class="nashenski-courier-line">' . wp_kses_post( $mark ) . ' ' . esc_html( implode( ': ', array_filter( array( $info['type'], $info['place'] ) ) ) ) . '</p>';
	}

	/**
	 * Prints the line under the shipping address of WooCommerce's order screen.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function render( $order ) {
		if ( $order instanceof \WC_Order ) {
			echo wp_kses_post( self::line( $order ) );
		}
	}

	/**
	 * Hooks FluentCart's order page (FluentCart active: with or without WooCommerce). Its widgets come through
	 * FluentCart's REST API, so there is no is_admin() test here; widget() asks for the right to see orders.
	 */
	public static function start_fluent() {
		add_filter( 'fluent_cart/widgets/single_order_page', array( __CLASS__, 'widget' ), 10, 2 );
		add_action( 'fluent_cart/loading_app', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Action fluent_cart/loading_app: the order styles that size the courier's logo, the file the WooCommerce
	 * order screen loads.
	 */
	public static function assets() {
		wp_enqueue_style( 'nashenski-orders', nashenski()->base_url() . 'assets/css/orders.css', array( 'nashenski-admin-base' ), \Nashenski\Core\Commerce::RELEASE );
	}

	/**
	 * Filter fluent_cart/widgets/single_order_page: the line in a "Delivery" box of the side column.
	 *
	 * @param mixed $widgets Widgets.
	 * @param mixed $data    Page data, FluentCart's order under "order".
	 * @return array
	 */
	public static function widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$line    = Orders::may_view_fluent() && is_object( $model ) && (int) $model->id ? self::line( new Fluent_Order( $model ) ) : '';

		if ( '' !== $line ) {
			$widgets[] = array(
				'type'    => 'html',
				'title'   => __( 'Delivery', 'nashenski-commerce' ),
				'content' => $line,
			);
		}

		return $widgets;
	}
}
