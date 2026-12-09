<?php
/**
 * Econt delivery as a WooCommerce shipping method: to an office, a parcel locker or an address.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Econt;

use Nashenski\Courier\Econt\Api as Econt_Client;
use Nashenski\Pricing\Delivery_Price;
use Nashenski\Pricing\On_Request;
use Nashenski\Pricing\Price_Lists;
use Nashenski\Pricing\Public_Price;
use Nashenski\Courier\Automation;
use Nashenski\Courier\Fee;
use Nashenski\Packing\Box_Packer;
use Nashenski\Packing\Budget;
use Nashenski\Packing\Limit_Exceeded;
use Nashenski\Packing\Item;
use Nashenski\Packing\Box_Size;

defined( 'ABSPATH' ) || exit;

/**
 * One instance per shipping zone row. The shopper's choice comes from the picker cookie; Econt
 * prices it, and the body it priced waits in the session until the order is placed.
 */
class Rates extends \WC_Shipping_Method {
	const ID = 'nashenski_econt';

	/**
	 * Cookie the checkout picker writes.
	 */
	const COOKIE = 'nashenski_pickup_econt';

	/**
	 * Session key of the body Econt priced.
	 */
	const DRAFT = 'nashenski_waybill_draft_econt';

	/**
	 * Side of a parcel in cm when no size is known.
	 */
	const SIDE = 17;

	/**
	 * Lightest parcel Econt takes, in kg.
	 */
	const MIN_WEIGHT = 0.1;

	/**
	 * What a money setting needs besides its texts.
	 */
	const AMOUNT = array(
		'type'        => 'number',
		'placeholder' => '0',
		'default'     => '',
	);

	/**
	 * The plugin's services (clients).
	 *
	 * @var mixed
	 */
	public $services;

	/**
	 * The shopper's choice, or '' when there is none.
	 *
	 * @var array|string|null
	 */
	public $cookie_data;

	/**
	 * The package being priced.
	 *
	 * @var array|null
	 */
	public $package;

	/**
	 * Setting: office, automat or address.
	 *
	 * @var string|null
	 */
	public $delivery_type;

	/**
	 * Setting: order total from which delivery in Bulgaria is free.
	 *
	 * @var mixed
	 */
	public $free_shipping_over;

	/**
	 * Setting: the same per country, as "RO=150, GR=200".
	 *
	 * @var mixed
	 */
	public $free_shipping_by_country;

	/**
	 * Setting: the most the receiver pays Econt.
	 *
	 * @var mixed
	 */
	public $fixed_price;

	/**
	 * Setting: payment methods with which the customer pays the courier.
	 *
	 * @var mixed
	 */
	public $customer_pays = array();

	/**
	 * Setting: no, review or test.
	 *
	 * @var string|null
	 */
	public $test;

	/**
	 * Setting: yes when Econt texts the customer.
	 *
	 * @var string|null
	 */
	public $sms;

	/**
	 * Whether this delivery is free for the cart.
	 *
	 * @var bool
	 */
	public $free_shipping = false;

	/**
	 * Work limit of the calculation that runs now.
	 *
	 * @var Budget|null
	 */
	private $packing_budget = null;

	/**
	 * True once the calculation went over its work limit.
	 *
	 * @var bool
	 */
	private $resource_rejected = false;

