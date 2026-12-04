<?php
/**
 * Where a parcel is, in five steps: for the waybill boxes on the order screen and for the card on
 * the customer's order page.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the tracking data a courier saved on the order into steps, hands them to the waybill boxes
 * and prints the customer's card.
 */
class Tracking_Steps {

	/**
	 * Stylesheet handle of the customer's card.
	 */
	const STYLE = 'nashenski-tracking';

	/**
	 * Econt event types of a parcel going back to the sender.
	 */
	const ECONT_BACK = array( 'return', 'is_returning_to_sender', 'returned_to_sender' );

	/**
	 * Order meta of each courier: its reply to the waybill, its tracking rows (Econt keeps them in
	 * the reply, BOX NOW keeps none) and the delivery choice on the order, then on its delivery line.
	 */
	const META = array(
		'econt'  => array( '_nashenski_tracking_econt', '', '_nashenski_pickup_econt', '_nashenski_pickup' ),
		'speedy' => array( '_nashenski_tracking_speedy', '_nashenski_tracking_log_speedy', '_nashenski_pickup_speedy', '_nashenski_pickup' ),
		'boxnow' => array( '_nashenski_tracking_boxnow', '', '', '' ),
		'pigeon' => array( '_nashenski_tracking_pigeon', '_nashenski_tracking_log_pigeon', '_nashenski_pickup_pigeon', '_nashenski_pickup' ),
	);

	/**
	 * The waybill boxes on this order screen: courier slug => order.
	 *
	 * @var array
	 */
	private static $boxes = array();

	/**
	 * The step names, in order.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			'created'    => __( 'Created', 'nashenski-commerce' ),
			'picked_up'  => __( 'Picked up', 'nashenski-commerce' ),
			'on_the_way' => __( 'On the way', 'nashenski-commerce' ),
			'at_office'  => __( 'At the office', 'nashenski-commerce' ),
			'at_locker'  => __( 'At the locker', 'nashenski-commerce' ),
			'delivered'  => _x( 'Delivered', 'waybill step', 'nashenski-commerce' ),
		);
	}

	/**
	 * The steps of the order's waybill, or an empty array when it has none. Needs no order screen.
	 *
	 * @param mixed $order Order of either shop, or its id.
	 * @return array
	 */
	public static function steps( $order ) {
		$order = \Nashenski\Store\Orders::is_order( $order ) ? $order : \Nashenski\Store\Orders::get( $order );

		if ( ! \Nashenski\Store\Orders::is_order( $order ) ) {
			return array();
		}

		list( $courier, $numbers ) = Automation::waybill( $order );

		return self::for_waybill( $order, $courier, $numbers );
	}

	/**
	 * The steps of a waybill already looked up (the orders list has it), or an empty array.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @param array     $numbers Waybill or parcel numbers.
	 * @return array
	 */
	public static function for_waybill( $order, $courier, $numbers ) {
		$numbers = array_values( array_filter( array_map( 'strval', (array) $numbers ), 'strlen' ) );

		if ( ! $numbers || ! isset( self::META[ $courier ] ) ) {
			return array();
		}

		$status = $order->get_meta( self::META[ $courier ][0] );
		$log    = 'econt' === $courier ? ( $status['label']['trackingEvents'] ?? array() ) : ( self::META[ $courier ][1] ? $order->get_meta( self::META[ $courier ][1] ) : array() );

		return self::build( $courier, $numbers, $status, $log, (string) $order->get_meta( Automation::STATE_META ), self::place( $order, $courier ) );
	}

