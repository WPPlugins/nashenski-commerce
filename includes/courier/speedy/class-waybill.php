<?php
/**
 * Speedy label box of the order screen.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Speedy;

use Nashenski\Pricing\Price_Lists;
use Nashenski\Courier\Fee;
use Nashenski\Packing\Budget;
use Nashenski\Packing\Limit_Exceeded;
use Nashenski\Courier\Speedy\Rates;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the Speedy shipment of an order from the label saved at checkout and what the staff choose
 * in the box, sends it (a new shipment, or a change of the one the order has), cancels it, asks
 * where it is and serves the label file. The browser side is assets/js/waybill-speedy.js.
 */
class Waybill {
	/**
	 * Most parcels one shipment may have, unless the filter says otherwise. Here and not on Rates, a
	 * WooCommerce shipping method, so FluentCart orders read it too (Rates keeps it as an alias).
	 */
	const PARCEL_LIMIT = 10;

	/**
	 * Speedy's cubic cm per kg, and its parcel locker compartment (length, width, height in cm; the most it
	 * takes in kg). Here for the FluentCart checkout's locker check (Fluent_Carrier); Rates keeps aliases.
	 */
	const VOLUMETRIC_DIVISOR = 5000;
	const LOCKER_CM          = array( 62, 36, 38 );
	const LOCKER_KG          = 20;

	/**
	 * The detail fields of an address: request field and saved choice key => Speedy's key.
	 */
	private const DETAILS = array(
		'streetNumber'    => 'streetNo',
		'blockNumber'     => 'blockNo',
		'entranceNumber'  => 'entranceNo',
		'floorNumber'     => 'floorNo',
		'apartmentNumber' => 'apartmentNo',
	);

	/**
	 * Speedy's word for each "review and test" choice of the box.
	 */
	private const TESTS = array(
		'review' => 'OPEN',
		'test'   => 'TEST',
	);

	/**
	 * Order meta: the fixed price already added to the cash on delivery amount of the saved label.
	 */
	private const FIXED_ADDED = '_nashenski_speedy_fixed_added';

	/**
	 * The fixed price with_delivery() put on the amount of the label being sent, by order id.
	 *
	 * @var array
	 */
	private static $fixed = array();

	/**
	 * Hooks the box, its four actions and the parcel weights of a price request. The weights are
	 * only checked when a price is asked for, never when a label is made or changed.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );
		add_action( 'wp_ajax_nashenski_waybill_create_speedy', array( __CLASS__, 'create_waybill' ) );
		add_action( 'wp_ajax_nashenski_waybill_cancel_speedy', array( __CLASS__, 'cancel_waybill' ) );
		add_filter( 'nashenski_rate_request', array( __CLASS__, 'enforce_min_kg' ), 30, 3 );
		add_action( 'wp_ajax_nashenski_tracking_refresh_speedy', array( __CLASS__, 'refresh_tracking' ) );
		add_action( 'wp_ajax_nashenski_waybill_print_speedy', array( __CLASS__, 'handle_print' ) );
	}

	/**
	 * Adds the box to orders that ship with Speedy.
	 */
	public static function register_boxes() {
		\Nashenski\Courier\Waybills::add_box( 'speedy', __( 'Speedy label', 'nashenski-commerce' ), array( __CLASS__, 'print_box' ) );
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

		\Nashenski\Courier\Waybills::print_notes( $order, 'speedy' );
		echo '<div id="nashenski-waybill-speedy"></div>';

		wp_localize_script( 'nashenski-waybill-speedy', 'nashenskiWaybillSpeedy', array_merge( $data, array( 'nonce' => wp_create_nonce( \Nashenski\Courier\Waybill_Box::NONCE ) ) ) );
	}

	/**
	 * What the box script draws from (window.nashenskiWaybillSpeedy), or null for an order that does not
	 * ship with Speedy. WooCommerce's order screen prints it with the page, FluentCart's in its widget.
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 * @return array|null
	 */
	public static function box_data( $order ) {
		$line = null;

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( 'nashenski_speedy' === $item->get_method_id() ) {
				$line = $item;
				break;
			}
		}

		if ( ! $line ) {
			return null;
		}

		$saved = $order->get_meta( '_nashenski_waybill_speedy' );
		$label = is_array( $saved ) ? $saved : array();
		$packs = isset( $label['content']['parcels'] ) && is_array( $label['content']['parcels'] ) ? $label['content']['parcels'] : array();

		foreach ( $packs as $at => $pack ) {
			// Labels saved long ago call the size "sizes"; one without a size shows the usual box.
			if ( isset( $pack['sizes'] ) ) {
				$pack['size'] = $pack['sizes'];
				unset( $pack['sizes'] );
			} elseif ( empty( $pack['size'] ) ) {
				$pack['size'] = array_fill_keys( array( 'depth', 'width', 'height' ), 17 );
			}

			$label['content']['parcels'][ $at ] = $pack;
		}

		$choice = $order->get_meta( '_nashenski_pickup_speedy' );
		$choice = $choice ? $choice : $line->get_meta( '_nashenski_pickup' );

		if ( is_array( $choice ) ) {
			// The town of the order decides the offices and streets, whatever the checkout cookie held.
			$place  = self::place( $order );
			$choice = array_merge(
				$choice,
				array(
					'city'  => $place['city'],
					'state' => $place['state'],
				)
			);
		}

		if ( 'cod' === $order->get_payment_method() && ! isset( $label['service']['additionalServices'] ) ) {
			$label = self::repair_cod( $label, $order );
		}

		if ( ! $saved && 'shop' === Fee::payer( $order ) ) {
			$label['payment']['courierServicePayer'] = 'SENDER';
		}

