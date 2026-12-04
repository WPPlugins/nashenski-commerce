<?php
/**
 * Pigeon Express label box of the order screen.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Pigeon;

use Nashenski\Core\Registry;
use Nashenski\Courier\Fee;
use Nashenski\Courier\Pigeon\Payment;
use Nashenski\Core\Transliterator;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the Pigeon Express label of an order from the label saved at checkout and what the staff
 * choose in the box, sends it, cancels it, asks for its status and serves the label file. The money
 * rules are in Shipping\Pigeon\Payment; the browser side is assets/js/waybill-pigeon.js.
 */
class Waybill {
	/**
	 * The "test" setting => the Pigeon Express service it turns on. Here and not on Rates, a WooCommerce
	 * shipping method, so FluentCart orders read it too (Rates keeps it as an alias).
	 */
	const VIEW_CODES = array(
		'review' => 'shipment_review',
		'yes'    => 'shipment_test_before_payment',
	);

	/**
	 * The services that are on or off for every label: Pigeon's code (the one in ID_CHECK in its own
	 * case) => the key of its setting in the courier_pigeon area.
	 */
	private const SERVICES = array(
		'paper_return_receipt'                   => 'service_paper_receipt',
		'return_receipt'                         => 'service_receipt',
		'service_return_documents'               => 'service_return_papers',
		'id_verification_and_document_signature' => 'service_id_check',
		'cod_card_fee'                           => 'service_cod_card_fee',
	);

	/**
	 * Pigeon writes this service code with capitals.
	 */
	private const ID_CHECK = 'ID_verification_and_document_signature';

	/**
	 * What a delivery type needs from the box: the key of its request field, and the id prefix.
	 */
	private const CHOICES = array(
		'office'  => array( 'id', 'officeID-' ),
		'locker'  => array( 'id', 'lockerID-' ),
		'address' => array( 'orig_key', 'street-' ),
	);

	/**
	 * Hooks the box, its four actions and the lightest parcel of a price request.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );
		add_action( 'wp_ajax_nashenski_waybill_create_pigeon', array( __CLASS__, 'create_waybill' ) );
		add_action( 'wp_ajax_nashenski_tracking_refresh_pigeon', array( __CLASS__, 'refresh_tracking' ) );
		add_action( 'wp_ajax_nashenski_waybill_cancel_pigeon', array( __CLASS__, 'cancel_waybill' ) );
		add_action( 'wp_ajax_nashenski_waybill_print_pigeon', array( __CLASS__, 'handle_print' ) );
		add_filter( 'nashenski_rate_request', array( __CLASS__, 'enforce_min_kg' ), 30, 3 );
	}

	/**
	 * Adds the box to orders that ship with Pigeon Express.
	 */
	public static function register_boxes() {
		\Nashenski\Courier\Waybills::add_box( 'pigeon', __( 'Pigeon Express', 'nashenski-commerce' ), array( __CLASS__, 'print_box' ) );
	}

	/**
	 * Prints the mount point of the box and hands its data to the script.
	 */
	public static function print_box() {
		$order = Orders::get( $GLOBALS['theorder'] ?? get_the_ID() );

		if ( ! $order ) {
			return;
		}

		try {
			$data = self::box_data( $order );
		} catch ( \InvalidArgumentException $refused ) {
			echo '<p class="notice notice-error">' . esc_html( $refused->getMessage() ) . '</p>';

			return;
		}

		if ( null === $data ) {
			return;
		}

		\Nashenski\Courier\Waybills::print_notes( $order, 'pigeon' );
		echo '<div id="nashenski-waybill-pigeon"></div>';

		wp_localize_script( 'nashenski-waybill-pigeon', 'nashenskiWaybillPigeon', array_merge( $data, array( 'nonce' => wp_create_nonce( \Nashenski\Courier\Waybill_Box::NONCE ) ) ) );
	}

	/**
	 * What the box script draws from (window.nashenskiWaybillPigeon), or null for an order that does not
	 * ship with Pigeon Express. WooCommerce's order screen prints it with the page, FluentCart's in its widget.
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return array|null
	 * @throws \InvalidArgumentException When the saved payer or cash on delivery amount is not valid.
	 */
	public static function box_data( $order ) {
		$line = Payment::shipping_item( $order );

		if ( ! $line ) {
			return null;
		}

		$saved  = $order->get_meta( '_nashenski_waybill_pigeon' );
		$start  = Payment::defaults( $order, $saved ? $saved : array() );
		$choice = $order->get_meta( '_nashenski_pickup_pigeon' );
		// The town of the order decides the offices and streets, whatever the checkout cookie held.
		$choice = array_merge( Payment::cookie( $choice ? $choice : $line->get_meta( '_nashenski_pickup' ) ), self::receiver_place( $order ) );

		return array(
			// A made label shows what was sent, not the amount the order would collect now.
			'waybill'     => '' !== self::shipment( $order ) && is_array( $saved ) ? $saved : $start['label'],
			'tracking'    => $order->get_meta( '_nashenski_tracking_pigeon' ),
			'trackingLog' => $order->get_meta( '_nashenski_tracking_log_pigeon' ),
			'pickup'      => $choice,
			'flatPrice'   => $start['fixedPrice'],
			'flatPriceOn' => $start['fixedPriceEnabled'],
			'payer'       => $order->get_payment_method(),
			'sender'      => self::sender_data(),
			'offices'     => self::offices( $order ),
			'lockers'     => self::lockers( $order ),
			'streets'     => self::streets( $choice, $order ),
			'order'       => $order->get_id(),
			'parcelCheck' => self::parcel_check( $start['label'] ),
			'text'        => self::texts(),
			'feeNotice'   => Fee::receiver_notice( $order ),
			// A FluentCart order keeps its checkout total, so the shop's own price is not offered (Payment::request() refuses it).
		) + ( Orders::is_fluent( $order ) ? array( 'noShopPrice' => true ) : array() );
	}

