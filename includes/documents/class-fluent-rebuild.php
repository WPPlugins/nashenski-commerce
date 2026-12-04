<?php
/**
 * Rebuilds documents of typed FluentCart order numbers.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Orders\Document_Actions;
use Nashenski\Store\Orders;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * The Data exports tile and AJAX action that rebuild FluentCart order documents.
 */
class Fluent_Rebuild {

	/** The admin-ajax action. */
	const ACTION = 'nashenski_export_run_fluent_rebuild';

	/** The most orders one request may rebuild: a page of WooCommerce's orders list, which fits the default time limit. */
	const LIMIT = 20;

	/**
	 * Hooks the AJAX action while FluentCart is active.
	 */
	public static function start() {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Prints the Data exports tile for users who may change FluentCart orders, with the shared Data exports nonce.
	 */
	public static function box() {
		if ( ! Shops::has_fluent() || ! self::may_remake() ) {
			return;
		}

		$id = 'nashenski-export-' . self::ACTION . '-orders';
		/* translators: %d: maximum number of orders in one request. */
		$note = sprintf( __( 'Makes the documents of these orders again, under their numbers. Type the order numbers after # in FluentCart, not invoice numbers. Up to %d, separated by commas, spaces or new lines.', 'nashenski-commerce' ), self::LIMIT );
		?>
		<div class="nashenski-tile nashenski-export-box" data-action="<?php echo esc_attr( self::ACTION ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'nashenski_export_run' ) ); ?>">
			<h3 class="nashenski-export-box__title"><?php esc_html_e( 'Rebuild PDFs of FluentCart orders', 'nashenski-commerce' ); ?></h3>
			<p class="nashenski-tile__note" id="<?php echo esc_attr( $id . '-note' ); ?>"><?php echo esc_html( $note ); ?></p>
			<p class="nashenski-export-box__run">
				<label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Order numbers', 'nashenski-commerce' ); ?></label>
				<textarea id="<?php echo esc_attr( $id ); ?>" data-field="orders" rows="3" aria-describedby="<?php echo esc_attr( $id . '-note' ); ?>"></textarea>
				<button type="button" class="button button-primary nashenski-export-box__submit"><?php esc_html_e( 'Rebuild PDFs', 'nashenski-commerce' ); ?></button>
				<span class="spinner"></span>
			</p>
			<div class="nashenski-export-box__result" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * Whether the user has FluentCart's right to change orders.
	 *
	 * @return bool
	 */
	private static function may_remake() {
		return \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'orders/manage_statuses' );
	}

	/**
	 * Rebuilds the documents of the typed FluentCart orders and reports each result.
	 */
	public static function handle() {
		$denied = array( 'message' => __( 'You are not allowed to do this.', 'nashenski-commerce' ) );

		if ( ! check_ajax_referer( 'nashenski_export_run', 'nonce', false ) ) {
			wp_send_json_error( $denied, 403 );
		}

		if ( ! current_user_can( Shops::capability() ) ) {
			wp_send_json_error( $denied, 403 );
		}

		if ( ! self::may_remake() ) {
			wp_send_json_error( $denied, 403 );
		}

		$reason = Document_Actions::refusal();

		if ( '' !== $reason ) {
			wp_send_json_error( array( 'message' => esc_html( $reason ) ) );
		}

		$typed = '';

		if ( isset( $_POST['nashenski_order_numbers'] ) && is_scalar( $_POST['nashenski_order_numbers'] ) ) {
			$typed = wp_kses_post( wp_unslash( $_POST['nashenski_order_numbers'] ) );

			// kses drops a lone "<" with all after it, unknown tags and control characters: "12<34" or "1<x>2" must not become order 12.
			if ( ! hash_equals( $typed, (string) wp_unslash( $_POST['nashenski_order_numbers'] ) ) ) {
				wp_send_json_error( array( 'message' => __( 'Type only order numbers, separated by commas, spaces or new lines. Nothing was made.', 'nashenski-commerce' ) ) );
			}
		}

		$numbers = array();
		$bad     = array();

		// Whole tokens only: a date, refund id or padded document number must never become order numbers, as new N-18 numbers cannot be taken back.
		foreach ( preg_split( '/[\s,]+/', $typed, -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
			if ( ! preg_match( '/^#?([1-9][0-9]{0,9})$/', $token, $match ) ) {
				$bad[] = $token;
			} elseif ( ! in_array( $match[1], $numbers, true ) ) {
				$numbers[] = $match[1];
			}
		}

		if ( $bad ) {
			/* translators: %s: the typed words that are not order numbers. */
			wp_send_json_error( array( 'message' => esc_html( sprintf( __( 'These are not order numbers: %s. Nothing was made.', 'nashenski-commerce' ), implode( ', ', $bad ) ) ) ) );
		}

		if ( ! $numbers ) {
			wp_send_json_error( array( 'message' => __( 'Type at least one order number.', 'nashenski-commerce' ) ) );
		}

		if ( count( $numbers ) > self::LIMIT ) {
			/* translators: %d: maximum number of orders in one request. */
			wp_send_json_error( array( 'message' => sprintf( __( 'Up to %d orders at a time.', 'nashenski-commerce' ), self::LIMIT ) ) );
		}

		$lines = array();

		foreach ( $numbers as $number ) {
			$order = Orders::get( Orders::PREFIX . $number );

			if ( ! $order ) {
				/* translators: %s: FluentCart order number. */
				$lines[] = sprintf( __( 'Order #%s: not found.', 'nashenski-commerce' ), $number );
				continue;
			}

			// FluentCart's screens may show the invoice number in place of the id: name both so staff see which order was hit.
			$invoice = (string) $order->model()->invoice_no;
			$label   = '' !== $invoice && $invoice !== $number ? $number . ' (' . $invoice . ')' : $number;

			if ( Order_Files::make_documents( $order->get_id() ) ) {
				/* translators: %s: FluentCart order number, with its invoice number in brackets when that differs. */
				$lines[] = sprintf( __( 'Order #%s: PDFs rebuilt.', 'nashenski-commerce' ), $label );
			} else {
				/* translators: %s: FluentCart order number, with its invoice number in brackets when that differs. */
				$lines[] = sprintf( __( 'Order #%s: PDFs not rebuilt. See the order\'s activity.', 'nashenski-commerce' ), $label );
			}
		}

		$items = array_map( static fn( $line ) => '<li>' . esc_html( $line ) . '</li>', $lines );

		wp_send_json_success( array( 'message' => '<ul>' . implode( '', $items ) . '</ul>' ) );
	}
}
