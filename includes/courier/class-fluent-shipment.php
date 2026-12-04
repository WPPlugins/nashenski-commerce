<?php
/**
 * FluentCart's shipment of an order, kept in step with our label.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use FluentCart\App\Models\Shipment;
use FluentCart\App\Services\ShipmentService;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Our label meta stays the one truth (the box, the lock, the steps and the hourly check read it); FluentCart's
 * shipment is a mirror, so its order screen, its shipping status and its shipment email follow the label.
 * The row is made with ShipmentService::createShipment(), which also marks the units shipped, sets the
 * order's shipping status and sends FluentCart's shipment email. Our carrier buys and voids nothing at
 * FluentCart (no makeShipmentFromShipmentInstance()), so the row only records the waybill. A mirror that
 * fails is logged and never undoes or hides a label.
 */
class Fluent_Shipment {

	/**
	 * Action nashenski_fluent_order_saved: after the tracking meta of the order's courier changed, its
	 * shipment is made (a new waybill), removed (the waybill was cancelled) or moved on (new tracking rows
	 * or the hourly check's state).
	 *
	 * @param Fluent_Order $order  Order, as saved.
	 * @param array        $keys   Meta keys the save wrote.
	 * @param array        $before What those keys held before.
	 */
	public static function follow( $order, $keys, $before = array() ) {
		$model   = $order instanceof Fluent_Order ? $order->model() : null;
		$slug    = $model ? (string) ( ( (array) $model->config )['shipping_carrier'] ?? '' ) : '';
		$courier = (string) preg_replace( '/^nashenski_/', '', $slug );
		$meta    = Tracking_Steps::META[ $courier ] ?? null;

		if ( ! $meta || 'nashenski_' . $courier !== $slug || ! array_intersect( (array) $keys, array_filter( array( $meta[0], $meta[1], Automation::STATE_META ) ) ) ) {
			return;
		}

		try {
			self::mirror( $order, $courier, $meta[0], (array) $before );
		} catch ( \Throwable $problem ) {
			Shop::log( 'FluentCart shipment of order ' . $order->get_id() . ': ' . $problem->getMessage() );
		}
	}

	/**
	 * The work of follow().
	 *
	 * @param Fluent_Order $order    Order.
	 * @param string       $courier  Courier slug.
	 * @param string       $tracking The courier's tracking meta key.
	 * @param array        $before   What the saved keys held before.
	 */
	private static function mirror( $order, $courier, $tracking, $before ) {
		$model = $order->model();
		$slug  = 'nashenski_' . $courier;
		$row   = Shipment::query()->where( 'order_id', $model->id )->where( 'carrier_slug', $slug )->first();
		$now   = ! empty( $order->get_meta( $tracking ) );
		$then  = array_key_exists( $tracking, $before ) ? ! empty( $before[ $tracking ] ) : $now;

		if ( $then && ! $now ) {
			if ( $row ) {
				self::result_of( ShipmentService::deleteShipment( $row ), $order );
			}

			return;
		}

		$numbers = $now ? Automation::waybill( $order )[1] : array();

		if ( ! $numbers ) {
			return;
		}

		// Only a new waybill makes the row: one staff deleted in FluentCart stays deleted.
		if ( ! $then && ! $row ) {
			$row = self::result_of(
				ShipmentService::createShipment(
					$model,
					array(
						'items'           => array_map(
							fn( $item ) => array(
								'order_item_id' => $item['order_item_id'],
								'qty'           => $item['qty'],
							),
							ShipmentService::customerUnshippedItems( $model )
						),
						'carrier_slug'    => $slug,
						'tracking_number' => $numbers[0],
						'tracking_url'    => Automation::tracking_url( $courier, $numbers[0] ),
						// BOX NOW: the other parcels of the order.
						'notes'           => implode( ', ', array_slice( $numbers, 1 ) ),
						'notify_customer' => true,
					)
				),
				$order
			);
		}

		$state = $row ? self::state( $order, $courier, $numbers ) : null;

		if ( $state ) {
			self::result_of(
				ShipmentService::applyTrackingUpdate(
					$row,
					$state[0],
					array(
						'tracking_status'      => $state[1],
						'tracking_status_date' => gmdate( 'Y-m-d H:i:s' ),
					)
				),
				$order
			);
		}
	}

	/**
	 * FluentCart's shipment status of our steps, and the step's name: going back or returned is
	 * returned, delivered is delivered, any step after Created is in transit. Null while the parcel is
	 * only created.
	 *
	 * @param Fluent_Order $order   Order.
	 * @param string       $courier Courier slug.
	 * @param array        $numbers Waybill or parcel numbers.
	 * @return array|null array( status, step name ).
	 */
	private static function state( $order, $courier, $numbers ) {
		$steps = Tracking_Steps::for_waybill( $order, $courier, $numbers );
		$state = Tracking_Steps::state( $steps );

		if ( '' === $state && (int) ( $steps['reached'] ?? 0 ) < 1 ) {
			return null;
		}

		$name = empty( $steps['back'] ) ? (string) ( $steps['steps'][ $steps['current'] ]['label'] ?? '' ) : __( 'Going back', 'nashenski-commerce' );

		return array( '' === $state ? 'in_transit' : $state, $name );
	}

	/**
	 * What a FluentCart service returned, or null with the error logged.
	 *
	 * @param mixed        $result Result.
	 * @param Fluent_Order $order  Order.
	 * @return mixed
	 */
	private static function result_of( $result, $order ) {
		if ( is_wp_error( $result ) ) {
			Shop::log( 'FluentCart shipment of order ' . $order->get_id() . ': ' . $result->get_error_message() );

			return null;
		}

		return $result;
	}
}
