<?php
/**
 * Abandoned cart reminder email.
 *
 * @package Nashenski
 */

namespace Nashenski\Carts;

defined( 'ABSPATH' ) || exit;

/**
 * The abandoned cart reminder, as a native WooCommerce email. It shows up under
 * WooCommerce > Settings > Emails, uses the store's email look, and its subject and body are editable
 * with placeholders. The body is one textarea; {items} becomes the list of things left in the cart.
 *
 * @var object|null $cart The cart row being reminded.
 * @var array       $data Values for the placeholders (name, items, cart_total, coupon, resume_link).
 */
class Reminder_Mail extends \WC_Email {
	/**
	 * The cart row being reminded.
	 *
	 * @var object|null
	 */
	public $cart = null;

	/**
	 * Values for the placeholders.
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * Set up the email.
	 */
	public function __construct() {
		$this->id             = 'nashenski_abandoned_cart';
		$this->customer_email = true;
		$this->title          = __( 'Abandoned cart reminder', 'nashenski-commerce' );
		$this->description    = __( 'A reminder with the items left in the cart, a link that refills the cart and a single-use coupon. Sent by the Abandoned carts feature. Turn the feature on and set it up under Nashenski Commerce > Abandoned carts.', 'nashenski-commerce' );

		$this->template_html  = 'emails/nashenski-abandoned-cart.php';
		$this->template_plain = 'emails/plain/nashenski-abandoned-cart.php';
		$this->template_base  = nashenski()->base_path() . 'templates/';

		$this->placeholders = array_merge(
			array(
				'{name}'             => '',
				'{items}'            => '',
				'{cart_total}'       => '',
				'{coupon}'           => '',
				'{coupon_line}'      => '',
				'{resume_link}'      => '',
				'{unsubscribe_link}' => '',
			),
			(array) $this->placeholders
		);

		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		/* translators: %s: site name (the {site_title} placeholder) */
		return __( 'You left items in your cart at {site_title}', 'nashenski-commerce' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'You left something in your cart', 'nashenski-commerce' );
	}

	/**
	 * Default body.
	 *
	 * @return string
	 */
	public function get_default_message() {
		return sprintf(
			/* translators: 1: link back to the cart, 2: link that stops the emails. The words in braces are filled in when the email is sent. */
			__( "Hello {name},\n\nYou left these items in your cart:\n\n{items}\n\nTotal: {cart_total}\n\n{coupon_line}\n\n%1\$s\n\nDo not want these emails? %2\$s", 'nashenski-commerce' ),
			'<a href="{resume_link}">' . esc_html__( 'Go back to your cart', 'nashenski-commerce' ) . '</a>',
			'<a href="{unsubscribe_link}">' . esc_html__( 'Unsubscribe here', 'nashenski-commerce' ) . '</a>'
		);
	}

	/**
	 * The standard email fields, plus the editable body.
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		$this->form_fields['message'] = array(
			'title'       => __( 'Email text', 'nashenski-commerce' ),
			'type'        => 'textarea',
			'css'         => 'width:400px; height:150px;',
			'description' => __( 'The body of the reminder. Placeholders: {name}, {items}, {cart_total}, {coupon}, {coupon_line} (the whole sentence about the coupon, empty when there is none), {resume_link}, {unsubscribe_link}, {site_title}. Each line becomes a paragraph.', 'nashenski-commerce' ),
			'default'     => $this->get_default_message(),
			'desc_tip'    => true,
		);
	}

	/**
	 * The body with the placeholders filled.
	 *
	 * @return string
	 */
	public function get_message() {
		return $this->format_string( (string) $this->get_option( 'message', $this->get_default_message() ) );
	}

	/**
	 * The body for the HTML email. Web addresses become links before the shopper's name is filled in,
	 * so text typed at checkout is never turned into a link.
	 *
	 * @return string
	 */
	private function get_message_html() {
		$name                         = isset( $this->placeholders['{name}'] ) ? (string) $this->placeholders['{name}'] : '';
		$this->placeholders['{name}'] = '{name}';
		$message                      = make_clickable( wptexturize( $this->get_message() ) );
		$this->placeholders['{name}'] = $name;

		return str_replace( '{name}', esc_html( $name ), $message );
	}

	/**
	 * Fills the placeholders and sends one reminder to one cart.
	 *
	 * @param object $row  The cart row.
	 * @param array  $data Placeholder values.
	 * @return bool
	 */
	public function send_reminder( $row, $data ) {
		$this->setup_locale();

		$this->cart      = $row;
		$this->object    = $row;
		$this->data      = (array) $data;
		$this->recipient = isset( $row->email ) ? $row->email : '';

		foreach ( array( '{name}', '{items}', '{cart_total}', '{coupon}', '{coupon_line}', '{resume_link}', '{unsubscribe_link}' ) as $key ) {
			$name                       = trim( $key, '{}' );
			$this->placeholders[ $key ] = isset( $this->data[ $name ] ) ? $this->data[ $name ] : '';
		}

		$sent = false;

		if ( $this->is_enabled() && is_email( $this->get_recipient() ) ) {
			$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}

		$this->restore_locale();

		return (bool) $sent;
	}

	/**
	 * HTML content.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			array_merge(
				$this->template_args(),
				array(
					'message'            => $this->get_message_html(),
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => false,
					'plain_text'         => false,
					'email'              => $this,
				)
			),
			'',
			$this->template_base
		);
	}

	/**
	 * Plain text content.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html(
			$this->template_plain,
			array_merge(
				$this->template_args(),
				array(
					'email_heading'      => $this->get_heading(),
					'additional_content' => $this->get_additional_content(),
					'sent_to_admin'      => false,
					'plain_text'         => true,
					'email'              => $this,
				)
			),
			'',
			$this->template_base
		);
	}

	/**
	 * Template variables shared by both formats.
	 *
	 * @return array
	 */
	private function template_args() {
		return array(
			'message' => $this->get_message(),
			'cart'    => $this->cart,
			'data'    => $this->data,
		);
	}
}
