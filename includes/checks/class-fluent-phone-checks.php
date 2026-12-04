<?php
/**
 * Customer checks on FluentCart: what Connectix, NepoStop and nekorekten.com know about a phone number.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;
use Nashenski\Coupons\Fluent_Voucher;
use Nashenski\Courier\Fluent_Fee;
use Nashenski\Store\Fluent_Gateways;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart's side of Phone_Checks (docs/plans/fluentcart-parity.md, P1). The services, their saved
 * answers and their texts are the same: Fluent_Order answers the calls of the three providers. At checkout
 * FluentCart's cash method (offline_payment) is taken away from a customer a service reports ("Cash on
 * delivery guard"), and so is any method a service hides in its settings, in the payment list and again
 * when the order is placed, by the phones that were posted: the billing phone and, with "Ship to a different
 * address", the shipping phone (a number either holds that a service reports counts, each asked once). FluentCart's order page gets a "Customer reports"
 * box in its side column with the status line, "Check customer reports again" and the nekorekten.com report
 * form; FluentCart draws widgets with innerHTML, so they are a plain form that posts to admin-post.php.
 * FluentCart gives plugins no hook for a column in its orders list (searched, see the P1 note in the plan), so
 * there is none: the "Reports" column stays WooCommerce's and an order is checked when staff open it.
 */
class Fluent_Phone_Checks {

	/** The admin-post action of the box: check again, and the nekorekten.com report buttons. */
	const ACTION = 'nashenski_fluent_checks';

	/** Transient of one visitor's answers at checkout (the WooCommerce session's job there). */
	const MEMORY = 'nashenski_fluent_checks_';

	/**
	 * Hooks in once WordPress is loaded, as Phone_Checks does.
	 */
	public static function start() {
		add_action( 'init', array( __CLASS__, 'hook' ) );
	}

	/**
	 * Hooks FluentCart when at least one service is turned on, with or without its login.
	 */
	public static function hook() {
		if ( ! Phone_Checks::service_list() && ! Phone_Checks::missing_logins() ) {
			return;
		}

		add_filter( 'fluent_cart/checkout_active_payment_methods', array( __CLASS__, 'payment_methods' ), 20, 2 );
		add_filter( 'fluent_cart/checkout/validate_before_process', array( __CLASS__, 'validate' ), 10, 2 );
		add_filter( 'fluent_cart/widgets/single_order_page', array( __CLASS__, 'widget' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'fluent_cart/loading_app', array( __CLASS__, 'assets' ) );
	}

	/**
	 * Whether the user may check again and send reports: FluentCart's right to change orders.
	 *
	 * @return bool
	 */
	public static function may() {
		return class_exists( '\FluentCart\App\Services\Permission\PermissionManager' ) && \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'orders/manage_statuses' );
	}

	/**
	 * The slugs of FluentCart's payment methods a phone number takes away: the cash method when the guard is
	 * on and any service reports the phone, and the methods the services hide in their settings.
	 *
	 * @param string|string[] $phones    Phone number as typed, or the numbers of one order (billing, shipping): any one a service reports counts.
	 * @param string          $cart_hash The visitor's cart, to tell visitors behind one address apart.
	 * @return string[]
	 */
	public static function blocked( $phones, $cart_hash ) {
		$phones = Phone_Checks::distinct_phones( $phones );

		if ( ! $phones ) {
			return array();
		}

		$lookup  = static function ( $provider, $number ) use ( $cart_hash ) {
			return self::lookup( $provider, $number, $cart_hash );
		};
		$blocked = array();

		if ( 'yes' === Settings::get( 'checks', 'at_checkout' ) ) {
			foreach ( $phones as $phone ) {
				foreach ( Phone_Checks::service_list() as $provider ) {
					if ( $lookup( $provider, $phone ) ) {
						$blocked[] = Fluent_Fee::COD;
						break 2;
					}
				}
			}
		}

		foreach ( Phone_Checks::hidden_payments_for( $phones, $lookup, true ) as $id ) {
			$blocked[] = substr( (string) $id, strlen( Fluent_Gateways::PREFIX ) );
		}

		return array_values( array_unique( $blocked ) );
	}

