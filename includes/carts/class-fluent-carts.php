<?php
/**
 * Abandoned carts on FluentCart.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Carts;

use FluentCart\Api\Cookie\Cookie;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Models\Cart;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart's side of Tracker (docs/plans/fluentcart.md, F5). FluentCart keeps its carts in fct_carts;
 * on its cart hooks the cart is read from its Cart model and copied into the plugin's carts table under the
 * key "fct:" and the cart hash, so the list, the reminder schedule, unsubscribe, the privacy exporter and
 * eraser and the clean-up are the WooCommerce ones. Nothing is written to FluentCart's tables.
 *
 * A cart is kept once it has an email (typed at checkout, or the account's). Reminders go out with
 * wp_mail and the same texts as the WooCommerce email (its saved subject, heading and body when
 * WooCommerce is active too); the resume link opens the same FluentCart cart in its checkout.
 */
class Fluent_Carts {

	/** Session key prefix of a FluentCart cart in the carts table. */
	const KEY = 'fct:';

	/**
	 * Hooks FluentCart's cart, checkout and order events.
	 */
	public static function start() {
		if ( ! Tracker::enabled() ) {
			return;
		}

		add_action( 'fluent_cart/cart/cart_data_items_updated', array( __CLASS__, 'items_changed' ) );
		add_filter( 'fluent_cart/checkout/before_patch_checkout_data', array( __CLASS__, 'contact' ), 10, 2 );
		add_action( 'fluent_cart/order_created', array( __CLASS__, 'ordered' ) );
		// Cash on delivery completes the cart without this action, so order_created above is the one that counts.
		add_action( 'fluent_cart/cart_completed', array( __CLASS__, 'ordered' ) );
	}

	/**
	 * Whether the cart can be tracked: a FluentCart cart with a hash and no order yet.
	 *
	 * @param mixed $cart Cart.
	 * @return bool
	 */
	private static function open( $cart ) {
		return is_object( $cart ) && ! empty( $cart->cart_hash ) && empty( $cart->order_id ) && 'completed' !== ( $cart->stage ?? '' );
	}

	/**
	 * Action fluent_cart/cart/cart_data_items_updated: the items changed. A kept cart gets the new items;
	 * a cart that now has an email is kept; an emptied cart stops being tracked.
	 *
	 * @param mixed $data Event data: cart, scope.
	 */
	public static function items_changed( $data ) {
		$cart = ( (array) $data )['cart'] ?? null;

		if ( ! self::open( $cart ) ) {
			return;
		}

		$key = self::KEY . $cart->cart_hash;

		if ( empty( $cart->cart_data ) ) {
			if ( Tracker::session_row( $key ) ) {
				Tracker::close_open( $key, 'emptied' );
			}

			return;
		}

		$email  = sanitize_email( (string) $cart->email );
		$fields = self::cart_fields( $cart );

		if ( is_email( $email ) ) {
			$fields += array(
				'email'      => $email,
				'first_name' => sanitize_text_field( (string) $cart->first_name ),
			);
		}

		Tracker::record( $key, $fields, (bool) is_email( $email ) );
	}

	/**
	 * Filter fluent_cart/checkout/before_patch_checkout_data: the shopper typed at checkout. The email,
	 * first name and phone are kept, with the cart.
	 *
	 * @param mixed $fill Data FluentCart is about to save (checkout_data holds the merged form).
	 * @param mixed $args cart, prev_data, changes, all_data.
	 * @return mixed The data, unchanged.
	 */
	public static function contact( $fill, $args = array() ) {
		$cart = ( (array) $args )['cart'] ?? null;
		$form = ( (array) ( ( (array) $fill )['checkout_data'] ?? array() ) )['form_data'] ?? array();
		$form = is_array( $form ) ? $form : array();

		if ( ! self::open( $cart ) || empty( $cart->cart_data ) ) {
			return $fill;
		}

		$email = sanitize_email( (string) ( $form['billing_email'] ?? '' ) );

		if ( ! is_email( $email ) ) {
			return $fill;
		}

		$name = (string) ( $form['billing_first_name'] ?? '' );

		if ( '' === trim( $name ) ) {
			$name = (string) strtok( (string) ( $form['billing_full_name'] ?? '' ), ' ' );
		}

		Tracker::record(
			self::KEY . $cart->cart_hash,
			self::cart_fields( $cart ) + array(
				'email'      => $email,
				'first_name' => sanitize_text_field( $name ),
				'phone'      => sanitize_text_field( (string) ( $form['billing_phone'] ?? '' ) ),
				'step'       => 'checkout',
			),
			true
		);

		return $fill;
	}

	/**
	 * Actions fluent_cart/order_created and fluent_cart/cart_completed: an order was placed from the cart.
	 *
	 * @param mixed $data Event data: order, and cart for cart_completed.
	 */
	public static function ordered( $data ) {
		$data = (array) $data;
		$cart = $data['cart'] ?? null;

		// order_created has the order only; FluentCart wrote its id on the cart before the event.
		if ( ! is_object( $cart ) && isset( $data['order']->id ) && class_exists( Cart::class ) ) {
			$cart = Cart::query()->where( 'order_id', (int) $data['order']->id )->first();
		}

		if ( is_object( $cart ) && ! empty( $cart->cart_hash ) ) {
			Tracker::close_open( self::KEY . $cart->cart_hash, 'recovered' );
		}
	}