	/**
	 * Texts of the box.
	 *
	 * @return array
	 */
	protected static function texts() {
		$street = __( 'Street/Quarter', 'nashenski-commerce' );
		$status = __( 'Refresh the status', 'nashenski-commerce' );

		return array(
			'refreshTracking'     => $status,
			'updateLabel'         => $status,
			'makeWaybill'         => __( 'Create waybill', 'nashenski-commerce' ),
			'cancelWaybill'       => __( 'Cancel waybill', 'nashenski-commerce' ),
			'label'               => __( 'Label', 'nashenski-commerce' ),
			'default'             => __( 'Usual size', 'nashenski-commerce' ),
			'selected'            => __( 'Pick one', 'nashenski-commerce' ),
			'choose'              => __( 'Pick one', 'nashenski-commerce' ),
			'feePayer'            => __( 'Who pays the delivery', 'nashenski-commerce' ),
			'cd'                  => __( 'Cash on delivery amount', 'nashenski-commerce' ),
			'packCount'           => __( 'Parcel', 'nashenski-commerce' ),
			'shipmentType'        => __( 'Deliver to', 'nashenski-commerce' ),
			'other'               => __( 'Number, block, entrance', 'nashenski-commerce' ),
			'blVhEt'              => __( 'bl. vh. et.', 'nashenski-commerce' ),
			'streetNumber'        => __( 'Number', 'nashenski-commerce' ),
			'streetOrQuarter'     => $street,
			'office'              => __( 'Office', 'nashenski-commerce' ),
			'address'             => __( 'Address', 'nashenski-commerce' ),
			'locker'              => __( 'Locker', 'nashenski-commerce' ),
			'deliverTo'           => __( 'Deliver to', 'nashenski-commerce' ),
			'boxTitle'            => __( 'Details of the label', 'nashenski-commerce' ),
			'receiver'            => __( 'Recipient', 'nashenski-commerce' ),
			'sender'              => __( 'Sender', 'nashenski-commerce' ),
			'weight'              => __( 'Weight', 'nashenski-commerce' ),
			'shopPrice'           => __( 'Price set by the shop', 'nashenski-commerce' ),
			'copyJson'            => __( 'Copy as JSON', 'nashenski-commerce' ),
			'copiedJson'          => __( 'The label is copied, in the form the Pigeon Express API takes.', 'nashenski-commerce' ),
			'shipmentStatus'      => __( 'Where the parcel is', 'nashenski-commerce' ),
			'referenceNumber'     => __( 'Shipment number', 'nashenski-commerce' ),
			'parcelNumbers'       => __( 'Parcel numbers', 'nashenski-commerce' ),
			'time'                => __( 'When', 'nashenski-commerce' ),
			'event'               => __( 'What happened', 'nashenski-commerce' ),
			'details'             => __( 'What happened', 'nashenski-commerce' ),
			'reviewOrTest'        => __( 'Review or test before payment', 'nashenski-commerce' ),
			'reviewBeforePayment' => __( 'Review before payment', 'nashenski-commerce' ),
			'testBeforePayment'   => __( 'Review and test before payment', 'nashenski-commerce' ),
			'no'                  => __( 'No', 'nashenski-commerce' ),
			'declaredValue'       => __( 'Declared value of the parcel', 'nashenski-commerce' ),
			'mysticQuarter'       => $street,
			'description'         => __( 'Name', 'nashenski-commerce' ),
			'collectFrom'         => __( 'Pick up from', 'nashenski-commerce' ),
			'length'              => __( 'Length', 'nashenski-commerce' ),
			'width'               => __( 'Width', 'nashenski-commerce' ),
			'height'              => __( 'Height', 'nashenski-commerce' ),
			'parcelTitle'         => __( 'Parcel', 'nashenski-commerce' ),
			'anotherParcel'       => __( 'Add a parcel', 'nashenski-commerce' ),
			'dropParcel'          => __( 'Remove', 'nashenski-commerce' ),
			// The box posts this choice, and nothing reads it yet: the owner decides to wire or remove it.
			'returnAtMyExpense'   => __( 'I pay for a returned parcel', 'nashenski-commerce' ),
			'note'                => __( 'Instructions for the courier', 'nashenski-commerce' ),
		);
	}

