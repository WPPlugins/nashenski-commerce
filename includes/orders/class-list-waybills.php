<?php
/**
 * "Generate label" from the orders list (AJAX).
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Settings\Screens;
use Nashenski\Store\Orders;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the waybill of an order from its list row and sends back the new cell.
 */
class List_Waybills {
	/**
	 * Answers nashenski_orders_create_waybill: { html } on success, else an error
	 * with a message for the cell.
	 */
	public static function handle_list_create() {
		$nonce = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'nashenski_waybill' ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload it and try again.', 'nashenski-commerce' ) ) );
		}

		// A FluentCart order (fc-{id}) needs FluentCart's right to change an order, as the label box does; Waybill_Box::fluent_may() reads label requests of the courier actions only.
		$may = Orders::is_fluent( \Nashenski\Core\Request::label( 'waybill_order' ) )
			? Shops::has_fluent() && \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'orders/manage_statuses' )
			: current_user_can( 'manage_woocommerce' );

		if ( ! $may ) {
			wp_send_json_error( array( 'message' => __( 'Your account may not make waybills.', 'nashenski-commerce' ) ) );
		}

		$order    = \Nashenski\Core\Request::label_order();
		$couriers = array(
			'nashenski_speedy' => \Nashenski\Courier\Speedy\Waybill::class,
			'nashenski_econt'  => \Nashenski\Courier\Econt\Waybill::class,
			'nashenski_boxnow' => \Nashenski\Courier\Boxnow\Waybill::class,
			'nashenski_pigeon' => \Nashenski\Courier\Pigeon\Waybill::class,
		);
		$method   = \Nashenski\Core\Request::label( 'method' );
		$courier  = is_string( $method ) ? ( $couriers[ $method ] ?? '' ) : '';
		$result   = $courier ? call_user_func( array( $courier, 'create_waybill_on_order' ), $order->get_id() ) : null;
		$label    = \Nashenski\Courier\Waybills::waybill( $order->get_id() );

		if ( empty( $label['number'] ) && empty( $label['items'] ) ) {
			$message = is_array( $result ) && ! empty( $result['message'] ) ? wp_strip_all_tags( $result['message'] ) : __( 'No label was made. Open the order and make the label in the courier box.', 'nashenski-commerce' );

			wp_send_json_error( array( 'message' => $message ) );
		}

		// The list script reads html; this reply has no success key.
		wp_send_json( array( 'html' => self::cell( $label, $order ) ) );
	}

	/**
	 * The new waybill cell.
	 *
	 * @param array                                   $label Label data.
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return string
	 */
	private static function cell( $label, $order ) {
		ob_start();
		Screens::print_part( 'waybill-column', array_combine( array( 'data', 'order' ), array( $label, $order ) ) );

		return (string) ob_get_clean();
	}
}