	/**
	 * The cart columns of a FluentCart cart: its items, the checkout total and the currency.
	 *
	 * @param object $cart FluentCart cart.
	 * @return array
	 */
	public static function cart_fields( $cart ) {
		$items = array();

		foreach ( (array) $cart->cart_data as $item ) {
			$product = trim( (string) ( $item['post_title'] ?? '' ) );
			$variant = trim( (string) ( $item['title'] ?? '' ) );
			$items[] = array(
				'name'         => '' === $product ? $variant : ( '' === $variant || $variant === $product ? $product : $product . ' - ' . $variant ),
				'quantity'     => max( 1, (int) ( $item['quantity'] ?? 1 ) ),
				'total'        => ( (float) ( $item['subtotal'] ?? 0 ) - (float) ( $item['discount_total'] ?? 0 ) ) / 100,
				'url'          => (string) ( $item['view_url'] ?? '' ),
				'product_id'   => (int) ( $item['post_id'] ?? 0 ),
				'variation_id' => (int) ( $item['object_id'] ?? 0 ),
			);
		}

		return array(
			'cart'          => wp_json_encode( $items ),
			// What the checkout shows (FluentCart cents): the delivery counts when the shop collects it, not when the customer pays the courier (Courier\Fluent_Fee) or none is chosen yet.
			'cart_total'    => ( is_callable( array( $cart, 'getEstimatedTotal' ) ) ? (int) $cart->getEstimatedTotal() : \Nashenski\Checkout\Fluent_Minimum_Order::goods( $cart ) ) / 100,
			'currency'      => class_exists( \FluentCart\Api\CurrencySettings::class ) ? (string) \FluentCart\Api\CurrencySettings::get( 'currency' ) : '',
			'fluent_cart'   => (string) $cart->cart_hash,
			'last_activity' => current_time( 'mysql', true ),
		);
	}

	/**
	 * Sends one reminder with wp_mail. The texts are the WooCommerce email's when WooCommerce is active
	 * and they were saved (one text for both shops), else the defaults; turning that email off stops
	 * these too.
	 *
	 * @param object $row  Cart row.
	 * @param array  $data Placeholder values (Tracker::email_data()).
	 * @return bool Whether wp_mail took it.
	 */
	public static function send( $row, $data ) {
		$texts = Tracker::reminder_texts();
		// The settings of the WooCommerce email Tracker::EMAIL_ID.
		$saved = get_option( 'woocommerce_nashenski_abandoned_cart_settings', array() );
		$saved = is_array( $saved ) ? $saved : array();

		if ( 'no' === ( $saved['enabled'] ?? 'yes' ) || ! is_email( $row->email ) ) {
			return false;
		}

		foreach ( array_keys( $texts ) as $part ) {
			if ( '' !== trim( (string) ( $saved[ $part ] ?? '' ) ) ) {
				$texts[ $part ] = (string) $saved[ $part ];
			}
		}

		$fill = array( '{site_title}' => (string) get_bloginfo( 'name' ) );

		foreach ( array( 'name', 'items', 'cart_total', 'coupon', 'coupon_line', 'resume_link', 'unsubscribe_link' ) as $key ) {
			$fill[ '{' . $key . '}' ] = (string) ( $data[ $key ] ?? '' );
		}

		$subject = html_entity_decode( wp_strip_all_tags( strtr( $texts['subject'], $fill ) ), ENT_QUOTES, 'UTF-8' );
		$heading = strtr( $texts['heading'], $fill );

		// As Reminder_Mail::get_message_html(): web addresses become links before the shopper's name is filled in.
		$name           = $fill['{name}'];
		$fill['{name}'] = '{name}';
		$message        = str_replace( '{name}', esc_html( $name ), make_clickable( wptexturize( strtr( $texts['message'], $fill ) ) ) );
		$body           = '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#f6f7f7;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#1d2327;font-size:15px;line-height:1.5">'
			. '<div style="max-width:600px;margin:0 auto;background:#fff;padding:24px;border-radius:6px">'
			. '<h1 style="font-size:20px;margin:0 0 16px">' . esc_html( $heading ) . '</h1>'
			. wp_kses_post( wpautop( $message ) )
			. '</div></body></html>';

		return (bool) wp_mail( $row->email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * Where the resume link of a FluentCart cart goes: FluentCart's checkout with that cart, else (the
	 * cart was ordered, emptied or deleted) the shop page.
	 *
	 * @param object $row Cart row.
	 * @return string
	 */
	public static function resume_url( $row ) {
		$store = new StoreSettings();
		$hash  = (string) $row->fluent_cart;
		$cart  = '' !== $hash ? Cart::query()->where( 'cart_hash', $hash )->where( 'stage', '!=', 'completed' )->first() : null;

		if ( ! $cart || empty( $cart->cart_data ) || ! empty( $cart->order_id ) ) {
			$shop = (string) $store->getShopPage();

			return '' !== $shop ? $shop : home_url( '/' );
		}

		$checkout = (string) $store->getCheckoutPage();
		$checkout = '' !== $checkout ? $checkout : home_url( '/' );

		// The device's basket is found by FluentCart's cookie; a checkout-link cart by the hash in the address.
		if ( 'global' === ( $cart->cart_group ?? 'global' ) ) {
			Cookie::setCartHash( $hash );

			return $checkout;
		}

		return add_query_arg( 'fct_cart_hash', rawurlencode( $hash ), $checkout );
	}
}
