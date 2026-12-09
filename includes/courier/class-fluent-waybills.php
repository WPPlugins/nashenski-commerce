<?php
/**
 * The courier label boxes in FluentCart's order screen.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use FluentCart\Api\Resource\OrderResource;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Helpers\StatusHelper;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderMeta;
use FluentCart\App\Models\OrderTransaction;
use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * The same label box as on WooCommerce's order screen, for FluentCart orders (docs/plans/fluentcart-f3c.md,
 * section 3): a widget in the main column of FluentCart's order screen holds the box's data, and
 * assets/js/waybill-fluent.js mounts the courier's own box script on it. The box sends the same admin-ajax
 * requests, with the order id fc-{id} (Store\Orders). FluentCart's shipment follows the label
 * (Fluent_Shipment).
 */
class Fluent_Waybills {

	/** The couriers whose label box works on FluentCart orders. */
	const COURIERS = array( 'econt', 'speedy', 'boxnow', 'pigeon' );

	/** The couriers whose label WooCommerce's checkout prepares at its rate step, so keep_label() prepares it here. */
	const KEPT = array( 'speedy', 'pigeon' );

	/** Option: the last FluentCart order id the hourly check read; the next run starts after it. */
	const CURSOR_OPTION = 'nashenski_shipments_cursor_fluent';

	/**
	 * Hooks the widget, its scripts, the label a new order keeps, the label after checkout, FluentCart's
	 * shipment and the note for a deleted shipment. On a shop without WooCommerce it also starts what
	 * Automation and Method_Loader start with WooCommerce: the hourly check (FluentCart brings Action
	 * Scheduler), the order number on the waybill, the couriers' label requests, the label lock's ear and
	 * the "I checked" request.
	 */
	public static function start() {
		add_filter( 'fluent_cart/widgets/single_order_page_main', array( __CLASS__, 'widget' ), 10, 2 );
		add_action( 'fluent_cart/loading_app', array( __CLASS__, 'scripts' ) );
		add_action( 'fluent_cart/order_created', array( __CLASS__, 'keep_label' ) );
		add_action( 'fluent_cart/order_placed_offline', array( __CLASS__, 'after_checkout' ) );
		add_action( 'fluent_cart/order_paid_done', array( __CLASS__, 'after_checkout' ) );
		add_action( 'fluent_cart/order_shipment_deleted', array( __CLASS__, 'shipment_deleted' ) );
		add_action( 'nashenski_fluent_order_saved', array( Fluent_Shipment::class, 'follow' ), 10, 3 );

		if ( \Nashenski\Store\Shops::has_woo() ) {
			return;
		}

		add_action( 'admin_init', array( Automation::class, 'schedule' ) );
		add_action( Automation::CHECK, array( Automation::class, 'check_shipments' ) );
		Automation::reference_filters();

		$on = self::couriers_on();

		if ( ! $on ) {
			return;
		}

		foreach ( $on as $courier ) {
			$waybill = 'Nashenski\\Courier\\' . ucfirst( $courier ) . '\\Waybill';
			new $waybill();
		}

		add_action( 'http_api_debug', array( Waybills::class, 'hear' ) );
		add_action( 'wp_ajax_nashenski_waybill_checked', array( Waybills::class, 'confirm_checked' ) );
		add_action( 'nashenski_waybill_created', array( Automation::class, 'forget_state' ), 10, 2 );
	}

	/**
	 * The couriers of COURIERS the shop turned on.
	 *
	 * @return string[]
	 */
	private static function couriers_on() {
		return array_values( array_filter( self::COURIERS, fn( $courier ) => 'yes' === Settings::get( 'modules', $courier ) ) );
	}

	/**
	 * The courier of a FluentCart order shipped with one of our carriers that has a box here, or ''.
	 *
	 * @param object $model FluentCart's order.
	 * @return string
	 */
	private static function courier_of( $model ) {
		$slug    = is_object( $model ) ? (string) ( ( (array) $model->config )['shipping_carrier'] ?? '' ) : '';
		$courier = (string) preg_replace( '/^nashenski_/', '', $slug );

		return 'nashenski_' . $courier === $slug && in_array( $courier, self::couriers_on(), true ) ? $courier : '';
	}