	/**
	 * Town and region the order is delivered to: the shipping address when it differs from the
	 * billing one. An address without a region gives way to the other address.
	 *
	 * @param \WC_Order $order Order.
	 * @return array city and state.
	 */
	public static function receiver_place( $order ) {
		$kinds = \Nashenski\Courier\Waybills::ships_elsewhere( $order ) ? array( 'shipping', 'billing' ) : array( 'billing', 'shipping' );
		$kind  = '' === (string) $order->{"get_{$kinds[0]}_state"}() ? $kinds[1] : $kinds[0];

		return array(
			'city'  => $order->{"get_{$kind}_city"}(),
			'state' => $order->{"get_{$kind}_state"}(),
		);
	}

	/**
	 * Pigeon's id of the town the order is delivered to.
	 *
	 * @param \WC_Order $order Order.
	 * @return mixed The id; false when Pigeon does not know the town or knows several by that name.
	 */
	private static function town_id( $order ) {
		$place = self::receiver_place( $order );
		$found = Places::of( 'towns' )->towns_filtered( Transliterator::latin_to_cyrillic( $place['city'] ), $place['state'] );

		return false !== $found['city_key'] ? $found['cities_search_names'][ $found['city_key'] ]['id'] : false;
	}

	/**
	 * The sender as saved in the settings.
	 *
	 * @return array
	 */
	protected static function sender_data() {
		$city = \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_town' );

		return array(
			'type'          => \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_kind' ),
			'chosenOffice'  => \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_office' ),
			'offices'       => $city ? Places::of( 'offices' )->office_choices( $city ) : array(),
			'chosenAddress' => \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_address' ),
		);
	}

	/**
	 * Offices in the receiver's town.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function offices( $order ) {
		$city = self::town_id( $order );

		return $city ? Places::of( 'offices' )->office_choices( $city ) : array();
	}

	/**
	 * Lockers in the receiver's town.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function lockers( $order ) {
		$city = self::town_id( $order );

		return $city ? Places::of( 'lockers' )->locker_choices( $city ) : array();
	}

	/**
	 * Streets of the receiver's town, as select items.
	 *
	 * @param array     $cookie_data Checkout choice (not used).
	 * @param \WC_Order $order       Order.
	 * @return array
	 */
	protected static function streets( $cookie_data, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the signature is kept.
		$city = self::town_id( $order );

		return $city ? \Nashenski\Core\Lists::select_rows( Checkout::streets_matching( $city, '' ), 1, array( 'type' => 'streets' ) ) : array();
	}

	/**
	 * The "open or test before paying" choice of a label: review, yes (test) or no.
	 *
	 * @param array $label Label.
	 * @return string
	 */
	protected static function parcel_check( $label ) {
		foreach ( self::VIEW_CODES as $option => $code ) {
			if ( ! empty( $label['service_codes'][ $code ] ) ) {
				return $option;
			}
		}

		return 'no';
	}

	/**
	 * A price request never has a parcel lighter than the least weight Pigeon takes.
	 *
	 * @param array  $label   Label of a price request.
	 * @param mixed  $context The shipping method that asks, or nothing.
	 * @param string $courier Courier the hook fired for.
	 * @return array
	 */
	public static function enforce_min_kg( $label, $context = null, $courier = 'pigeon' ) {
		if ( 'pigeon' !== $courier ) {
			return $label;
		}
		if ( empty( $label['packages'] ) || ! is_array( $label['packages'] ) ) {
			return $label;
		}

		$least = (float) apply_filters( 'nashenski_waybill_min_weight', 0.100, 'pigeon' );

		foreach ( $label['packages'] as $at => $package ) {
			if ( ! isset( $package['weight'] ) || ! is_numeric( $package['weight'] ) || $package['weight'] < $least ) {
				$label['packages'][ $at ]['weight'] = $least;
			}
		}

		return $label;
	}

