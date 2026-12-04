<?php
/**
 * Automation.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier;

use Nashenski\Core\Registry;
use Nashenski\Checkout\Pickers;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Waybill work for every courier at once:
 * - the order number on the waybill;
 * - a tracking link on the customer's order page;
 * - order statuses that follow the shipment (delivered, or going back to you), checked every hour;
 * - "Create waybill", "Request a courier" and "Check the shipment now" for one order or many.
 */
class Automation {
	const CHECK    = 'nashenski_job_tracking_check';
	const AS_GROUP = 'nashenski';

	/** The most open orders one run of the hourly check asks the database for (IDs only). */
	const PAGE = 500;

	/** Set once the shipment was delivered or went back, so the hourly check leaves the order alone. */
	const STATE_META = '_nashenski_shipment_state';

	/** Creation time (timestamp) of the last order of the previous hourly batch; the next batch starts there. */
	const CURSOR_OPTION = 'nashenski_shipments_cursor';

	/** The same for completed orders, read after the open ones (only the waybill pill follows them). */
	const CURSOR_COMPLETED = 'nashenski_shipments_cursor_completed';

	/** Public tracking pages; the waybill number goes at the end. */
	const TRACKING = array(
		'econt'  => 'https://www.econt.com/services/track-shipment/',
		'speedy' => 'https://www.speedy.bg/bg/track-shipment?shipmentNumber=',
		'boxnow' => 'https://boxnow.bg/en?track=',
		'pigeon' => 'https://track.pigeonexpress.com/?tracking_number=',
	);

	/** Couriers whose shipment status can be read. A Pigeon Express parcel going back is not recognised yet (no return code known). */
	const FOLLOWED = array( 'econt', 'speedy', 'boxnow', 'pigeon' );

	/** Couriers whose API takes a courier request. The others collect with the waybill itself. */
	const PICKUP = array( 'econt', 'speedy' );

	/** Order action ids; the translated labels come from actions(), which must not run before init. */
	const ACTION_IDS = array( 'nashenski_create_waybill', 'nashenski_request_courier', 'nashenski_check_shipment' );

