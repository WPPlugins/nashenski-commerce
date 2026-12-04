<?php
/**
 * Readable names for document files.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * The names people see for document files; stored files keep their random names.
 */
class File_Name {
	/**
	 * The name people see for a document file (download, email attachment, invoice ZIP): kind, number and
	 * order number in Latin letters, for example faktura-0000000123-poruchka-4567.pdf. Stored files keep
	 * their random names, which nobody can guess on a server that ignores .htaccess.
	 *
	 * @param \WC_Abstract_Order $record Order or refund that holds the file.
	 * @param string             $meta   File meta key.
	 * @return string '' when the meta is not a document file.
	 */
	public static function for_record( $record, $meta ) {
		// Kind in Latin letters (as printed in Bulgarian) and the number meta(s) on the record, first found wins:
		// a separate invoice counter keeps _nashenski_invoice_number, shared numbering the sale or refund number.
		$kinds = array(
			'_nashenski_receipt_file'          => array( 'prodazhba', array( '_nashenski_receipt_number' ) ),
			'_nashenski_refund_file'           => array( 'vazstanovyavane', array( '_nashenski_refund_number' ) ),
			'_nashenski_invoice_file'          => array( 'faktura', array( '_nashenski_invoice_number', '_nashenski_receipt_number' ) ),
			'_nashenski_invoice_copy_file'     => array( 'faktura-kopie', array( '_nashenski_invoice_number', '_nashenski_receipt_number' ) ),
			'_nashenski_credit_note_file'      => array( 'kreditno-izvestie', array( '_nashenski_invoice_number', '_nashenski_refund_number' ) ),
			'_nashenski_credit_note_copy_file' => array( 'kreditno-izvestie-kopie', array( '_nashenski_invoice_number', '_nashenski_refund_number' ) ),
			'_nashenski_proforma_file'         => array( 'proforma', array() ),
			'_nashenski_voucher_file'          => array( 'vaucheri', array() ),
		);
		$base  = preg_replace( '/_en$/', '', (string) $meta );

		if ( ! isset( $kinds[ $base ] ) || ! ( $record instanceof \WC_Abstract_Order || ( is_object( $record ) && \Nashenski\Store\Orders::is_fluent( $record ) ) ) ) {
			return '';
		}

		list( $kind, $number_metas ) = $kinds[ $base ];
		$number                      = '';

		foreach ( $number_metas as $number_meta ) {
			$number = preg_replace( '/\D/', '', (string) $record->get_meta( $number_meta ) );

			if ( '' !== $number ) {
				break;
			}
		}

		$order = \Nashenski\Store\Orders::is_refund( $record ) ? \Nashenski\Store\Orders::get( $record->get_parent_id() ) : $record;
		$parts = array(
			$kind,
			'' !== $number ? str_pad( $number, 10, '0', STR_PAD_LEFT ) : '',
			$order ? 'poruchka-' . $order->get_order_number() : '',
			$base !== $meta ? 'en' : '',
		);

		return sanitize_file_name( implode( '-', array_filter( $parts, 'strlen' ) ) . '.pdf' );
	}
}
