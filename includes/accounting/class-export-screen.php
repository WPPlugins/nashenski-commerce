<?php
/**
 * Exports section: the AJAX handlers behind its three buttons.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Accounting;

use Nashenski\Settings\Page_Links;
use Nashenski\Export;

defined( 'ABSPATH' ) || exit;

/**
 * No fields: Settings_Page::output_export() draws the buttons and settings.js posts them here
 * (actions registered by hook_requests()). Every reply message is HTML; the script shows it as a notice.
 */
class Export_Screen extends \Nashenski\Settings\Schema\Area_Schema {

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Data exports', 'nashenski-commerce' ), 'export' );
	}

	/**
	 * The admin-ajax actions of the three buttons (Settings\Admin_Requests with WooCommerce, the
	 * FluentCart-only boot without).
	 */
	public static function hook_requests() {
		add_action( 'wp_ajax_nashenski_export_run_nra', array( self::class, 'handle_nra_export' ) );
		add_action( 'wp_ajax_nashenski_export_run_microinvest', array( self::class, 'handle_microinvest_export' ) );
		add_action( 'wp_ajax_nashenski_export_run_archive', array( self::class, 'handle_archive_export' ) );
	}

	/**
	 * NRA audit file (XML, Ordinance N-18) of a month; needs the company EIK.
	 */
	public static function handle_nra_export() {
		if ( ! check_ajax_referer( 'nashenski_export_run', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'nashenski-commerce' ) ), 403 );
		}

		list( $period, $generate_files ) = self::request();

		$eik = str_replace( ' ', '', (string) \Nashenski\Core\Settings::get( 'store', 'company_id' ) );

		if ( ! \Nashenski\Checkout\Company_Fields::is_eik( $eik ) ) {
			$documents = '<a href="' . esc_url( Page_Links::url( 'documents' ) ) . '">' . esc_html__( 'Sales documents', 'nashenski-commerce' ) . '</a>';
			/* translators: %s: link to the Documents settings */
			wp_send_json_error( array( 'message' => sprintf( __( 'Fill in a valid company EIK in %s and save, then create the file again.', 'nashenski-commerce' ), $documents ) ) );
		}

		$export = new \Nashenski\Accounting\Nra\Audit_File( $period, $generate_files );
		$result = $export->write_xml();

		if ( ! $result ) {
			self::nothing_found();
		}

		// No file: the errors are the answer, shown as information, with the orders left out (they may be why).
		if ( empty( $result['file'] ) ) {
			$lines = array_merge( (array) $result['errors'], self::left_out_notes( $result ) );

			wp_send_json_success( array( 'message' => implode( '<br>', array_map( 'esc_html', $lines ) ) ) );
		}

		$notes = apply_filters( 'nashenski_export_nra_notes', self::nra_notes( $result ), $export );

		wp_send_json_success( array( 'message' => self::made( $result['file'] ) . $notes ) );
	}

	/**
	 * The sentence about orders left out for their payment method; %s is their numbers.
	 *
	 * @return string
	 */
	private static function left_out_text() {
		/* translators: %s: order ids separated by commas */
		return __( 'Some orders were left out because their payment method has no settings or is turned off. Order IDs: %s', 'nashenski-commerce' );
	}

	/**
	 * The sentences about orders left out of the file: for their payment method, then for their currency.
	 *
	 * @param array $result Export result.
	 * @return string[] Plain text.
	 */
	private static function left_out_notes( $result ) {
		$notes = array();

		if ( ! empty( $result['not_included_orders'] ) ) {
			$notes[] = sprintf( self::left_out_text(), implode( ', ', $result['not_included_orders'] ) );
		}

		if ( ! empty( $result['other_currency_orders'] ) ) {
			$notes[] = Month::other_currency_note( $result['other_currency_orders'] );
		}

		return $notes;
	}

	/**
	 * What the NRA reply adds after the download link: orders left out, totals, then the errors.
	 *
	 * @param array $result Export result.
	 * @return string HTML.
	 */
	private static function nra_notes( $result ) {
		$errors = array_map( static fn( $error ) => '<li>' . esc_html( $error ) . '</li>', (array) ( $result['errors'] ?? array() ) );
		$left   = self::left_out_notes( $result );
		$parts  = array(
			$left ? '. ' . esc_html( implode( '. ', $left ) ) : '',
			empty( $result['totals'] ) ? '' : '<br><br>' . $result['totals'],
			$errors ? '<br><br><h2>' . esc_html__( 'The file has errors:', 'nashenski-commerce' ) . '</h2><ul>' . implode( '', $errors ) . '</ul>' : '',
		);

		return implode( '', $parts );
	}

	/**
	 * Microinvest Delta file of a month.
	 */
	public static function handle_microinvest_export() {
		if ( ! check_ajax_referer( 'nashenski_export_run', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'nashenski-commerce' ) ), 403 );
		}

		list( $period ) = self::request();

		$result = ( new Delta_File( $period ) )->fetch_file();

		if ( ! $result ) {
			self::nothing_found();
		}

		// The note about documents left out for their currency goes under the link, or alone when no file was made.
		$note = esc_html( Month::other_currency_note( $result['other_currency_orders'] ?? null ) );
		$link = empty( $result['file'] ) ? '' : self::made( $result['file'] );

		wp_send_json_success( array( 'message' => $link && $note ? $link . '<br><br>' . $note : $link . $note ) );
	}

	/**
	 * ZIP of the month's invoices and credit notes, sent as the reply itself.
	 */
	public static function handle_archive_export() {
		if ( ! check_ajax_referer( 'nashenski_export_run', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'nashenski-commerce' ) ), 403 );
		}

		list( $period ) = self::request();

		$result = ( new Invoice_Archive( $period ) )->fetch_file();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		if ( empty( $result['documents'] ) ) {
			self::nothing_found();
		}

		\Nashenski\Courier\Waybills::download_send( $result['temp_file'], $result['file_name'], 'application/zip' );
	}

	/**
	 * Checks the nonce, then the capability (403 for either), and reads the request: the month
	 * as YYYY-MM ('' for the current month) and the "create missing documents" flag.
	 *
	 * @return array Period, generate_files.
	 */
	private static function request() {
		$denied = array( 'message' => __( 'You are not allowed to do this.', 'nashenski-commerce' ) );

		if ( ! check_ajax_referer( 'nashenski_export_run', 'nonce', false ) ) {
			wp_send_json_error( $denied, 403 );
		}

		if ( ! current_user_can( \Nashenski\Store\Shops::capability() ) ) {
			wp_send_json_error( $denied, 403 );
		}

		// The exports read the 16A document keys: they wait for the data update.
		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			wp_send_json_error( array( 'message' => \Nashenski\Upgrade\Upgrade::blocked_notice() ) );
		}

		$period = isset( $_REQUEST['period'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['period'] ) ) : '';
		$flag   = isset( $_REQUEST['make_files'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['make_files'] ) ) : '';

		return array( preg_match( '/^20\d{2}-(0[1-9]|1[0-2])$/', $period ) ? $period : '', $flag );
	}

	/**
	 * The success sentence with the download link.
	 *
	 * @param string $url File URL.
	 * @return string
	 */
	private static function made( $url ) {
		$link = '<a href="' . esc_url( $url ) . '" download target="_blank">' . esc_html_x( 'Download', 'link that downloads a file', 'nashenski-commerce' ) . '</a>';

		/* translators: %s: download link */
		return sprintf( __( 'File generated successfully! %s', 'nashenski-commerce' ), $link );
	}

	/**
	 * Ends the request: nothing to export for that month.
	 */
	private static function nothing_found() {
		wp_send_json_success( array( 'message' => __( 'This month has no orders.', 'nashenski-commerce' ) ) );
	}
}
