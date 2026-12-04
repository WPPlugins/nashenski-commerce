<?php
/**
 * Cash on delivery per courier and "customer pays the courier" at the FluentCart checkout.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use FluentCart\App\Helpers\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart's side of Courier\Fee (docs/plans/fluentcart-f3d.md). FluentCart has one cash method,
 * offline_payment. With it and a courier whose "Customer pays the courier on cash on delivery" is on, the
 * delivery leaves the cart total, the order total and its tax, and the summary says what is paid to the
 * courier; the order keeps the decision in its meta, where Store\Fluent_Order's delivery line reads it.
 * A courier with "Cash on delivery" off takes the cash method away while its rate is chosen.
 */
class Fluent_Fee {
	/** FluentCart's cash on delivery method. */
	const COD = 'offline_payment';

	/**
	 * The payment lists built in this request (listed()): cart => its data's hash and the list.
	 *
	 * @var \WeakMap|null
	 */
	private static $lists = null;

	/**
	 * Hooks FluentCart's checkout.
	 */
	public static function start() {
		add_filter( 'fluent_cart/cart/shipping_total', array( __CLASS__, 'shipping_total' ), 99, 2 );
		add_filter( 'fluent_cart/checkout/order_shipping_charge', array( __CLASS__, 'shipping_total' ), 99, 2 );
		add_filter( 'fluent_cart/checkout_active_payment_methods', array( __CLASS__, 'payment_methods' ), 10, 2 );
		add_action( 'fluent_cart/checkout/before_summary_total', array( __CLASS__, 'summary_line' ) );
		add_action( 'fluent_cart/checkout/prepare_other_data', array( __CLASS__, 'keep' ) );
	}

	/**
	 * The courier slug of the cart's chosen rate when it is one of ours, else ''.
	 *
	 * @param mixed $cart FluentCart cart.
	 * @return string
	 */
	private static function courier( $cart ) {
		$rate = is_object( $cart ) ? (string) ( ( (array) $cart->checkout_data )['shipping_data']['shipping_method_id'] ?? '' ) : '';

		if ( ! preg_match( '/^' . Fluent_Carrier::PREFIX . '([a-z]+):/', $rate, $found ) ) {
			return '';
		}

		return in_array( $found[1], \Nashenski\Core\Commerce::COURIERS, true ) ? $found[1] : '';
	}

	/**
	 * Who collects the delivery of a cart: "customer" when the customer pays cash on delivery, the courier
	 * can charge the customer and its switch is on, the delivery costs something (free delivery is the
	 * shop's) and so do the goods, and the vouchers do not pay the goods and the delivery in full (then the
	 * delivery stays in the total, the vouchers pay it, and nothing is collected at the door); "shop" for our
	 * other rates; '' for a rate not ours. The cash method counts only while the payment list still offers it: a
	 * method the shopper clicked earlier is gone from the list once a phone check takes it away, and Place Order
	 * then takes the one checked in the list (see payment()).
	 *
	 * @param mixed $cart FluentCart cart.
	 * @return string
	 */
	public static function payer( $cart ) {
		$courier = self::courier( $cart );

		if ( '' === $courier ) {
			return '';
		}

		$goods = array_sum( array_map( fn( $item ) => (int) ( $item['line_total'] ?? 0 ), (array) $cart->cart_data ) );

		// Abroad the sender pays the courier (as on WooCommerce), so the delivery stays in the total. The payment
		// is read last: it builds the payment list, which the tests before it spare for most carts.
		$customer = $goods > 0 && self::charge( $cart ) > 0 && Fluent_Carrier::charges_customer( $courier ) && ! self::abroad( $cart )
			&& Fluent_Carrier::on( $courier, 'customer_pays' ) && ! self::vouchers_pay( $cart, $goods + self::charge( $cart ) )
			&& self::COD === self::payment( $cart );

		return $customer ? 'customer' : 'shop';
	}

	/**
	 * The method the order is paid with: the one the cart saved (a click, or the form's) while the payment list still
	 * offers it, else the one the list checks. A saved method the list no longer holds (a phone check or another
	 * filter took it away) is void: the checkout script then checks the first method of the list without saving it,
	 * and Place Order posts that one.
	 *
	 * @param object $cart FluentCart cart.
	 * @return string
	 */
	private static function payment( $cart ) {
		$data  = (array) $cart->checkout_data;
		$saved = (string) ( empty( $data['payment_method'] ) ? ( $data['form_data']['_fct_pay_method'] ?? '' ) : $data['payment_method'] );

		$methods = self::listed( $cart );

		// No list to ask (FluentCart's API missing, or this is asked while the list is being built): the saved method stands.
		// shortcut: when FluentCart first works out the fees while the list is built (carts with coupons), this inner answer is the saved method, so the fee it caches can differ from the outer answer (a saved card a phone check hides, cash first in the list); upgrade by working the list out before the fees when a fee plugin reads the delivery total.
		if ( null === $methods ) {
			return $saved;
		}

		if ( '' !== $saved && self::offers( $methods, $saved ) ) {
			return $saved;
		}

		return self::preselected( $cart, $methods );
	}

