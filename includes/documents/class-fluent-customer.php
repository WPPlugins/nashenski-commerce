<?php
/**
 * Our documents where FluentCart's customers see their order.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * The customer side of FluentCart orders (docs/plans/fluentcart-f8.md, F8b), as on WooCommerce:
 * - FluentCart's customer emails carry the Bulgarian files (Email_Attachments does it for WooCommerce);
 * - the thank-you page and the order in the customer portal link the invoice, credit notes and PDF vouchers;
 * - smart codes {{nashenski.receipt_number}}, {{nashenski.invoice_number}} and {{nashenski.documents}};
 * - with Fluent PDF, FluentCart's receipt PDF is a copy of our invoice or order document, so an order
 *   never has two invoices.
 */
class Fluent_Customer {

	/** FluentCart email => the file metas it carries (the refunded email: of the order and each refund; the paid email: the PDF vouchers too). */
	const EMAILS = array(
		'order_placed_customer'   => array( '_nashenski_receipt_file', '_nashenski_invoice_file' ),
		'order_paid_customer'     => array( '_nashenski_receipt_file', '_nashenski_invoice_file', '_nashenski_voucher_file' ),
		'order_refunded_customer' => array( '_nashenski_refund_file', '_nashenski_credit_note_file' ),
	);

	/** Our smart codes. */
	const CODES = array( 'nashenski.receipt_number', 'nashenski.invoice_number', 'nashenski.documents' );

	/**
	 * Order id => the file meta FluentCart's receipt PDF was made from in this request, so the email that
	 * attaches that PDF does not carry the same document twice.
	 *
	 * @var array
	 */
	private static $in_receipt = array();

	/**
	 * Hooks into FluentCart (FluentCart active).
	 */
	public static function start() {
		add_filter( 'fluent_cart/email_notification/mailer', array( __CLASS__, 'attach' ), 10, 2 );
		add_action( 'fluent_cart/receipt/thank_you/before_footer_buttons', array( __CLASS__, 'thank_you' ) );
		add_filter( 'fluent_cart/customer/order_details_section_parts', array( __CLASS__, 'portal' ), 10, 2 );
		add_filter( 'fluent_cart/smartcode_fallback', array( __CLASS__, 'smart_code' ), 10, 4 );
		add_filter( 'fluent_cart/editor_shortcodes', array( __CLASS__, 'picker' ) );
		add_filter( 'fluent_cart/pdf/can_generate_receipt', array( __CLASS__, 'can_generate_receipt' ) );
		// After Fluent PDF (10): ours replaces its receipt.
		add_filter( 'fluent_cart/pdf/generate_receipt', array( __CLASS__, 'generate_receipt' ), 20, 2 );
	}

	/**
	 * Our view of the FluentCart order in hook data (a model, or an array with an id, under "order").
	 *
	 * @param mixed $data Hook data.
	 * @return \Nashenski\Store\Fluent_Order|false
	 */
	private static function order( $data ) {
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$id    = is_object( $model ) ? (int) ( $model->id ?? 0 ) : ( is_array( $model ) ? (int) ( $model['id'] ?? 0 ) : 0 );

		return $id > 0 ? Orders::get( Orders::PREFIX . $id ) : false;
	}

	/**
	 * The customer's links to the invoice, credit notes and PDF vouchers, as on WooCommerce's order page; '' without any.
	 *
	 * @param \Nashenski\Store\Fluent_Order $order Order.
	 * @return string
	 */
	private static function links( $order ) {
		$links = Order_Files::customer_links( $order ) . \Nashenski\Coupons\Fluent_Voucher::download_link( $order );

		return '' !== $links ? '<div class="nashenski-docs__files">' . $links . '</div>' : '';
	}

