<?php
/**
 * WooCommerce Subscriptions: renewals get their own number and documents.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Documents\Mode;
use Nashenski\Documents\Numbering;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps document numbers, files, dates and marks from being copied to a renewal, and numbers a renewal.
 */
class Renewal_Numbers {
	/**
	 * Document meta that is never copied (the file metas match a pattern, see drop_document_data()).
	 */
	const DROPPED = array( Mode::OUT_OF_NRA, \Nashenski\Documents\Order_Files::PAUSED_META, '_nashenski_receipt_number', '_nashenski_refund_number', '_nashenski_invoice_number', '_nashenski_invoice_date', '_nashenski_credit_note_date' );

	/**
	 * Registers the hooks (they only fire with WooCommerce Subscriptions).
	 */
	public function __construct() {
		foreach ( array( 'woocommerce_checkout_subscription_created', 'woocommerce_subscription_renewal_payment_complete' ) as $created ) {
			add_action( $created, array( self::class, 'on_subscription_made' ), 20, 2 );
		}

		// The data WooCommerce Subscriptions copies to renewals, new subscriptions and resubscriptions.
		foreach ( array( 'wc_subscriptions_renewal_order_data', 'wc_subscriptions_subscription_data', 'wc_subscriptions_resubscribe_order_data' ) as $copied ) {
			add_filter( $copied, array( self::class, 'drop_document_data' ) );
		}
	}

	/**
	 * Data copied to a renewal, without the document data. A copied file id would make the renewal
	 * delete the earlier order's PDF when it saves its own.
	 *
	 * @param mixed $data Meta key => value.
	 * @return mixed
	 */
	public static function drop_document_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( array_keys( $data ) as $key ) {
			if ( in_array( $key, self::DROPPED, true ) || preg_match( '/^_nashenski_(receipt|invoice|invoice_copy|proforma|refund|credit_note|credit_note_copy)_file(_en)?$/', (string) $key ) ) {
				unset( $data[ $key ] );
			}
		}

		return $data;
	}

	/**
	 * A renewal: its own number, then its documents. When numbering fails the copied number is
	 * removed, so "Rebuild PDFs" numbers it later; during the data update its documents wait for it.
	 *
	 * @param mixed     $subscription Subscription (unused).
	 * @param \WC_Order $order        Order.
	 */
	public static function on_subscription_made( $subscription, $order ) {
		// The checkout hook also passes the first order, numbered at its checkout: left alone.
		if ( ! function_exists( 'wcs_order_contains_renewal' ) || ! wcs_order_contains_renewal( $order ) ) {
			return;
		}

		$id = $order->get_id();

		try {
			self::renumber_renewal( $order );
		} catch ( \RuntimeException $e ) {
			$waits = ! \Nashenski\Upgrade\Upgrade::ready(); // The data update runs: the documents wait for it below, no failure.
			if ( ! $waits ) {
				\Nashenski\Documents\Order_Files::log_failure( $id, $order, sprintf( 'Order number for order #%s was not increased, so its documents were not generated: %s', $id, $e->getMessage() ), $e->getMessage() );
			}
			$order->delete_meta_data( '_nashenski_receipt_number' );

			try {
				$order->save();
			} catch ( \Throwable $save ) {
				wc_get_logger()->error( sprintf( 'Order #%s could not be saved after the numbering failure: %s', $id, $save->getMessage() ), array( 'source' => 'nashenski' ) );
			}

			if ( $waits ) {
				// Unnumbered now, so the retry job after the update gives it a number of its own.
				\Nashenski\Documents\Order_Files::make_documents( $id );
			}
			return;
		}

		\Nashenski\Documents\Order_Files::make_documents( $id );
	}

	/**
	 * A new number when the renewal carries one another order has; an unnumbered order stays so.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function renumber_renewal( $order ) {
		Numbering::allocate( $order, '_nashenski_receipt_number', 'next_invoice_number', true );
	}
}
