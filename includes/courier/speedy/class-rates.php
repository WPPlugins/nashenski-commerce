<?php
/**
 * Speedy as a WooCommerce zone shipping method: the rate at checkout, the calculation Speedy gets
 * and the label kept for the order.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Speedy;

use Nashenski\Checkout\Pickers;
use Nashenski\Pricing\On_Request;
use Nashenski\Pricing\Price_Lists;
use Nashenski\Pricing\Public_Price;
use Nashenski\Courier\Automation;
use Nashenski\Courier\Fee;
use Nashenski\Packing\Locker_Parcel;
use Nashenski\Packing\Box_Packer;
use Nashenski\Packing\Budget;
use Nashenski\Packing\Limit_Exceeded;
use Nashenski\Packing\Item;
use Nashenski\Packing\Box_Size;

defined( 'ABSPATH' ) || exit;

/**
 * Delivery to a Speedy office, parcel locker or address.
 */
class Rates extends \WC_Shipping_Method {

	const ID = 'nashenski_speedy';

	const VOLUMETRIC_DIVISOR = 5000;

	/**
	 * Most parcels one shipment may have, unless the filter says otherwise.
	 */
	const PARCEL_LIMIT = 10;

	/**
	 * Session key of the calculation body, which becomes the order's label.
	 */
	private const LABEL_KEY = 'nashenski_waybill_draft_speedy';

	/**
	 * The countries of Speedy's published price list.
	 */
	private const ABROAD = array( 'BG', 'RO', 'GR', 'CY', 'HU', 'CZ', 'HR', 'PL', 'SK', 'SI' );

	/**
	 * The parcel locker compartment: length, width and height in cm.
	 */
	private const LOCKER_CM = array( 62, 36, 38 );

	/**
	 * The most a locker compartment takes, in kg.
	 */
	private const LOCKER_KG = 20;

	/**
	 * Door details. The picker names each "<part>Number", Speedy "<part>No".
	 */
	private const DOOR = array( 'street', 'block', 'entrance', 'floor', 'apartment' );

	/**
	 * The plugin's courier clients.
	 *
	 * @var mixed
	 */
	public $services;

	/**
	 * What the shopper picked at checkout: an array, or '' when nothing is picked yet.
	 *
	 * @var mixed
	 */
	public $cookie_data;

	/**
	 * The package being priced.
	 *
	 * @var mixed
	 */
	public $package;

	/**
	 * Where this method delivers: office, automat or address.
	 *
	 * @var mixed
	 */
	public $delivery_type;

	/**
	 * Cart total from which delivery in Bulgaria is free.
	 *
	 * @var mixed
	 */
	public $free_shipping_over;

	/**
	 * The same for other countries, as "RO=150, GR=200".
	 *
	 * @var mixed
	 */
	public $free_shipping_by_country;

	/**
	 * Price the shop charges for the delivery in place of Speedy's price.
	 *
	 * @var mixed
	 */
	public $fixed_price;

	/**
	 * Payment methods whose customers pay Speedy on delivery.
	 *
	 * @var array
	 */
	public $customer_pays = array();

	/**
	 * Review or test before payment: no, review or test.
	 *
	 * @var mixed
	 */
	public $test;

	/**
	 * Whether the cart being priced ships free.
	 *
	 * @var bool
	 */
	public $free_shipping = false;

	/**
	 * Parcels and names of the cart, prepared once per calculation.
	 *
	 * @var array|null
	 */
	private $prepared = null;

	/**
	 * The packing work one calculation may spend.
	 *
	 * @var Budget|null
	 */
	private $budget = null;

	/**
	 * Set when the calculation ran over its limits.
	 *
	 * @var bool
	 */
	private $over_limit = false;