	/**
	 * Steps from saved data: { courier, number, numbers, created, steps, current, back, tracking_url }.
	 * The steps are Created, Picked up, On the way, At the office or locker (only for a delivery
	 * there) and Delivered; current is the position of the last one reached. The hourly check's
	 * state ('delivered' or 'returned') wins over the courier's events.
	 *
	 * @param string $courier Courier slug.
	 * @param array  $numbers Waybill or parcel numbers, the first one is followed.
	 * @param mixed  $status  The courier's reply to the waybill, as saved.
	 * @param mixed  $log     The courier's tracking rows, as saved, oldest first.
	 * @param string $state   Automation::STATE_META of the order.
	 * @param string $place   office, locker or '' (to a door).
	 * @return array
	 */
	public static function build( $courier, $numbers, $status, $log, $state, $place ) {
		$labels                 = self::labels();
		$keys                   = array_merge( array( 'created', 'picked_up', 'on_the_way' ), $place ? array( 'at_' . $place ) : array(), array( 'delivered' ) );
		list( $reached, $back ) = self::walk( $courier, is_array( $log ) ? array_values( $log ) : array() );

		if ( 'delivered' === $state ) {
			$reached = 4;
		}
		// Delivered wins over going back.
		$back = 4 !== $reached && ( $back || 'returned' === $state );
		$raw  = $reached;

		// Speedy's office and locker steps are not known, so no steps are guessed:
		// the waybill and its link, and Delivered only when the courier said so.
		if ( self::unknown_steps( $courier, $place ) ) {
			$keys    = 4 === $reached ? array( 'delivered' ) : array();
			$reached = 4;
		}

		return array(
			'courier'      => $courier,
			'number'       => (string) $numbers[0],
			'numbers'      => array_map( 'strval', $numbers ),
			'created'      => self::created( $courier, $status ),
			'steps'        => array_map(
				fn( $key ) => array(
					'key'   => $key,
					'label' => $labels[ $key ],
				),
				$keys
			),
			'current'      => 4 === $reached ? count( $keys ) - 1 : ( $place ? $reached : min( $reached, 2 ) ),
			'back'         => $back,
			'tracking_url' => Automation::tracking_url( $courier, $numbers[0] ),
			// For the orders list pill: the furthest step on the 0 to 4 scale, where the parcel goes,
			// and whether the courier was ever asked (tracking rows saved, or the hourly check's state).
			'reached'      => $raw,
			'place'        => $place,
			'read'         => ( is_array( $log ) && $log ) || '' !== (string) $state,
		);
	}

	/**
	 * 'delivered', 'returned' or '' (still on its way, or not known) from steps() or build().
	 *
	 * @param array $tracking Steps of a waybill.
	 * @return string
	 */
	public static function state( $tracking ) {
		if ( 4 === ( $tracking['reached'] ?? 0 ) ) {
			return 'delivered';
		}

		return empty( $tracking['back'] ) ? '' : 'returned';
	}

	/**
	 * The orders list pill: array( mood, text ). Mood is done, bad, busy or idle (the plain pill
	 * colours: created, or the courier not asked yet, when the pill shows only the waybill number,
	 * never a guessed state).
	 *
	 * @param array  $tracking Steps of a waybill (steps() or build()).
	 * @param string $name     Courier name.
	 * @return array
	 */
	public static function pill( $tracking, $name ) {
		list( $mood, $key ) = self::pill_key( $tracking );
		$texts              = array(
			/* translators: %s: courier name */
			'back'       => __( '%s, going back', 'nashenski-commerce' ),
			/* translators: %s: courier name */
			'delivered'  => __( '%s, delivered', 'nashenski-commerce' ),
			/* translators: 1: courier name, 2: waybill number */
			''           => __( '%1$s: %2$s', 'nashenski-commerce' ),
			/* translators: %s: courier name */
			'created'    => __( '%s, created', 'nashenski-commerce' ),
			/* translators: %s: courier name */
			'picked_up'  => __( '%s, picked up', 'nashenski-commerce' ),
			/* translators: %s: courier name */
			'on_the_way' => __( '%s, on the way', 'nashenski-commerce' ),
			/* translators: %s: courier name */
			'at_office'  => __( '%s, at the office', 'nashenski-commerce' ),
			/* translators: %s: courier name */
			'at_locker'  => __( '%s, at the locker', 'nashenski-commerce' ),
		);

		return array( $mood, sprintf( $texts[ $key ], $name, $tracking['number'] ?? '' ) );
	}

	/**
	 * The steps a waybill box draws, with its header pill: at page load, and in the reply of "Refresh
	 * the status", so the steps bar follows the new rows at once.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug, when the caller knows the waybill (a refresh); else it is looked up.
	 * @param string    $number  Its waybill number.
	 * @return array Empty when the order has no waybill.
	 */
	public static function box_steps( $order, $courier = '', $number = '' ) {
		$steps = '' === $courier ? self::steps( $order ) : self::for_waybill( $order, $courier, array( $number ) );

		if ( $steps ) {
			// The header pill says what the orders list says.
			$steps['pill'] = self::box_pill( $steps );
		}

		return $steps;
	}

