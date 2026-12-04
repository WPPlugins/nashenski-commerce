<?php
/**
 * The Econt label box on the order screen: its page data, the label Econt gets, delete and status.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Econt;

use Nashenski\Courier\Fee;
use Nashenski\Courier\Econt\Service_Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Econt labels made by staff in the order screen box, and by the shop without it (checkout, order
 * list, automation).
 */
class Waybill {

	/**
	 * The four detail fields of a door address.
	 */
	private const DETAILS = array( 'blockNumber', 'entranceNumber', 'floorNumber', 'apartmentNumber' );

	/**
	 * Order meta: the body of the last label Econt accepted (or the one the checkout prepared).
	 */
	private const LABEL_META = '_nashenski_waybill_econt';

	/**
	 * Order meta: Econt's reply to the last label.
	 */
	private const STATUS_META = '_nashenski_tracking_econt';

	/**
	 * Order meta: the delivery choice (office or address) saved with the order.
	 */
	private const CHOICE_META = '_nashenski_pickup_econt';

	/**
	 * Registers the box, its three requests and the pack weight rule.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );

		add_action( 'wp_ajax_nashenski_waybill_create_econt', array( __CLASS__, 'create_waybill' ) );
		add_action( 'wp_ajax_nashenski_waybill_cancel_econt', array( __CLASS__, 'cancel_waybill' ) );
		add_action( 'wp_ajax_nashenski_tracking_refresh_econt', array( __CLASS__, 'refresh_tracking' ) );
		foreach ( array( 'nashenski_rate_request', 'nashenski_waybill_request', 'nashenski_waybill_update_request' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'enforce_min_kg' ), 30, 3 );
		}
	}

	/**
	 * The texts for a failed request.
	 *
	 * @param string $key Which one.
	 * @return string
	 */
	private static function text( $key ) {
		switch ( $key ) {
			case 'refused':
				return __( 'Econt did not accept the label. Check the order details and try again.', 'nashenski-commerce' );
			case 'no_label':
				return __( 'This order has no Econt label.', 'nashenski-commerce' );
			case 'not_deleted':
				return __( 'Econt did not delete the label. Try again in a moment.', 'nashenski-commerce' );
			case 'no_status':
				return __( 'Econt did not send the shipment status. Try again in a moment.', 'nashenski-commerce' );
			case 'bad_sender':
				return __( 'The sender address is not in your Econt profile. Choose another one.', 'nashenski-commerce' );
			case 'no_town':
				return __( 'Econt does not know this town. Check the town and region of the order.', 'nashenski-commerce' );
			case 'choose_type':
				return __( 'Choose a delivery type.', 'nashenski-commerce' );
			case 'choose_office':
				return __( 'Choose an office for the delivery.', 'nashenski-commerce' );
			case 'choose_street':
				return __( 'Choose a street for the delivery.', 'nashenski-commerce' );
			case 'choose_payer':
				return __( 'Choose who pays for the delivery.', 'nashenski-commerce' );
			default:
				return __( 'Choose a shipment type.', 'nashenski-commerce' );
		}
	}

	/**
	 * Econt's own words for an error, or the fallback when it sent none. Texts are joined with "; ";
	 * a text that ends with a colon ("sender: ") introduces the next one and stays glued to it.
	 *
	 * @param mixed  $error    Econt error (type, message, innerErrors), a plain text, or anything else.
	 * @param string $fallback Text when Econt gave no reason.
	 * @return string
	 */
	private static function reason( $error, $fallback ) {
		$client = Places::of( 'api' );
		$texts  = is_string( $error ) ? array( $error ) : ( is_array( $error ) ? $client::record_error( $error ) : array() );
		$parts  = array();
		$open   = false;

		foreach ( $texts as $text ) {
			if ( ! is_scalar( $text ) || '' === trim( (string) $text ) ) {
				continue;
			}
			if ( $open ) {
				$parts[ count( $parts ) - 1 ] .= trim( (string) $text );
			} else {
				$parts[] = ltrim( (string) $text );
			}
			$open = ':' === substr( rtrim( (string) $text ), -1 );
		}

		$parts = array_map( 'trim', $parts );

		return $parts ? implode( '; ', $parts ) : $fallback;
	}

	/**
	 * The delivery choice saved with the order: on the order, else on its Econt shipping line, else ''.
	 *
	 * @param \WC_Order $order Order.
	 * @return array|string
	 */
	private static function saved_choice( $order ) {
		$choice = $order->get_meta( self::CHOICE_META );

		if ( empty( $choice ) ) {
			$choice = '';
			foreach ( $order->get_items( 'shipping' ) as $line ) {
				$on_line = 'nashenski_econt' === $line->get_method_id() ? $line->get_meta( '_nashenski_pickup' ) : '';
				$choice  = empty( $on_line ) ? $choice : $on_line;
			}
		}

		return $choice;
	}

	/**
	 * Whether the order is paid on delivery: its payment method (staff may change it after checkout),
	 * else what the saved choice says.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function pays_on_delivery( $order ) {
		$method = (string) $order->get_payment_method();

		if ( '' === $method ) {
			$choice = self::saved_choice( $order );
			$method = is_array( $choice ) && isset( $choice['payment'] ) ? $choice['payment'] : '';
		}

		return 'cod' === $method;
	}

	/**
	 * The number of the label Econt holds for the order, or ''.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function label_number( $order ) {
		$status = $order->get_meta( self::STATUS_META );
		$number = is_array( $status ) && isset( $status['label']['shipmentNumber'] ) ? $status['label']['shipmentNumber'] : '';

		return is_scalar( $number ) ? (string) $number : '';
	}

	/**
	 * Adds the box to the screen of an order that ships with Econt.
	 */
	public static function register_boxes() {
		\Nashenski\Courier\Waybills::add_box( 'econt', __( 'Econt label', 'nashenski-commerce' ), array( __CLASS__, 'print_box' ) );
	}

	/**
	 * Prints the mount point of the box and the data its script draws from.
	 */
	public static function print_box() {
		global $post;
		$order = isset( $GLOBALS['theorder'] ) && is_object( $GLOBALS['theorder'] ) ? $GLOBALS['theorder'] : \Nashenski\Store\Orders::get( $post ? $post->ID : 0 );

		if ( ! $order ) {
			return;
		}

		$data = self::box_data( $order );

		if ( null === $data ) {
			return;
		}

		\Nashenski\Courier\Waybills::print_notes( $order, 'econt' );
		echo '<div id="nashenski-waybill-econt"></div>';

		wp_localize_script( 'nashenski-waybill-econt', 'nashenskiWaybillEcont', array_merge( $data, array( 'nonce' => wp_create_nonce( \Nashenski\Courier\Waybill_Box::NONCE ) ) ) );
	}

	/**
	 * What the box script draws from (window.nashenskiWaybillEcont), or null for an order that does not
	 * ship with Econt. WooCommerce's order screen prints it with the page, FluentCart's in its widget.
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return array|null
	 */
	public static function box_data( $order ) {
		$ours = false;

		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$ours = $ours || 'nashenski_econt' === $line->get_method_id();
		}
		if ( ! $ours ) {
			return null;
		}