	/**
	 * Filter fluent_cart/widgets/single_order_page_main: the label box of an order shipped with our carrier.
	 * FluentCart draws the widget's HTML with innerHTML, so the box's data travels in data attributes and
	 * waybill-fluent.js mounts the box.
	 *
	 * @param mixed $widgets Widgets.
	 * @param array $data    order_id and order (FluentCart's order).
	 * @return array
	 */
	public static function widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$courier = self::courier_of( $model );

		if ( '' === $courier ) {
			return $widgets;
		}

		$order   = new Fluent_Order( $model );
		$waybill = 'Nashenski\\Courier\\' . ucfirst( $courier ) . '\\Waybill';

		try {
			$box = $waybill::box_data( $order );
		} catch ( \InvalidArgumentException $refused ) {
			// Pigeon Express refuses a saved payer or amount that is not valid, as on WooCommerce's screen.
			$widgets[] = array(
				'type'    => 'html',
				'title'   => self::titles()[ $courier ],
				'content' => '<p class="notice notice-error">' . esc_html( $refused->getMessage() ) . '</p>',
			);

			return $widgets;
		}

		if ( null === $box ) {
			return $widgets;
		}

		ob_start();
		Waybills::print_notes( $order, $courier, admin_url( 'admin.php?page=fluent-cart#/orders/' . (int) $model->id . '/view' ) );
		$notes = (string) ob_get_clean();

		$widgets[] = array(
			'type'    => 'html',
			'title'   => self::titles()[ $courier ],
			'content' => $notes . sprintf(
				'<div class="nashenski-fluent-box" data-courier="%1$s" data-box="%2$s" data-boxes="%3$s"></div>',
				esc_attr( $courier ),
				esc_attr( (string) wp_json_encode( array_merge( $box, array( 'nonce' => wp_create_nonce( Waybill_Box::NONCE ) ) ) ) ),
				esc_attr( (string) wp_json_encode( Tracking_Steps::box_entry( $courier, $order ) ) )
			),
		);

