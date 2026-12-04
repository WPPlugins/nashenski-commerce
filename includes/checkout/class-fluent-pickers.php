<?php
/**
 * The office and locker pickers at the FluentCart checkout.
 *
 * @package Nashenski
 */

namespace Nashenski\Checkout;

use Nashenski\Core\Cart;
use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;
use Nashenski\Pricing\Delivery_Price;
use Nashenski\Pricing\On_Request;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart's quote cannot carry an office (docs/plans/fluentcart.md, F3), so the office and locker rates
 * of Courier\Fluent_Carrier are priced by weight and the place is chosen after the rate: the same picker
 * as on WooCommerce (assets/js/pickers.js) opens under the chosen rate and writes the courier cookie;
 * Place Order is refused without a place, and the place is saved on the order with the meta names of the
 * WooCommerce delivery line, for the waybills (F3c).
 */
class Fluent_Pickers {
	/** A carrier rate that needs a place: courier and delivery type key of Delivery_Price::TYPES. */
	const RATE = '/^nashenski_([a-z]+):(office|locker)$/';

	/** Order meta: the picker's choice, and the delivery type it was made for (office, automat, locker, apm). */
	const PICKUP_META   = '_nashenski_pickup';
	const DELIVERY_META = '_nashenski_delivery';

	/** FluentCart 2.3's checkout script handle (AssetLoader::loadCheckoutAssets()). */
	const FLUENT_SCRIPT = 'fct-checkout';

	/**
	 * Hooks the picker into the FluentCart checkout. On a shop without WooCommerce the couriers' list
	 * requests start here too (Courier\Method_Loader starts them with WooCommerce).
	 */
	public static function start() {
		// After FluentCart's own footer enqueue (CartLoader, 10), before the footer scripts print (20).
		add_action( 'wp_footer', array( __CLASS__, 'enqueue' ), 15 );
		add_filter( 'fluent_cart/checkout/validate_data', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'fluent_cart/checkout/prepare_other_data', array( __CLASS__, 'save' ) );
		// Inside the form of the page, block and modal checkouts alike.
		add_action( 'fluent_cart/before_payment_methods', array( __CLASS__, 'store_country' ) );

		if ( \Nashenski\Store\Shops::has_woo() ) {
			return;
		}

		foreach ( Commerce::COURIERS as $courier ) {
			if ( 'yes' === Settings::get( 'modules', $courier ) ) {
				$lists = 'Nashenski\\Courier\\' . ucfirst( $courier ) . '\\Checkout';
				new $lists();
			}
		}

		// The town search of the picker (Pickers starts it with WooCommerce).
		add_action( 'wp_ajax_nashenski_search_towns', array( Pickers::class, 'search_towns' ) );
		add_action( 'wp_ajax_nopriv_nashenski_search_towns', array( Pickers::class, 'search_towns' ) );

		// Late, as on WooCommerce (Pickers): add-ons filter the couriers' own data first.
		// The same callback as WooCommerce's, so a shop with both stores localizes the list once.
		add_filter( 'nashenski_places_list', array( Pickers::class, 'localize_list' ), 99, 3 );
	}