	/**
	 * A text field of the box, or '' when it was not sent.
	 *
	 * @param mixed $value Request value.
	 * @return string
	 */
	private static function text( $value ) {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * What the box still has to choose for the delivery, as a text; '' when the choice is complete.
	 *
	 * @return string
	 */
	private static function missing_choice() {
		$asks = array(
			'office'  => __( 'Choose an office for the delivery.', 'nashenski-commerce' ),
			'locker'  => __( 'Choose a locker for the delivery.', 'nashenski-commerce' ),
			'address' => __( 'Choose a street for the delivery.', 'nashenski-commerce' ),
		);
		$type = self::text( \Nashenski\Core\Request::label( 'type', array() )['id'] ?? '' );

		if ( ! isset( $asks[ $type ] ) ) {
			return __( 'Choose where to deliver: office, locker or address.', 'nashenski-commerce' );
		}

		return '' === self::chosen( $type ) ? $asks[ $type ] : '';
	}

	/**
	 * The id of the office, locker or street chosen in the box, without its prefix.
	 *
	 * @param string $type office, locker or address.
	 * @return string
	 */
	private static function chosen( $type ) {
		$picked = array(
			'office'  => \Nashenski\Core\Request::label( 'office', array() ),
			'locker'  => \Nashenski\Core\Request::label( 'locker', array() ),
			'address' => \Nashenski\Core\Request::label( 'door_street', array() ),
		);

		list( $key, $prefix ) = self::CHOICES[ $type ];

		return str_replace( $prefix, '', self::text( $picked[ $type ][ $key ] ?? '' ) );
	}

	/**
	 * The sender: what the box chose, else the settings.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	public static function change_sender( $label ) {
		$type = self::text( \Nashenski\Core\Request::label( 'sender_kind' ) );
		$type = in_array( $type, array( 'office', 'address' ), true ) ? $type : \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_kind' );

		$label['pickup_type'] = $type;

		if ( 'office' === $type ) {
			$office                    = self::text( \Nashenski\Core\Request::label( 'sender_place' ) );
			$label['pickup_office_id'] = str_replace( 'officeID-', '', '' !== $office ? $office : \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_office' ) );
			unset( $label['pickup_address'] );
		} else {
			unset( $label['pickup_office_id'] );
			$address                 = self::text( \Nashenski\Core\Request::label( 'sender_address' ) );
			$label['pickup_address'] = array(
				'city_id'         => str_replace( 'cityID-', '', \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_town' ) ),
				'additional_info' => '' !== $address ? $address : \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_address' ),
			);
		}

		return $label;
	}

	/**
	 * The receiver and where the parcel goes, from the order and the choice in the box.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	public static function change_recipient( $label ) {
		$order = \Nashenski\Core\Request::label_order();
		$type  = self::text( \Nashenski\Core\Request::label( 'type', array() )['id'] ?? '' );

		unset( $label['delivery_address'], $label['delivery_office_id'] );

		$label = array_replace( $label, array( 'delivery_type' => $type ) + self::receiver( $order ) );

		if ( 'address' === $type ) {
			$label['delivery_address'] = array(
				'city_id'         => self::town_id( $order ),
				'street_id'       => self::chosen( $type ),
				'additional_info' => \Nashenski\Core\Request::label( 'other' ),
			);
		} elseif ( isset( self::CHOICES[ $type ] ) ) {
			$label['delivery_office_id'] = absint( self::chosen( $type ) );
		}

		return $label;
	}

	/**
	 * The receiver of an order: the name of the delivery address when it has one, the phone and the email.
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return array
	 */
	private static function receiver( $order ) {
		$kind  = $order->get_shipping_first_name() && $order->get_shipping_last_name() ? 'shipping' : 'billing';
		$phone = $order->get_shipping_phone() ? 'shipping' : 'billing';

		return array(
			'receiver_name'  => $order->{"get_{$kind}_first_name"}() . ' ' . $order->{"get_{$kind}_last_name"}(),
			'receiver_phone' => trim( \Nashenski\Core\Text::phone( $order->{"get_{$phone}_phone"}(), $order->{"get_{$phone}_country"}() ) ),
			'receiver_email' => $order->get_billing_email(),
		);
	}

	/**
	 * The services: the ones of the settings, the insured value and the "open or test" choice of the box.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	private static function change_services( $label ) {
		foreach ( self::SERVICES as $setting => $key ) {
			$code = 0 === strcasecmp( self::ID_CHECK, $setting ) ? self::ID_CHECK : $setting;

			unset( $label['service_codes'][ $code ] );

			if ( 'yes' === \Nashenski\Core\Settings::courier( 'pigeon', $key ) ) {
				$label['service_codes'][ $code ] = true;
			}
		}

		unset( $label['pay_with_pos'] );

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_pos_payment' ) ) {
			$label['pay_with_pos'] = true;
		}

		$label['sms_notification'] = Shop::yes( $label['sms_notification'] ?? '' );
		$insured                   = \Nashenski\Core\Request::label( 'declaredValue', null );
		$type                      = \Nashenski\Core\Request::label( 'type', null );

		if ( null !== $insured ) {
			unset( $label['service_codes']['declared_value'] );

			if ( ! empty( $insured ) && is_scalar( $insured ) && Shop::yes( \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_insure' ) ) ) {
				$label['service_codes']['declared_value'] = $insured;
			}
		}

		if ( null !== $type ) {
			$view = self::text( \Nashenski\Core\Request::label( 'parcel_check' ) );

			foreach ( self::VIEW_CODES as $code ) {
				unset( $label['service_codes'][ $code ] );
			}

			// A locker can not hand the parcel over for a look.
			if ( isset( self::VIEW_CODES[ $view ] ) && 'locker' !== ( $type['id'] ?? '' ) ) {
				$label['service_codes'][ self::VIEW_CODES[ $view ] ] = true;
			}
		}

		return $label;
	}

	/**
	 * The contents: one line per order line.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function change_items( $label, $order ) {
		$label['inventory_items'] = array();

		foreach ( $order->get_items() as $line ) {
			$label['inventory_items'][] = array(
				'description' => \Nashenski\Core\Text::for_label( $line->get_name() ),
				'quantity'    => $line->get_quantity(),
			);
		}

		return $label;
	}

	/**
	 * Writes a price the customer pays the shop for the delivery on the order's Pigeon shipping
	 * line; WooCommerce then counts the taxes and the totals again.
	 *
	 * @param string    $price Price without tax.
	 * @param \WC_Order $order Order.
	 */
	private static function sync_order_delivery_price( $price, $order ) {
		$line = Payment::shipping_item( $order );

		$line->set_total( $price );
		$line->save();
		$order->calculate_totals();
	}

	/**
	 * The payer and the cash on delivery amount of a staff label.
	 *
	 * @param array      $label   Label.
	 * @param \WC_Order  $order   Order.
	 * @param array|null $payment Checked money fields of the request; read and checked here when null.
	 * @return array
	 */
	private static function change_payer( $label, $order, $payment = null ) {
		// Payment::request() throws before anything is written.
		$payment = $payment ?? Payment::request( $order );

		if ( 'fixed' === $payment['mode'] ) {
			self::sync_order_delivery_price( $payment['price'], $order );
		}

		$label['who_pays'] = 'receiver' === $payment['mode'] ? 'receiver' : 'sender';

		return Payment::label( $label, $order, $payment['override'], true );
	}

	/**
	 * The note for the courier: the one typed in the box, else the customer's note. A note equal to
	 * the one of the last label was not typed now, so it gives way to the customer's note too.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function change_note( $label, $order ) {
		$typed = trim( self::text( $label['note'] ?? '' ) );
		$saved = $order->get_meta( '_nashenski_waybill_pigeon' );
		$from  = $order->get_customer_note();

		unset( $label['note'] );

		if ( '' !== $typed && ( ! is_array( $saved ) || ( $saved['note'] ?? '' ) !== $typed ) ) {
			$label['note'] = mb_substr( $typed, 0, 1000 );
		} elseif ( $from ) {
			$label['note'] = \Nashenski\Core\Text::for_label( $from, 1000 );
		}

		return $label;
	}

	/**
	 * What Pigeon answered instead of doing what was asked, as one text.
	 *
	 * @param mixed $reply Reply.
	 * @return string
	 */
	private static function refusal( $reply ) {
		if ( ! is_array( $reply ) ) {
			return __( 'Pigeon Express did not answer. Check the connection settings and try again.', 'nashenski-commerce' );
		}

		$parts  = array_filter( array( self::text( $reply['message'] ?? '' ) ) );
		$errors = isset( $reply['errors'] ) && is_array( $reply['errors'] ) ? $reply['errors'] : array();

		foreach ( $errors as $field => $texts ) {
			$parts[] = $field . ': ' . implode( ' ', array_filter( (array) $texts, 'is_scalar' ) );
		}

		return $parts ? implode( ', ', $parts ) : __( 'Pigeon Express refused the request and gave no reason.', 'nashenski-commerce' );
	}

	/**
	 * Logs what went wrong while a label was made, and gives the text the staff see.
	 *
	 * @param \WC_Order  $order Order.
	 * @param \Throwable $error What was thrown.
	 * @return string
	 */
	private static function failed( $order, $error ) {
		$id = $order->get_id();

		Shop::log( 'Pigeon label for order #' . ( is_string( $id ) ? sanitize_key( $id ) : (int) $id ) . ' failed: ' . $error->getMessage() );

		return __( 'The Pigeon Express label could not be made, and the order was not changed. Please try again.', 'nashenski-commerce' );
	}

	/**
	 * Sends a label to Pigeon and saves it with the reply on the order.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array Label and reply, or a message.
	 */
	public static function submit_waybill( $label, $order ) {
		return \Nashenski\Courier\Waybills::send_once( $order, 'pigeon', fn() => self::send_label( $label, $order ) );
	}

	/**
	 * The work of submit_waybill(), under its lock.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array Label and reply, or a message.
	 */
	private static function send_label( $label, $order ) {
		$label = apply_filters( 'nashenski_waybill_request', $label, $order, 'pigeon' );

		if ( isset( $label['service_codes']['cod_amount'] ) ) {
			$label['service_codes']['cod_amount'] = Payment::amount( $label['service_codes']['cod_amount'] );
		}

		$client = nashenski()->services()->get( Registry::PIGEON_API );
		$reply  = $client->send_request( $client::PATH_WAYBILL_CREATE, $label, 'POST' );

		if ( is_array( $reply ) && ! empty( $reply['success'] ) ) {
			// The file is asked for again when it is printed.
			unset( $reply['data']['label_pdf'] );

			$order->update_meta_data( '_nashenski_waybill_pigeon', $label );
			$order->update_meta_data( '_nashenski_tracking_pigeon', $reply );
			$order->save();
			\Nashenski\Courier\Waybills::add_note( $order, 'Pigeon Express', 'created', self::shipment( $order ) );

			$data = array(
				'label'          => $label,
				'shipmentStatus' => $reply,
			);
		} else {
			$data = array( 'message' => self::refusal( $reply ) );
		}

		do_action( 'nashenski_waybill_created', $data, $order, 'pigeon' );

		return $data;
	}

	/**
	 * Makes the label of an order from the one saved at checkout (checkout, orders list, automation).
	 *
	 * @param int $order_id Order id.
	 * @return array|null Label and reply, or a message; null when the order has no saved label.
	 */
	public static function create_waybill_on_order( $order_id ) {
		$order = Orders::get( $order_id );
		$label = $order ? $order->get_meta( '_nashenski_waybill_pigeon' ) : null;

		if ( ! $label || ! is_array( $label ) ) {
			return null;
		}

		$made = self::made_already( $order );

		if ( '' !== $made ) {
			return array( 'message' => $made );
		}

		// order_label() leaves a FluentCart door without a street, which staff choose in the box.
		if ( Orders::is_fluent( $order ) && 'address' === ( $label['delivery_type'] ?? '' ) && '' === (string) ( $label['delivery_address']['street_id'] ?? '' ) ) {
			$label = self::with_street( $label, $order );

			if ( null === $label ) {
				return array( 'message' => __( 'Choose a street for the delivery.', 'nashenski-commerce' ) );
			}
		}

		try {
			$label = self::change_note( self::change_services( self::change_sender( $label ) ), $order );

			return self::submit_waybill( Payment::label( $label, $order ), $order );
		} catch ( \Throwable $error ) {
			// Nothing thrown here may stop the checkout that called us.
			return array( 'message' => self::failed( $order, $error ) );
		}
	}

	/**
	 * A FluentCart door label with the one street of the town that FluentCart's street line starts with,
	 * and the number, the rest of the line and the second line as the extra address text, as the checkout
	 * sends the number. Null when Pigeon does not know the town or the words name no street or several.
	 *
	 * @param array                         $label Label from order_label().
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return array|null
	 */
	private static function with_street( $label, $order ) {
		$town    = $label['delivery_address']['city_id'] ?? false;
		$place   = \Nashenski\Courier\Waybills::ships_elsewhere( $order ) ? 'shipping' : 'billing';
		$parts   = \Nashenski\Courier\Picker_Lists::street_parts( $order->{"get_{$place}_address_1"}() );
		$streets = $town ? Checkout::streets_matching( $town, '' ) : array();
		$street  = \Nashenski\Courier\Picker_Lists::one_street( $streets, $parts[0] );

		if ( null === $street ) {
			return null;
		}

		$label['delivery_address']['street_id']       = str_replace( self::CHOICES['address'][1], '', (string) $street );
		$label['delivery_address']['additional_info'] = implode( ' ', array_filter( array( $parts[1], $parts[2], trim( $order->{"get_{$place}_address_2"}() ) ), 'strlen' ) );

		return $label;
	}

	/**
	 * Makes the label the box asks for.
	 */
	public static function create_waybill() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order = \Nashenski\Core\Request::label_order();

		try {
			$payment = Payment::request( $order );
			$stop    = Fee::label_refusal( $order, $payment['mode'] );
		} catch ( \InvalidArgumentException $refused ) {
			$stop = $refused->getMessage();
		}

		$stop = '' !== $stop ? $stop : self::made_already( $order );
		$stop = '' !== $stop ? $stop : self::missing_choice();

		if ( '' !== $stop ) {
			wp_send_json_error( array( 'message' => $stop ) );
		}

		try {
			$data = Payment::send(
				$order,
				$payment['mode'],
				static function () use ( $order, $payment ) {
					$label = (array) \Nashenski\Core\Request::label( 'waybill', array() );
					$label = self::change_services( self::change_recipient( self::change_sender( $label ) ) );
					$label = self::change_payer( self::change_items( $label, $order ), $order, $payment );

					return self::submit_waybill( self::change_note( $label, $order ), $order );
				}
			);
		} catch ( \Throwable $error ) {
			$data = self::failed( $order, $error );
		}

		if ( ! is_array( $data ) ) {
			wp_send_json_error( array( 'message' => $data ) );
		}

		if ( isset( $data['shipmentStatus'] ) ) {
			Fee::label_made( $order, $payment['mode'] );

			if ( null !== $payment['override'] ) {
				$order->update_meta_data( Payment::COD_OVERRIDE_META, $payment['override'] );
				$order->save();
			}
		}

		wp_send_json_success( $data );
	}

