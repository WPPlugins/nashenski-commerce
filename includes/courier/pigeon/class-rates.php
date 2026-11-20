<?php
/**
 * Pigeon Express shipping method.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Pigeon;

use Nashenski\Core\Registry;
use Nashenski\Checkout\Pickers;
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
use Nashenski\Core\Transliterator;

defined( 'ABSPATH' ) || exit;

/**
 * Delivery with Pigeon Express to an office, a locker or an address.
 *
 * One zone instance serves one delivery type. Once the shopper has chosen where the parcel goes,
 * Pigeon Express prices it; the public price list, the instance's fixed price and free delivery
 * step in as the settings say. The request that was priced stays in the session and becomes the
 * order's label at checkout.
 */
class Rates extends \WC_Shipping_Method {
	const ID = 'nashenski_pigeon';

	/** The "test" setting => the Pigeon Express service it turns on. */
	const VIEW_CODES = array(
		'review' => 'shipment_review',
		'yes'    => 'shipment_test_before_payment',
	);

	/** Session key of the priced request. */
	private const LABEL_KEY = 'nashenski_waybill_draft_pigeon';

	/** Side in cm of the parcel when the products give no size. */
	private const PLAIN_SIDE = 17;

	/** Lightest cart line in kg. */
	private const MIN_KG = 0.100;

	/**
	 * Method id.
	 *
	 * @var string
	 */
	public $id = self::ID;

	/**
	 * Always on: the zone decides where it is offered.
	 *
	 * @var string
	 */
	public $enabled = 'yes';

