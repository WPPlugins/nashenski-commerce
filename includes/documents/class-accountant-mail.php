<?php
/**
 * The email with the separate invoice and credit note copies for the accountant.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * A WooCommerce email (WooCommerce > Settings > Emails) to the accountant address of the documents
 * settings; the body is one sentence, so it has no template files. Not a customer email, so it is
 * sent in the site language.
 */
class Accountant_Mail extends \WC_Email {
	/**
	 * Sets the email up; the recipient is the accountant address of the documents settings (an
	 * address typed in WooCommerce's email settings does not count).
	 */
	public function __construct() {
		$this->id           = 'nashenski_documents_for_accountant';
		$this->title        = __( 'Copies for the accountant', 'nashenski-commerce' );
		$this->description  = __( 'Your accountant gets a copy of each invoice and credit note.', 'nashenski-commerce' );
		$this->heading      = $this->get_default_heading();
		$this->subject      = $this->get_default_subject();
		$this->placeholders = array_fill_keys( array( '{order_date}', '{order_number}' ), '' );

		parent::__construct();

		$this->recipient = (string) \Nashenski\Core\Settings::get( 'documents', 'accountant_email' );
	}

	/**
	 * Sends the copy of an order's document, unless the email is off or has no valid address.
	 *
	 * @param int      $order_id    Order id.
	 * @param string[] $attachments File paths.
	 */
	public function trigger( $order_id, $attachments = array() ) {
		$found = $order_id ? \Nashenski\Store\Orders::get( $order_id ) : false;

		if ( ! $found ) {
			return;
		}

		$this->object       = $found;
		$this->placeholders = array_merge(
			$this->placeholders,
			array(
				'{order_date}'   => wc_format_datetime( $found->get_date_created() ),
				'{order_number}' => $found->get_order_number(),
			)
		);

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $attachments );
		}
	}

	/**
	 * HTML body.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return '<p>' . esc_html( $this->sentence() ) . '</p>';
	}

	/**
	 * Plain body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return $this->sentence();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '{site_title}: order #{order_number} documents for the accountant', 'nashenski-commerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'For your accounts', 'nashenski-commerce' );
	}

	/**
	 * The body sentence.
	 *
	 * @return string
	 */
	private function sentence() {
		/* translators: %s: order number */
		return sprintf( __( 'The copy for order #%s is attached.', 'nashenski-commerce' ), $this->object ? $this->object->get_order_number() : '' );
	}
}