	/**
	 * Constructor.
	 */
	public function __construct() {
		self::reference_filters();

		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'tracking_on_order_page' ) );
		add_action( 'wp_enqueue_scripts', array( Tracking_Steps::class, 'enqueue_card_style' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( self::CHECK, array( __CLASS__, 'check_shipments' ) );
		add_action( 'nashenski_waybill_created', array( __CLASS__, 'forget_state' ), 10, 2 );

		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 10, 2 );

		foreach ( self::ACTION_IDS as $action ) {
			add_action(
				'woocommerce_order_action_' . $action,
				function ( $order ) use ( $action ) {
					self::notice( self::run( $action, array( $order ) ) );
				}
			);
		}

		$screen = OrderUtil::custom_orders_table_usage_is_enabled() ? 'woocommerce_page_wc-orders' : 'edit-shop_order';
		add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
	}

	/**
	 * "Put the order number on the waybill": the filters on every courier's label request, for the orders of
	 * either shop (FluentCart-only shops hook them in Fluent_Waybills::start()).
	 */
	public static function reference_filters() {
		if ( 'yes' === \Nashenski\Core\Settings::get( 'shipping', 'reference' ) ) {
			foreach ( array( 'nashenski_waybill_request', 'nashenski_waybill_update_request' ) as $hook ) {
				add_filter( $hook, fn( $label, $order, $courier ) => self::add_order_number( $courier, $label, $order ), 20, 3 );
			}
		}
	}

	/**
	 * Actions.
	 *
	 * @return array Result.
	 */
	private static function actions() {
		return array(
			'nashenski_create_waybill'  => __( 'Create waybill', 'nashenski-commerce' ),
			'nashenski_request_courier' => __( 'Request a courier (Econt, Speedy)', 'nashenski-commerce' ),
			'nashenski_check_shipment'  => __( 'Check the shipment now', 'nashenski-commerce' ),
		);
	}

	/**
	 * Settings: Overview > Waybills and order statuses. The screen passes its shops; the catalog of every
	 * setting asks for all rows.
	 *
	 * @param bool $woo    The WooCommerce rows: the order actions and the order statuses.
	 * @param bool $fluent The FluentCart row: a delivered cash on delivery order paid (PLAN D18).
	 * @return array
	 */
	public static function settings( $woo = true, $fluent = true ) {
		// Without WooCommerce (the settings command on a FluentCart shop) there are no order statuses to pick.
		$statuses = array( '' => __( 'Do not change', 'nashenski-commerce' ) ) + ( function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array() );
		$rows     = array(
			array(
				'type'  => 'title',
				'id'    => 'nashenski_automation',
				'title' => __( 'Waybills and order statuses', 'nashenski-commerce' ),
			) + ( $woo ? array( 'desc' => __( 'For every courier you use. On each order, and for many orders at once in the orders list, you also get "Create waybill", "Request a courier" and "Check the shipment now".', 'nashenski-commerce' ) ) : array() ),
			array(
				'id'      => 'nashenski_shipping[reference]',
				'type'    => 'checkbox',
				'title'   => __( 'Put the order number on the waybill', 'nashenski-commerce' ),
				'desc'    => __( 'Econt and Speedy get it in their reference field, BOX NOW on the label and Pigeon Express in the note for the courier.', 'nashenski-commerce' ),
				'default' => 'no',
			),
		);
		$orders   = array(
			array(
				'id'      => 'nashenski_shipping[status_delivered]',
				'type'    => 'select',
				'title'   => __( 'When the parcel is delivered', 'nashenski-commerce' ),
				'options' => $statuses,
				'default' => '',
			),
			array(
				'id'      => 'nashenski_shipping[status_returned]',
				'type'    => 'select',
				'title'   => __( 'When the parcel goes back to you', 'nashenski-commerce' ),
				'desc'    => __( 'Refused by the customer or returned. Waybills of the last 60 days are checked every hour, completed orders too, and a delivery or return is noted on the order. Only orders that are not finished get the new status. A Pigeon Express parcel going back is not recognised yet.', 'nashenski-commerce' ),
				'options' => $statuses,
				'default' => '',
			),
		);
		$paid     = array(
			array(
				'id'      => 'nashenski_shipping[fluent_cod_paid]',
				'type'    => 'checkbox',
				'title'   => __( 'When a cash on delivery parcel is delivered, mark the FluentCart payment paid and the order completed', 'nashenski-commerce' ),
				'default' => 'no',
			),
		);

		return array_merge(
			$rows,
			$woo ? $orders : array(),
			$fluent ? $paid : array(),
			array(
				array(
					'type' => 'sectionend',
					'id'   => 'nashenski_automation',
				),
			)
		);
	}

	/**
	 * Order number on the waybill.
	 *
	 * @param mixed $courier Courier.
	 * @param mixed $label Label.
	 * @param mixed $order Order.
	 */
	public static function add_order_number( $courier, $label, $order ) {
		if ( ! \Nashenski\Store\Orders::is_order( $order ) ) {
			return $label;
		}

		/* translators: %s: order number */
		$text = sprintf( __( 'Order number %s', 'nashenski-commerce' ), $order->get_order_number() );

		switch ( $courier ) {
			case 'econt':
				$label['label']['orderNumber'] = (string) $order->get_order_number();
				break;
			case 'speedy':
				// Speedy's reference field takes 30 characters.
				$label['ref1'] = mb_substr( $text, 0, 30 );
				break;
			case 'boxnow':
				$label['overwriteSenderShippingLabelInfo'] = array( 'row4' => $text );
				break;
			case 'pigeon':
				$label['note'] = empty( $label['note'] ) ? $text : $text . '. ' . $label['note'];
				break;
		}

		return $label;
	}

	/**
	 * Tracking.
	 *
	 * @param mixed $courier Courier.
	 * @param mixed $number Number.
	 */
	public static function tracking_url( $courier, $number ) {
		return isset( self::TRACKING[ $courier ] ) && '' !== (string) $number ? self::TRACKING[ $courier ] . rawurlencode( (string) $number ) : '';
	}

	/**
	 * The order's courier and waybill numbers: array( courier, array( number, ... ) ).
	 *
	 * @param mixed $order Order.
	 */
	public static function waybill( $order ) {
		$label   = \Nashenski\Courier\Waybills::waybill( $order->get_id() );
		$courier = preg_replace( '/^nashenski_/', '', (string) ( $label['method'] ?? '' ) );
		$numbers = isset( $label['number'] ) ? array( $label['number'] ) : wp_list_pluck( $label['items'] ?? array(), 'number' );

		return array( $courier, array_values( array_filter( array_map( 'strval', $numbers ), 'strlen' ) ) );
	}

	/**
	 * The customer's order page: the card with the waybill, its steps and the tracking link.
	 *
	 * @param mixed $order Order.
	 */
	public static function tracking_on_order_page( $order ) {
		Tracking_Steps::print_card( $order );
	}

	/**
	 * Whether a courier whose shipments can be read has its login, so the hourly check has work.
	 */
	private static function follows_shipments() {
		return (bool) array_filter( self::FOLLOWED, array( Pickers::class, 'connected' ) );
	}

	/**
	 * Hourly check on while a followed courier is connected, off otherwise (Action Scheduler, part of
	 * WooCommerce). It runs whatever the status settings are: "Do not change" only keeps the status.
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$follows   = self::follows_shipments();
		$scheduled = as_has_scheduled_action( self::CHECK, array(), self::AS_GROUP );

		if ( $follows && ! $scheduled ) {
			as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, self::CHECK, array(), self::AS_GROUP );
		} elseif ( ! $follows && $scheduled ) {
			as_unschedule_all_actions( self::CHECK, array(), self::AS_GROUP );
		}
	}

	/**
	 * Check the shipments of the next page of open orders and move the cursor on.
	 */
	public static function check_shipments() {
		// The open orders are found by meta the data update is still copying; the next hourly run checks them.
		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			return;
		}

		// ponytail: 100 open orders per hour, created in the last 60 days; a busier store can raise it.
		$limit = (int) apply_filters( 'nashenski_tracking_check_limit', 100 );

		// -1 means as many as one run may read (PAGE). Any other value below 1 (0, negative, null, text) becomes the default 100, and no value goes over PAGE.
		if ( $limit < 1 ) {
			$limit = -1 === $limit ? self::PAGE : 100;
		}

		$limit = min( $limit, self::PAGE );
		// Each order is one courier call (up to 60 s when the courier is slow), so a run stops after this many seconds and the next one goes on from there.
		$deadline = microtime( true ) + (float) apply_filters( 'nashenski_tracking_check_seconds', 20 );

		$read = 0;

		// Open orders first, so their status follows the parcel within the hour; completed orders (for the
		// waybill pill only) get what is left of the run, with their own cursor.
		if ( ! \Nashenski\Store\Shops::fluent_only() ) {
			$read = self::check_page( array( 'processing', 'on-hold' ), self::CURSOR_OPTION, $limit, $deadline );

			if ( $read < $limit && microtime( true ) <= $deadline ) {
				$read += self::check_page( array( 'completed' ), self::CURSOR_COMPLETED, $limit - $read, $deadline );
			}
		}

		// FluentCart's orders get what is left, with their own cursor.
		if ( \Nashenski\Store\Shops::has_fluent() && $read < $limit && microtime( true ) <= $deadline ) {
			Fluent_Waybills::check_page( $limit - $read, $deadline );
		}
	}

	/**
	 * Check the shipments of the next page of orders in these statuses and move their cursor on.
	 *
	 * @param string[] $statuses Order statuses, without wc-.
	 * @param string   $option   Option that keeps the cursor of this list.
	 * @param int      $limit    Most orders to read (1 to PAGE).
	 * @param float    $deadline microtime() after which no further order is read.
	 * @return int The orders read.
	 */
	private static function check_page( $statuses, $option, $limit, $deadline ) {
		// Each run reads the orders from the creation second the last run reached, oldest first, skipping the IDs already read in that second:
		// an unchanged order is never saved just to move it back, an order that leaves the list cannot make another one be skipped,
		// and more orders in one second than the limit are still all reached.
		$start  = time() - 60 * DAY_IN_SECONDS;
		$from   = $start;
		$seen   = array();
		$cursor = $limit > 0 ? get_option( $option ) : false;

		// A missing, corrupt, older-than-the-window or future cursor means the window start with no IDs.
		if ( is_array( $cursor ) && isset( $cursor['from'], $cursor['ids'] ) && is_int( $cursor['from'] ) && is_array( $cursor['ids'] ) && $cursor['from'] >= $start && $cursor['from'] <= time() ) {
			$from = $cursor['from'];
			$seen = array_map( 'intval', $cursor['ids'] );
		}

		// One page of order IDs, never more. The orders already read in the cursor's second come back again (they are the first ones of the window)
		// and are dropped after the query: no exclude list goes into it. The orders themselves are loaded one by one below.
		$args   = array(
			'status'       => $statuses,
			'limit'        => self::PAGE,
			'return'       => 'ids',
			'date_created' => '>=' . $from,
			'orderby'      => 'date',
			'order'        => 'ASC',
		);
		$open   = array(
			'key'     => self::STATE_META,
			'compare' => 'NOT EXISTS',
		);
		$legacy = ! ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() );

		if ( $legacy ) {
			// The legacy post datastore rejects the meta_query argument, so add it to the WP_Query it builds.
			// It also filters date_created on the GMT date but sorts by the local post_date, and at a clock change the two orders differ:
			// the cursor would skip orders. So the window goes in as a GMT date_query (the array form has no timezone step) and the sort is on the GMT date too.
			unset( $args['date_created'] );
			$parts = array_combine(
				array( 'year', 'month', 'day', 'hour', 'minute', 'second' ),
				array_map( 'intval', explode( ' ', gmdate( 'Y n j G i s', $from ) ) )
			);
			// The window goes on the first query built only: a nested query in the same run (refunds, inside compile_orders) must not get it.
			$add = function ( $wp_query_args ) use ( $open, $parts, &$add ) {
				remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
				$wp_query_args['meta_query'] = array_merge( isset( $wp_query_args['meta_query'] ) ? (array) $wp_query_args['meta_query'] : array(), array( $open ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an hourly background job reads one page (100) of open orders that have no shipment state yet; only the meta can tell them apart.
				$wp_query_args['date_query'] = array(
					array(
						'column'    => 'post_date_gmt',
						'inclusive' => true,
						'after'     => $parts,
					),
				);
				// Marks this query, so the GMT sort below applies to it only.
				$wp_query_args['nashenski_shipments_check'] = true;

				return $wp_query_args;
			};
			// Some callers pass the order only, with no query: then the order stays as it is.
			$order = function ( $orderby, $query = null ) {
				return $query && $query->get( 'nashenski_shipments_check' ) ? 'post_date_gmt ASC' : $orderby;
			};
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
			add_filter( 'posts_orderby', $order, 10, 2 );
		} else {
			$args['meta_query'] = array( $open ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an hourly background job reads one page (100) of open orders that have no shipment state yet; only the meta can tell them apart.
		}

		try {
			$found = wc_get_orders( $args );
		} finally {
			if ( $legacy ) {
				remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
				remove_filter( 'posts_orderby', $order );
			}
		}

		$unread = array_values( array_diff( array_map( 'intval', (array) $found ), $seen ) );
		// The end of the list: fewer unread orders than a run takes, and the page was not cut off.
		$short  = count( $unread ) < $limit && count( $found ) < self::PAGE;
		$unread = array_slice( $unread, 0, $limit );
		$dates  = array();

		foreach ( $unread as $id ) {
			$order        = wc_get_order( $id );
			$dates[ $id ] = $from;

			// An order deleted since the query counts as read.
			if ( ! $order ) {
				continue;
			}

			// check_order() saves an order only when its shipment changed (new tracking rows, delivered or returned); the others are left alone.
			// A change-only save writes the order's meta and its new status, never a stale copy of the rest of the row.
			self::check_order( $order );
			$dates[ $id ] = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : $from;

			if ( microtime( true ) > $deadline ) {
				break;
			}
		}

		if ( $limit > 0 ) {
			// Orders left unread (out of time) make the page a full one: the cursor moves to the last order read, not back to the start.
			if ( $short && count( $dates ) === count( $unread ) ) {
				// A short page is the end of the list, so start again at the window start.
				$next = array(
					'from' => $start,
					'ids'  => array(),
				);
			} else {
				// Go on from the page's last second; the IDs read in it are skipped next time, with the stored ones when it is still the same second.
				$last = max( $dates );
				$ids  = array_keys(
					array_filter(
						$dates,
						function ( $date ) use ( $last ) {
							return $date === $last;
						}
					)
				);
				$next = array(
					'from' => $last,
					'ids'  => array_values( array_unique( array_merge( $last === $from ? $seen : array(), $ids ) ) ),
				);
			}

			update_option( $option, $next, false );
		}

		return count( $dates );
	}

	/**
	 * A label the courier took starts a new shipment: the state of the old one goes, so the hourly
	 * check reads the new one and its steps start again.
	 *
	 * @param array     $data  What the courier's submit_waybill() returned (a message when refused).
	 * @param \WC_Order $order Order.
	 */
	public static function forget_state( $data, $order ) {
		// The courier may have saved a newer copy (the delivery price); saving this one would bring its old totals back.
		$fresh = empty( $data['message'] ) && \Nashenski\Store\Orders::is_order( $order ) ? \Nashenski\Store\Orders::get( $order->get_id() ) : false;

		if ( $fresh && $fresh->get_meta( self::STATE_META ) ) {
			$fresh->delete_meta_data( self::STATE_META );
			$fresh->save();
		}
	}

	/**
	 * Read the shipment, note a delivery or a return once and set the chosen status.
	 * Returns 'delivered', 'returned', '' (still on its way) or an error message.
	 *
	 * @param mixed $order Order.
	 */
	public static function check_order( $order ) {
		list( $courier, $numbers ) = self::waybill( $order );

		if ( ! $numbers ) {
			return __( 'This order has no waybill yet.', 'nashenski-commerce' );
		}

		if ( ! in_array( $courier, self::FOLLOWED, true ) || ! Pickers::connected( $courier ) ) {
			return __( 'The shipment status can only be read with the courier\'s login.', 'nashenski-commerce' );
		}

		// The courier's tracking meta before the call: new rows are saved once, with the state when it changed too.
		$keys   = array_filter( array_slice( Tracking_Steps::META[ $courier ] ?? array(), 0, 2 ) );
		$before = array_map( array( $order, 'get_meta' ), $keys );
		$state  = self::state( $order, $courier, $numbers[0], false );

		// Still on its way, an error from the courier, or a state already noted.
		if ( ! in_array( $state, array( 'delivered', 'returned' ), true ) || $order->get_meta( self::STATE_META ) === $state ) {
			if ( array_map( array( $order, 'get_meta' ), $keys ) !== $before ) {
				$order->save();
			}

			return $state;
		}

		$order->update_meta_data( self::STATE_META, $state );
		$note = 'delivered' === $state
			/* translators: %s: waybill number */
			? sprintf( __( 'The courier delivered parcel %s.', 'nashenski-commerce' ), $numbers[0] )
			/* translators: %s: waybill number */
			: sprintf( __( 'Parcel %s is going back to you (refused or returned).', 'nashenski-commerce' ), $numbers[0] );
		$statuses = array(
			'delivered' => (string) \Nashenski\Core\Settings::get( 'shipping', 'status_delivered' ),
			'returned'  => (string) \Nashenski\Core\Settings::get( 'shipping', 'status_returned' ),
		);
		$fluent   = \Nashenski\Store\Orders::is_fluent( $order );
		// The status settings are WooCommerce's: on a FluentCart order the save moves FluentCart's shipment (Fluent_Shipment).
		$status = $fluent ? '' : $statuses[ $state ];
		// A finished order keeps its status: a completed order going back may need a refund, and that is the owner's call.
		$final = in_array( $order->get_status(), array( 'completed', 'cancelled', 'refunded', 'failed' ), true );

		if ( '' !== $status && ! $final && 'wc-' . $order->get_status() !== $status ) {
			$order->update_status( preg_replace( '/^wc-/', '', $status ), $note );
		} else {
			$order->add_order_note( $note );
			$order->save();
		}

		if ( $fluent && 'delivered' === $state ) {
			Fluent_Waybills::paid_on_delivery( $order );
		}

		return $state;
	}

	/**
	 * 'delivered', 'returned', '' (on its way) or the courier's error. Econt, Speedy and Pigeon
	 * Express save their tracking rows on the order (the same call as the box's "Refresh the status"),
	 * which Tracking_Steps reads, so the pill, the box and this check never disagree.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @param string    $number  Waybill or parcel number.
	 * @param bool      $save    Let the courier class save new rows; false when the caller saves once.
	 * @return string
	 */
	public static function state( $order, $courier, $number, $save = true ) {
		$fetch = array(
			'econt'  => array( \Nashenski\Courier\Econt\Waybill::class, 'fetch_tracking' ),
			'speedy' => array( \Nashenski\Courier\Speedy\Waybill::class, 'fetch_tracking' ),
			'pigeon' => array( \Nashenski\Courier\Pigeon\Waybill::class, 'fetch_tracking' ),
		);

		if ( isset( $fetch[ $courier ] ) ) {
			$saved = call_user_func( $fetch[ $courier ], $order, $save );

			return is_string( $saved ) ? $saved : Tracking_Steps::state( Tracking_Steps::for_waybill( $order, $courier, array( $number ) ) );
		}

		if ( 'boxnow' === $courier ) {
			$c        = nashenski()->services();
			$response = $c->get( Registry::BOXNOW_API )->send_request( '/api/v1/parcels', array( 'parcelId' => $number ), 'GET' );

			return self::first_match( array( $response['data'][0]['state'] ?? '' ), array( 'delivered' ), array( 'returned', 'expired-return' ) );
		}

		return '';
	}

	/**
	 * First match.
	 *
	 * @param mixed $seen Seen.
	 * @param mixed $delivered Delivered.
	 * @param mixed $returned Returned.
	 * @return string|mixed Result.
	 */
	private static function first_match( $seen, $delivered, $returned ) {
		if ( array_intersect( $delivered, $seen ) ) {
			return 'delivered';
		}

		return array_intersect( $returned, $seen ) ? 'returned' : '';
	}

	/**
	 * One order or many: create waybill, request a courier, check now.
	 *
	 * @param mixed $actions Actions.
	 * @param mixed $order Order.
	 */
	public static function order_actions( $actions, $order = null ) {
		return $order instanceof \WC_Order && self::waybill( $order )[0] ? $actions + self::actions() : $actions;
	}

	/**
	 * Bulk actions.
	 *
	 * @param mixed $actions Actions.
	 * @return mixed Result.
	 */
	public static function bulk_actions( $actions ) {
		return $actions + self::actions();
	}

	/**
	 * Handle bulk action.
	 *
	 * @param mixed $redirect Redirect.
	 * @param mixed $action Action.
	 * @param mixed $ids Ids.
	 * @return mixed Result.
	 */
	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( isset( self::actions()[ $action ] ) && current_user_can( 'edit_shop_orders' ) ) {
			self::notice( self::run( $action, array_filter( array_map( 'wc_get_order', (array) $ids ) ) ) );
		}

		return $redirect;
	}

	/**
	 * Run an action on orders. Returns the lines of the notice.
	 *
	 * @param mixed $action Action.
	 * @param mixed $orders Orders.
	 */
	public static function run( $action, $orders ) {
		if ( 'nashenski_request_courier' === $action ) {
			return self::request_courier( $orders );
		}

		$lines = array();

		foreach ( $orders as $order ) {
			if ( 'nashenski_create_waybill' === $action ) {
				$result = self::create_waybill( $order );
			} else {
				$state  = self::check_order( $order );
				$result = 'delivered' === $state ? __( 'delivered', 'nashenski-commerce' ) : ( 'returned' === $state ? __( 'going back to you', 'nashenski-commerce' ) : ( '' === $state ? __( 'still on its way', 'nashenski-commerce' ) : $state ) );
			}

			/* translators: 1: order number, 2: result */
			$lines[] = sprintf( __( 'Order number %1$s: %2$s', 'nashenski-commerce' ), $order->get_order_number(), $result );
		}

		return $lines;
	}

	/**
	 * The same waybill the "Create the waybill when the order is placed" option makes, from the customer's choices.
	 *
	 * @param mixed $order Order.
	 */
	public static function create_waybill( $order ) {
		list( $courier, $numbers ) = self::waybill( $order );

		if ( $numbers ) {
			/* translators: %s: waybill number */
			return sprintf( __( 'already has waybill %s', 'nashenski-commerce' ), implode( ', ', $numbers ) );
		}

		if ( ! isset( Method_Loader::COURIERS[ $courier ] ) || ! Pickers::connected( $courier ) ) {
			return __( 'not sent with a courier that has a login', 'nashenski-commerce' );
		}

		try {
			call_user_func( array( 'Nashenski\\Courier\\' . Method_Loader::COURIERS[ $courier ][0] . '\\Waybill', 'create_waybill_on_order' ), $order->get_id() );
		} catch ( \Throwable $e ) {
			// One order's data must not stop the others in a bulk action.
			/* translators: %s: error message */
			return sprintf( __( 'could not be sent: %s', 'nashenski-commerce' ), $e->getMessage() );
		}

		$numbers = self::waybill( \Nashenski\Store\Orders::get( $order->get_id() ) )[1];

		return $numbers
			/* translators: %s: waybill number */
			? sprintf( __( 'waybill %s created', 'nashenski-commerce' ), implode( ', ', $numbers ) )
			: __( 'the courier did not create the waybill; open the order to see why', 'nashenski-commerce' );
	}

	/**
	 * One courier request per courier for all the chosen orders (Econt, Speedy).
	 *
	 * @param mixed $orders Orders.
	 */
	public static function request_courier( $orders ) {
		$by_courier = array();
		$lines      = array();

		foreach ( $orders as $order ) {
			list( $courier, $numbers ) = self::waybill( $order );

			if ( in_array( $courier, self::PICKUP, true ) && $numbers && Pickers::connected( $courier ) ) {
				$by_courier[ $courier ][ $order->get_id() ] = array( $order, $numbers[0] );
			} else {
				/* translators: %s: order number */
				$lines[] = sprintf( __( 'Order %s: only Econt and Speedy waybills can get a courier request here.', 'nashenski-commerce' ), $order->get_order_number() );
			}
		}

		foreach ( $by_courier as $courier => $items ) {
			$numbers = wp_list_pluck( $items, 1 );
			$error   = 'econt' === $courier ? self::econt_courier( $numbers, reset( $items )[0] ) : self::speedy_courier( $numbers );

			foreach ( $items as list( $order, $number ) ) {
				$order->add_order_note(
					$error
					/* translators: 1: waybill number, 2: the courier's answer */
					? sprintf( __( 'Courier request for waybill %1$s failed: %2$s', 'nashenski-commerce' ), $number, $error )
					/* translators: %s: waybill number */
					: sprintf( __( 'Courier requested for waybill %s.', 'nashenski-commerce' ), $number )
				);
			}

			/* translators: 1: courier, 2: waybill numbers, 3: result */
			$lines[] = sprintf( __( 'Courier %1$s, waybills %2$s: %3$s', 'nashenski-commerce' ), \Nashenski\Core\Lists::couriers()[ $courier ] ?? $courier, implode( ', ', $numbers ), $error ? $error : __( 'courier requested', 'nashenski-commerce' ) );
		}

		return $lines;
	}

	/**
	 * Econt: today until 14:00 (Econt's usual cut-off), else the next working day. Econt answers
	 * "... е почивен ден" for a holiday, so that day is skipped and the request sent again.
	 * Returns '' or the error.
	 *
	 * @param mixed $numbers Numbers.
	 * @param mixed $order Order.
	 */
	private static function econt_courier( $numbers, $order ) {
		$c     = nashenski()->services();
		$label = (array) ( $order->get_meta( '_nashenski_waybill_econt' )['label'] ?? array() );

		if ( ! empty( $label['senderOfficeCode'] ) ) {
			return __( 'you send from an Econt office, so no courier comes to you', 'nashenski-commerce' );
		}

		$day = new \DateTime( 'now', wp_timezone() );

		if ( (int) $day->format( 'Hi' ) >= 1400 ) {
			$day->modify( '+1 day' )->setTime( 9, 0 );
		}

		for ( $attempt = 0; $attempt < 7; $attempt++ ) {
			while ( (int) $day->format( 'N' ) > 5 ) {
				$day->modify( '+1 day' )->setTime( 9, 0 );
			}

			$response = $c->get( Registry::ECONT_API )->send_request(
				'Shipments/ShipmentService.requestCourier.json',
				array(
					'requestTimeFrom'   => $day->format( 'Y-m-d H:i:s' ),
					'requestTimeTo'     => $day->format( 'Y-m-d' ) . ' 14:00:00',
					'shipmentType'      => 'pack',
					'shipmentPackCount' => count( $numbers ),
					'attachShipments'   => array_values( $numbers ),
					'senderClient'      => $label['senderClient'] ?? null,
					'senderAddress'     => $label['senderAddress'] ?? null,
				)
			);

			if ( empty( $response['type'] ) || false !== stripos( (string) $response['type'], 'AlreadyOrdered' ) ) {
				return '';
			}

			$error = trim( (string) ( $response['message'] ?? '' ) );
			if ( ! $error ) {
				$error = (string) ( $response['innerErrors'][0]['message'] ?? __( 'Econt did not accept the request.', 'nashenski-commerce' ) );
			}

			if ( false === mb_stripos( $error, 'почивен ден' ) ) {
				return $error;
			}

			$day->modify( '+1 day' )->setTime( 9, 0 );
		}

		return $error;
	}

	/**
	 * Speedy picks the next possible day itself. Returns '' or the error.
	 *
	 * @param mixed $numbers Numbers.
	 */
	private static function speedy_courier( $numbers ) {
		$c        = nashenski()->services();
		$response = $c->get( Registry::SPEEDY_API )->send_request(
			'pickup',
			array(
				'explicitShipmentIdList' => array_values( $numbers ),
				'visitEndTime'           => (string) apply_filters( 'nashenski_waybill_pickup_until', '17:30', 'speedy' ),
				'autoAdjustPickupDate'   => true,
			)
		);

		// "Already ordered" (for example when the waybill ordered the courier) is fine.
		if ( empty( $response['error'] ) || 'consignments.consignment_is_ordered' === ( $response['error']['context'] ?? '' ) ) {
			return '';
		}

		return (string) ( $response['error']['message'] ?? __( 'Speedy did not accept the request.', 'nashenski-commerce' ) );
	}

	/**
	 * Notice after an action.
	 *
	 * @param mixed $lines Lines.
	 */
	private static function notice( $lines ) {
		set_transient( 'nashenski_actions_' . get_current_user_id(), $lines, MINUTE_IN_SECONDS );
	}

	/**
	 * Show notice.
	 */
	public static function show_notice() {
		$key   = 'nashenski_actions_' . get_current_user_id();
		$lines = get_transient( $key );

		if ( $lines ) {
			delete_transient( $key );
			echo '<div class="notice notice-info is-dismissible"><p>' . wp_kses_post( implode( '<br>', array_map( 'esc_html', (array) $lines ) ) ) . '</p></div>';
		}
	}
}
