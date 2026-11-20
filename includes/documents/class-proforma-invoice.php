<?php
/**
 * The proforma of a bank transfer order.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * A proforma prints no number; it goes with the on-hold email.
 */
class Proforma_Invoice extends Document {
	const FILE_META = '_nashenski_proforma_file';

	/**
	 * No number, so no "№" row.
	 *
	 * @return null
	 */
	public function number() {
		return null;
	}

	/**
	 * Numbering of the invoices (never used: the proforma prints none).
	 *
	 * @return string[]
	 */
	protected function numbering() {
		return $this->separate_counter_or( parent::numbering() );
	}

	/**
	 * Title: the order document's title hook names the proforma too.
	 *
	 * @return string
	 */
	protected function default_title() {
		return apply_filters( 'nashenski_document_title', __( 'Proforma', 'nashenski-commerce' ), false, 'proforma' );
	}
}