		return array(
			'waybill'      => $label,
			'tracking'     => $order->get_meta( '_nashenski_tracking_speedy' ),
			'trackingLog'  => $order->get_meta( '_nashenski_tracking_log_speedy' ),
			'pickup'       => $choice,
			'payer'        => $order->get_payment_method(),
			'sender'       => self::sender_data(),
			'offices'      => self::offices( $order ),
			'streets'      => self::streets( $choice, $order ),
			'order'        => $order->get_id(),
			'parcelChecks' => \Nashenski\Core\Lists::select_rows( \Nashenski\Core\Lists::parcel_checks() ),
			'parcelCheck'  => self::parcel_check( $label ),
			'parcelLimit'  => self::PARCEL_LIMIT,
			'text'         => self::texts(),
			'feeNotice'    => Fee::receiver_notice( $order ),
		);
	}

	/**
	 * Texts of the box.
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
			'blockNumber'       => __( 'Block', 'nashenski-commerce' ),
			'needAddressDetail' => __( 'Enter a street number, a block, an entrance, a floor or an apartment.', 'nashenski-commerce' ),
			'entranceNumber'    => __( 'Entrance', 'nashenski-commerce' ),
			'floorNumber'       => __( 'Floor', 'nashenski-commerce' ),
			'addressLine'       => __( 'Street, quarter or place', 'nashenski-commerce' ),
			'apartmentNumber'   => __( 'Apartment', 'nashenski-commerce' ),
			'parcel'            => __( 'Parcel', 'nashenski-commerce' ),
			'anotherParcel'     => __( 'Add a parcel', 'nashenski-commerce' ),
			'dropParcel'        => __( 'Remove', 'nashenski-commerce' ),
			'length'            => __( 'Length', 'nashenski-commerce' ),
			'width'             => __( 'Width', 'nashenski-commerce' ),
			'height'            => __( 'Height', 'nashenski-commerce' ),
			'weight'            => __( 'Weight', 'nashenski-commerce' ),
			'weightBySize'      => __( 'Weight by size', 'nashenski-commerce' ),
			'chargedWeight'     => __( 'Weight Speedy charges', 'nashenski-commerce' ),
			'cd'                => __( 'Cash on delivery amount', 'nashenski-commerce' ),
			'insuredValue'      => __( 'Declared value of the parcel', 'nashenski-commerce' ),
			'description'       => __( 'What is inside', 'nashenski-commerce' ),
			'whoPays'           => __( 'Who pays the delivery', 'nashenski-commerce' ),
			'receiver'          => __( 'Recipient', 'nashenski-commerce' ),
			'sender'            => __( 'Sender', 'nashenski-commerce' ),
			'shopPrice'         => __( 'Price set by the shop', 'nashenski-commerce' ),
			'checkBeforePaying' => __( 'Review and test before paying', 'nashenski-commerce' ),
			'makeWaybill'       => __( 'Create waybill', 'nashenski-commerce' ),
			'changeWaybill'     => __( 'Change the label', 'nashenski-commerce' ),
			'refreshTracking'   => __( 'Refresh the status', 'nashenski-commerce' ),
			'cancelWaybill'     => __( 'Cancel waybill', 'nashenski-commerce' ),
			'copyJson'          => __( 'Copy as JSON', 'nashenski-commerce' ),
			'copiedJson'        => __( 'The label is copied, in the form the Speedy API takes.', 'nashenski-commerce' ),
			'label'             => __( 'Label', 'nashenski-commerce' ),
			'copySamePage'      => __( 'A4, sender copy on the same page', 'nashenski-commerce' ),
			'copyOwnPage'       => __( 'A4, sender copy on its own page', 'nashenski-commerce' ),
			'shipmentStatus'    => __( 'Where the parcel is', 'nashenski-commerce' ),
			'time'              => __( 'When', 'nashenski-commerce' ),
			'details'           => __( 'What happened', 'nashenski-commerce' ),
			// The box does not show the next seven; they keep their 0.21 keys.
			'default'           => __( 'Usual size', 'nashenski-commerce' ),
			'selected'          => __( 'Already chosen', 'nashenski-commerce' ),
			'packCount'         => __( 'Number of parcels', 'nashenski-commerce' ),
			'shipmentType'      => __( 'Kind of shipment', 'nashenski-commerce' ),
			'other'             => __( 'Something else', 'nashenski-commerce' ),
			'blVhEt'            => __( 'bl. vh. et.', 'nashenski-commerce' ),
			'event'             => __( 'Stage', 'nashenski-commerce' ),
		);
	}

	/**
	 * Where the order is delivered: the shipping address when it differs from the billing one and
	 * names a country, else the billing address.
	 *
	 * @param \WC_Order $order Order.
	 * @return array country, state, city, postcode and the street lines address_1 and address_2.
	 */
	private static function place( $order ) {
		$kind  = \Nashenski\Courier\Waybills::ships_elsewhere( $order ) && '' !== (string) $order->get_shipping_country() ? 'shipping' : 'billing';
		$place = array();

		foreach ( array( 'country', 'state', 'city', 'postcode', 'address_1', 'address_2' ) as $part ) {
			$place[ $part ] = $order->{"get_{$kind}_{$part}"}();
		}

		return $place;
	}

	/**
	 * Speedy's id of a town.
	 *
	 * @param mixed $city       Town name.
	 * @param mixed $state      Region.
	 * @param mixed $country_id Speedy's country id.
	 * @param mixed $postcode   Post code: abroad it picks one of several places of that name.
	 * @return mixed The id; null when Speedy does not know the town.
	 */
	private static function town( $city, $state, $country_id, $postcode ) {
		$found = Places::of( 'towns' )->towns_filtered( $city, $state, $country_id, $postcode );
		$key   = $found['city_key'] ?? false;

		return false === $key ? null : ( $found['cities'][ $key ]['id'] ?? null );
	}

	/**
	 * Speedy's ids of the country and the town an order is delivered to.
	 *
	 * @param \WC_Order $order Order.
	 * @return array Country id, town id (null when unknown).
	 */
	private static function order_town( $order ) {
		$place   = self::place( $order );
		$country = Places::of( 'countries' )->country_id( $place['country'] );

		return array( $country, self::town( $place['city'], $place['state'], $country, $place['postcode'] ) );
	}

	/**
	 * The sender as saved in the settings, with the offices and addresses the box offers.
	 *
	 * @return array
	 */
	protected static function sender_data() {
		$city  = \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_town' );
		$lists = $city ? Places::of( 'offices' )->office_choices( $city ) : array();

		return array(
			'type'          => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_kind' ),
			'chosenOffice'  => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_office' ),
			'offices'       => array_merge( $lists['shops'] ?? array(), $lists['aps'] ?? array() ),
			'chosenAddress' => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_profile' ),
			'ownAddresses'  => Places::of( 'account' )->account_choices(),
		);
	}

	/**
	 * Speedy's offices and automats in the town of the order. Greece has one list for the country.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function offices( $order ) {
		$place   = self::place( $order );
		$country = Places::of( 'countries' )->country_id( $place['country'] );
		$town    = '300' === (string) $country ? 0 : self::town( $place['city'], $place['state'], $country, $place['postcode'] );
		$found   = null === $town ? null : Places::of( 'offices' )->offices( $town, $country );

		return isset( $found['offices'] ) && is_array( $found['offices'] ) ? $found['offices'] : array();
	}

	/**
	 * Streets and quarters of the town of the order: those like the saved street, else the first ones.
	 *
	 * @param mixed     $cookie_data Saved choice.
	 * @param \WC_Order $order       Order.
	 * @return array
	 */
	protected static function streets( $cookie_data, $order ) {
		$town = self::order_town( $order )[1];

		if ( null === $town ) {
			return array();
		}

		$name = is_array( $cookie_data ) ? self::text( $cookie_data['selectedAddress']['label'] ?? '' ) : '';
		// "ул. Борисова" is looked for as "Борисова".
		$like = '' === $name ? ' ' : implode( ' ', array_slice( explode( ' ', $name ), 1 ) );

		return array_merge(
			\Nashenski\Core\Lists::select_rows( Checkout::streets_matching( $town, $like ), 1, array( 'type' => 'streets' ) ),
			\Nashenski\Core\Lists::select_rows( Checkout::quarters_matching( $town, $like ), 1, array( 'type' => 'quarters' ) )
		);
	}

	/**
	 * The "review and test" choice a label holds.
	 *
	 * @param array $label Label.
	 * @return string no, review or test.
	 */
	protected static function parcel_check( $label ) {
		$choice = array_search( $label['service']['additionalServices']['obpd']['option'] ?? '', self::TESTS, true );

		return false === $choice ? 'no' : $choice;
	}

	/**
	 * Gives a cash on delivery order whose label has no services the amount to collect: the order
	 * total, less a delivery the customer pays to the courier.
	 *
	 * @param array     $label_data Label.
	 * @param \WC_Order $order      Order.
	 * @return array
	 */
	public static function repair_cod( $label_data, $order ) {
		$to_courier = 'customer' === Fee::payer( $order ) ? (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() : 0;
		$cash       = array( 'amount' => Shop::decimal( (float) $order->get_total() - $to_courier ) );

		if ( '505' === (string) ( $label_data['service']['serviceId'] ?? '' ) ) {
			$cash['processingType'] = Shop::yes( \Nashenski\Core\Settings::get( 'courier_speedy', 'cod_postal_transfer' ) ) ? 'POSTAL_MONEY_TRANSFER' : 'CASH';
		}

		$label_data['service']['additionalServices']['cod'] = $cash;

		if ( Shop::yes( \Nashenski\Core\Settings::get( 'courier_speedy', 'insure' ) ) ) {
			$label_data['service']['additionalServices']['declaredValue'] = self::declared( $order->get_total() );
		}

		return $label_data;
	}

	/**
	 * Speedy's declared value block.
	 *
	 * @param mixed $amount Amount.
	 * @return array
	 */
	private static function declared( $amount ) {
		return array(
			'amount'                => $amount,
			'fragile'               => true,
			'ignoreIfNotApplicable' => true,
		);
	}

	/**
	 * A request value as text; '' for a list or nothing.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( $value ) {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A text field of the box.
	 *
	 * @param string $field Request field.
	 * @return string
	 */
	private static function posted( $field ) {
		return self::text( \Nashenski\Core\Request::label( $field ) );
	}

	/**
	 * One key of a record the box posts (the chosen type, office, street, payer or test).
	 *
	 * @param string $field Request field.
	 * @param string $key   Key of the record.
	 * @return string
	 */
	private static function picked( $field, $key = 'id' ) {
		return self::text( \Nashenski\Core\Request::label( $field, array() )[ $key ] ?? '' );
	}

	/**
	 * The country of the order, for the rules that follow Bulgaria.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function country( $order ) {
		$shipping = $order->get_shipping_country();

		return $shipping ? $shipping : $order->get_billing_country();
	}

	/**
	 * The number of the shipment saved on the order with its label.
	 *
	 * @param \WC_Order $order Order.
	 * @return string '' when the order has no shipment.
	 */
	private static function shipment( $order ) {
		$status = $order->get_meta( '_nashenski_tracking_speedy' );

		return is_array( $status ) ? self::text( $status['id'] ?? '' ) : '';
	}

	/**
	 * Who the label says pays, for Courier_Fee: from the payer chosen in the box.
	 *
	 * @param \WC_Order $order Order.
	 * @return string sender, receiver or fixed; '' for a label made without the box.
	 */
	public static function label_mode( $order ) {
		$modes = array(
			'SENDER'    => 'sender',
			'RECIPIENT' => 'receiver',
			// A checkout order already has the delivery in its amount: the sender simply pays Speedy.
			'fixed'     => Fee::from_checkout( $order ) ? 'sender' : 'fixed',
		);

		return $modes[ self::picked( 'fee_payer' ) ] ?? '';
	}

	/**
	 * The Speedy client id of a sender address of the profile.
	 *
	 * @param string $key Key of the address in the saved profile.
	 * @return mixed The client id; null when the profile has no such address.
	 */
	private static function sender_client( $key ) {
		$profile = \Nashenski\Core\Settings::single( 'state_account_speedy' );

		return is_array( $profile ) ? ( $profile['clients'][ $key ]['clientId'] ?? null ) : null;
	}

	/**
	 * Office or address: what the box chose under "Send From", else the setting.
	 *
	 * @return string
	 */
	private static function sender_type() {
		$chosen = self::posted( 'sender_kind' );

		return '' !== $chosen ? $chosen : (string) \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_kind' );
	}

	/**
	 * The sender: the shop's Speedy client, contact and drop-off office, as the box chose them or
	 * as the settings say.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	public static function change_sender( $label ) {
		$profile = Places::of( 'account' )->account_data();
		$chosen  = self::posted( 'sender_place' );
		$type    = '' !== $chosen ? self::sender_type() : \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_kind' );
		$office  = \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_office' );
		$sender  = array(
			'clientId'    => $profile['clientId'] ?? '',
			'contactName' => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_name' ),
			'phone1'      => array( 'number' => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_phone' ) ),
		);

		if ( '' !== $chosen && 'address' === $type ) {
			$sender['clientId'] = self::sender_client( $chosen );
		} elseif ( '' !== $chosen ) {
			$office = $chosen;
		}

		if ( 'office' === $type ) {
			$sender['dropoffOfficeId'] = str_replace( 'officeID-', '', (string) $office );
		}

		$label['sender'] = $sender;

		return $label;
	}

	/**
	 * The receiver's name, phone and email, from the order.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function change_contact( $label, $order ) {
		$receiver = isset( $label['recipient'] ) && is_array( $label['recipient'] ) ? $label['recipient'] : array();
		$names    = $order->get_shipping_first_name() && $order->get_shipping_last_name() ? 'shipping' : 'billing';
		$person   = $order->{"get_{$names}_first_name"}() . ' ' . $order->{"get_{$names}_last_name"}();
		$phone    = $order->get_shipping_phone() ? 'shipping' : 'billing';
		$company  = (bool) $order->get_meta( '_billing_nashenski_is_company' );

		unset( $receiver['contactName'] );

		$receiver['privatePerson'] = ! $company;
		$receiver['clientName']    = $company ? $order->get_billing_company() : $person;
		$receiver['phone1']        = array( 'number' => \Nashenski\Core\Text::phone( $order->{"get_{$phone}_phone"}(), $order->{"get_{$phone}_country"}() ) );
		$receiver['email']         = $order->get_billing_email();

		if ( $company ) {
			$receiver['contactName'] = $person;
		}

		$label['recipient'] = $receiver;

		return $label;
	}

	/**
	 * Where the parcel goes: the office or automat, or the address, chosen in the box. The choice is
	 * saved on the order, so the box shows it again after a reload.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function change_recipient( $label, $order ) {
		$type   = self::picked( 'type' );
		$choice = array_merge( (array) \Nashenski\Core\Request::label( 'pickup', array() ), array( 'type' => $type ) );

		foreach ( array_keys( self::DETAILS ) as $field ) {
			$choice[ $field ] = self::posted( $field );
		}

		unset( $label['recipient']['pickupOfficeId'], $label['recipient']['addressLocation'], $label['recipient']['address'] );

		if ( 'address' === $type ) {
			$street = \Nashenski\Core\Request::label( 'door_street', array() );
			$door   = self::recipient_address_part( $order );

			$label['recipient']['addressLocation'] = $door;
			$label['recipient']['address']         = $door;

			if ( '' !== self::text( $street['orig_key'] ?? '' ) ) {
				$choice['selectedAddress'] = $street;
			}
		} else {
			$label['recipient']['pickupOfficeId'] = self::picked( 'office' );
			$choice['selectedOffice']             = self::picked( 'office' );
		}

		$order->update_meta_data( '_nashenski_pickup_speedy', $choice );
		$order->save();

		return $label;
	}

	/**
	 * Speedy's address record of the delivery: country and town, then the street with its details,
	 * a free text, or a quarter with its details.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function recipient_address_part( $order ) {
		$place   = self::place( $order );
		$choice  = (array) \Nashenski\Core\Request::label( 'pickup', array() );
		$street  = \Nashenski\Core\Request::label( 'door_street', array() );
		$kind    = self::text( $street['type'] ?? '' );
		$key     = self::text( $street['orig_key'] ?? '' );
		$free    = self::text( $choice['mysticQuarter'] ?? '' );
		$country = Places::of( 'countries' )->country_id( $place['country'] );
		$door    = array(
			'countryId' => $country,
			'siteId'    => self::town( $choice['city'] ?? $place['city'], $choice['state'] ?? $place['state'], $country, $choice['postcode'] ?? $place['postcode'] ),
		);
		$details = array();

		foreach ( self::DETAILS as $field => $name ) {
			if ( '' !== self::posted( $field ) ) {
				$details[ $name ] = self::posted( $field );
			}
		}

		if ( 'streets' === $kind ) {
			return $door + array( 'streetId' => str_replace( 'street-', '', $key ) ) + $details;
		}

		if ( '' !== $free ) {
			$door['addressNote'] = $free;

			if ( '300' === (string) $country ) {
				// Greece has no street list: the typed place, the old one-line details and the number.
				$door['addressLine1'] = $free . ' ' . self::posted( 'other' ) . ' ' . self::posted( 'streetNumber' );
				$door['postCode']     = $place['postcode'];
			}

			return $door;
		}

		if ( 'quarters' !== $kind ) {
			return $door;
		}

		// Choices saved before the detail fields have one line: block, entrance, floor, apartment, note.
		if ( ! $details && '' !== self::posted( 'other' ) ) {
			$words   = explode( ' ', self::posted( 'other' ) );
			$details = array_combine( array_slice( array( 'blockNo', 'entranceNo', 'floorNo', 'apartmentNo' ), 0, count( $words ) ), array_slice( $words, 0, 4 ) );

			if ( count( $words ) > 4 ) {
				$details['addressNote'] = implode( ' ', array_slice( $words, 4 ) );
			}
		}

		return $door + array( 'complexId' => str_replace( 'qtr-', '', $key ) ) + $details;
	}

	/**
	 * Who pays Speedy for the delivery, the declared value and the packing.
	 *
	 * @param array $label Label.
	 * @return array
	 */
	protected static function change_payer( $label ) {
		// A price the shop set is collected from the customer by the shop, so the shop pays Speedy.
		$payer    = 'fixed' === self::picked( 'fee_payer' ) ? 'SENDER' : self::picked( 'fee_payer' );
		$door     = $label['recipient']['addressLocation'] ?? null;
		$bulgaria = is_array( $door ) ? '100' === (string) ( $door['countryId'] ?? '' ) : 'BG' === ( $label['recipient']['country'] ?? '' );
		$cash     = ! empty( $label['service']['additionalServices']['cod']['amount'] );
		$extras   = 'SENDER' !== $payer && $cash && $bulgaria ? 'RECIPIENT' : 'SENDER';

		$label['payment'] = array(
			'courierServicePayer' => $payer,
			'declaredValuePayer'  => $extras,
			'packagePayer'        => $extras,
		);

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_speedy', 'admin_fee' ) ) {
			$label['payment']['administrativeFee'] = true;
		}

		return $label;
	}

	/**
	 * A cash on delivery amount with the shop's fixed delivery price added: only for an order whose
	 * amount was not set at checkout, and only when the shipment is made, never when it is changed
	 * or made again after a delete.
	 *
	 * @param mixed     $amount Amount.
	 * @param mixed     $price  Fixed price.
	 * @param \WC_Order $order  Order.
	 * @return mixed
	 */
	private static function with_delivery( $amount, $price, $order ) {
		$price = Price_Lists::positive( $price );

		// A label made again after a delete keeps the amount that already has the price.
		if ( '' === $price || Fee::from_checkout( $order ) || '' !== self::shipment( $order ) || '' !== (string) $order->get_meta( self::FIXED_ADDED ) ) {
			return $amount;
		}

		// shortcut: a FluentCart order gets no new delivery line, so the fixed price is left off; upgrade when its orders can take one.
		if ( Orders::is_fluent( $order ) ) {
			$order->add_order_note( __( 'Speedy: the fixed delivery price is not added to the cash on delivery amount of a FluentCart order. Collect the delivery in the order itself.', 'nashenski-commerce' ) );

			return $amount;
		}

		// Saved with the label, so only once Speedy made it.
		$order->update_meta_data( self::FIXED_ADDED, $price );
		$amount                          = number_format( (float) $amount + (float) $price, 2, '.', '' );
		self::$fixed[ $order->get_id() ] = array( $price, $amount );

		return $amount;
	}

	/**
	 * The extra services the box chose: declared value, review and test, and the fixed delivery
	 * price on the cash on delivery amount.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function change_services( $label, $order ) {
		$extras = isset( $label['service']['additionalServices'] ) && is_array( $label['service']['additionalServices'] ) ? $label['service']['additionalServices'] : array();
		$value  = \Nashenski\Core\Request::label( 'declaredValue' );
		$test   = self::TESTS[ self::picked( 'parcel_check' ) ] ?? '';

		unset( $extras['declaredValue'], $extras['obpd'] );

		if ( $value ) {
			$extras['declaredValue'] = self::declared( $value );
		}

		if ( '' !== $test ) {
			$extras['obpd'] = array(
				'option'                  => $test,
				'returnShipmentServiceId' => 'BG' === self::country( $order ) ? '505' : '202',
				'returnShipmentPayer'     => 'SENDER',
			);
		}

		if ( isset( $extras['cod']['amount'] ) && 'fixed' === self::picked( 'fee_payer' ) ) {
			$choice                  = (array) \Nashenski\Core\Request::label( 'pickup', array() );
			$extras['cod']['amount'] = self::with_delivery( $extras['cod']['amount'], $choice['fixed_price'] ?? '', $order );
		}

		unset( $label['service']['additionalServices'] );

		if ( $extras ) {
			$label['service']['additionalServices'] = $extras;
		}

		return $label;
	}

	/**
	 * Without the box: the fixed delivery price of the saved choice goes on the amount.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function change_cod( $label, $order ) {
		if ( isset( $label['service']['additionalServices']['cod']['amount'] ) ) {
			$choice = $order->get_meta( '_nashenski_pickup_speedy' );
			$amount = $label['service']['additionalServices']['cod']['amount'];

			$label['service']['additionalServices']['cod']['amount'] = self::with_delivery( $amount, is_array( $choice ) ? ( $choice['fixed_price'] ?? '' ) : '', $order );
		}

		return $label;
	}

	/**
	 * The delivery the customer pays to the shop with the cash on delivery, VAT included: what the
	 * checkout charged, else the fixed price (of this request in the box, else of the saved choice).
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private static function delivery( $order ) {
		if ( Fee::from_checkout( $order ) ) {
			return (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
		}

		$payer = self::picked( 'fee_payer' );

		if ( '' !== $payer && 'fixed' !== $payer ) {
			return 0.0;
		}

		$choice = '' === $payer ? $order->get_meta( '_nashenski_pickup_speedy' ) : \Nashenski\Core\Request::label( 'pickup', array() );

		return (float) Price_Lists::positive( is_array( $choice ) ? ( $choice['fixed_price'] ?? '' ) : '' );
	}

	/**
	 * A sum as Speedy takes it: two decimals, rounded like the order's own amounts.
	 *
	 * @param mixed $sum Sum.
	 * @return string
	 */
	private static function money( $sum ) {
		return number_format( round( (float) $sum, 8 ), 2, '.', '' );
	}

	/**
	 * The rows of the fiscal receipt Speedy prints for a cash on delivery in Bulgaria: the products,
	 * the fees and the delivery, each with its VAT group.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function change_fiscal_lines( $label, $order ) {
		unset( $label['service']['additionalServices']['cod']['fiscalReceiptItems'] );

		if ( 'BG' !== self::country( $order ) || 'cod' !== $order->get_payment_method() || ! Shop::yes( \Nashenski\Core\Settings::get( 'courier_speedy', 'cod_cash_receipt' ) ) ) {
			return $label;
		}

		$lines = $order->get_items();
		$rows  = array();

		if ( apply_filters( 'nashenski_rate_basket_with_fees', true ) ) {
			$lines = array_merge( $lines, $order->get_items( 'fee' ) );
		}

		foreach ( $lines as $line ) {
			// A free line and a discount are not rows of a receipt.
			if ( (float) $line->get_total() > 0 ) {
				$rows[] = array(
					'description'   => \Nashenski\Core\Text::for_label( $line->get_name(), 49 ),
					'vatGroup'      => \Nashenski\Core\Vat::group_letter( \Nashenski\Core\Vat::line_rate( $line, $order, false, 0 ) ),
					'amount'        => self::money( $line->get_total() ),
					'amountWithVat' => \Nashenski\Core\Vat::line_gross( $line ),
				);
			}
		}

		$delivery = self::delivery( $order );

		if ( $delivery > 0 ) {
			// The checkout's delivery has its own tax; a fixed price splits like the order line it becomes.
			$rate   = Fee::from_checkout( $order ) ? \Nashenski\Core\Vat::delivery_rate( $order ) : apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::order_delivery_percent( $order ), $order->get_shipping_country(), 'speedy' );
			$rows[] = array(
				'description'   => \Nashenski\Core\Text::for_label( 'Доставка', 49 ),
				'vatGroup'      => \Nashenski\Core\Vat::group_letter( $rate ),
				// A FluentCart delivery's rate is its own tax (0 when it has none), so the VAT comes out whatever WooCommerce's tax setting says.
				'amount'        => \Nashenski\Core\Vat::net_price( $delivery, $rate, Orders::is_fluent( $order ) ),
				'amountWithVat' => self::money( $delivery ),
			);
		}

		$label['service']['additionalServices']['cod']['fiscalReceiptItems'] = $rows;

		return $label;
	}

	/**
	 * The customer's note goes to the courier, as far as Speedy takes it.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	protected static function change_note( $label, $order ) {
		$note = (string) $order->get_customer_note();

		unset( $label['shipmentNote'] );

		if ( '' !== $note ) {
			$label['shipmentNote'] = mb_substr( $note, 0, 200 );
		}

		return $label;
	}

	/**
	 * The heaviest parcel Speedy takes for this label.
	 *
	 * @param array $label   Label.
	 * @param mixed $context The shipping method that asks, or nothing.
	 * @return float
	 */
	private static function label_max_kg( $label, $context ) {
		$to   = $context instanceof Rates && isset( $context->delivery_type ) ? $context->delivery_type : self::picked( 'type' );
		$from = self::sender_type();

		if ( '' === $to ) {
			$to = empty( $label['recipient']['address'] ) && empty( $label['recipient']['addressLocation'] ) ? 'office' : 'address';
		}

		// A parcel with a declared value is never above 32 kg.
		if ( ! empty( $label['service']['additionalServices']['declaredValue'] ) ) {
			return (float) apply_filters( 'nashenski_rate_max_parcel_weight', 32, $to, $from, 'speedy' );
		}

		return self::max_parcel_kg( $to, $from );
	}

	/**
	 * Heaviest parcel in kg: 50 from an address to an address, 32 otherwise (Rates::max_parcel_kg()).
	 *
	 * @param mixed $delivery_type  Where the parcel goes.
	 * @param mixed $send_from_type Where the shop hands it over.
	 * @return float
	 */
	public static function max_parcel_kg( $delivery_type = null, $send_from_type = null ): float {
		$door_to_door = 'address' === $delivery_type && 'office' !== $send_from_type && ! self::apply_volumetric_kg();

		return (float) apply_filters( 'nashenski_rate_max_parcel_weight', $door_to_door ? 50 : 32, $delivery_type, $send_from_type, 'speedy' );
	}

	/**
	 * Whether parcels are counted by volume (the declared value setting turns it on).
	 *
	 * @return bool
	 */
	public static function apply_volumetric_kg(): bool {
		return Shop::yes( \Nashenski\Core\Settings::get( 'courier_speedy', 'insure' ) );
	}

	/**
	 * For a price request: every parcel weighs at least the minimum, and one above the maximum
	 * becomes several. Too many parcels, or a weight that is no number, stop the calculation.
	 *
	 * @param array  $label   Label.
	 * @param mixed  $context The shipping method that asks, or nothing.
	 * @param string $courier Courier the hook fired for.
	 * @return array
	 * @throws Limit_Exceeded When a weight or the number of parcels is out of range.
	 */
	public static function enforce_min_kg( $label, $context = null, $courier = 'speedy' ) {
		if ( 'speedy' !== $courier ) {
			return $label;
		}
		$packs = $label['content']['parcels'] ?? null;

		if ( ! is_array( $packs ) || ! $packs ) {
			return $label;
		}

		$least = (float) apply_filters( 'nashenski_waybill_min_weight', 0.100, 'speedy' );
		$most  = self::label_max_kg( $label, $context );
		$limit = $context instanceof Rates ? $context->get_max_parcels() : 0;

		if ( ! is_finite( $least ) || $least <= 0 || ! is_finite( $most ) ) {
			throw new Limit_Exceeded( 'Speedy parcel weight limits are out of range.' );
		}

		Budget::check_parcels( count( $packs ), $limit );

		$parts = array();

		foreach ( $packs as $pack ) {
			$weight = is_numeric( $pack['weight'] ?? null ) ? (float) $pack['weight'] : $least;

			if ( ! is_finite( $weight ) ) {
				throw new Limit_Exceeded( 'Speedy parcel weight is out of range.' );
			}

			$weight = max( $weight, $least );
			$full   = $most > 0 && $weight > $most ? floor( $weight / $most ) : 0;
			$rest   = $weight - $full * $most;
			$count  = $full + ( $rest > 0 ? 1 : 0 );

			// Checked before the list grows, so a huge weight never becomes a huge list.
			Budget::check_parcels( count( $parts ) + $count, $limit );

			for ( $made = 1; $made <= $count; $made++ ) {
				$parts[] = array_merge(
					$pack,
					array(
						'weight' => round( $made <= $full ? $most : max( $rest, $least ), 3 ),
						'seqNo'  => count( $parts ) + 1,
					)
				);
			}
		}

		$label['content']['parcels'] = $parts;

		return $label;
	}

	/**
	 * What Speedy answered instead of doing what was asked, as one text.
	 *
	 * @param mixed $reply Reply.
	 * @return string
	 */
	private static function refusal( $reply ) {
		if ( ! is_array( $reply ) ) {
			return __( 'Speedy did not answer. Check the connection settings and try again.', 'nashenski-commerce' );
		}

		$error = $reply['error'] ?? '';
		$said  = is_array( $error ) ? ( $error['message'] ?? '' ) : $error;

		return is_string( $said ) && '' !== trim( $said ) ? $said : __( 'Speedy refused the request and gave no reason.', 'nashenski-commerce' );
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

		Shop::log( 'Speedy label for order #' . ( is_string( $id ) ? sanitize_key( $id ) : (int) $id ) . ' failed: ' . $error->getMessage() );

		return __( 'The Speedy label could not be made, and the order was not changed. Please try again.', 'nashenski-commerce' );
	}

	/**
	 * After a label: the delivery price on the order follows the payer the box chose. The receiver
	 * pays what Speedy charges, a fixed price is the shop's own, and a sender pays nothing extra.
	 *
	 * @param array $response Speedy's reply.
	 * @param int   $order_id Order id.
	 * @return bool Whether a fixed price went on the order's delivery lines.
	 */
	protected static function sync_order_delivery_price( $response, $order_id ) {
		$payer = self::picked( 'fee_payer' );
		$order = '' === $payer ? false : Orders::get( $order_id );

		// A FluentCart order keeps the total and the fee its checkout set (wc_tax_enabled() below runs before Fee::keep_total()).
		if ( ! $order || 'cod' !== $order->get_payment_method() || Orders::is_fluent( $order ) ) {
			return false;
		}

		$fee   = 0;
		$price = 0;
		$fixed = Price_Lists::positive( ( (array) \Nashenski\Core\Request::label( 'pickup', array() ) )['fixed_price'] ?? '' );

		if ( 'RECIPIENT' === $payer ) {
			$fee   = $response['price']['total'] ?? 0;
			$price = wc_tax_enabled() ? ( $response['price']['amount'] ?? 0 ) : $fee;
		} elseif ( 'fixed' === $payer && '' !== $fixed ) {
			// The shop's typed fee: split at the delivery's own rate, so the order line keeps it.
			$fee   = $fixed;
			$price = \Nashenski\Core\Vat::net_price( $fee, apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::order_delivery_percent( $order ), $order->get_shipping_country(), 'speedy' ) );
		}

		if ( Fee::keep_total( $order, $fee ) ) {
			return false;
		}

		$lines = $order->get_items( 'shipping' );
		foreach ( $lines as $line ) {
			$line->set_total( $price );
			$line->calculate_taxes();
			$line->save();
		}

		$order->calculate_totals();
		$order->save();

		return 'fixed' === $payer && '' !== $fixed && $lines;
	}

	/**
	 * A fixed delivery price added to the cash on delivery amount goes on the order too, so the
	 * documents and the NRA file show what the shop collects: on a delivery line still at 0, else
	 * on a new one, with VAT at the delivery's rate. An order with documents is not changed.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $price  Fixed price, VAT included.
	 * @param string    $amount Cash on delivery amount sent, the fixed price included.
	 */
	private static function fixed_on_order( $order, $price, $amount ) {
		// Only an order whose total lacks just this price: an order from an older checkout has it on its delivery line already.
		if ( abs( (float) $order->get_total() + (float) $price - (float) $amount ) >= 0.01 ) {
			return;
		}

		$money = wp_strip_all_tags( wc_price( $price, array( 'currency' => $order->get_currency() ) ) );

		if ( $order->get_meta( '_nashenski_receipt_number' ) || $order->get_meta( '_nashenski_invoice_number' ) ) {
			/* translators: %s: the fixed delivery price. */
			$order->add_order_note( sprintf( __( 'Speedy collects a delivery price of %s that the order does not show. The order already has documents, so it was not changed: issue a corrected document.', 'nashenski-commerce' ), $money ) );

			return;
		}

		$line = null;
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			// Our own line only: another plugin's line may get no delivery VAT.
			if ( 0.0 === (float) $item->get_total() && 0 === strpos( (string) $item->get_method_id(), 'nashenski' ) ) {
				$line = $item;
				break;
			}
		}

		if ( ! $line ) {
			$line = new \WC_Order_Item_Shipping();
			$line->set_method_title( __( 'Delivery (Speedy)', 'nashenski-commerce' ) );
			$line->set_method_id( 'nashenski_speedy' );
			$order->add_item( $line );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, as its recalculation reads it
		$exempt = apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order );
		$rate   = $exempt ? 0 : apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::order_delivery_percent( $order ), $order->get_shipping_country(), 'speedy' );
		$line->set_total( \Nashenski\Core\Vat::net_price( $price, $rate ) );
		$order->calculate_totals();
		$order->save();
		/* translators: %s: the fixed delivery price. */
		$order->add_order_note( sprintf( __( 'Speedy collects a fixed delivery price of %s, so it was added to the order.', 'nashenski-commerce' ), $money ) );
	}

	/**
	 * Sends a label to Speedy, as a new shipment or as a change of the one the order has, and saves
	 * it with the reply on the order.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array Label and reply, or a message.
	 */
	public static function submit_waybill( $label, $order ) {
		try {
			return \Nashenski\Courier\Waybills::send_once( $order, 'speedy', fn() => self::send_label( $label, $order ) );
		} finally {
			// Also when the lock, a stop or an error kept the label from going.
			unset( self::$fixed[ $order->get_id() ] );
		}
	}

	/**
	 * The work of submit_waybill(), under its lock.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array Label and reply, or a message.
	 */
	private static function send_label( $label, $order ) {
		$number = self::shipment( $order );
		$change = '' !== $number;

		if ( $change ) {
			$label['id'] = $number;
			$label       = apply_filters( 'nashenski_waybill_update_request', $label, $order, 'speedy' );
		} else {
			unset( $label['id'] );
			$label = apply_filters( 'nashenski_waybill_request', $label, $order, 'speedy' );
		}

		$reply = Places::of( 'api' )->send_waybill( $change ? 'update' : 'create', $label );
		$fixed = self::$fixed[ $order->get_id() ] ?? array();

		unset( self::$fixed[ $order->get_id() ] );

		if ( is_array( $reply ) && ! isset( $reply['error'] ) && isset( $reply['id'] ) ) {
			$label['id'] = $reply['id'];

			$order->update_meta_data( '_nashenski_waybill_speedy', $label );
			$order->update_meta_data( '_nashenski_tracking_speedy', $reply );
			$order->save();
			\Nashenski\Courier\Waybills::add_note( $order, 'Speedy', $change ? 'updated' : 'created', $reply['id'] );
			Fee::label_made( $order, self::label_mode( $order ) );

			if ( ! self::sync_order_delivery_price( $reply, $order->get_id() ) && $fixed ) {
				self::fixed_on_order( $order, ...$fixed );
			}

			$data = array(
				'shipmentStatus' => $reply,
				'label'          => $label,
			);
		} else {
			$data = array( 'message' => self::refusal( $reply ) );
		}

		do_action( 'nashenski_waybill_created', $data, $order, 'speedy' );

		return $data;
	}

	/**
	 * Cash on delivery as the order is paid now, since staff may change the payment after checkout:
	 * the amount of repair_cod() when the label has none, nothing to collect for another payment.
	 *
	 * @param array     $label Label.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function order_cod( $label, $order ) {
		if ( 'cod' === $order->get_payment_method() ) {
			return isset( $label['service']['additionalServices']['cod'] ) ? $label : self::repair_cod( $label, $order );
		}

		unset( $label['service']['additionalServices']['cod'] );

		if ( empty( $label['service']['additionalServices'] ) ) {
			unset( $label['service']['additionalServices'] );
		}

		return $label;
	}

	/**
	 * Makes or changes the shipment of an order from the label saved at checkout (checkout, orders
	 * list, automation).
	 *
	 * @param int $order_id Order id.
	 * @return array|null Label and reply, or a message; null when the order has no saved label.
	 */
	public static function create_waybill_on_order( $order_id ) {
		$order = Orders::get( $order_id );
		$label = $order ? $order->get_meta( '_nashenski_waybill_speedy' ) : null;

		if ( ! $label || ! is_array( $label ) ) {
			return null;
		}

		try {
			$label = self::change_cod( self::change_note( self::change_sender( self::order_cod( $label, $order ) ), $order ), $order );

			return self::submit_waybill( self::change_fiscal_lines( $label, $order ), $order );
		} catch ( \Throwable $error ) {
			// Nothing thrown here may stop the checkout that called us.
			return array( 'message' => self::failed( $order, $error ) );
		}
	}

	/**
	 * The customer's choice on a FluentCart order, as WooCommerce's picker leaves it: the office or automat
	 * of the checkout, else the door with FluentCart's street lines as the typed address (Speedy takes free
	 * text there, as the checkout sends a typed quarter), so the box shows it and sends that address.
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return array
	 */
	public static function order_choice( $order ) {
		$lines  = $order->get_items( 'shipping' );
		$line   = reset( $lines );
		$picked = $line ? $line->get_meta( '_nashenski_pickup' ) : '';

		if ( is_array( $picked ) && '' !== self::text( $picked['selectedOffice'] ?? '' ) ) {
			return $picked;
		}

		$place = self::place( $order );

		return array(
			'type'          => 'address',
			'mysticQuarter' => trim( $place['address_1'] . ' ' . $place['address_2'] ),
			'country'       => $place['country'],
			'state'         => $place['state'],
			'city'          => $place['city'],
			'postcode'      => $place['postcode'],
		);
	}

	/**
	 * The label WooCommerce's checkout leaves on a Speedy order (Rates::create_waybill(), kept by
	 * Cart::keep_checkout_label()), for a FluentCart order, which has no rate step: the sender of the
	 * settings, the receiver at the office or automat chosen or at the door, one parcel of the order's
	 * weight, service 505 (202 abroad, where the shop pays: F3e), the payer of the checkout's decision
	 * (the recipient when the customer pays the courier, else the shop, which collects the delivery)
	 * and cash on delivery of the order total. The fiscal rows come when it is sent.
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return array
	 */
	public static function order_label( $order ) {
		$choice = self::order_choice( $order );
		$label  = self::change_contact( self::change_sender( array() ), $order );
		$kg     = 0.0;
		$names  = array();

		if ( 'address' === $choice['type'] ) {
			list( $country, $town ) = self::order_town( $order );
			// As at checkout: no door for a town Speedy does not know; staff choose it in the box.
			$door = null === $town ? array() : array(
				'countryId' => $country,
				'siteId'    => $town,
			) + ( '' === $choice['mysticQuarter'] ? array() : array( 'addressNote' => $choice['mysticQuarter'] ) );

			$label['recipient']['addressLocation'] = $door;
			$label['recipient']['address']         = $door;
		} else {
			$label['recipient']['pickupOfficeId'] = self::text( $choice['selectedOffice'] );
			$label['recipient']['country']        = self::country( $order );
		}

		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$kg     += $product ? Shop::kg( $product ) * (float) $item->get_quantity() : 0;
			$names[] = \Nashenski\Core\Text::for_label( $item->get_name() );
		}

		// shortcut: one parcel of the order weight (WooCommerce's checkout splits it at the weight limit and packs by product sizes), so staff split a heavier order in the box; split it as Rates::parcels_part() does when FluentCart shops ship heavy orders.
		$parcel = array(
			'seqNo'  => 1,
			'weight' => round( max( (float) apply_filters( 'nashenski_waybill_min_weight', 0.100, 'speedy' ), $kg > 0 ? $kg : (float) apply_filters( 'nashenski_rate_default_weight', 1, array(), null, 'speedy' ) ), 3 ),
		);

		if ( Shop::yes( \Nashenski\Core\Settings::get( 'courier_speedy', 'locker_size' ) ) ) {
			// Without product sizes every parcel is a 17 cm cube, as at checkout.
			$parcel['size'] = apply_filters( 'nashenski_rate_default_size', array_fill_keys( array( 'width', 'depth', 'height' ), 17 ), array(), null, 'speedy' );
		}

		$label['content'] = array(
			'package'  => 'BOX',
			'contents' => \Nashenski\Core\Text::for_label( implode( ', ', $names ), 99 ),
			'parcels'  => array( $parcel ),
		);
		$service          = 'BG' === self::country( $order ) ? '505' : '202';
		$label['service'] = array(
			'autoAdjustPickupDate' => true,
			'serviceId'            => $service,
			'serviceIds'           => array( $service ),
		);
		// As Rates::payer_part(): the extras follow the delivery's payer.
		$label['payment'] = array_fill_keys( array( 'courierServicePayer', 'declaredValuePayer', 'packagePayer' ), 'customer' === Fee::payer( $order ) ? 'RECIPIENT' : 'SENDER' );

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_speedy', 'admin_fee' ) ) {
			$label['payment']['administrativeFee'] = true;
		}

		if ( Shop::yes( \Nashenski\Core\Settings::get( 'courier_speedy', 'insure' ) ) ) {
			$label['service']['additionalServices']['declaredValue'] = self::declared( $order->get_total() );
		}

		return self::order_cod( $label, $order );
	}

	/**
	 * What the box still has to choose before a label can be sent, as a text; '' when it is complete.
	 *
	 * @return string
	 */
	private static function missing_choice() {
		$type   = self::picked( 'type' );
		$choice = (array) \Nashenski\Core\Request::label( 'pickup', array() );

		if ( ! in_array( $type, array( 'office', 'automat', 'address' ), true ) ) {
			return __( 'Choose where to deliver: office, automat or address.', 'nashenski-commerce' );
		}

		if ( 'address' !== $type && '' === self::picked( 'office' ) ) {
			return __( 'Choose an office for the delivery.', 'nashenski-commerce' );
		}

		if ( 'address' === $type && '' === self::picked( 'door_street', 'orig_key' ) && '' === self::text( $choice['mysticQuarter'] ?? '' ) ) {
			return __( 'Choose a street for the delivery.', 'nashenski-commerce' );
		}

		if ( '' === self::picked( 'fee_payer' ) ) {
			return __( 'Choose who pays for the delivery.', 'nashenski-commerce' );
		}

		if ( '' !== self::posted( 'sender_place' ) && 'address' === self::sender_type() && null === self::sender_client( self::posted( 'sender_place' ) ) ) {
			return __( 'The sender address is not in your Speedy profile. Choose another one.', 'nashenski-commerce' );
		}

		return '';
	}

	/**
	 * Makes or changes the label the box asks for.
	 */
	public static function create_waybill() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::expired() );
		}
		if ( ! current_user_can( \Nashenski\Courier\Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( \Nashenski\Courier\Waybill_Box::no_right() );
		}

		$order = \Nashenski\Core\Request::label_order();
		$stop  = Fee::label_refusal( $order, self::label_mode( $order ) );
		$stop  = '' !== $stop ? $stop : self::missing_choice();

		if ( '' !== $stop ) {
			wp_send_json_error( array( 'message' => $stop ) );
		}

		try {
			$label = (array) \Nashenski\Core\Request::label( 'waybill', array() );
			$label = self::change_contact( self::change_note( self::change_sender( $label ), $order ), $order );
			$label = self::change_services( self::change_payer( self::change_recipient( $label, $order ) ), $order );
			$data  = self::submit_waybill( self::change_fiscal_lines( $label, $order ), $order );
		} catch ( \Throwable $error ) {
			$data = self::failed( $order, $error );
		}

		if ( ! is_array( $data ) ) {
			wp_send_json_error( array( 'message' => $data ) );
		}

		wp_send_json_success( $data );
	}

	/**
	 * Cancels the shipment of the order at Speedy. When Speedy does not cancel it, the label stays.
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

		$reply = Places::of( 'api' )->send_waybill(
			'delete',
			array(
				'shipmentId' => $number,
				'comment'    => 'Нулиране',
			)
		);

		if ( ! is_array( $reply ) || isset( $reply['error'] ) ) {
			wp_send_json_error( array( 'message' => self::refusal( $reply ) ) );
		}

		$order->update_meta_data( '_nashenski_tracking_speedy', '' );
		$order->update_meta_data( '_nashenski_tracking_log_speedy', '' );
		$order->save();
		\Nashenski\Courier\Waybills::add_note( $order, 'Speedy', 'deleted', $number );

		wp_send_json_success( $reply );
	}

	/**
	 * Asks Speedy where the shipment of the order is and saves the answer on the order.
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
				'shipment'    => \Nashenski\Courier\Tracking_Steps::box_steps( $order, 'speedy', self::shipment( $order ) ),
			)
		);
	}

	/**
	 * Asks Speedy where the order's shipment is and saves the rows on the order (only when they
	 * changed). For the box button and the hourly check.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $save  Save the order here; false when the caller saves it once (the hourly check).
	 * @return array|string The tracking rows, or why Speedy gave none.
	 */
	public static function fetch_tracking( $order, $save = true ) {
		$number = self::shipment( $order );

		if ( '' === $number ) {
			return __( 'Invalid parcel number.', 'nashenski-commerce' );
		}

		$client = Places::of( 'api' );
		$reply  = $client->send_request( $client::PATH_TRACKING, array( 'parcels' => array( array( 'id' => $number ) ) ) );
		$rows   = is_array( $reply ) ? ( $reply['parcels'][0]['operations'] ?? null ) : null;

		if ( ! is_array( $rows ) ) {
			return self::refusal( $reply );
		}

		if ( $order->get_meta( '_nashenski_tracking_log_speedy' ) !== $rows ) {
			$order->update_meta_data( '_nashenski_tracking_log_speedy', $rows );
			if ( $save ) {
				$order->save();
			}
		}

		return $rows;
	}

	/**
	 * Sends one PDF with the labels of the parcels named in the link to the browser.
	 */
	public static function handle_print() {
		if ( ! check_ajax_referer( \Nashenski\Courier\Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_die( esc_html__( 'This link has expired. Reload the order page and try again.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
		\Nashenski\Courier\Waybill_Box::check_download( current_user_can( 'manage_woocommerce' ) );

		$ids = array_values( preg_grep( '/^[A-Za-z0-9_-]+$/', explode( '|', self::posted( 'parcels' ) ) ) );

		if ( ! $ids ) {
			wp_die( esc_html__( 'Invalid parcel number.', 'nashenski-commerce' ), '', array( 'response' => 400 ) );
		}

		$ask = array(
			'paperSize' => self::posted( 'size' ),
			'parcels'   => array(),
		);

		foreach ( $ids as $id ) {
			$ask['parcels'][] = array( 'parcel' => array( 'id' => $id ) );
		}

		if ( '' !== self::posted( 'awbsc' ) ) {
			$ask['additionalWaybillSenderCopy'] = self::posted( 'awbsc' );
		}

		$client = Places::of( 'api' );
		$file   = (string) $client->send_request( $client::PATH_WAYBILL_PRINT, $ask, true );

		if ( '' === $file ) {
			\Nashenski\Courier\Waybill_Box::no_file( 'Speedy' );
		}

		\Nashenski\Courier\Waybills::download_send( '', $ids[0] . '.pdf', 'application/pdf', true, $file );
	}
}
