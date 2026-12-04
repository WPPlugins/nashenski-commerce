<?php
/**
 * Econt service policy.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Econt;

defined( 'ABSPATH' ) || exit;

/** Shopper display flags cannot waive merchant-configured shipment services. */
class Service_Policy {
	const OVERRIDES = '_nashenski_econt_service_overrides';

	/**
	 * Label fields the policy controls.
	 *
	 * @var array
	 */
	private static $fields = array( 'declaredValueAmount', 'declaredValueCurrency', 'payAfterAccept', 'payAfterTest' );

	/**
	 * Only server-side filter differences populate this session/order-only record.
	 *
	 * @param array $before    Label before the filters.
	 * @param array $after     Label after the filters.
	 * @param array $overrides Overrides found so far.
	 * @return array
	 */
	public static function capture_overrides( $before, $after, $overrides = array() ) {
		foreach ( self::$fields as $field ) {
			$old         = strpos( $field, 'declaredValue' ) === 0 ? ( $before['services'] ?? array() ) : $before;
			$new         = strpos( $field, 'declaredValue' ) === 0 ? ( $after['services'] ?? array() ) : $after;
			$old_present = array_key_exists( $field, $old );
			$new_present = array_key_exists( $field, $new );
			if ( $old_present !== $new_present || ( $old_present && $old[ $field ] !== $new[ $field ] ) ) {
				$overrides[ $field ] = array(
					'present' => $new_present,
					'value'   => $new[ $field ] ?? null,
				);
			}
		}
		return $overrides;
	}

	/**
	 * Puts the captured filter overrides back on the label.
	 *
	 * @param array $label     Label.
	 * @param array $overrides Overrides.
	 * @return array
	 */
	private static function apply_overrides( $label, $overrides ) {
		foreach ( self::$fields as $field ) {
			if ( ! isset( $overrides[ $field ] ) ) {
				continue; }
			if ( strpos( $field, 'declaredValue' ) === 0 ) {
				if ( $overrides[ $field ]['present'] ) {
					$label['services'][ $field ] = $overrides[ $field ]['value']; } else {
					unset( $label['services'][ $field ] ); }
			} elseif ( $overrides[ $field ]['present'] ) {
				$label[ $field ] = $overrides[ $field ]['value']; } else {
				unset( $label[ $field ] );
				}
		}
		return $label;
	}

	/**
	 * Office code without the officeID- prefix.
	 *
	 * @param mixed $value Office value.
	 * @return string
	 */
	private static function office_code( $value ) {
		return is_string( $value ) || is_int( $value ) ? preg_replace( '/^officeID-/', '', (string) $value ) : '';
	}

	/**
	 * The catalogue decides. The shopper's own APS flag is never used: without a readable catalogue no service is waived.
	 *
	 * @param mixed $container   Plugin container.
	 * @param mixed $office      Office the shopper chose.
	 * @param array $destination Country, state, city and postcode.
	 * @return bool
	 */
	public static function recipient_is_aps( $container, $office, $destination ) {
		$code = self::office_code( $office );
		if ( '' === $code ) {
			return false;
		}
		$country  = $destination['country'] ?? 'BG';
		$state    = $destination['state'] ?? '';
		$postcode = $destination['postcode'] ?? '';
		// A destination the shopper can make malformed never waives a service.
		if ( empty( $destination['city'] ) || ! is_string( $destination['city'] ) || ! is_string( $country ) || ! is_string( $state ) || ! is_string( $postcode ) ) {
			return false;
		}
		if ( ! Places::of( 'towns', $container ) || ! Places::of( 'offices', $container ) ) {
			return false;
		}
		$regions = Places::of( 'towns', $container )->regions( $country );
		$state   = $regions[ $state ] ?? $state;
		$cities  = Places::of( 'towns', $container )->towns_filtered( $destination['city'], $state, $country, $postcode );
		$key     = $cities['city_key'] ?? false;
		if ( false === $key || ! isset( $cities['cities'][ $key ]['id'] ) ) {
			return false;
		}
		$offices = Places::of( 'offices', $container )->offices( $cities['cities'][ $key ]['id'], $country );
		foreach ( $offices['offices'] ?? array() as $record ) {
			if ( isset( $record['code'] ) && ( is_string( $record['code'] ) || is_int( $record['code'] ) ) && (string) $record['code'] === $code ) {
				return is_scalar( $record['isAPS'] ?? false ) && \Nashenski\Store\Shop::yes( $record['isAPS'] ?? false );
			}
		}
		// A readable catalogue without this office never authorizes an exemption.
		return false;
	}

