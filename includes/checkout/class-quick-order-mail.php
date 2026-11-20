<?php
/**
 * The shopper's "we received your quick order" email.
 *
 * @package Nashenski
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * A WooCommerce customer email (WooCommerce > Settings > Emails), sent after a quick order when
 * "Confirmation email" is on in the quick order settings. WooCommerce's email header and footer
 * wrap one short message.
 */
class Quick_Order_Mail extends \WC_Email {

	/**
	 * Sets the email up.
	 */
	public function __construct() {
		$this->id             = 'nashenski_quick_order_received';
		$this->customer_email = true;
		$this->title          = __( 'Quick order received', 'nashenski-commerce' );
		$this->description    = __( 'Tells the shopper that the quick order arrived and that you will call to confirm it. Sent when "Confirmation email" is on in the quick order settings.', 'nashenski-commerce' );
		$this->placeholders   = array_merge(
			array(
				'{order_number}' => '',
				'{name}'         => '',
			),
			(array) $this->placeholders
		);

		parent::__construct();
	}

	/**
	 * Sends the email for a quick order.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function trigger( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$this->setup_locale();
		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->placeholders['{name}']         = \Nashenski\Core\Text::without_links( $order->get_billing_first_name() );

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '{site_title}: we received your quick order #{order_number}', 'nashenski-commerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Thank you for your order', 'nashenski-commerce' );
	}

	/**
	 * The message.
	 *
	 * @return string
	 */
	private function message() {
		return $this->format_string( __( 'Hello {name}, we have your quick order and will contact you to confirm it. No payment is needed now.', 'nashenski-commerce' ) );
	}

	/**
	 * HTML body inside WooCommerce's email header and footer.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( 'emails/email-header.php', array( 'email_heading' => $this->get_heading() ) )
			. '<p>' . esc_html( $this->message() ) . '</p>'
			. wc_get_template_html( 'emails/email-footer.php', array( 'email' => $this ) );
	}

	/**
	 * Plain body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return $this->message();
	}
}