		return $widgets;
	}

	/**
	 * The box titles, as on WooCommerce's order screen.
	 *
	 * @return array
	 */
	private static function titles() {
		return array(
			'econt'  => __( 'Econt label', 'nashenski-commerce' ),
			'speedy' => __( 'Speedy label', 'nashenski-commerce' ),
			'boxnow' => __( 'BOX NOW label', 'nashenski-commerce' ),
			'pigeon' => __( 'Pigeon Express', 'nashenski-commerce' ),
		);
	}

	/**
	 * Action fluent_cart/order_created: what WooCommerce's checkout leaves on a Speedy or Pigeon Express order
	 * (its label and the customer's choice), which a FluentCart checkout has no rate step to prepare. Econt
	 * and BOX NOW build their label from the order. A label that cannot be prepared is logged; the order
	 * stands, and the box builds the label again.
	 *
	 * @param array $data order (FluentCart's order) and more.
	 */
	public static function keep_label( $data ) {
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$courier = self::courier_of( $model );

		if ( ! in_array( $courier, self::KEPT, true ) ) {
			return;
		}

		$waybill = 'Nashenski\\Courier\\' . ucfirst( $courier ) . '\\Waybill';

		try {
			$order = new Fluent_Order( $model );
			$order->update_meta_data( '_nashenski_waybill_' . $courier, apply_filters( 'nashenski_waybill_draft', $waybill::order_label( $order ), $order, $courier ) );
			$order->update_meta_data( '_nashenski_pickup_' . $courier, $waybill::order_choice( $order ) );
			$order->save();
		} catch ( \Throwable $problem ) {
			// FluentCart's checkout is still answering the customer: nothing thrown here may stop it.
			\Nashenski\Store\Shop::log( ucfirst( $courier ) . ' label for order fc-' . (int) $model->id . ' failed: ' . $problem->getMessage() );
		}
	}

	/**
	 * Actions fluent_cart/order_placed_offline (cash on delivery) and fluent_cart/order_paid_done (paid online,
	 * or marked paid later): the label of a courier with "Create the waybill when the order is placed" on,
	 * once. An order that has a waybill gets none: Econt and Speedy would change the label, and a cash on
	 * delivery order marked paid would lose its cash on delivery. A label the courier did not make leaves a
	 * note with the reason (a door whose street is not in the courier's list asks for it in the box).
	 *
	 * @param array $data order (FluentCart's order) and more.
	 */
	public static function after_checkout( $data ) {
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$courier = self::courier_of( $model );

		if ( '' === $courier || 'yes' !== Settings::courier( $courier, 'auto_waybill' ) ) {
			return;
		}

		// Read again: keep_label() saved the draft, and the payment may have changed since FluentCart loaded it.
		$order = Orders::get( Orders::PREFIX . $model->id );

		// A delivery price to be agreed waits for the shop, as on WooCommerce (Method_Loader::label_after_checkout()).
		if ( ! $order || Automation::waybill( $order )[1] || \Nashenski\Pricing\On_Request::in_order( $order ) ) {
			return;
		}

		$waybill = 'Nashenski\\Courier\\' . ucfirst( $courier ) . '\\Waybill';
		$made    = $waybill::create_waybill_on_order( $order->get_id() );

		if ( is_array( $made ) && '' !== (string) ( $made['message'] ?? '' ) ) {
			/* translators: %s: the courier's reason */
			$order->add_order_note( sprintf( __( 'The waybill was not made after checkout: %s Make it in the waybill box.', 'nashenski-commerce' ), $made['message'] ) );
		}
	}

	/**
	 * The hourly check's FluentCart part (Automation::check_shipments()): the next orders after the cursor
	 * that have a waybill, were made in the last 60 days and have no delivery or return noted yet. Each
	 * one goes through Automation::check_order(), whose save moves FluentCart's shipment (Fluent_Shipment).
	 *
	 * @param int   $limit    Most orders to read.
	 * @param float $deadline microtime() after which no further order is read.
	 * @return int The orders read.
	 */
	public static function check_page( $limit, $deadline ) {
		$after = absint( get_option( self::CURSOR_OPTION, 0 ) );
		// A cancelled Econt label leaves its tracking meta empty.
		$rows = OrderMeta::query()->whereIn( 'meta_key', array_column( Tracking_Steps::META, 0 ) )->where( 'meta_value', '!=', '' )->where( 'order_id', '>', $after )->orderBy( 'order_id', 'ASC' )->limit( Automation::PAGE )->get();
		$ids  = self::ids( $rows, 'order_id' );
		$open = $ids ? array_diff(
			self::ids( Order::query()->whereIn( 'id', $ids )->where( 'created_at', '>=', gmdate( 'Y-m-d H:i:s', time() - 60 * DAY_IN_SECONDS ) )->get(), 'id' ),
			self::ids( OrderMeta::query()->whereIn( 'order_id', $ids )->where( 'meta_key', Automation::STATE_META )->get(), 'order_id' )
		) : array();
		$last = $after;
		$read = 0;

		foreach ( $ids as $id ) {
			if ( $read >= $limit ) {
				break;
			}

			$last = $id;

			if ( ! in_array( $id, $open, true ) ) {
				continue;
			}

			$order = Orders::get( Orders::PREFIX . $id );
			++$read;

			// An order deleted since the query counts as read.
			if ( $order ) {
				Automation::check_order( $order );
			}

			if ( microtime( true ) > $deadline ) {
				break;
			}
		}

		// A page read to its end and shorter than a full one is the end of the list: start again at the first order.
		$end = ( ! $ids || end( $ids ) === $last ) && count( $rows ) < Automation::PAGE;

		update_option( self::CURSOR_OPTION, $end ? 0 : $last, false );

		return $read;
	}

	/**
	 * The order ids in a column of FluentCart rows, each once, in their order.
	 *
	 * @param iterable $rows  Rows (FluentCart's Collection).
	 * @param string   $field Column.
	 * @return int[]
	 */
	private static function ids( $rows, $field ) {
		$ids = array();

		foreach ( $rows as $row ) {
			$ids[] = (int) $row->{$field};
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Owner's choice (PLAN D18, off by default): when the hourly check first notes a cash on delivery parcel
	 * delivered, FluentCart's payment is marked paid and the order completed through FluentCart's own code,
	 * as staff do it by hand (a pending payment set to succeeded, then StatusHelper::syncOrderStatuses(), then
	 * the order status change), so FluentCart's paid hooks and emails run. Only an unpaid cash on delivery
	 * order: never one paid online, already paid or cancelled. The pending payment is claimed in one update,
	 * so a second run or staff's own "Mark as paid" cannot pay it twice.
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 */
	public static function paid_on_delivery( $order ) {
		$model = $order->model();

		if ( 'yes' !== Settings::get( 'shipping', 'fluent_cod_paid' ) || 'cod' !== $order->get_payment_method() || Status::ORDER_CANCELED === $model->status ) {
			return;
		}

		try {
			$due     = (int) $model->total_amount - (int) $model->total_paid;
			$charge  = OrderTransaction::query()->where( 'order_id', $model->id )->where( 'transaction_type', Status::TRANSACTION_TYPE_CHARGE )->where( 'status', Status::TRANSACTION_PENDING )->orderBy( 'id', 'ASC' )->first();
			$claimed = $charge && $due > 0 ? OrderTransaction::query()->where( 'id', $charge->id )->where( 'status', Status::TRANSACTION_PENDING )->update(
				array(
					'status' => Status::TRANSACTION_SUCCEEDED,
					'total'  => $due,
				)
			) : 0;

			if ( ! $claimed ) {
				Shop::log( 'Order fc-' . (int) $model->id . ' has no pending cash on delivery payment to mark paid.' );

				return;
			}

			$paid = ( new StatusHelper( $model ) )->syncOrderStatuses( OrderTransaction::query()->where( 'id', $charge->id )->first() );

			OrderResource::updateStatuses(
				array(
					'order'    => $paid ? $paid : $model,
					'statuses' => array( 'order_status' => Status::ORDER_COMPLETED ),
					'action'   => 'change_order_status',
				)
			);
		} catch ( \Throwable $problem ) {
			Shop::log( 'Order fc-' . (int) $model->id . ' could not be marked paid on delivery: ' . $problem->getMessage() );
		}
	}

	/**
	 * Action fluent_cart/loading_app: the label styles and the shared box scripts on FluentCart's admin app,
	 * and each courier's box script, which waybill-fluent.js calls for the boxes FluentCart draws.
	 */
	public static function scripts() {
		$on = self::couriers_on();

		if ( ! $on ) {
			return;
		}

		$assets = nashenski()->base_url() . 'assets/';

		Commerce::label_assets( $assets, false );
		// The texts of the shared box part; each widget brings its courier's entry.
		Tracking_Steps::localize_boxes();
		$needs = array( 'nashenski-waybill-box', 'nashenski-courier-pdf' );

		foreach ( $on as $courier ) {
			wp_enqueue_script( 'nashenski-waybill-' . $courier, $assets . 'js/waybill-' . $courier . '.js', $needs, Commerce::RELEASE, true );
			$needs[] = 'nashenski-waybill-' . $courier;
		}

		wp_enqueue_script( 'nashenski-waybill-fluent', $assets . 'js/waybill-fluent.js', $needs, Commerce::RELEASE, true );
	}

	/**
	 * Action fluent_cart/order_shipment_deleted: staff deleted our shipment in FluentCart while the waybill is
	 * still live at the courier. Only the label box cancels a waybill, so the order's activity says so.
	 *
	 * @param array $data shipment and order (FluentCart's models).
	 */
	public static function shipment_deleted( $data ) {
		$shipment = is_array( $data ) ? ( $data['shipment'] ?? null ) : null;
		$model    = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$courier  = is_object( $shipment ) ? (string) preg_replace( '/^nashenski_/', '', (string) $shipment->carrier_slug ) : '';

		if ( ! is_object( $model ) || ! isset( Tracking_Steps::META[ $courier ] ) || 'nashenski_' . $courier !== (string) $shipment->carrier_slug ) {
			return;
		}

		$order   = Orders::get( Orders::PREFIX . $model->id );
		$numbers = $order ? Automation::waybill( $order )[1] : array();

		if ( $numbers ) {
			/* translators: %s: waybill number */
			$order->add_order_note( sprintf( __( 'Waybill %s is still active at the courier. Cancel it in the waybill box.', 'nashenski-commerce' ), implode( ', ', $numbers ) ) );
		}
	}
}
