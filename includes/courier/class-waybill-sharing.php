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
 * subclass that says what to send. The labels of WooCommerce and FluentCart orders both come
 * through `nashenski_waybill_created`, so one listener serves both shops.
 */
abstract class Waybill_Sharing {
	/**
	 * Starts the services that are turned on in Customer checks. Runs on wp_loaded, once per request:
	 * from Settings\Screens with WooCommerce, from Core\Commerce::boot_fluent() without it.
	 */
	public static function start() {
		if ( 'yes' === \Nashenski\Core\Settings::get( 'checks', 'connectix_share_waybills' ) ) {
			new \Nashenski\Checks\Connectix_Sharing();
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'checks', 'nepostop_share_waybills' ) ) {
			new \Nashenski\Checks\Nepostop_Sharing();
		}
	}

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
	 * @param array                                        $data    Label reply.
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order|null $order Order.
	 * @param string                                       $courier Courier of the label.
	 */
	public static function share_econt_waybill( $data, $order = null, $courier = 'econt' ) {
		if ( 'econt' === $courier ) {
			static::share( $data['label']['shipmentNumber'] ?? '', $order );
		}
	}

	/**
	 * A new Speedy label: its waybill is the shipment id. Another courier's label shares nothing.
	 *
	 * @param array                                        $data    Label reply.
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order|null $order Order.
	 * @param string                                       $courier Courier of the label.
	 */
	public static function share_speedy_waybill( $data, $order = null, $courier = 'speedy' ) {
		if ( 'speedy' === $courier ) {
			static::share( $data['shipmentStatus']['id'] ?? '', $order );
		}
	}

	/**
	 * Sends the waybill; a failed label has none, and then nothing is sent.
	 *
	 * @param string                                       $waybill Waybill number, empty for a failed label.
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order|null $order Order.
	 */
	abstract protected static function share( $waybill, $order );
}
