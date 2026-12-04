<?php
/**
 * A courier as a FluentCart shipping carrier: its delivery types as rates at the FluentCart checkout.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\Shipping\Carriers\Concerns\ProvidesLiveRates;
use FluentCart\App\Modules\Shipping\Carriers\Core\AbstractShippingCarrier;
use FluentCart\App\Modules\Shipping\Carriers\Core\BaseCarrierSettings;
use FluentCart\App\Modules\Tax\TaxModule;
use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;
use Nashenski\Packing\Budget;
use Nashenski\Packing\Limit_Exceeded;
use Nashenski\Packing\Locker_Parcel;
use Nashenski\Pricing\Delivery_Price;
use Nashenski\Pricing\On_Request;
use Nashenski\Pricing\Public_Price;
use Nashenski\Store\Fluent_Line;

defined( 'ABSPATH' ) || exit;

/**
 * One carrier per courier the shop turned on (FluentCart 2.3, `fluent_cart/shipping/carrier_providers`),
 * id nashenski_{courier} as the WooCommerce methods. Each delivery type on in the carrier settings is a
 * rate (nashenski_econt:office), priced by Pricing\Delivery_Price as the WooCommerce methods price it
 * without the courier. FluentCart's quote cannot carry an office (AddressHelper::quoteFormFields()), so
 * the price goes by weight; the office or locker is picked after the rate. Prices, free delivery and the
 * courier account stay in our settings; FluentCart keeps only the on switches. Abroad (Econt and Speedy
 * with "Ship abroad") only the courier prices: its live quote (Fluent_Abroad) through FluentCart's
 * ProvidesLiveRates, which caches it, backs off when the courier is down and limits each visitor.
 */
class Fluent_Carrier extends AbstractShippingCarrier {
	use ProvidesLiveRates {
		getRates as private live_rates;
	}

	/** Carrier id prefix, as the WooCommerce method ids. */
	const PREFIX = 'nashenski_';

	/**
	 * Courier slug.
	 *
	 * @var string
	 */
	private $courier;

	/**
	 * A carrier with its settings in FluentCart's carrier store. Each delivery type is on by default; the
	 * carrier too on a FluentCart-only shop, but not beside WooCommerce, whose shop must not find a
	 * second checkout priced by itself.
	 *
	 * @param string $courier Courier slug.
	 */
	public function __construct( $courier ) {
		$this->courier = $courier;
		// Cash on delivery on, its customer paying the courier (as WooCommerce's new methods); BOX NOW cannot charge the customer.
		$defaults = array_fill_keys( array_merge( array_keys( Delivery_Price::TYPES[ $courier ] ), array( 'cod' ), self::charges_customer( $courier ) ? array( 'customer_pays' ) : array() ), 'yes' );
		// "Ship abroad" is FluentCart's live rate switch, off as on the WooCommerce methods.
		$defaults += isset( Delivery_Price::ABROAD[ $courier ] ) ? array( 'enable_rates' => 'no' ) : array();

		parent::__construct(
			new class( self::PREFIX . $courier, array( 'is_active' => \Nashenski\Store\Shops::fluent_only() ? 'yes' : 'no' ) + $defaults ) extends BaseCarrierSettings {
				/**
				 * The on switches by key, "yes" or "no".
				 *
				 * @var array
				 */
				private $defaults;

				/**
				 * Settings of one carrier.
				 *
				 * @param string $slug     Carrier id.
				 * @param array  $defaults Default settings.
				 */
				public function __construct( $slug, $defaults ) {
					// FluentCart's property is camelCase: it is set by name, so the snake_case rule stays on for our own code.
					( new \ReflectionProperty( BaseCarrierSettings::class, 'metaKey' ) )->setValue( $this, 'fluent_cart_carrier_settings_' . $slug );
					$this->defaults = $defaults;
				}

				/**
				 * Default settings.
				 *
				 * @return array
				 */
				public function getDefaults(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FluentCart's method.
					return $this->defaults;
				}
			}
		);
	}

