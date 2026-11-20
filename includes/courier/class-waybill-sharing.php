<?php
/**
 * Hands the waybill number of a new Econt or Speedy label to a service.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * Listens for new Econt and Speedy labels and passes the waybill number on. Each service is a
 * subclass that says what to send.
 */
abstract class Waybill_Sharing {
	/**
	 * Listen for new labels, after the label is saved (priority 20).
	 */
	public function __construct() {
		add_action( 'nashenski_waybill_created', array( static::class, 'share_econt_waybill' ), 20, 3 );
		add_action( 'nashenski_waybill_created', array( static::class, 'share_speedy_waybill' ), 20, 3 );
	}

	/**
	 * A new Econt label: its waybill is the shipment number. Another courier's label shares nothing.
	 *
	 * @param array          $data    Label reply.
	 * @param \WC_Order|null $order   Order.
	 * @param string         $courier Courier of the label.
	 */
	public static function share_econt_waybill( $data, $order = null, $courier = 'econt' ) {
		if ( 'econt' === $courier ) {
			static::share( $data['label']['shipmentNumber'] ?? '', $order );
		}
	}

	/**
	 * A new Speedy label: its waybill is the shipment id. Another courier's label shares nothing.
	 *
	 * @param array          $data    Label reply.
	 * @param \WC_Order|null $order   Order.
	 * @param string         $courier Courier of the label.
	 */
	public static function share_speedy_waybill( $data, $order = null, $courier = 'speedy' ) {
		if ( 'speedy' === $courier ) {
			static::share( $data['shipmentStatus']['id'] ?? '', $order );
		}
	}

	/**
	 * Sends the waybill; a failed label has none, and then nothing is sent.
	 *
	 * @param string         $waybill Waybill number, empty for a failed label.
	 * @param \WC_Order|null $order   Order.
	 */
	abstract protected static function share( $waybill, $order );
}
