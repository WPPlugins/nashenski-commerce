<?php
/**
 * Sales documents of FluentCart orders.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Orders\Document_Actions;
use Nashenski\Orders\Documents_Box;
use Nashenski\Settings\Import_Sources;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * Makes our documents for FluentCart orders at FluentCart's own moments (docs/plans/fluentcart-f8.md), with
 * the same Order_Files steps WooCommerce orders take: issue on "order created" = cash on delivery placed or
 * an order paid; "order completed" = FluentCart's completed status; credit notes when FluentCart refunds.
 * Adds a "Documents" box with the files, "Issue the invoice" and "Make documents again" to FluentCart's order
 * page (Document_Actions on WooCommerce). Every event handler catches and logs: these
 * hooks run inside FluentCart's checkout, payment and refund requests.
 */
class Fluent_Documents {

	/** The admin-post action of "Make documents again". */
	const REMAKE = 'nashenski_fluent_documents_remake';

	/** The admin-post action of "Issue the invoice". */
	const INVOICE = 'nashenski_fluent_invoice_create';

	/**
	 * Hooks into FluentCart (FluentCart active).
	 */
	public static function start() {
		add_action( 'fluent_cart/order_placed_offline', array( __CLASS__, 'placed' ), 20 );
		add_action( 'fluent_cart/order_paid', array( __CLASS__, 'paid' ), 20 );
		add_action( 'fluent_cart/order_status_changed_to_completed', array( __CLASS__, 'completed' ), 20 );
		add_action( 'fluent_cart/order_refunded', array( __CLASS__, 'refunded' ), 20 );
		add_filter( 'fluent_cart/widgets/single_order_page', array( __CLASS__, 'widget' ), 10, 2 );
		add_action( 'admin_post_' . self::REMAKE, array( __CLASS__, 'remake' ) );
		add_action( 'admin_post_' . self::INVOICE, array( __CLASS__, 'issue' ) );
		Fluent_Customer::start();

		// With WooCommerce, Storage is already up (Commerce::start_parts()); without it only the download link and the media hiding are needed.
		if ( Shops::fluent_only() ) {
			add_action( 'admin_post_' . Storage::ACTION, array( Storage::class, 'download' ) );
			add_action( 'admin_post_nopriv_' . Storage::ACTION, array( Storage::class, 'download' ) );
			add_action( 'pre_get_posts', array( Storage::class, 'hide_from_media_library' ) );
			add_filter( 'ajax_query_attachments_args', array( Storage::class, 'hide_from_media_grid' ) );
			add_filter( 'posts_where', array( Storage::class, 'hide_documents_where' ), 10, 2 );
		}
	}

	/**
	 * The fc- id of the order in a FluentCart event, or ''.
	 *
	 * @param mixed $data Event data (order model under "order").
	 * @return string
	 */
	private static function order_id( $data ) {
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$id    = is_object( $model ) ? (int) $model->id : 0;

		return $id > 0 ? Orders::PREFIX . $id : '';
	}

	/**
	 * Runs a step and logs what fails, so FluentCart's own request goes on.
	 *
	 * @param callable $step Step.
	 */
	private static function quietly( $step ) {
		try {
			$step();
		} catch ( \Throwable $e ) {
			Shop::log( 'FluentCart documents: ' . $e->getMessage() );
		}
	}

	/**
	 * Action fluent_cart/order_placed_offline: a cash on delivery order gets its documents, when they are
	 * issued as the order is made.
	 *
	 * @param array $data FluentCart's event data.
	 */
	public static function placed( $data ) {
		$id = self::order_id( $data );

		if ( '' !== $id && Order_Files::default_trigger() ) {
			self::quietly( fn() => Order_Files::make_documents( $id ) );
		}
	}

	/**
	 * Action fluent_cart/order_paid: a paid order gets its documents (issued as the order is made); one that
	 * has them already is made again with the payment's transaction id, under the same numbers.
	 *
	 * @param array $data FluentCart's event data.
	 */
	public static function paid( $data ) {
		$id = self::order_id( $data );

		if ( '' === $id || ! Order_Files::default_trigger() ) {
			return;
		}

		self::quietly(
			function () use ( $id ) {
				$order = Orders::get( $id );

				if ( $order && $order->get_meta( '_nashenski_receipt_file' ) ) {
					Order_Files::refresh_when_paid( $id );
				} else {
					Order_Files::make_documents( $id );
				}
			}
		);
	}

	/**
	 * Action fluent_cart/order_status_changed_to_completed: documents issued when the order is completed.
	 *
	 * @param array $data FluentCart's event data.
	 */
	public static function completed( $data ) {
		$id = self::order_id( $data );

		if ( '' !== $id && ! Order_Files::default_trigger() ) {
			self::quietly( fn() => Order_Files::make_documents( $id ) );
		}
	}

	/**
	 * Action fluent_cart/order_refunded: the refund's order document, and its credit note when the order
	 * has an invoice.
	 *
	 * @param array $data FluentCart's event data (the refund transaction under "transaction").
	 */
	public static function refunded( $data ) {
		$id          = self::order_id( $data );
		$transaction = is_array( $data ) ? ( $data['transaction'] ?? null ) : null;
		$refund      = is_object( $transaction ) ? (int) $transaction->id : 0;

		if ( '' !== $id && $refund > 0 ) {
			self::quietly( fn() => Order_Files::make_refund_documents( $id . '-r' . $refund, $id ) );
		}
	}