	/**
	 * The waybill box's header pill: the same state as the orders list, as a step name. Nothing read
	 * from the courier yet: no text, so the box hides the pill (it shows the waybill number anyway).
	 *
	 * @param array $tracking Steps of a waybill.
	 * @return array array( mood, text ).
	 */
	public static function box_pill( $tracking ) {
		list( $mood, $key ) = self::pill_key( $tracking );
		$labels             = self::labels() + array(
			'back' => __( 'Going back', 'nashenski-commerce' ),
			''     => '',
		);

		return array( $mood, $labels[ $key ] );
	}

	/**
	 * Mood and state of the pills: back, delivered, '' (not read yet) or a step key.
	 *
	 * @param array $tracking Steps of a waybill.
	 * @return array array( mood, key ).
	 */
	private static function pill_key( $tracking ) {
		if ( ! empty( $tracking['back'] ) ) {
			return array( 'bad', 'back' );
		}

		if ( 'delivered' === self::state( $tracking ) ) {
			return array( 'done', 'delivered' );
		}

		if ( empty( $tracking['read'] ) ) {
			return array( 'idle', '' );
		}

		$place = (string) ( $tracking['place'] ?? '' );
		// Step 3 is the receiver's office or locker; on a delivery to a door the parcel is still on the way.
		$order = array( 'created', 'picked_up', 'on_the_way', in_array( $place, array( 'office', 'locker' ), true ) ? 'at_' . $place : 'on_the_way' );
		$key   = $order[ max( 0, min( 3, (int) ( $tracking['reached'] ?? 0 ) ) ) ];

		return array( 'created' === $key ? 'idle' : 'busy', $key );
	}

	/**
	 * Whether the courier's data cannot tell the steps: Speedy to an office or locker.
	 *
	 * @param string $courier Courier slug.
	 * @param string $place   office, locker or ''.
	 * @return bool
	 */
	public static function unknown_steps( $courier, $place ) {
		return 'speedy' === $courier && '' !== (string) $place;
	}

	/**
	 * The furthest step the courier's rows show, on a scale of 0 (created) to 4 (delivered) where 3
	 * is at the office or locker, and whether the parcel goes back.
	 *
	 * @param string $courier Courier slug.
	 * @param array  $log     Tracking rows, oldest first.
	 * @return array
	 */
	private static function walk( $courier, $log ) {
		$at   = 0;
		$back = false;

		foreach ( $log as $i => $row ) {
			$row = (array) $row;

			if ( 'econt' === $courier ) {
				$type = (string) ( $row['destinationType'] ?? '' );
				$back = $back || in_array( $type, self::ECONT_BACK, true );
				// "office" is the sender's office first, the receiver's once the parcel was on the way.
				$step = array(
					'courier'           => 1,
					'courier_direction' => 2,
					'office'            => $at >= 2 ? 3 : 1,
					'client'            => 4,
				);
				$at   = max( $at, $step[ $type ] ?? 0 );
			} elseif ( 'speedy' === $courier ) {
				$code = (int) ( $row['operationCode'] ?? 0 );
				$back = $back || 124 === $code;
				// -14 is delivered; Speedy has no list of the other codes, so the first operation takes the parcel in and the next ones carry it.
				$at = max( $at, -14 === $code ? 4 : ( 124 === $code ? 0 : ( $i ? 2 : 1 ) ) );
			} elseif ( 'pigeon' === $courier ) {
				// Pigeon Express's codes as its tracking sends them (read from delivered parcels, 2026-11-23). Any other code
				// after the registration still means it has the parcel. No return code is known yet, so nothing marks one.
				$code = (string) ( $row['status_code'] ?? '' );
				$step = array(
					'shipment_registered'             => 0,
					'shipment_accepted_by_courier'    => 1,
					'shipment_in_delivery'            => 2,
					'shipment_delivered_to_office'    => 3,
					'shipment_delivered_to_recipient' => 4,
				);
				$at   = max( $at, $step[ $code ] ?? 1 );
			}
		}

		return array( $at, $back );
	}

