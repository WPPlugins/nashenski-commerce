<?php
/**
 * A cancelled order keeps its waybill at the courier: WooCommerce cancels the order, the courier
 * does not know. This leaves a note on the order so the shop cancels the waybill too.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Courier\Automation;
use Nashenski\Courier\Waybills;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks WooCommerce's own cancel step.
 */
class Cancel_Note {

	/**
	 * Hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'note' ), 20, 2 );
	}

	/**
	 * The waybill numbers that are still live, from Waybills::waybill() data.
	 *
	 * @param array  $waybill Waybill data: number, or items (BOX NOW parcels).
	 * @param string $state   Shipment state: delivered, returned or "".
	 * @return string[]
	 */
	public static function live_numbers( $waybill, $state ) {
		if ( '' !== (string) $state ) {
			return array();
		}
		$numbers = isset( $waybill['number'] ) ? array( $waybill['number'] ) : array_column( (array) ( $waybill['items'] ?? array() ), 'number' );

		return array_values( array_filter( array_map( 'strval', $numbers ), 'strlen' ) );
	}

	/**
	 * Adds the private note when the cancelled order has a waybill that was not delivered or returned.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    Order.
	 */
	public static function note( $order_id, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$waybill = Waybills::waybill( $order->get_id() );
		$numbers = self::live_numbers( $waybill, (string) $order->get_meta( Automation::STATE_META ) );
		if ( ! $numbers ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: courier name, 2: waybill number or numbers. */
				__( 'The order is cancelled, but the %1$s waybill %2$s is still active at the courier. Cancel it in the waybill box if the parcel should not go.', 'nashenski-commerce' ),
				$waybill['courier'] ?? __( 'courier', 'nashenski-commerce' ),
				implode( ', ', $numbers )
			)
		);
	}
}