	/**
	 * The payment list as FluentCart's checkout draws it, every plugin's filter applied (ours take cash away for a
	 * reported phone, a courier without cash on delivery and an address abroad). A filter may ask the payer again
	 * (Fluent_Phone_Checks::free() reads the cart's fees, which read the delivery total): that inner question gets
	 * null, so the saved method stands for it and nothing loops. The list is kept per cart object for the request
	 * and built again when the cart's data changes, because payer() is asked many times per page.
	 *
	 * @param object $cart FluentCart cart.
	 * @return array|null Method objects; null with no FluentCart payment API, or when called from inside the list.
	 */
	private static function listed( $cart ) {
		static $building = false;

		if ( $building || ! class_exists( \FluentCart\Api\PaymentMethods::class ) ) {
			return null;
		}

		self::$lists ??= new \WeakMap();
		$key           = md5( (string) wp_json_encode( array( $cart->checkout_data, $cart->cart_data, $cart->coupons ?? null ) ) );
		$kept          = isset( self::$lists[ $cart ] ) ? self::$lists[ $cart ] : array();

		if ( ( $kept['key'] ?? '' ) === $key ) {
			return $kept['methods'];
		}

		$building = true;

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- FluentCart's own filter, applied as its checkout applies it.
			$methods = apply_filters( 'fluent_cart/checkout_active_payment_methods', \FluentCart\Api\PaymentMethods::getActiveMethodInstance( $cart ), array( 'cart' => $cart ) );
		} finally {
			$building = false;
		}

		$methods              = is_array( $methods ) ? $methods : array();
		self::$lists[ $cart ] = array(
			'key'     => $key,
			'methods' => $methods,
		);