	/**
	 * When the courier made the waybill, in the site's date and time format, or '' when the courier
	 * does not say (Speedy, BOX NOW).
	 *
	 * @param string $courier Courier slug.
	 * @param mixed  $status  The courier's reply to the waybill.
	 * @return string
	 */
	private static function created( $courier, $status ) {
		$status = is_array( $status ) ? $status : array();
		$time   = 'econt' === $courier ? ( $status['label']['createdTime'] ?? '' ) : ( 'pigeon' === $courier ? strtotime( (string) ( $status['data']['created_at'] ?? '' ) ) : '' );
		// Econt counts in milliseconds.
		$time = 'econt' === $courier && is_numeric( $time ) ? (int) ( $time / 1000 ) : (int) $time;

		return $time > 0 ? (string) wp_date( \Nashenski\Store\Shop::date_time_format(), $time ) : '';
	}

	/**
	 * Where the order is delivered: office, locker or '' (to a door), from the delivery choice saved
	 * with the order or its delivery line.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @return string
	 */
	public static function place( $order, $courier ) {
		if ( 'boxnow' === $courier ) {
			return 'locker';
		}

		$keys   = self::META[ $courier ] ?? array( '', '', '', '' );
		$choice = $keys[2] ? $order->get_meta( $keys[2] ) : '';

		foreach ( $choice || ! $keys[3] ? array() : $order->get_items( 'shipping' ) as $line ) {
			if ( 'nashenski_' . $courier === $line->get_method_id() ) {
				$choice = $line->get_meta( $keys[3] );
			}
		}

		$type = is_array( $choice ) ? (string) ( $choice['type'] ?? '' ) : '';

		return 'office' === $type ? 'office' : ( in_array( $type, array( 'automat', 'locker' ), true ) ? 'locker' : '' );
	}