	/**
	 * The billing phone of a checkout form: the field, or the phone of the saved address the shopper picked.
	 * FluentCart shows a chosen saved address as a card whose form carries only its id and fills the phone in
	 * later (CheckoutApi::prepareAddressData(), where the saved address wins over the field when it has a phone).
	 *
	 * @param array $form The posted form, or the cart's form_data.
	 * @param mixed $cart Cart.
	 * @return string
	 */
	private static function billing_phone( $form, $cart ) {
		$form    = array_map( static fn( $value ) => is_scalar( $value ) ? (string) $value : '', (array) $form );
		$saved   = $form['billing_address_id'] ?? '';
		$address = $saved ? self::saved_phone( $saved, $cart, 'billing', $form ) : '';

		return trim( '' !== $address ? $address : ( $form['billing_phone'] ?? '' ) );
	}

	/**
	 * The shipping phone of a checkout form, found as FluentCart finds it (CheckoutApi::prepareAddressData()): with
	 * "Ship to a different address" (ship_to_different yes) it is the phone of the saved shipping address the shopper
	 * picked, else the shipping phone field; without it the shipping fields copy the billing ones, so there is no
	 * second number ('').
	 *
	 * @param array $form The posted form, or the cart's form_data.
	 * @param mixed $cart Cart.
	 * @return string
	 */
	private static function shipping_phone( $form, $cart ) {
		$form = array_map( static fn( $value ) => is_scalar( $value ) ? (string) $value : '', (array) $form );

		if ( 'yes' !== ( $form['ship_to_different'] ?? '' ) ) {
			return '';
		}

		$saved   = $form['shipping_address_id'] ?? '';
		$address = $saved ? self::saved_phone( $saved, $cart, 'shipping', $form ) : '';

		return trim( '' !== $address ? $address : ( $form['shipping_phone'] ?? '' ) );
	}

	/**
	 * The numbers of a checkout form to ask about: the billing phone and the shipping phone when it is another
	 * number (Phone_Checks::distinct_phones()).
	 *
	 * @param array $form The posted form, or the cart's form_data.
	 * @param mixed $cart Cart.
	 * @return string[]
	 */
	private static function phones( $form, $cart ) {
		return Phone_Checks::distinct_phones( array( self::billing_phone( $form, $cart ), self::shipping_phone( $form, $cart ) ) );
	}

	/**
	 * The order of the cart that a retry after a failed payment pays again: not one that is paid or finished, which
	 * FluentCart unlinks from the cart before it uses it (CheckoutApi::placeOrder(), with the same Status lists).
	 *
	 * @param mixed $cart Cart.
	 * @return object|null
	 */
	private static function retry_order( $cart ) {
		$order = is_object( $cart ) ? $cart->order : null;

		if ( ! is_object( $order ) || ! class_exists( \FluentCart\App\Helpers\Status::class ) ) {
			return null;
		}

		$finished = in_array( $order->status, \FluentCart\App\Helpers\Status::getOrderSuccessStatuses(), true )
			|| ! in_array( $order->payment_status, \FluentCart\App\Helpers\Status::getPaymentRetryableStatuses(), true );

		return $finished ? null : $order;
	}

	/**
	 * The phone of the billing or shipping address a saved-address card posts, found as
	 * CheckoutApi::prepareAddressData() finds it: the address of that type the cart's own order holds (a retry
	 * after a failed payment keeps that copy, guests too), else the signed-in customer's address of that type with
	 * that id, archived ones included. FluentCart hands the cart's order to prepareAddressData() only when a billing
	 * address was picked (placeOrder(): billing_address_id not empty), so the copy is read only then, whichever type
	 * is asked for.
	 *
	 * @param string $id   The posted id.
	 * @param mixed  $cart Cart.
	 * @param string $type 'billing' or 'shipping'.
	 * @param array  $form The form the id comes from (scalars).
	 * @return string '' when no address is found or it has no phone.
	 */
	private static function saved_phone( $id, $cart, $type, $form ) {
		$order = empty( $form['billing_address_id'] ) ? null : self::retry_order( $cart );
		$own   = $order ? $order->{$type . '_address'} : null;

		// FluentCart compares the id loosely (an int with the posted text): both as numbers, as PHP 8 compares them.
		if ( is_object( $own ) && is_numeric( $own->id ) && is_numeric( $id ) && (float) $own->id === (float) $id ) {
			return trim( (string) $own->phone );
		}

		$customer = class_exists( \FluentCart\Api\Resource\CustomerResource::class ) ? \FluentCart\Api\Resource\CustomerResource::getCurrentCustomer() : null;

		if ( ! $customer || ! class_exists( \FluentCart\App\Models\CustomerAddresses::class ) ) {
			return '';
		}

		// The id goes in as typed, as in FluentCart's query: MySQL reads "3abc", " 3" and "03" as 3, and "3.5" as 3.5, which is no id.
		$address = \FluentCart\App\Models\CustomerAddresses::query()->where( 'id', $id )->where( 'type', $type )->where( 'customer_id', $customer->id )->first();

		return $address ? trim( (string) $address->phone ) : '';
	}

