<?php
/**
 * BOX NOW shipping method.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier\Boxnow;

use Nashenski\Pricing\On_Request;
use Nashenski\Pricing\Price_Lists;
use Nashenski\Courier\Automation;

defined( 'ABSPATH' ) || exit;

/**
 * Delivery to a BOX NOW locker, priced from the shop's own tables (BOX NOW has no price API).
 *
 * The zone instance holds only the title. Prices, the free delivery total and the total that hides
 * the method are plugin settings of the group boxnow_price.
 */
class Rates extends \WC_Shipping_Method {
	const ID = 'nashenski_boxnow';

	/** Locker compartments, smallest first: size => height, width, length in cm. */
	private const LOCKERS = array(
		1 => array( 7, 44, 58 ),
		2 => array( 16, 44, 58 ),
		3 => array( 35, 44, 58 ),
	);

	/** Heaviest parcel in kg. */
	private const MAX_KG = 20;

	/** An item with a longer side in cm fits no locker at all. */
	private const MAX_SIDE = 80.78;

	/** A band with an empty upper end stops here: weight in kg, total as an amount. */
	private const OPEN_KG    = 20;
	private const OPEN_TOTAL = 999999;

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
	 * The shopper's locker cookie, or '' when there is none.
	 *
	 * @var array|string
	 */
	public $cookie_data;

	/**
	 * The package being priced.
	 *
	 * @var array
	 */
	public $package;

	/**
	 * Cart total from which delivery is free, as typed.
	 *
	 * @var mixed
	 */
	public $free_shipping_over;

	/**
	 * Tax status of the rate.
	 *
	 * @var string
	 */
	public $tax_status;

	/**
	 * Whether the last rate was free: the cart total or a band priced 0.00.
	 *
	 * @var bool
	 */
	public $free_shipping = false;

	/**
	 * Upper ends of the band the last price came from, each array( value, is_kg ), for "Free delivery up to 1 kg".
	 *
	 * @var array
	 */
	private $band_ends = array();

