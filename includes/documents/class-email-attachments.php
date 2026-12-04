<?php
/**
 * Order documents on WooCommerce's customer emails, and the accountant email.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * Attaches the Bulgarian files: order document with the invoice (the proforma on the on-hold
 * email) and the refund documents. Only files that exist are attached.
 */
class Email_Attachments {
	/**
	 * Registers the attachment filters (in this order) and the accountant email.
	 */
	public function __construct() {
		foreach ( array( 'attach_invoice', 'attach_proforma', 'attach_refund_files' ) as $attach ) {
			add_filter( 'woocommerce_email_attachments', array( self::class, $attach ), 10, 4 );
		}

		add_filter( 'woocommerce_email_classes', array( self::class, 'add_accountant_mail' ) );
	}

	/**
	 * Adds the accountant email to WooCommerce's emails.
	 *
	 * @param array $email_classes Emails.
	 * @return array
	 */
	public static function add_accountant_mail( $email_classes ) {
		return array_merge( $email_classes, array( 'WC_Email_Nashenski_Accountant' => new Accountant_Mail() ) );
	}

	/**
	 * Order document and invoice (or proforma on the on-hold email) on the emails of the trigger,
	 * and on "Send order details to customer".
	 *
	 * @param array  $attachments Files.
	 * @param string $email_id    Email id.
	 * @param mixed  $order       Order.
	 * @return array
	 */
	public static function attach_invoice( $attachments, $email_id, $order ) {
		$emails = array(
			''                => array( 'customer_processing_order', 'customer_on_hold_order', 'customer_processing_renewal_order' ),
			'order_created'   => array( 'customer_processing_order', 'customer_on_hold_order', 'customer_processing_renewal_order' ),
			'order_completed' => array( 'customer_completed_order', 'customer_completed_renewal_order' ),
		)[ (string) \Nashenski\Core\Settings::get( 'documents', 'issue_on' ) ] ?? array();

		if ( $order instanceof \WC_Order && in_array( $email_id, array_merge( $emails, array( 'customer_invoice' ) ), true ) ) {
			$fresh = wc_get_order( $order->get_id() );
			$keys  = array( '_nashenski_receipt_file', 'customer_on_hold_order' === $email_id && $fresh->get_meta( '_nashenski_proforma_file' ) ? '_nashenski_proforma_file' : '_nashenski_invoice_file' );

			foreach ( $keys as $key ) {
				$attachments = self::attach( $attachments, $fresh, $key );
			}
		}

		return $attachments;
	}

	/**
	 * The proforma on the on-hold email (once).
	 *
	 * @param array  $attachments Files.
	 * @param string $email_id    Email id.
	 * @param mixed  $order       Order.
	 * @return array
	 */
	public static function attach_proforma( $attachments, $email_id, $order ) {
		return $order instanceof \WC_Order && 'customer_on_hold_order' === $email_id ? self::attach( $attachments, wc_get_order( $order->get_id() ), '_nashenski_proforma_file' ) : $attachments;
	}

	/**
	 * Refund documents (order document and credit note of each refund) on the refunded email and on
	 * "Send order details to customer".
	 *
	 * @param array  $attachments Files.
	 * @param string $email_id    Email id.
	 * @param mixed  $order       Order.
	 * @return array
	 */
	public static function attach_refund_files( $attachments, $email_id, $order ) {
		if ( $order instanceof \WC_Order && in_array( $email_id, array( 'customer_refunded_order', 'customer_invoice' ), true ) ) {
			foreach ( array_merge( array( $order ), $order->get_refunds() ) as $record ) {
				foreach ( array( '_nashenski_refund_file', '_nashenski_credit_note_file' ) as $key ) {
					$attachments = self::attach( $attachments, $record, $key );
				}
			}
		}

		return $attachments;
	}

	/**
	 * Adds the file a meta names, when it exists and is not in the list yet; a missing file is logged.
	 * Fluent_Customer uses it for FluentCart's emails.
	 *
	 * @param array  $files  Files.
	 * @param object $record Order or refund.
	 * @param string $key    File meta.
	 * @return array
	 */
	public static function attach( $files, $record, $key ) {
		$id   = $record->get_meta( $key );
		$path = $id ? get_attached_file( $id ) : '';

		if ( $id && ( ! is_string( $path ) || ! file_exists( $path ) ) ) {
			\Nashenski\Store\Shop::log( sprintf( 'The %s file of order #%s is missing; the email went without it.', $key, $record->get_id() ) );
		} elseif ( $id && ! in_array( $path, $files, true ) ) {
			// A string key is the name the attachment gets in the email (wp_mail, WordPress 6.2+).
			$name = File_Name::for_record( $record, $key );

			if ( '' !== $name && ! isset( $files[ $name ] ) ) {
				$files[ $name ] = $path;
			} else {
				$files[] = $path;
			}
		}

		return $files;
	}
}