	/**
	 * Sets the method up for a zone row.
	 *
	 * @param int $instance_id Zone row.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->instance_id        = absint( $instance_id );
		$this->services           = nashenski()->services();
		$this->method_title       = __( 'Nashenski Commerce - Econt', 'nashenski-commerce' );
		$this->method_description = __( 'Delivery with Econt to an office, a locker or an address, priced by Econt at checkout.', 'nashenski-commerce' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->enabled            = 'yes';

		// The form and the REST API both save through this filter.
		add_filter( 'woocommerce_shipping_' . $this->id . '_instance_settings_values', array( Price_Lists::class, 'clean_amounts' ), 10, 2 );

		$this->set_up();
	}

	/**
	 * Reads the saved settings. Safe to call again.
	 */
	public function set_up() {
		$this->init_form_fields();
		$this->init_settings();

		// Property => setting.
		foreach ( array(
			'title'                    => 'title',
			'delivery_type'            => 'delivery',
			'free_shipping_by_country' => 'free_shipping_by_country',
			'customer_pays'            => 'customer_pays',
			'test'                     => 'parcel_check',
			'sms'                      => 'sms_notice',
		) as $property => $setting ) {
			$this->$property = $this->get_option( $setting );
		}
		$this->free_shipping_over = Price_Lists::non_negative( $this->get_option( 'free_over' ) );
		$this->fixed_price        = Price_Lists::positive( $this->get_option( 'flat_price' ) );
		$this->tax_status         = wc_tax_enabled() ? 'taxable' : 'none';

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * The settings of a zone row.
	 */
	public function init_form_fields() {
		$no = __( 'No', 'nashenski-commerce' );

		$this->instance_form_fields = array(
			'title'                    => self::tipped(
				__( 'Name at checkout', 'nashenski-commerce' ),
				__( 'Shown to customers in the list of delivery options.', 'nashenski-commerce' ),
				array(
					'type'    => 'text',
					'default' => __( 'Econt', 'nashenski-commerce' ),
				)
			),
			'delivery'                 => self::dropdown(
				__( 'Deliver to', 'nashenski-commerce' ),
				array(
					'office'  => __( 'Office', 'nashenski-commerce' ),
					'automat' => __( 'Automat', 'nashenski-commerce' ),
					'address' => __( 'Address', 'nashenski-commerce' ),
				),
				''
			),
			'parcel_check'             => self::dropdown( __( 'Review or test before payment', 'nashenski-commerce' ), \Nashenski\Core\Lists::parcel_checks() ),
			'international'            => self::tipped(
				__( 'Ship abroad', 'nashenski-commerce' ),
				__( 'Prices for these countries come only from Econt, not from the public price list.', 'nashenski-commerce' ),
				self::dropdown(
					'',
					array(
						'no'  => $no,
						'yes' => __( 'Yes, to Romania and Greece', 'nashenski-commerce' ),
					)
				)
			),
			'sms_notice'               => array( 'description' => __( 'Econt texts the customer about the delivery.', 'nashenski-commerce' ) ) + self::dropdown(
				__( 'Text message to the customer', 'nashenski-commerce' ),
				array(
					'no'  => $no,
					'yes' => __( 'Yes', 'nashenski-commerce' ),
				)
			),
			'free_over'                => self::tipped(
				__( 'Free delivery for orders over', 'nashenski-commerce' ),
				__( 'Free shipping at or above total cart price.', 'nashenski-commerce' ),
				self::AMOUNT
			),
			'free_shipping_by_country' => self::tipped(
				__( 'Free shipping over, abroad', 'nashenski-commerce' ),
				__( 'Country code and order total, for example RO=150, GR=200. Countries not listed get no free shipping.', 'nashenski-commerce' ),
				// A text field for the pairs; the rest as for an amount.
				array(
					'type'        => 'text',
					'placeholder' => 'RO=150, GR=200',
				) + self::AMOUNT
			),
			'flat_price'               => self::tipped(
				__( 'The most the customer pays for delivery', 'nashenski-commerce' ),
				__( 'The customer pays Econt up to this amount and you pay the rest. Bulgaria only.', 'nashenski-commerce' ),
				self::AMOUNT
			),
			'customer_pays'            => Fee::field(),
		);
	}

	/**
	 * A setting with a help tip.
	 *
	 * @param string $title Title.
	 * @param string $tip   Help text.
	 * @param array  $field The rest of the field.
	 * @return array
	 */
	private static function tipped( $title, $tip, $field ) {
		return array(
			'title'       => $title,
			'description' => $tip,
			'desc_tip'    => true,
		) + $field;
	}

	/**
	 * A setting with choices.
	 *
	 * @param string $title   Title.
	 * @param array  $choices Value => text.
	 * @param string $initial Choice of a new method.
	 * @return array
	 */
	private static function dropdown( $title, $choices, $initial = 'no' ) {
		return array(
			'title'   => $title,
			'type'    => 'select',
			'default' => $initial,
			'options' => $choices,
		);
	}

	/**
	 * A money setting is saved as typed when it is a number of zero or more, else empty.
	 *
	 * @param string $key   Setting.
	 * @param mixed  $value Posted value.
	 * @return mixed
	 */
	public function validate_number_field( $key, $value ) {
		return Price_Lists::non_negative( $this->validate_text_field( $key, $value ) );
	}

	/**
	 * Econt delivers in Bulgaria and, when the setting says so, to Romania and Greece.
	 *
	 * @param array $package Package.
	 * @return bool
	 */
	public function is_available( $package ) {
		$countries = 'yes' === $this->get_option( 'international' ) ? array( 'BG', ...Delivery_Price::ABROAD['econt'] ) : array( 'BG' );
		$countries = apply_filters( 'nashenski_rate_countries', $countries, 'econt' );

		return in_array( $package['destination']['country'] ?? '', $countries, true );
	}

	/**
	 * The picker cookie: the choice as an array, or '' when the shopper made none.
	 *
	 * @return array|string
	 */
	public static function read_pickup() {
		return \Nashenski\Core\Cart::picker_cookie( self::COOKIE );
	}

	/**
	 * A value of the shopper's choice, '' when it is not there.
	 *
	 * @param string $key Cookie key.
	 * @return mixed
	 */
	private function chosen( $key ) {
		return is_array( $this->cookie_data ) ? ( $this->cookie_data[ $key ] ?? '' ) : '';
	}

	/**
	 * A value of the package destination, '' when it is not there.
	 *
	 * @param string $key Destination key.
	 * @return mixed
	 */
	private function destination( $key ) {
		return is_array( $this->package ) ? ( $this->package['destination'][ $key ] ?? '' ) : '';
	}

	/**
	 * Country Econt delivers to: the picker's, except that a Bulgarian choice does not stand
	 * against a package for another country.
	 *
	 * @return string
	 */
	public function courier_country() {
		$picked  = $this->chosen( 'country' );
		$package = $this->destination( 'country' );

		return '' === $picked || ( 'BG' === $picked && ! in_array( $package, array( '', 'BG' ), true ) ) ? $package : $picked;
	}

	/**
	 * Country the label is made for: where the chosen office or address is.
	 *
	 * @return string
	 */
	public function label_country() {
		$picked = $this->chosen( 'country' );

		return '' === $picked ? $this->courier_country() : $picked;
	}

	/**
	 * The work limit of this calculation. Throws once the calculation was rejected.
	 *
	 * @return Budget
	 * @throws Limit_Exceeded When the calculation went over its limit.
	 */
	public function packing_budget() {
		if ( $this->resource_rejected ) {
			throw new Limit_Exceeded( 'This Econt calculation was stopped at its work limit.' );
		}
		if ( ! $this->packing_budget ) {
			$this->packing_budget = new Budget();
		}

		return $this->packing_budget;
	}

	/**
	 * Adds the Econt rate of a package. A cart over the packing limits gets a rate with the price to
	 * be agreed (owner, 2026-11-18), except to a locker, which cannot take it.
	 *
	 * @param array $package Package.
	 */
	public function calculate_shipping( $package = array() ) {
		$this->cookie_data       = self::read_pickup();
		$this->package           = $package;
		$this->packing_budget    = new Budget();
		$this->resource_rejected = false;

		try {
			$rate = $this->rate();
			if ( $rate ) {
				// A listener may have used the budget up and hidden it.
				$this->packing_budget()->spend( 0 );
				$this->add_rate( $rate );
			}
		} catch ( Limit_Exceeded ) {
			$this->resource_rejected = true;
			WC()->session->set( self::DRAFT, null );

			if ( 'automat' !== $this->delivery_type ) {
				$this->add_rate( On_Request::too_big( $this, On_Request::SIZE, $this->chosen_and_complete() ) );
			}
		}
	}

	/**
	 * Whether this method is the one chosen for the first package, with a whole choice.
	 *
	 * @return bool
	 */
	private function chosen_and_complete() {
		$picked = WC()->session->get( 'chosen_shipping_methods' );

		return isset( $picked[0] ) && $this->id . ':' . $this->instance_id === $picked[0] && $this->choice_is_complete();
	}

	/**
	 * The rate for the package: priced when the shopper's choice is complete, a promise of a price otherwise.
	 *
	 * @return array|null Arguments for add_rate(), or null for no rate.
	 */
	private function rate() {
		$budget = $this->packing_budget();
		$budget->spend( count( (array) ( $this->package['contents'] ?? array() ) ) );

		$too_big = 'automat' === $this->delivery_type && ! Checkout::fits_largest_locker( $this->package, $budget );
		if ( apply_filters( 'nashenski_rate_locker_unavailable', $too_big, $this, 'econt' ) ) {
			return null;
		}
		do_action( 'nashenski_rate_started', $this, 'econt' );

		$rate    = array(
			'label'     => $this->title,
			'cost'      => 0,
			'meta_data' => array(
				'_nashenski_delivery' => $this->delivery_type,
				'validated'           => false,
			),
		);
		$asked   = '';
		$country = apply_filters( 'nashenski_checkout_destination_country', $this->destination( 'country' ), $this, 'econt' );

		// Priced only as the method chosen for the first package.
		if ( $this->chosen_and_complete() ) {
			// Econt wants a phone or an email: with neither, its error only means the shopper is not done typing, so none is kept for the owner.
			$quote = Public_Price::ask( fn() => $this->fetch_rate(), $this->has_contact() ? 'econt' : '' );
			if ( 'BG' === $this->courier_country() ) {
				$quote = Public_Price::fallback( 'econt', $quote, $this );
			}
			if ( ! empty( $quote['public_price'] ) ) {
				$rate['meta_data']['price_source'] = 'public';
			}
			$rate['request_data']                   = $quote;
			$rate['meta_data']['validated']         = ! isset( $quote['errors'] );
			$rate['meta_data']['_nashenski_pickup'] = $this->cookie_data;

			$price = $quote['price'] ?? 0;
			$typed = null;
			if ( isset( $quote['errors'] ) ) {
				$asked = On_Request::failed( 'econt', $this->courier_country(), $quote['errors'] );
				$price = 0;
			}
			// Econt gave no price of its own: in Bulgaria the shop's fixed price, as with Speedy, not the public one.
			if ( ( $asked || ! empty( $quote['public_price'] ) ) && $this->fixed_price && 'BG' === $this->chosen( 'country' ) ) {
				$typed = $this->fixed_price;
				$price = \Nashenski\Core\Vat::net_price( $typed, apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::delivery_percent( $country ), $country, 'econt' ) );
				unset( $rate['meta_data']['price_source'] );
			}
			if ( ! empty( $price ) ) {
				$rate['cost'] = $price;
				if ( wc_tax_enabled() ) {
					$rate['taxes'] = \Nashenski\Core\Vat::delivery_taxes( $price, $country, null, $typed );
				}
			}
			// Econt was asked and nothing is due: the delivery is free.
			$this->free_shipping = $this->free_shipping || ( ! $rate['cost'] && $rate['meta_data']['validated'] );
		} elseif ( 'BG' !== $this->courier_country() ) {
			// Abroad there is no price before the shopper picks the address.
			$rate['meta_data']['address_missing'] = true;
		}

		if ( $this->free_shipping ) {
			$rate['meta_data']['free_shipping'] = true;
			$rate['cost']                       = 0;
			unset( $rate['taxes'], $rate['meta_data']['price_source'] );
		}
		if ( 'BG' === $this->label_country() && Fee::customer_pays_cart( $this->customer_pays, $this->chosen( 'payment' ) ) ) {
			$rate = Fee::rate( $rate );
		}

		$free_from = Price_Lists::free_over( $this->label_country(), $this->free_shipping_over, $this->free_shipping_by_country );
		if ( (float) $free_from > 0 ) {
			$rate['meta_data']['nashenski_free_over'] = $free_from;
		}

		// Econt gave no price: the order goes through with the price to be agreed (owner, 2026-11-18).
		if ( $asked ) {
			$rate = On_Request::rate( $rate, $asked, true );
		}

		return apply_filters( 'nashenski_rate_result', $rate, $this, 'econt' );
	}