	/**
	 * Zone method with its own settings, also in the zone screen's dialog.
	 *
	 * @var array
	 */
	public $supports = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );

	/**
	 * Plugin service container.
	 *
	 * @var mixed
	 */
	public $services;

	/**
	 * What the shopper chose in the picker.
	 *
	 * @var array
	 */
	public $cookie_data;

	/**
	 * The package being priced.
	 *
	 * @var array
	 */
	public $package;

	/**
	 * Delivery type of the instance: office, locker or address.
	 *
	 * @var string
	 */
	public $delivery_type;

	/**
	 * Cart total from which delivery is free, as typed.
	 *
	 * @var mixed
	 */
	public $free_shipping_over;

	/**
	 * Price the customer pays the shop for delivery, with VAT, or '' for the courier's price.
	 *
	 * @var mixed
	 */
	public $fixed_price;

	/**
	 * Payment methods for which the customer pays the courier.
	 *
	 * @var array
	 */
	public $customer_pays = array();

	/**
	 * Review or test before payment: no, review or yes.
	 *
	 * @var string
	 */
	public $test;

	/**
	 * Tax status of the rate.
	 *
	 * @var string
	 */
	public $tax_status;

	/**
	 * Whether delivery is free (cart total or coupon).
	 *
	 * @var bool
	 */
	public $free_shipping = false;

	/**
	 * Work allowance of the calculation in progress.
	 *
	 * @var Budget|null
	 */
	private $packing_budget = null;

	/**
	 * Whether the calculation was stopped because the cart is too large to pack.
	 *
	 * @var bool
	 */
	private $resource_rejected = false;

	/**
	 * Sets up the method for a zone instance.
	 *
	 * @param int $instance_id Zone instance.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->instance_id        = absint( $instance_id );
		$this->services           = nashenski()->services();
		$this->method_title       = __( 'Nashenski Commerce - Pigeon Express', 'nashenski-commerce' );
		$this->method_description = __( 'Delivery to Pigeon Express offices, lockers and addresses', 'nashenski-commerce' );

		// The form and the REST API both save through this filter.
		add_filter( 'woocommerce_shipping_' . $this->id . '_instance_settings_values', array( Price_Lists::class, 'clean_amounts' ), 10, 2 );

		$this->set_up();
	}

	/**
	 * Reads the instance settings and hooks the save. Safe to call again.
	 */
	public function set_up() {
		$this->init_form_fields();
		$this->init_settings();

		// Property => setting.
		foreach ( array(
			'title'         => 'title',
			'delivery_type' => 'delivery',
			'test'          => 'parcel_check',
		) as $property => $setting ) {
			$this->$property = $this->get_option( $setting );
		}

		$this->free_shipping_over = Price_Lists::non_negative( $this->get_option( 'free_over' ) );
		$this->fixed_price        = Price_Lists::positive( $this->get_option( 'flat_price' ) );
		$this->customer_pays      = (array) $this->get_option( Fee::FIELD, array() );
		$this->tax_status         = wc_tax_enabled() ? 'taxable' : 'none';

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * The fields of a zone instance.
	 */
	public function init_form_fields() {
		// The three kinds of field: a text with a tooltip, a choice, an amount.
		$tip    = array( 'desc_tip' => true );
		$choice = array(
			'type' => 'select',
		);
		$amount = $tip + array(
			'default'     => '',
			'placeholder' => '0',
			'type'        => 'number',
		);
		$places = array(
			'office'  => __( 'Office', 'nashenski-commerce' ),
			'locker'  => __( 'Locker (APS)', 'nashenski-commerce' ),
			'address' => __( 'Address', 'nashenski-commerce' ),
		);
		$checks = array(
			'no'     => __( 'No', 'nashenski-commerce' ),
			'review' => __( 'Review before payment', 'nashenski-commerce' ),
			'yes'    => __( 'Review and test before payment', 'nashenski-commerce' ),
		);

		$this->instance_form_fields = array(
			'title'        => $tip + array(
				'title'       => __( 'Name at checkout', 'nashenski-commerce' ),
				'description' => __( 'Shown to customers in the list of delivery options.', 'nashenski-commerce' ),
				'default'     => __( 'Pigeon Express', 'nashenski-commerce' ),
				'type'        => 'text',
			),
			'delivery'     => $choice + array(
				'title'   => __( 'Deliver to', 'nashenski-commerce' ),
				'options' => $places,
				'default' => '',
			),
			'parcel_check' => $choice + $tip + array(
				'title'       => __( 'Review or test before payment', 'nashenski-commerce' ),
				'description' => __( 'Added to every label of this method. Pigeon Express takes one of the two, and neither for a locker.', 'nashenski-commerce' ),
				'options'     => $checks,
				'default'     => 'no',
			),
			'free_over'    => $amount + array(
				'title'       => __( 'Free delivery for orders over', 'nashenski-commerce' ),
				'description' => __( 'Free shipping at or above total cart price.', 'nashenski-commerce' ),
			),
			'flat_price'   => $amount + array(
				'title'       => __( 'Flat delivery price', 'nashenski-commerce' ),
				'description' => __( 'The customer pays this price for delivery. With cash on delivery it is added to the amount collected.', 'nashenski-commerce' ),
			),
			Fee::FIELD     => Fee::field(),
		);
	}

	/**
	 * A posted amount: kept when it is a number that is not negative, else empty.
	 *
	 * @param string $key   Field.
	 * @param mixed  $value Posted value.
	 * @return mixed
	 */
	public function validate_number_field( $key, $value ) {
		return Price_Lists::non_negative( $this->validate_text_field( $key, $value ) );
	}

	/**
	 * Whether Pigeon Express delivers to the package's country.
	 *
	 * @param array $package Package.
	 * @return bool
	 */
	public function is_available( $package ) {
		$countries = apply_filters( 'nashenski_rate_countries', array( 'BG' ), 'pigeon' );

		return in_array( $package['destination']['country'] ?? '', (array) $countries, true );
	}

	/**
	 * The picker's cookie: only the keys the picker writes, never an amount.
	 *
	 * @return array
	 */
	public static function read_pickup() {
		return Payment::cookie( \Nashenski\Core\Cart::picker_cookie( 'nashenski_pickup_pigeon' ) );
	}

	/**
	 * A cookie or meta value as text: the shopper writes the cookie, so a value may be a list.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( $value ) {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The work allowance shared with the box classes. Unusable once the cart was rejected.
	 *
	 * @return Budget
	 * @throws Limit_Exceeded After a rejection.
	 */
	public function packing_budget() {
		if ( $this->resource_rejected ) {
			throw new Limit_Exceeded( 'Shipping calculation was already rejected.' );
		}

		$this->packing_budget ??= new Budget();

		return $this->packing_budget;
	}

	/**
	 * Adds the Pigeon Express rate. A cart too large or heavy gets no session label and a rate with
	 * the price to be agreed, or, to a locker, one that says it does not fit (owner, 2026-11-18).
	 *
	 * @param array $package Package.
	 */
	public function calculate_shipping( $package = array() ) {
		$this->cookie_data       = self::read_pickup();
		$this->package           = $package;
		$this->packing_budget    = new Budget();
		$this->resource_rejected = false;

		try {
			$carry = $this->can_carry();
			$rate  = true === $carry ? $this->rate() : null;

			if ( null !== $rate ) {
				// A listener may have used up the allowance and hidden it.
				$this->packing_budget()->spend( 0 );
				$this->add_rate( $rate );
			} elseif ( is_string( $carry ) ) {
				// A rate filter that hid a rate the cart fits keeps it hidden.
				$this->add_rate( On_Request::too_big( $this, $carry, $this->choice_is_complete() ) );
			}
		} catch ( Limit_Exceeded ) {
			$this->resource_rejected = true;
			WC()->session->set( self::LABEL_KEY, null );
			$this->add_rate( On_Request::too_big( $this, 'locker' === $this->delivery_type ? On_Request::LOCKER : On_Request::SIZE, $this->choice_is_complete() ) );
		}
	}

	/**
	 * Whether the cart may travel with this delivery type: unit count, locker size, weight.
	 *
	 * @return bool|string True, false for no rate, or On_Request::LOCKER or SIZE when it is too big or heavy.
	 */
	private function can_carry() {
		$budget = $this->packing_budget();
		$locker = 'locker' === $this->delivery_type;
		$parcel = in_array( $this->delivery_type, array( 'office', 'address' ), true );

		$budget->spend( count( $this->package['contents'] ?? array() ) );

		if ( $parcel ) {
			Checkout::validate_package( $this->package, $budget );
		}

		$no_locker = $locker && ! ( Checkout::fits_largest_locker( $this->package, $budget ) && Checkout::kg_fits_locker( $this->package ) );
		$no_parcel = $parcel && ! Checkout::kg_fits_parcel( $this->package, $this );

		// A filter that hides a method for its own reasons still hides it.
		if ( apply_filters( 'nashenski_rate_locker_unavailable', $no_locker, $this, 'pigeon' ) ) {
			return $no_locker ? On_Request::LOCKER : false;
		}

		if ( apply_filters( 'nashenski_rate_parcel_unavailable', $no_parcel, $this, 'pigeon' ) ) {
			return $no_parcel ? On_Request::SIZE : false;
		}

		return true;
	}

	/**
	 * The rate: priced when the shopper's choice is complete, then free, fixed or paid to the courier.
	 *
	 * @return array
	 */
	private function rate() {
		do_action( 'nashenski_rate_started', $this, 'pigeon' );

		$rate    = array(
			'label'     => $this->title,
			'cost'      => 0,
			'meta_data' => array(
				'_nashenski_delivery' => $this->delivery_type,
				'validated'           => false,
			),
		);
		$payer   = $this->payer();
		$asked   = '';
		$country = apply_filters( 'nashenski_checkout_destination_country', $this->package['destination']['country'] ?? '', $this, 'pigeon' );

		if ( $this->choice_is_complete() ) {
			$quote = Public_Price::fallback( 'pigeon', Public_Price::ask( fn() => $this->fetch_rate() ), $this );

			if ( ! empty( $quote['public_price'] ) ) {
				$rate['meta_data']['price_source'] = 'public';
			}

			$rate['request_data']                   = $quote;
			$rate['meta_data']['_nashenski_pickup'] = $this->cookie_data;
			$rate['meta_data']['validated']         = ! isset( $quote['errors'] );

			if ( isset( $quote['errors'] ) ) {
				// Pigeon Express delivers in Bulgaria and always falls back to its price list there.
				$asked = On_Request::failed( 'pigeon', 'BG', $quote['errors'] );
			} elseif ( ! empty( $quote['price'] ) ) {
				$rate = $this->with_cost( $rate, $quote['price'], $country );
			}
		}

		if ( $this->free_shipping ) {
			$rate['meta_data']['free_shipping'] = true;
			$rate['cost']                       = 0;
			unset( $rate['taxes'], $rate['meta_data']['price_source'] );
		} elseif ( $this->fixed_price ) {
			// The shop's own price, with VAT. It shows before a choice is made and when pricing failed.
			$vat  = apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::delivery_percent( $country ), $country, 'pigeon' );
			$rate = $this->with_cost( $rate, \Nashenski\Core\Vat::net_price( $this->fixed_price, $vat ), $country, $this->fixed_price );
			unset( $rate['meta_data']['price_source'] );
		}

		if ( 'receiver' === $payer['who_pays'] ) {
			$rate = Fee::rate( $rate );
		}

		if ( (float) $this->free_shipping_over > 0 ) {
			$rate['meta_data']['nashenski_free_over'] = $this->free_shipping_over;
		}

		// No price, not even from the price list (over 30 kg): the price is to be agreed (owner, 2026-11-18).
		if ( $asked ) {
			$rate = On_Request::rate( $rate, $asked, true );
		}

		return apply_filters( 'nashenski_rate_result', $rate, $this, 'pigeon' );
	}

	/**
	 * A rate with a net cost and, when the shop charges tax, the taxes on it.
	 *
	 * @param array  $rate    Rate.
	 * @param mixed  $cost    Net cost.
	 * @param string $country Country for the taxes.
	 * @param mixed  $gross   The shop's typed price with VAT the cost was split from, if any.
	 * @return array
	 */
	private function with_cost( array $rate, $cost, $country, $gross = null ) {
		$rate['cost'] = $cost;

		if ( wc_tax_enabled() ) {
			$rate['taxes'] = \Nashenski\Core\Vat::delivery_taxes( $cost, $country, null, $gross );
		}

		return $rate;
	}

	/**
	 * Whether the shopper chose this method and a place for this delivery type. Only then is it priced.
	 *
	 * @return bool
	 */
	private function choice_is_complete() {
		$choice = $this->cookie_data;
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods' );

		if ( ! isset( $choice['type'] ) || $choice['type'] !== $this->delivery_type || ( $chosen[0] ?? null ) !== $this->id . ':' . $this->instance_id ) {
			return false;
		}

		$street = ! empty( $choice['selectedAddress'] ) && ( ! empty( $choice['other'] ) || ! empty( $choice['streetNumber'] ) );

		return $street || ! empty( $choice['selectedOffice'] ) || ! empty( $choice['selectedLocker'] );
	}

	/**
	 * Who pays Pigeon Express, the cash on delivery amount, and whether delivery is free.
	 *
	 * The customer pays the courier only for a listed payment method, and never for a free or
	 * fixed-price delivery: the shop collects a fixed price inside the cash on delivery amount.
	 *
	 * @return array who_pays, and service_codes.cod_amount for cash on delivery.
	 */
	private function payer() {
		$payment  = $this->cookie_data['payment'] ?? '';
		$total    = \Nashenski\Core\Cart::package_total();
		$customer = Fee::customer_pays_cart( $this->customer_pays, $payment );
		$codes    = 'cod' === $payment ? array( 'cod_amount' => $total ) : array();

		if ( \Nashenski\Core\Cart::free_shipping_coupon() || ( (float) $this->free_shipping_over > 0 && (float) $total >= (float) $this->free_shipping_over ) ) {
			$this->free_shipping = true;
			unset( $this->cookie_data['fixed_price'] );
		}

		if ( $this->fixed_price && ! $this->free_shipping && $codes ) {
			$codes['cod_amount'] = number_format( (float) $total + (float) $this->fixed_price, 2, '.', '' );
		}

		return array( 'who_pays' => $customer && ! $this->free_shipping && ! $this->fixed_price ? 'receiver' : 'sender' ) + ( $codes ? array( 'service_codes' => $codes ) : array() );
	}

	/**
	 * Asks Pigeon Express for the price of the shopper's choice.
	 *
	 * @return array price (without VAT when the shop charges tax), and errors when there is none.
	 * @throws Limit_Exceeded When the cart is too large to pack.
	 */
	public function fetch_rate() {
		$this->packing_budget()->spend( 0 );

		if ( ! Pickers::connected( 'pigeon' ) ) {
			return array( 'errors' => array( array( __( 'This delivery cannot be priced right now. Choose another delivery or contact the shop.', 'nashenski-commerce' ) ) ) );
		}

		$label = apply_filters( 'nashenski_rate_request', $this->label(), $this, 'pigeon' );

		$this->packing_budget()->spend( 0 );
		WC()->session->set( self::LABEL_KEY, $label );

		$client = $this->services->get( Registry::PIGEON_API );
		$reply  = $client->send_request( $client::PATH_QUOTE, $label, 'POST' );
		$quote  = array( 'price' => '0' );
		$failed = array( array( __( 'The delivery price could not be calculated. Try again in a minute.', 'nashenski-commerce' ) ) );

		if ( isset( $reply['success'] ) && false === $reply['success'] ) {
			if ( ! empty( $reply['errors'] ) ) {
				$failed = $reply['errors'];
			} elseif ( ! empty( $reply['message'] ) ) {
				$failed = array( array( $reply['message'] ) );
			}

			$quote['errors'] = $failed;
		} elseif ( isset( $reply['data']['total_price'] ) ) {
			// Pigeon Express answers with VAT.
			$quote['price'] = \Nashenski\Core\Vat::net_price( $reply['data']['total_price'] );
		} elseif ( ! $this->free_shipping ) {
			$quote['errors'] = $failed;
		}

		return $quote;
	}

	/**
	 * The request body: where it leaves from, who gets it, one parcel, the contents and the services.
	 *
	 * @return array
	 */
	private function label() {
		$choice = (array) $this->cookie_data;
		$payer  = $this->payer();
		$from   = \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_kind' );
		$label  = array( 'pickup_type' => $from );

		if ( 'office' === $from ) {
			$label['pickup_office_id'] = str_replace( 'officeID-', '', (string) \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_office' ) );
		} else {
			$label['pickup_address'] = array(
				'city_id'         => str_replace( 'cityID-', '', (string) \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_town' ) ),
				'additional_info' => \Nashenski\Core\Settings::get( 'courier_pigeon', 'sender_address' ),
			);
		}

		if ( $choice ) {
			$label += $this->receiver( $choice );
		}

		$label['packages']         = array( array( 'weight' => $this->weight() ) + $this->parcel_sides() );
		$label['inventory_items']  = $this->contents();
		$label['service_type']     = 'standard';
		$label['service_codes']    = $this->services( $choice ) + ( $payer['service_codes'] ?? array() );
		$label['sms_notification'] = true;

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_pos_payment' ) ) {
			$label['pay_with_pos'] = true;
		}

		return $label + array(
			'note'     => '',
			'who_pays' => $payer['who_pays'],
		);
	}

	/**
	 * The receiver and the place the shopper chose.
	 *
	 * @param array $choice Picker cookie.
	 * @return array
	 */
	private function receiver( array $choice ) {
		$type  = $choice['type'] ?? '';
		$email = WC()->session->get( 'customer' )['email'] ?? '';
		$to    = array(
			'delivery_type'  => $type,
			'receiver_name'  => $choice['receiver'] ?? '',
			'receiver_phone' => trim( self::text( $choice['phone'] ?? '' ) ),
		);

		if ( $email ) {
			$to['receiver_email'] = $email;
		}

		if ( 'address' === $type ) {
			$to['delivery_address'] = $this->street_address( $choice );
		} elseif ( 'office' === $type || 'locker' === $type ) {
			$to['delivery_office_id'] = absint( $choice[ 'office' === $type ? 'selectedOffice' : 'selectedLocker' ] ?? '' );
		}

		return $to;
	}

	/**
	 * The address for Pigeon Express: its town id, its street id and the number.
	 *
	 * @param array $choice Picker cookie.
	 * @return array Empty when the region is missing or no Pigeon Express town has that name.
	 */
	private function street_address( array $choice ) {
		if ( empty( $choice['state'] ) ) {
			return array();
		}

		$towns = Places::of( 'towns', $this->services )->towns_filtered( Transliterator::latin_to_cyrillic( self::text( $choice['city'] ?? '' ) ), $choice['state'] );
		$match = $towns['city_key'] ?? false;

		// No town of that name, or several: never the id of another town.
		if ( false === $match || ! isset( $towns['cities_search_names'][ $match ]['id'] ) ) {
			return array();
		}

		$street = is_array( $choice['selectedAddress'] ?? null ) ? ( $choice['selectedAddress']['orig_key'] ?? '' ) : '';

		return array(
			'city_id'         => $towns['cities_search_names'][ $match ]['id'],
			'street_id'       => str_replace( 'street-', '', self::text( $street ) ),
			'additional_info' => $choice['streetNumber'] ?? '',
		);
	}

	/**
	 * Weight of the parcel in kg. A very light line counts as 100 g; a cart without weights gets the filter value.
	 *
	 * @return mixed
	 * @throws Limit_Exceeded When the weight is not a finite number.
	 */
	private function weight() {
		$kg = 0;

		foreach ( $this->package['contents'] ?? array() as $line ) {
			$weight = $line['data']->get_weight();

			if ( ! $weight ) {
				continue;
			}

			$line_kg = wc_get_weight( $weight, 'kg' ) * ( $line['quantity'] ?? 1 );
			$kg     += $line_kg > 0 && $line_kg < self::MIN_KG ? self::MIN_KG : $line_kg;
		}

		if ( ! $kg ) {
			$kg = apply_filters( 'nashenski_rate_default_weight', 1, $this->package, $this, 'pigeon' );
		}

		if ( ! is_numeric( $kg ) || ! is_finite( (float) $kg ) ) {
			throw new Limit_Exceeded( 'Shipping weight must be finite.' );
		}

		return $kg;
	}

	/**
	 * Width, length and height of the parcel in cm: the smallest carton for the products that have
	 * sizes when automatic sizes are on, else a plain cube.
	 *
	 * @return array
	 * @throws Limit_Exceeded When a locker cart is too large to pack.
	 */
	private function parcel_sides() {
		$sides  = array_fill_keys( array( 'width', 'length', 'height' ), self::PLAIN_SIDE );
		$units  = array();
		$budget = $this->packing_budget();

		if ( 'yes' !== \Nashenski\Core\Settings::get( 'courier_pigeon', 'locker_size' ) ) {
			return $sides;
		}

		foreach ( $this->package['contents'] ?? array() as $line ) {
			$mm = Box_Size::sides_mm( $line['data'] );

			if ( null === $mm ) {
				continue;
			}

			$quantity = $line['quantity'] ?? 1;
			$budget->check_units( is_numeric( $quantity ) ? abs( (float) $quantity ) : $quantity );

			// Quantities are whole and positive in a cart; anything else counts the steps from 1 to it.
			$count = (int) floor( abs( (float) $quantity - 1 ) ) + 1;
			$budget->check_units( count( $units ) + $count );
			$budget->spend( $count );

			while ( $count-- > 0 ) {
				$units[] = new Item( $line['data']->get_name(), new Box_Size( ...$mm ) );
			}
		}

		if ( ! $units ) {
			return $sides;
		}

		$locker = 'locker' === $this->delivery_type;

		try {
			$carton = ( new Box_Packer( $locker ? $budget : new Budget() ) )->pick_box( $units );
		} catch ( Limit_Exceeded $too_large ) {
			if ( $locker ) {
				throw $too_large;
			}

			return $sides;
		}

		foreach ( $sides as $side => $plain ) {
			$sides[ $side ] = wc_get_dimension( $carton->$side, 'cm', 'mm' );
		}

		return $sides;
	}

	/**
	 * The cart lines for the label: a name and a quantity each.
	 *
	 * @return array
	 */
	private function contents() {
		$with_variation = 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'variations_in_contents' );
		$items          = array();

		foreach ( $this->package['contents'] ?? array() as $line ) {
			$product = $line['data'];
			$name    = $product->get_name();

			if ( $with_variation && $product instanceof \WC_Product_Variation ) {
				$summary = $product->get_attribute_summary();
				$name   .= ' - ' . ( $summary ? $summary : implode( ', ', $product->get_attributes() ) );
			}

			$items[] = array(
				'description' => \Nashenski\Core\Text::for_label( $name ),
				'quantity'    => $line['quantity'] ?? 1,
			);
		}

		return $items;
	}

	/**
	 * The extra services the shop turned on.
	 *
	 * @param array $choice Picker cookie.
	 * @return array Service => true, or the declared amount.
	 */
	private function services( array $choice ) {
		$codes = array();

		if ( wc_string_to_bool( \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_insure' ) ) ) {
			$codes['declared_value'] = \Nashenski\Core\Cart::package_total();
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_paper_receipt' ) ) {
			$codes['paper_return_receipt'] = true;
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_receipt' ) ) {
			$codes['return_receipt'] = true;
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_return_papers' ) ) {
			$codes['service_return_documents'] = true;
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_id_check' ) ) {
			$codes['ID_verification_and_document_signature'] = true;
		}

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'service_cod_card_fee' ) ) {
			$codes['cod_card_fee'] = true;
		}

		// Pigeon Express has no review or test at a locker.
		if ( isset( self::VIEW_CODES[ $this->test ] ) && 'locker' !== ( $choice['type'] ?? '' ) ) {
			$codes[ self::VIEW_CODES[ $this->test ] ] = true;
		}

		return $codes;
	}

	/**
	 * Checkout: a Pigeon Express order needs a priced choice and a chosen office, locker or street.
	 *
	 * @param array     $fields Posted checkout fields.
	 * @param \WP_Error $errors Validation errors.
	 */
	public static function check_delivery_choice( $fields, $errors ) {
		if ( ! WC()->cart->needs_shipping() ) {
			return;
		}

		$missing = array(
			'office'  => array( 'selectedOffice', __( 'Choose the Pigeon Express office for your parcel.', 'nashenski-commerce' ) ),
			'locker'  => array( 'selectedLocker', __( 'Choose the Pigeon Express locker for your parcel.', 'nashenski-commerce' ) ),
			'address' => array( 'selectedAddress', __( 'Choose your street from the list.', 'nashenski-commerce' ) ),
		);

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $key => $rate_id ) {
			$rate = false === strpos( (string) $rate_id, self::ID ) ? null : \Nashenski\Core\Cart::chosen_rate( $key, $rate_id );

			$meta = $rate ? $rate->get_meta_data() : array();

			// A locker that cannot take the cart has its own message (Pickers::validate_locker()).
			if ( ! $rate || self::ID !== $rate->get_method_id() || On_Request::LOCKER === ( $meta[ On_Request::META ] ?? '' ) ) {
				continue;
			}

			$choice = self::read_pickup();

			if ( empty( $meta['validated'] ) ) {
				// The first text of each error: Pigeon Express answers with a list per field.
				$texts = array_column( is_array( $meta['errors'] ?? null ) ? $meta['errors'] : array(), 0 );

				$errors->add( 'validation', $texts ? __( 'Pigeon Express', 'nashenski-commerce' ) . ' - ' . implode( ' ', $texts ) : __( 'Choose where to deliver your order.', 'nashenski-commerce' ) );
			}

			list( $needed, $text ) = $missing[ self::text( $choice['type'] ?? '' ) ] ?? array( '', '' );

			if ( $needed && empty( $choice[ $needed ] ) ) {
				$errors->add( 'validation', $text );
			}
		}
	}

	/**
	 * After checkout: the priced request becomes the order's label and the choice is kept on the order.
	 *
	 * @param int $order_id Order id.
	 */
	public static function store_waybill_draft( $order_id ) {
		\Nashenski\Core\Cart::keep_checkout_label( $order_id, 'pigeon' );
	}

	/**
	 * Order emails: the Pigeon Express number with its tracking link, once the label exists.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Sent to the shop.
	 * @param bool      $plain_text    Plain text email.
	 * @param \WC_Email $email         Email.
	 */
	public static function print_tracking_in_email( $order, $sent_to_admin, $plain_text, $email ) {
		$emails = array( 'customer_completed_order' );

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_pigeon', 'auto_waybill' ) ) {
			array_push( $emails, 'customer_processing_order', 'customer_on_hold_order' );
		}

		$emails = apply_filters( 'nashenski_tracking_email_ids', $emails, 'pigeon' );
		$status = $order->get_meta( '_nashenski_tracking_pigeon' );
		$number = is_array( $status ) ? self::text( $status['data']['reference_number'] ?? '' ) : '';

		if ( '' === $number || ! in_array( $email->id, (array) $emails, true ) ) {
			return;
		}

		$track = Automation::tracking_url( 'pigeon', $number );
		$text  = sprintf(
			/* translators: 1: parcel number, 2: link that opens the courier's tracking page. */
			esc_html__( 'Your parcel number is %1$s. %2$s', 'nashenski-commerce' ),
			esc_html( $number ),
			'<a href="' . esc_url( $track ) . '" target="_blank">' . esc_html__( 'See where your parcel is.', 'nashenski-commerce' ) . '</a>'
		);
		$text = apply_filters( 'nashenski_tracking_email_text', $text, $order, $track, 'pigeon' );

		echo $plain_text ? esc_html( \Nashenski\Core\Text::plain( $text ) ) . "\n\n" : wp_kses_post( wpautop( $text ) );
	}
}
