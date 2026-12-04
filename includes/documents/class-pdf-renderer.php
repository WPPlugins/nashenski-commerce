<?php
/**
 * Turns a document's template into a PDF (bundled Dompdf) and joins PDFs (bundled FPDI).
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Dompdf\Adapter\CPDF;
use Dompdf\Dompdf;
use Dompdf\Options;
use Nashenski\Core\Cache_Files;
use setasign\Fpdi\Fpdi;

defined( 'ABSPATH' ) || exit;

/**
 * The PDF printer of one document ($document is what the template reads).
 */
class Pdf_Renderer {
	/**
	 * Placeholder the template prints for the number of pages.
	 */
	const PAGE_COUNT = '%PC%';

	/**
	 * The document being printed.
	 *
	 * @var object|null
	 */
	public $doc;

	/**
	 * Template file.
	 *
	 * @var string
	 */
	private $view;

	/**
	 * Paper chosen with use_paper(), '' for the one of the PDF appearance settings.
	 *
	 * @var string
	 */
	private $paper = '';

	/**
	 * Folders Dompdf may read local files from (the logo's), for this request.
	 *
	 * @var string[]
	 */
	private static $folders = array();

	/**
	 * Shop templates that failed in this request, logged once each.
	 *
	 * @var bool[]
	 */
	private static $failed_views = array();

	/**
	 * Sets the document and the template (filterable).
	 *
	 * @param object|null $document Document.
	 */
	public function __construct( $document ) {
		$this->doc  = $document;
		$this->view = apply_filters( 'nashenski_document_view', $this->default_view(), $this );
	}

	/**
	 * The template of the plugin.
	 *
	 * @return string
	 */
	public function default_view() {
		return __DIR__ . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'document.php';
	}

	/**
	 * Sets the template file.
	 *
	 * @param string $file Template file.
	 */
	public function use_view( $file ) {
		$this->view = $file;
	}

	/**
	 * The template file.
	 *
	 * @return string
	 */
	public function view_file() {
		return $this->view;
	}

	/**
	 * Sets the paper of this printer, A4 or letter, for a PDF whose look is not the invoices' (the voucher). Without it
	 * the paper of Documents > PDF appearance is used.
	 *
	 * @param string $paper A4 or letter.
	 */
	public function use_paper( $paper ) {
		$this->paper = (string) $paper;
	}

	/**
	 * Lets Dompdf open local files in a folder.
	 *
	 * @param string $folder Folder.
	 */
	public static function allow_folder( $folder ) {
		self::$folders[ $folder ] = $folder;
	}

	/**
	 * Kept for add-ons: the bundled Dompdf already prints the built-in families in DejaVu.
	 */
	public static function use_dejavu() {}

	/**
	 * The PDF of the template.
	 *
	 * @return string
	 */
	public function render() {
		// Local files only (the logo copy; QR codes are data URIs), no PHP in templates, DejaVu for Cyrillic.
		$settings = array(
			'defaultFont'          => 'dejavu sans',
			'isHtml5ParserEnabled' => true,
			'isPhpEnabled'         => false,
			'isRemoteEnabled'      => false,
		);
		$fonts    = Cache_Files::cache_folder( 'pdf-fonts' );

		// Font metrics go to uploads, never into the plugin folder.
		if ( wp_mkdir_p( $fonts ) ) {
			$settings['fontCache'] = $fonts;
			$settings['fontDir']   = $fonts;
		}

		$dompdf = new Dompdf( new Options( $settings ) );
		$dompdf->setBasePath( Cache_Files::cache_folder( 'pdf-logo' ) );
		$dompdf->setPaper( 'letter' === ( '' !== $this->paper ? $this->paper : ( Pdf_Style::get()['paper'] ?? '' ) ) ? 'letter' : 'A4' );

		do_action( 'nashenski_document_renderer_ready', $dompdf, $dompdf->getOptions() );

		$html = $this->fill_view();

		$dompdf->getOptions()->setChroot( array_merge( (array) $dompdf->getOptions()->getChroot(), array_values( self::$folders ) ) );

		return self::print_html( $dompdf, $html );
	}

	/**
	 * Lays the HTML out and returns the PDF with its page count filled in.
	 *
	 * @param Dompdf $dompdf Dompdf, set up.
	 * @param string $html   HTML.
	 * @return string
	 */
	private static function print_html( $dompdf, $html ) {
		// The encoding is given: on PHP 8.3+ a long HTML would otherwise be read as ASCII.
		$dompdf->loadHtml( $html, 'UTF-8' );
		$dompdf->render();
		self::stamp_page_numbers( $dompdf );

		return $dompdf->output();
	}

	/**
	 * One PDF of all the pages of the files, in order, each page in its own size.
	 *
	 * @param string[] $files PDF files.
	 * @return string
	 */
	public static function merge( $files ) {
		$pdf = new Fpdi();

		foreach ( $files as $file ) {
			$pages = $pdf->setSourceFile( $file );

			for ( $page = 1; $page <= $pages; $page++ ) {
				$template = $pdf->importPage( $page );
				$size     = $pdf->getTemplateSize( $template );

				$pdf->AddPage( $size['orientation'], array( $size['width'], $size['height'] ) );
				$pdf->useTemplate( $template );
			}
		}

		return $pdf->Output( 'S' );
	}

	/**
	 * Writes the number of pages over the placeholder in the rendered pages (Dompdf stores the text
	 * as two bytes per character, the first a null byte).
	 *
	 * @param Dompdf $dompdf Rendered PDF.
	 */
	public static function stamp_page_numbers( $dompdf ) {
		if ( ! $dompdf->getCanvas() instanceof CPDF ) {
			return;
		}

		$wide = function ( $text ) {
			return "\0" . implode( "\0", str_split( $text ) );
		};
		$from = $wide( self::PAGE_COUNT );
		$to   = $wide( (string) $dompdf->getCanvas()->get_page_count() );
		$cpdf = $dompdf->getCanvas()->get_cpdf();

		foreach ( $cpdf->objects as $id => $object ) {
			if ( 'contents' === ( $object['t'] ?? '' ) ) {
				$cpdf->objects[ $id ]['c'] = str_replace( $from, $to, $object['c'] );
			}
		}
	}

	/**
	 * The template's output; $this in the template is this printer. No output for a template that
	 * cannot be read; a template that fails leaves no output buffer open. A shop's own template that
	 * fails (a 0.21 copy calls classes 0.22 renamed) is logged once and the bundled one prints instead.
	 *
	 * @return string
	 * @throws \Throwable What the bundled template threw.
	 */
	private function fill_view() {
		if ( ! is_readable( $this->view ) ) {
			return '';
		}

		$level = ob_get_level();
		ob_start();

		try {
			include $this->view_file();
		} catch ( \Throwable $e ) {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}

			if ( $this->view === $this->default_view() ) {
				throw $e;
			}

			if ( ! isset( self::$failed_views[ $this->view ] ) ) {
				self::$failed_views[ $this->view ] = true;
				$line                              = sprintf( 'The PDF template %s failed (%s), so the bundled template was used. A template copied from 0.21 must be made again from includes/documents/views/document.php.', $this->view, $e->getMessage() );
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->warning( $line, array( 'source' => 'nashenski' ) );
				} else {
					\Nashenski\Store\Shop::log( $line );
				}
			}
			$this->view = $this->default_view();

			return $this->fill_view();
		}

		return (string) ob_get_clean();
	}
}