	/**
	 * Filter fluent_cart/email_notification/mailer: the Bulgarian files on FluentCart's customer emails,
	 * under the names people see.
	 *
	 * @param mixed $mailer  FluentCart's Mailer.
	 * @param array $context Event, mail_name, data (the order under "order").
	 * @return mixed
	 */
	public static function attach( $mailer, $context ) {
		$name  = is_array( $context ) ? (string) ( $context['mail_name'] ?? '' ) : '';
		$order = self::order( is_array( $context ) ? ( $context['data'] ?? null ) : null );
		$skip  = $order ? ( self::$in_receipt[ $order->get_id() ] ?? '' ) : '';

		if ( $order ) {
			unset( self::$in_receipt[ $order->get_id() ] );
		}

		if ( ! $order || ! isset( self::EMAILS[ $name ] ) || ! is_object( $mailer ) ) {
			return $mailer;
		}

		$records = 'order_refunded_customer' === $name ? array_merge( array( $order ), $order->get_refunds() ) : array( $order );
		$files   = array();

		foreach ( $records as $record ) {
			foreach ( array_diff( self::EMAILS[ $name ], array( $skip ) ) as $key ) {
				$files = Email_Attachments::attach( $files, $record, $key );
			}
		}

		if ( ! $files ) {
			return $mailer;
		}

		try {
			// The Mailer keeps its list private and adds bare paths only; the whole list is set so our files keep their names.
			$current = ( fn() => $this->attachments )->call( $mailer );
			$mailer->setAttachments( array_merge( is_array( $current ) ? $current : array(), $files ) );
		} catch ( \Throwable $e ) {
			foreach ( $files as $path ) {
				$mailer->addAttachment( $path );
			}
		}

		return $mailer;
	}

	/**
	 * Action fluent_cart/receipt/thank_you/before_footer_buttons: links to the invoice and credit notes.
	 *
	 * @param array $config FluentCart's page data, the order under "order".
	 */
	public static function thank_you( $config ) {
		$order = self::order( $config );

		if ( $order ) {
			echo wp_kses_post( self::links( $order ) );
		}
	}

	/**
	 * Filter fluent_cart/customer/order_details_section_parts: the same links under the order summary in
	 * the customer portal.
	 *
	 * @param mixed $parts Slot => HTML.
	 * @param array $data  The order under "order".
	 * @return mixed
	 */
	public static function portal( $parts, $data ) {
		$order = self::order( $data );

		if ( ! is_array( $parts ) || ! $order ) {
			return $parts;
		}

		$parts['after_summary'] = ( $parts['after_summary'] ?? '' ) . self::links( $order );

		return $parts;
	}

	/**
	 * Filter fluent_cart/smartcode_fallback, called ($code, $data) for a code no parser knows and ($value,
	 * $code, $data, $conditions) for an empty value: our numbers and document links. Other codes come back
	 * unchanged.
	 *
	 * @param mixed $value   The code, or the value so far.
	 * @param mixed ...$more $data; or $code, $data and $conditions.
	 * @return mixed
	 */
	public static function smart_code( $value, ...$more ) {
		$code = count( $more ) >= 2 ? $more[0] : $value;
		$data = count( $more ) >= 2 ? $more[1] : ( $more[0] ?? null );
		$key  = is_string( $code ) ? explode( '|', trim( $code, "{} \t\n" ) )[0] : '';

		if ( ! in_array( $key, self::CODES, true ) ) {
			return $value;
		}

		$order = self::order( $data );

		if ( ! $order ) {
			return '';
		}

		if ( 'nashenski.documents' === $key ) {
			return self::links( $order );
		}

		$number = (string) $order->get_meta( '_nashenski_receipt_number' );

		if ( 'nashenski.invoice_number' === $key ) {
			// A separate invoice counter keeps its own number; shared numbering prints the order document's.
			$own    = (string) $order->get_meta( '_nashenski_invoice_number' );
			$number = $order->get_meta( Tax_Invoice::FILE_META ) ? ( '' !== $own ? $own : $number ) : '';
		}

		return '' !== $number ? str_pad( $number, 10, '0', STR_PAD_LEFT ) : '';
	}