	/**
	 * The phone the services are asked about: the shipping phone of the order, else the billing phone (as the providers read it).
	 *
	 * @param Fluent_Order $order Order.
	 * @return string
	 */
	private static function order_phone( $order ) {
		return trim( (string) ( $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone() ) );
	}

	/**
	 * The form the cart saved while the shopper typed.
	 *
	 * @param mixed $cart Cart.
	 * @return array
	 */
	private static function form_data( $cart ) {
		return is_object( $cart ) ? (array) ( ( (array) $cart->checkout_data )['form_data'] ?? array() ) : array();
	}

	/**
	 * What FluentCart's own zero test adds up (PaymentHelper::validateAndGetPayMethod()): the items' amounts as
	 * OrderService adds them up (discounts, sign-up fees and trials) plus the delivery. The delivery counts even
	 * when the customer pays it to the courier, which is why the cart's estimated total (without it) is not used.
	 * shortcut: the delivery is the cart's saved rate, while Place Order prices the rate posted with the form (CheckoutApi::resolveShippingRate(), protected); they differ only when the form's rate was not saved yet, when that matters read the posted rate.
	 *
	 * @param mixed $cart Cart.
	 * @return int|null Cents; null when no zero payment can be told: no cart, or a recurring payment behind it.
	 */
	private static function due( $cart ) {
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'getEstimatedRecurringTotal' ) || ! class_exists( \FluentCart\App\Services\OrderService::class ) || $cart->getEstimatedRecurringTotal() > 0 ) {
			return null;
		}

		$delivery = (int) ( ( (array) $cart->checkout_data )['shipping_data']['shipping_charge'] ?? 0 );

		return \FluentCart\App\Services\OrderService::getItemsAmountTotal( (array) $cart->cart_data, false, false ) + $delivery;
	}

	/**
	 * Whether FluentCart itself takes the order for a zero payment: it then shows no payment methods and forces its
	 * cash method (PaymentHelper::validateAndGetPayMethod(), the same test as due() adds up). Vouchers are not part
	 * of that test, and neither are fees.
	 *
	 * @param mixed $cart Cart.
	 * @return bool
	 */
	private static function zero( $cart ) {
		$due = self::due( $cart );

		return null !== $due && $due <= 0;
	}

	/**
	 * Whether the order costs nothing (paid in full by store credit, a coupon or vouchers, no subscription to pay):
	 * FluentCart's own zero test (zero()), or the Nashenski vouchers paying what is left. The vouchers are not a
	 * discount but a payment taken off the estimated total (Fluent_Voucher::cart_total()), fees other plugins add
	 * included (fluent_cart/cart/fees, Cart::getFeeTotal()), so what they would pay of that amount counts: a voucher
	 * that covers the goods but not a fee leaves something to pay. FluentCart then shows no payment methods and posts
	 * its cash method (Fluent_Voucher::pay_method()), so a free order is never refused here, whoever the phone
	 * belongs to.
	 * shortcut: vouchers pay the total with VAT, and this amount has none, so on a shop that adds VAT to its prices a cart whose vouchers cover only the goods, delivery and fees counts as free; when that matters add the cart's tax.
	 *
	 * @param mixed $cart Cart.
	 * @return bool
	 */
	private static function free( $cart ) {
		$due = self::due( $cart );

		if ( null === $due ) {
			return false;
		}

		if ( $due <= 0 ) {
			return true;
		}

		// No coupon, no voucher: nothing pays the rest, and fees (read below) can only add to it. Reading the fees
		// asks the cart's totals, which ask Fluent_Fee::payer(), which asks the payment list this is called from.
		if ( empty( $cart->coupons ) ) {
			return false;
		}

		$total    = $due + ( method_exists( $cart, 'getFeeTotal' ) ? max( 0, (int) $cart->getFeeTotal() ) : 0 );
		$vouchers = (int) round( array_sum( Fluent_Voucher::would_pay( $cart, $total ) ) * 100 );

		return $total - $vouchers <= 0;
	}

	/**
	 * One service's report texts for a phone, kept for the visitor for an hour so a second look at the payment
	 * list does not ask again; the hourly limits are Phone_Checks's.
	 *
	 * @param Service $provider  Provider.
	 * @param string  $phone     Phone number.
	 * @param string  $cart_hash The visitor's cart.
	 * @return string[]
	 */
	private static function lookup( $provider, $phone, $cart_hash ) {
		$key = self::MEMORY . md5( \Nashenski\Checkout\Quick_Order::client_ip() . '|' . $cart_hash );

		return Phone_Checks::lookup_for(
			$provider,
			$phone,
			$cart_hash,
			static function () use ( $key ) {
				return (array) get_transient( $key );
			},
			static function ( $found ) use ( $key ) {
				set_transient( $key, $found, HOUR_IN_SECONDS );
			}
		);
	}

	/**
	 * Filter fluent_cart/checkout_active_payment_methods: the payment list without the methods the phones saved
	 * in the cart (billing, and shipping when it is another number) take away. FluentCart applies it to the list, and again to the method posted with Place Order.
	 *
	 * @param mixed $methods Payment method objects.
	 * @param mixed $data    cart.
	 * @return mixed
	 */
	public static function payment_methods( $methods, $data = array() ) {
		$cart = ( (array) $data )['cart'] ?? null;

		if ( ! is_array( $methods ) || ! is_object( $cart ) || self::free( $cart ) ) {
			return $methods;
		}

		$blocked = self::blocked( self::phones( self::form_data( $cart ), $cart ), (string) $cart->cart_hash );

		if ( ! $blocked ) {
			return $methods;
		}

		return array_filter(
			$methods,
			static function ( $method ) use ( $blocked ) {
				return ! is_object( $method ) || ! method_exists( $method, 'getMeta' ) || ! in_array( (string) $method->getMeta( 'slug' ), $blocked, true );
			}
		);
	}

	/**
	 * Filter fluent_cart/checkout/validate_before_process: Place Order stops when a phone posted takes away
	 * the method posted. The payment list above follows the phones the cart saved, which can be one field behind.
	 * The phones are the posted billing and shipping fields, or the saved addresses the shopper picked, or what the
	 * cart saved when the form brings none (see phones()). An order that costs nothing is let through (see free()).
	 * Place Order reads the cart again after it re-checks the coupons (CheckoutApi::placeOrder(), fresh()), so the
	 * cart is read again here too: a page drawn for an order that FluentCart itself takes for a zero payment (no
	 * payment list, no method posted, see zero()) that now costs money is checked as cash on delivery, the method
	 * FluentCart forces on it. A page that was free only through vouchers keeps the method it posted: FluentCart
	 * forces nothing then, and Fluent_Voucher::pay_method() posts the cash method itself when none came.
	 *
	 * @param mixed $valid True or an earlier WP_Error.
	 * @param mixed $data  What was posted.
	 * @return mixed
	 */
	public static function validate( $valid, $data = array() ) {
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$data   = (array) $data;
		$method = (string) ( $data['_fct_pay_method'] ?? '' );
		$cached = class_exists( \FluentCart\App\Helpers\CartHelper::class ) ? \FluentCart\App\Helpers\CartHelper::getCart() : null;
		$cart   = is_object( $cached ) && method_exists( $cached, 'fresh' ) ? ( $cached->fresh() ?? $cached ) : $cached;

		if ( self::free( $cart ) ) {
			return $valid;
		}

		$method = self::zero( $cached ) ? Fluent_Fee::COD : $method;

		if ( '' === $method ) {
			return $valid;
		}

		$phones = self::phones( $data, $cart );
		$phones = $phones ? $phones : self::phones( self::form_data( $cart ), $cart );

		if ( ! in_array( $method, self::blocked( $phones, is_object( $cart ) ? (string) $cart->cart_hash : '' ), true ) ) {
			return $valid;
		}

		return new \WP_Error(
			'nashenski_checks',
			Fluent_Fee::COD === $method
				? __( 'Cash on delivery is not available for this order. Please choose another payment method.', 'nashenski-commerce' )
				: __( 'This payment method is not available for this order. Please choose another payment method.', 'nashenski-commerce' )
		);
	}

	/**
	 * Filter fluent_cart/widgets/single_order_page: the "Customer reports" box in the side column of
	 * FluentCart's order page. It asks a service when no answer is saved, as the WooCommerce box does.
	 *
	 * @param mixed $widgets Widgets.
	 * @param mixed $data    Page data, FluentCart's order under "order".
	 * @return array
	 */
	public static function widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! is_object( $model ) || ! (int) $model->id || ! self::may() ) {
			return $widgets;
		}

		$order = new Fluent_Order( $model );

		// Without a phone there is nothing to ask a service: no lookup, nothing saved on the order, no button.
		if ( '' === self::order_phone( $order ) ) {
			$widgets[] = array(
				'type'    => 'html',
				'title'   => __( 'Customer reports', 'nashenski-commerce' ),
				'content' => '<ul class="nashenski-checks"><li>' . esc_html__( 'No phone on this order', 'nashenski-commerce' ) . '</li></ul>',
			);

			return $widgets;
		}

		$count = count( Phone_Checks::all_answers( $order ) );

		$content = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="nashenski_checks_order" value="' . esc_attr( (string) $order->get_id() ) . '">'
			. wp_nonce_field( self::ACTION, '_wpnonce', false, false );

		if ( $count ) {
			$content .= '<p class="nashenski-reports-status">' . Phone_Checks::pill( $count, true ) . ' ' . esc_html__( 'Customer has reports for refused parcels.', 'nashenski-commerce' ) . '</p>';
		}

		ob_start();
		Phone_Checks::print_rows( $order );
		$content .= ob_get_clean();

		$content .= '<p class="nashenski-note">' . Phone_Checks::checked_text( $order )
			. '<button type="submit" class="el-button el-button--small" name="nashenski_checks_again" value="1">' . esc_html__( 'Check customer reports again', 'nashenski-commerce' ) . '</button></p></form>';

		$widgets[] = array(
			'type'    => 'html',
			'title'   => __( 'Customer reports', 'nashenski-commerce' ),
			'content' => $content,
		);

		return $widgets;
	}

	/**
	 * Admin-post of the box: "Check customer reports again", or one of the nekorekten.com report buttons
	 * (Nekorekten_Check::handle_form() reads the same fields as on WooCommerce's order screen). Back to
	 * FluentCart's order page; a report that did not go leaves its reason in the order's activity log.
	 */
	public static function handle() {
		$posted = self::process();

		wp_safe_redirect( admin_url( 'admin.php?page=fluent-cart#/orders/' . substr( $posted, strlen( Orders::PREFIX ) ) . '/view' ) );
		exit;
	}

	/**
	 * The work of handle(): refuses (403) a request without the nonce or the right, does what was pressed.
	 *
	 * @return string The fc- id of the order.
	 */
	public static function process() {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$posted = isset( $_POST['nashenski_checks_order'] ) ? Orders::from_request( sanitize_key( wp_unslash( $_POST['nashenski_checks_order'] ) ) ) : 0;

		if ( ! is_string( $posted ) || ! self::may() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		if ( ! empty( $_POST['nashenski_checks_again'] ) ) {
			$order = Orders::get( $posted );

			if ( $order && '' !== self::order_phone( $order ) ) {
				Phone_Checks::all_answers( $order, true );
			}
		} else {
			Nekorekten_Check::handle_form( $posted );
		}

		return $posted;
	}

	/**
	 * Action fluent_cart/loading_app: the box's styles and the script that asks before "Delete report", the
	 * same files the WooCommerce order screen loads (Commerce::label_assets()).
	 */
	public static function assets() {
		$assets = nashenski()->base_url() . 'assets/';

		wp_enqueue_style( 'nashenski-orders', $assets . 'css/orders.css', array( 'nashenski-admin-base' ), Commerce::RELEASE );
		wp_enqueue_script( 'nashenski-orders-tools', $assets . 'js/orders-tools.js', array( 'jquery' ), Commerce::RELEASE, true );
	}
}