	/**
	 * After checkout: saves the label the checkout prepared. A checkout run again on an order that
	 * has a shipment (a declined card, then another payment or place) keeps the label that was sent,
	 * so the box shows the real shipment, and notes it when the new checkout would send another one.
	 *
	 * @param int $order_id Order id.
	 */
	public static function keep_checkout_label( $order_id ) {
		$order = Orders::get( $order_id );
		$sent  = $order && '' !== self::shipment( $order ) ? $order->get_meta( '_nashenski_waybill_pigeon' ) : null;

		\Nashenski\Core\Cart::keep_checkout_label( $order_id, 'pigeon' );

		if ( ! is_array( $sent ) ) {
			return;
		}

		$order = Orders::get( $order_id );
		$new   = $order->get_meta( '_nashenski_waybill_pigeon' );

		try {
			$same = self::sends( $sent ) === self::sends( Payment::label( is_array( $new ) ? $new : $sent, $order ) );
		} catch ( \InvalidArgumentException $refused ) {
			$same = false;
		}

		$order->update_meta_data( '_nashenski_waybill_pigeon', $sent );
		$order->save();

		if ( ! $same ) {
			$order->add_order_note( __( 'The Pigeon Express label was made before the order changed (payment or delivery place). Check it on the order screen: cancel it and make a new one.', 'nashenski-commerce' ) );
		}
	}