	/**
	 * Filter fluent_cart/shipping/carrier_providers: a carrier for each courier the shop turned on.
	 *
	 * @param mixed $carriers Carriers by slug.
	 * @return array
	 */
	public static function register( $carriers ) {
		$carriers = is_array( $carriers ) ? $carriers : array();

		// A FluentCart without the live rate trait could not load the class.
		if ( ! trait_exists( ProvidesLiveRates::class ) ) {
			return $carriers;
		}

		foreach ( Commerce::COURIERS as $courier ) {
			if ( 'yes' === Settings::get( 'modules', $courier ) ) {
				$carriers[ self::PREFIX . $courier ] = new self( $courier );
			}
		}

		return $carriers;
	}

	/**
	 * Filter fluent_cart/shipping/available_rates: our rates grouped by delivery type, offices first, then
	 * addresses, then lockers. FluentCart lists every carrier's rates cheapest first, which mixes the types.
	 * Each group keeps that order, and the rates of other carriers keep their places.
	 *
	 * @param mixed $rates FluentCart's rates (arrays with an id), cheapest first.
	 * @return mixed The rates, ours in the slots ours held.
	 */
	public static function order_rates( $rates ) {
		if ( ! is_array( $rates ) ) {
			return $rates;
		}

		$slots = array();
		$ours  = array();

		foreach ( $rates as $slot => $rate ) {
			if ( is_array( $rate ) && preg_match( '/^' . self::PREFIX . '[a-z]+:(office|address|locker)$/', (string) ( $rate['id'] ?? '' ), $type ) ) {
				$slots[] = $slot;
				$ours[]  = array( array_search( $type[1], array( 'office', 'address', 'locker' ), true ), $rate );
			}
		}

		// usort is stable (PHP 8): equal types stay in FluentCart's order.
		usort( $ours, fn( $a, $b ) => $a[0] <=> $b[0] );

		foreach ( $slots as $n => $slot ) {
			$rates[ $slot ] = $ours[ $n ][1];
		}

		return $rates;
	}

	/**
	 * Whether a courier can make the customer pay it (Econt, Speedy, Pigeon Express; not BOX NOW).
	 *
	 * @param string $courier Courier slug.
	 * @return bool
	 */
	public static function charges_customer( $courier ) {
		return in_array( self::PREFIX . $courier, Fee::METHODS, true );
	}

	/**
	 * A switch of a courier's carrier settings ("cod", "customer_pays", a delivery type).
	 *
	 * @param string $courier Courier slug.
	 * @param string $key     Setting key.
	 * @return bool
	 */
	public static function on( $courier, $key ) {
		return 'yes' === ( new self( $courier ) )->getSettings()->get( $key );
	}

	/**
	 * FluentCart takes the VAT out of a delivery price when the shop enters prices with VAT and adds it
	 * when not: then a rate goes without its 20%, as Vat::net_price() takes it out of a public price.
	 *
	 * @return bool Whether rates are priced without VAT.
	 */
	public static function net_prices() {
		$tax = ( new TaxModule() )->getSettings();

		return 'yes' === ( $tax['enable_tax'] ?? '' ) && 'included' !== ( $tax['tax_inclusion'] ?? '' );
	}

	/**
	 * Carrier details for FluentCart's lists.
	 *
	 * @return array
	 */
	public function meta(): array {
		return array(
			'slug'        => self::PREFIX . $this->courier,
			'name'        => \Nashenski\Core\Lists::couriers()[ $this->courier ],
			'description' => __( 'Delivery priced by Nashenski Commerce.', 'nashenski-commerce' ),
			'supports'    => array( 'rates' ),
		);
	}