	/**
	 * Whether the cookie holds a whole choice for this method: its own delivery type and an office,
	 * or a named street or quarter with its details.
	 *
	 * @return bool
	 */
	private function choice_is_complete() {
		$type  = $this->chosen( 'type' );
		$place = $this->chosen( 'selectedAddress' );
		$named = is_array( $place ) && is_string( $place['label'] ?? null ) && '' !== trim( $place['label'] );

		return '' !== $type && $type === $this->delivery_type && ( ( $named && self::has_details( $this->cookie_data ) ) || ! empty( $this->chosen( 'selectedOffice' ) ) );
	}

	/**
	 * Whether a street has its number, or a quarter one of block, entrance, floor and apartment.
	 * A cookie from before those four fields counts with its one combined text.
	 *
	 * @param mixed $cookie The shopper's choice.
	 * @return bool
	 */
	private static function has_details( $cookie ) {
		$filled = function ( $key ) use ( $cookie ) {
			return is_scalar( $cookie[ $key ] ?? null ) && '' !== trim( (string) $cookie[ $key ] );
		};
		$parts  = array( 'blockNumber', 'entranceNumber', 'floorNumber', 'apartmentNumber' );

		$kind = $cookie['selectedAddress']['type'] ?? '';
		if ( 'streets' === $kind ) {
			return $filled( 'streetNumber' );
		}

		return 'quarters' === $kind && ( array() !== array_filter( $parts, $filled ) || ( ! array_intersect_key( array_flip( $parts ), $cookie ) && $filled( 'other' ) ) );
	}

