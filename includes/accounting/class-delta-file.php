<?php
/**
 * Microinvest Delta file of a month.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting;

use Nashenski\Documents\Storage;
use Nashenski\Accounting\Month;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the month's invoices and credit notes as the pipe-separated text Microinvest Delta imports:
 * one line per document, 16 fields, no header.
 */
class Delta_File {
	/**
	 * Delta's import layout: document kind per order meta that holds the PDF.
	 */
	const KINDS = array(
		'_nashenski_invoice_file'     => 'Ф-ра',
		'_nashenski_credit_note_file' => 'КИ',
	);

	/**
	 * The file's rows, 16 fields each.
	 *
	 * @var array[]
	 */
	public $rows = array();

	/**
	 * Every order and refund of the month, kept only for the documents filter.
	 *
	 * @var array
	 */
	public $woo_orders = array();

	/**
	 * Ids of the orders and refunds that may hold a document of the month, newest first (Month::order_ids()).
	 *
	 * @var int[]
	 */
	public $order_ids = array();

	/**
	 * The month, YYYY-MM.
	 *
	 * @var string
	 */
	public $date;

	/**
	 * Reads the ids of the month.
	 *
	 * @param string $date YYYY-MM; anything else is the current month.
	 */
	public function __construct( $date ) {
		$this->date      = Month::of( $date );
		$this->order_ids = Month::order_ids( $this->date );
	}

	/**
	 * Saves the file: its download link, or null when the month has no document or saving failed.
	 *
	 * @return array|null
	 */
	public function fetch_file() {
		$filtered = \Nashenski\Compat\Hook_Bridge::heard( 'nashenski_export_delta_documents' );

		Month::load_each(
			$this->order_ids,
			function ( $document ) use ( $filtered ) {
				if ( $filtered ) {
					$this->woo_orders[] = $document;
				}

				// A credit note's buyer is on the order it refunds; a refund without one has no row.
				$buyer = $document instanceof \WC_Order_Refund ? wc_get_order( $document->get_parent_id() ) : $document;

				foreach ( $buyer ? self::KINDS : array() as $meta => $kind ) {
					$issued = $document->get_meta( $meta ) ? Month::issued( $document, $meta ) : null;

					if ( $issued && $issued->format( 'Y-m' ) === $this->date ) {
						$this->rows[] = apply_filters( 'nashenski_export_microinvest_row', self::row( $document, $buyer, $kind, $issued ), $document, $buyer );
					}
				}
			}
		);

		if ( $filtered ) {
			$this->rows = apply_filters( 'nashenski_export_delta_documents', $this->rows, $this->woo_orders );
		}

		if ( ! $this->rows ) {
			return null;
		}

		$lines = array();

		foreach ( $this->rows as $row ) {
			// A separator or line break inside a field would split it.
			$lines[] = implode( '|', str_replace( array( '|', "\r", "\n" ), ' ', array_map( 'strval', $row ) ) );
		}

		$id = Storage::save( uniqid( (string) wp_rand(), true ), 'txt', implode( "\n", $lines ) );

		return $id ? array( 'file' => Storage::export_url( $id ) ) : null;
	}

	/**
	 * One row of the Delta layout.
	 *
	 * @param \WC_Order|\WC_Order_Refund $document Order (invoice) or refund (credit note).
	 * @param \WC_Order                  $buyer    Order with the buyer's data.
	 * @param string                     $kind     Ф-ра or КИ.
	 * @param \DateTimeImmutable         $issued   The document's date (Month::issued()).
	 * @return array
	 */
	private static function row( $document, $buyer, $kind, $issued ) {
		$company = '1' === (string) $buyer->get_meta( '_billing_nashenski_is_company' );
		$names   = array_map(
			function ( $item ) {
				return $item->get_name();
			},
			array_values( $document->get_items() )
		);

		return array(
			'2',
			$issued->format( 'd.m.Y' ),
			self::number( $document, $kind ),
			$kind,
			$document->get_total(),
			'16',
			$company ? $buyer->get_billing_company() : $buyer->get_billing_first_name() . ' ' . $buyer->get_billing_last_name(),
			$company ? $buyer->get_meta( '_billing_nashenski_manager' ) : '',
			$company ? $buyer->get_meta( '_billing_nashenski_company_town' ) : $buyer->get_billing_city(),
			$company ? $buyer->get_meta( '_billing_nashenski_company_address' ) : $buyer->get_billing_address_1() . ' ' . $buyer->get_billing_address_2(),
			$company ? $buyer->get_meta( '_billing_vat_number' ) : '',
			$company ? $buyer->get_meta( '_billing_nashenski_company_id' ) : '',
			'',
			'Продажба',
			implode( ', ', $names ),
			'-1',
		);
	}

	/**
	 * Document number: the separate invoice number, for a credit note the refund's own number in
	 * shared numbering, else the order's document number.
	 *
	 * @param \WC_Order|\WC_Order_Refund $document Order or refund.
	 * @param string                     $kind     Ф-ра or КИ.
	 * @return string
	 */
	private static function number( $document, $kind ) {
		$keys = 'КИ' === $kind
			? array( '_nashenski_invoice_number', '_nashenski_refund_number', '_nashenski_receipt_number' )
			: array( '_nashenski_invoice_number', '_nashenski_receipt_number' );

		foreach ( $keys as $key ) {
			$number = (string) $document->get_meta( $key );

			if ( '' !== $number ) {
				return $number;
			}
		}

		return '';
	}
}