	/**
	 * FluentCart's settings screen for the carrier: the on switches and where the rest is set.
	 *
	 * @return array
	 */
	public function fields(): array {
		$fields = array(
			array(
				'key'   => 'is_active',
				'type'  => 'toggle',
				'label' => __( 'Offer at checkout', 'nashenski-commerce' ),
			),
		);

		foreach ( array_keys( Delivery_Price::TYPES[ $this->courier ] ) as $type ) {
			$fields[] = array(
				'key'   => $type,
				'type'  => 'toggle',
				'label' => Delivery_Price::title( $this->courier, $type ),
			);
		}

		if ( isset( Delivery_Price::ABROAD[ $this->courier ] ) ) {
			$fields[] = array(
				'key'   => 'enable_rates',
				'type'  => 'toggle',
				'label' => __( 'Ship abroad', 'nashenski-commerce' ),
			);
		}

		$fields[] = array(
			'key'   => 'cod',
			'type'  => 'toggle',
			'label' => __( 'Cash on delivery', 'nashenski-commerce' ),
		);

		if ( self::charges_customer( $this->courier ) ) {
			$fields[] = array(
				'key'   => 'customer_pays',
				'type'  => 'toggle',
				'label' => __( 'Customer pays the courier on cash on delivery', 'nashenski-commerce' ),
			);
		}

		$fields[] = array(
			'type' => 'notice',
			/* translators: %s: address of the courier settings */
			'text' => sprintf( __( 'Prices, free delivery and the courier account are set in Nashenski Commerce: %s', 'nashenski-commerce' ), \Nashenski\Settings\Page_Links::url( 'couriers' ) ),
		);

		return $fields;
	}

	/**
	 * The courier's public tracking page of a number, for the shipments of the order screen (ours and
	 * those staff record by hand with this carrier).
	 *
	 * @param string $tracking_number Waybill number (FluentCart calls it by position).
	 * @return string
	 */
	public function getTrackingUrl( string $tracking_number ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FluentCart's method.
		return Automation::tracking_url( $this->courier, $tracking_number );
	}

	/**
	 * The rates of a cart: one per delivery type that is on and has a price. In Bulgaria a parcel the price
	 * list cannot price is a price to be agreed (On_Request::SIZE), and a locker the cart does not fit is
	 * marked On_Request::LOCKER (Pigeon Express, BOX NOW) or not offered (Econt, Speedy), as on WooCommerce.
	 *
	 * @param array $args FluentCart's quote: country, items (cents, other_info.weight), base_currency, cart.
	 * @return array
	 */
	public function getRates( array $args ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FluentCart's method.
		// FluentCart quotes before the payment method is known: a customer who pays the courier has the price taken out of the total later (Fluent_Fee).
		$country = strtoupper( (string) ( $args['country'] ?? '' ) );
		$goods   = $this->goods( $args );

		if ( 'BG' !== $country ) {
			if ( ! in_array( $country, self::countries_abroad( $this->courier ), true ) ) {
				return array();
			}

			// The public price lists are Bulgaria only: abroad the courier's own quote, free over the country's total
			// of the "Free shipping over, abroad" list (applied after FluentCart's cache, which keeps the courier's price).
			$over = \Nashenski\Pricing\Price_Lists::free_over( $country, '', Settings::courier( $this->courier, 'free_over_abroad', '' ) );
			$free = Delivery_Price::reached( $over, $goods / 100 );
			$hint = $this->free_over_hint( $over, $goods, $args );

			$rates  = $this->live_rates( $args );
			$locker = self::PREFIX . $this->courier . ':locker';

			// The WooCommerce methods check their automat whatever the country: one the cart does not fit is dropped after the cache, which keys on the weight only.
			if ( in_array( $locker, array_column( $rates, 'id' ), true ) && ! $this->fits_locker( Fluent_Line::package( $args['items'] ?? array() ), $this->kg( $args ) ) ) {
				$rates = array_values( array_filter( $rates, fn( $rate ) => ( $rate['id'] ?? '' ) !== $locker ) );
			}

			// The shop's free delivery stands over a price to be agreed abroad, unmarked, as On_Request::rate() keeps it on WooCommerce.
			return array_map( fn( $rate ) => $free ? array( 'cost' => 0 ) + array_diff_key( $rate, isset( $rate[ On_Request::META ] ) ? array_flip( array( On_Request::META, 'description' ) ) : array() ) : self::with_hint( $rate, $hint ), $rates );
		}

		$kg       = $this->kg( $args );
		$currency = (string) ( $args['base_currency'] ?? '' );
		$hint     = $this->free_over_hint( Settings::courier( $this->courier, 'free_over' ), $goods, $args );
		$rates    = array();

		// BOX NOW hidden over a total is no rate, before its lockers are asked (Boxnow\Rates).
		if ( 'boxnow' === $this->courier && Delivery_Price::reached( Settings::get( 'courier_boxnow', 'hide_over_total' ), $goods / 100 ) ) {
			return array();
		}

		foreach ( Delivery_Price::TYPES[ $this->courier ] as $type => $delivery_type ) {
			if ( 'yes' !== $this->settings->get( $type ) ) {
				continue;
			}

			if ( 'locker' === $type && ! $this->fits_locker( Fluent_Line::package( $args['items'] ?? array() ), $kg ) ) {
				// As the WooCommerce methods: Econt and Speedy offer no locker, Pigeon Express and BOX NOW (with a price type) one that says it does not fit.
				if ( 'pigeon' === $this->courier || ( 'boxnow' === $this->courier && Settings::get( 'courier_boxnow', 'pricing' ) ) ) {
					$rates[] = $this->on_request( $type, On_Request::LOCKER, $currency );
				}
				continue;
			}

			$price = Delivery_Price::price( $this->courier, $delivery_type, $kg, $goods / 100 );

			if ( null !== $price ) {
				$rate = self::with_hint( $this->rate( $type, $price, $currency ), $hint );
				// Free, but the price list has no price for the parcel: the free delivery stands and only the shop is told.
				$rates[] = 0 === $price && 'boxnow' !== $this->courier && null === Public_Price::calculate( $this->courier, Public_Price::kind( $delivery_type ), $kg ) ? $rate + array( On_Request::META => On_Request::SHOP_PRICE ) : $rate;
			} elseif ( 'boxnow' !== $this->courier ) {
				// The price list has no price for the parcel: the order goes through and the shop agrees the price (owner, 2026-11-18).
				$rates[] = $this->on_request( $type, On_Request::SIZE, $currency );
			}
		}

		return $rates;
	}