	/**
	 * Sets the method up for a zone.
	 *
	 * @param int $instance_id Zone method ID.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Nashenski Commerce - Speedy', 'nashenski-commerce' );
		$this->method_description = __( 'Delivery to Speedy offices, lockers and addresses', 'nashenski-commerce' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->enabled            = 'yes';
		$this->services           = nashenski()->services();

		add_filter( 'woocommerce_shipping_' . $this->id . '_instance_settings_values', array( Price_Lists::class, 'clean_amounts' ), 10, 2 );

		$this->set_up();
	}

	/**
	 * Reads the zone settings into the object.
	 */
	public function set_up() {
		$this->init_form_fields();
		$this->init_settings();

		// Property => setting.
		foreach ( array(
			'title'                    => 'title',
			'delivery_type'            => 'delivery',
			'free_shipping_by_country' => 'free_shipping_by_country',
			'test'                     => 'parcel_check',
		) as $property => $key ) {
			$this->$property = $this->get_option( $key );
		}

		$this->free_shipping_over = Price_Lists::non_negative( $this->get_option( 'free_over' ) );
		$this->fixed_price        = Price_Lists::positive( $this->get_option( 'flat_price' ) );
		$this->customer_pays      = (array) $this->get_option( Fee::FIELD );
		$this->tax_status         = wc_tax_enabled() ? 'taxable' : 'none';

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * The settings of one zone method.
	 */
	public function init_form_fields() {
		$places = array(
			'office'  => __( 'Office', 'nashenski-commerce' ),
			'automat' => __( 'Automat', 'nashenski-commerce' ),
			'address' => __( 'Address', 'nashenski-commerce' ),
		);
		$abroad = array(
			'no'  => __( 'No', 'nashenski-commerce' ),
			'yes' => __( 'Yes, to the Speedy price list countries', 'nashenski-commerce' ),
		);

		$this->instance_form_fields = array(
			'title'                    => self::field( 'text', __( 'Name at checkout', 'nashenski-commerce' ), __( 'Speedy', 'nashenski-commerce' ), __( 'Shown to customers in the list of delivery options.', 'nashenski-commerce' ) ),
			'delivery'                 => self::field( $places, __( 'Deliver to', 'nashenski-commerce' ), '' ),
			'international'            => self::field( $abroad, __( 'Ship abroad', 'nashenski-commerce' ), 'no', __( 'Prices for these countries come only from Speedy, not from the public price list.', 'nashenski-commerce' ) ),
			'parcel_check'             => self::field( \Nashenski\Core\Lists::parcel_checks(), __( 'Review or test before payment', 'nashenski-commerce' ), 'no' ),
			'free_over'                => self::field( 'number', __( 'Free delivery for orders over', 'nashenski-commerce' ), '', __( 'Free shipping at or above total cart price.', 'nashenski-commerce' ), '0' ),
			'free_shipping_by_country' => self::field( 'text', __( 'Free shipping over, abroad', 'nashenski-commerce' ), '', __( 'Country code and order total, for example RO=150, GR=200. Countries not listed get no free shipping.', 'nashenski-commerce' ), 'RO=150, GR=200' ),
			'flat_price'               => self::field( 'number', __( 'Flat delivery price', 'nashenski-commerce' ), '', __( 'The customer pays this price for delivery. With cash on delivery it is added to the amount collected.', 'nashenski-commerce' ), '0' ),
			Fee::FIELD                 => Fee::field(),
		);
	}

	/**
	 * One settings field.
	 *
	 * @param string|array $kind        Field type, or the choices of a select.
	 * @param string       $title       Title.
	 * @param string       $preset      Value until the owner saves one.
	 * @param string       $tip         Help text shown as a tooltip.
	 * @param string|null  $placeholder Placeholder.
	 * @return array
	 */
	private static function field( $kind, $title, $preset, $tip = '', $placeholder = null ) {
		$field = array( 'title' => $title );

		if ( is_array( $kind ) ) {
			$field['type']    = 'select';
			$field['options'] = $kind;
		} else {
			$field['type'] = $kind;
		}
		if ( '' !== $tip ) {
			$field['description'] = $tip;
			$field['desc_tip']    = true;
		}
		if ( null !== $placeholder ) {
			$field['placeholder'] = $placeholder;
		}

		return $field + array( 'default' => $preset );
	}

	/**
	 * A posted amount: kept when it is a number that is not negative.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return mixed
	 */
	public function validate_number_field( $key, $value ) {
		return Price_Lists::non_negative( $this->validate_text_field( $key, $value ) );
	}

	/**
	 * Whether Speedy delivers to the package's country.
	 *
	 * @param array $package Package.
	 * @return bool
	 */
	public function is_available( $package ) {
		$served = 'yes' === $this->get_option( 'international', 'no' ) ? self::ABROAD : array( 'BG' );

		return in_array(
			$package['destination']['country'] ?? '',
			apply_filters( 'nashenski_rate_countries', $served, 'speedy' ),
			true
		);
	}

	/**
	 * The shopper's choice from the picker cookie.
	 *
	 * @return array|string
	 */
	public static function read_pickup() {
		return \Nashenski\Core\Cart::picker_cookie( 'nashenski_pickup_speedy' );
	}

	/**
	 * The work budget of the running calculation.
	 *
	 * @return Budget
	 */
	public function packing_budget() {
		if ( null === $this->budget ) {
			$this->budget = new Budget();
		}

		return $this->budget;
	}

	/**
	 * The country Speedy prices for. A Bulgarian choice counts as Bulgaria only when the package
	 * agrees, so a public price is never used for a parcel that leaves the country.
	 *
	 * @return string
	 */
	public function courier_country() {
		$picked  = $this->picked( 'country' );
		$package = $this->package['destination']['country'] ?? '';

		if ( '' === $picked || ( 'BG' === $picked && ! in_array( $package, array( '', 'BG' ), true ) ) ) {
			return $package;
		}

		return $picked;
	}

	/**
	 * The country of the label: the one picked at checkout, else the priced one.
	 *
	 * @return string
	 */
	public function label_country() {
		$picked = $this->picked( 'country' );

		return '' === $picked ? $this->courier_country() : $picked;
	}

	/**
	 * The shop's own delivery price, which holds for Bulgaria only.
	 *
	 * @return mixed
	 */
	public function applicable_fixed_price() {
		return 'BG' === $this->label_country() ? $this->fixed_price : '';
	}

	/**
	 * Parcel limit of one shipment; 0 or less leaves only the safety ceiling.
	 *
	 * @return int
	 */
	public function get_max_parcels(): int {
		return (int) apply_filters( 'nashenski_rate_max_parcels', self::PARCEL_LIMIT, $this->package, $this, 'speedy' );
	}

	/**
	 * Heaviest parcel in kg: 50 from an address to an address, 32 otherwise.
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
		return wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_speedy', 'insure' ) );
	}

	/**
	 * Volumetric weight of a parcel in kg, 0 when a side is missing.
	 *
	 * @param array $pack_sizes Width, depth and height in cm.
	 * @return float
	 */
	public static function volumetric_kg( array $pack_sizes ): float {
		$volume = 1.0;

		foreach ( array( 'width', 'depth', 'height' ) as $side ) {
			$volume *= empty( $pack_sizes[ $side ] ) ? 0 : (float) $pack_sizes[ $side ];
		}

		return $volume / self::VOLUMETRIC_DIVISOR;
	}

	/**
	 * Offers one rate for the package. A cart over the packing limits gets a rate with the price to
	 * be agreed (owner, 2026-11-18), except to a locker, which cannot take it.
	 *
	 * @param array $package Package.
	 */
	public function calculate_shipping( $package = array() ) {
		$this->cookie_data = self::read_pickup();
		$this->package     = $package;
		$this->prepared    = null;
		$this->budget      = new Budget();
		$this->over_limit  = false;

		try {
			$rate = $this->build_rate();

			if ( $rate ) {
				// A filter may have spent the budget and swallowed the refusal.
				$this->budget->spend( 0 );
				$this->add_rate( $rate );
			}
		} catch ( Limit_Exceeded $refusal ) {
			$this->over_limit = true;
			$this->prepared   = null;
			WC()->session->set( self::LABEL_KEY, null );

			if ( 'automat' !== $this->delivery_type ) {
				$this->add_rate( On_Request::too_big( $this, On_Request::SIZE, $this->is_chosen() && $this->has_delivery_point() ) );
			}
		}
	}

	/**
	 * The rate of the package: unpriced until a delivery point is chosen, then priced by Speedy,
	 * by the public price list, by the shop's own price, or free; with the price to be agreed when
	 * nothing could price it.
	 *
	 * @return array|null Null when Speedy is not offered.
	 * @throws Limit_Exceeded When the cart is over the packing or parcel limits.
	 */
	private function build_rate() {
		$this->budget->spend( count( $this->package['contents'] ?? array() ) );

		$too_big = 'automat' === $this->delivery_type && ! Locker_Parcel::fits_largest_box( $this->package, array( self::locker( false ) ), self::VOLUMETRIC_DIVISOR, $this->budget );
		if ( apply_filters( 'nashenski_rate_locker_unavailable', $too_big, $this, 'speedy' ) ) {
			return null;
		}

		// Packed every time, so a cart over the packing limits gets no rate even with no parcel limit.
		$parcels = count( $this->contents_part()['content']['parcels'] ?? array() );
		$limit   = $this->get_max_parcels();
		if ( $limit > 0 && $parcels > $limit ) {
			throw new Limit_Exceeded( 'More parcels than one Speedy shipment takes.' );
		}

		do_action( 'nashenski_rate_started', $this, 'speedy' );

		$own_price = $this->applicable_fixed_price();
		if ( is_array( $this->cookie_data ) ) {
			// The label box reads the shop's price from here; whatever the shopper sent is replaced.
			$this->cookie_data['fixed_price'] = $own_price;
		}

		$payer   = $this->payer_part()['payment']['courierServicePayer'];
		$asked   = '';
		$country = apply_filters( 'nashenski_checkout_destination_country', $this->package['destination']['country'], $this, 'speedy' );
		$meta    = array(
			'_nashenski_delivery' => $this->delivery_type,
			'validated'           => false,
		);
		$rate    = array( 'label' => $this->title );

		if ( $this->is_chosen() && $this->has_delivery_point() ) {
			$quote = Public_Price::ask( fn() => $this->fetch_rate(), 'speedy' );

			if ( 'BG' === $this->courier_country() ) {
				$quote = Public_Price::fallback( 'speedy', $quote, $this );
			}
			if ( ! empty( $quote['public_price'] ) ) {
				$meta['price_source'] = 'public';
			}

			$rate['request_data'] = $quote;
			$meta['validated']    = ! isset( $quote['errors'] );

			if ( isset( $quote['errors'] ) ) {
				$asked = On_Request::failed( 'speedy', $this->courier_country(), $quote['errors'] );
			} elseif ( isset( $quote['price'] ) ) {
				$rate = $this->priced( $rate, $quote['price'], $country );
			}
		} elseif ( 'BG' !== $this->courier_country() ) {
			// Abroad nothing is promised, not even free delivery, before the address is known.
			$meta['address_missing'] = true;
			$this->free_shipping     = false;
		}

		if ( $this->free_shipping ) {
			$meta['free_shipping'] = true;
			$rate['cost']          = 0;
			unset( $rate['taxes'], $meta['price_source'] );
		} elseif ( ! empty( $own_price ) && isset( $rate['request_data'] ) ) {
			$vat  = apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::delivery_percent( $country ), $country, 'speedy' );
			$rate = $this->priced( $rate, \Nashenski\Core\Vat::net_price( $own_price, $vat ), $country, $own_price );
			unset( $meta['price_source'] );
		}

		$rate['meta_data'] = $meta;
		if ( 'RECIPIENT' === $payer && 'BG' === $this->label_country() ) {
			$rate = Fee::rate( $rate );
		}

		$free_from = Price_Lists::free_over( $this->label_country(), $this->free_shipping_over, $this->free_shipping_by_country );
		if ( (float) $free_from > 0 ) {
			$rate['meta_data']['nashenski_free_over'] = $free_from;
		}

		$rate['meta_data']['_nashenski_pickup'] = $this->cookie_data;

		// The courier gave no price: the order goes through with the price to be agreed (owner, 2026-11-18).
		if ( $asked ) {
			$rate = On_Request::rate( $rate, $asked, true );
		}

		return apply_filters( 'nashenski_rate_result', $rate, $this, 'speedy' );
	}

