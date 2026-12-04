<?php
/**
 * Waybill numbers and shopper phones to NepoStop.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Shares the waybill and the shopper's phone of every new Econt and Speedy label with NepoStop
 * (option "upload labels"), so its data about refused parcels grows. Nothing else is sent.
 */
class Nepostop_Sharing extends \Nashenski\Courier\Waybill_Sharing {
	/**
	 * Sends one waybill with its phone number, in the ten-digit form NepoStop reads.
	 *
	 * @param string $tracking_code Waybill number.
	 * @param string $phone         Shopper phone.
	 */
	public static function share_waybill( $tracking_code, $phone ) {
		$client = nashenski()->services()->get( Registry::NEPOSTOP_API );

		$client->send_request(
			$client::PATH_SHARE,
			array(
				'shipping_number' => $tracking_code,
				'phone_number'    => \Nashenski\Core\Text::phone( $phone ),
			)
		);
	}

	/**
	 * Sends the waybill with the shipping phone, else the billing phone; without both a waybill and
	 * a phone nothing is sent.
	 *
	 * @param string                                       $waybill Waybill number.
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order|null $order Order.
	 */
	protected static function share( $waybill, $order ) {
		if ( empty( $waybill ) || ! $order ) {
			return;
		}

		$phone = $order->get_shipping_phone();
		$phone = $phone ? $phone : $order->get_billing_phone();

		if ( ! empty( $phone ) ) {
			self::share_waybill( $waybill, $phone );
		}
	}
}
