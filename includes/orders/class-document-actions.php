<?php
/**
 * When documents are made, and the document actions of the order screens.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Nashenski\Settings\Import_Sources;
use Nashenski\Documents\Tax_Invoice;
use Nashenski\Documents\Numbering;

defined( 'ABSPATH' ) || exit;

/**
 * Document hooks of checkout, payments, status changes and refunds; order actions, the bulk action,
 * "Make invoice" and the customer's files.
 */
class Document_Actions {
	/**
	 * Registers the hooks (the trigger setting is read once).
	 */
	public function __construct() {
		$trigger = (string) \Nashenski\Core\Settings::get( 'documents', 'issue_on' );

		add_action( 'woocommerce_checkout_order_processed', array( \Nashenski\Documents\Order_Files::class, 'make_proforma' ), 100 );

		if ( \Nashenski\Documents\Order_Files::default_trigger() ) {
			add_action( 'woocommerce_checkout_order_processed', array( \Nashenski\Documents\Order_Files::class, 'make_documents' ), 100 );

			// A bank transfer invoice is made when the order is paid, before WooCommerce's email of that status.
			foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_order_status_completed', 'woocommerce_payment_complete', 'woocommerce_order_status_changed' ) as $paid_hook ) {
				add_action( $paid_hook, array( \Nashenski\Documents\Order_Files::class, 'generate_invoice_when_paid' ), 100 );
			}

			// A card payment completes after checkout: the documents made then get its transaction id.
			add_action( 'woocommerce_payment_complete', array( \Nashenski\Documents\Order_Files::class, 'refresh_when_paid' ), 110 );
		} elseif ( 'order_completed' === $trigger ) {
			// Before WooCommerce builds the completed email, so it carries the files.
			add_action( 'woocommerce_order_status_completed_notification', array( \Nashenski\Documents\Order_Files::class, 'make_documents' ), 5 );
		}

		// Refunds: WooCommerce deletes a refund when this hook throws, so the callback catches everything.
		foreach ( array( 'woocommerce_order_partially_refunded', 'woocommerce_order_fully_refunded' ) as $refunded ) {
			add_action( $refunded, array( self::class, 'on_refund_created' ), 5, 2 );
		}

