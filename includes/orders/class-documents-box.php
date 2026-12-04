<?php
/**
 * The Documents box of the order screen.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Nashenski\Settings\Import_Sources;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the order's documents with their number, date and PDF links. The invoice is made through
 * WooCommerce's Order actions ("Issue the invoice").
 */
class Documents_Box {
	/**
	 * Registers the box.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_boxes' ) );
		add_filter( 'is_protected_meta', array( __CLASS__, 'protect_meta' ), 10, 3 );
	}

	/**
	 * Keeps the plugin's own order keys without an underscore (document numbers of 0.21 orders, the
	 * own program mark) out of the Custom Fields box, on the legacy and the HPOS order screen.
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $meta_key     Meta key.
	 * @param string $meta_type    Meta type: post (legacy screen) or order (HPOS screen).
	 * @return bool
	 */
	public static function protect_meta( $is_protected, $meta_key, $meta_type = '' ) {
		return $is_protected || ( in_array( $meta_type, array( 'post', 'order' ), true ) && 0 === strpos( (string) $meta_key, 'nashenski_' ) );
	}

	/**
	 * Adds the box on the order screen (HPOS or legacy).
	 */
	public static function register_boxes() {
		$screen = OrderUtil::custom_orders_table_usage_is_enabled() ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box( 'nashenski_pdf-box', __( 'Order documents', 'nashenski-commerce' ), array( __CLASS__, 'print_documents_box' ), array( $screen ), 'side', 'high' );
	}

	/**
	 * Prints the box: one row per document, then the invoice still to make or why documents wait.
	 *
	 * @param \WC_Order|\WP_Post $post Order (HPOS) or post (legacy).
	 */
	public static function print_documents_box( $post ) {
		$order  = $post instanceof \WC_Order ? $post : wc_get_order( $post->ID );
		$files  = \Nashenski\Documents\Order_Files::order_files( $order );
		$paused = Import_Sources::n18_paused();
		$todo   = ! $paused && \Nashenski\Documents\Order_Files::documents_on() && ! $order->get_meta( '_nashenski_invoice_file' );

		if ( $files || $todo ) {
			echo '<ul class="nashenski-docs">';

			foreach ( $files as $file ) {
				echo '<li><span class="nashenski-docs__name">' . esc_html( $file['name'] ) . '</span><span class="nashenski-docs__links">';
				echo '<a target="_blank" href="' . esc_url( $file['file_url'] ) . '" aria-label="' . esc_attr( $file['name'] . ' PDF' ) . '">' . esc_html__( 'PDF', 'nashenski-commerce' ) . '</a>';

				if ( $file['file_url_en'] ) {
					echo '<a target="_blank" href="' . esc_url( $file['file_url_en'] ) . '" lang="en" aria-label="' . esc_attr( $file['name'] . ' EN' ) . '">' . esc_html__( 'EN', 'nashenski-commerce' ) . '</a>';
				}

				echo '</span><small>' . esc_html( self::file_details( $order, $file ) ) . '</small></li>';
			}

			if ( $todo ) {
				echo '<li><span class="nashenski-docs__name">' . esc_html__( 'Invoice', 'nashenski-commerce' ) . '</span>';
				self::invoice_number_field( $order );
				echo '<small>' . esc_html__( 'Not made yet. Use Order actions.', 'nashenski-commerce' ) . '</small></li>';
			}

			echo '</ul>';
		} elseif ( ! $paused ) {
			echo '<p class="nashenski-note">' . esc_html__( 'No documents yet.', 'nashenski-commerce' ) . '</p>';
		}

		if ( $paused ) {
			echo '<p class="nashenski-documents-paused"><strong>' . esc_html( Import_Sources::paused_reason() ) . '</strong></p>';
		}
	}

	/**
	 * The number "Issue the invoice" in Order actions gives the invoice, with the order's own number or
	 * the next one as its placeholder. Left empty, the numbering picks the number, as the order action
	 * did in a89deee; a typed one takes Numbering::manual(). Document_Actions::issue_invoice() reads it
	 * (FluentCart's Documents box, Fluent_Documents, prints it too).
	 *
	 * @param \WC_Order|\Nashenski\Store\Fluent_Order $order Order.
	 */
	public static function invoice_number_field( $order ) {
		$next = '';

		foreach ( array( $order->get_meta( '_nashenski_invoice_number' ), \Nashenski\Core\Settings::single( 'counter_receipt' ), $order->get_meta( '_nashenski_receipt_number' ), \Nashenski\Core\Settings::single( 'counter_invoice' ) ) as $candidate ) {
			if ( $candidate ) {
				$next = $candidate;
				break;
			}
		}

		echo '<span class="nashenski-docs__links"><label for="nashenski_invoice_number" class="screen-reader-text">' . esc_html__( 'Invoice number', 'nashenski-commerce' ) . '</label>';
		echo '<input type="text" id="nashenski_invoice_number" name="nashenski_invoice_number" value="" placeholder="' . esc_attr( max( 1, (int) $next ) ) . '" inputmode="numeric" pattern="[0-9]{1,10}" maxlength="10" size="10">';
		wp_nonce_field( 'nashenski_make_invoice', 'nashenski_make_invoice_nonce', false );
		echo '</span>';
	}

	/**
	 * Number and date of a file's document, read from the order or refund its link names.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $file  A file of Order_Files::order_files().
	 * @return string
	 */
	private static function file_details( $order, $file ) {
		parse_str( (string) wp_parse_url( (string) $file['file_url'], PHP_URL_QUERY ), $args );

		$record  = empty( $args['order'] ) ? false : wc_get_order( absint( $args['order'] ) );
		$record  = $record ? $record : $order;
		$meta    = (string) ( $file['meta'] ?? '' );
		$invoice = false !== strpos( $meta, 'invoice' ) || false !== strpos( $meta, 'credit_note' );
		$number  = '';

		// An invoice or credit note has its own number only with the separate invoice counter.
		foreach ( array( $invoice ? '_nashenski_invoice_number' : '', '_nashenski_refund_number', '_nashenski_receipt_number' ) as $key ) {
			$number = '' === $key ? '' : (string) $record->get_meta( $key );

			if ( '' !== $number ) {
				break;
			}
		}

		$issued = false !== strpos( $meta, 'invoice' ) ? (string) $record->get_meta( '_nashenski_invoice_date' ) : '';
		$date   = wc_format_datetime( '' !== $issued ? wc_string_to_datetime( $issued ) : $record->get_date_created() );

		return implode( ' · ', array_filter( array( $number, $date ) ) );
	}
}
