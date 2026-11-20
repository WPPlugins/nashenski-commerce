<?php
/**
 * Connectix customer check: how likely a parcel is to stay unclaimed.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

use Nashenski\Core\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Asks Connectix about a phone number. The answer is a level (no_info to ultra_high); a level at or
 * above the one set in Customer checks is a report.
 */
class Connectix_Check extends Service {
	/**
	 * Order meta with the answer for a phone: this prefix plus md5 of the phone.
	 */
	private const SAVED_ANSWER = '_nashenski_check_connectix_';

	/**
	 * Name the service.
	 */
	public function __construct() {
		$this->name_service( __( 'Connectix', 'nashenski-commerce' ) );
	}

	/**
	 * The saved answer, or a fresh one (saved on the order) when none is saved or $force is set.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $force Ask again.
	 * @return array reports, levels, result and, when the answer is not a level, error.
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

		$outcome = array(
			'reports' => self::texts_for( $answer ),
			'levels'  => Connectix_Api::risk_levels(),
			'result'  => $answer,
		);

		if ( null === self::level_of( $answer ) ) {
			/* translators: %s: error message */
			$outcome['error'] = sprintf( __( 'Check failed: %s', 'nashenski-commerce' ), self::failure_text( $answer ) );
		}

		return $outcome;
	}

	/**
	 * Report texts from the saved answer only.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function saved_answers( $order ) {
		$answer = $order->get_meta( self::SAVED_ANSWER . md5( self::order_phone( $order ) ) );

		return array( 'reports' => self::texts_for( $answer ? $answer : \Nashenski\Upgrade\Upgrade::old_meta( $order, self::SAVED_ANSWER . md5( self::order_phone( $order ) ) ) ) );
	}

	/**
	 * Report texts for a phone typed at checkout; asks Connectix every time.
	 *
	 * @param string $phone Phone number.
	 * @return string[]
	 */
	public static function screen_checkout_phone( $phone ) {
		return self::texts_for( self::ask( $phone ) );
	}

	/**
	 * The level Connectix gave (shown below the threshold too), or the error.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function print_answers( $order ) {
		$outcome = self::all_answers( $order );
		$level   = self::level_of( $outcome['result'] );
		$title   = null === $level ? $outcome['error'] : self::level_text( $level );

		printf( '<div class="order_data_column_container"><h4>%s</h4></div>', esc_html( $title ) );
	}

	/**
	 * The answer of Connectix for a phone number, as the client returns it.
	 *
	 * @param string $phone Phone number, as typed.
	 * @return mixed
	 */
	private static function ask( $phone ) {
		$client = nashenski()->services()->get( Registry::CONNECTIX_API );

		return $client->send_request( $client::PATH_CHECK, array( 'phone' => $phone ) );
	}

	/**
	 * One report text when the answer is a level at or above the warning level, else none.
	 *
	 * @param mixed $answer Answer.
	 * @return string[]
	 */
	private static function texts_for( $answer ) {
		$level   = self::level_of( $answer );
		$warning = self::level_of( \Nashenski\Core\Settings::get( 'checks', 'connectix_warn_level' ) );

		if ( null === $level || null === $warning || $level['rank'] < $warning['rank'] ) {
			return array();
		}

		return array( self::level_text( $level ) );
	}

	/**
	 * The level for a level key, with its rank (0 for no_info), or null when it is not one.
	 *
	 * @param mixed $key Level key.
	 * @return array|null
	 */
	private static function level_of( $key ) {
		foreach ( Connectix_Api::risk_levels() as $rank => $level ) {
			if ( $level['key'] === $key ) {
				return $level + array( 'rank' => $rank );
			}
		}

		return null;
	}

	/**
	 * The report text of a level.
	 *
	 * @param array $level Level.
	 * @return string
	 */
	private static function level_text( $level ) {
		/* translators: %s: level of probability, such as Likely */
		return sprintf( __( 'Will the parcel stay unclaimed? %s', 'nashenski-commerce' ), $level['label'] );
	}

	/**
	 * What went wrong: the message Connectix sent, the text it sent, or a generic line.
	 *
	 * @param mixed $answer Answer that is not a level.
	 * @return string
	 */
	private static function failure_text( $answer ) {
		$said = is_array( $answer ) && isset( $answer['message'] ) ? $answer['message'] : $answer;

		if ( is_string( $said ) && '' !== trim( $said ) ) {
			return $said;
		}

		return __( 'Connectix did not answer. Check the token and the connection mode in Customer checks.', 'nashenski-commerce' );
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
