<?php
/**
 * Turns on the couriers: their methods, checkout lists and checkout checks.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier;

use Nashenski\Checkout\Pickers;
use Nashenski\Pricing\On_Request;

defined( 'ABSPATH' ) || exit;

/**
 * For each courier turned on (setting "apis/enable_<courier>"): its cron and admin classes, its
 * checkout list classes and its shipping method. With any courier on, three checkout checks: the
 * order review keeps the posted address in the session, the price the customer saw must still be
 * the price, and the payment method must be the one the price was made for (cash on delivery and
 * "who pays the courier" change the price).
 */
class Method_Loader {

	/**
	 * Courier => array( 0.21 class folder, 0.21 checkout list classes, 0.21 settings group of
	 * "Generate label after checkout", priority that saves the waybill draft on the new order ).
	 * Only the keys, the folder (other classes build a class name from it) and the priority are
	 * read: each courier keeps its checkout lists in its one Checkout class.
	 */
	const COURIERS = array(
		'econt'  => array( 'Econt', array( 'Address', 'Office', 'APSBoxes' ), 'econt', 200 ),
		'speedy' => array( 'Speedy', array( 'Address', 'Office' ), 'speedy', 200 ),
		'boxnow' => array( 'BoxNow', array( 'Apm' ), 'boxnow_send_from', 200 ),
		'pigeon' => array( 'Pigeon', array( 'Address', 'Office', 'Locker', 'APSBoxes', 'PackageBoxes' ), 'pigeon', 200 ),
	);

	/**
	 * The address fields the order review keeps, for billing and shipping.
	 */
	private const ADDRESS = array( 'country', 'state', 'postcode', 'city', 'address_1', 'address_2' );

	/**
	 * The short names WooCommerce's order review also posts for them (shipping ones start "s_").
	 */
	private const SHORT = array( 'country', 'state', 'postcode', 'city', 'address', 'address_2' );

	/**
	 * Package key => the courier price the customer saw on the classic checkout (null while the
	 * rate still asked for the delivery details). Lives for one request.
	 *
	 * @var array
	 */
	private static $shown = array();

	/**
	 * Courier => admin class, for the couriers that make the waybill when the order is placed.
	 *
	 * @var string[]
	 */
	private static $label_after_checkout = array();