	/**
	 * Asks Econt what the delivery costs and keeps the body for the label.
	 *
	 * @return array 'price' (text, '0' when none) and, when Econt gave none, 'errors'.
	 */
	public function fetch_rate() {
		$this->packing_budget()->spend( 0 );

		$label = $this->create_waybill();
		$body  = apply_filters(
			'nashenski_rate_request',
			array(
				'label' => $label,
				'mode'  => 'calculate',
			),
			$this,
			'econt'
		);
		$this->packing_budget()->spend( 0 );

		if ( isset( $body['label']['senderOfficeCode'] ) ) {
			unset( $body['label']['senderAddress'] );
		}

		// What the shop's own filters changed in the services stays known; the cookie can never say so.
		$draft                              = $body;
		$draft[ Service_Policy::OVERRIDES ] = Service_Policy::capture_overrides( $label, $body['label'] ?? array() );
		WC()->session->set( self::DRAFT, $draft );

		$reply = Places::of( 'api', $this->services )->send_waybill(
			'calculate',
			$body,
			array(
				'country_code' => $this->cookie_data['country'] ?? $this->destination( 'country' ),
				'name'         => $this->cookie_data['city'] ?? $this->destination( 'city' ),
				'region'       => $this->cookie_data['state'] ?? $this->destination( 'state' ),
				'post_code'    => $this->destination( 'postcode' ),
			)
		);

		$quote  = array( 'price' => '0' );
		$due    = 'BG' === $this->label_country() ? 'receiverDueAmount' : 'senderDueAmount';
		$failed = array( 'message' => __( 'The delivery price could not be calculated. Try again in a minute.', 'nashenski-commerce' ) );

		if ( ! is_array( $reply ) ) {
			// No login.
			$quote['errors'] = $failed;
		} elseif ( isset( $reply['success'], $reply['error'] ) && ! $reply['success'] ) {
			$quote['errors'] = array( 'message' => $reply['error'] );
		} elseif ( in_array( $reply['type'] ?? '', array( 'ExInvalidParam', 'ExException', 'ExInvalidData' ), true ) ) {
			$quote['errors'] = $reply;
		} elseif ( isset( $reply['label'][ $due ] ) ) {
			$quote['price'] = \Nashenski\Core\Vat::net_price( $reply['label'][ $due ] );
		} elseif ( ! $this->free_shipping ) {
			// A reply with no amount is an error, never a free delivery.
			$quote['errors'] = $failed;
		}

		return $quote;
	}

