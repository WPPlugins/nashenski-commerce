<?php
/**
 * Documents of a store not registered for VAT (Article 113(9) of the VAT Act).
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Documents\Credit_Note;
use Nashenski\Documents\Tax_Invoice;
use Nashenski\Documents\Proforma_Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Invoices, proformas and credit notes print without the VAT column; invoices also get the legal
 * basis under the table. Loaded only with taxes off and the 113(9) setting on.
 */
class Vat_Exemption {
	/**
	 * Hooks into the PDF template.
	 */
	public function __construct() {
		add_filter( 'nashenski_document_columns', array( self::class, 'exempt_columns' ), 10, 2 );
		add_action( 'nashenski_document_styles_printed', array( self::class, 'hook_document_lines' ), 10, 2 );
		add_action( 'nashenski_document_table_printed', array( self::class, 'print_exemption_note' ), 15, 2 );
	}

	/**
	 * Before the table of a document: its rows lose the VAT rate, an invoice's totals get their labels.
	 *
	 * @param object $pdf The PDF being printed.
	 */
	public static function hook_document_lines( $pdf ) {
		if ( self::hides_vat( $pdf->doc ) ) {
			add_filter( 'nashenski_document_lines', array( __CLASS__, 'exempt_lines' ), 10, 2 );
		}

		if ( self::is_invoice( $pdf->doc ) ) {
			add_filter( 'nashenski_document_totals', array( __CLASS__, 'exempt_totals' ), 10, 2 );
		}
	}

	/**
	 * Drops the VAT column header (index 2; the other keys stay).
	 *
	 * @param array  $items Headers.
	 * @param object $doc   Document.
	 * @return array
	 */
	public static function exempt_columns( $items, $doc ) {
		return self::hides_vat( $doc ) ? array_diff_key( $items, array( 2 => true ) ) : $items;
	}

	/**
	 * Drops the VAT rate of every row.
	 *
	 * @param array $items Rows.
	 * @return array
	 */
	public static function exempt_lines( $items ) {
		return array_map(
			function ( $row ) {
				return array_diff_key( $row, array( 'vat_rate' => true ) );
			},
			$items
		);
	}

	/**
	 * Labels of an invoice's totals without VAT.
	 *
	 * @param array $totals Total rows.
	 * @return array
	 */
	public static function exempt_totals( $totals ) {
		$labels = array(
			'subtotal' => __( 'Total amount', 'nashenski-commerce' ) . ':',
			'total'    => '<strong>' . __( 'Payable total', 'nashenski-commerce' ) . '</strong>:',
		);

		foreach ( array_intersect_key( $labels, $totals ) as $key => $label ) {
			$totals[ $key ]['label'] = $label;
		}

		return $totals;
	}

	/**
	 * After the table: the legal basis on invoices; the document's filters end here.
	 *
	 * @param \WC_Order $order Order.
	 * @param object    $pdf   The PDF being printed.
	 */
	public static function print_exemption_note( $order, $pdf ) {
		if ( self::is_invoice( $pdf->doc ) ) {
			$text = apply_filters( 'nashenski_document_vat_exempt_note', __( 'Reason for not charging VAT: Article 113, paragraph 9 of the Bulgarian VAT Act.', 'nashenski-commerce' ) );

			echo '<p class="nashenski-doc__small">' . wp_kses_post( $text ) . '</p>';
			remove_filter( 'nashenski_document_totals', array( __CLASS__, 'exempt_totals' ), 10 );
		}

		if ( self::hides_vat( $pdf->doc ) ) {
			remove_filter( 'nashenski_document_lines', array( __CLASS__, 'exempt_lines' ), 10 );
		}
	}

	/**
	 * Documents without the VAT column: invoice, its copy, proforma, credit note and its copy.
	 *
	 * @param object $doc Document.
	 * @return bool
	 */
	private static function hides_vat( $doc ) {
		return self::is_invoice( $doc ) || $doc instanceof Proforma_Invoice || $doc instanceof Credit_Note;
	}

	/**
	 * Invoice or invoice copy.
	 *
	 * @param object $doc Document.
	 * @return bool
	 */
	private static function is_invoice( $doc ) {
		return $doc instanceof Tax_Invoice;
	}
}
