<?php
/**
 * BOX NOW label box of the order screen.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Boxnow;

use Nashenski\Core\Registry;
use Nashenski\Packing\Limit_Exceeded;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the BOX NOW label of an order, sends it (one request per box), cancels it and serves the
 * label file. The browser side is assets/js/waybill-boxnow.js.
 */
class Waybill {
	/**
	 * Most units of one order that are packed into boxes automatically.
	 */
	const MAX_AUTO_PACK_UNITS = 200;

	/**
	 * The saved box sizes: compartment 1, 2 and 3.
	 */
	private const SIZES = array( 'small', 'medium', 'large' );

	/**
	 * Volume of the largest compartment, in cm3.
	 */
	private const LARGEST_VOLUME = 89320;

	/**
	 * Locker compartments, smallest first: size => height, width, length in cm. Here and not on Rates, a
	 * WooCommerce shipping method, so FluentCart orders read it too (Rates keeps it as an alias).
	 */
	const LOCKERS = array(
		1 => array( 7, 44, 58 ),
		2 => array( 16, 44, 58 ),
		3 => array( 35, 44, 58 ),
	);

	/** An item with a longer side in cm fits no locker at all. */
	private const MAX_SIDE = 80.78;

	/**
	 * Sides of a product without sizes, in cm.
	 */
	private const MISSING_SIDES = array(
		'height' => 7,
		'width'  => 44,
		'length' => 58,
	);

	/**
	 * A parcel number BOX NOW can have in an address.
	 */
	private const PARCEL = '/^[A-Za-z0-9_-]+$/';

	/**
	 * Hooks the box and its three actions.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );
		add_action( 'wp_ajax_nashenski_waybill_create_boxnow', array( __CLASS__, 'handle_create' ) );
		add_action( 'wp_ajax_nashenski_waybill_cancel_boxnow', array( __CLASS__, 'cancel_waybill' ) );
		add_action( 'wp_ajax_nashenski_waybill_print_boxnow', array( __CLASS__, 'handle_print' ) );
	}

	/**
	 * Adds the box to orders that ship with BOX NOW.
	 */
	public static function register_boxes() {
		\Nashenski\Courier\Waybills::add_box( 'boxnow', __( 'BOX NOW label', 'nashenski-commerce' ), array( __CLASS__, 'print_box' ) );
	}

	/**
	 * Prints the mount point of the box and hands its data to the script.
	 */
	public static function print_box() {
		$order = Orders::get( $GLOBALS['theorder'] ?? get_the_ID() );

		if ( ! $order ) {
			return;
		}

		$data = self::box_data( $order );

		if ( null === $data ) {
			return;
		}

		\Nashenski\Courier\Waybills::print_notes( $order, 'boxnow' );
		echo '<div id="nashenski-waybill-boxnow"></div>';

		// shortcut: this notice is on WooCommerce's order screen only (FluentCart's widget has no place for it; its Create waybill answers with the same text), add it to Fluent_Waybills::widget() if staff miss it there.
		if ( ! $data['waybill']['items'] && ! $data['tracking'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::too_many_units_message() ) . '</p></div>';
		}

		wp_localize_script( 'nashenski-waybill-boxnow', 'nashenskiWaybillBoxnow', array_merge( $data, array( 'nonce' => wp_create_nonce( \Nashenski\Courier\Waybill_Box::NONCE ) ) ) );
	}

	/**
	 * What the box script draws from (window.nashenskiWaybillBoxnow), or null for an order that does not
	 * ship with BOX NOW. WooCommerce's order screen prints it with the page, FluentCart's in its widget.
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return array|null
	 */
	public static function box_data( $order ) {
		if ( ! self::line( $order ) ) {
			return null;
		}

		$label = self::waybill_payload( $order->get_id() );

		return array(
			'waybill'       => $label,
			'extraWaybills' => $order->get_meta( '_nashenski_extra_waybills_boxnow' ),
			'tracking'      => $order->get_meta( '_nashenski_tracking_boxnow' ),
			'pickup'        => self::locker_choice( $order ),
			'payer'         => $order->get_payment_method(),
			'lockerList'    => self::locker_list(),
			'senderLocker'  => $label['origin']['locationId'],
			'originList'    => self::origins(),
			'order'         => $order->get_id(),
			'returns'       => $label['allowReturn'],
			'lockerSize'    => self::compartment( self::box_size() ) ?? 2,
			'text'          => self::texts(),
		);
	}

