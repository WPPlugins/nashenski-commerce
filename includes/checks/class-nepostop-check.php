<?php
/**
 * NepoStop customer check: the share of parcels a phone number left undelivered.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Asks NepoStop about a phone number. A share of undelivered parcels at or above the percentage
 * set in Customer checks is a report. The order screen, the order list and checkout each test that
 * a little differently (kept as it was; see the phase 2 sheet).
 */
class Nepostop_Check extends Service {
	/**
	 * Order meta with the answer for a phone: this prefix plus md5 of the phone.
	 */
	private const SAVED_ANSWER = '_nashenski_check_nepostop_';

	/**
	 * Name the service.
	 */
	public function __construct() {
		$this->name_service( __( 'NepoStop', 'nashenski-commerce' ) );
	}

	/**
	 * The saved answer, or a fresh one (saved on the order) when none is saved or $force is set.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $force Ask again.
	 * @return array reports and result.
	 */
	public static function all_answers( $order, $force = false ) {
		$meta   = self::SAVED_ANSWER . md5( self::order_phone( $order ) );
		$answer = $order->get_meta( $meta );
		$answer = $answer ? $answer : \Nashenski\Upgrade\Upgrade::old_meta( $order, $meta );

		if ( $force || empty( $answer ) ) {
			$answer = self::ask( self::order_phone( $order ) );
			$order->update_meta_data( $meta, $answer );
			$order->save();
		}

		return array(
			'reports' => self::over_threshold( $answer ) ? array( self::report_text( $answer ) ) : array(),
			'result'  => $answer,
		);
	}

	/**
	 * Report texts from the saved answer only; here the number must also be known to NepoStop.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function saved_answers( $order ) {
		$answer  = $order->get_meta( self::SAVED_ANSWER . md5( self::order_phone( $order ) ) );
		$answer  = $answer ? $answer : \Nashenski\Upgrade\Upgrade::old_meta( $order, self::SAVED_ANSWER . md5( self::order_phone( $order ) ) );
		$reports = array();

		if ( ! empty( $answer ) && ! empty( $answer['found'] ) && self::over_threshold( $answer ) ) {
			$reports[] = self::report_text( $answer );
		}

		return array( 'reports' => $reports );
	}

	/**
	 * Report texts for a phone typed at checkout; asks NepoStop every time. The share is compared
	 * with the setting as PHP compares them, without turning either into a number.
	 *
	 * @param string $phone Phone number.
	 * @return string[]
	 */
	public static function screen_checkout_phone( $phone ) {
		$answer = self::ask( $phone );

		if ( ! is_array( $answer ) || empty( $answer['found'] ) ) {
			return array();
		}

		$share = $answer['stats']['undelivered_percentage'] ?? null;

		return $share >= \Nashenski\Core\Settings::get( 'checks', 'nepostop_warn_level' ) ? array( self::report_text( $answer ) ) : array();
	}

	/**
	 * The verdict for the order's phone and, when NepoStop knows the number, its parcel counts.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function print_answers( $order ) {
		$answer = self::all_answers( $order )['result'];
		$known  = is_array( $answer ) && isset( $answer['found'], $answer['stats']['undelivered_percentage'] );

		if ( self::over_threshold( $answer ) ) {
			$title = self::report_text( $answer );
		} elseif ( ! $known || ! $answer['found'] ) {
			$title = __( 'No records for this phone number.', 'nashenski-commerce' );
		} else {
			/* translators: %s: percentage of undelivered parcels */
			$title = sprintf( __( '%s%% of this customer\'s parcels went unclaimed. That is under your alert threshold.', 'nashenski-commerce' ), $answer['stats']['undelivered_percentage'] );
		}

		echo '<div class="order_data_column_container">';
		printf( '<h4>%s</h4>', esc_html( $title ) );

		if ( is_array( $answer ) && isset( $answer['found'], $answer['stats']['total'] ) ) {
			$stats = $answer['stats'];
			$lines = array(
				/* translators: %s: number of parcels */
				sprintf( __( 'All parcels: %s', 'nashenski-commerce' ), $stats['total'] ),
				/* translators: 1: number of parcels, 2: percentage */
				sprintf( __( 'Picked up: %1$s (%2$s%%)', 'nashenski-commerce' ), $stats['delivered'] ?? '', $stats['delivered_percentage'] ?? '' ),
				/* translators: 1: number of parcels, 2: percentage */
				sprintf( __( 'Not picked up: %1$s (%2$s%%)', 'nashenski-commerce' ), $stats['undelivered'] ?? '', $stats['undelivered_percentage'] ?? '' ),
			);

			echo wp_kses_post( wpautop( implode( '<br>', $lines ) ) );
		}

		echo '</div>';
	}

	/**
	 * The answer of NepoStop for a phone number, as the client returns it.
	 *
	 * @param string $phone Phone number.
	 * @return array|null
	 */
	private static function ask( $phone ) {
		$client = nashenski()->services()->get( Registry::NEPOSTOP_API );

		return $client->send_request( $client::PATH_CHECK, array( 'phone_number' => \Nashenski\Core\Text::phone( $phone ) ) );
	}

	/**
	 * Whether the answer has both keys and a share at or above the setting (as numbers). A number
	 * NepoStop does not know ("found": false) still counts when its share is high.
	 *
	 * @param mixed $answer Answer.
	 * @return bool
	 */
	private static function over_threshold( $answer ) {
		if ( ! is_array( $answer ) || ! isset( $answer['found'], $answer['stats']['undelivered_percentage'] ) ) {
			return false;
		}

		return (float) $answer['stats']['undelivered_percentage'] >= (float) \Nashenski\Core\Settings::get( 'checks', 'nepostop_warn_level' );
	}

	/**
	 * The report text for an answer.
	 *
	 * @param array $answer Answer.
	 * @return string
	 */
	private static function report_text( $answer ) {
		/* translators: %s: percentage of undelivered parcels */
		return sprintf( __( '%s%% of this customer\'s parcels went unclaimed.', 'nashenski-commerce' ), $answer['stats']['undelivered_percentage'] );
	}

	/**
	 * Phone of an order: shipping, else billing.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function order_phone( $order ) {
		$shipping = $order->get_shipping_phone();

		return $shipping ? $shipping : $order->get_billing_phone();
	}
}