	/**
	 * Whether the cart fits the courier's largest parcel locker, by the WooCommerce method's own check.
	 * A cart too big to pack safely does not fit.
	 *
	 * @param array $package The cart as a WooCommerce package (Fluent_Line::package()).
	 * @param float $kg      Cart weight.
	 * @return bool
	 */
	private function fits_locker( $package, $kg ) {
		$budget = new Budget();

		try {
			switch ( $this->courier ) {
				case 'econt':
					return Econt\Checkout::fits_largest_locker( $package, $budget );
				case 'speedy':
					$box = array( 'name' => 'APS' ) + array_combine( array( 'length', 'width', 'height' ), Speedy\Waybill::LOCKER_CM ) + array( 'max_weight' => Speedy\Waybill::LOCKER_KG );
					return Locker_Parcel::fits_largest_box( $package, array( $box ), Speedy\Waybill::VOLUMETRIC_DIVISOR, $budget );
				case 'pigeon':
					return Pigeon\Checkout::fits_largest_locker( $package, $budget ) && Pigeon\Checkout::kg_fits_locker( $package );
				default:
					// BOX NOW's one parcel for cash on delivery is checked at Place Order (Fluent_Pickers::validate()): FluentCart quotes before the payment method is known.
					return $kg <= Delivery_Price::BOXNOW_MAX_KG && ! Boxnow\Checkout::package_size( $package )['has_oversize_item'];
			}
		} catch ( Limit_Exceeded $limit ) {
			return false;
		}
	}

	/**
	 * A rate of a delivery type the courier or the price list cannot price, or a locker the cart does not
	 * fit: cost 0, the reason marked (On_Request::META) and told under the rate.
	 *
	 * @param string $type     Delivery type key.
	 * @param string $reason   On_Request::SIZE, ABROAD or LOCKER.
	 * @param string $currency ISO code.
	 * @return array
	 */
	private function on_request( $type, $reason, $currency ) {
		return array(
			'description'    => On_Request::short( $reason ) . '. ' . On_Request::text( $reason ),
			On_Request::META => $reason,
		) + $this->rate( $type, 0, $currency );
	}

