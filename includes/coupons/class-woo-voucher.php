<?php
/**
 * PDF vouchers on WooCommerce (docs/plans/coupons.md, C2).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Nashenski\Documents\Email_Attachments;
use Nashenski\Documents\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * A voucher product ("Voucher" among the product type options) is sold with no VAT; when the order is paid
 * each unit makes a store credit coupon (Woo_Credit) with the voucher mark, and a PDF with all of them is
 * mailed to the customer. Spending is not a discount: the voucher comes off the total after VAT, so the
 * goods keep their VAT in full (the rules and the law are in docs/plans/coupons.md).
 */
class Woo_Voucher {

	/**
	 * Option: ids of the voucher products and their variations (the block checkout reads it).
	 */
	const IDS = 'nashenski_voucher_ids';

	/**
	 * Gateway ids that settle on delivery: never offered, and refused, with a voucher in the cart or order, and an
	 * order set up by hand with one (the order screen, the REST API, the quick order) makes its vouchers only when it is
	 * completed. WooCommerce's cash on delivery is the only one of its own; pay_later() lets a shop add others and never drops
	 * it. A gateway that is a cash on delivery class under another id is caught by its class, not by this list.
	 */
	const PAY_LATER = array( 'cod' );

	/**
	 * The gateways a voucher is sold with: bank transfer, and card or PayPal. Only ids read from the plugins' own source
	 * are named: the Stripe gateways (ids start with "stripe_"), WooPayments, WooCommerce's PayPal, PayPal Payments
	 * ("ppcp-gateway") and Mollie bank transfer. An id counts when it is one of these or starts with one followed by "_";
	 * a shop adds its other card gateways with the filter nashenski_voucher_allowed_gateways. When none of the gateways
	 * a cart is offered is listed, prepaid_only() takes away only the ones that settle on delivery (and cheque).
	 */
	const ALLOWED = array( 'bacs', 'stripe', 'woocommerce_payments', 'paypal', 'ppcp-gateway', 'mollie_wc_gateway_banktransfer' );

	/**
	 * What the cart paid with each voucher while its total was worked out: code => amount.
	 *
	 * @var float[]
	 */
	private static $paid = array();

