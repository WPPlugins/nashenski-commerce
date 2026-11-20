<?php
/**
 * The invoice of an order, and its copy.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Documents\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Original and copy in one file (or the original alone with separate copies on). The copy as a
 * file of its own ($copy) prints like the invoice and reads its number and date, never takes one.
 */
class Tax_Invoice extends Document {
	const FILE_META = '_nashenski_invoice_file';

	/**
	 * Title.
	 *
	 * @var string
	 */
	public $heading;

	/**
	 * Decides first whether the order stays out of the NRA file, then makes the files (the copy
	 * decides nothing).
	 */
	public function write_pdf() {
		if ( ! $this->copy ) {
			Mode::mark( $this->wc_order );
		}

		parent::write_pdf();
	}

	/**
	 * The copy shows the invoice's number, '' before the invoice exists.
	 *
	 * @return mixed
	 */
	public function number() {
		return $this->copy ? $this->saved( $this->document_number_meta ) : parent::number();
	}

	/**
	 * The invoice date: the day the invoice was first made (kept with the file's save). The copy
	 * reads it, else the order date.
	 *
	 * @return mixed d-m-Y.
	 */
	public function issued_on() {
		if ( $this->copy ) {
			return $this->saved( '_nashenski_invoice_date', $this->wc_order->get_date_created() );
		}

		if ( ! $this->wc_order->get_meta( '_nashenski_invoice_date' ) ) {
			$this->wc_order->update_meta_data( '_nashenski_invoice_date', current_time( 'd-m-Y' ) );
		}

		return $this->wc_order->get_meta( '_nashenski_invoice_date' );
	}

	/**
	 * The invoice date plus the payment days.
	 *
	 * @return mixed
	 */
	public function due_on() {
		return $this->plus_due_days( $this->issued_on() );
	}

	/**
	 * The copy's file of its own.
	 *
	 * @return string
	 */
	protected function file_meta() {
		return $this->copy ? '_nashenski_invoice_copy_file' : self::FILE_META;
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
	 * The separate invoice counter (also when the order has a typed invoice number), else the order counter.
	 *
	 * @return string[]
	 */
	protected function numbering() {
		return $this->separate_counter_or( parent::numbering(), true );
	}

	/**
	 * Title of a new invoice or copy.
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
		return apply_filters( 'nashenski_document_title', $copy ? __( 'Invoice - Copy', 'nashenski-commerce' ) : __( 'Invoice - Original', 'nashenski-commerce' ), $copy, 'invoice' );
	}
}