	/**
	 * "Free delivery for orders over 50,00 €" for the rates the goods have not made free yet, when the shop
	 * shows the hint (Checkout > Shipping options look; WooCommerce shows it under its options too).
	 *
	 * @param mixed $over  The courier's free total (for the country) as saved.
	 * @param int   $goods Goods in cents, as the free total counts them.
	 * @param array $args  FluentCart's quote (its currency and the store's).
	 * @return string The text, empty when there is none.
	 */
	private function free_over_hint( $over, $goods, $args ) {
		$base = (string) ( $args['base_currency'] ?? '' );

		// FluentCart converts a rate's price to the checkout currency, not its description: in another currency the total would be the wrong amount.
		if ( 'yes' !== Settings::get( 'checkout', 'look_free_label' ) || ! is_numeric( $over ) || (float) $over <= 0 || Delivery_Price::reached( $over, $goods / 100 ) || strtoupper( (string) ( $args['currency'] ?? $base ) ) !== strtoupper( $base ) ) {
			return '';
		}

		/* translators: %s: order total for free shipping, for example 50,00 € */
		return sprintf( __( 'Free delivery for orders over %s', 'nashenski-commerce' ), Helper::toDecimal( Helper::toCent( $over ), true, $base ) );
	}

	/**
	 * A rate with the free delivery hint as its description, which FluentCart prints under the rate; a free rate has nothing to hint at.
	 *
	 * @param array  $rate Rate.
	 * @param string $hint The hint, empty for none.
	 * @return array
	 */
	private static function with_hint( $rate, $hint ) {
		return $hint && (float) $rate['cost'] > 0 ? $rate + array( 'description' => $hint ) : $rate;
	}

	/**
	 * The countries outside Bulgaria a courier's carrier ships to (FluentCart's "Ship abroad" switch decides
	 * whether it does), as its WooCommerce methods with "Ship abroad" and the same filter.
	 *
	 * @param string $courier Courier slug.
	 * @return string[]
	 */
	public static function countries_abroad( $courier ) {
		if ( ! isset( Delivery_Price::ABROAD[ $courier ] ) ) {
			return array();
		}

		return array_values( array_diff( (array) apply_filters( 'nashenski_rate_countries', array_merge( array( 'BG' ), Delivery_Price::ABROAD[ $courier ] ), $courier ), array( 'BG' ) ) );
	}

	/**
	 * FluentCart's live rate call (ProvidesLiveRates), for a country abroad: one rate per delivery type that
	 * is on and that the courier prices for the town. A type the town has no office or locker of gets none;
	 * one the courier refuses is a price to be agreed (On_Request::ABROAD).
	 *
	 * @param array  $destination Country, state, postcode, city, and the contact once complete.
	 * @param array  $items       Cart lines.
	 * @param string $currency    Currency FluentCart asks for; the courier's amounts are in the base currency.
	 * @return array|\WP_Error
	 */
	protected function fetchLiveRates( array $destination, array $items, string $currency ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FluentCart's method.
		$kg     = $this->kg( $destination + array( 'items' => $items ) );
		$rates  = array();
		$failed = null;

		foreach ( Delivery_Price::TYPES[ $this->courier ] as $type => $delivery_type ) {
			$price = 'yes' === $this->settings->get( $type ) ? Fluent_Abroad::price( $this->courier, $delivery_type, $destination, $kg ) : null;

			if ( is_wp_error( $price ) && 0 === (int) ( ( (array) $price->get_error_data() )['http_code'] ?? 0 ) ) {
				$failed = $price;
			} elseif ( is_wp_error( $price ) ) {
				// The courier refused to price it: the price is agreed later, as on WooCommerce; kept so in FluentCart's cache.
				$rates[] = $this->on_request( $type, On_Request::failed( $this->courier, $destination['country'] ?? '', $price->get_error_message() ), $this->baseCurrency() );
			} elseif ( null !== $price ) {
				// shortcut: the courier's amount is read in the base currency (Econt and Speedy answer in EUR, a Bulgarian shop's currency, as on WooCommerce); read the reply's currency if shops with another base currency ship abroad.
				$rates[] = $this->rate( $type, $price, $this->baseCurrency() );
			}
		}

		if ( $failed && $rates ) {
			// The priced types show; the rest are asked again soon.
			$this->markLiveRatesPartial();
		}

		return $failed && ! $rates ? $failed : $rates;
	}