	/**
	 * Waybills::add_box(): remembers the box, so its steps reach the script with the page.
	 *
	 * @param string    $courier Courier slug.
	 * @param \WC_Order $order   Order.
	 */
	public static function add_box( $courier, $order ) {
		if ( ! self::$boxes ) {
			// After Commerce::load_admin_assets() registered the script; the boxes were added before.
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'localize_boxes' ), 20 );
		}

		self::$boxes[ $courier ] = $order;
	}

	/**
	 * The data the shared part of the boxes reads (waybill-box.js): texts, and per courier its
	 * logo, steps, public tracking page, delivery price and whether a courier can be requested.
	 */
	public static function localize_boxes() {
		$boxes = array();

		foreach ( self::$boxes as $courier => $order ) {
			$boxes[ $courier ] = self::box_entry( $courier, $order );
		}

		wp_localize_script(
			'nashenski-waybill-box',
			'nashenskiWaybillBoxData',
			array(
				'text'  => self::box_texts(),
				'boxes' => $boxes,
			)
		);
	}

	/**
	 * What the shared part of one courier's box knows about the order: logo, steps, public tracking page,
	 * delivery price, currency sign and whether a courier can be requested. FluentCart's order screen
	 * hands it to the box with the widget (Fluent_Waybills).
	 *
	 * @param string $courier Courier slug.
	 * @param mixed  $order   Order of either shop.
	 * @return array
	 */
	public static function box_entry( $courier, $order ) {
		$steps = self::box_steps( $order );

		return array(
			'logo'     => \Nashenski\Checkout\Courier_Logos::get_logos()[ $courier ] ?? '',
			'shipment' => ( $steps['courier'] ?? '' ) === $courier ? $steps : null,
			'track'    => Automation::TRACKING[ $courier ] ?? '',
			'pickup'   => in_array( $courier, Automation::PICKUP, true ),
			'price'    => self::price( $order, $courier ),
			'currency' => html_entity_decode( \Nashenski\Store\Shop::currency_sign( $order->get_currency() ), ENT_QUOTES, 'UTF-8' ),
		);
	}

	/**
	 * The delivery price of the courier's line as plain text: the courier fee when the customer pays
	 * the courier, else the line with VAT; '' when there is none.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @return string
	 */
	private static function price( $order, $courier ) {
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			if ( 'nashenski_' . $courier === $line->get_method_id() ) {
				$fee    = (float) $line->get_meta( Fee::FEE_META );
				$amount = $fee > 0 ? $fee : (float) $line->get_total() + (float) $line->get_total_tax();

				return $amount > 0 ? \Nashenski\Store\Shop::price( $amount, $order->get_currency() ) : '';
			}
		}

		return '';
	}

	/**
	 * Texts of the shared part of the boxes.
	 *
	 * @return array
	 */
	private static function box_texts() {
		return array(
			'steps'          => self::labels(),
			'notCreated'     => __( 'Not created', 'nashenski-commerce' ),
			'cancelled'      => __( 'Cancelled', 'nashenski-commerce' ),
			'goingBack'      => __( 'Going back', 'nashenski-commerce' ),
			'service'        => __( 'Service', 'nashenski-commerce' ),
			/* translators: %s: delivery price, for example 4,72 € */
			'price'          => __( 'Delivery price: %s', 'nashenski-commerce' ),
			/* translators: %s: date and time */
			'created'        => __( 'Created: %s', 'nashenski-commerce' ),
			/* translators: %s: number of parcels */
			'parcels'        => __( 'Parcels: %s', 'nashenski-commerce' ),
			/* translators: %s: weight in kilograms */
			'weight'         => __( 'Weight: %s kg', 'nashenski-commerce' ),
			/* translators: %s: amount with currency */
			'cod'            => __( 'Amount to collect: %s', 'nashenski-commerce' ),
			'printLabel'     => __( 'Print label', 'nashenski-commerce' ),
			'track'          => __( 'Track', 'nashenski-commerce' ),
			'newTab'         => __( '(opens in a new tab)', 'nashenski-commerce' ),
			'history'        => __( 'Shipment history', 'nashenski-commerce' ),
			'requestCourier' => __( 'Request a courier', 'nashenski-commerce' ),
			'edit'           => __( 'Edit and make a new one', 'nashenski-commerce' ),
			'back'           => __( 'Back', 'nashenski-commerce' ),
			'confirmCancel'  => __( 'Cancel this waybill at the courier?', 'nashenski-commerce' ),
		);
	}

	/**
	 * The customer's order page (My Account > View order, order received): a small card with the
	 * courier, the waybill number, the steps and the public tracking link. WooCommerce shows these
	 * pages only to the order's own customer.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function print_card( $order ) {
		$tracking = $order instanceof \WC_Order ? self::steps( $order ) : array();

		if ( ! $tracking ) {
			return;
		}

		$last  = count( $tracking['steps'] ) - 1;
		$mood  = $tracking['back'] ? 'back' : ( $last === $tracking['current'] ? 'done' : '' );
		$state = $tracking['back'] ? __( 'Going back', 'nashenski-commerce' ) : ( $tracking['steps'][ $tracking['current'] ]['label'] ?? '' );
		$name  = \Nashenski\Core\Lists::couriers()[ $tracking['courier'] ] ?? '';

		echo '<section class="nashenski-tracking"><h2 class="nashenski-tracking__title">' . esc_html__( 'Your parcel', 'nashenski-commerce' ) . '</h2>';
		echo '<p class="nashenski-tracking__head"><span>' . esc_html( $name ) . '</span>';
		if ( '' !== $state ) {
			echo ' <span class="' . esc_attr( 'nashenski-tracking__state' . ( $mood ? ' nashenski-tracking__state--' . $mood : '' ) ) . '">' . esc_html( $state ) . '</span>';
		}
		echo '</p>';
		if ( $tracking['steps'] ) {
			echo '<ol class="nashenski-tracking__steps">';
			foreach ( $tracking['steps'] as $at => $step ) {
				$class = 'nashenski-tracking__step' . ( $at <= $tracking['current'] ? ' nashenski-tracking__step--' . ( $tracking['back'] ? 'back' : 'done' ) : '' );
				echo '<li class="' . esc_attr( $class ) . '"' . ( $at === $tracking['current'] ? ' aria-current="step"' : '' ) . '>' . esc_html( $step['label'] ) . '</li>';
			}
			echo '</ol>';
		}
		echo '<ul class="nashenski-tracking__numbers">';
		foreach ( $tracking['numbers'] as $number ) {
			$url = Automation::tracking_url( $tracking['courier'], $number );
			echo '<li><span class="nashenski-tracking__number">' . esc_html( $number ) . '</span>';
			if ( $url ) {
				echo ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Track your parcel', 'nashenski-commerce' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'nashenski-commerce' ) . '</span></a>';
			}
			echo '</li>';
		}
		echo '</ul></section>';
	}

	/**
	 * The card's stylesheet, only on the customer's order pages.
	 */
	public static function enqueue_card_style() {
		if ( is_wc_endpoint_url( 'view-order' ) || is_wc_endpoint_url( 'order-received' ) ) {
			wp_enqueue_style( self::STYLE, nashenski()->base_url() . 'assets/css/tracking.css', array(), \Nashenski\Core\Commerce::RELEASE );
		}
	}
}