	/**
	 * Filter fluent_cart/editor_shortcodes: our codes in the picker of FluentCart's email editor.
	 *
	 * @param mixed $groups Groups.
	 * @return mixed
	 */
	public static function picker( $groups ) {
		if ( ! is_array( $groups ) ) {
			return $groups;
		}

		$groups['nashenski'] = array(
			'title'      => __( 'Documents', 'nashenski-commerce' ),
			'key'        => 'nashenski',
			'shortcodes' => array(
				'{{nashenski.receipt_number}}' => __( 'Order document number', 'nashenski-commerce' ),
				'{{nashenski.invoice_number}}' => __( 'Invoice number', 'nashenski-commerce' ),
				'{{nashenski.documents}}'      => __( 'Links to the invoice and credit notes', 'nashenski-commerce' ),
			),
		);

		return $groups;
	}

	/**
	 * Filter fluent_cart/pdf/can_generate_receipt: yes while Fluent PDF runs, so FluentCart asks us for the
	 * receipt it attaches to its emails.
	 *
	 * @param mixed $can FluentCart's answer.
	 * @return bool
	 */
	public static function can_generate_receipt( $can ) {
		return (bool) $can || defined( 'FLUENT_PDF' );
	}

	/**
	 * Filter fluent_cart/pdf/generate_receipt: a temporary copy of the order's invoice, else its order
	 * document. FluentCart deletes the file it gets after the download or the email, so never our own.
	 * An order without our documents keeps FluentCart's receipt.
	 *
	 * @param mixed $path FluentCart's (Fluent PDF's) file, or null.
	 * @param array $args The order under "order".
	 * @return mixed
	 */
	public static function generate_receipt( $path, $args ) {
		$order = self::order( $args );

		if ( ! $order ) {
			return $path;
		}

		foreach ( array( Tax_Invoice::FILE_META, Receipt::FILE_META ) as $key ) {
			$id   = $order->get_meta( $key );
			$file = $id ? get_attached_file( $id ) : '';

			if ( ! is_string( $file ) || '' === $file || ! file_exists( $file ) ) {
				continue;
			}

			$dir  = get_temp_dir();
			$name = File_Name::for_record( $order, $key );
			$copy = $dir . wp_unique_filename( $dir, '' !== $name ? $name : 'document.pdf' );

			if ( ! copy( $file, $copy ) ) {
				Shop::log( sprintf( 'The receipt PDF of order #%s was not copied; FluentCart used its own.', $order->get_id() ) );
				return $path;
			}

			// Fluent PDF's receipt is not used: it is a temporary file, so it goes.
			if ( is_string( $path ) && '' !== $path && file_exists( $path ) ) {
				wp_delete_file( $path );
			}

			self::$in_receipt[ $order->get_id() ] = $key;

			return $copy;
		}

		return $path;
	}

	/**
	 * Sends a document to the accountant with wp_mail on shops without WooCommerce (Accountant_Mail is a
	 * WooCommerce email): its texts, in the site language.
	 *
	 * @param mixed  $order_id Order id.
	 * @param string $path     The file.
	 * @param string $name     The name it gets in the email ('' for its own).
	 * @return bool Whether wp_mail took it.
	 */
	public static function mail_accountant( $order_id, $path, $name ) {
		$order = Orders::get( $order_id );
		$to    = array_values( array_filter( array_map( 'trim', explode( ',', (string) \Nashenski\Core\Settings::get( 'documents', 'accountant_email' ) ) ), 'is_email' ) );

		if ( ! $order || ! $to ) {
			return false;
		}

		return (bool) \Nashenski\Core\Text::in_locale(
			get_locale(),
			function () use ( $order, $to, $path, $name ) {
				$number  = (string) $order->get_order_number();
				$subject = strtr(
					__( '{site_title}: order #{order_number} documents for the accountant', 'nashenski-commerce' ),
					array(
						'{site_title}'   => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
						'{order_number}' => $number,
					)
				);
				/* translators: %s: order number */
				$body = sprintf( __( 'The copy for order #%s is attached.', 'nashenski-commerce' ), $number );

				return wp_mail( $to, $subject, $body, array(), '' !== $name ? array( $name => $path ) : array( $path ) );
			}
		);
	}
}