	/**
	 * Whether the label is sent from an automat.
	 *
	 * @param mixed $container Plugin container.
	 * @param array $label     Label.
	 * @return bool
	 */
	private static function sender_is_aps( $container, $label ) {
		$code = self::office_code( $label['senderOfficeCode'] ?? '' );
		if ( '' === $code || ! Places::of( 'offices', $container ) ) {
			return false;
		}
		$offices = Places::of( 'offices', $container )->office_choices( \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office_town' ) );
		return isset( $offices['aps'][ 'officeID-' . $code ] );
	}

	/**
	 * Repair old prepared labels using order data, without requiring a live cart.
	 *
	 * @param array                        $label     Label.
	 * @param \WC_Order                    $order     Order.
	 * @param mixed                        $container Plugin container.
	 * @param \WC_Order_Item_Shipping|null $shipping  Econt shipping item; found in the order when null.
	 * @param array                        $overrides Captured filter overrides.
	 * @return array
	 */
	public static function for_order( $label, $order, $container, $shipping = null, $overrides = array() ) {
		$country = $order->get_shipping_country();
		$state   = $order->get_shipping_state();
		$city    = $order->get_shipping_city();
		$code    = $order->get_shipping_postcode();

		$destination = array(
			'country'  => $country ? $country : $order->get_billing_country(),
			'state'    => $state ? $state : $order->get_billing_state(),
			'city'     => $city ? $city : $order->get_billing_city(),
			'postcode' => $code ? $code : $order->get_billing_postcode(),
		);
		if ( null === $shipping ) {
			foreach ( $order->get_items( 'shipping' ) as $item ) {
				// The method id, not Rates::ID: Rates is a WooCommerce shipping method, absent on FluentCart-only shops.
				if ( $item->get_method_id() === 'nashenski_econt' ) {
					$shipping = $item;
					break; }
			}
		}
		$is_aps = self::recipient_is_aps( $container, $label['receiverOfficeCode'] ?? '', $destination );
		if ( $is_aps || self::sender_is_aps( $container, $label ) ) {
			unset( $label['services']['declaredValueAmount'], $label['services']['declaredValueCurrency'] );
		} elseif ( 'cod' === $order->get_payment_method() && \Nashenski\Store\Shop::yes( \Nashenski\Core\Settings::get( 'courier_econt', 'insure' ) ) ) {
			if ( ! isset( $label['services']['declaredValueAmount'] ) ) {
				$amount = 0;
				$types  = apply_filters( 'nashenski_rate_basket_with_fees', true ) ? array( 'line_item', 'fee' ) : array( 'line_item' );
				foreach ( $order->get_items( $types ) as $item ) {
					$amount += (float) $item->get_total() + (float) $item->get_total_tax();
				}
				$label['services']['declaredValueAmount'] = \Nashenski\Store\Shop::decimal( $amount );
			}
			if ( ! isset( $label['services']['declaredValueCurrency'] ) ) {
				$label['services']['declaredValueCurrency'] = $order->get_currency();
			}
		}
		if ( $is_aps ) {
			unset( $label['payAfterAccept'], $label['payAfterTest'] );
			return self::apply_overrides( $label, $overrides );
		}
		if ( $shipping ) {
			$settings = get_option( 'woocommerce_nashenski_econt_' . $shipping->get_instance_id() . '_settings', array() );
			$test     = $settings['parcel_check'] ?? 'no';
			// Keep explicit staff/filter choices; restore fields omitted by an old cookie.
			if ( in_array( $test, array( 'review', 'test' ), true ) && ! array_key_exists( 'payAfterAccept', $label ) ) {
				$label['payAfterAccept'] = true;
			}
			if ( 'test' === $test && ! array_key_exists( 'payAfterTest', $label ) ) {
				$label['payAfterTest'] = true;
			}
		}
		return self::apply_overrides( $label, $overrides );
	}
}