	/**
	 * What a live quote depends on besides the address: the weight (in grams) and the delivery types that are on.
	 *
	 * @param array $items Cart lines.
	 * @return string
	 */
	protected function liveRatesCacheItemsKey( array $items ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FluentCart's method.
		$on = array_filter( array_keys( Delivery_Price::TYPES[ $this->courier ] ), fn( $type ) => 'yes' === $this->settings->get( $type ) );

		return (int) round( $this->kg( array( 'items' => $items ) ) * 1000 ) . '|' . implode( ',', $on );
	}

	/**
	 * Null: the courier prices in the shop's base currency (as WooCommerce reads its amounts) and FluentCart
	 * converts the rate for a checkout in another currency.
	 *
	 * @param string $currency ISO code.
	 * @return bool|null
	 */
	public function canQuoteInCurrency( string $currency ): ?bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FluentCart's method.
		return null;
	}

	/**
	 * The goods in cents: the lines after coupons, plus the VAT FluentCart keeps apart when prices are entered without it.
	 * Checkout\Fluent_Look counts the free shipping bar with it too.
	 *
	 * @param array $args FluentCart's quote (items and the cart).
	 * @return int
	 */
	public static function goods( $args ) {
		$goods = 0;

		foreach ( (array) ( $args['items'] ?? array() ) as $item ) {
			$goods += (int) ( $item['line_total'] ?? 0 );
		}

		$cart = $args['cart'] ?? null;

		return $goods + ( is_object( $cart ) ? (int) ( ( (array) $cart->checkout_data )['tax_data']['exclusive_tax_total'] ?? 0 ) : 0 );
	}

	/**
	 * The weight of the physical lines in kg; a cart without weights ships at the default weight, as on WooCommerce.
	 *
	 * @param array $args FluentCart's quote (items and the address).
	 * @return float
	 */
	private function kg( $args ) {
		$kg   = 0.0;
		$unit = Helper::shopConfig( 'weight_unit' );

		foreach ( (array) ( $args['items'] ?? array() ) as $item ) {
			if ( 'physical' === ( $item['fulfillment_type'] ?? '' ) ) {
				$info = (array) ( $item['other_info'] ?? array() );
				$kg  += Helper::convertWeight( (float) ( $info['weight'] ?? 0 ), $info['weight_unit'] ?? ( $unit ? $unit : 'kg' ), 'kg' ) * (float) ( $item['quantity'] ?? 1 );
			}
		}

		return (float) ( $kg > 0 ? $kg : apply_filters( 'nashenski_rate_default_weight', 1, $args, $this, $this->courier ) );
	}

	/**
	 * A rate of a delivery type at a price with VAT. FluentCart adds the VAT when the shop enters prices without
	 * it: then the rate goes without its 20%.
	 *
	 * @param string $type     Delivery type key.
	 * @param float  $price    Price with VAT.
	 * @param string $currency ISO code.
	 * @return array
	 */
	private function rate( $type, $price, $currency ) {
		$cents = Helper::toCent( $price );

		return array(
			'id'       => self::PREFIX . $this->courier . ':' . $type,
			'title'    => Delivery_Price::title( $this->courier, $type ),
			'cost'     => self::net_prices() ? $cents - (int) round( $cents * 20 / 120 ) : $cents,
			'currency' => $currency,
		);
	}
}