	/**
	 * The customer's choice on a FluentCart order, as WooCommerce's picker leaves it: the office or locker
	 * of the checkout, else the door in the order's town (the box then asks for the street).
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return array
	 */
	public static function order_choice( $order ) {
		$line   = Payment::shipping_item( $order );
		$picked = Payment::cookie( $line ? $line->get_meta( '_nashenski_pickup' ) : '' );
		$type   = (string) ( $picked['type'] ?? '' );
		$key    = array(
			'office' => 'selectedOffice',
			'locker' => 'selectedLocker',
		)[ $type ] ?? '';

		if ( '' !== $key && '' !== trim( (string) ( $picked[ $key ] ?? '' ) ) ) {
			return $picked;
		}

		return array( 'type' => 'address' ) + self::receiver_place( $order );
	}

	/**
	 * The label WooCommerce's checkout leaves on a Pigeon Express order (Rates::fetch_rate(), kept by
	 * keep_checkout_label()), for a FluentCart order, which has no rate step: the sender of the settings, the
	 * receiver at the office or locker chosen or at the door in the order's town (the street is chosen in
	 * the box), one parcel of the order's weight, the contents, the services of the settings, the shop
	 * paying Pigeon (it collects the delivery) or the receiver when the customer pays the courier.
	 * Payment::label() adds the cash on delivery when it is sent.
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return array
	 */
	public static function order_label( $order ) {
		$choice = self::order_choice( $order );
		$label  = self::change_sender( array() ) + array( 'delivery_type' => $choice['type'] ) + self::receiver( $order );
		$kg     = 0.0;
		$goods  = 0.0;

		if ( 'address' === $choice['type'] ) {
			$town  = self::town_id( $order );
			$place = \Nashenski\Courier\Waybills::ships_elsewhere( $order ) ? 'shipping' : 'billing';
			// As at checkout: no door for a town Pigeon does not know. FluentCart's street lines go as the extra address text.
			$label['delivery_address'] = false === $town ? array() : array(
				'city_id'         => $town,
				'street_id'       => '',
				'additional_info' => trim( $order->{"get_{$place}_address_1"}() . ' ' . $order->{"get_{$place}_address_2"}() ),
			);
		} else {
			$label['delivery_office_id'] = absint( $choice[ 'office' === $choice['type'] ? 'selectedOffice' : 'selectedLocker' ] );
		}

		foreach ( $order->get_items( apply_filters( 'nashenski_rate_basket_with_fees', true ) ? array( 'line_item', 'fee' ) : array( 'line_item' ) ) as $item ) {
			$product = $item->get_product();
			$kg     += $product ? Shop::kg( $product ) * (float) $item->get_quantity() : 0;
			$goods  += (float) $item->get_total() + (float) $item->get_total_tax();
		}

		$least = (float) apply_filters( 'nashenski_waybill_min_weight', 0.100, 'pigeon' );
		$kg    = $kg > 0 ? $kg : (float) apply_filters( 'nashenski_rate_default_weight', 1, array(), null, 'pigeon' );

		// shortcut: one parcel of the order weight in a 17 cm box (WooCommerce's checkout packs the product sizes with locker_size on), so staff change the sizes in the box; pack the lines' sizes as Rates::parcel_sides() does when FluentCart shops ship to lockers often.
		$label['packages']         = array( array( 'weight' => round( max( $least, $kg ), 3 ) ) + array_fill_keys( array( 'width', 'length', 'height' ), 17 ) );
		$label['service_type']     = 'standard';
		$label['sms_notification'] = true;
		$label                     = self::change_services( self::change_items( $label, $order ) );

		if ( Shop::yes( \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_insure' ) ) ) {
			$label['service_codes']['declared_value'] = Shop::decimal( $goods );
		}

		return $label + array(
			'note'     => '',
			'who_pays' => 'customer' === Fee::payer( $order ) ? 'receiver' : 'sender',
		);
	}

	/**
	 * What a label means for the shopper: where it goes and the cash on delivery amount.
	 *
	 * @param array $label Label.
	 * @return string[]
	 */
	private static function sends( $label ) {
		$to = (array) ( $label['delivery_address'] ?? array() );

		return array_map(
			'strval',
			array( $label['delivery_type'] ?? '', $label['delivery_office_id'] ?? '', $to['city_id'] ?? '', $to['street_id'] ?? '', $to['additional_info'] ?? '', $label['service_codes']['cod_amount'] ?? '' )
		);
	}

	/**
	 * The refusal for an order that has a shipment: Pigeon only makes new ones, so a second label
	 * (another tab, the orders list) would book a second parcel. '' when the order has none.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function made_already( $order ) {
		return '' === self::shipment( $order ) ? '' : __( 'This order already has a Pigeon Express waybill. Cancel it before you make a new one.', 'nashenski-commerce' );
	}

	/**
	 * The shipment number saved on the order with its label.
	 *
	 * @param \WC_Order $order Order.
	 * @return string '' when the order has no label.
	 */
	private static function shipment( $order ) {
		$status = $order->get_meta( '_nashenski_tracking_pigeon' );
		$number = is_array( $status ) ? ( $status['data']['reference_number'] ?? '' ) : '';

		return is_scalar( $number ) ? (string) $number : '';
	}

	/**
	 * Asks Pigeon about one shipment.
	 *
	 * @param string $number Shipment number.
	 * @param string $what   label, cancel or track.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	private static function ask( $number, $what, $args = array() ) {
		$client = nashenski()->services()->get( Registry::PIGEON_API );

		return $client->send_request( $client::PATH_WAYBILL_CREATE . '/' . rawurlencode( $number ) . '/' . $what, $args, 'cancel' === $what ? 'POST' : 'GET', 'label' === $what );
	}

	/**
	 * Sends the label file of the order to the browser.
	 */
	public static function handle_print() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_die( esc_html__( 'This link has expired. Reload the order page and try again.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
		\Nashenski\Courier\Waybill_Box::check_download( current_user_can( 'manage_woocommerce' ) );

		$order_id = \Nashenski\Core\Request::label( 'waybill_order', 0 );
		$order    = is_scalar( $order_id ) ? Orders::get( Orders::from_request( $order_id ) ) : false;
		$number   = $order ? self::shipment( $order ) : '';

		if ( '' === $number ) {
			wp_die( esc_html__( 'Invalid parcel number.', 'nashenski-commerce' ), '', array( 'response' => 400 ) );
		}

		$size = sanitize_key( self::text( \Nashenski\Core\Request::label( 'size' ) ) );
		$file = (string) self::ask( $number, 'label', 'a4' === $size ? array( 'format' => 'a4' ) : array() );

		if ( '' === $file ) {
			\Nashenski\Courier\Waybill_Box::no_file( 'Pigeon Express' );
		}

		\Nashenski\Courier\Waybills::download_send( '', $number . '.pdf', 'application/pdf', true, $file );
	}

	/**
	 * Cancels the shipment of the order at Pigeon. When Pigeon does not cancel it, the label stays.
	 */
	public static function cancel_waybill() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order  = \Nashenski\Core\Request::label_order();
		$number = self::shipment( $order );

		if ( '' === $number ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parcel number.', 'nashenski-commerce' ) ), 400 );
		}

		$reply = self::ask( $number, 'cancel' );

		if ( ! is_array( $reply ) || empty( $reply['success'] ) ) {
			wp_send_json_error( array( 'message' => self::refusal( $reply ) ) );
		}

		$order->update_meta_data( '_nashenski_tracking_pigeon', '' );
		$order->update_meta_data( '_nashenski_tracking_log_pigeon', '' );
		$order->save();
		\Nashenski\Courier\Waybills::add_note( $order, 'Pigeon Express', 'deleted', $number );

		wp_send_json_success( $reply );
	}

	/**
	 * Asks Pigeon where the shipment is and saves the answer on the order.
	 */
	public static function refresh_tracking() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order = \Nashenski\Core\Request::label_order();

		if ( '' === self::shipment( $order ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parcel number.', 'nashenski-commerce' ) ), 400 );
		}

		$rows = self::fetch_tracking( $order );

		if ( is_string( $rows ) ) {
			wp_send_json_error( array( 'message' => $rows ) );
		}

		wp_send_json_success(
			array(
				'trackingLog' => $rows,
				'shipment'    => \Nashenski\Courier\Tracking_Steps::box_steps( $order, 'pigeon', self::shipment( $order ) ),
			)
		);
	}

	/**
	 * Asks Pigeon where the order's shipment is and saves the rows on the order (only when they
	 * changed). For the box button and the hourly check.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $save  Save the order here; false when the caller saves it once (the hourly check).
	 * @return array|string The tracking rows, or why Pigeon gave none.
	 */
	public static function fetch_tracking( $order, $save = true ) {
		$number = self::shipment( $order ); // The order's own shipment, never one named in the request.

		if ( '' === $number ) {
			return __( 'Invalid parcel number.', 'nashenski-commerce' );
		}

		$reply = self::ask( $number, 'track' );
		$rows  = is_array( $reply ) ? ( $reply['data']['tracking'] ?? null ) : null;

		if ( ! is_array( $rows ) ) {
			return self::refusal( $reply );
		}

		if ( $order->get_meta( '_nashenski_tracking_log_pigeon' ) !== $rows ) {
			$order->update_meta_data( '_nashenski_tracking_log_pigeon', $rows );
			if ( $save ) {
				$order->save();
			}
		}

		return $rows;
	}
}