	/**
	 * Sets up the method for a zone instance.
	 *
	 * @param int $instance_id Zone instance.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->instance_id        = absint( $instance_id );
		$this->services           = nashenski()->services();
		$this->method_title       = __( 'Nashenski Commerce - BOX NOW', 'nashenski-commerce' );
		$this->method_description = __( 'Delivery to BOX NOW lockers', 'nashenski-commerce' );

		$this->set_up();
	}

	/**
	 * Reads the settings and hooks the save. Safe to call again.
	 */
	public function set_up() {
		$this->init_form_fields();
		$this->init_settings();

		$this->title              = $this->get_option( 'title' );
		$this->free_shipping_over = Price_Lists::non_negative( \Nashenski\Core\Settings::get( 'courier_boxnow', 'free_over' ) );
		$this->tax_status         = wc_tax_enabled() ? 'taxable' : 'none';

		// The form and the REST API both save through this filter.
		add_filter( 'woocommerce_shipping_' . $this->id . '_instance_settings_values', array( Price_Lists::class, 'clean_amounts' ), 10, 2 );
		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * The zone instance has one field: the name customers see.
	 */
	public function init_form_fields() {
		$name = array(
			'title'       => __( 'Name at checkout', 'nashenski-commerce' ),
			'description' => __( 'Shown to customers in the list of delivery options.', 'nashenski-commerce' ),
			'desc_tip'    => true,
			'default'     => __( 'BOX NOW', 'nashenski-commerce' ),
			'type'        => 'text',
		);

		$this->instance_form_fields = array( 'title' => $name );
	}

	/**
	 * Whether BOX NOW delivers to the package's country.
	 *
	 * @param array $package Package.
	 * @return bool
	 */
	public function is_available( $package ) {
		$countries = apply_filters( 'nashenski_rate_countries', array( 'BG' ), 'boxnow' );

		return in_array( $package['destination']['country'] ?? '', (array) $countries, true );
	}

	/**
	 * The locker cookie the checkout picker wrote.
	 *
	 * @return array|string
	 */
	public static function read_pickup() {
		return \Nashenski\Core\Cart::picker_cookie( 'nashenski_pickup_boxnow' );
	}

	/**
	 * Adds the BOX NOW rate when a price band holds the cart. A cart a locker cannot take gets a rate
	 * that says so and is stopped at checkout (owner, 2026-11-18).
	 *
	 * @param array $package Package.
	 */
	public function calculate_shipping( $package = array() ) {
		$this->cookie_data = self::read_pickup();
		$this->package     = $package;

		// Only a total above zero hides the method: 0, 0.00, a negative or a text hide nothing.
		$limit = \Nashenski\Core\Settings::get( 'courier_boxnow', 'hide_over_total' );
		if ( is_numeric( $limit ) && (float) $limit > 0 && (float) \Nashenski\Core\Cart::package_total() >= (float) $limit ) {
			return;
		}

		if ( ! $this->fits_a_locker() ) {
			// Without a price type BOX NOW is never offered.
			if ( \Nashenski\Core\Settings::get( 'courier_boxnow', 'pricing' ) ) {
				$rate = array(
					'label'     => $this->title,
					'meta_data' => array( '_nashenski_pickup' => $this->cookie_data ),
				);
				$this->add_rate( On_Request::rate( $rate, On_Request::LOCKER ) );
			}
			return;
		}

		do_action( 'nashenski_rate_started', $this, 'boxnow' );

		$country   = apply_filters( 'nashenski_checkout_destination_country', $package['destination']['country'] ?? '', $this, 'boxnow' );
		$type      = \Nashenski\Core\Settings::get( 'courier_boxnow', 'pricing' );
		$free_over = (float) $this->free_shipping_over > 0;
		$meta      = array();
		$priced    = array( 'cost' => 0 );

		$this->band_ends = array();

		if ( ! $type ) {
			return;
		}

		if ( $free_over && (float) \Nashenski\Core\Cart::package_total() >= (float) $this->free_shipping_over ) {
			$this->free_shipping   = true;
			$meta['free_shipping'] = true;
		} else {
			$priced = $this->cost_of( $this->band_price( $type ), $country );
		}

		if ( null === $priced ) {
			return;
		}

		// A band priced 0.00 is free delivery too, so the checkout says so (Econt marks a 0 price the same way).
		if ( (float) $priced['cost'] <= 0 ) {
			$this->free_shipping   = true;
			$meta['free_shipping'] = true;

			if ( $this->band_ends ) {
				$meta['nashenski_free_upto'] = $this->upto_text();
			}
		}

		if ( $free_over ) {
			$meta['nashenski_free_over'] = $this->free_shipping_over;
		}

		$meta['_nashenski_pickup'] = $this->cookie_data;
		$rate                      = array( 'label' => $this->title ) + $priced + array( 'meta_data' => $meta );

		$this->add_rate( apply_filters( 'nashenski_rate_result', $rate, $this, 'boxnow' ) );
	}

	/**
	 * The cheap checks first; the box count is asked only for cash on delivery.
	 *
	 * @return bool
	 */
	private function fits_a_locker() {
		if ( $this->total_kg() > self::MAX_KG || self::allowed_locker_size()['has_oversize_item'] ) {
			return false;
		}

		// BOX NOW collects cash for one parcel only.
		return ! ( 'cod' === ( $this->cookie_data['payment'] ?? '' ) && $this->needs_many_boxes() );
	}

	/**
	 * Rate cost and taxes for a band price with VAT, or null when the band has no usable price.
	 *
	 * @param mixed  $gross   Band price as saved.
	 * @param string $country Country for the taxes.
	 * @return array|null
	 */
	private function cost_of( $gross, $country ) {
		// An empty, text or negative price is never a free delivery.
		if ( ! is_numeric( $gross ) || $gross < 0 ) {
			return null;
		}

		if ( (float) $gross <= 0 ) {
			return array( 'cost' => 0 );
		}

		$vat = apply_filters( 'nashenski_rate_flat_vat', \Nashenski\Core\Vat::delivery_percent( $country ), $country, 'boxnow' );
		$net = \Nashenski\Core\Vat::net_price( $gross, $vat );

		return array( 'cost' => $net ) + ( wc_tax_enabled() ? array( 'taxes' => \Nashenski\Core\Vat::delivery_taxes( $net, $country, null, $gross ) ) : array() );
	}

	/**
	 * The price of the first saved band of a table that holds the cart.
	 *
	 * @param string $type Table name: from_to_kg, from_to_order_total or from_to_kg_and_order_total.
	 * @return mixed The price as saved, or null.
	 */
	private function band_price( $type ) {
		// The row keys and the open end of the weight and of the total a table reads.
		$weight = array( 'from', 'to', self::OPEN_KG );
		$total  = array( 'from', 'to', self::OPEN_TOTAL );

		if ( 'from_to_kg' === $type ) {
			$saved = \Nashenski\Core\Settings::get( 'courier_boxnow', 'prices_by_kg' );
			$total = null;
		} elseif ( 'from_to_order_total' === $type ) {
			$saved  = \Nashenski\Core\Settings::get( 'courier_boxnow', 'prices_by_total' );
			$weight = null;
		} elseif ( 'from_to_kg_and_order_total' === $type ) {
			$saved = \Nashenski\Core\Settings::get( 'courier_boxnow', 'prices_by_kg_and_total' );
			$total = array( 'from_price', 'to_price', self::OPEN_TOTAL );
		} else {
			return null;
		}

		$rows = json_decode( (string) $saved, true );
		$axes = array();

		if ( $weight ) {
			$axes[] = array_merge( $weight, array( $this->total_kg(), true ) );
		}

		if ( $total ) {
			$axes[] = array_merge( $total, array( \Nashenski\Core\Cart::package_total(), false ) );
		}

		foreach ( is_array( $rows ) ? array_filter( $rows ) : array() as $row ) {
			$ends = array();

			foreach ( $axes as list( $from, $to, $open, $value, $is_kg ) ) {
				// The lower end counts, the upper end does not; an empty end is 0 or the open value.
				$low  = empty( $row[ $from ] ) ? 0 : $row[ $from ];
				$high = empty( $row[ $to ] ) ? $open : $row[ $to ];

				if ( $low > $value || $high <= $value ) {
					continue 2;
				}

				if ( ! empty( $row[ $to ] ) ) {
					$ends[] = array( $row[ $to ], $is_kg );
				}
			}

			$this->band_ends = $ends;

			return $row['price'] ?? null;
		}

		return null;
	}

	/**
	 * "1 kg", "100,00 €" or "20 kg, order up to 100,00 €": the upper ends of the last band.
	 *
	 * @return string
	 */
	private function upto_text() {
		$kg    = '';
		$total = '';

		foreach ( $this->band_ends as list( $value, $is_kg ) ) {
			if ( $is_kg ) {
				$kg = wc_format_localized_decimal( $value );
			} else {
				$total = html_entity_decode( wp_strip_all_tags( wc_price( $value ) ), ENT_QUOTES, 'UTF-8' );
			}
		}

		if ( '' !== $kg && '' !== $total ) {
			/* translators: 1: upper weight, for example 20, 2: upper order total, for example 100,00 € */
			return sprintf( __( '%1$s kg, order up to %2$s', 'nashenski-commerce' ), $kg, $total );
		}

		/* translators: %s: weight, for example 1 or 2,5 */
		return '' !== $kg ? sprintf( __( '%s kg', 'nashenski-commerce' ), $kg ) : $total;
	}

	/**
	 * Weight of the package in kg; a package without weights gets the filter value.
	 *
	 * @return float|int
	 */
	public function total_kg() {
		$kg = 0;

		foreach ( $this->package['contents'] ?? array() as $line ) {
			$weight = $line['data']->get_weight();

			if ( $weight ) {
				$kg += wc_get_weight( $weight, 'kg' ) * ( $line['quantity'] ?? 1 );
			}
		}

		return $kg ? $kg : apply_filters( 'nashenski_rate_default_weight', 1, $this->package, $this, 'boxnow' );
	}

	/**
	 * Whether the package needs more than the largest locker. Works on volumes, never per unit.
	 *
	 * @return bool
	 */
	public function needs_many_boxes() {
		$unit     = get_option( 'woocommerce_dimension_unit' );
		$capacity = array_product( self::LOCKERS[3] );
		$filled   = 0;

		foreach ( $this->package['contents'] ?? array() as $line ) {
			$quantity = $line['quantity'] ?? 1;

			if ( ! is_numeric( $quantity ) || ! is_finite( (float) $quantity ) ) {
				return true;
			}

			if ( $quantity <= 0 ) {
				continue;
			}

			// A side the product does not have counts as the smallest locker's.
			$sides = array( $line['data']->get_height(), $line['data']->get_width(), $line['data']->get_length() );

			foreach ( $sides as $index => $side ) {
				$sides[ $index ] = (float) $side ? wc_get_dimension( (float) $side, 'cm', $unit ) : self::LOCKERS[1][ $index ];
			}

			$item    = self::item_box_size( ...$sides );
			$filled += $item['volume'] * ceil( (float) $quantity );

			if ( $item['oversize'] || ! is_finite( $filled ) || max( $item['volume'], $filled ) > $capacity ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checkout: a BOX NOW order needs a chosen locker.
	 *
	 * @param array     $fields Posted checkout fields.
	 * @param \WP_Error $errors Validation errors.
	 */
	public static function check_delivery_choice( $fields, $errors ) {
		if ( ! WC()->cart->needs_shipping() ) {
			return;
		}

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $key => $rate_id ) {
			$rate = false === strpos( (string) $rate_id, self::ID ) ? null : \Nashenski\Core\Cart::chosen_rate( $key, $rate_id );

			// A cart the locker cannot take has its own message (Pickers::validate_locker()).
			if ( $rate && self::ID === $rate->get_method_id() && empty( ( (array) self::read_pickup() )['selectedApm'] ) && ! isset( $rate->get_meta_data()[ On_Request::META ] ) ) {
				$errors->add( 'validation', __( 'Choose the BOX NOW locker for your parcel.', 'nashenski-commerce' ) );
			}
		}
	}

	/**
	 * After checkout: keeps the customer's locker choice on the order.
	 *
	 * @param int $order_id Order id.
	 */
	public static function store_waybill_draft( $order_id ) {
		$order = wc_get_order( $order_id );

		foreach ( $order ? $order->get_items( 'shipping' ) : array() as $line ) {
			if ( self::ID !== $line->get_method_id() ) {
				continue;
			}

			$choice = '';

			foreach ( $line->get_meta_data() as $meta ) {
				if ( '_nashenski_pickup' === $meta->key ) {
					$choice = $meta->value;
				}
			}

			if ( $choice ) {
				$order->update_meta_data( '_nashenski_pickup_boxnow', $choice );
			}

			$order->save();

			return;
		}
	}

	/**
	 * The largest locker size the cart's items need, and whether one of them fits no locker.
	 *
	 * @return array max_size, has_oversize_item.
	 */
	public static function allowed_locker_size() {
		$unit   = get_option( 'woocommerce_dimension_unit' );
		$needed = array(
			'max_size'          => '0',
			'has_oversize_item' => false,
		);

		foreach ( WC()->cart->get_cart_contents() as $line ) {
			$product = $line['data'];
			$item    = self::item_box_size(
				wc_get_dimension( (float) $product->get_height(), 'cm', $unit ),
				wc_get_dimension( (float) $product->get_width(), 'cm', $unit ),
				wc_get_dimension( (float) $product->get_length(), 'cm', $unit )
			);

			$needed['max_size']          = max( $needed['max_size'], $item['size'] );
			$needed['has_oversize_item'] = $needed['has_oversize_item'] || $item['oversize'];
		}

		return $needed;
	}

	/**
	 * The smallest locker an item fits, side by side without turning it. Sides in cm.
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
	 * Locker size for a volume in cubic cm.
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
	 * Order emails: the parcel numbers with their tracking links.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Sent to the shop.
	 * @param bool      $plain_text    Plain text email.
	 * @param \WC_Email $email         Email.
	 */
	public static function print_tracking_in_email( $order, $sent_to_admin, $plain_text, $email ) {
		$emails = array( 'customer_completed_order' );

		if ( 'yes' === \Nashenski\Core\Settings::get( 'courier_boxnow', 'auto_waybill' ) ) {
			array_push( $emails, 'customer_processing_order', 'customer_on_hold_order' );
		}

		$emails = apply_filters( 'nashenski_tracking_email_ids', $emails, 'boxnow' );
		$status = $order->get_meta( '_nashenski_tracking_boxnow' );

		if ( ! in_array( $email->id, (array) $emails, true ) || ! is_array( $status ) || empty( $status['parcels'] ) ) {
			return;
		}

		$lines = array();

		foreach ( $status['parcels'] as $parcel ) {
			$number  = $parcel['id'] ?? '';
			$lines[] = sprintf(
				/* translators: 1: parcel number, 2: link that opens the courier's tracking page. */
				esc_html__( 'Your parcel number is %1$s. %2$s', 'nashenski-commerce' ),
				esc_html( $number ),
				'<a href="' . esc_url( Automation::tracking_url( 'boxnow', $number ) ) . '" target="_blank">' . esc_html__( 'See where your parcel is.', 'nashenski-commerce' ) . '</a>'
			);
		}

		$text = apply_filters( 'nashenski_tracking_email_text', implode( '<br>', $lines ), $order, '', 'boxnow' );

		echo $plain_text ? esc_html( \Nashenski\Core\Text::plain( $text ) ) . "\n\n" : wp_kses_post( wpautop( $text ) );
	}
}