	/**
	 * A rate with a net cost and, when the shop charges tax, the tax on it.
	 *
	 * @param array  $rate    Rate.
	 * @param mixed  $cost    Net cost.
	 * @param string $country Country whose tax applies.
	 * @param mixed  $gross   The shop's typed price with VAT the cost was split from, if any.
	 * @return array
	 */
	private function priced( $rate, $cost, $country, $gross = null ) {
		$rate['cost'] = $cost;

		if ( wc_tax_enabled() ) {
			$rate['taxes'] = \Nashenski\Core\Vat::delivery_taxes( $cost, $country, null, $gross );
		}

		return $rate;
	}

	/**
	 * Whether this method is the one chosen for the first package.
	 *
	 * @return bool
	 */
	private function is_chosen() {
		$chosen = WC()->session->get( 'chosen_shipping_methods' );

		return is_array( $chosen ) && isset( $chosen[0] ) && $this->id . ':' . $this->instance_id === $chosen[0];
	}

	/**
	 * One value of the shopper's choice; '' when the shopper's cookie does not have it.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	private function picked( $key ) {
		return is_array( $this->cookie_data ) && isset( $this->cookie_data[ $key ] ) ? $this->cookie_data[ $key ] : '';
	}

	/**
	 * Whether the shopper finished a choice for this kind of delivery: an office or locker, a
	 * street or quarter with a door detail, or a quarter typed by hand.
	 *
	 * @return bool
	 */
	private function has_delivery_point() {
		if ( ! is_array( $this->cookie_data ) || ! isset( $this->cookie_data['type'] ) || $this->cookie_data['type'] !== $this->delivery_type ) {
			return false;
		}

		$place = $this->picked( 'selectedAddress' );
		$typed = $this->picked( 'mysticQuarter' );

		// A street or quarter from the list is sent by its key: without one the choice is not complete.
		// A typed street has the key '' (the picker's free text, the only way without a Speedy login).
		if ( is_array( $place ) && ! array_key_exists( 'orig_key', $place ) && in_array( $place['type'] ?? '', '' === $typed ? array( 'streets', 'quarters' ) : array( 'streets' ), true ) ) {
			return false;
		}

		return ( ! empty( $place ) && $this->has_street_detail() )
			|| $this->picked( 'selectedOffice' )
			|| ( empty( $place ) && ! empty( $typed ) );
	}

