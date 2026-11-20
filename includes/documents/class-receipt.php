<?php
/**
 * The Ordinance N-18 sales document of an order, with its QR code, and the document of a refund.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use chillerlan\QRCode\QRCode;

defined( 'ABSPATH' ) || exit;

/**
 * Made for every order and every refund, with documents on or off. Given a refund (or its id) it
 * is the refund document: no QR, the refund's own number and the shop's refund method.
 */
class Receipt extends Document {
	const FILE_META = '_nashenski_receipt_file';

	/**
	 * The N-18 QR: NRA registration number, order number, transaction id, date, time and total,
	 * joined with "*" in that order (the order of the Ordinance).
	 */
	public function build_qr() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- public name kept for add-ons.
		$created = $this->wc_order->get_date_created();
		$fields  = array( $this->nap_number, $this->wc_order->get_order_number(), $this->wc_order->get_transaction_id(), $created->date_i18n( 'Y-m-d' ), $created->date_i18n( 'G:i:s' ), $this->wc_order->get_total() );

		$this->qr = sprintf( '<img src="%s" alt="">', esc_url( ( new QRCode() )->render( implode( '*', $fields ) ), array( 'data' ) ) );
	}

	/**
	 * The refund document's own file.
	 *
	 * @return string
	 */
	protected function file_meta() {
		return $this->refund ? '_nashenski_refund_file' : self::FILE_META;
	}

	/**
	 * Title of the sales or refund document.
	 *
	 * @return string
	 */
	protected function default_title() {
		if ( $this->refund ) {
			return apply_filters( 'nashenski_document_title', __( 'Refund document - Original', 'nashenski-commerce' ), false, 'refund_receipt' );
		}

		return apply_filters( 'nashenski_document_title', __( 'Sales document - Original', 'nashenski-commerce' ), false, 'receipt' );
	}

	/**
	 * The QR code of an order; the refund method of a refund.
	 */
	protected function setup() {
		parent::setup();

		if ( ! $this->refund ) {
			$this->build_qr();
		}
	}
}