	/**
	 * Filter fluent_cart/widgets/single_order_page: the "Documents" box on FluentCart's order page, with
	 * the files of the order and its refunds, why documents are paused, "Issue the invoice" (with the number
	 * field while the order has no invoice) and "Make documents again".
	 *
	 * @param array $widgets Widgets.
	 * @param array $data    Page data, FluentCart's order under "order".
	 * @return array
	 */
	public static function widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! Orders::may_view_fluent() || ! is_object( $model ) || ! (int) $model->id ) {
			return $widgets;
		}

		$order = new Fluent_Order( $model );
		$items = '';

		foreach ( Order_Files::order_files( $order ) as $file ) {
			$items .= sprintf(
				'<li><a href="%1$s" target="_blank" rel="noopener">%2$s</a>%3$s</li>',
				esc_url( $file['file_url'] ),
				esc_html( $file['name'] ),
				'' !== $file['file_url_en'] ? sprintf( ' (<a href="%1$s" target="_blank" rel="noopener">%2$s</a>)', esc_url( $file['file_url_en'] ), esc_html__( 'English', 'nashenski-commerce' ) ) : ''
			);
		}

		$content = '' !== $items ? '<ul class="nashenski-fluent-documents">' . $items . '</ul>' : '<p>' . esc_html__( 'No documents yet.', 'nashenski-commerce' ) . '</p>';
		$paused  = Import_Sources::n18_paused();

		if ( $paused ) {
			$content .= '<p class="nashenski-documents-paused"><strong>' . esc_html( Import_Sources::paused_reason() ) . '</strong></p>';
		}

		// "Issue the invoice" as in WooCommerce's Order actions; the number field as its Documents box shows it, while the order has no invoice.
		if ( self::may_remake() && Order_Files::documents_on() ) {
			ob_start();

			if ( ! $paused && ! $order->get_meta( '_nashenski_invoice_file' ) ) {
				// WooCommerce's box names the row "Invoice"; here the field needs a visible label of its own.
				echo '<label for="nashenski_invoice_number">' . esc_html__( 'Invoice number (empty: the next one)', 'nashenski-commerce' ) . '</label> ';
				Documents_Box::invoice_number_field( $order );
			} else {
				wp_nonce_field( 'nashenski_make_invoice', 'nashenski_make_invoice_nonce', false );
			}

			$content .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>'
				. '<input type="hidden" name="action" value="' . esc_attr( self::INVOICE ) . '">'
				. '<input type="hidden" name="order" value="' . esc_attr( (string) $order->get_id() ) . '">'
				. ob_get_clean()
				. ' <button type="submit" class="el-button el-button--small">' . esc_html__( 'Issue the invoice', 'nashenski-commerce' ) . '</button></p></form>';
		}

		if ( self::may_remake() ) {
			$content .= sprintf(
				'<p><a class="el-button el-button--small" href="%1$s">%2$s</a></p>',
				esc_url(
					add_query_arg(
						array(
							'action'   => self::REMAKE,
							'order'    => $order->get_id(),
							'_wpnonce' => wp_create_nonce( self::REMAKE ),
						),
						admin_url( 'admin-post.php' )
					)
				),
				esc_html__( 'Make documents again', 'nashenski-commerce' )
			);
		}

		$widgets[] = array(
			'type'    => 'html',
			'title'   => __( 'Documents', 'nashenski-commerce' ),
			'content' => $content,
		);

		return $widgets;
	}

	/**
	 * Whether the user may make documents again: FluentCart's right to change orders.
	 *
	 * @return bool
	 */
	private static function may_remake() {
		return \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'orders/manage_statuses' );
	}

	/**
	 * Admin-post "Make documents again", back to FluentCart's order page.
	 */
	public static function remake() {
		self::back_to_order( self::remake_request() );
	}

	/**
	 * The work of remake(): the order's documents and its refunds' again, under their numbers. Refused (403)
	 * without the nonce or the right; while documents are paused or the data update runs, the reason goes
	 * to the order's activity log, as WooCommerce shows it above the order.
	 *
	 * @return string The fc- id of the order.
	 */
	public static function remake_request() {
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::REMAKE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$id    = isset( $_GET['order'] ) ? Orders::from_request( sanitize_key( wp_unslash( $_GET['order'] ) ) ) : 0;
		$order = is_string( $id ) && self::may_remake() ? Orders::get( $id ) : false;

		if ( ! $order ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$reason = Document_Actions::refusal();

		if ( '' !== $reason ) {
			$order->add_order_note( $reason );
		} else {
			Order_Files::make_documents( $id );
		}

		return $id;
	}

	/**
	 * Admin-post "Issue the invoice", back to FluentCart's order page.
	 */
	public static function issue() {
		self::back_to_order( self::invoice_request() );
	}

	/**
	 * The work of issue(): WooCommerce's "Issue the invoice" (Document_Actions::issue_invoice(), with the
	 * typed number) for a FluentCart order. Refused (403) without the nonce, the right or documents on; what
	 * is refused or fails goes to the order's activity log.
	 *
	 * @return string The fc- id of the order.
	 */
	public static function invoice_request() {
		$nonce = isset( $_POST['nashenski_make_invoice_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nashenski_make_invoice_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'nashenski_make_invoice' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$id    = isset( $_POST['order'] ) ? Orders::from_request( sanitize_key( wp_unslash( $_POST['order'] ) ) ) : 0;
		$order = is_string( $id ) && self::may_remake() && Order_Files::documents_on() ? Orders::get( $id ) : false;

		if ( ! $order ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$error = Document_Actions::issue_invoice( $order );

		if ( '' !== $error ) {
			$order->add_order_note( $error );
		}

		return $id;
	}

	/**
	 * Back to FluentCart's page of the order.
	 *
	 * @param string $id The fc- id of the order.
	 */
	private static function back_to_order( $id ) {
		wp_safe_redirect( admin_url( 'admin.php?page=fluent-cart#/orders/' . substr( $id, strlen( Orders::PREFIX ) ) . '/view' ) );
		exit;
	}
}
