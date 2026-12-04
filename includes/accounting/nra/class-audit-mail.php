<?php
/**
 * The monthly email of the NRA audit file to the accountant.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting\Nra;

defined( 'ABSPATH' ) || exit;

/**
 * A WooCommerce email (WooCommerce > Settings > Emails) to the accountant address of the documents
 * settings, with the audit file attached. Monthly_Mail decides when it goes; not a customer email,
 * so it is sent in the site language.
 */
class Audit_Mail extends \WC_Email {

	/**
	 * Notes about the file, shown under the message (problems found while it was made).
	 *
	 * @var string[]
	 */
	private $notes = array();

	/**
	 * Whether the audit file goes with the email (a month with no file gets the notes alone).
	 *
	 * @var bool
	 */
	private $attached = true;

	/**
	 * Sets the email up; the recipient is the accountant address of the documents settings.
	 */
	public function __construct() {
		$this->id           = 'nashenski_nra_audit_file';
		$this->title        = __( 'NRA audit file every month', 'nashenski-commerce' );
		$this->description  = __( 'Your accountant gets the audit file of the month before on the 1st. Turn it on with "Email the audit file every month" in the Sales documents settings.', 'nashenski-commerce' );
		$this->placeholders = array_merge( array( '{month}' => '' ), (array) $this->placeholders );

		parent::__construct();

		$this->recipient = (string) \Nashenski\Core\Settings::get( 'documents', 'accountant_email' );
	}

	/**
	 * Sends the file of a month.
	 *
	 * @param string   $month Month as Y-m.
	 * @param string   $path  File path of the audit file, or '' when no file was made.
	 * @param string[] $notes Problems found while the file was made.
	 * @return bool Whether the mailer took it.
	 */
	public function trigger( $month, $path, $notes = array() ) {
		$this->placeholders['{month}'] = (string) $month;
		$this->notes                   = array_map( 'wp_strip_all_tags', (array) $notes );
		$this->attached                = (bool) $path;

		if ( ! $this->is_enabled() || ! $this->get_recipient() ) {
			return false;
		}

		return (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $path ? array( $path ) : array() );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'NRA audit file for {month} - {site_title}', 'nashenski-commerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'NRA audit file', 'nashenski-commerce' );
	}

	/**
	 * The body sentence.
	 *
	 * @return string
	 */
	private function sentence() {
		return $this->format_string( $this->attached ? __( 'The audit file (Ordinance N-18) of {site_title} for {month} is attached.', 'nashenski-commerce' ) : __( 'The audit file (Ordinance N-18) of {site_title} for {month} was not made.', 'nashenski-commerce' ) );
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		$html = '<p>' . esc_html( $this->sentence() ) . '</p>';
		foreach ( $this->notes as $note ) {
			$html .= '<p>' . esc_html( $note ) . '</p>';
		}

		return $html;
	}

	/**
	 * Plain body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return implode( "\n\n", array_merge( array( $this->sentence() ), $this->notes ) );
	}
}