	/**
	 * Texts of the box.
	 *
	 * @return array
	 */
	protected static function texts() {
		return array(
			'collectFrom'     => __( 'Sender', 'nashenski-commerce' ),
			'deliverTitle'    => __( 'Recipient', 'nashenski-commerce' ),
			'senderPlace'     => __( 'Warehouse or locker', 'nashenski-commerce' ),
			'apm'             => __( 'Locker', 'nashenski-commerce' ),
			'total'           => __( 'Total price', 'nashenski-commerce' ),
			'mayReturn'       => __( 'The parcel may be returned', 'nashenski-commerce' ),
			'refreshTracking' => __( 'Refresh the status', 'nashenski-commerce' ),
			'makeWaybill'     => __( 'Create waybill', 'nashenski-commerce' ),
			'cancelWaybill'   => __( 'Cancel waybill', 'nashenski-commerce' ),
			'label'           => __( 'Label', 'nashenski-commerce' ),
			'selected'        => __( 'Pick one', 'nashenski-commerce' ),
			'choose'          => __( 'Pick one', 'nashenski-commerce' ),
			'boxTitle'        => __( 'Details of the label', 'nashenski-commerce' ),
			'shipmentStatus'  => __( 'Where the parcel is', 'nashenski-commerce' ),
			'lockerBox'       => __( 'Size of the box', 'nashenski-commerce' ),
			'auto'            => __( 'Fit the products into boxes for me', 'nashenski-commerce' ),
			'sizeSmall'       => __( 'Size 1 (small)', 'nashenski-commerce' ),
			'sizeMedium'      => __( 'Size 2 (medium)', 'nashenski-commerce' ),
			'sizeLarge'       => __( 'Size 3 (large)', 'nashenski-commerce' ),
			'parcelTitle'     => __( 'Parcel', 'nashenski-commerce' ),
			'anotherParcel'   => __( 'Add a parcel', 'nashenski-commerce' ),
			'dropParcel'      => __( 'Remove', 'nashenski-commerce' ),
			'weight'          => __( 'Weight', 'nashenski-commerce' ),
			'price'           => __( 'Price', 'nashenski-commerce' ),
			'name'            => __( 'Name', 'nashenski-commerce' ),
		);
	}

	/**
	 * The first BOX NOW shipping line of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WC_Order_Item_Shipping|null
	 */
	private static function line( $order ) {
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			if ( 'nashenski_boxnow' === $line->get_method_id() ) {
				return $line;
			}
		}