		// Order screen: the actions menu and the customer's files.
		add_filter( 'woocommerce_order_actions', array( self::class, 'list_order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_nashenski_documents_remake', array( self::class, 'run_order_action' ) );
		add_action( 'woocommerce_order_action_nashenski_invoice_create', array( self::class, 'on_invoice_action' ) );
		add_action( 'woocommerce_order_details_after_customer_details', array( self::class, 'list_invoice_download' ) );

		// Orders list: the bulk action of the list in use (HPOS or posts) and its notice.
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( self::class, 'list_bulk_actions' ) );
			add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( self::class, 'run_bulk_remake' ), 10, 3 );
		} else {
			add_filter( 'bulk_actions-edit-shop_order', array( self::class, 'list_bulk_actions' ) );
			add_filter( 'handle_bulk_actions-edit-shop_order', array( self::class, 'run_bulk_remake' ), 10, 3 );
		}

		add_action( 'admin_notices', array( self::class, 'notify_bulk_remake' ) );
	}

	/**
	 * Adds "Rebuild PDFs" to the bulk actions of the orders list (not while documents are paused
	 * or the data update runs).
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function list_bulk_actions( $actions ) {
		return '' !== self::refusal() ? $actions : array_merge( $actions, array( 'nashenski_documents_remake' => __( 'Rebuild PDFs', 'nashenski-commerce' ) ) );
	}

	/**
	 * Runs the bulk action and returns to the list with the notice values.
	 *
	 * @param string $redirect_to Return URL.
	 * @param string $action      Bulk action.
	 * @param int[]  $ids         Order ids.
	 * @return string
	 */
	public static function run_bulk_remake( $redirect_to, $action, $ids ) {
		if ( 'nashenski_documents_remake' === $action ) {
			$paused = '' !== self::refusal();

			if ( ! $paused ) {
				array_map( array( \Nashenski\Documents\Order_Files::class, 'make_documents' ), $ids );
			}

			$redirect_to = \Nashenski\Core\Request::notice_url( $paused ? add_query_arg( 'nashenski_regenerate_paused', 1, $redirect_to ) : add_query_arg( 'nashenski_regenerated', count( $ids ), $redirect_to ) );
		}

		return $redirect_to;
	}

	/**
	 * The notice after the bulk action, on the orders list.
	 */
	public static function notify_bulk_remake() {
		$screen = get_current_screen();

		if ( ! $screen || ! in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order' ), true ) ) {
			return;
		}

		if ( \Nashenski\Core\Request::notice_arg( 'nashenski_regenerate_paused' ) ) {
			$reason = self::refusal();
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( '' !== $reason ? $reason : Import_Sources::paused_reason() ) . '</p></div>';
		}

		$count = \Nashenski\Core\Request::notice_arg( 'nashenski_regenerated' );

		if ( '' !== $count ) {
			$count = absint( $count );
			/* translators: %s: number of orders */
			$text = sprintf( _n( 'Documents of %s order were regenerated.', 'Documents of %s orders were regenerated.', $count, 'nashenski-commerce' ), $count );

			echo '<div class="notice notice-success is-dismissible">' . wp_kses_post( wpautop( $text ) ) . '</div>';
		}
	}

	/**
	 * Links to the invoice and credit note files on the customer's order page.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function list_invoice_download( $order ) {
		$labels = array(
			'_nashenski_invoice_file'          => __( 'Download the invoice', 'nashenski-commerce' ),
			'_nashenski_invoice_copy_file'     => __( 'Download the invoice copy', 'nashenski-commerce' ),
			'_nashenski_credit_note_file'      => __( 'Download the credit note', 'nashenski-commerce' ),
			'_nashenski_credit_note_copy_file' => __( 'Download the credit note copy', 'nashenski-commerce' ),
		);

		echo '<div class="nashenski-docs__files">';

		foreach ( \Nashenski\Documents\Order_Files::order_files( $order ) as $file ) {
			if ( ! isset( $labels[ $file['meta'] ] ) ) {
				continue;
			}

			echo '<p><a target="_blank" href="' . esc_url( $file['file_url'] ) . '" class="nashenski-ui button nashenski-docs__button">' . esc_html( $labels[ $file['meta'] ] ) . '</a>';

			if ( $file['file_url_en'] ) {
				echo ' <a target="_blank" href="' . esc_url( $file['file_url_en'] ) . '" class="nashenski-ui button nashenski-docs__button" lang="en">' . esc_html__( 'English', 'nashenski-commerce' ) . '</a>';
			}

			echo '</p>';
		}

		echo '</div>';
	}

	/**
	 * Adds "Issue the invoice" (documents on) and "Rebuild PDFs" to the order actions; none for a subscription.
	 *
	 * @param array          $actions Order actions.
	 * @param \WC_Order|null $order   Order.
	 * @return array
	 */
	public static function list_order_actions( $actions, $order = null ) {
		$ours = array();

		// A subscription has no documents of its own.
		if ( ! ( $order instanceof \WC_Order && 'shop_subscription' === $order->get_type() ) ) {
			$ours = array_filter(
				array(
					'nashenski_invoice_create'   => \Nashenski\Documents\Order_Files::documents_on() ? __( 'Issue the invoice', 'nashenski-commerce' ) : '',
					'nashenski_documents_remake' => __( 'Rebuild PDFs', 'nashenski-commerce' ),
				)
			);
		}

		return array_merge( $actions, $ours );
	}

	/**
	 * "Rebuild PDFs" on the order screen.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function run_order_action( $order ) {
		if ( ! self::refused_while_paused() ) {
			\Nashenski\Documents\Order_Files::make_documents( $order->get_id() );
		}
	}

	/**
	 * "Issue the invoice" on the order screen, with the number typed in the Documents box when it
	 * shows one. A failure (numbering) shows on the screen and in the log.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function on_invoice_action( $order ) {
		if ( ! current_user_can( 'edit_shop_orders' ) || self::refused_while_paused() ) {
			return;
		}

		try {
			// No field or an empty one: the numbering picks the number, so a shared counter gives one number per order.
			$number = \Nashenski\Core\Request::checked( 'nashenski_invoice_number', '', 'nashenski_make_invoice_nonce', 'nashenski_make_invoice' );
			$error  = '' === $number ? '' : self::invoice_as_reference( $order, is_string( $number ) ? $number : '' );

			if ( '' !== $error ) {
				\WC_Admin_Meta_Boxes::add_error( $error );
				return;
			}

			( new Tax_Invoice( $order ) )->write_pdf();
		} catch ( \Throwable $e ) {
			self::screen_failure( $order->get_id(), $e );
		}
	}

	/**
	 * While documents are paused for the old N-18 plugin or wait for the data update, says why on
	 * the order screen.
	 *
	 * @return bool Whether documents are refused now.
	 */
	private static function refused_while_paused() {
		$reason = self::refusal();

		if ( '' !== $reason ) {
			\WC_Admin_Meta_Boxes::add_error( $reason );
		}

		return '' !== $reason;
	}

	/**
	 * Why documents cannot be made now: paused for the old N-18 plugin, or the data update runs.
	 *
	 * @return string The reason, '' when they can.
	 */
	private static function refusal() {
		if ( Import_Sources::n18_paused() ) {
			return Import_Sources::paused_reason();
		}

		return \Nashenski\Upgrade\Upgrade::ready() ? '' : \Nashenski\Upgrade\Upgrade::blocked_notice();
	}

	/**
	 * Saves a typed invoice number: '' when done, else the error.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $number Number.
	 * @return string
	 * @throws \RuntimeException When numbering is paused or the lock is not taken.
	 */
	public static function invoice_as_reference( $order, $number ) {
		if ( ! preg_match( '/^\d{1,10}$/', (string) $number ) || 0 === (int) $number ) {
			return __( 'The invoice number must be 1 to 10 digits.', 'nashenski-commerce' );
		}

		return Numbering::manual( $order, $number );
	}

	/**
	 * The documents of a new refund. Nothing may be thrown here: WooCommerce would delete the refund.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public static function on_refund_created( $order_id, $refund_id ) {
		try {
			\Nashenski\Documents\Order_Files::make_refund_documents( $refund_id, $order_id );
		} catch ( \Throwable $e ) {
			\Nashenski\Documents\Order_Files::log_failure( $order_id, wc_get_order( $order_id ), sprintf( 'Refund documents for order #%s were not generated: %s', $order_id, $e->getMessage() ), $e->getMessage() );
		}
	}

	/**
	 * A failure on the order screen: logged and shown above the order.
	 *
	 * @param int        $order_id Order id.
	 * @param \Throwable $error    The error.
	 */
	private static function screen_failure( $order_id, $error ) {
		wc_get_logger()->error( sprintf( 'Invoice for order #%s was not generated: %s', $order_id, $error->getMessage() ), array( 'source' => 'nashenski' ) );
		/* translators: %s: the error */
		\WC_Admin_Meta_Boxes::add_error( sprintf( __( 'Some documents were not generated: %s', 'nashenski-commerce' ), $error->getMessage() ) );
	}
}