	/**
	 * Hooks in when the coupon module runs.
	 */
	public function __construct() {
		if ( ! Credit::enabled() ) {
			return;
		}

		add_filter( 'product_type_options', array( __CLASS__, 'product_option' ) );
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'nonce_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'list_mark' ), 10, 2 );
		foreach ( array( 'woocommerce_product_get_', 'woocommerce_product_variation_get_' ) as $prefix ) {
			add_filter( $prefix . 'tax_status', array( __CLASS__, 'no_tax' ), 10, 2 );
			add_filter( $prefix . 'virtual', array( __CLASS__, 'virtual' ), 10, 2 );
		}
		add_filter( 'woocommerce_order_item_needs_processing', array( __CLASS__, 'needs_processing' ), 10, 2 );

		// A voucher is prepaid money: bank transfer and card only with one in the cart (the list, the placed order, the order-pay page).
		// Late (1000), so it decides on the final list: the phone checks (20) and any other plugin have trimmed it, and none can put cash on delivery back.
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'prepaid_only' ), 1000 );
		// An array callback of this class, so the block checkout runs it too (Block_Checkout).
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'refuse_pay_later' ), 25, 2 );
		// And a sentence above the payment methods says so: the classic checkout and the pay page print it, the block checkout
		// gets it in front of its payment block.
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'print_notice' ) );
		add_action( 'woocommerce_pay_order_before_payment', array( __CLASS__, 'print_notice' ) );
		add_filter( 'render_block_woocommerce/checkout-payment-block', array( __CLASS__, 'block_notice' ) );

		// Selling: the codes and the PDF, before the email of the payment goes out. Processing is paid too (a bank transfer
		// the shop sets from on-hold); the status hooks run before WooCommerce's own emails (priority 10), so the PDF is in them.
		add_action( 'woocommerce_pre_payment_complete', array( __CLASS__, 'make_codes' ) );
		foreach ( array( 'processing', 'completed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'make_codes' ), 5 );
		}
		foreach ( array( 'cancelled', 'refunded' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'close' ) );
		}
		add_filter( 'woocommerce_email_attachments', array( __CLASS__, 'attach' ), 10, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'download_link' ) );
		// My Account > Downloads lists the voucher PDF of each of the customer's own orders.
		add_filter( 'woocommerce_customer_get_downloadable_products', array( __CLASS__, 'downloads' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_nashenski_voucher_resend', array( __CLASS__, 'resend' ) );

		// Spending: no discount, the paid part comes off the total after VAT.
		add_filter( 'woocommerce_coupon_get_discount_amount', array( __CLASS__, 'no_discount' ), 10, 5 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( __CLASS__, 'no_items' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'checkout_only' ), 10, 3 );
		add_filter( 'woocommerce_calculated_total', array( __CLASS__, 'cart_total' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_coupon_item', array( __CLASS__, 'coupon_line' ), 10, 3 );
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'order_total' ), 10, 2 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( __CLASS__, 'no_recalculated_discount' ), 10, 3 );

		add_filter( 'woocommerce_cart_totals_coupon_label', array( __CLASS__, 'cart_label' ), 10, 2 );
		add_filter( 'woocommerce_coupon_discount_amount_html', array( __CLASS__, 'cart_amount' ), 10, 2 );
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'order_rows' ), 10, 2 );
		add_action( 'woocommerce_admin_order_totals_after_discount', array( __CLASS__, 'admin_rows' ) );

		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'no_company_fields' ), 30 );
	}

	/**
	 * Whether a product id is a voucher product (the id of a variation's parent too).
	 *
	 * @param int $id Product id.
	 * @return bool
	 */
	public static function is_product_id( $id ) {
		return 'yes' === get_post_meta( (int) $id, Voucher::META, true );
	}

	/**
	 * Whether a product (or variation) is a voucher.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	private static function is_product( $product ) {
		return $product instanceof \WC_Product && self::is_product_id( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
	}

	/**
	 * Whether a coupon is a voucher (it holds the id of the order that sold it).
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 */
	public static function is_voucher( $coupon ) {
		return $coupon instanceof \WC_Coupon && (int) $coupon->get_meta( Voucher::META ) > 0;
	}

	/**
	 * Whether a coupon line of an order is a voucher: it holds what the order paid, or its coupon is one.
	 *
	 * @param \WC_Order_Item_Coupon $item Coupon line.
	 * @return bool
	 */
	private static function is_voucher_line( $item ) {
		return '' !== (string) $item->get_meta( Voucher::PAID ) || self::is_voucher( new \WC_Coupon( $item->get_code() ) );
	}

	/**
	 * What the cart pays with a voucher, after VAT.
	 *
	 * @param \WC_Coupon $coupon Voucher coupon.
	 * @return float
	 */
	public static function cart_paid( $coupon ) {
		return (float) ( self::$paid[ $coupon->get_code() ] ?? 0 );
	}

	/**
	 * The "Voucher" box among the product type options (simple and variable products).
	 *
	 * @param array $options Options.
	 * @return array
	 */
	public static function product_option( $options ) {
		$options['nashenski_voucher'] = array(
			'id'            => Voucher::META,
			'wrapper_class' => 'show_if_simple show_if_variable',
			'label'         => __( 'Voucher', 'nashenski-commerce' ),
			'description'   => __( 'A PDF voucher with a code worth the price paid. No VAT is charged when it is sold, and the product is always virtual.', 'nashenski-commerce' ),
			'default'       => 'no',
		);

		return $options;
	}

	/**
	 * "Voucher" after the name of a voucher product in the products list.
	 *
	 * @param array    $states Post states.
	 * @param \WP_Post $post   Post.
	 * @return array
	 */
	public static function list_mark( $states, $post ) {
		if ( $post instanceof \WP_Post && 'product' === $post->post_type && self::is_product_id( $post->ID ) ) {
			$states['nashenski_voucher'] = __( 'Voucher', 'nashenski-commerce' );
		}

		return $states;
	}

	/**
	 * The nonce of the Voucher box, printed with the general options of the product.
	 */
	public static function nonce_field() {
		wp_nonce_field( 'nashenski_woo_voucher', 'nashenski_voucher_nonce', false );
	}

	/**
	 * Saves the box. WooCommerce checked its nonce and the rights before this action; the box has a nonce of its own.
	 *
	 * @param int $post_id Product id.
	 */
	public static function save_product( $post_id ) {
		if ( ! isset( $_POST['nashenski_voucher_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nashenski_voucher_nonce'] ) ), 'nashenski_woo_voucher' ) ) {
			return;
		}

		$on = isset( $_POST[ Voucher::META ] );

		update_post_meta( $post_id, Voucher::META, $on ? 'yes' : 'no' );

		$product = wc_get_product( $post_id );
		$ids     = array_diff( array_map( 'intval', (array) get_option( self::IDS, array() ) ), array( (int) $post_id ), $product ? $product->get_children() : array() );

		if ( $on ) {
			$ids = array_merge( $ids, array( (int) $post_id ), $product ? array_map( 'intval', $product->get_children() ) : array() );
		}

		update_option( self::IDS, array_values( array_unique( $ids ) ), false );
	}

	/**
	 * No VAT on a voucher when it is sold.
	 *
	 * @param string      $status  Tax status.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function no_tax( $status, $product ) {
		return self::is_product( $product ) ? 'none' : $status;
	}

	/**
	 * A voucher is delivered as a PDF: no shipping, no address.
	 *
	 * @param bool        $virtual Virtual.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function virtual( $virtual, $product ) {
		return self::is_product( $product ) ? true : $virtual;
	}

	/**
	 * An order of vouchers alone needs nobody to ship it, so it completes when it is paid.
	 *
	 * @param bool        $needs   Needs processing.
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function needs_processing( $needs, $product ) {
		return self::is_product( $product ) ? false : $needs;
	}

	/**
	 * Makes the voucher coupons of an order that is paid, processing or completed, once, and their PDF. A failed
	 * PDF is noted and logged; "Send the vouchers again" makes it again.
	 *
	 * @param int $order_id Order id.
	 */
	public static function make_codes( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || $order->get_meta( Voucher::CODES ) || $order->has_status( array( 'cancelled', 'refunded', 'trash', 'draft', 'checkout-draft' ) ) ) {
			return;
		}

		// Most orders hold no voucher: nothing below, the gateway lookup included, is for them.
		if ( ! Voucher::has_line( $order ) ) {
			return;
		}

		// An order paid on delivery (set up by hand: the checkout refuses it) is processing long before the money is in.
		if ( ! $order->has_status( 'completed' ) && self::pays_later( $order ) ) {
			return;
		}

		$decimals = wc_get_price_decimals();
		$until    = Voucher::valid_until( time() );
		$made     = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! Voucher::is_line( $item, $order ) ) {
				continue;
			}

			foreach ( Voucher::unit_amounts( (float) $item->get_total() + (float) $item->get_total_tax(), abs( (int) $item->get_quantity() ), $decimals ) as $amount ) {
				$coupon = Woo_Credit::create( $amount, '', 'VC' );

				if ( ! $coupon ) {
					continue;
				}

				$coupon->update_meta_data( Voucher::META, $order->get_id() );
				/* translators: %s: order number */
				$coupon->set_description( sprintf( __( 'Voucher bought with order %s', 'nashenski-commerce' ), $order->get_order_number() ) );
				if ( '' !== $until ) {
					$coupon->set_date_expires( $until . ' 23:59:59' ); // A string is read in the site's time zone.
				}
				$coupon->save();

				$made[] = array(
					'id'     => $coupon->get_id(),
					'code'   => strtoupper( $coupon->get_code() ),
					'amount' => $amount,
					'until'  => $until,
				);
			}
		}

		if ( ! $made ) {
			return;
		}

		$order->update_meta_data( Voucher::CODES, $made );
		$order->save();
		/* translators: %s: voucher codes */
		$order->add_order_note( sprintf( __( 'Vouchers made: %s.', 'nashenski-commerce' ), implode( ', ', array_column( $made, 'code' ) ) ) );

		self::write_file( $order );
	}

	/**
	 * Makes the PDF of the order's vouchers; a failure is logged and noted, never thrown.
	 *
	 * @param \WC_Order $order Selling order.
	 * @return bool
	 */
	private static function write_file( $order ) {
		$rows = array();

		foreach ( (array) $order->get_meta( Voucher::CODES ) as $row ) {
			$rows[] = array(
				'code'   => $row['code'],
				'amount' => self::money( $row['amount'], $order->get_currency() ),
				'until'  => '' !== $row['until'] ? Voucher_Style::date( $row['until'] ) : '',
			);
		}

		try {
			return (bool) Voucher::write_pdf( $order, $rows );
		} catch ( \Throwable $e ) {
			\Nashenski\Store\Shop::log( sprintf( 'The voucher PDF of order #%s was not made: %s', $order->get_id(), $e->getMessage() ) );
			/* translators: %s: the error */
			$order->add_order_note( sprintf( __( 'The voucher PDF was not made: %s. Use "Send the vouchers again" to try once more.', 'nashenski-commerce' ), $e->getMessage() ) );

			return false;
		}
	}

	/**
	 * A cancelled or fully refunded selling order takes back what its vouchers have left; what was spent stays spent.
	 *
	 * @param int $order_id Order id.
	 */
	public static function close( $order_id ) {
		$order  = wc_get_order( $order_id );
		$closed = array();

		foreach ( $order ? (array) $order->get_meta( Voucher::CODES ) : array() as $row ) {
			$coupon = new \WC_Coupon( (int) ( $row['id'] ?? 0 ) );

			if ( $coupon->get_id() && (float) $coupon->get_amount() > 0 ) {
				$coupon->set_amount( 0 );
				$coupon->save();
				$closed[] = $row['code'];
			}
		}

		if ( $closed ) {
			/* translators: %s: voucher codes */
			$order->add_order_note( sprintf( __( 'The order was cancelled or refunded, so what is left on its vouchers is 0: %s.', 'nashenski-commerce' ), implode( ', ', $closed ) ) );
		}
	}

	/**
	 * The vouchers a customer bought: the coupons their own selling orders made (Voucher::CODES). A voucher is a
	 * bearer code, so this is for the buyer's own page only. Only a published coupon whose own mark names the order
	 * that lists it counts, so a changed order meta cannot show another customer's code.
	 *
	 * @param int $user_id User id of the buyer.
	 * @return array[] Rows as Woo_Credit::row(), by coupon id.
	 */
	public static function bought_by( $user_id ) {
		$rows = array();

		if ( (int) $user_id < 1 ) {
			return $rows;
		}

		foreach ( self::orders_with_vouchers( (int) $user_id ) as $order ) {
			foreach ( (array) $order->get_meta( Voucher::CODES ) as $made ) {
				$coupon = new \WC_Coupon( (int) ( $made['id'] ?? 0 ) );

				if ( $coupon->get_id() && 'publish' === $coupon->get_status() && self::is_voucher( $coupon ) && (int) $coupon->get_meta( Voucher::META ) === (int) $order->get_id() ) {
					$rows[ $coupon->get_id() ] = Woo_Credit::row( $coupon );
				}
			}
		}

		return $rows;
	}

	/**
	 * A customer's newest selling orders that made vouchers (Voucher::CODES is set), newest first.
	 *
	 * Only the newest 100 are read (a shortcut: upgrade when a customer buys more than that).
	 *
	 * @param int $user_id User id of the buyer.
	 * @return \WC_Order[]
	 */
	private static function orders_with_vouchers( $user_id ) {
		$has_codes = array(
			array(
				'key'     => Voucher::CODES,
				'compare' => 'EXISTS',
			),
		);
		$args      = array(
			'customer_id' => $user_id,
			'limit'       => 100,
			'orderby'     => 'date',
			'order'       => 'DESC',
		);
		$legacy    = ! ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() );

		if ( $legacy ) {
			// The legacy post datastore rejects the meta_query argument, so add it to the WP_Query it builds.
			$add = function ( $wp_query_args ) use ( $has_codes ) {
				$wp_query_args['meta_query'] = array_merge( isset( $wp_query_args['meta_query'] ) ? (array) $wp_query_args['meta_query'] : array(), $has_codes ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the buyer's own orders, on My Account only.

				return $wp_query_args;
			};
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
		} else {
			$args['meta_query'] = $has_codes; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the buyer's own orders, on My Account only.
		}

		try {
			$orders = wc_get_orders( $args );
		} finally {
			if ( $legacy ) {
				remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
			}
		}

		return array_filter( (array) $orders, fn( $order ) => $order instanceof \WC_Order );
	}

	/**
	 * Filter woocommerce_customer_get_downloadable_products (My Account > Downloads): the voucher PDF of each of the
	 * customer's own voucher orders, in the shape of WooCommerce's own downloads. The link is the secure one of the order
	 * page (Storage::order_document_url(), checked by Storage::download()); "file" holds no path. A guest has no
	 * My Account, so nobody is listed without a logged-in customer.
	 *
	 * @param mixed $downloads The customer's downloads.
	 * @return mixed
	 */
	public static function downloads( $downloads ) {
		$user_id = get_current_user_id();

		if ( ! is_array( $downloads ) || $user_id < 1 ) {
			return $downloads;
		}

		foreach ( self::orders_with_vouchers( $user_id ) as $order ) {
			$entry = Voucher::pdf_entry( $order );

			if ( ! $entry ) {
				continue;
			}

			/* translators: 1: voucher name, 2: order number, 3: order date */
			$name        = sprintf( __( '%1$s, order %2$s, %3$s', 'nashenski-commerce' ), '' !== $entry['name'] ? $entry['name'] : __( 'Vouchers', 'nashenski-commerce' ), $entry['order'], $entry['date'] );
			$button      = __( 'Download the vouchers', 'nashenski-commerce' );
			$downloads[] = array(
				'download_url'        => $entry['url'],
				'download_id'         => 'nashenski_voucher_' . $order->get_id(),
				'product_id'          => 0,
				'product_name'        => $name,
				'product_url'         => '',
				'download_name'       => $button,
				'order_id'            => $order->get_id(),
				'order_key'           => $order->get_order_key(),
				'downloads_remaining' => '',
				'access_expires'      => '' !== $entry['until'] ? $entry['until'] : null,
				'file'                => array(
					'name' => $button,
					'file' => '',
				),
			);
		}

		return $downloads;
	}

	/**
	 * The PDF on the customer's emails of the order: paid, completed, and "Send order details to customer".
	 *
	 * @param array  $files    Files.
	 * @param string $email_id Email id.
	 * @param mixed  $order    Order.
	 * @return array
	 */
	public static function attach( $files, $email_id, $order ) {
		if ( $order instanceof \WC_Order && in_array( $email_id, array( 'customer_processing_order', 'customer_completed_order', 'customer_invoice' ), true ) ) {
			// Read again: the codes may have been made a moment ago through another copy of the order.
			$files = Email_Attachments::attach( $files, wc_get_order( $order->get_id() ), Voucher::FILE );
		}

		return $files;
	}

	/**
	 * The order page (My Account and the thank-you page): a link to the PDF. Storage::download() checks the
	 * nonce and that the logged-in customer owns the order (a guest needs the signed link).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function download_link( $order ) {
		if ( $order instanceof \WC_Order && $order->get_meta( Voucher::FILE ) ) {
			echo '<p class="nashenski-voucher-download"><a class="button" href="' . esc_url( Storage::order_document_url( $order, Voucher::FILE ) ) . '">' . esc_html__( 'Download the vouchers', 'nashenski-commerce' ) . '</a></p>';
		}
	}

	/**
	 * Order action on an order that made vouchers.
	 *
	 * @param array     $actions Actions.
	 * @param \WC_Order $order   Order (WooCommerce 8.6 and later).
	 * @return array
	 */
	public static function order_action( $actions, $order = null ) {
		if ( $order instanceof \WC_Order && $order->get_meta( Voucher::CODES ) ) {
			$actions['nashenski_voucher_resend'] = __( 'Send the vouchers again', 'nashenski-commerce' );
		}

		return $actions;
	}

	/**
	 * Makes the PDF again and sends the customer the order details email with it.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function resend( $order ) {
		$order = wc_get_order( $order->get_id() );

		if ( ! $order || ! $order->get_meta( Voucher::CODES ) || ! self::write_file( $order ) ) {
			return;
		}

		WC()->payment_gateways();
		WC()->shipping();
		WC()->mailer()->customer_invoice( $order );
		$order->add_order_note( __( 'Vouchers sent to the customer again.', 'nashenski-commerce' ), false, true );
	}

	/**
	 * A voucher gives no discount, so it never enters the VAT base or the order's discount total.
	 *
	 * @param float      $discount Discount.
	 * @param float      $amount   Amount discounted.
	 * @param array      $item     Cart item.
	 * @param bool       $single   Single.
	 * @param \WC_Coupon $coupon   Coupon.
	 * @return float
	 */
	public static function no_discount( $discount, $amount, $item, $single, $coupon ) {
		return self::is_voucher( $coupon ) ? 0.0 : $discount;
	}

	/**
	 * A voucher is applied to no item at all. WooCommerce spreads the last cents of a coupon smaller than the
	 * number of items without asking woocommerce_coupon_get_discount_amount (apply_coupon_remainder), which
	 * would give a cent of discount before VAT; with no items it never gets there (WooCommerce 8.8 and later,
	 * older ones keep the up to 1 cent per item).
	 *
	 * @param array      $items  Items the coupon applies to.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return array
	 */
	public static function no_items( $items, $coupon ) {
		return self::is_voucher( $coupon ) ? array() : $items;
	}

	/**
	 * A voucher is spent at checkout only ("Add coupon" on the order screen would give it as a real discount),
	 * and neither a voucher nor a store credit pays for a voucher.
	 *
	 * @param bool          $valid     Valid so far.
	 * @param \WC_Coupon    $coupon    Coupon.
	 * @param \WC_Discounts $discounts What the coupon is applied to.
	 * @return bool
	 * @throws \Exception When it is refused; WooCommerce shows the message.
	 */
	public static function checkout_only( $valid, $coupon, $discounts = null ) {
		$object = $discounts instanceof \WC_Discounts ? $discounts->get_object() : null;

		if ( self::is_voucher( $coupon ) && $object instanceof \WC_Abstract_Order ) {
			throw new \Exception( esc_html__( 'A voucher can be used at the checkout only.', 'nashenski-commerce' ), 100 );
		}

		if ( Woo_Credit::is_credit( $coupon ) && $object instanceof \WC_Cart && self::cart_has_voucher( $object ) ) {
			throw new \Exception( esc_html( Voucher::buying_message() ), 100 );
		}

		return $valid;
	}

	/**
	 * Whether a cart holds a voucher product.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return bool
	 */
	private static function cart_has_voucher( $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			if ( self::is_product_id( $item['product_id'] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The gateway ids that settle on delivery: cash on delivery always, and what the filter
	 * nashenski_voucher_pay_later_gateways adds (a filter that returns its own list cannot take cash on delivery out).
	 *
	 * @return string[]
	 */
	private static function pay_later() {
		return array_values( array_unique( array_merge( self::PAY_LATER, array_map( 'strval', (array) apply_filters( 'nashenski_voucher_pay_later_gateways', self::PAY_LATER ) ) ) ) );
	}

	/**
	 * Whether an order is paid on delivery: the id of its payment method is a pay-later one, or the gateway of that id is
	 * a cash on delivery gateway (a subclass under another id counts). Such an order makes its vouchers only when it is
	 * completed. A cheque order is not held: it waits on hold until the shop sets Processing when the cheque has cleared.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function pays_later( $order ) {
		$id = (string) $order->get_payment_method();

		if ( in_array( $id, self::pay_later(), true ) ) {
			return true;
		}

		$gateways = function_exists( 'WC' ) ? WC()->payment_gateways() : null;

		return ( $gateways ? ( $gateways->payment_gateways()[ $id ] ?? null ) : null ) instanceof \WC_Gateway_COD;
	}

	/**
	 * Whether what is being paid holds a voucher: the order on the order-pay page (also while the block checkout
	 * pays one, WooCommerce sets the same query var then), else the cart.
	 *
	 * @return bool
	 */
	private static function buying_voucher() {
		$order_id = absint( get_query_var( 'order-pay' ) );

		if ( $order_id ) {
			$order = wc_get_order( $order_id );

			return $order instanceof \WC_Order && Voucher::has_line( $order );
		}

		return function_exists( 'WC' ) && WC()->cart && self::cart_has_voucher( WC()->cart );
	}

	/**
	 * Whether a voucher may be paid with this gateway: bank transfer or card (ALLOWED and the filter
	 * nashenski_voucher_allowed_gateways), and never one that settles on delivery.
	 *
	 * @param string|int $id Gateway id.
	 * @return bool
	 */
	private static function allowed_gateway( $id ) {
		$id = (string) $id;

		if ( in_array( $id, self::pay_later(), true ) ) {
			return false;
		}

		foreach ( (array) apply_filters( 'nashenski_voucher_allowed_gateways', self::ALLOWED ) as $allowed ) {
			$allowed = (string) $allowed;

			if ( '' !== $allowed && ( $id === $allowed || 0 === strpos( $id, $allowed . '_' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Filter woocommerce_available_payment_gateways: bank transfer and card only while a voucher is bought; cash on
	 * delivery, cheque and any gateway that is not named stay away. WooCommerce checks the chosen gateway against this
	 * list in the classic checkout (class-wc-checkout.php, validate_checkout()), the Store API checkout
	 * (Routes/V1/Checkout.php, get_request_payment_method()) and the order-pay form (class-wc-form-handler.php,
	 * pay_action()), so a posted gateway that is not listed is refused there too.
	 *
	 * When that leaves nothing (a card gateway that is not named here and bank transfer off), a voucher could not be sold
	 * at all: then only cash on delivery, the other pay-later gateways and cheque go, by id and by class (a cash on
	 * delivery or cheque gateway under another id is a subclass of WooCommerce's). Cash on delivery never comes back,
	 * not even when the allow-list filter names it. The My Account "Add payment method" page is left alone: saving a
	 * card there buys nothing.
	 *
	 * @param array $gateways Gateway id => gateway.
	 * @return array
	 */
	public static function prepaid_only( $gateways ) {
		if ( ! is_array( $gateways ) || ! $gateways || ( function_exists( 'is_add_payment_method_page' ) && is_add_payment_method_page() ) || ! self::buying_voucher() ) {
			return $gateways;
		}

		$listed = array_filter( $gateways, fn( $gateway, $id ) => self::allowed_gateway( $id ) && ! $gateway instanceof \WC_Gateway_COD, ARRAY_FILTER_USE_BOTH );

		if ( $listed ) {
			return $listed;
		}

		$rest = array_diff_key( $gateways, array_flip( array_merge( self::pay_later(), array( 'cheque' ) ) ) );

		return array_filter( $rest, fn( $gateway ) => ! $gateway instanceof \WC_Gateway_COD && ! $gateway instanceof \WC_Gateway_Cheque );
	}

	/**
	 * What the shopper reads above the payment methods while a voucher is bought.
	 *
	 * @return string Plain text.
	 */
	private static function notice_text() {
		if ( absint( get_query_var( 'order-pay' ) ) ) {
			return __( 'Your order contains a voucher. A voucher is paid in advance, so cash on delivery is not available. Choose bank transfer or card.', 'nashenski-commerce' );
		}

		return __( 'Your cart contains a voucher. A voucher is paid in advance, so cash on delivery is not available. Choose bank transfer or card.', 'nashenski-commerce' );
	}

	/**
	 * Actions woocommerce_review_order_before_payment (the classic checkout, once when the page loads) and
	 * woocommerce_pay_order_before_payment (the pay page): the sentence, as a WooCommerce notice.
	 */
	public static function print_notice() {
		if ( self::buying_voucher() ) {
			wc_print_notice( esc_html( self::notice_text() ), 'notice' );
		}
	}

	/**
	 * Filter render_block_woocommerce/checkout-payment-block: the same sentence, as the block checkout's own notice
	 * banner, in front of the payment methods. It is written when the page loads; a cart changed from the mini cart
	 * on the checkout page shows it after the next reload.
	 *
	 * @param mixed $content Markup of the payment block.
	 * @return mixed
	 */
	public static function block_notice( $content ) {
		if ( ! is_string( $content ) || '' === trim( $content ) || ! self::buying_voucher() ) {
			return $content;
		}

		return '<div class="wc-block-components-notice-banner is-info nashenski-voucher-notice" role="status"><div class="wc-block-components-notice-banner__content">' . esc_html( self::notice_text() ) . '</div></div>' . $content;
	}

	/**
	 * Order placing, classic and block checkout (Block_Checkout runs this callback too): a gateway that settles on
	 * delivery is refused for an order that buys a voucher, with its own sentence in place of WooCommerce's
	 * "Invalid payment method." for the same refusal.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function refuse_pay_later( $data, $errors ) {
		if ( in_array( (string) ( $data['payment_method'] ?? '' ), self::pay_later(), true ) && self::buying_voucher() ) {
			$errors->remove( 'payment' );
			$errors->add( 'nashenski_voucher_payment', esc_html__( 'A voucher is paid in advance, so cash on delivery is not available. Please choose another payment method.', 'nashenski-commerce' ) );
		}
	}

	/**
	 * The cart total after VAT, less what vouchers pay (each at most what is left to pay).
	 *
	 * @param float    $total Total.
	 * @param \WC_Cart $cart  Cart.
	 * @return float
	 */
	public static function cart_total( $total, $cart ) {
		$balances   = array();
		self::$paid = array();

		foreach ( $cart->get_coupons() as $code => $coupon ) {
			if ( self::is_voucher( $coupon ) ) {
				$balances[ $code ] = (float) $coupon->get_amount();
			}
		}

		if ( ! $balances ) {
			return $total;
		}

		self::$paid = Voucher::split( $total, $balances, wc_get_price_decimals() );

		return round( (float) $total - array_sum( self::$paid ), wc_get_price_decimals() );
	}

	/**
	 * Keeps what the cart pays with a voucher on the order's coupon line.
	 *
	 * @param \WC_Order_Item_Coupon $item   Coupon line.
	 * @param string                $code   Code.
	 * @param \WC_Coupon            $coupon Coupon.
	 */
	public static function coupon_line( $item, $code, $coupon ) {
		if ( self::is_voucher( $coupon ) ) {
			$item->update_meta_data( Voucher::PAID, self::$paid[ $code ] ?? 0 );
		}
	}

	/**
	 * The order's total is worked out from its lines, which leaves vouchers out: take them off again and
	 * keep each one's amount on its coupon line. This is also what keeps an admin recalculation right.
	 * A voucher the order already spent counts with what it took, so the amount does not shrink.
	 *
	 * @param bool      $and_taxes Taxes calculated.
	 * @param \WC_Order $order     Order.
	 */
	public static function order_total( $and_taxes, $order ) {
		$lines    = array();
		$balances = array();
		$spent    = (array) $order->get_meta( Woo_Credit::SPENT );

		foreach ( $order->get_items( 'coupon' ) as $item ) {
			if ( ! self::is_voucher_line( $item ) ) {
				continue;
			}

			$coupon                        = new \WC_Coupon( $item->get_code() );
			$lines[ $item->get_code() ]    = $item;
			$balances[ $item->get_code() ] = (float) $coupon->get_amount() + (float) ( $spent[ $coupon->get_code() ]['used'] ?? 0 );
		}

		if ( ! $lines ) {
			return;
		}

		$decimals = wc_get_price_decimals();
		$paid     = Voucher::split( $order->get_total(), $balances, $decimals );

		foreach ( $lines as $code => $item ) {
			$item->update_meta_data( Voucher::PAID, $paid[ $code ] );
		}

		// An order that already took its vouchers (on hold, edited): the balance changes by what the order
		// pays now less what it took. $balances holds balance plus taken, so the new amount is never above it.
		$changed = false;

		foreach ( $paid as $code => $now ) {
			$coupon = new \WC_Coupon( $code );
			$key    = $coupon->get_code();
			$took   = isset( $spent[ $key ]['used'] ) ? (float) $spent[ $key ]['used'] : null;

			if ( null === $took || ! $coupon->get_id() || abs( $now - $took ) < 0.005 ) {
				continue;
			}

			$coupon->set_amount( max( 0.0, round( $balances[ $code ] - $now, $decimals ) ) );
			$coupon->save();
			$spent[ $key ]['used'] = $now;
			$changed               = true;
		}

		if ( $changed ) {
			$order->update_meta_data( Woo_Credit::SPENT, $spent );
		}

		$order->set_total( round( (float) $order->get_total() - array_sum( $paid ), $decimals ) );
	}

	/**
	 * "Recalculate" on the order screen applies its coupons again: a voucher applies as nothing.
	 *
	 * @param \WC_Coupon            $coupon      Coupon object to apply.
	 * @param string                $code        Code.
	 * @param \WC_Order_Item_Coupon $coupon_item Coupon line.
	 * @return \WC_Coupon
	 */
	public static function no_recalculated_discount( $coupon, $code, $coupon_item ) {
		if ( $coupon && self::is_voucher_line( $coupon_item ) ) {
			$coupon->set_amount( 0 );
		}

		return $coupon;
	}

	/**
	 * The cart and checkout row of a voucher: what it pays, not a coupon.
	 *
	 * @param string     $label  Label.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string
	 */
	public static function cart_label( $label, $coupon ) {
		return self::is_voucher( $coupon ) ? esc_html( Voucher::paid_label( $coupon->get_code() ) ) : $label;
	}

	/**
	 * The amount of that row.
	 *
	 * @param string     $html   Amount html.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return string
	 */
	public static function cart_amount( $html, $coupon ) {
		return self::is_voucher( $coupon ) ? '-' . wc_price( self::cart_paid( $coupon ) ) : $html;
	}

	/**
	 * Rows of the order's totals (emails, My Account, thank-you page), before the payment method and the total.
	 *
	 * @param array     $rows  Total rows.
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public static function order_rows( $rows, $order ) {
		$paid = Voucher::paid_on( $order );

		if ( ! $paid ) {
			return $rows;
		}

		$out   = array();
		$added = false;

		foreach ( $rows as $key => $row ) {
			if ( ! $added && in_array( $key, array( 'payment_method', 'order_total' ), true ) ) {
				foreach ( $paid as $code => $amount ) {
					$out[ 'nashenski_voucher_' . sanitize_key( $code ) ] = array(
						'type'  => 'voucher',
						'label' => esc_html( Voucher::paid_label( $code ) ) . ':',
						'value' => '-' . wc_price( $amount, array( 'currency' => $order->get_currency() ) ),
					);
				}
				$added = true;
			}

			$out[ $key ] = $row;
		}

		return $out;
	}

	/**
	 * The order screen's totals: a row for each voucher.
	 *
	 * @param int $order_id Order id.
	 */
	public static function admin_rows( $order_id ) {
		$order = wc_get_order( $order_id );

		foreach ( $order ? Voucher::paid_on( $order ) : array() as $code => $amount ) {
			// The classes are WooCommerce's own for its totals table.
			printf( '<tr><td class="%1$s">%2$s:</td><td width="1%%"></td><td class="%3$s">-%4$s</td></tr>', 'label', esc_html( Voucher::paid_label( $code ) ), 'total', wp_kses_post( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) );
		}
	}

	/**
	 * Whether the classic cart holds vouchers only.
	 *
	 * @return bool
	 */
	private static function cart_is_only_vouchers() {
		$items = function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_cart() : array();

		foreach ( $items as $item ) {
			if ( ! self::is_product_id( $item['product_id'] ?? 0 ) ) {
				return false;
			}
		}

		return (bool) $items;
	}

	/**
	 * A cart of vouchers alone offers no company fields: selling a voucher gets no invoice.
	 *
	 * @param array $fields Checkout fields.
	 * @return array
	 */
	public static function no_company_fields( $fields ) {
		if ( isset( $fields['billing'] ) && self::cart_is_only_vouchers() ) {
			$fields['billing'] = array_diff_key( $fields['billing'], array_flip( array( 'billing_nashenski_is_company', 'billing_company', 'billing_nashenski_company_id', 'billing_vat_number', 'billing_nashenski_manager', 'billing_nashenski_company_town', 'billing_nashenski_company_address' ) ) );
		}

		return $fields;
	}

	/**
	 * The block checkout's rule for hiding the company box: every item of the cart is a voucher.
	 *
	 * @return array|false JSON Schema rule, false when nothing is sold as a voucher.
	 */
	public static function only_vouchers_rule() {
		$ids = array_values( array_map( 'intval', (array) get_option( self::IDS, array() ) ) );

		if ( ! $ids || ! Credit::enabled() ) {
			return false;
		}

		return array(
			'cart' => array(
				'properties' => array(
					'items' => array(
						'type'     => 'array',
						'minItems' => 1,
						'items'    => array( 'enum' => $ids ),
					),
				),
			),
		);
	}

	/**
	 * Plain-text money.
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	private static function money( $amount, $currency ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}
}
