<?php
/**
 * ZIP of a month's invoice and credit note PDFs.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting;

use Nashenski\Accounting\Month;

defined( 'ABSPATH' ) || exit;

/**
 * Packs the Bulgarian original PDFs of the month's invoices and credit notes into one flat ZIP
 * (invoice-export-YYYY-MM.zip), for the accountant.
 */
class Invoice_Archive {
	/**
	 * The files in the ZIP: file_name and file (attachment URL) each.
	 *
	 * @var array[]
	 */
	public $rows = array();

	/**
	 * Not filled; kept as a public name.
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
	 * Builds the ZIP in a temporary file. The caller sends and deletes it; with no document there is
	 * no file and the list is empty.
	 *
	 * @return array|\WP_Error documents, file_name, temp_file.
	 */
	public function fetch_file() {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'zip_missing', __( 'This server has no PHP ZipArchive extension, so the archive cannot be made.', 'nashenski-commerce' ) );
		}

		$name  = 'invoice-export-' . $this->date . '.zip';
		$files = $this->pdfs();

		if ( ! $files ) {
			return array(
				'documents' => array(),
				'file_name' => $name,
				'temp_file' => '',
			);
		}

		$temp = wp_tempnam( $name );
		$zip  = new \ZipArchive();

		if ( true !== $zip->open( $temp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			wp_delete_file( $temp );

			return new \WP_Error( 'zip_open_failed', __( 'The invoice ZIP file could not be opened for writing.', 'nashenski-commerce' ) );
		}

		foreach ( $files as $file ) {
			if ( self::add( $zip, $file ) ) {
				$this->rows[] = array(
					'file_name' => $file['name'],
					'file'      => $file['url'],
				);
			}
		}

		$zip->close();

		if ( ! $this->rows ) {
			wp_delete_file( $temp );
		}

		return array(
			'documents' => $this->rows,
			'file_name' => $name,
			'temp_file' => $temp,
		);
	}

	/**
	 * The month's PDFs, newest order first, an invoice before the credit note of the same object.
	 *
	 * @return array[] name, path, url.
	 */
	private function pdfs() {
		$files = array();

		Month::load_each(
			$this->order_ids,
			function ( $document ) use ( &$files ) {
				// Readable names (faktura-0000000123-poruchka-4567.pdf); the ids only when a name cannot be made.
				$names = array(
					'_nashenski_invoice_file'     => $document->get_id() . '.pdf',
					'_nashenski_credit_note_file' => $document->get_parent_id() . '-refund-' . $document->get_id() . '.pdf',
				);

				foreach ( $names as $meta => $file_name ) {
					$readable   = \Nashenski\Documents\File_Name::for_record( $document, $meta );
					$file_name  = $readable ? $readable : $file_name;
					$attachment = $document->get_meta( $meta );
					// A document dated in another month (an invoice made when a bank transfer was paid) goes in that month's ZIP.
					$attachment = $attachment && Month::issued( $document, $meta )->format( 'Y-m' ) === $this->date ? $attachment : 0;
					$url        = $attachment ? wp_get_attachment_url( $attachment ) : false;
					$path       = $attachment ? get_attached_file( $attachment ) : false;

					if ( $url || $path ) {
						$files[] = array(
							'name' => $file_name,
							'path' => $path,
							'url'  => $url,
						);
					}
				}
			}
		);

		return $files;
	}

	/**
	 * Adds one PDF: from disk when readable, else fetched from its URL. False when neither works.
	 *
	 * @param \ZipArchive $zip  Archive.
	 * @param array       $file name, path, url.
	 * @return bool
	 */
	private static function add( $zip, $file ) {
		if ( $file['path'] && is_readable( $file['path'] ) ) {
			return $zip->addFile( $file['path'], $file['name'] );
		}

		if ( ! $file['url'] ) {
			return false;
		}

		$reply = wp_remote_get( $file['url'], array( 'timeout' => 30 ) );

		if ( is_wp_error( $reply ) || 200 !== (int) wp_remote_retrieve_response_code( $reply ) ) {
			return false;
		}

		return $zip->addFromString( $file['name'], wp_remote_retrieve_body( $reply ) );
	}
}
