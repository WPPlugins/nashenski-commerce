<?php
/**
 * The credit note of a refund of an invoiced order, and its copy.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * Original and copy in one file; names the invoice it corrects. The copy as a file of its own
 * ($copy) reads the credit note's number and date, never takes one.
 */
class Credit_Note extends Document {
	const FILE_META = '_nashenski_credit_note_file';

	/**
	 * The refund's head rows, with the invoice it corrects first.
	 *
	 * @return array
	 */
	public function header_rows() {
		$corrects = array(
			'label' => __( 'Corrects invoice №', 'nashenski-commerce' ),
			'value' => $this->corrected_reference(),
		);

		return apply_filters( 'nashenski_document_header_rows', array( 'parent_reference' => $corrects ) + $this->refund_head_items(), $this );
	}

	/**
	 * The invoice number of the refunded order (its order number without one), 10 digits.
	 *
	 * @return string
	 */
	public function corrected_reference() {
		$order = $this->parent_order;

		return str_pad( (string) ( $order->get_meta( '_nashenski_invoice_number' ) ? $order->get_meta( '_nashenski_invoice_number' ) : $order->get_meta( '_nashenski_receipt_number' ) ), 10, '0', STR_PAD_LEFT );
	}

	/**
	 * The copy shows the credit note's saved number.
	 *
	 * @return mixed
	 */
	public function number() {
		return $this->copy ? $this->saved( $this->document_number_meta ) : parent::number();
	}

	/**
	 * The refund's date; the copy reads the saved credit note date first.
	 *
	 * @return mixed
	 */
	public function issued_on() {
		return $this->copy ? $this->saved( '_nashenski_credit_note_date', $this->wc_order->get_date_created() ) : parent::issued_on();
	}

	/**
	 * The copy's file of its own.
	 *
	 * @return string
	 */
	protected function file_meta() {
		return $this->copy ? '_nashenski_credit_note_copy_file' : self::FILE_META;
	}

	/**
	 * The original and its copy in one file; the copy alone in its own.
	 */
	protected function build_file() {
		if ( $this->copy ) {
			parent::build_file();
			return;
		}

		$this->generate_original_and_copy( self::title( true ) );
	}

	/**
	 * The separate invoice counter when it is set, else the refund's counter.
	 *
	 * @return string[]
	 */
	protected function numbering() {
		return $this->separate_counter_or( parent::numbering() );
	}

	/**
	 * Title of a new credit note or copy.
	 *
	 * @return string
	 */
	protected function default_title() {
		return self::title( $this->copy );
	}

	/**
	 * The title of the original or the copy (filterable).
	 *
	 * @param bool $copy The copy.
	 * @return string
	 */
	private static function title( $copy ) {
		return apply_filters( 'nashenski_document_title', $copy ? __( 'Credit note - Copy', 'nashenski-commerce' ) : __( 'Credit note - Original', 'nashenski-commerce' ), $copy, 'credit_note' );
	}
}