	/**
	 * Registers the couriers turned on and, with any on, the checkout checks.
	 */
	public function __construct() {
		foreach ( self::COURIERS as $courier => $parts ) {
			if ( 'yes' === \Nashenski\Core\Settings::get( 'modules', $courier ) ) {
				self::register_courier( $courier, ...$parts );
			}
		}

		if ( ! \Nashenski\Core\Settings::any_courier() ) {
			return;
		}

		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'on_review_refresh' ), 0 );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( __CLASS__, 'keep_rate_taxes' ), 10, 2 );
		// Array callbacks of this class, so the block checkout runs the two checks too (Block_Checkout).
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_cod_choice' ), 1, 2 );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'remember_shown_prices' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_shown_prices' ), 2, 2 );
		// The label lock (Waybills::send_once()) reads how each courier request ended.
		add_action( 'http_api_debug', array( Waybills::class, 'hear' ) );
		add_action( 'wp_ajax_nashenski_waybill_checked', array( Waybills::class, 'confirm_checked' ) );
		add_action( 'pre_get_posts', array( Default_Weight::class, 'filter_products' ) );
	}

	/**
	 * Classic checkout, before validation: remembers the courier price shown for each package.
	 */
	public static function remember_shown_prices() {
		$session = WC()->session;

		if ( ! $session ) {
			return;
		}

		foreach ( (array) $session->get( 'chosen_shipping_methods' ) as $key => $chosen ) {
			$rate = $session->get( 'shipping_for_package_' . $key )['rates'][ $chosen ] ?? null;

			if ( $rate && 0 === strpos( (string) $chosen, 'nashenski_' ) ) {
				self::$shown[ $key ] = Pickers::is_pending( $rate ) ? null : (float) $rate->get_cost();
			}
		}
	}

	/**
	 * Stops the order when a remembered courier price is no longer the price of the package.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function validate_shown_prices( $data, $errors ) {
		$chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array();

		foreach ( self::$shown as $key => $cost ) {
			$rate = \Nashenski\Core\Cart::chosen_rate( $key, $chosen[ $key ] ?? '' );

			if ( ! $rate || Pickers::is_pending( $rate ) || (float) $rate->get_cost() === $cost ) {
				continue;
			}

			WC()->session->set( 'refresh_totals', true );
			$errors->add( 'validation', __( 'The shipping price was calculated for your choice. Please check the updated total and place the order again.', 'nashenski-commerce' ) );

			return;
		}
	}

	/**
	 * Stops the order when the payment method is not the one a courier price was made for: cash
	 * on delivery, or one that changes who pays the courier. The rates of those packages are made
	 * again.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function validate_cod_choice( $data, $errors ) {
		if ( ! WC()->cart || ! WC()->session || ! WC()->cart->needs_shipping() ) {
			return;
		}

		$payment = (string) ( $data['payment_method'] ?? '' );
		$changed = false;

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $key => $chosen ) {
			if ( 0 !== strpos( (string) $chosen, 'nashenski_' ) ) {
				continue;
			}

			$rate   = \Nashenski\Core\Cart::chosen_rate( $key, $chosen );
			$cookie = $rate ? ( $rate->get_meta_data()['_nashenski_pickup'] ?? null ) : null;

			if ( empty( $cookie ) || ! is_array( $cookie ) ) {
				continue;
			}

			$priced = (string) ( $cookie['payment'] ?? '' );
			$listed = Fee::listed( $rate->get_method_id(), $rate->get_instance_id() );

			if ( ( 'cod' === $priced ) !== ( 'cod' === $payment ) || Fee::customer_pays_cart( $listed, $priced ) !== Fee::customer_pays_cart( $listed, $payment ) ) {
				WC()->session->__unset( 'shipping_for_package_' . $key );
				$changed = true;
			}
		}

		if ( $changed ) {
			WC()->session->set( 'refresh_totals', true );
			$errors->add( 'validation', __( 'The payment method changed after the shipping price was calculated. Please check the updated total and place the order again.', 'nashenski-commerce' ) );
		}
	}

	/**
	 * Classic checkout "update order review": keeps the posted payment method, shipping methods and
	 * address in the session and the customer, then makes the shipping rates again.
	 */
	public static function on_review_refresh() {
		$wc   = WC();
		$data = self::review_data();

		if ( $wc && $wc->session && $wc->customer && $data ) {
			self::keep_review( $wc, $data );
		}

		if ( ! $wc || ! $wc->cart ) {
			return;
		}

		foreach ( array_keys( (array) $wc->cart->get_shipping_packages() ) as $key ) {
			if ( $wc->session ) {
				$wc->session->__unset( 'shipping_for_package_' . $key );
			}
		}

		$wc->cart->calculate_shipping();
	}

	/**
	 * Recalculates the taxes of a Nashenski shipping line with the plugin's shipping tax rates.
	 *
	 * @param \WC_Order_Item_Shipping $method            Shipping line.
	 * @param array                   $calculate_tax_for Location (country).
	 */
	public static function keep_rate_taxes( $method, $calculate_tax_for ) {
		if ( false === strpos( (string) $method['method_id'], 'nashenski' ) || ! wc_tax_enabled() ) {
			return;
		}

		// An order's line: the admin's own session may hold a shopper's VAT exemption, so it is not read.
		$method->set_taxes( \Nashenski\Core\Vat::delivery_taxes( $method->get_total(), (array) $calculate_tax_for, false ) );
	}

	/**
	 * Builds one courier: cache job, checkout lists and admin, its method and the method's checkout hooks.
	 *
	 * @param string   $courier       Courier slug.
	 * @param string   $folder        0.21 class folder.
	 * @param string[] $parts         0.21 checkout list classes (not read).
	 * @param string   $label_group   0.21 settings group of "Generate label after checkout" (the courier area holds it now).
	 * @param int      $save_priority Priority that saves the label data.
	 */
	private static function register_courier( $courier, $folder, $parts, $label_group, $save_priority ) {
		// The namespace is the slug (Boxnow), not the 0.21 folder (BoxNow).
		$folder = ucfirst( $courier );
		$method = 'Nashenski\\Courier\\' . $folder . '\\Rates';
		$admin  = 'Nashenski\\Courier\\' . $folder . '\\Waybill';
		$lists  = 'Nashenski\\Courier\\' . $folder . '\\Checkout';

		new Cache_Job( $courier );
		new $lists();
		new $admin();

		add_filter(
			'woocommerce_shipping_methods',
			function ( $methods ) use ( $method ) {
				$methods[ $method::ID ] = $method;
				return $methods;
			}
		);
		add_action( 'woocommerce_after_checkout_validation', array( $method, 'check_delivery_choice' ), 20, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $method, 'store_waybill_draft' ), $save_priority, 2 );

		if ( 'yes' === \Nashenski\Core\Settings::courier( $courier, 'auto_waybill' ) ) {
			self::$label_after_checkout[ $courier ] = $admin;
			add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'label_after_checkout' ), 250 );
		}

		add_action( 'woocommerce_email_order_details', array( $method, 'print_tracking_in_email' ), 1, 4 );
	}

	/**
	 * After checkout: the waybills of the couriers that make them when the order is placed. An order
	 * whose delivery price is to be agreed waits for the shop (owner, 2026-11-18): the cash on
	 * delivery amount does not have the delivery yet. So does one the courier could not price or
	 * carry, even with the shop's own price.
	 *
	 * @param int $order_id Order id.
	 */
	public static function label_after_checkout( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || On_Request::in_order( $order ) ) {
			return;
		}

		foreach ( self::$label_after_checkout as $admin ) {
			call_user_func( array( $admin, 'create_waybill_on_order' ), $order_id );
		}
	}

	/**
	 * The order review form: the form WooCommerce handed over with the posted fields over it, and
	 * the long address fields filled from the short ones. Empty without the order review nonce.
	 *
	 * @return array
	 */
	private static function review_data() {
		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['security'] ) ), 'update-order-review' ) ) {
			return array();
		}

		$aliases = array();

		foreach ( self::ADDRESS as $i => $field ) {
			$aliases[ 'billing_' . $field ]  = self::SHORT[ $i ];
			$aliases[ 'shipping_' . $field ] = 's_' . self::SHORT[ $i ];
		}

		$keys = array_merge( array( 'payment_method', 'ship_to_different_address', 'has_full_address' ), array_keys( $aliases ), array_values( $aliases ) );
		$data = array();

		foreach ( $keys as $key ) {
			if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) {
				$data[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		if ( isset( $_POST['shipping_method'] ) ) {
			$data['shipping_method'] = map_deep( wp_unslash( $_POST['shipping_method'] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized value by value by map_deep().
		}

		$keys[] = 'shipping_method';
		$data   = array_replace_recursive( \Nashenski\Core\Request::review_form( $keys ), $data );

		foreach ( $aliases as $long => $short ) {
			if ( ! isset( $data[ $long ] ) && isset( $data[ $short ] ) ) {
				$data[ $long ] = $data[ $short ];
			}
		}

		return $data;
	}

	/**
	 * Stores the order review in the session (payment and shipping methods) and on the customer
	 * (address, whether the address is complete).
	 *
	 * @param object $wc   WooCommerce.
	 * @param array  $data Order review form.
	 */
	private static function keep_review( $wc, $data ) {
		if ( isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ) {
			$wc->session->set( 'chosen_payment_method', $data['payment_method'] );
		}

		$posted = $data['shipping_method'] ?? null;
		$posted = is_string( $posted ) ? array( $posted ) : $posted;

		if ( is_array( $posted ) ) {
			$chosen = (array) $wc->session->get( 'chosen_shipping_methods' );
			$before = $chosen;

			foreach ( $posted as $index => $rate_id ) {
				if ( is_string( $rate_id ) ) {
					$chosen[ $index ] = $rate_id;
				}
			}

			if ( $chosen !== $before ) {
				$wc->session->set( 'chosen_shipping_methods', $chosen );
			}
		}

		// The shipping address is the billing one unless the customer ships elsewhere.
		$sources = array(
			'billing'  => 'billing',
			'shipping' => wc_ship_to_billing_address_only() || empty( $data['ship_to_different_address'] ) ? 'billing' : 'shipping',
		);
		$props   = array();

		foreach ( $sources as $prefix => $source ) {
			foreach ( self::ADDRESS as $field ) {
				$value = $data[ $source . '_' . $field ] ?? null;

				if ( is_scalar( $value ) ) {
					$props[ $prefix . '_' . $field ] = $value;
				}
			}
		}

		$changed = (bool) $props;

		if ( $props ) {
			$wc->customer->set_props( $props );
		}

		if ( isset( $data['has_full_address'] ) && is_scalar( $data['has_full_address'] ) ) {
			$wc->customer->set_calculated_shipping( wc_string_to_bool( $data['has_full_address'] ) );
			$changed = true;
		}

		if ( $changed ) {
			$wc->customer->save();
		}
	}
}