		return $methods;
	}

	/**
	 * Whether a payment list offers a method, by its slug or its route (the value the checkout saves).
	 *
	 * @param array  $methods Method objects.
	 * @param string $slug    The method.
	 * @return bool
	 */
	private static function offers( $methods, $slug ) {
		foreach ( $methods as $method ) {
			if ( is_object( $method ) && method_exists( $method, 'getMeta' ) && in_array( $slug, array( (string) $method->getMeta( 'slug' ), (string) $method->getMeta( 'route' ) ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the vouchers of the cart pay an amount in full: then the cash method posted for a zero total
	 * (Fluent_Voucher::pay_method()) is no cash on delivery, and the courier has nothing to collect.
	 * Fluent_Voucher::would_pay() reads the vouchers only, never the payer, so this cannot loop.
	 * shortcut: the amount is goods and delivery as saved, without VAT, while the vouchers pay the total with VAT; on a shop that adds VAT to its prices a voucher that covers exactly the net amount leaves the VAT to pay online, as it does with the delivery in the total; when that matters add the cart's tax.
	 *
	 * @param object $cart  FluentCart cart.
	 * @param int    $cents Amount, in cents.
	 * @return bool
	 */
	private static function vouchers_pay( $cart, $cents ) {
		return ! empty( $cart->coupons ) && (int) round( array_sum( \Nashenski\Coupons\Fluent_Voucher::would_pay( $cart, $cents ) ) * 100 ) >= $cents;
	}

	/**
	 * The payment method FluentCart shows checked before the shopper picks one (the first one offered,
	 * CheckoutRenderer::renderPaymentMethods()): the cart stores none until a click, and Place Order posts it.
	 *
	 * @param object $cart    FluentCart cart.
	 * @param array  $methods The payment list (listed()).
	 * @return string
	 */
	private static function preselected( $cart, $methods ) {
		$first = reset( $methods );
		$route = is_object( $first ) && method_exists( $first, 'getMeta' ) ? (string) $first->getMeta( 'route' ) : '';

		$context = array(
			'cart'            => $cart,
			'payment_methods' => $methods,
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- FluentCart's own filter, applied as its checkout applies it.
		return (string) apply_filters( 'fluent_cart/checkout/selected_payment_method', $route, $context );
	}

	/**
	 * The delivery price FluentCart stored for the cart's rate, in cents.
	 *
	 * @param object $cart FluentCart cart.
	 * @return int
	 */
	private static function charge( $cart ) {
		return (int) ( ( (array) $cart->checkout_data )['shipping_data']['shipping_charge'] ?? 0 );
	}

	/**
	 * What the customer pays the courier, with VAT, in cents: the rate is without its VAT when the shop
	 * enters prices without VAT (Fluent_Carrier::getRates()).
	 *
	 * @param object $cart FluentCart cart.
	 * @return int
	 */
	public static function fee( $cart ) {
		$charge = self::charge( $cart );

		return Fluent_Carrier::net_prices() ? $charge + (int) round( $charge * 0.2 ) : $charge;
	}

	/**
	 * Filters fluent_cart/cart/shipping_total and fluent_cart/checkout/order_shipping_charge: nothing for
	 * a delivery the customer pays the courier, so it is in no total and no tax.
	 *
	 * @param mixed $cents Delivery price in cents.
	 * @param mixed $data  cart.
	 * @return mixed
	 */
	public static function shipping_total( $cents, $data = array() ) {
		return 'customer' === self::payer( ( (array) $data )['cart'] ?? null ) ? 0 : $cents;
	}

	/**
	 * Filter fluent_cart/checkout_active_payment_methods: no cash on delivery while the rate of a courier
	 * with "Cash on delivery" off is chosen, nor with any of our rates to an address abroad (owner
	 * 2026-11-27). FluentCart applies it to the list and to Place Order.
	 *
	 * @param mixed $methods Payment method objects.
	 * @param mixed $data    cart.
	 * @return mixed
	 */
	public static function payment_methods( $methods, $data = array() ) {
		$cart    = ( (array) $data )['cart'] ?? null;
		$courier = self::courier( $cart );

		if ( '' === $courier || ! is_array( $methods ) || ( Fluent_Carrier::on( $courier, 'cod' ) && ! self::abroad( $cart ) ) ) {
			return $methods;
		}

		return array_filter( $methods, fn( $method ) => ! is_object( $method ) || ! method_exists( $method, 'getMeta' ) || self::COD !== $method->getMeta( 'slug' ) );
	}

	/**
	 * Whether a cart ships outside Bulgaria (FluentCart's Cart::getShippingAddress()); no country yet is Bulgaria.
	 *
	 * @param mixed $cart FluentCart cart.
	 * @return bool
	 */
	private static function abroad( $cart ) {
		$address = is_object( $cart ) && method_exists( $cart, 'getShippingAddress' ) ? (array) $cart->getShippingAddress() : array();

		return ! in_array( strtoupper( (string) ( $address['country'] ?? '' ) ), array( '', 'BG' ), true );
	}

	/**
	 * "6,50 €, paid to the courier on delivery, not included in the total" for a cart the customer pays
	 * the courier for, else ''.
	 *
	 * @param mixed $cart FluentCart cart.
	 * @return string
	 */
	private static function text( $cart ) {
		if ( 'customer' !== self::payer( $cart ) ) {
			return '';
		}

		// FluentCart writes some currency signs as HTML entities ("&#036;"); the text is escaped where it is printed.
		/* translators: %s: delivery price, for example 6,50 € */
		return sprintf( __( '%s, paid to the courier on delivery, not included in the total', 'nashenski-commerce' ), html_entity_decode( Helper::toDecimal( self::fee( $cart ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Action fluent_cart/checkout/before_summary_total: the delivery paid to the courier, in the summary
	 * FluentCart draws again when the payment method changes.
	 *
	 * @param mixed $data cart.
	 */
	public static function summary_line( $data ) {
		$text = self::text( ( (array) $data )['cart'] ?? null );

		if ( '' !== $text ) {
			printf( '<li class="nashenski-courier-fee"><span class="fct_summary_label">%1$s</span><span class="fct_summary_value">%2$s</span></li>', esc_html__( 'Delivery', 'nashenski-commerce' ), esc_html( $text ) );
		}
	}

	/**
	 * Action fluent_cart/checkout/prepare_other_data: who collects the delivery of an order with our
	 * carrier, and the fee the customer pays the courier, in the order meta; a customer-pays order also
	 * gets the text in its activity log.
	 *
	 * @param mixed $data cart and order.
	 */
	public static function keep( $data ) {
		$cart  = ( (array) $data )['cart'] ?? null;
		$order = ( (array) $data )['order'] ?? null;
		$payer = self::payer( $cart );

		if ( '' === $payer || ! is_object( $order ) || ! method_exists( $order, 'updateMeta' ) ) {
			return;
		}

		$order->updateMeta( Fee::PAYER_META, $payer );

		if ( 'customer' === $payer ) {
			$order->updateMeta( Fee::FEE_META, \Nashenski\Store\Shop::decimal( self::fee( $cart ) / 100 ) );
			$order->updateMeta( Fee::CURRENCY_META, (string) $order->currency );
			$order->addLog( 'Nashenski Commerce', __( 'Delivery', 'nashenski-commerce' ) . ': ' . self::text( $cart ) );
		}
	}
}
