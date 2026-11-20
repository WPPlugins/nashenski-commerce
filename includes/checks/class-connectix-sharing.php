<?php
/**
 * Waybill numbers to Connectix tracking.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the waybill of every new Econt and Speedy label to Connectix (option "tracking" in
 * Customer checks). The reply is not read; a failure is not retried.
 */
class Connectix_Sharing extends \Nashenski\Courier\Waybill_Sharing {
	/**
	 * Sends one waybill. The client registers this site with Connectix first when it has no
	 * integration token yet; without one nothing is sent.
	 *
	 * @param string $tracking_code Waybill number.
	 */
	public static function share_waybill( $tracking_code ) {
		$client      = nashenski()->services()->get( Registry::CONNECTIX_API );
		$integration = $client->integration_token();

		if ( empty( $integration ) ) {
			return;
		}

		$client->send_request( add_query_arg( 'integration', $integration, $client::PATH_TRACKING ), array( 'trackingNumber' => $tracking_code ) );
	}

	/**
	 * Sends the waybill when the label has one.
	 *
	 * @param string         $waybill Waybill number.
	 * @param \WC_Order|null $order   Order (not used).
	 */
	protected static function share( $waybill, $order ) {
		if ( ! empty( $waybill ) ) {
			self::share_waybill( $waybill );
		}
	}
}