	/**
	 * Whether the shopper gave a number, block, entrance, floor, apartment or the old free text.
	 *
	 * @return bool
	 */
	private function has_street_detail() {
		$given = array( $this->picked( 'other' ) );

		foreach ( self::DOOR as $part ) {
			$given[] = $this->picked( $part . 'Number' );
		}

		return (bool) array_filter( $given );
	}

	/**
	 * Asks Speedy for the price of the chosen delivery and keeps the request as the session label.
	 *
	 * @return array price, price_with_vat, price_without_vat and vat as texts, or errors.
	 */
	public function fetch_rate() {
		if ( ! Pickers::connected( 'speedy' ) ) {
			return array( 'errors' => __( 'This delivery cannot be priced right now. Choose another delivery or contact the shop.', 'nashenski-commerce' ) );
		}

		$body = apply_filters( 'nashenski_rate_request', $this->create_waybill(), $this, 'speedy' );

		$this->packing_budget()->spend( 0 );
		Budget::check_parcels( count( $body['content']['parcels'] ?? array() ), $this->get_max_parcels() );

		WC()->session->set( self::LABEL_KEY, $body );

		return $this->read_quote( Places::of( 'api', $this->services )->send_waybill( 'calculate', $body ) );
	}

	/**
	 * Turns Speedy's answer into prices with two decimals and no thousands separator.
	 *
	 * @param mixed $reply Decoded answer, or null when there was none.
	 * @return array
	 */
	private function read_quote( $reply ) {
		$quote  = array( 'price' => '0' );
		$failed = __( 'The delivery price could not be calculated. Try again in a minute.', 'nashenski-commerce' );

		if ( ! is_array( $reply ) ) {
			return array( 'errors' => $failed ) + $quote;
		}

		$first = $reply['calculations'][0] ?? array();
		// The reason of the service comes before the general one; either is a text or has a message.
		$error = $first['error'] ?? $reply['error'] ?? null;

		if ( null !== $error ) {
			$quote['errors'] = is_array( $error ) ? ( $error['message'] ?? $failed ) : $error;
		} elseif ( isset( $first['price']['total'], $first['price']['amount'] ) ) {
			$money = function ( $amount ) {
				return number_format( (float) $amount, 2, '.', '' );
			};

			$quote['price_with_vat']    = $money( $first['price']['total'] );
			$quote['price_without_vat'] = $money( $first['price']['amount'] );
			$quote['vat']               = $money( $first['price']['vat'] ?? 0 );
			$quote['price']             = $quote[ wc_tax_enabled() ? 'price_without_vat' : 'price_with_vat' ];
		} elseif ( ! $this->free_shipping ) {
			$quote['errors'] = $failed;
		}

		return $quote;
	}

	/**
	 * The calculation body: sender, receiver, parcels, services and who pays.
	 *
	 * @return array
	 */
	private function create_waybill() {
		$home    = 'BG' === $this->label_country();
		$service = $home ? '505' : '202';
		$label   = array( 'sender' => $this->sender() );

		if ( is_array( $this->cookie_data ) ) {
			$label['recipient'] = $this->recipient();
		}

		return $label + $this->contents_part() + array( 'service' => $this->services( $service ) ) + $this->payer_part( $home ? 'RECIPIENT' : 'SENDER' );
	}