		return null;
	}

	/**
	 * The locker the customer chose: saved on the order, or on its BOX NOW shipping line.
	 *
	 * @param \WC_Order $order Order.
	 * @return mixed
	 */
	private static function locker_choice( $order ) {
		$choice = $order->get_meta( '_nashenski_pickup_boxnow' );
		$line   = $choice ? null : self::line( $order );

		return $line ? $line->get_meta( '_nashenski_pickup' ) : $choice;
	}

	/**
	 * The label of an order as BOX NOW takes it.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public static function waybill_payload( $order_id ) {
		$order  = Orders::get( $order_id );
		$amount = 'cod' === $order->get_payment_method() ? $order->get_total() : '0.00';
		$boxes  = $order->get_meta( '_nashenski_parcels_boxnow' );

		return array(
			'orderNumber'         => wp_rand() . '-' . $order_id,
			'origin'              => self::sender_part(),
			'destination'         => self::recipient_part( $order, self::locker_choice( $order ) ),
			'allowReturn'         => Shop::yes( \Nashenski\Core\Settings::get( 'courier_boxnow', 'returns' ) ),
			'invoiceValue'        => $amount,
			'paymentMode'         => 'cod' === $order->get_payment_method() ? 'cod' : 'prepaid',
			'amountToBeCollected' => $amount,
			'items'               => $boxes ? $boxes : self::parcel_items( $order ),
		);
	}

	/**
	 * The shop as sender.
	 *
	 * @return array
	 */
	public static function sender_part() {
		return array(
			'contactName'   => \Nashenski\Core\Settings::get( 'courier_boxnow', 'sender_name' ),
			'contactNumber' => self::normalize_phone( \Nashenski\Core\Text::phone( \Nashenski\Core\Settings::get( 'courier_boxnow', 'sender_phone' ) ) ),
			'contactEmail'  => \Nashenski\Core\Settings::get( 'courier_boxnow', 'sender_email' ),
			// "destionationID-" is how old settings were saved.
			'locationId'    => str_replace( array( 'originID-', 'destionationID-' ), '', \Nashenski\Core\Settings::get( 'courier_boxnow', 'sender_locker' ) ),
		);
	}

	/**
	 * The customer as receiver.
	 *
	 * @param \WC_Order    $order       Order.
	 * @param array|string $cookie_data The locker chosen at checkout.
	 * @return array
	 */
	public static function recipient_part( $order, $cookie_data ) {
		$ships_to = $order->get_shipping_first_name() && $order->get_shipping_last_name() ? 'shipping' : 'billing';
		$phone    = $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();

		return array(
			'contactNumber' => self::normalize_phone( \Nashenski\Core\Text::phone( $phone ) ),
			'contactEmail'  => $order->get_billing_email(),
			'contactName'   => $order->{"get_{$ships_to}_first_name"}() . ' ' . $order->{"get_{$ships_to}_last_name"}(),
			'locationId'    => is_array( $cookie_data ) && isset( $cookie_data['selectedApm'] ) ? $cookie_data['selectedApm'] : '',
		);
	}

	/**
	 * A Bulgarian number that starts with 0, in the international form.
	 *
	 * @param string $phone Phone.
	 * @return string
	 */
	public static function normalize_phone( $phone ) {
		return '+359' . substr( $phone, 1 );
	}

	/**
	 * The saved box size: auto, small, medium or large.
	 *
	 * @return string
	 */
	public static function box_size() {
		$size = \Nashenski\Core\Settings::get( 'courier_boxnow', 'default_box' );

		return $size ? $size : 'auto';
	}

	/**
	 * Compartment number of a saved box size; null for "auto" and for a size BOX NOW does not have.
	 *
	 * @param string $size Saved size.
	 * @return int|null
	 */
	private static function compartment( $size ) {
		$at = array_search( $size, self::SIZES, true );

		return false === $at ? null : $at + 1;
	}

	/**
	 * Shown when an order is too big to be packed automatically.
	 *
	 * @return string
	 */
	public static function too_many_units_message() {
		/* translators: %d: number of units */
		return sprintf( __( 'This order has more than %d units, so it is not packed into BOX NOW boxes automatically. Add the boxes by hand.', 'nashenski-commerce' ), self::MAX_AUTO_PACK_UNITS );
	}

	/**
	 * The boxes of an order, by the saved box size. No boxes when the order is too big.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function parcel_items( $order ) {
		$size = self::box_size();

		if ( 'auto' !== $size ) {
			return self::pack_one_box( $order, $size );
		}

		try {
			return self::split_into_boxes( $order );
		} catch ( Limit_Exceeded $too_many ) {
			return array();
		}
	}

	/**
	 * Height, width and length of a product in cm, as BOX NOW sizes them.
	 *
	 * @param object|false $product Product; false when it was deleted.
	 * @param string       $unit    Dimension unit of the store.
	 * @return array Size, volume and oversize flag.
	 */
	private static function measure( $product, $unit ) {
		$sides = self::MISSING_SIDES;

		foreach ( $sides as $side => $missing ) {
			$own = $product ? $product->{"get_$side"}() : 0;

			if ( $own ) {
				$sides[ $side ] = Shop::cm( (float) $own, $product, $unit );
			}
		}

		return self::item_box_size( $sides['height'], $sides['width'], $sides['length'] );
	}

	/**
	 * The smallest locker an item fits, side by side without turning it. Sides in cm (Rates::item_box_size()).
	 *
	 * @param mixed $height Height.
	 * @param mixed $width  Width.
	 * @param mixed $length Length.
	 * @return array oversize, volume, size, and max_side for an item that fits no locker.
	 */
	public static function item_box_size( $height, $width, $length ) {
		$sides = array( $height, $width, $length );

		$item = array( 'oversize' => false );

		foreach ( $sides as $side ) {
			// A missing side: the item counts as a medium compartment.
			if ( ! is_numeric( $side ) || 0.0 === (float) $side ) {
				return $item + array(
					'volume' => array_product( self::LOCKERS[2] ),
					'size'   => 2,
				);
			}
		}

		$item['volume'] = $length * $width * $height;

		foreach ( self::LOCKERS as $size => $limits ) {
			if ( $height <= $limits[0] && $width <= $limits[1] && $length <= $limits[2] ) {
				return $item + array( 'size' => $size );
			}
		}

		$longest = max( $sides );

		return array( 'oversize' => $longest > self::MAX_SIDE ) + $item + array(
			'size'     => 3,
			'max_side' => $longest,
		);
	}

	/**
	 * Locker size for a volume in cubic cm (Rates::item_box_size_by_volume()).
	 *
	 * @param mixed $volume Volume.
	 * @return int
	 */
	public static function item_box_size_by_volume( $volume ) {
		foreach ( self::LOCKERS as $size => $limits ) {
			if ( $volume <= array_product( $limits ) ) {
				return $size;
			}
		}

		// Kept as it always was: more than the largest locker counts as a medium one.
		return 2;
	}

	/**
	 * Weight of one unit in kg; 1 kg when the product has none or was deleted.
	 *
	 * @param object|false $product Product.
	 * @return float|int
	 */
	private static function weigh( $product ) {
		return $product && $product->get_weight() ? Shop::kg( $product ) : 1;
	}

	/**
	 * A box as BOX NOW takes it.
	 *
	 * @param string[]  $names       Product names in the box.
	 * @param float|int $weight      Weight in kg.
	 * @param int|null  $compartment Compartment number.
	 * @return array
	 */
	private static function box( $names, $weight, $compartment ) {
		return array(
			'name'            => implode( '; ', $names ),
			'weight'          => $weight,
			'value'           => '0.00',
			'compartmentSize' => $compartment,
		);
	}

	/**
	 * Packs the units one after another: a box takes units while their volume fits the largest
	 * compartment, and a unit that fits no compartment gets a box of its own.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 * @throws Limit_Exceeded When the order has more units than MAX_AUTO_PACK_UNITS.
	 */
	public static function split_into_boxes( $order ) {
		$lines = self::units( $order );
		$units = 0;

		foreach ( $lines as $line ) {
			$units += max( 0, ceil( (float) $line['quantity'] ) );

			if ( $units > self::MAX_AUTO_PACK_UNITS ) {
				throw new Limit_Exceeded( 'Order has too many units to pack automatically.' );
			}
		}

		$unit   = get_option( 'woocommerce_dimension_unit' );
		$packed = array();
		$open   = -1;

		foreach ( $lines as $line ) {
			$product = $line['product'];
			$size    = self::measure( $product, $unit );
			$weight  = self::weigh( $product );
			$name    = \Nashenski\Core\Text::for_label( $line['name'] );
			$alone   = $size['oversize'] || $size['volume'] > self::LARGEST_VOLUME;

			for ( $done = 0; $done < $line['quantity']; $done++ ) {
				if ( $open < 0 || $alone || $packed[ $open ]['volume'] + $size['volume'] > self::LARGEST_VOLUME ) {
					$packed[ ++$open ] = array(
						'names'  => array(),
						'weight' => 0,
						'volume' => 0,
						'size'   => 1,
					);
				}

				$packed[ $open ]['names'][] = $name;
				$packed[ $open ]['weight'] += $weight;
				$packed[ $open ]['volume'] += $size['volume'];
				$packed[ $open ]['size']    = max( $packed[ $open ]['size'], $size['size'] );
			}
		}

		$boxes  = array();
		$fluent = $order instanceof \Nashenski\Store\Fluent_Order;

		foreach ( $packed as $box ) {
			$compartment = self::item_box_size_by_volume( $box['volume'] );
			// A FluentCart box also needs the compartment its tallest unit fits: the checkout offered lockers by it (Checkout::package_size()).
			$boxes[] = self::box( $box['names'], $box['weight'], $fluent ? max( $compartment, $box['size'] ) : $compartment );
		}

		return $boxes;
	}

	/**
	 * The whole order in one box of the saved size.
	 *
	 * @param \WC_Order $order    Order.
	 * @param string    $box_size small, medium or large.
	 * @return array
	 */
	public static function pack_one_box( $order, $box_size ) {
		$names  = array();
		$weight = 0;

		foreach ( self::units( $order ) as $line ) {
			$names[] = \Nashenski\Core\Text::for_label( $line['name'] );
			$weight += self::weigh( $line['product'] ) * $line['quantity'];
		}

		return array( self::box( $names, $weight, self::compartment( $box_size ) ) );
	}

	/**
	 * What the packers take from an order: a WooCommerce order's lines, a FluentCart order's boxes as its
	 * checkout packed them (Fluent_Order::package()).
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return array[] product, name and quantity of each.
	 */
	private static function units( $order ) {
		$units = array();

		// instanceof and not Orders::is_fluent(): it loads no class, so the WooCommerce path needs none.
		if ( $order instanceof \Nashenski\Store\Fluent_Order ) {
			foreach ( $order->package()['contents'] as $row ) {
				$units[] = array(
					'product'  => $row['data'],
					'name'     => $row['data']->get_name(),
					'quantity' => $row['quantity'],
				);
			}

			return $units;
		}

		foreach ( $order->get_items() as $line ) {
			$units[] = array(
				'product'  => $line->get_product(),
				'name'     => $line->get_name(),
				'quantity' => $line['quantity'],
			);
		}

		return $units;
	}

	/**
	 * Every BOX NOW locker.
	 *
	 * @return array|null
	 */
	public static function locker_list() {
		return Places::of( 'lockers' )->locker_list();
	}

	/**
	 * The warehouses and lockers the shop may send from.
	 *
	 * @return array
	 */
	public static function origins() {
		return array_values( (array) Places::of( 'origins' )->origins() );
	}

	/**
	 * Makes the label of an order from its own data (checkout, orders list, automation).
	 *
	 * @param int|string $order_id Order id.
	 * @return array|null Label and reply, or a message; null without an order, a BOX NOW line or a locker.
	 */
	public static function create_waybill( $order_id = '' ) {
		$order  = $order_id ? Orders::get( $order_id ) : false;
		$choice = $order && self::line( $order ) ? self::locker_choice( $order ) : null;

		// The checkout calls every courier that makes labels, whatever the order ships with.
		if ( empty( $choice['selectedApm'] ) ) {
			return null;
		}

		$label = self::waybill_payload( $order->get_id() );
		$sent  = $order->get_meta( '_nashenski_waybill_boxnow' );

		// A checkout run again (a declined card, then cash on delivery or another locker): submit_waybill() refuses a second label, so the staff hear of the old one.
		if ( self::parcels( $order->get_meta( '_nashenski_tracking_boxnow' ) ) && is_array( $sent ) && self::sends( $sent ) !== self::sends( $label ) ) {
			$order->add_order_note( __( 'The BOX NOW label was made before the order changed (payment or locker). Check it on the order screen: cancel it and make a new one.', 'nashenski-commerce' ) );
		}

		return self::submit_waybill( $label, $order );
	}

	/**
	 * What a label means for the shopper: the locker, cash on delivery or not, and the amount.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	private static function sends( $label ) {
		return array(
			(string) ( $label['destination']['locationId'] ?? '' ),
			(string) ( $label['paymentMode'] ?? '' ),
			number_format( (float) ( $label['amountToBeCollected'] ?? 0 ), 2, '.', '' ),
		);
	}

	/**
	 * Makes the label of a new order.
	 *
	 * @param int $order_id Order id.
	 * @return array|null
	 */
	public static function create_waybill_on_order( $order_id ) {
		return self::create_waybill( $order_id );
	}

	/**
	 * Makes the label the box asks for: the order's label with the sender, locker, boxes, amount
	 * and returns chosen there.
	 */
	public static function handle_create() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order       = \Nashenski\Core\Request::label_order();
		$label       = self::waybill_payload( $order->get_id() );
		$origin      = \Nashenski\Core\Request::label( 'origin', array() );
		$destination = \Nashenski\Core\Request::label( 'destination', array() );
		$boxes       = \Nashenski\Core\Request::label( 'items', null );
		$amount      = \Nashenski\Core\Request::label( 'collect_amount', null );
		$returns     = \Nashenski\Core\Request::label( 'may_return', null );

		if ( isset( $origin['id'] ) ) {
			$label['origin']['locationId'] = $origin['id'];
		}

		if ( isset( $destination['id'] ) ) {
			$label['destination']['locationId'] = $destination['id'];
		}

		if ( null !== $boxes ) {
			$label['items'] = array();

			foreach ( is_array( $boxes ) ? $boxes : array() as $box ) {
				$box                    = (array) $box;
				$box['weight']          = (float) ( $box['weight'] ?? 0 );
				$box['compartmentSize'] = (int) ( $box['compartmentSize'] ?? 0 );
				$label['items'][]       = $box;
			}

			// Kept for the next label of this order; saved with the order when BOX NOW takes this one.
			$order->update_meta_data( '_nashenski_parcels_boxnow', $label['items'] );
		}

		if ( null !== $amount ) {
			$amount                       = is_scalar( $amount ) ? str_replace( ',', '.', (string) $amount ) : '';
			$collect                      = is_numeric( $amount ) && $amount > 0;
			$label['paymentMode']         = $collect ? 'cod' : 'prepaid';
			$label['invoiceValue']        = $collect ? number_format( (float) $amount, 2, '.', '' ) : '0.00';
			$label['amountToBeCollected'] = $label['invoiceValue'];
		}

		if ( null !== $returns ) {
			$label['allowReturn'] = Shop::yes( $returns );
		}

		wp_send_json_success( $label['items'] ? self::submit_waybill( $label, $order ) : array( 'message' => self::too_many_units_message() ) );
	}

	/**
	 * Asks BOX NOW for one parcel.
	 *
	 * @param array $label Label with the box of that parcel.
	 * @return array The reply; a message when BOX NOW did not answer.
	 */
	private static function ask( $label ) {
		$client = nashenski()->services()->get( Registry::BOXNOW_API );
		$reply  = $client->send_request( $client::PATH_WAYBILL_CREATE, $label );

		return is_array( $reply ) ? $reply : array( 'message' => __( 'BOX NOW did not answer. Check the connection settings and try again.', 'nashenski-commerce' ) );
	}

	/**
	 * Asks BOX NOW for one parcel; the reply comes in the shape of an HTTP response.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	public static function post_waybill( $label ) {
		return array( 'body' => wp_json_encode( self::ask( $label ) ) );
	}

	/**
	 * Sends each label and sorts the answers.
	 *
	 * @param array $labels Labels, each with one box, keyed by the number of the box.
	 * @return array The labels BOX NOW made, and the refusals as texts.
	 */
	private static function send_each( $labels ) {
		$made    = array();
		$refused = array();

		foreach ( $labels as $number => $label ) {
			$reply = self::ask( $label );

			if ( isset( $reply['message'] ) ) {
				/* translators: 1: number of the box, 2: what BOX NOW answered */
				$refused[] = sprintf( __( 'Box %1$d was not sent: %2$s', 'nashenski-commerce' ), $number, $reply['message'] );
			} else {
				$made[] = array(
					'label'          => $label,
					'shipmentStatus' => $reply,
				);
			}
		}

		return array( $made, $refused );
	}

	/**
	 * Sends the labels of the boxes after the first one and saves the ones BOX NOW made.
	 *
	 * @param array     $other_labels Labels, each with one box.
	 * @param \WC_Order $order        Order.
	 * @return array Label and reply of each parcel made.
	 */
	public static function submit_extra_waybills( $other_labels, $order ) {
		list( $made ) = self::send_each( $other_labels );

		$order->update_meta_data( '_nashenski_extra_waybills_boxnow', $made );
		$order->save();

		return $made;
	}

	/**
	 * Parcel numbers of a BOX NOW reply.
	 *
	 * @param mixed $reply Reply.
	 * @return array
	 */
	private static function parcels( $reply ) {
		$parcels = is_array( $reply ) && isset( $reply['parcels'] ) && is_array( $reply['parcels'] ) ? $reply['parcels'] : array();

		return array_values( array_filter( array_column( $parcels, 'id' ), 'is_scalar' ) );
	}

	/**
	 * Sends a label: the first box first, then one request for every other box. Cash on delivery
	 * can not be split, because every parcel would collect the whole amount.
	 *
	 * @param array     $label Label with all boxes.
	 * @param \WC_Order $order Order.
	 * @return array Label, reply and other labels; or a message.
	 */
	public static function submit_waybill( $label, $order ) {
		return \Nashenski\Courier\Waybills::send_once( $order, 'boxnow', fn() => self::send_label( $label, $order ) );
	}

	/**
	 * The work of submit_waybill(), under its lock.
	 *
	 * @param array     $label Label with all boxes.
	 * @param \WC_Order $order Order.
	 * @return array Label, reply and other labels; or a message.
	 */
	private static function send_label( $label, $order ) {
		// No second parcel from a checkout run again (retried card payment) or a stale page; a cancel leaves only live parcels here.
		if ( self::parcels( $order->get_meta( '_nashenski_tracking_boxnow' ) ) ) {
			return array( 'message' => __( 'This order already has a BOX NOW label. Cancel it to make a new one.', 'nashenski-commerce' ) );
		}

		$label = apply_filters( 'nashenski_waybill_request', $label, $order, 'boxnow' );
		$boxes = array_values( (array) ( $label['items'] ?? array() ) );

		if ( count( $boxes ) > 1 && 'cod' === ( $label['paymentMode'] ?? '' ) ) {
			return array( 'message' => __( 'A cash on delivery label takes one box only. Put everything in one box, or clear the amount.', 'nashenski-commerce' ) );
		}

		$reply = self::ask( array( 'items' => array_slice( $boxes, 0, 1 ) ) + $label );

		if ( isset( $reply['message'] ) ) {
			$data = array( 'message' => $reply['message'] );
		} else {
			$data    = array(
				'label'          => $label,
				'shipmentStatus' => $reply,
			);
			$numbers = self::parcels( $reply );
			$others  = array();

			foreach ( array_slice( $boxes, 1, null, true ) as $at => $box ) {
				$others[ $at + 1 ] = array(
					'orderNumber' => $label['orderNumber'] . '-' . ( $at + 1 ),
					'items'       => array( $box ),
				) + $label;
			}

			if ( $others ) {
				list( $data['otherLabels'], $refused ) = self::send_each( $others );

				$order->update_meta_data( '_nashenski_extra_waybills_boxnow', $data['otherLabels'] );

				foreach ( $data['otherLabels'] as $other ) {
					$numbers = array_merge( $numbers, self::parcels( $other['shipmentStatus'] ) );
				}

				if ( $refused ) {
					$data['warning'] = implode( ' ', $refused );
				}
			}

			$order->update_meta_data( '_nashenski_waybill_boxnow', $label );
			$order->update_meta_data( '_nashenski_tracking_boxnow', $reply );
			$order->save();
			\Nashenski\Courier\Waybills::add_note( $order, 'BOX NOW', 'created', $numbers );
		}

		do_action( 'nashenski_waybill_created', $data, $order, 'boxnow' );

		return $data;
	}

	/**
	 * Cancels the parcels of the order at BOX NOW. A parcel BOX NOW does not cancel stays on the
	 * order, with the answer as the error.
	 */
	public static function cancel_waybill() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order  = \Nashenski\Core\Request::label_order();
		$client = nashenski()->services()->get( Registry::BOXNOW_API );

		if ( ! $client->access_token() ) {
			wp_send_json_error( array( 'message' => __( 'BOX NOW did not answer. Check the connection settings and try again.', 'nashenski-commerce' ) ) );
		}

		$labels    = array_merge(
			array(
				array(
					'label'          => $order->get_meta( '_nashenski_waybill_boxnow' ),
					'shipmentStatus' => $order->get_meta( '_nashenski_tracking_boxnow' ),
				),
			),
			array_filter( (array) $order->get_meta( '_nashenski_extra_waybills_boxnow' ), 'is_array' )
		);
		$kept      = array();
		$cancelled = array();
		$errors    = array();
		$reply     = null;

		foreach ( $labels as $label ) {
			$left = array();

			foreach ( (array) ( $label['shipmentStatus']['parcels'] ?? array() ) as $parcel ) {
				$number = is_array( $parcel ) && isset( $parcel['id'] ) && is_scalar( $parcel['id'] ) ? (string) $parcel['id'] : '';

				if ( ! preg_match( self::PARCEL, $number ) ) {
					continue;
				}

				$reply = $client->send_request( '/api/v1/parcels/' . $number . ':cancel', array() );

				// False: no answer, so the parcel may still be live. An empty good cancel is null.
				if ( false === $reply || ( is_array( $reply ) && isset( $reply['message'] ) ) ) {
					$left[]   = $parcel;
					$errors[] = false === $reply ? __( 'BOX NOW did not answer. Check the connection settings and try again.', 'nashenski-commerce' ) : $reply['message'];
				} else {
					$cancelled[] = $number;
				}
			}

			if ( $left ) {
				$label['shipmentStatus']['parcels'] = $left;
				$kept[]                             = $label;
			}
		}

		$first = array_shift( $kept );

		$order->update_meta_data( '_nashenski_tracking_boxnow', $first ? $first['shipmentStatus'] : '' );
		$order->update_meta_data( '_nashenski_extra_waybills_boxnow', $kept ? $kept : '' );
		$order->update_meta_data( '_nashenski_tracking_log_boxnow', '' );
		$order->save();

		if ( $cancelled || ! $errors ) {
			\Nashenski\Courier\Waybills::add_note( $order, 'BOX NOW', 'deleted', $cancelled );
		}

		if ( $errors ) {
			wp_send_json_error( array( 'message' => implode( ' ', array_unique( $errors ) ) ) );
		}

		wp_send_json_success( $reply );
	}

	/**
	 * Sends the label file of a parcel to the browser.
	 */
	public static function handle_print() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_die( esc_html__( 'This link has expired. Reload the order page and try again.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
		\Nashenski\Courier\Waybill_Box::check_download( current_user_can( 'manage_woocommerce' ) );

		$parcel = \Nashenski\Core\Request::label( 'parcel_id' );

		if ( ! is_string( $parcel ) || ! preg_match( self::PARCEL, $parcel ) ) {
			wp_die( esc_html__( 'Invalid parcel number.', 'nashenski-commerce' ), '', array( 'response' => 400 ) );
		}

		$file = (string) nashenski()->services()->get( Registry::BOXNOW_API )->send_request( '/api/v1/parcels/' . $parcel . '/label.pdf', array(), 'GET', true );

		if ( '' === $file ) {
			\Nashenski\Courier\Waybill_Box::no_file( 'BOX NOW' );
		}

		\Nashenski\Courier\Waybills::download_send( '', $parcel . '.pdf', 'application/pdf', true, $file );
	}
}