	/**
	 * Action fluent_cart/before_payment_methods: with the country field off (a shop that sells in Bulgaria
	 * only) FluentCart lists the rates of the store country (CheckoutRenderer::shippingRateLocation()), but
	 * checks a chosen rate against the posted country (WebCheckoutHandler::normalizeCheckoutChangeData()).
	 * A guest posts none, so the choice was dropped: no price in the total and no picker. The store country
	 * goes in the form for each address without the field.
	 */
	public static function store_country() {
		$country = (string) ( new \FluentCart\Api\StoreSettings() )->get( 'store_country', '' );

		foreach ( array( 'billing', 'shipping' ) as $group ) {
			if ( '' !== $country && ! self::field_on( $group, 'country' ) ) {
				printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $group . '_country' ), esc_attr( $country ) );
			}
		}
	}

	/**
	 * Whether a field of FluentCart's checkout address is on (FluentCart > Settings > Checkout fields).
	 *
	 * @param string $group billing or shipping.
	 * @param string $key   Field key, for example address_1.
	 * @return bool
	 */
	public static function field_on( $group, $key ) {
		$fields = \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::getFieldsSettings();

		return 'yes' === ( $fields[ $group . '_address' ][ $key ]['enabled'] ?? '' );
	}

	/**
	 * The picker asks for the town when FluentCart's checkout has no town or region field, as on
	 * WooCommerce (Pickers::town_picker()): every courier needs both, Pigeon Express its region first.
	 * The towns come from Econt's public list, so only with Econt on.
	 *
	 * @return bool
	 */
	public static function town_picker() {
		return class_exists( \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::class )
			&& 'yes' === Settings::get( 'modules', 'econt' )
			&& ( ! self::field_on( 'billing', 'city' ) || ! self::field_on( 'billing', 'state' ) );
	}

	/**
	 * Courier and picker type of a rate that needs a place.
	 *
	 * @param mixed $rate_id FluentCart rate id, for example nashenski_econt:locker.
	 * @return array|null array( courier, type ), type as the picker names it; null for any other rate.
	 */
	public static function place_of( $rate_id ) {
		if ( ! is_string( $rate_id ) || ! preg_match( self::RATE, $rate_id, $match ) || ! isset( Delivery_Price::TYPES[ $match[1] ][ $match[2] ] ) ) {
			return null;
		}

		return array( $match[1], 'boxnow' === $match[1] ? 'apm' : Delivery_Price::TYPES[ $match[1] ][ $match[2] ] );
	}

	/**
	 * The customer's place for a courier and type, from the courier cookie the picker writes.
	 *
	 * @param string $courier Courier slug.
	 * @param string $type    Picker type (office, automat, locker, apm).
	 * @return array The cookie, or an empty array when no place of that type is chosen.
	 */
	public static function chosen( $courier, $type ) {
		$cookie = Cart::picker_cookie( 'nashenski_pickup_' . $courier );

		// A place kept for the other type (an office while the locker rate is chosen) does not count.
		if ( ! is_array( $cookie ) || ( 'boxnow' !== $courier && ( $cookie['type'] ?? '' ) !== $type ) ) {
			return array();
		}

		$key = 'boxnow' === $courier ? 'selectedApm' : ( 'locker' === $type ? 'selectedLocker' : 'selectedOffice' );

		return '' === trim( (string) ( $cookie[ $key ] ?? '' ) ) ? array() : $cookie;
	}

	/**
	 * Filter fluent_cart/checkout/validate_data: an office or locker rate needs its place, and a locker rate
	 * the cart does not fit (On_Request::LOCKER) is refused, as on WooCommerce.
	 *
	 * @param mixed $errors Errors by field.
	 * @param array $args   data (the posted form, the rate id already checked by FluentCart) and cart.
	 * @return array
	 */
	public static function validate( $errors, $args ) {
		$errors = is_array( $errors ) ? $errors : array();
		$cart   = $args['cart'] ?? null;

		if ( is_object( $cart ) && method_exists( $cart, 'requireShipping' ) && ! $cart->requireShipping() ) {
			return $errors;
		}

		$place = self::place_of( $args['data']['fc_selected_shipping_method'] ?? '' );

		$data = (array) ( $args['data'] ?? array() );
		$rate = (string) ( $data['fc_selected_shipping_method'] ?? '' );

		if ( $place && str_ends_with( $rate, ':locker' ) && ( On_Request::LOCKER === ( self::chosen_rate( $data, $cart )[ On_Request::META ] ?? '' ) || self::boxnow_cod_too_big( $rate, $data, $cart ) ) ) {
			// The cart does not fit the courier's parcel lockers (Courier\Fluent_Carrier), or BOX NOW cannot collect its cash: no locker to pick.
			$errors['shipping_method']['nashenski_place'] = esc_html( On_Request::text( On_Request::LOCKER ) );
		} elseif ( $place && ! self::chosen( ...$place ) ) {
			// FluentCart prints the message as HTML.
			$errors['shipping_method']['nashenski_place'] = esc_html( self::missing_text( ...$place ) );
		} elseif ( preg_match( '/^nashenski_[a-z]+:address$/', $rate ) && ! self::field_on( 'billing', 'address_1' )
			&& '' === trim( (string) ( $data['billing_address_1'] ?? '' ) . (string) ( $data['shipping_address_1'] ?? '' ) ) ) {
			// No street field at checkout: the street comes from the picker under the rate (pickers-fluent.js).
			$errors['shipping_method']['nashenski_place'] = esc_html( __( 'Choose a street for the delivery.', 'nashenski-commerce' ) );
		}

		return $errors;
	}

	/**
	 * Whether a BOX NOW locker is chosen with cash on delivery for a cart that needs more than one locker box:
	 * BOX NOW collects cash for one parcel only (Boxnow\Rates makes it a LOCKER rate on WooCommerce; FluentCart
	 * quotes before the payment method, so it is checked here).
	 *
	 * @param string $rate Rate id.
	 * @param array  $data The checkout form (_fct_pay_method).
	 * @param mixed  $cart FluentCart's cart.
	 * @return bool
	 */
	private static function boxnow_cod_too_big( $rate, $data, $cart ) {
		return 'nashenski_boxnow:locker' === $rate && \Nashenski\Courier\Fluent_Fee::COD === ( $data['_fct_pay_method'] ?? '' ) && is_object( $cart )
			&& \Nashenski\Courier\Boxnow\Checkout::needs_many_boxes( \Nashenski\Store\Fluent_Line::package( (array) $cart->cart_data ) );
	}

	/**
	 * Action fluent_cart/checkout/prepare_other_data: the place on the new order.
	 *
	 * @param array $data order, request_data (the posted form) and more.
	 */
	public static function save( $data ) {
		$order = $data['order'] ?? null;
		$place = self::place_of( $data['request_data']['fc_selected_shipping_method'] ?? '' );
		$found = $place ? self::chosen( ...$place ) : array();

		if ( $found && is_object( $order ) && method_exists( $order, 'updateMeta' ) ) {
			$order->updateMeta( self::PICKUP_META, $found );
			$order->updateMeta( self::DELIVERY_META, $place[1] );
		}

		self::save_on_request( $data );
	}

	/**
	 * A delivery price to be agreed (or the shop's own price of a parcel the price list could not price) on
	 * the new order, as the WooCommerce delivery line keeps it: the reason as order meta On_Request::META
	 * (Store\Fluent_Order's delivery line reads it, so On_Request::in_order() holds the automatic waybill
	 * back) and the WooCommerce note in the activity log.
	 *
	 * @param array $data order, cart, validated_data and more (fluent_cart/checkout/prepare_other_data).
	 */
	private static function save_on_request( $data ) {
		$order = $data['order'] ?? null;

		if ( ! is_object( $order ) || ! method_exists( $order, 'updateMeta' ) ) {
			return;
		}

		$rate  = (array) self::chosen_rate( (array) ( $data['validated_data'] ?? $data['request_data'] ?? array() ), $data['cart'] ?? null );
		$note  = Pickers::on_request_note( (string) ( $rate[ On_Request::META ] ?? '' ), (string) ( $rate['title'] ?? '' ) );
		$asked = '' === $note ? '' : (string) $rate[ On_Request::META ];
		// A retry after a failed payment reuses the order (createDraftOrder( $prev_order )): what it holds now is this checkout's.
		$saved = method_exists( $order, 'getMeta' ) ? (string) $order->getMeta( On_Request::META, '' ) : '';

		if ( $asked === $saved ) {
			return;
		}

		if ( '' === $asked ) {
			$order->deleteMeta( On_Request::META );
			return;
		}

		$order->updateMeta( On_Request::META, $asked );

		if ( method_exists( $order, 'addLog' ) ) {
			$order->addLog( 'Nashenski Commerce', $note );
		}
	}

	/**
	 * The checkout's chosen rate of our carriers as FluentCart priced it for the cart (our
	 * carrier's own quote, never the form), found as FluentCart's checkout finds it (CheckoutApi's
	 * shippingDestination() and resolveShippingRate(), both protected, so read the same way here). FluentCart
	 * keeps each rate of the request, so this asks no courier again.
	 *
	 * @param array $data The checkout form, as FluentCart checked it.
	 * @param mixed $cart FluentCart's cart.
	 * @return array|null The rate (On_Request::META holds the reason of a price to be agreed), null for none.
	 */
	private static function chosen_rate( $data, $cart ) {
		$id      = (string) ( $data['fc_selected_shipping_method'] ?? '' );
		$address = 'yes' === ( $data['ship_to_different'] ?? 'no' ) ? 'shipping_' : 'billing_';

		if ( 0 !== strpos( $id, 'nashenski_' ) || ! is_object( $cart ) || ! method_exists( \FluentCart\App\Helpers\AddressHelper::class, 'resolveSelectedRate' ) ) {
			return null;
		}

		return \FluentCart\App\Helpers\AddressHelper::resolveSelectedRate(
			$data[ $address . 'country' ] ?? '',
			$data[ $address . 'state' ] ?? '',
			(array) $cart->cart_data,
			$id,
			array(
				'postcode'  => (string) ( $data[ $address . 'postcode' ] ?? '' ),
				'city'      => (string) ( $data[ $address . 'city' ] ?? '' ),
				'form_data' => $data,
			) + \FluentCart\App\Helpers\AddressHelper::quoteContact( $data )
		);
	}

	/**
	 * What the customer reads when the place is missing.
	 *
	 * @param string $courier Courier slug.
	 * @param string $type    Picker type.
	 * @return string
	 */
	public static function missing_text( $courier, $type ) {
		$office = 'office' === $type;

		switch ( $courier ) {
			case 'econt':
				return $office ? __( 'Choose the Econt office for your parcel.', 'nashenski-commerce' ) : __( 'Choose the Econt locker for your parcel.', 'nashenski-commerce' );
			case 'speedy':
				return $office ? __( 'Choose the Speedy office for your parcel.', 'nashenski-commerce' ) : __( 'Choose the Speedy locker for your parcel.', 'nashenski-commerce' );
			case 'pigeon':
				return $office ? __( 'Choose the Pigeon Express office for your parcel.', 'nashenski-commerce' ) : __( 'Choose the Pigeon Express locker for your parcel.', 'nashenski-commerce' );
			default:
				return __( 'Choose the BOX NOW locker for your parcel.', 'nashenski-commerce' );
		}
	}

	/**
	 * The signed-in customer's saved addresses by id. FluentCart shows a chosen saved address as a card
	 * whose form carries only its id, so the picker reads the town from here.
	 *
	 * @return array id => name, phone, city, state, postcode, country.
	 */
	public static function saved_addresses() {
		$customer = class_exists( '\FluentCart\Api\Resource\CustomerResource' ) ? \FluentCart\Api\Resource\CustomerResource::getCurrentCustomer() : null;

		if ( ! $customer ) {
			return array();
		}

		$found = array();
		$keys  = array( 'name', 'phone', 'city', 'state', 'postcode', 'country' );

		foreach ( \FluentCart\App\Models\CustomerAddresses::query()->where( 'customer_id', $customer->id )->where( 'status', 'active' )->get() as $address ) {
			$found[ (string) $address->id ] = array_map( fn( $key ) => (string) $address->{$key}, array_combine( $keys, $keys ) );
		}

		return $found;
	}

	/**
	 * Action wp_footer: the picker styles and scripts wherever FluentCart loads its checkout script (the
	 * checkout page, its block, and the page its modal checkout opens in a frame).
	 */
	public static function enqueue() {
		if ( ! wp_script_is( self::FLUENT_SCRIPT ) ) {
			return;
		}

		$url = nashenski()->base_url() . 'assets/';
		$dir = nashenski()->base_path() . 'assets/';
		$ver = fn( $file ) => Commerce::RELEASE . '-' . filemtime( $dir . $file );

		wp_enqueue_style( 'nashenski-checkout', $url . 'css/checkout.css', array(), $ver( 'css/checkout.css' ) );
		wp_add_inline_style( 'nashenski-checkout', wp_strip_all_tags( Appearance::css() ) );
		wp_enqueue_script( 'nashenski-pickers', $url . 'js/pickers.js', array( 'wp-element' ), $ver( 'js/pickers.js' ), true );
		wp_localize_script(
			'nashenski-pickers',
			'nashenskiPickers',
			array_merge(
				Pickers::list_config(),
				array(
					'townPicker' => self::town_picker(),
					'addresses'  => self::saved_addresses(),
					'logos'      => Courier_Logos::for_checkout(),
				)
			)
		);
		wp_enqueue_script( 'nashenski-pickers-fluent', $url . 'js/pickers-fluent.js', array( 'nashenski-pickers' ), $ver( 'js/pickers-fluent.js' ), true );
	}
}