	/**
	 * The label Econt prices: sender, receiver, parcel, services and who pays.
	 *
	 * @return array
	 */
	private function create_waybill() {
		$label = $this->sender() + $this->receiver() + $this->basket_part() + $this->extras_part() + $this->payer_part();

		if ( 'BG' !== $this->label_country() ) {
			// Abroad the shop always pays Econt.
			unset( $label['paymentReceiverMethod'], $label['paymentReceiverAmount'] );
			$label['paymentSenderMethod'] = $this->sender_pays_by();
		}

		return $label;
	}

	/**
	 * How the shop pays Econt, from its profile.
	 *
	 * @return string
	 */
	private function sender_pays_by() {
		return Places::of( 'account', $this->services )->sender_pay_method();
	}

	/**
	 * The shop: its Econt client, the contact person and the office or address parcels leave from.
	 *
	 * @return array
	 */
	private function sender() {
		$profile = Places::of( 'account', $this->services )->account_data();
		$from    = \Nashenski\Core\Settings::get( 'courier_econt', 'sender_kind' );
		$address = \Nashenski\Core\Settings::get( 'courier_econt', 'sender_address' );
		$sender  = array(
			'senderClient'  => $profile['client'] ?? null,
			'senderAgent'   => array(
				'name'   => \Nashenski\Core\Settings::get( 'courier_econt', 'sender_name' ),
				'phones' => array( \Nashenski\Core\Settings::get( 'courier_econt', 'sender_phone' ) ),
			),
			'senderAddress' => 'address' === $from && '' !== (string) $address ? ( $profile['addresses'][ $address ] ?? '' ) : '',
		);
		if ( 'office' === $from ) {
			$sender['senderOfficeCode'] = str_replace( 'officeID-', '', (string) \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office' ) );
		}

		return $sender;
	}

	/**
	 * Whether the customer gave a phone or an email, the two Econt asks of a receiver (see receiver()).
	 *
	 * @return bool
	 */
	private function has_contact() {
		return '' !== trim( (string) $this->chosen( 'phone' ) ) || '' !== trim( (string) ( WC()->session->get( 'customer' )['email'] ?? '' ) );
	}

	/**
	 * The customer: a person or a company, and the office or address the picker holds.
	 *
	 * @return array
	 */
	private function receiver() {
		if ( ! is_array( $this->cookie_data ) ) {
			return array();
		}
		$person = array(
			'name'   => $this->chosen( 'receiver' ),
			'phones' => array( $this->chosen( 'phone' ) ),
		);
		$email  = WC()->session->get( 'customer' )['email'] ?? '';
		if ( $email ) {
			$person['email'] = $email;
		}

		$client = $person + array( 'juridicalEntity' => false );
		if ( $this->chosen( 'billing_to_company' ) ) {
			$client['juridicalEntity'] = true;
			$client['molName']         = $this->chosen( 'billing_company_mol' );
			if ( $this->chosen( 'billing_company' ) ) {
				$client['name'] = $this->chosen( 'billing_company' );
			}
			$vat = (string) $this->chosen( 'billing_vat_number' );
			if ( $vat ) {
				$country = WC()->session->get( 'customer' )['country'] ?? '';
				$client  = array_merge( $client, Waybill::company_numbers( $vat, $country ? $country : $this->label_country() ) );
			}
		}

		$receiver = array(
			'receiverClient' => $client,
			'receiverAgent'  => $person,
		);
		if ( 'address' === $this->chosen( 'type' ) ) {
			$receiver['receiverAddress'] = $this->receiver_address();
		} elseif ( in_array( $this->chosen( 'type' ), array( 'office', 'automat' ), true ) ) {
			$office                         = $this->chosen( 'selectedOffice' );
			$receiver['receiverOfficeCode'] = $office ? $office : '';
		}

		return $receiver;
	}

	/**
	 * The address for Econt: its own town record, the street or quarter and the rest as one text.
	 * The number and that text are written back to the choice, where the order and the label box read them.
	 *
	 * @return array Empty when Econt has no such town.
	 */
	private function receiver_address() {
		$state = $this->chosen( 'state' );
		if ( ! is_string( $state ) || '' === $state ) {
			return array();
		}
		$towns   = Places::of( 'towns', $this->services );
		$country = $this->label_country();
		$match   = $towns->towns_filtered( $this->chosen( 'city' ), $towns->regions( $country )[ $state ] ?? '', $country, sanitize_text_field( $this->chosen( 'postcode' ) ) );
		$at      = $match['city_key'] ?? false;
		// A town Econt does not list is no town: never the first one of the region.
		$town = false === $at ? null : ( $match['cities'][ $at ] ?? null );
		if ( ! $town ) {
			return array();
		}
		unset( $town['servingOffices'] );

		$address = array( 'city' => $town );
		$place   = (array) $this->chosen( 'selectedAddress' );
		$kind    = $place['type'] ?? '';
		$extra   = array( $this->chosen( 'otherField' ) );

		if ( 'streets' === $kind ) {
			$words             = preg_split( '/\s+/', trim( (string) $this->chosen( 'streetNumber' ) ), 2 );
			$address['street'] = $place['label'] ?? '';
			if ( '' !== $words[0] ) {
				$address['num'] = $words[0];
			}
			// The new free text goes along unless an old cookie still has its one combined text.
			$extra = Checkout::has_street_parts( $this->cookie_data ) || '' === (string) $this->chosen( 'other' ) ? $extra : array();
			array_unshift( $extra, $words[1] ?? '' );
			$this->cookie_data['streetNumber'] = $words[0];
		} elseif ( 'quarters' === $kind ) {
			$address['quarter'] = $place['label'] ?? '';
		}

		if ( in_array( $kind, array( 'streets', 'quarters' ), true ) ) {
			$this->cookie_data['other'] = Checkout::compose_other( $this->cookie_data, $extra );
			$address                   += array_filter( array( 'other' => $this->cookie_data['other'] ), 'strlen' );
		}

		return $address;
	}

	/**
	 * The parcel: weight, what is in it, its size, and the services that follow the payment.
	 *
	 * @return array
	 * @throws Limit_Exceeded When the cart is too much to pack or its weight is no number.
	 */
	private function basket_part() {
		$budget = $this->packing_budget();
		$sized  = 'automat' !== $this->delivery_type && wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_econt', 'locker_size' ) );
		$weight = 0;
		$goods  = '';
		$units  = array();

		foreach ( (array) ( $this->package['contents'] ?? array() ) as $line ) {
			$product = $line['data'];
			if ( $product->get_weight() ) {
				$weight += wc_get_weight( $product->get_weight(), 'kg' ) * $line['quantity'];
			}
			if ( $weight > 0 && $weight < self::MIN_WEIGHT ) {
				$weight = self::MIN_WEIGHT;
			}

			$name = $product->get_name();
			if ( $product instanceof \WC_Product_Variation && 'yes' === \Nashenski\Core\Settings::get( 'courier_econt', 'variations_in_contents' ) ) {
				$summary = $product->get_attribute_summary();
				$name   .= ' - ' . ( $summary ? $summary : implode( ', ', $product->get_attributes() ) );
			}
			$name   = \Nashenski\Core\Text::for_label( $name );
			$goods .= ( '' === $goods ? '' : ', ' ) . $name;

			$sides = $sized ? Box_Size::sides_mm( $product ) : null;
			if ( $sides ) {
				$count = $line['quantity'] ?? 1;
				$budget->check_units( '' === $count ? 1 : $count );
				$count = max( 1, (int) $count );
				$budget->check_units( count( $units ) + $count );
				$budget->spend( $count );
				array_push( $units, ...array_fill( 0, $count, new Item( $name, new Box_Size( ...$sides ) ) ) );
			}
		}

		if ( ! $weight ) {
			$weight = apply_filters( 'nashenski_rate_default_weight', 1, $this->package, $this, 'econt' );
		}
		if ( ! is_numeric( $weight ) || ! is_finite( (float) $weight ) ) {
			throw new Limit_Exceeded( 'The weight of the cart is not a finite number.' );
		}

		$pack = array_fill_keys( array( 'width', 'height', 'length' ), self::SIDE ) + array( 'weight' => $weight );
		if ( $units ) {
			$carton = ( new Box_Packer( $budget ) )->pick_box( $units );
			foreach ( array( 'width', 'height', 'length' ) as $side ) {
				$pack[ $side ] = wc_get_dimension( $carton->$side, 'cm', 'mm' );
			}
		}

		$parcel   = array(
			'packCount'           => 1,
			'shipmentType'        => 'PACK',
			'weight'              => $weight,
			'shipmentDescription' => \Nashenski\Core\Text::for_label( $goods, 500 ),
			'packs'               => array( $pack ),
		);
		$services = $this->services();

		return $services ? $parcel + array( 'services' => $services ) : $parcel;
	}

	/**
	 * Cash on delivery, declared value and the text message, as the payment and the settings ask.
	 *
	 * @return array
	 */
	private function services() {
		$services = array();

		if ( 'cod' === $this->chosen( 'payment' ) ) {
			$total    = \Nashenski\Core\Cart::package_total();
			$services = array(
				'cdType'     => 'get',
				'cdAmount'   => $total,
				'cdCurrency' => get_woocommerce_currency(),
			);
			$terms    = \Nashenski\Core\Settings::get( 'courier_econt', 'cod_agreement' );
			if ( $terms && 'no' !== $terms ) {
				$services['cdPayOptionsTemplate'] = $terms;
			}
			// A locker takes no declared value.
			if ( wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_econt', 'insure' ) ) && ! $this->recipient_is_aps() ) {
				$services['declaredValueAmount']   = $total;
				$services['declaredValueCurrency'] = $services['cdCurrency'];
			}
		}

		// Nor does a parcel that leaves from a locker.
		if ( 'office' === \Nashenski\Core\Settings::get( 'courier_econt', 'sender_kind' ) && Places::of( 'offices', $this->services ) ) {
			$lockers = Places::of( 'offices', $this->services )->office_choices( \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office_town' ) )['aps'] ?? array();
			if ( isset( $lockers[ \Nashenski\Core\Settings::get( 'courier_econt', 'sender_office' ) ] ) ) {
				unset( $services['declaredValueAmount'], $services['declaredValueCurrency'] );
			}
		}

		if ( 'yes' === $this->sms ) {
			$services['smsNotification'] = true;
		}

		return $services;
	}

	/**
	 * Review, or review and test, before the customer pays. A locker offers neither.
	 *
	 * @return array
	 */
	private function extras_part() {
		if ( ! in_array( $this->test, array( 'review', 'test' ), true ) || $this->recipient_is_aps() ) {
			return array();
		}

		return array( 'payAfterAccept' => true ) + ( 'test' === $this->test ? array( 'payAfterTest' => true ) : array() );
	}

	/**
	 * Whether the chosen office is a locker in Econt's own list. The shopper's cookie cannot say so.
	 *
	 * @return bool
	 */
	private function recipient_is_aps() {
		return 'address' !== $this->delivery_type && 'address' !== $this->chosen( 'type' ) && Service_Policy::recipient_is_aps( $this->services, $this->chosen( 'selectedOffice' ), (array) $this->cookie_data );
	}

	/**
	 * Who pays Econt: the receiver in cash, up to the fixed price when one is set; the shop when
	 * the delivery is free for this cart.
	 *
	 * @return array
	 */
	private function payer_part() {
		$free_from = Price_Lists::free_over( $this->label_country(), $this->free_shipping_over, $this->free_shipping_by_country );

		if ( \Nashenski\Core\Cart::free_shipping_coupon() || Delivery_Price::reached( $free_from, array( \Nashenski\Core\Cart::class, 'package_total' ) ) ) {
			$this->free_shipping = true;

			return array( 'paymentSenderMethod' => $this->sender_pays_by() );
		}

		$payment = array( 'paymentReceiverMethod' => 'cash' );
		if ( $this->fixed_price && 'BG' === $this->chosen( 'country' ) ) {
			$payment['paymentReceiverAmount'] = $this->fixed_price;
			$payment['paymentSenderMethod']   = $this->sender_pays_by();
		}

		return $payment;
	}

	/**
	 * The checkout label of an order the shop collects the delivery for: the shop pays Econt, and
	 * the cash on delivery is the whole order.
	 *
	 * @param array                   $label    The label part of the checkout body.
	 * @param \WC_Order_Item_Shipping $shipping The order's Econt line.
	 * @param \WC_Order               $order    Order.
	 * @return array
	 */
	public static function label_payer( $label, $shipping, $order ) {
		if ( 'customer' === $shipping->get_meta( Fee::PAYER_META ) ) {
			return $label;
		}

		unset( $label['paymentReceiverMethod'], $label['paymentReceiverAmount'] );
		$label['paymentSenderMethod'] = Places::of( 'account' )->sender_pay_method();
		if ( isset( $label['services']['cdAmount'] ) ) {
			$label['services']['cdAmount'] = wc_format_decimal( $order->get_total(), wc_get_price_decimals() );
		}

		return $label;
	}

	/**
	 * Checkout: stops the order while the Econt choice is not complete or not priced.
	 *
	 * @param array     $fields Posted checkout fields.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function check_delivery_choice( $fields, $errors ) {
		if ( ! WC()->cart->needs_shipping() ) {
			return;
		}
		$cookie = self::read_pickup();
		$type   = $cookie['type'] ?? '';
		$place  = $cookie['selectedAddress'] ?? '';
		$office = $cookie['selectedOffice'] ?? '';

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $package => $rate_id ) {
			$rate = false === strpos( (string) $rate_id, self::ID ) ? null : \Nashenski\Core\Cart::chosen_rate( $package, $rate_id );
			if ( ! $rate ) {
				continue;
			}
			$meta = $rate->get_meta_data();
			$told = array( empty( $meta['validated'] ) ? self::why_no_price( $meta, $cookie ) : '' );

			// The place itself, said plainly, also when another message came first.
			if ( 'office' === $type && ! $office ) {
				$told[] = __( 'Choose the Econt office for your parcel.', 'nashenski-commerce' );
			} elseif ( 'automat' === $type && ! $office ) {
				$told[] = __( 'Choose the Econt locker for your parcel.', 'nashenski-commerce' );
			} elseif ( 'address' === $type && ! $place ) {
				$told[] = __( 'Choose your street or quarter from the list.', 'nashenski-commerce' );
			}

			foreach ( array_filter( $told ) as $text ) {
				$errors->add( 'validation', $text );
			}
		}
	}

	/**
	 * What to tell the shopper about a rate with no price: Econt's own words first, then what the
	 * picker still lacks.
	 *
	 * @param array $meta   Rate meta.
	 * @param mixed $cookie The shopper's choice.
	 * @return string '' when there is nothing to say.
	 */
	private static function why_no_price( $meta, $cookie ) {
		$place = $cookie['selectedAddress'] ?? '';

		if ( ! empty( $meta['errors'] ) ) {
			return implode( ' ', array_merge( array( __( 'Econt', 'nashenski-commerce' ) . ' -' ), Econt_Client::record_error( $meta['errors'] ) ) );
		}
		if ( ! empty( $meta['address_missing'] ) ) {
			return __( 'Please fill in your delivery address.', 'nashenski-commerce' );
		}
		if ( 'address' !== ( $cookie['type'] ?? '' ) || ! $place || self::has_details( $cookie ) ) {
			return __( 'Choose where to deliver your order.', 'nashenski-commerce' );
		}

		if ( 'streets' === ( $place['type'] ?? '' ) ) {
			return __( 'Enter the street number.', 'nashenski-commerce' );
		}

		return 'quarters' === ( $place['type'] ?? '' ) ? __( 'Enter a block, an entrance, a floor or an apartment.', 'nashenski-commerce' ) : '';
	}

	/**
	 * After checkout: the shopper's choice and the body Econt priced move from the cookie and the
	 * session to the order, where the label box starts from them.
	 *
	 * @param int $order_id Order.
	 */
	public static function store_waybill_draft( $order_id ) {
		$order = wc_get_order( $order_id );

		foreach ( $order ? $order->get_items( 'shipping' ) : array() as $shipping ) {
			if ( self::ID !== $shipping->get_method_id() ) {
				continue;
			}

			$choice = null;
			foreach ( $shipping->get_meta_data() as $meta ) {
				$entry = $meta->get_data();
				if ( '_nashenski_pickup' === $entry['key'] ) {
					$choice = $entry['value'];
				}
			}
			if ( $choice ) {
				$order->update_meta_data( '_nashenski_pickup_econt', $choice );
			}

			$draft = WC()->session->get( self::DRAFT );
			if ( $draft ) {
				$kept  = $draft[ Service_Policy::OVERRIDES ] ?? array();
				$label = $draft['label'] ?? array();
				if ( isset( $choice['payment'] ) ) {
					$label = self::label_payer( $label, $shipping, $order );
				}
				$label          = Service_Policy::for_order( $label, $order, nashenski()->services(), $shipping, $kept );
				$draft['label'] = $label;
				$draft          = apply_filters( 'nashenski_waybill_draft', $draft, $order, 'econt' );
				// Only what the filter changed in the services counts as the shop's own change.
				$draft[ Service_Policy::OVERRIDES ] = Service_Policy::capture_overrides( $label, $draft['label'] ?? array(), $kept );

				$order->update_meta_data( '_nashenski_waybill_econt', $draft );
				WC()->session->__unset( self::DRAFT );
			}

			$order->save();
			break;
		}
	}

	/**
	 * Order emails: the parcel number with a link to Econt's tracking page.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the shop.
	 * @param bool      $plain_text    Whether the email is plain text.
	 * @param \WC_Email $email         Email.
	 */
	public static function print_tracking_in_email( $order, $sent_to_admin, $plain_text, $email ) {
		$emails = array( 'customer_completed_order' );
		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_econt', 'auto_waybill' ) ) {
			// The label is made at checkout, so the first emails can carry it too.
			array_push( $emails, 'customer_processing_order', 'customer_on_hold_order' );
		}
		$emails = apply_filters( 'nashenski_tracking_email_ids', $emails, 'econt' );
		// The status, not the label: a deleted label loses its status and keeps its saved body.
		$status = $order->get_meta( '_nashenski_tracking_econt' );
		$number = is_array( $status ) ? ( $status['label']['shipmentNumber'] ?? '' ) : '';

		if ( ! $number || ! in_array( $email->id ?? '', (array) $emails, true ) ) {
			return;
		}

		$url  = Automation::tracking_url( 'econt', $number );
		$text = sprintf(
			/* translators: 1: parcel number, 2: link to the courier's tracking page. */
			esc_html__( 'Your parcel number is %1$s. %2$s', 'nashenski-commerce' ),
			esc_html( $number ),
			'<a href="' . esc_url( $url ) . '" target="_blank">' . esc_html__( 'See where your parcel is.', 'nashenski-commerce' ) . '</a>'
		);
		$text = apply_filters( 'nashenski_tracking_email_text', $text, $order, $url, 'econt' );

		echo $plain_text ? esc_html( \Nashenski\Core\Text::plain( $text ) ) . "\n\n" : wp_kses_post( wpautop( $text ) );
	}
}