	/**
	 * The shop as sender, with the office it hands parcels to when it does.
	 *
	 * @return array
	 */
	private function sender() {
		$from_office = 'office' === \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_kind' );

		return array(
			'clientId'    => Places::of( 'account', $this->services )->account_data()['clientId'] ?? '',
			'contactName' => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_name' ),
			'phone1'      => array( 'number' => \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_phone' ) ),
		) + ( $from_office ? array( 'dropoffOfficeId' => str_replace( 'officeID-', '', (string) \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_office' ) ) ) : array() );
	}

	/**
	 * The receiver: a person or a company, at an office, a locker or a door.
	 *
	 * @return array
	 */
	private function recipient() {
		$name     = $this->picked( 'receiver' );
		$receiver = array(
			'privatePerson' => true,
			'clientName'    => $name,
			'phone1'        => array( 'number' => \Nashenski\Core\Text::phone( $this->picked( 'phone' ), $this->picked( 'country' ) ) ),
		);
		$customer = WC()->session->get( 'customer' );

		if ( ! empty( $customer['email'] ) ) {
			$receiver['email'] = $customer['email'];
		}

		if ( $this->picked( 'billing_to_company' ) ) {
			$receiver['privatePerson'] = false;
			$receiver['contactName']   = $name;
			$receiver['clientName']    = $this->picked( 'billing_company' );
		}

		if ( 'address' === $this->delivery_type ) {
			$door = $this->door();

			return $receiver + array(
				'addressLocation' => $door,
				'address'         => $door,
			);
		}

		return $receiver + array(
			'pickupOfficeId' => $this->picked( 'selectedOffice' ),
			'country'        => $this->picked( 'country' ),
		);
	}

	/**
	 * The door address in Speedy's ids; empty when Speedy does not know the town.
	 *
	 * @return array
	 */
	private function door() {
		$country = Places::of( 'countries', $this->services )->country_id( sanitize_text_field( $this->picked( 'country' ) ) );
		$towns   = Places::of( 'towns', $this->services )->towns_filtered( sanitize_text_field( $this->picked( 'city' ) ), sanitize_text_field( $this->picked( 'state' ) ), $country, sanitize_text_field( $this->picked( 'postcode' ) ) );

		if ( ! in_array( $towns['city'], $towns['cities_only_names'], true ) || ! isset( $towns['cities'][ $towns['city_key'] ] ) ) {
			return array();
		}

		$door  = array(
			'countryId' => $country,
			'siteId'    => $towns['cities'][ $towns['city_key'] ]['id'],
		);
		$place = $this->picked( 'selectedAddress' );
		$kind  = is_array( $place ) ? ( $place['type'] ?? '' ) : '';
		$key   = is_array( $place ) ? (string) ( $place['orig_key'] ?? '' ) : '';
		$typed = $this->picked( 'mysticQuarter' );

		if ( 'streets' === $kind ) {
			return $door + array( 'streetId' => str_replace( 'street-', '', $key ) ) + $this->door_details();
		}
		if ( ! empty( $typed ) ) {
			return $door + array( 'addressNote' => $typed );
		}
		if ( 'quarters' === $kind ) {
			return $door + array( 'complexId' => str_replace( 'qtr-', '', $key ) ) + $this->door_details();
		}

		return $door;
	}

	/**
	 * Number, block, entrance, floor and apartment. Choices saved before the block had its own
	 * field keep them in one free text, in that order.
	 *
	 * @return array
	 */
	private function door_details() {
		$details = array();

		foreach ( self::DOOR as $part ) {
			$details[ $part . 'No' ] = sanitize_text_field( $this->picked( $part . 'Number' ) );
		}

		$old_text = $this->picked( 'other' );
		if ( empty( $details['blockNo'] ) && ! empty( $old_text ) ) {
			$words = preg_split( '/\s+/', trim( $old_text ) );

			// The street number never was in the old text: block, entrance, floor, apartment.
			foreach ( array_slice( self::DOOR, 1 ) as $position => $part ) {
				if ( ! empty( $words[ $position ] ) ) {
					$details[ $part . 'No' ] = sanitize_text_field( $words[ $position ] );
				}
			}
		}

		return array_filter( $details );
	}

	/**
	 * The service and its extras: declared value, cash on delivery with its fiscal receipt lines,
	 * review or test before payment.
	 *
	 * @param string $service Speedy service ID: 505 in Bulgaria, 202 abroad.
	 * @return array
	 */
	private function services( $service ) {
		$extras   = array();
		$declared = wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_speedy', 'insure' ) );
		$on_door  = 'cod' === $this->picked( 'payment' );
		$goods    = $declared || $on_door ? \Nashenski\Core\Cart::package_total() : 0;

		if ( $declared ) {
			$extras['declaredValue'] = array(
				'amount'                => $goods,
				'fragile'               => true,
				'ignoreIfNotApplicable' => true,
			);
		}

		if ( $on_door ) {
			$extras['cod'] = array( 'amount' => $goods );

			if ( '505' === $service ) {
				$extras['cod']['processingType'] = wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_speedy', 'cod_postal_transfer' ) ) ? 'POSTAL_MONEY_TRANSFER' : 'CASH';
			}
			if ( wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_speedy', 'cod_cash_receipt' ) ) && wc_tax_enabled() ) {
				$extras['cod']['fiscalReceiptItems'] = $this->receipt_lines();
			}

			$options = array(
				'review' => 'OPEN',
				'test'   => 'TEST',
			);
			if ( isset( $options[ $this->test ] ) && 'GR' !== $this->label_country() && 'APT' !== $this->picked( 'selectedOfficeType' ) ) {
				$extras['obpd'] = array(
					'option'                  => $options[ $this->test ],
					'returnShipmentServiceId' => $service,
					'returnShipmentPayer'     => 'SENDER',
				);
			}
		}

		return array(
			'autoAdjustPickupDate' => true,
			'serviceId'            => $service,
			'serviceIds'           => array( $service ),
		) + ( $extras ? array( 'additionalServices' => $extras ) : array() );
	}

	/**
	 * The cart as lines of the fiscal receipt Speedy issues for cash on delivery: every paid
	 * product line, and the cart fees as one line.
	 *
	 * @return array
	 */
	private function receipt_lines() {
		$line = function ( $name, $net, $tax ) {
			return array(
				'description'   => $name,
				'vatGroup'      => \Nashenski\Core\Vat::group_letter( round( $tax / $net * 100 ) ),
				'amount'        => number_format( $net, 2, '.', '' ),
				'amountWithVat' => number_format( $net + $tax, 2, '.', '' ),
			);
		};
		$cart = WC()->cart;
		$rows = array();

		foreach ( $cart->get_cart() as $item ) {
			if ( $item['line_total'] > 0 ) {
				$rows[] = $line( \Nashenski\Core\Text::for_label( $item['data']->get_name(), 49 ), (float) $item['line_total'], (float) $item['line_tax'] );
			}
		}

		if ( apply_filters( 'nashenski_rate_basket_with_fees', true ) && $cart->get_fee_total() > 0 ) {
			$rows[] = $line( __( 'Extra fees', 'nashenski-commerce' ), (float) $cart->get_fee_total(), (float) $cart->get_fee_tax() );
		}

		return $rows;
	}

	/**
	 * Who pays Speedy for the delivery, the declared value and the packaging. Also decides whether
	 * the cart ships free.
	 *
	 * @param string $payer Who pays unless a rule below says the shop does: RECIPIENT or SENDER.
	 * @return array
	 */
	private function payer_part( $payer = 'RECIPIENT' ) {
		$delivery = Fee::customer_pays_cart( $this->customer_pays, $this->picked( 'payment' ) ) ? $payer : 'SENDER';
		$rest     = $delivery;

		// The shop collects its own price from the customer and pays Speedy itself.
		if ( 'RECIPIENT' === $delivery && ! empty( $this->applicable_fixed_price() ) ) {
			$delivery = 'SENDER';
		}

		$free_from = Price_Lists::free_over( $this->label_country(), $this->free_shipping_over, $this->free_shipping_by_country );

		if ( \Nashenski\Core\Cart::free_shipping_coupon() || ( (float) $free_from > 0 && (float) \Nashenski\Core\Cart::package_total() >= (float) $free_from ) ) {
			$this->free_shipping = true;

			if ( is_array( $this->cookie_data ) ) {
				unset( $this->cookie_data['fixed_price'] );
			}
			if ( 'RECIPIENT' === $delivery ) {
				$delivery = 'SENDER';
				$rest     = 'SENDER';
			}
		}

		$payment = array(
			'courierServicePayer' => $delivery,
			'declaredValuePayer'  => $rest,
			'packagePayer'        => $rest,
		);

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_speedy', 'admin_fee' ) ) {
			$payment['administrativeFee'] = true;
		}

		return array( 'payment' => $payment );
	}

	/**
	 * The parcels and the names of the cart, prepared once per calculation.
	 *
	 * @return array
	 * @throws Limit_Exceeded When this calculation was already refused.
	 */
	private function contents_part() {
		if ( $this->over_limit ) {
			throw new Limit_Exceeded( 'Shipping calculation was already rejected.' );
		}

		if ( null === $this->prepared ) {
			$this->prepared = array( 'content' => $this->pack_cart() );
		}

		return $this->prepared;
	}

	/**
	 * Packs the cart: by weight alone, or with automatic sizes unit by unit into cartons.
	 *
	 * @return array package, contents and parcels.
	 */
	private function pack_cart() {
		$budget  = $this->packing_budget();
		$sized   = wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_speedy', 'locker_size' ) );
		$summary = 'yes' === \Nashenski\Core\Settings::get( 'courier_speedy', 'variations_in_contents' );
		$names   = array();
		$units   = array();
		$weights = array();
		$total   = 0.0;

		foreach ( $this->package['contents'] as $item ) {
			$product  = $item['data'];
			$quantity = $item['quantity'];
			$name     = $product->get_name();
			$weight   = $product->get_weight() ? (float) wc_get_weight( $product->get_weight(), 'kg' ) : 0.0;
			$total   += $weight * (float) $quantity;

			if ( $summary && $product->is_type( 'variation' ) ) {
				$name .= ' - ' . $product->get_attribute_summary();
			}
			$names[] = \Nashenski\Core\Text::for_label( $name );

			$sides = $sized ? Box_Size::sides_mm( $product ) : null;
			if ( null === $sides ) {
				continue;
			}

			$budget->check_units( empty( $quantity ) ? 1 : $quantity );
			$count = empty( $quantity ) ? 1 : max( 1, (int) $quantity );
			$budget->check_units( count( $units ) + $count );
			$budget->spend( $count );

			for ( $unit = 0; $unit < $count; $unit++ ) {
				$units[]   = new Item( $name, new Box_Size( ...$sides ) );
				$weights[] = $weight;
			}
		}

		if ( $total <= 0 ) {
			$total = apply_filters( 'nashenski_rate_default_weight', 1, $this->package, $this, 'speedy' );
		}

		// Without product sizes every parcel is taken as a 17 cm cube.
		$carton = $sized ? apply_filters( 'nashenski_rate_default_size', array_fill_keys( array( 'width', 'depth', 'height' ), 17 ), $this->package, $this, 'speedy' ) : array();
		$limit  = self::max_parcel_kg( $this->delivery_type, \Nashenski\Core\Settings::get( 'courier_speedy', 'sender_kind' ) );

		if ( $units ) {
			$parcels = self::parcels_from_items( $units, $weights, 'automat' === $this->delivery_type ? array( self::locker( true ) ) : array(), $limit, $this->get_max_parcels(), $budget );
		} else {
			$parcels = self::parcels_part( $total, $carton, $limit, $this->get_max_parcels() );
		}

		return array(
			'package'  => 'BOX',
			'contents' => \Nashenski\Core\Text::for_label( implode( ',', $names ), 99 ),
			'parcels'  => $parcels,
		);
	}

	/**
	 * The locker compartment: in cm with its weight limit for the fit check, or in mm as the one
	 * carton of the carton packer.
	 *
	 * @param bool $as_carton For the carton packer.
	 * @return array
	 */
	private static function locker( $as_carton ) {
		$box = array( 'name' => 'APS' ) + array_combine( array( 'length', 'width', 'height' ), self::LOCKER_CM );

		if ( ! $as_carton ) {
			return $box + array( 'max_weight' => self::LOCKER_KG );
		}

		foreach ( self::LOCKER_CM as $side => $cm ) {
			$box[ array( 'length', 'width', 'height' )[ $side ] ] = $cm * 10.0;
		}

		return $box;
	}

	/**
	 * Parcels of sized units. Units fill a parcel in cart order until the next one would make it
	 * too heavy; each parcel gets the smallest carton that holds its units.
	 *
	 * @param Item[]  $products     One entry per unit.
	 * @param float[] $weights      Weight of each unit in kg, same keys.
	 * @param array   $carton_sizes Cartons to choose from in mm; empty for any size.
	 * @param float   $max_weight   Heaviest parcel in kg; 0 or less for no limit.
	 * @param int     $max_parcels  Parcel limit.
	 * @param Budget  $budget       Work budget.
	 * @return array
	 * @throws Limit_Exceeded When a limit is passed or a parcel does not fit its carton.
	 */
	private static function parcels_from_items( $products, $weights, $carton_sizes, $max_weight, $max_parcels, $budget ) {
		$budget->check_units( count( $products ) );

		$packer = new Box_Packer( $budget );
		$groups = array();
		$open   = array();

		foreach ( array_keys( $products ) as $unit ) {
			$budget->spend( 1 );

			$wider = array_merge( $open, array( $unit ) );
			if ( $open && ! self::light_enough( $packer, array_intersect_key( $products, array_flip( $wider ) ), array_intersect_key( $weights, array_flip( $wider ) ), $carton_sizes, $max_weight ) ) {
				Budget::check_parcels( count( $groups ) + 1, (int) $max_parcels );
				$groups[] = $open;
				$wider    = array( $unit );
			}
			$open = $wider;
		}

		if ( $open ) {
			Budget::check_parcels( count( $groups ) + 1, (int) $max_parcels );
			$groups[] = $open;
		}

		$parcels = array();

		foreach ( $groups as $group ) {
			$keys = array_flip( $group );

			try {
				$carton = self::carton_cm( $packer->pick_box( array_values( array_intersect_key( $products, $keys ) ), $carton_sizes ) );
			} catch ( Limit_Exceeded $refusal ) {
				throw $refusal;
			} catch ( \Throwable $misfit ) {
				throw new Limit_Exceeded( 'Shipping parcel does not fit its box.' );
			}

			$made = self::parcels_part( array_sum( array_intersect_key( $weights, $keys ) ), $carton, $max_weight, $max_parcels );
			Budget::check_parcels( count( $parcels ) + count( $made ), (int) $max_parcels );
			$parcels = array_merge( $parcels, $made );
		}

		foreach ( $parcels as $index => $parcel ) {
			$parcels[ $index ]['seqNo'] = $index + 1;
		}

		return $parcels;
	}

	/**
	 * Whether a group of units may travel as one parcel: by its real weight, or by the volumetric
	 * weight of its carton when parcels are counted by volume.
	 *
	 * @param Box_Packer $packer       Packer.
	 * @param Item[]     $products     Units of the group.
	 * @param float[]    $weights      Their weights.
	 * @param array      $carton_sizes Cartons to choose from.
	 * @param float      $max_weight   Heaviest parcel in kg.
	 * @return bool
	 * @throws Limit_Exceeded When the work budget is spent.
	 */
	private static function light_enough( $packer, $products, $weights, $carton_sizes, $max_weight ) {
		if ( $max_weight <= 0 ) {
			return true;
		}

		$carton = array();

		if ( self::apply_volumetric_kg() ) {
			try {
				$carton = self::carton_cm( $packer->pick_box( array_values( $products ), $carton_sizes ) );
			} catch ( Limit_Exceeded $refusal ) {
				throw $refusal;
			} catch ( \Throwable $misfit ) {
				// No carton holds them together: the new unit starts the next parcel.
				return false;
			}
		}

		return self::counted_weight( array_sum( $weights ), $carton ) <= $max_weight;
	}

	/**
	 * A packed carton as parcel sizes in cm.
	 *
	 * @param \Nashenski\Packing\Outcome $carton Carton in mm.
	 * @return array
	 */
	private static function carton_cm( $carton ) {
		return array(
			'width'  => wc_get_dimension( $carton->width, 'cm', 'mm' ),
			'depth'  => wc_get_dimension( $carton->length, 'cm', 'mm' ),
			'height' => wc_get_dimension( $carton->height, 'cm', 'mm' ),
		);
	}

	/**
	 * The weight parcels are counted by: the volumetric one when that is on and known, else the real one.
	 *
	 * @param float $weight     Real weight in kg.
	 * @param array $pack_sizes Parcel sizes in cm.
	 * @return float
	 */
	private static function counted_weight( $weight, $pack_sizes ) {
		$by_volume = self::apply_volumetric_kg() ? self::volumetric_kg( (array) $pack_sizes ) : 0.0;

		return $by_volume > 0 ? $by_volume : $weight;
	}

	/**
	 * Splits a weight into parcels no heavier than the maximum.
	 *
	 * @param mixed $weight      Weight in kg.
	 * @param array $pack_sizes  Sizes every parcel gets, in cm; empty for none.
	 * @param float $max_weight  Heaviest parcel in kg; 0 or less for one parcel.
	 * @param int   $max_parcels Parcel limit.
	 * @return array
	 * @throws Limit_Exceeded When a weight is not a usable number or the parcels pass the limit.
	 */
	private static function parcels_part( $weight, $pack_sizes, $max_weight, $max_parcels = 0 ) {
		$lightest = (float) apply_filters( 'nashenski_waybill_min_weight', 0.100, 'speedy' );
		$weight   = is_numeric( $weight ) ? (float) $weight : $lightest;

		if ( ! is_finite( $lightest ) || $lightest <= 0 || ! is_finite( $weight ) || ! is_finite( (float) $max_weight ) ) {
			throw new Limit_Exceeded( 'Shipping parcel weights must be finite.' );
		}

		$weight  = max( $lightest, $weight );
		$counted = max( $lightest, self::counted_weight( $weight, $pack_sizes ) );

		if ( ! is_finite( $counted ) ) {
			throw new Limit_Exceeded( 'Shipping volumetric weight must be finite.' );
		}

		$shares = array( $weight );

		if ( $max_weight > 0 ) {
			$count = ceil( $counted / $max_weight );
			Budget::check_parcels( $count, (int) $max_parcels );

			if ( abs( $counted - $weight ) > 0.0001 ) {
				// Counted by volume: the real weight is shared evenly.
				$shares = array_fill( 0, max( 1, (int) $count ), max( $lightest, $weight / max( 1, (int) $count ) ) );
			} else {
				$shares = array();
				for ( ; $counted > $max_weight; $counted -= $max_weight ) {
					$shares[] = $max_weight;
					$weight  -= $max_weight;
				}
				$shares[] = max( $lightest, $weight );
			}
		}

		$parcels = array();

		foreach ( $shares as $index => $share ) {
			$parcels[] = array(
				'seqNo'  => $index + 1,
				'weight' => round( $share, 3 ),
			) + ( empty( $pack_sizes ) ? array() : array( 'size' => $pack_sizes ) );
		}

		return $parcels;
	}

	/**
	 * Checkout: stops the order while the Speedy delivery is not chosen or not priced.
	 *
	 * @param array     $fields Posted checkout fields.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function check_delivery_choice( $fields, $errors ) {
		if ( ! WC()->cart->needs_shipping() ) {
			return;
		}

		$cookie = self::read_pickup();
		$needs  = array(
			'office'  => __( 'Choose the Speedy office for your parcel.', 'nashenski-commerce' ),
			'automat' => __( 'Choose the Speedy locker for your parcel.', 'nashenski-commerce' ),
		);

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $package_key => $rate_id ) {
			$rate = false === strpos( (string) $rate_id, self::ID ) ? null : \Nashenski\Core\Cart::chosen_rate( $package_key, $rate_id );

			if ( ! $rate || self::ID !== $rate->get_method_id() ) {
				continue;
			}

			$meta = $rate->get_meta_data();
			$type = is_array( $cookie ) ? ( $cookie['type'] ?? '' ) : '';

			if ( empty( $meta['validated'] ) ) {
				if ( ! empty( $meta['errors'] ) ) {
					/* translators: %s: the reason Speedy gave. */
					$message = sprintf( __( 'Speedy - %s', 'nashenski-commerce' ), $meta['errors'] );
				} elseif ( ! empty( $meta['address_missing'] ) ) {
					$message = __( 'Please fill in your delivery address.', 'nashenski-commerce' );
				} else {
					$message = __( 'Choose where to deliver your order.', 'nashenski-commerce' );
				}
				$errors->add( 'validation', $message );
			} elseif ( isset( $needs[ $type ] ) && empty( $cookie['selectedOffice'] ) ) {
				$errors->add( 'validation', $needs[ $type ] );
			}
		}
	}

	/**
	 * Checkout: keeps the priced label and the shopper's choice on the new order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function store_waybill_draft( $order_id ) {
		\Nashenski\Core\Cart::keep_checkout_label( $order_id, 'speedy' );
	}

	/**
	 * Customer emails: the parcel number with a tracking link, once the order has a label.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the shop.
	 * @param bool      $plain_text    Whether the email is plain text.
	 * @param \WC_Email $email         Email.
	 */
	public static function print_tracking_in_email( $order, $sent_to_admin, $plain_text, $email ) {
		$emails = array( 'customer_completed_order' );
		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_speedy', 'auto_waybill' ) ) {
			array_push( $emails, 'customer_processing_order', 'customer_on_hold_order' );
		}

		// The status, not the label: a cancelled shipment loses its status and keeps its label.
		$status = $order->get_meta( '_nashenski_tracking_speedy' );

		if ( empty( $status['id'] ) || ! in_array( $email->id ?? '', apply_filters( 'nashenski_tracking_email_ids', $emails, 'speedy' ), true ) ) {
			return;
		}

		$url  = Automation::tracking_url( 'speedy', $status['id'] );
		$link = '<a href="' . esc_url( $url ) . '" target="_blank">' . esc_html__( 'See where your parcel is.', 'nashenski-commerce' ) . '</a>';
		/* translators: 1: parcel number, 2: link to the courier's tracking page. */
		$text = sprintf( __( 'Your parcel number is %1$s. %2$s', 'nashenski-commerce' ), $status['id'], $link );
		$text = apply_filters( 'nashenski_tracking_email_text', $text, $order, $url, 'speedy' );

		if ( $plain_text ) {
			echo esc_html( \Nashenski\Core\Text::plain( $text ) ) . "\n\n";
		} else {
			echo wp_kses_post( wpautop( $text ) );
		}
	}
}