		$choice = self::saved_choice( $order );
		$saved  = $order->get_meta( self::LABEL_META );
		$label  = is_array( $saved ) && ! empty( $saved['label'] ) ? $saved['label'] : self::draft_label( $order, is_array( $choice ) ? $choice : array() );
		$place  = self::receiver_place( $order );

		return array(
			'order'              => $order->get_id(),
			'payer'              => $order->get_payment_method(),
			'waybill'            => $label,
			'pickup'             => $choice,
			'tracking'           => \Nashenski\Courier\Pdf_Proxy::status( 'econt', $order->get_meta( self::STATUS_META ) ),
			'sender'             => self::sender_data(),
			'offices'            => $place['offices'],
			'streets'            => $place['streets'],
			'parcelKinds'        => \Nashenski\Core\Lists::select_rows( self::parcel_kinds() ),
			'parcelChecks'       => \Nashenski\Core\Lists::select_rows( \Nashenski\Core\Lists::parcel_checks() ),
			'parcelCheck'        => self::parcel_check( $label ),
			'invoiceAsReference' => self::invoice_as_reference(),
			'invoiceReference'   => self::invoice_reference( $order->get_id() ),
			'feeNotice'          => Fee::receiver_notice( $order ),
			'text'               => self::texts(),
		);
	}

	/**
	 * The offices, streets and quarters of the receiver's town, for the selects of the box. Empty
	 * lists when Econt does not know the town.
	 *
	 * @param \WC_Order $order Order.
	 * @return array offices and streets.
	 */
	private static function receiver_place( $order ) {
		$from    = \Nashenski\Courier\Waybills::ships_elsewhere( $order ) ? 'shipping' : 'billing';
		$country = $order->{"get_{$from}_country"}();
		$towns   = Places::of( 'towns' );
		$regions = $towns->regions( $country );
		$found   = $towns->towns_filtered( $order->{"get_{$from}_city"}(), $regions[ $order->{"get_{$from}_state"}() ] ?? null, $country, $order->{"get_{$from}_postcode"}() );
		$key     = $found['city_key'] ?? false;
		$place   = array(
			'offices' => array(),
			'streets' => array(),
		);

		if ( false === $key || ! isset( $found['cities'][ $key ]['id'] ) ) {
			return $place;
		}

		$offices          = Places::of( 'offices' )->offices( $found['cities'][ $key ]['id'], $country );
		$place['offices'] = $offices['offices'] ?? array();
		$place['streets'] = array_merge(
			\Nashenski\Core\Lists::select_rows( Checkout::streets_matching( '', $key, $found['cities'] ), true, array( 'type' => 'streets' ) ),
			\Nashenski\Core\Lists::select_rows( Checkout::quarters_matching( '', $key, $found['cities'] ), true, array( 'type' => 'quarters' ) )
		);

		return $place;
	}

	/**
	 * The sender settings and the choices of the "Pick up from" selects.
	 *
	 * @return array
	 */
	protected static function sender_data() {
		$town    = \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office_town' );
		$offices = empty( $town ) ? array() : Places::of( 'offices' )->office_choices( $town );

		return array(
			'type'          => \Nashenski\Core\Settings::get( 'courier_econt', 'sender_kind' ),
			'chosenOffice'  => \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office' ),
			'offices'       => ( $offices['shops'] ?? array() ) + ( $offices['aps'] ?? array() ),
			'chosenAddress' => \Nashenski\Core\Settings::get( 'courier_econt', 'sender_address' ),
			'ownAddresses'  => Places::of( 'account' )->address_choices(),
		);
	}

	/**
	 * Econt's shipment types.
	 *
	 * @return array
	 */
	protected static function parcel_kinds() {
		return array(
			'PACK'           => __( 'Pack shipment', 'nashenski-commerce' ),
			'DOCUMENT'       => __( 'Document shipment', 'nashenski-commerce' ),
			'PALLET'         => __( 'Pallet shipment', 'nashenski-commerce' ),
			'CARGO'          => __( 'Cargo shipment', 'nashenski-commerce' ),
			'DOCUMENTPALLET' => __( 'Document and pallet shipment', 'nashenski-commerce' ),
		);
	}

	/**
	 * The review and test choice a label carries: test, review or no.
	 *
	 * @param array $label Label.
	 * @return string
	 */
	protected static function parcel_check( $label ) {
		if ( empty( $label['payAfterAccept'] ) ) {
			return 'no';
		}

		return empty( $label['payAfterTest'] ) ? 'review' : 'test';
	}

	/**
	 * The texts of the box.
	 *
	 * @return array
	 */
	protected static function texts() {
		return array(
			'boxTitle'          => __( 'Details of the label', 'nashenski-commerce' ),
			'collectFrom'       => __( 'Pick up from', 'nashenski-commerce' ),
			'deliverTo'         => __( 'Deliver to', 'nashenski-commerce' ),
			'office'            => __( 'Office', 'nashenski-commerce' ),
			'automat'           => __( 'Automat', 'nashenski-commerce' ),
			'address'           => __( 'Address', 'nashenski-commerce' ),
			'choose'            => __( 'Pick one', 'nashenski-commerce' ),
			'streetOrQuarter'   => __( 'Street/Quarter', 'nashenski-commerce' ),
			'streetNumber'      => __( 'Street number', 'nashenski-commerce' ),
			'needStreetNumber'  => __( 'Enter the street number.', 'nashenski-commerce' ),
			'blockNumber'       => __( 'Block', 'nashenski-commerce' ),
			'entranceNumber'    => __( 'Entrance', 'nashenski-commerce' ),
			'needQuarterDetail' => __( 'Enter a block, an entrance, a floor or an apartment.', 'nashenski-commerce' ),
			'floorNumber'       => __( 'Floor', 'nashenski-commerce' ),
			'apartmentNumber'   => __( 'Apartment', 'nashenski-commerce' ),
			// The box does not show the next four; they keep their 0.21 keys.
			'selected'          => __( 'Already chosen', 'nashenski-commerce' ),
			'blVhEt'            => __( 'bl. vh. et.', 'nashenski-commerce' ),
			'other'             => __( 'Something else', 'nashenski-commerce' ),
			'packCount'         => __( 'Number of parcels', 'nashenski-commerce' ),
			'parcelKind'        => __( 'Kind of shipment', 'nashenski-commerce' ),
			'parcel'            => __( 'Parcel', 'nashenski-commerce' ),
			'anotherParcel'     => __( 'Add a parcel', 'nashenski-commerce' ),
			'dropParcel'        => __( 'Remove', 'nashenski-commerce' ),
			'length'            => __( 'Length', 'nashenski-commerce' ),
			'width'             => __( 'Width', 'nashenski-commerce' ),
			'height'            => __( 'Height', 'nashenski-commerce' ),
			'weight'            => __( 'Weight', 'nashenski-commerce' ),
			'cd'                => __( 'Cash on delivery amount', 'nashenski-commerce' ),
			'insuredValue'      => __( 'Declared value of the parcel', 'nashenski-commerce' ),
			'description'       => __( 'What is inside', 'nashenski-commerce' ),
			'invoiceAsRef'      => __( 'Invoice number', 'nashenski-commerce' ),
			'whoPays'           => __( 'Who pays the delivery', 'nashenski-commerce' ),
			'receiver'          => __( 'Recipient', 'nashenski-commerce' ),
			'sender'            => __( 'Sender', 'nashenski-commerce' ),
			'shopPrice'         => __( 'Price set by the shop', 'nashenski-commerce' ),
			'checkBeforePaying' => __( 'Review and test before paying', 'nashenski-commerce' ),
			'allowPartial'      => __( 'Allow partial delivery', 'nashenski-commerce' ),
			'makeWaybill'       => __( 'Create waybill', 'nashenski-commerce' ),
			'changeWaybill'     => __( 'Change the label', 'nashenski-commerce' ),
			'refreshTracking'   => __( 'Refresh the status', 'nashenski-commerce' ),
			'cancelWaybill'     => __( 'Cancel waybill', 'nashenski-commerce' ),
			'copyJson'          => __( 'Copy as JSON', 'nashenski-commerce' ),
			'copiedJson'        => __( 'The label is copied, in the form the Econt API takes.', 'nashenski-commerce' ),
			'label'             => __( 'Label', 'nashenski-commerce' ),
			'default'           => __( 'Usual size', 'nashenski-commerce' ),
			'trackingTitle'     => __( 'Where the parcel is', 'nashenski-commerce' ),
			'time'              => __( 'When', 'nashenski-commerce' ),
			'event'             => __( 'Stage', 'nashenski-commerce' ),
			'details'           => __( 'What happened', 'nashenski-commerce' ),
		);
	}

	/**
	 * The label an order starts from when the checkout prepared none (a quick or admin order): one
	 * pack with the weight of the products, the receiver, and cash on delivery when the order has it.
	 *
	 * @param \WC_Order $order       Order.
	 * @param array     $cookie_data The saved delivery choice.
	 * @return array
	 */
	protected static function draft_label( $order, $cookie_data ) {
		$names   = array();
		$weight  = 0;
		$weighed = false;

		foreach ( $order->get_items() as $item ) {
			$names[] = $item->get_name();
			$product = $item->get_product();

			if ( $product && (float) $product->get_weight() > 0 ) {
				$weight += \Nashenski\Store\Shop::kg( $product ) * (float) $item->get_quantity();
				$weighed = true;
			}
		}

		$weight   = $weighed ? max( 0.1, $weight ) : 1;
		$receiver = array(
			'name'   => empty( $cookie_data['receiver'] ) ? $order->get_formatted_shipping_full_name() : $cookie_data['receiver'],
			'phones' => array( empty( $cookie_data['phone'] ) ? $order->get_billing_phone() : $cookie_data['phone'] ),
		);
		$label    = array(
			'receiverClient'      => $receiver + array( 'juridicalEntity' => false ),
			'receiverAgent'       => $receiver,
			'packCount'           => 1,
			'shipmentType'        => 'PACK',
			'packs'               => array(
				array(
					'width'  => 17,
					'height' => 17,
					'length' => 17,
					'weight' => $weight,
				),
			),
			'weight'              => $weight,
			'shipmentDescription' => \Nashenski\Core\Text::for_label( implode( ', ', $names ), 500 ),
			'services'            => array(),
		);

		if ( ! empty( $cookie_data['selectedOffice'] ) ) {
			$label['receiverOfficeCode'] = $cookie_data['selectedOffice'];
		}
		if ( 'shop' === Fee::payer( $order ) ) {
			$label['paymentSenderMethod'] = Places::of( 'account' )->sender_pay_method();
		} else {
			$label['paymentReceiverMethod'] = 'cash';
		}
		if ( 'cod' === $order->get_payment_method() ) {
			$label['services'] = array(
				'cdType'     => 'get',
				'cdAmount'   => self::order_cod_amount( $order ),
				'cdCurrency' => $order->get_currency(),
			);
		}

		return $label;
	}

	/**
	 * Box request: makes the label, or changes the one Econt already has.
	 */
	public static function create_waybill() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order  = \Nashenski\Core\Request::label_order();
		$type   = \Nashenski\Core\Request::label( 'type', array() );
		$type   = isset( $type['id'] ) && is_string( $type['id'] ) ? $type['id'] : '';
		$office = \Nashenski\Core\Request::label( 'office', array() );
		$kind   = \Nashenski\Core\Request::label( 'shipmentType', array() );
		$sender = self::chosen_sender();
		$choice = \Nashenski\Core\Request::label( 'pickup', array() );
		$wrong  = '';

		// Every choice the label needs is checked before anything is saved or sent.
		if ( ! in_array( $type, array( 'office', 'automat', 'address' ), true ) ) {
			$wrong = 'choose_type';
		} elseif ( 'address' !== $type && ( ! isset( $office['code'] ) || '' === $office['code'] ) ) {
			$wrong = 'choose_office';
		} elseif ( '' === self::label_mode() ) {
			$wrong = 'choose_payer';
		} elseif ( empty( $kind['id'] ) || ! is_string( $kind['id'] ) ) {
			$wrong = 'choose_shipment';
		} elseif ( $sender && 'address' === $sender[0] && ! is_array( self::profile_address( $sender[1] ) ) ) {
			$wrong = 'bad_sender';
		}
		if ( '' !== $wrong ) {
			wp_send_json_error( array( 'message' => self::text( $wrong ) ) );
		}

		if ( 'address' === $type ) {
			$choice = self::door_choice( $choice );
		} else {
			$choice['type']                = $type;
			$choice['selectedOffice']      = $office['code'];
			$choice['selectedOfficeIsAPS'] = $office['isAPS'] ?? '';
		}

		$label = self::with_receiver( \Nashenski\Core\Request::label( 'waybill', array() ), $choice, $order );
		if ( null === $label ) {
			wp_send_json_error( array( 'message' => self::text( 'no_town' ) ) );
		}

		// The choice is saved before Econt answers: the pay options below read it from the order.
		$order->update_meta_data( self::CHOICE_META, $label['choice'] );
		$order->save();

		$label = self::change_sender( $label['label'] );
		$label = self::change_pay_options( $label, $order->get_id() );
		$label = self::change_payer( $label );
		$label = self::change_parcel_checks( $label );
		$label = self::change_contact( $label, $order->get_id() );
		$label = self::change_declared_value( $label );
		$label = self::change_kg( $label );

		$label['shipmentType'] = strtolower( $kind['id'] );

		wp_send_json_success( self::submit_waybill( $label, $order->get_id() ) );
	}

	/**
	 * The saved choice as the box changed it for a door delivery: the street, its number and the
	 * detail fields. The old one-line details of the choice count only while it has no detail field
	 * filled: once it has, clearing the fields in the box clears the line too.
	 *
	 * @param array $choice The choice the box sent back.
	 * @return array
	 */
	private static function door_choice( $choice ) {
		$had_details = Checkout::has_street_parts( $choice );

		$choice['type']            = 'address';
		$choice['selectedAddress'] = \Nashenski\Core\Request::label( 'door_street' );
		$choice['streetNumber']    = \Nashenski\Core\Request::label( 'streetNumber' );
		$choice['other']           = $had_details ? '' : \Nashenski\Core\Request::label( 'other' );

		foreach ( self::DETAILS as $detail ) {
			$choice[ $detail ] = \Nashenski\Core\Request::label( $detail );
		}

		return $choice;
	}

	/**
	 * Puts the receiver's office or door address of a delivery choice in the label.
	 *
	 * @param array     $label  Label.
	 * @param array     $choice Delivery choice: type, office or street, details, town.
	 * @param \WC_Order $order  Order.
	 * @return array|null The label and the choice (its details as one line), or null when Econt does
	 *                    not know the town of a door delivery.
	 */
	private static function with_receiver( $label, $choice, $order ) {
		unset( $label['receiverOfficeCode'], $label['receiverAddress'] );

		if ( in_array( $choice['type'] ?? '', array( 'office', 'automat' ), true ) ) {
			$label['receiverDeliveryType'] = 'office';
			if ( isset( $choice['selectedOffice'] ) && '' !== $choice['selectedOffice'] ) {
				$label['receiverOfficeCode'] = $choice['selectedOffice'];
			}

			return compact( 'label', 'choice' );
		}

		$place   = self::destination( $order, $choice );
		$towns   = Places::of( 'towns' );
		$regions = $towns->regions( $place['country_code'] );
		$found   = $towns->towns_filtered( $place['name'], $regions[ $place['region'] ] ?? null, $place['country_code'], $place['post_code'] );
		$key     = $found['city_key'] ?? false;

		if ( false === $key || ! isset( $found['cities'][ $key ] ) ) {
			return null;
		}

		$address = array( 'city' => $found['cities'][ $key ] );
		$street  = is_array( $choice['selectedAddress'] ?? null ) ? $choice['selectedAddress'] : array();
		$number  = trim( (string) ( $choice['streetNumber'] ?? '' ) );
		$kind    = $street['type'] ?? '';
		unset( $address['city']['servingOffices'] );

		if ( 'streets' === $kind ) {
			$address['street'] = $street['label'] ?? '';
			if ( '' !== $number ) {
				$address['num'] = $number;
			}
		} elseif ( 'quarters' === $kind ) {
			$address['quarter'] = $street['label'] ?? '';
		}

		// What the customer added at checkout joins the details, except after an old one-line text of a street: it is in that text already.
		$extra = 'quarters' === $kind || Checkout::has_street_parts( $choice ) || '' === trim( (string) ( $choice['other'] ?? '' ) );
		$line  = Checkout::compose_other( $choice, $extra ? array( $choice['otherField'] ?? '' ) : array() );

		if ( '' !== $line ) {
			$address['other'] = $line;
		}

		$choice['other']               = $line;
		$label['receiverDeliveryType'] = 'door';
		$label['receiverAddress']      = $address;

		return compact( 'label', 'choice' );
	}

	/**
	 * Where the order goes: country, town, region and postcode, from the delivery choice first and
	 * from the order's shipping and billing address after it.
	 *
	 * @param \WC_Order    $order  Order.
	 * @param array|string $choice Delivery choice.
	 * @return array country_code, name, region, post_code.
	 */
	private static function destination( $order, $choice ) {
		$place = array();

		foreach (
			array(
				'country_code' => 'country',
				'name'         => 'city',
				'region'       => 'state',
				'post_code'    => 'postcode',
			) as $key => $field
		) {
			$place[ $key ] = '';
			if ( 'postcode' !== $field && is_array( $choice ) && ! empty( $choice[ $field ] ) ) {
				$place[ $key ] = $choice[ $field ];
				continue;
			}
			foreach ( array( 'shipping', 'billing' ) as $from ) {
				$place[ $key ] = '' === (string) $place[ $key ] ? $order->{"get_{$from}_{$field}"}() : $place[ $key ];
			}
		}

		return $place;
	}

	/**
	 * The sender the box asks for: its type (office or address) and the office id or the index of
	 * the profile address. Null when the box sent none, so the saved settings decide.
	 *
	 * @return array|null
	 */
	private static function chosen_sender() {
		$type  = \Nashenski\Core\Request::label( 'sender_kind' );
		$value = \Nashenski\Core\Request::label( 'sender_place' );

		return in_array( $type, array( 'office', 'address' ), true ) && is_string( $value ) && '' !== $value ? array( $type, $value ) : null;
	}

	/**
	 * An address of the Econt profile.
	 *
	 * @param mixed $index Its index in the profile.
	 * @return array|string The address record, or '' when the profile has none at that index.
	 */
	private static function profile_address( $index ) {
		$profile = Places::of( 'account' )->account_data();

		return is_scalar( $index ) && isset( $profile['addresses'][ $index ] ) && is_array( $profile['addresses'][ $index ] ) ? $profile['addresses'][ $index ] : '';
	}

	/**
	 * Puts the sender in a label: the profile's client, the contact of the settings, and the office
	 * or address the box chose, else the saved one.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	public static function change_sender( $label ) {
		$profile = Places::of( 'account' )->account_data();
		$chosen  = self::chosen_sender();

		$label['senderClient'] = $profile['client'] ?? array();
		$label['senderAgent']  = array(
			'name'   => \Nashenski\Core\Settings::get( 'courier_econt', 'sender_name' ),
			'phones' => array( \Nashenski\Core\Settings::get( 'courier_econt', 'sender_phone' ) ),
		);

		if ( $chosen && 'address' === $chosen[0] ) {
			$label['senderAddress'] = self::profile_address( $chosen[1] );
			unset( $label['senderOfficeCode'] );

			return $label;
		}

		$label['senderAddress'] = $chosen ? '' : self::sender_address_part();

		if ( $chosen || 'office' === \Nashenski\Core\Settings::get( 'courier_econt', 'sender_kind' ) ) {
			$label['senderOfficeCode'] = str_replace( 'officeID-', '', $chosen ? $chosen[1] : (string) \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office' ) );
		}

		return $label;
	}

	/**
	 * The sender address of the settings: the chosen address of the Econt profile, or '' when the
	 * shop sends from an office.
	 *
	 * @return array|string
	 */
	public static function sender_address_part() {
		$index = \Nashenski\Core\Settings::get( 'courier_econt', 'sender_address' );

		if ( 'address' !== \Nashenski\Core\Settings::get( 'courier_econt', 'sender_kind' ) || '' === (string) $index ) {
			return '';
		}

		return self::profile_address( $index );
	}

	/**
	 * Sets the weight of a label to the sum of its packs, or to the default when it has none.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	public static function change_kg( $label ) {
		$packs = isset( $label['packs'] ) && is_array( $label['packs'] ) ? $label['packs'] : array();

		if ( ! $packs ) {
			$label['weight'] = apply_filters( 'nashenski_waybill_default_weight', 0.100, 'econt' );

			return $label;
		}

		$label['weight'] = 0.0;
		foreach ( $packs as $pack ) {
			$label['weight'] += (float) ( $pack['weight'] ?? 0 );
		}

		return $label;
	}

	/**
	 * Raises every pack of a request that is lighter than Econt's smallest weight, and sets the
	 * weight of the label to the sum.
	 *
	 * @param array  $request_body Request with a label.
	 * @param mixed  $context      The shipping method or the order that asks, or nothing.
	 * @param string $courier      Courier the hook fired for.
	 * @return array
	 */
	public static function enforce_min_kg( $request_body, $context = null, $courier = 'econt' ) {
		if ( 'econt' !== $courier ) {
			return $request_body;
		}
		if ( ! isset( $request_body['label'] ) || ! is_array( $request_body['label'] ) ) {
			return $request_body;
		}

		$least = (float) apply_filters( 'nashenski_waybill_min_weight', 0.100, 'econt' );
		$label = $request_body['label'];
		$light = function ( $weight ) use ( $least ) {
			return ! is_numeric( $weight ) || (float) $weight < $least;
		};

		if ( ! empty( $label['packs'] ) && is_array( $label['packs'] ) ) {
			$sum = 0.0;
			foreach ( $label['packs'] as $at => $pack ) {
				if ( ! is_array( $pack ) ) {
					continue;
				}
				if ( $light( $pack['weight'] ?? null ) ) {
					$label['packs'][ $at ]['weight'] = $least;
				}
				$sum += (float) $label['packs'][ $at ]['weight'];
			}
			$label['weight'] = round( $sum, 3 );
		} elseif ( isset( $label['weight'] ) && $light( $label['weight'] ) ) {
			$label['weight'] = $least;
		}

		$request_body['label'] = $label;

		return $request_body;
	}

	/**
	 * What the courier collects on delivery: the order total, without the delivery when the customer
	 * pays it to the courier. A text with the store's decimals and no thousands separator.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function order_cod_amount( $order ) {
		$delivery = 'shop' === Fee::payer( $order ) ? 0 : (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();

		return \Nashenski\Store\Shop::decimal( (float) $order->get_total() - $delivery );
	}

	/**
	 * Makes the prices of a packing list add up to the cash on delivery amount, so Econt takes the
	 * label, when that amount is the order's own. The difference goes over the product lines in
	 * proportion to their price; the delivery line stays. A list that cannot be balanced, and an
	 * amount the order does not explain, come back unchanged.
	 *
	 * @param array $lines        Packing list lines with a price.
	 * @param mixed $cd_amount    Cash on delivery amount of the label.
	 * @param mixed $order_amount What the order says the courier collects; null skips that check.
	 * @return array
	 */
	public static function balance_packing_list( $lines, $cd_amount, $order_amount = null ) {
		$cents = function ( $amount ) {
			return (int) round( (float) $amount * 100 );
		};

		if ( empty( $lines ) || ! is_array( $lines ) || ! is_numeric( $cd_amount ) || abs( (float) $cd_amount ) >= 1e12 ) {
			return $lines;
		}
		if ( null !== $order_amount && ( ! is_numeric( $order_amount ) || $cents( $order_amount ) !== $cents( $cd_amount ) ) ) {
			return $lines;
		}

		$goods = array();
		$gap   = $cents( $cd_amount );

		foreach ( $lines as $at => $line ) {
			$price = isset( $line['price'] ) && is_numeric( $line['price'] ) ? $cents( $line['price'] ) : 0;
			$gap  -= $price;

			if ( $price > 0 && 'delivery' !== ( $line['inventoryNum'] ?? null ) ) {
				$goods[ $at ] = $price;
			}
		}

		if ( 0 === $gap || ! $goods ) {
			return $lines;
		}

		$whole  = array_sum( $goods );
		$top    = array_search( max( $goods ), $goods, true );
		$prices = array();

		// Each line takes its share and keeps at least a cent; what rounding leaves goes to the dearest line.
		foreach ( $goods as $at => $price ) {
			$prices[ $at ] = max( 1, $price + (int) round( $gap * $price / $whole ) );
		}

		$prices[ $top ] += $gap - ( array_sum( $prices ) - $whole );

		if ( min( $prices ) <= 0 ) {
			return $lines;
		}
		foreach ( $prices as $at => $price ) {
			$lines[ $at ]['price'] = number_format( $price / 100, 2, '.', '' );
		}

		return $lines;
	}

	/**
	 * The invoice number Econt prints for a cash on delivery order: the document number of the
	 * order (or its padded order number) and its date. Empty when no invoice number is used, and
	 * when the money is paid out in an Econt office.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public static function invoice_reference( $order_id ) {
		$order = \Nashenski\Store\Orders::get( $order_id );

		if ( ! $order || ! self::invoice_as_reference() || ! self::pays_on_delivery( $order ) ) {
			return '';
		}

		$profile = Places::of( 'account' )->account_data();
		$chosen  = \Nashenski\Core\Settings::get( 'courier_econt', 'cod_agreement' );

		$listed = false;
		foreach ( (array) ( $profile['cdPayOptions'] ?? array() ) as $way ) {
			$listed = $listed || ( isset( $way['num'] ) && (string) $way['num'] === (string) $chosen && 'office' !== ( $way['method'] ?? '' ) );
		}

		// Only a pay option the profile lists, and not paid out at an office, takes an invoice number.
		if ( ! $listed ) {
			return '';
		}

		$number = (string) $order->get_meta( '_nashenski_receipt_number' );
		if ( '' === $number ) {
			$number = (string) $order->get_order_number();
			$number = str_pad( ctype_digit( $number ) ? $number : (string) $order->get_id(), 10, '0', STR_PAD_LEFT );
		}

		$made = $order->get_date_created();

		return $number . '/' . ( $made ? $made->date( 'd.m.y' ) : wp_date( 'd.m.y' ) );
	}

	/**
	 * Whether a cash on delivery label carries an invoice number (and not a packing list).
	 *
	 * @return bool
	 */
	public static function invoice_as_reference() {
		$way  = \Nashenski\Core\Settings::get( 'courier_econt', 'cod_agreement' );
		$mode = \Nashenski\Core\Settings::get( 'courier_econt', 'paper_document' );

		return ! empty( $way ) && 'no' !== $way && ( empty( $mode ) || 'invoice' === $mode );
	}

	/**
	 * Who pays the courier on the label the box asks for: sender, receiver, or '' when the request
	 * names no payer.
	 *
	 * @return string
	 */
	public static function label_mode() {
		$payer = \Nashenski\Core\Request::label( 'fee_payer', array() );
		$modes = array(
			'sender' => 'sender',
			'buyer'  => 'receiver',
			'fixed'  => 'receiver',
		);

		return isset( $payer['id'] ) && is_string( $payer['id'] ) && isset( $modes[ $payer['id'] ] ) ? $modes[ $payer['id'] ] : '';
	}

	/**
	 * Sets how the money of a cash on delivery order is paid out, with a packing list or an invoice
	 * number, as the settings say. Other orders lose these keys.
	 *
	 * @param array $label    Label.
	 * @param int   $order_id Order id.
	 * @return array
	 */
	protected static function change_pay_options( $label, $order_id ) {
		$order = \Nashenski\Store\Orders::get( $order_id );
		$way   = \Nashenski\Core\Settings::get( 'courier_econt', 'cod_agreement' );

		if ( isset( $label['services'] ) && ! is_array( $label['services'] ) ) {
			$label['services'] = array();
		}
		unset( $label['services']['cdPayOptionsTemplate'], $label['packingListType'], $label['packingList'], $label['instructions'] );

		if ( ! $order || empty( $way ) || 'no' === $way || ! self::pays_on_delivery( $order ) ) {
			return $label;
		}

		$label['services']['cdPayOptionsTemplate'] = $way;

		if ( 'packing_list' === \Nashenski\Core\Settings::get( 'courier_econt', 'paper_document' ) ) {
			unset( $label['services']['invoiceNum'] );
			$label['packingListType'] = 'digital';
			$label['packingList']     = self::balance_packing_list( self::packing_list( $order ), $label['services']['cdAmount'] ?? null, self::order_cod_amount( $order ) );
		} elseif ( self::invoice_as_reference() && empty( $label['services']['invoiceNum'] ) ) {
			$label['services']['invoiceNum'] = self::invoice_reference( $order_id );
		}

		return $label;
	}

	/**
	 * The packing list of an order: its paid product lines, its fees, and the delivery when the shop
	 * collects it. Prices are texts with two decimals, tax included.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function packing_list( $order ) {
		$list = array();
		$row  = function ( $number, $text, $weight, $price ) {
			return array(
				'inventoryNum' => $number,
				'description'  => $text,
				'weight'       => $weight,
				'count'        => 1,
				'price'        => $price,
			);
		};
		$text = function ( $item ) {
			return \Nashenski\Core\Text::for_label( $item->get_name() . ' x ' . $item->get_quantity() );
		};

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( (float) $item->get_total() <= 0 ) {
				continue;
			}
			$product = $item->get_product();
			$weight  = $product && (float) $product->get_weight() > 0 ? \Nashenski\Store\Shop::kg( $product ) * (float) $item->get_quantity() : 0.100;
			$list[]  = $row( $item_id, $text( $item ), number_format( $weight, 3, '.', '' ), \Nashenski\Core\Vat::line_gross( $item ) );
		}

		if ( apply_filters( 'nashenski_rate_basket_with_fees', true ) ) {
			foreach ( $order->get_items( 'fee' ) as $fee_id => $fee ) {
				if ( (float) $fee->get_total() > 0 ) {
					$list[] = $row( $fee_id + 1, $text( $fee ), 0.05, \Nashenski\Core\Vat::line_gross( $fee ) );
				}
			}
		}

		$delivery = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
		if ( $delivery > 0 && 'shop' === Fee::payer( $order ) ) {
			// "Доставка" is printed on the customer's packing list: it is data, not a text of the screen.
			$list[] = $row( 'delivery', 'Доставка', 0.05, number_format( round( $delivery, 8 ), 2, '.', '' ) );
		}

		return $list;
	}

	/**
	 * Sets who pays the courier, as the box chose: the receiver, the sender, or the sender with a
	 * fixed price the receiver pays.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	protected static function change_payer( $label ) {
		$payer = \Nashenski\Core\Request::label( 'fee_payer', array() );
		$payer = $payer['id'] ?? '';
		$price = $label['paymentReceiverAmount'] ?? 0;
		unset( $label['paymentReceiverMethod'], $label['paymentSenderMethod'], $label['paymentReceiverAmount'] );

		if ( 'sender' === $payer || 'fixed' === $payer ) {
			$label['paymentSenderMethod'] = Places::of( 'account' )->sender_pay_method();
		}
		if ( 'buyer' === $payer || 'fixed' === $payer ) {
			$label['paymentReceiverMethod'] = 'cash';
		}
		if ( 'fixed' === $payer ) {
			$label['paymentReceiverAmount'] = $price;
		}

		return $label;
	}

	/**
	 * Sets the review and test services, as the box chose. Partial delivery goes only with "test".
	 *
	 * @param array $label Label.
	 * @return array
	 */
	protected static function change_parcel_checks( $label ) {
		$option = \Nashenski\Core\Request::label( 'parcel_check', array() );
		$option = $option['id'] ?? '';
		unset( $label['partialDelivery'] );

		$label['payAfterAccept'] = 'review' === $option || 'test' === $option;
		$label['payAfterTest']   = 'test' === $option;

		if ( 'test' === $option && \Nashenski\Store\Shop::yes( \Nashenski\Core\Request::label( 'partialDelivery' ) ) ) {
			$label['partialDelivery'] = true;
		}

		return $label;
	}

	/**
	 * Puts the receiver of the order in a label: the person, and the company when the order is for one.
	 *
	 * @param array    $label    Label.
	 * @param int|null $order_id Order id.
	 * @return array
	 */
	protected static function change_contact( $label, $order_id = null ) {
		$order = \Nashenski\Store\Orders::get( $order_id );
		if ( ! $order ) {
			return $label;
		}

		$from   = $order->get_shipping_first_name() && $order->get_shipping_last_name() ? 'shipping' : 'billing';
		$phone  = $order->get_shipping_phone();
		$person = array(
			'name'   => trim( $order->{"get_{$from}_first_name"}() . ' ' . $order->{"get_{$from}_last_name"}() ),
			'email'  => $order->get_billing_email(),
			'phones' => array( $phone ? $phone : $order->get_billing_phone() ),
		);

		$label['receiverAgent']  = $person;
		$label['receiverClient'] = $person + array( 'juridicalEntity' => false ); // Unset, Econt takes a phone on its firm list for a firm.

		if ( $order->get_meta( '_billing_nashenski_is_company' ) ) {
			$label['receiverClient']['juridicalEntity'] = true;
			$label['receiverClient']['molName']         = $order->get_meta( '_billing_nashenski_manager' );
			$label['receiverClient']['name']            = $order->get_billing_company();
			$label['receiverClient']                    = array_merge(
				$label['receiverClient'],
				self::company_numbers( (string) $order->get_meta( '_billing_vat_number' ), $order->get_billing_country(), (string) $order->get_meta( '_billing_nashenski_company_id' ) )
			);
		}

		return $label;
	}

	/**
	 * A company's numbers as Econt takes them: the VAT number apart from its country letters, with the
	 * letters the customer typed (GR as EL), else those of the billing country. Without a VAT number,
	 * the EIK alone.
	 *
	 * @param string $vat     VAT number as typed.
	 * @param string $country Billing country.
	 * @param string $eik     EIK (company id), used without a VAT number.
	 * @return array ein, ddsEin and ddsEinPrefix; only ein, or nothing, without a VAT number.
	 */
	public static function company_numbers( $vat, $country, $eik = '' ) {
		$typed  = str_replace( array( ' ', '-', '_', '.' ), '', strtoupper( (string) $vat ) );
		$number = \Nashenski\Checkout\Vat_Number::clean_vat_number( $typed );

		if ( '' === $number ) {
			$eik = trim( (string) $eik );

			return '' === $eik ? array() : array( 'ein' => $eik );
		}

		return array(
			'ein'          => $number,
			'ddsEin'       => $number,
			'ddsEinPrefix' => \Nashenski\Checkout\Vat_Number::vat_prefix( $number === $typed ? (string) $country : substr( $typed, 0, 2 ) ),
		);
	}

	/**
	 * Sets the declared value the box typed, or removes it when that is not an amount above zero.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	protected static function change_declared_value( $label ) {
		$value = \Nashenski\Core\Request::label( 'declaredValue' );
		$value = is_scalar( $value ) ? str_replace( ',', '.', (string) $value ) : '';
		unset( $label['services']['declaredValueAmount'], $label['services']['declaredValueCurrency'] );

		if ( is_numeric( $value ) && (float) $value > 0 ) {
			$label['services']['declaredValueAmount']   = (float) $value;
			$label['services']['declaredValueCurrency'] = \Nashenski\Store\Shop::currency();
		}

		return $label;
	}

	/**
	 * Cash on delivery as the order is paid now, since staff may change the payment after checkout:
	 * the order's amount when the label has none, nothing to collect for another payment.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function change_cod( $label, $order ) {
		$services = isset( $label['services'] ) && is_array( $label['services'] ) ? $label['services'] : array();

		if ( ! self::pays_on_delivery( $order ) ) {
			unset( $services['cdType'], $services['cdAmount'], $services['cdCurrency'] );
		} elseif ( ! isset( $services['cdAmount'] ) ) {
			$services = array(
				'cdType'     => 'get',
				'cdAmount'   => self::order_cod_amount( $order ),
				'cdCurrency' => $order->get_currency(),
			) + $services;
		}

		if ( $services || isset( $label['services'] ) ) {
			$label['services'] = $services;
		}

		return $label;
	}

	/**
	 * Makes the label of an order without the box: after checkout, from the order list and from the
	 * automation. Uses the label the checkout prepared, else builds one from the order and its saved
	 * delivery choice.
	 *
	 * @param int $order_id Order id.
	 * @return array|null What submit_waybill() returns, a message when the label could not be
	 *                    made, or null when the order has no label and no delivery choice.
	 */
	public static function create_waybill_on_order( $order_id ) {
		try {
			return self::label_without_box( $order_id );
		} catch ( \Throwable $problem ) {
			// The order exists already: a failed label must not break the checkout or the order list.
			\Nashenski\Store\Shop::log( 'Econt label for order #' . ( is_string( $order_id ) ? sanitize_key( $order_id ) : (int) $order_id ) . ' failed: ' . $problem->getMessage() );

			return array( 'message' => self::text( 'refused' ) );
		}
	}

	/**
	 * The work of create_waybill_on_order().
	 *
	 * @param int $order_id Order id.
	 * @return array|null
	 */
	private static function label_without_box( $order_id ) {
		$order = \Nashenski\Store\Orders::get( $order_id );
		if ( ! $order ) {
			return null;
		}

		$saved = $order->get_meta( self::LABEL_META );
		$kept  = array();

		if ( is_array( $saved ) && ! empty( $saved['label'] ) ) {
			$label = $saved['label'];
			$kept  = isset( $saved[ Service_Policy::OVERRIDES ] ) && is_array( $saved[ Service_Policy::OVERRIDES ] ) ? $saved[ Service_Policy::OVERRIDES ] : array();
		} else {
			$choice = self::saved_choice( $order );
			// A FluentCart door order has no street from Econt's list: one that FluentCart's street line names, or none.
			if ( ( ! is_array( $choice ) || empty( $choice['type'] ) ) && \Nashenski\Store\Orders::is_fluent( $order ) ) {
				$choice = self::fluent_door( $order );
				if ( null === $choice ) {
					return array( 'message' => self::text( 'choose_street' ) );
				}
			}
			if ( ! is_array( $choice ) || empty( $choice['type'] ) ) {
				return null;
			}

			$placed = self::with_receiver( self::draft_label( $order, $choice ), $choice, $order );
			if ( null === $placed ) {
				return array( 'message' => self::text( 'no_town' ) );
			}
			$label = $placed['label'];
		}

		// Who sends it and how heavy it is, then how the money comes back and who receives it.
		$label = self::change_kg( self::change_sender( $label ) );
		$label = self::change_contact( self::change_pay_options( self::change_cod( $label, $order ), $order_id ), $order_id );

		// The service rules repair a new label only: a label Econt already has keeps what staff set.
		if ( empty( $order->get_meta( self::STATUS_META ) ) ) {
			$label = Service_Policy::for_order( $label, $order, nashenski()->services(), null, $kept );
		}

		return self::submit_waybill( $label, $order_id );
	}

	/**
	 * The door choice of a FluentCart order, which the box-less label needs: the one street of the town that
	 * FluentCart's street line starts with, its number, and the rest of the line and the second line as the
	 * details. Null when Econt does not know the town or the words name no street or several.
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return array|null
	 */
	private static function fluent_door( $order ) {
		$from  = \Nashenski\Courier\Waybills::ships_elsewhere( $order ) ? 'shipping' : 'billing';
		$parts = \Nashenski\Courier\Picker_Lists::street_parts( $order->{"get_{$from}_address_1"}() );
		$rows  = array_values( array_filter( self::receiver_place( $order )['streets'], fn( $row ) => 'streets' === $row['type'] ) );
		$at    = \Nashenski\Courier\Picker_Lists::one_street( array_column( $rows, 'label' ), $parts[0] );

		return null === $at ? null : array(
			'type'            => 'address',
			'selectedAddress' => $rows[ $at ],
			'streetNumber'    => $parts[1],
			'other'           => trim( $parts[2] . ' ' . $order->{"get_{$from}_address_2"}() ),
		);
	}

	/**
	 * Sends a label to Econt: a new one, or a change of the one the order has. A label Econt takes
	 * is saved on the order with Econt's reply; anything else is a message and saves nothing.
	 *
	 * @param array $label    Label.
	 * @param int   $order_id Order id.
	 * @return array shipmentStatus and label, or message.
	 */
	public static function submit_waybill( $label, $order_id ) {
		$order = \Nashenski\Store\Orders::get( $order_id );

		return \Nashenski\Courier\Waybills::send_once( $order, 'econt', fn() => self::send_label( $label, $order ) );
	}

	/**
	 * The work of submit_waybill(), under its lock.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array shipmentStatus and label, or message.
	 */
	private static function send_label( $label, $order ) {
		$order_id = $order->get_id();
		$client   = Places::of( 'api' );
		$exists   = ! empty( $order->get_meta( self::STATUS_META ) );
		$request  = array( 'label' => $label );

		$request['label']['holidayDeliveryDay'] = 'workday';

		if ( $exists ) {
			$request['label']['shipmentNumber'] = self::label_number( $order );

			$request = apply_filters( 'nashenski_waybill_update_request', $request, $order, 'econt' );
			$send    = fn( $request ) => $client->send_waybill( 'update', $request );
		} else {
			unset( $request['label']['shipmentNumber'] );
			$request['mode'] = 'create';
			$request         = apply_filters( 'nashenski_waybill_request', $request, $order, 'econt' );
			$send            = fn( $request ) => $client->send_waybill( 'create', $request, self::destination( $order, self::saved_choice( $order ) ) );
		}

		$reply = $send( $request );
		$cash  = self::credit_refused( $request['label'], $reply );
		if ( $cash ) {
			$request['label']['paymentSenderMethod'] = 'cash';
			$reply                                   = $send( $request );
		}

		$reply  = \Nashenski\Courier\Pdf_Proxy::status( 'econt', $reply );
		$number = is_array( $reply ) && isset( $reply['label']['shipmentNumber'] ) && is_scalar( $reply['label']['shipmentNumber'] ) ? (string) $reply['label']['shipmentNumber'] : '';

		if ( '' === $number ) {
			$data = array( 'message' => self::reason( is_array( $reply ) && isset( $reply['type'] ) ? $reply : null, self::text( 'refused' ) ) );
		} else {
			$request['label']['shipmentNumber'] = $reply['label']['shipmentNumber'];
			$data                               = array(
				'shipmentStatus' => $reply,
				'label'          => $request['label'],
			);

			$order->update_meta_data( self::LABEL_META, $request );
			$order->update_meta_data( self::STATUS_META, $reply );
			$order->save();

			\Nashenski\Courier\Waybills::add_note( $order, 'Econt', $exists ? 'updated' : 'created', $number );
			if ( $cash ) {
				$order->add_order_note( __( 'Econt refused payment on credit, so this label is paid in cash. Without a credit agreement with Econt, choose "In cash" in the Econt settings.', 'nashenski-commerce' ) );
			}
			Fee::label_made( $order, self::label_mode() );
			self::sync_order_delivery_price( $reply, $order_id, $label );
		}

		do_action( 'nashenski_waybill_created', $data, $order, 'econt' );

		return $data;
	}

	/**
	 * Whether Econt refused a label because the shop pays on credit without a credit agreement
	 * ("Посочили сте грешен клиентски номер за платец подател"); such a label is sent again in cash.
	 *
	 * @param array $label Label as sent.
	 * @param mixed $reply Econt's reply.
	 * @return bool
	 */
	public static function credit_refused( $label, $reply ) {
		if ( 'credit' !== ( $label['paymentSenderMethod'] ?? '' ) || ! is_array( $reply ) || ! empty( $reply['label']['shipmentNumber'] ) ) {
			return false;
		}

		return false !== mb_stripos( implode( ' ', Api::record_error( $reply ) ), 'платец подател' );
	}

	/**
	 * After a label made in the box for a cash on delivery order: the shipping price of the order
	 * follows what the receiver pays (Econt's price, the fixed price, or nothing when the sender
	 * pays), unless the order keeps its total.
	 *
	 * @param array $response     Econt's reply.
	 * @param int   $order_id     Order id.
	 * @param array $request_body The label, before the filters.
	 */
	protected static function sync_order_delivery_price( $response, $order_id, $request_body = array() ) {
		$payer = \Nashenski\Core\Request::label( 'fee_payer', array() );
		$order = \Nashenski\Store\Orders::get( $order_id );

		// A FluentCart order keeps the total and the fee its checkout set (its fixed price would reach \WC_Tax).
		if ( empty( $payer['id'] ) || ! $order || 'cod' !== $order->get_payment_method() || \Nashenski\Store\Orders::is_fluent( $order ) ) {
			return;
		}

		$rate  = apply_filters( 'nashenski_rate_flat_vat', 20, $order->get_shipping_country(), 'econt' );
		$fee   = 0;
		$price = 0;

		if ( 'buyer' === $payer['id'] ) {
			$fee   = $response['label']['receiverDueAmount'] ?? 0;
			$price = \Nashenski\Core\Vat::net_price( $fee, $rate );
		} elseif ( 'fixed' === $payer['id'] && ! empty( $request_body['paymentReceiverAmount'] ) ) {
			// The shop's typed fee: split at the delivery's own rate, so the order line keeps it.
			$fee   = $request_body['paymentReceiverAmount'];
			$price = \Nashenski\Core\Vat::net_price( $fee, apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::order_delivery_percent( $order ), $order->get_shipping_country(), 'econt' ) );
		}

		if ( Fee::keep_total( $order, $fee ) ) {
			return;
		}

		$price = apply_filters( 'nashenski_waybill_order_price', $price, $order, array( 'fee_payer' => $payer ), $response, $request_body, 'econt' );

		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$line->set_total( $price );
			$line->calculate_taxes();
			$line->save();
		}

		$order->calculate_shipping();
		$order->calculate_totals();
		$order->save();
	}

	/**
	 * Box request: asks Econt where the shipment of the order is and saves the answer.
	 */
	public static function refresh_tracking() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order = \Nashenski\Core\Request::label_order();
		$saved = self::fetch_tracking( $order );

		if ( is_string( $saved ) ) {
			wp_send_json_error( array( 'message' => $saved ) );
		}

		wp_send_json_success(
			array(
				'shipmentStatus' => $saved['label'],
				'shipment'       => \Nashenski\Courier\Tracking_Steps::box_steps( $order, 'econt', self::label_number( $order ) ),
			)
		);
	}

	/**
	 * Asks Econt where the order's shipment is and saves the answer on the order (only when it
	 * changed). For the box button and the hourly check.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $save  Save the order here; false when the caller saves it once (the hourly check).
	 * @return array|string The saved data, or why Econt gave none.
	 */
	public static function fetch_tracking( $order, $save = true ) {
		$saved  = $order->get_meta( self::STATUS_META );
		$number = self::label_number( $order );

		if ( '' === $number ) {
			return self::text( 'no_label' );
		}

		$client = Places::of( 'api' );
		$reply  = $client->send_request( $client::PATH_TRACKING, array( 'shipmentNumbers' => array( $number ) ) );

		// Econt answers a list of shipments under one key; each has a status or an error.
		$list  = is_array( $reply ) ? reset( $reply ) : null;
		$first = is_array( $list ) ? reset( $list ) : null;

		if ( ! is_array( $first ) || empty( $first['status'] ) || ! is_array( $first['status'] ) ) {
			return self::reason( is_array( $first ) && isset( $first['error'] ) ? $first['error'] : ( is_array( $reply ) && isset( $reply['type'] ) ? $reply : null ), self::text( 'no_status' ) );
		}

		$old            = $saved;
		$saved          = is_array( $saved ) ? $saved : array();
		$saved['label'] = $first['status'];
		$saved          = \Nashenski\Courier\Pdf_Proxy::status( 'econt', $saved );

		if ( $saved !== $old ) {
			$order->update_meta_data( self::STATUS_META, $saved );
			if ( $save ) {
				$order->save();
			}
		}

		return $saved;
	}

	/**
	 * Box request: deletes the label of the order at Econt. The order loses it only when Econt did.
	 */
	public static function cancel_waybill() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order  = \Nashenski\Core\Request::label_order();
		$number = self::label_number( $order );

		if ( '' === $number ) {
			wp_send_json_error( array( 'message' => self::text( 'no_label' ) ) );
		}

		$reply   = Places::of( 'api' )->send_waybill( 'delete', array( 'shipmentNumbers' => array( $number ) ) );
		$results = is_array( $reply ) && isset( $reply['results'] ) && is_array( $reply['results'] ) ? $reply['results'] : null;
		$refusal = null;

		foreach ( (array) $results as $result ) {
			$refusal = null === $refusal && ! empty( $result['error'] ) ? $result['error'] : $refusal;
		}
		if ( null === $results || null !== $refusal ) {
			wp_send_json_error( array( 'message' => self::reason( null === $results && is_array( $reply ) && isset( $reply['type'] ) ? $reply : $refusal, self::text( 'not_deleted' ) ) ) );
		}

		$order->update_meta_data( self::STATUS_META, '' );
		$order->save();
		\Nashenski\Courier\Waybills::add_note( $order, 'Econt', 'deleted', $number );

		wp_send_json_success( $reply );
	}
}
