<?php
/**
 * What every document has: the store and customer boxes, the head rows, the bottom table, the
 * number, the logo and the files in Bulgarian and English.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Documents\Storage;
use Nashenski\Core\Cache_Files;
use Nashenski\Documents\Numbering;
use Nashenski\Documents\Order_Lines;
use Nashenski\Documents\Pdf_Renderer;
use Nashenski\Documents\Pdf_Style;
use Automattic\WooCommerce\Admin\Overrides\OrderRefund;
use Nashenski\Store\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Parent of the four documents (receipt, invoice, proforma, credit note). A document of a refund
 * ($refund) and a copy as a file of its own ($copy) are flags. Templates read its public
 * properties and methods.
 */
class Document {
	/**
	 * Order or refund meta of the Bulgarian file of the document (the English one adds _en).
	 */
	const FILE_META = '';

	/**
	 * Lines and totals.
	 *
	 * @var Order_Lines
	 */
	public $order_lines;

	/**
	 * The printer.
	 *
	 * @var Pdf_Renderer
	 */
	public $pdf;

	/**
	 * The order or refund.
	 *
	 * @var \WC_Order|\WC_Order_Refund
	 */
	public $wc_order;

	/**
	 * Store details from the NRA settings.
	 *
	 * @var string
	 */
	public $nap_number;

	/**
	 * Store name.
	 *
	 * @var string
	 */
	public $company_name;

	/**
	 * Responsible person.
	 *
	 * @var string
	 */
	public $mol;

	/**
	 * Company id.
	 *
	 * @var string
	 */
	public $eik;

	/**
	 * VAT number.
	 *
	 * @var string
	 */
	public $vat_number;

	/**
	 * Street address.
	 *
	 * @var string
	 */
	public $address;

	/**
	 * City.
	 *
	 * @var string
	 */
	public $city;

	/**
	 * Phone.
	 *
	 * @var string
	 */
	public $phone_number;

	/**
	 * Email.
	 *
	 * @var string
	 */
	public $email;

	/**
	 * Colour setting (kept for add-ons; the PDF colours come from Style).
	 *
	 * @var string
	 */
	public $color;

	/**
	 * Old setting, kept for add-ons.
	 *
	 * @var string
	 */
	public $add_shipping;

	/**
	 * Who made the document.
	 *
	 * @var string
	 */
	public $prepared_by;

	/**
	 * Their identification code.
	 *
	 * @var string
	 */
	public $identification_code;

	/**
	 * Text under the document.
	 *
	 * @var string
	 */
	public $footer_text;

	/**
	 * Order meta that holds the Bulgarian file (plus _en for the English one).
	 *
	 * @var string
	 */
	public $meta;

	/**
	 * Payment method title (the refund method on refund documents).
	 *
	 * @var string
	 */
	public $payment_method;

	/**
	 * Payment transaction id.
	 *
	 * @var string
	 */
	public $transaction_id;

	/**
	 * Title of the document.
	 *
	 * @var string
	 */
	public $heading;

	/**
	 * Meta that holds the number.
	 *
	 * @var string
	 */
	public $document_number_meta;

	/**
	 * Settings name of the counter the number comes from.
	 *
	 * @var string
	 */
	public $document_number_option;

	/**
	 * Unused, kept for add-ons.
	 *
	 * @var mixed
	 */
	public $logo;

	/**
	 * QR markup (order document only).
	 *
	 * @var string
	 */
	public $qr;

	/**
	 * The refunded order (refund documents only).
	 *
	 * @var \WC_Order|false|null
	 */
	public $parent_order;

	/**
	 * Refund methods by id (refund documents only).
	 *
	 * @var array
	 */
	public $return_methods;

	/**
	 * The chosen refund method id (refund documents only).
	 *
	 * @var string
	 */
	public $return_method;

	/**
	 * Whether the document is about a refund (the customer comes from the refunded order).
	 *
	 * @var bool
	 */
	public $refund = false;

	/**
	 * Whether this is the copy as a file of its own ("Generate separate copy documents"): it reads
	 * the original's number and date, never takes one.
	 *
	 * @var bool
	 */
	public $copy = false;

	/**
	 * What the constructor was given, to make the file again in another language.
	 *
	 * @var mixed
	 */
	private $source;

	/**
	 * Reads the store details and the settings of the documents. A refund, or a refund id, is
	 * loaded again by its id.
	 *
	 * @param \WC_Order|\WC_Order_Refund|int $order Order, refund or refund id.
	 * @param bool                           $copy  The copy as a file of its own.
	 */
	public function __construct( $order, $copy = false ) {
		if ( Orders::is_fluent( $order ) ) {
			$order = is_object( $order ) ? $order : Orders::get( $order );
		} elseif ( ! is_object( $order ) || $order instanceof \WC_Order_Refund ) {
			$order = new OrderRefund( $order );
		}

		$this->source = $order;
		$this->copy   = (bool) $copy;
		$this->refund = Orders::is_refund( $order );

		// Store details and document texts.
		$this->company_name        = \Nashenski\Core\Settings::get( 'store', 'company_name' );
		$this->mol                 = \Nashenski\Core\Settings::get( 'store', 'manager' );
		$this->eik                 = \Nashenski\Core\Settings::get( 'store', 'company_id' );
		$this->address             = \Nashenski\Core\Settings::get( 'store', 'address' );
		$this->city                = \Nashenski\Core\Settings::get( 'store', 'town' );
		$this->phone_number        = \Nashenski\Core\Settings::get( 'store', 'phone' );
		$this->email               = \Nashenski\Core\Settings::get( 'store', 'email' );
		$this->nap_number          = \Nashenski\Core\Settings::get( 'store', 'nra_shop_number' );
		$this->add_shipping        = \Nashenski\Core\Settings::get( 'documents', 'delivery_line' );
		$this->prepared_by         = \Nashenski\Core\Settings::get( 'documents', 'author' );
		$this->identification_code = \Nashenski\Core\Settings::get( 'documents', 'author_code' );
		$this->footer_text         = \Nashenski\Core\Settings::get( 'documents', 'footer' );

		$this->vat_number = \Nashenski\Core\Settings::get( 'store', 'vat_number' );
		$this->color      = preg_match( '/^#[0-9a-f]{6}$/i', (string) \Nashenski\Core\Settings::get( 'documents', 'accent_legacy' ) ) ? \Nashenski\Core\Settings::get( 'documents', 'accent_legacy' ) : '#007fff';

		if ( $this->refund ) {
			$this->parent_order = Orders::get( $order->get_parent_id() );
		} else {
			$this->payment_method = $order->get_payment_method_title();
			$this->transaction_id = $order->get_transaction_id();
		}

		$this->wc_order    = $order;
		$this->order_lines = new Order_Lines( $order );
		$this->meta        = $this->file_meta();

		// Everything but the order document leaves a voucher line off (Order_Lines).
		$this->order_lines->invoice = ! $this instanceof Receipt;

		list( $this->document_number_meta, $this->document_number_option ) = $this->numbering();

		$this->pdf     = new Pdf_Renderer( $this );
		$this->heading = $this->default_title();
		$this->setup();
	}

	/**
	 * Order or refund meta of the Bulgarian file.
	 *
	 * @return string
	 */
	protected function file_meta() {
		return static::FILE_META;
	}

	/**
	 * Number meta and counter option of the document: the order's or the refund's own number.
	 *
	 * @return string[]
	 */
	protected function numbering() {
		return array( $this->refund ? '_nashenski_refund_number' : '_nashenski_receipt_number', 'next_invoice_number' );
	}

	/**
	 * The separate invoice counter when it is set (or, with $typed, when the order has a typed
	 * invoice number), else the numbering given.
	 *
	 * @param string[] $otherwise Number meta and counter option.
	 * @param bool     $typed     Whether a typed invoice number counts.
	 * @return string[]
	 */
	protected function separate_counter_or( $otherwise, $typed = false ) {
		if ( \Nashenski\Core\Settings::single( 'counter_receipt' ) || ( $typed && $this->wc_order->get_meta( '_nashenski_invoice_number' ) ) ) {
			return array( '_nashenski_invoice_number', 'next_invoice_separate_number' );
		}

		return $otherwise;
	}

	/**
	 * The title of a new document (filterable in each document).
	 *
	 * @return string
	 */
	protected function default_title() {
		return '';
	}

	/**
	 * Last step of the constructor, for what a document adds. The payment method printed on a
	 * refund document is the refund method of the order's payment method, else the shop's.
	 */
	protected function setup() {
		if ( $this->refund ) {
			$own                  = \Nashenski\Accounting\Nra\Refund::gateway_method( $this->parent_order );
			$this->return_methods = \Nashenski\Core\Lists::refund_ways();
			$this->return_method  = '' !== $own ? $own : \Nashenski\Core\Settings::get( 'nra', 'refund_method' );
			$this->payment_method = $this->return_methods[ $this->return_method ]['label'] ?? '';
		}
	}

	/**
	 * A meta of the order or refund, or $otherwise when it is empty.
	 *
	 * @param string $key       Meta key.
	 * @param mixed  $otherwise Value without the meta.
	 * @return mixed
	 */
	protected function saved( $key, $otherwise = '' ) {
		$value = $this->wc_order->get_meta( $key );

		return $value ? $value : $otherwise;
	}

	/**
	 * Rows at the top: number, dates, place, order number.
	 *
	 * @return array Key => array( label, value ).
	 */
	public function header_rows() {
		if ( $this->refund ) {
			return apply_filters( 'nashenski_document_header_rows', $this->refund_head_items(), $this );
		}

		$items  = array();
		$number = $this->number();
		$date   = $this->format_date( $this->issued_on() );

		if ( null !== $number && '' !== (string) $number ) {
			$items['reference'] = self::head( '№', str_pad( $number, 10, '0', STR_PAD_LEFT ) );
		}

		$items += array(
			'date'         => self::head( __( 'Order date', 'nashenski-commerce' ), $date ),
			'date-of-tax'  => self::head( __( 'Tax event date', 'nashenski-commerce' ), $date ),
			'due-date'     => self::head( __( 'Due date', 'nashenski-commerce' ), $this->format_date( $this->due_on() ) ),
			'address'      => self::head( __( 'Place of sale', 'nashenski-commerce' ), $this->city ),
			'order-number' => self::head( __( 'Order number', 'nashenski-commerce' ), $this->wc_order->get_order_number() ),
		);

		return apply_filters( 'nashenski_document_header_rows', $items, $this );
	}

	/**
	 * Head rows of a refund before the filter: its number (always), its date in the three date
	 * rows, place and the refunded order's number.
	 *
	 * @return array
	 */
	protected function refund_head_items() {
		$on = $this->format_date( $this->wc_order->get_date_created() );

		return array(
			'reference'    => self::head( '№', str_pad( (string) $this->number(), 10, '0', STR_PAD_LEFT ) ),
			'date'         => self::head( __( 'Order date', 'nashenski-commerce' ), $on ),
			'date-of-tax'  => self::head( __( 'Tax event date', 'nashenski-commerce' ), $on ),
			'due-date'     => self::head( __( 'Due date', 'nashenski-commerce' ), $on ),
			'address'      => self::head( __( 'Place of sale', 'nashenski-commerce' ), $this->city ),
			'order-number' => self::head( __( 'Order number', 'nashenski-commerce' ), $this->parent_order->get_order_number() ),
		);
	}

	/**
	 * Headers of the product table.
	 *
	 * @return array List of array( label, class ).
	 */
	public function columns() {
		$headers = array();

		foreach ( array( __( 'Product', 'nashenski-commerce' ), __( 'Quantity', 'nashenski-commerce' ), __( 'Vat', 'nashenski-commerce' ), __( 'Price', 'nashenski-commerce' ), __( 'Total amount', 'nashenski-commerce' ) ) as $label ) {
			$headers[] = array(
				'label' => $label,
				'class' => '',
			);
		}

		return apply_filters( 'nashenski_document_columns', $headers, $this );
	}

	/**
	 * The store box.
	 *
	 * @return array
	 */
	public function seller_lines() {
		$contacts = $this->shows_contacts();
		$lines    = array(
			'company_name' => $this->company_name,
			/* translators: %s: company id (EIK) */
			'eik'          => self::labelled( __( 'EIK: %s', 'nashenski-commerce' ), $this->eik ),
			/* translators: %s: VAT number */
			'vat_number'   => self::labelled( __( 'VAT Number: %s', 'nashenski-commerce' ), $this->vat_number ),
			/* translators: %s: responsible person (MOL) */
			'mol'          => self::labelled( __( 'MOL: %s', 'nashenski-commerce' ), $this->mol ),
			'address'      => self::joined( array( $this->address, $this->city ) ),
			/* translators: %s: phone number */
			'phone'        => $contacts ? self::labelled( __( 'Phone: %s', 'nashenski-commerce' ), $this->phone_number ) : '',
			/* translators: %s: email address */
			'email'        => $contacts ? self::labelled( __( 'E-mail: %s', 'nashenski-commerce' ), $this->email ) : '',
		);

		return apply_filters( 'nashenski_document_seller_lines', self::lines( $lines ), $this );
	}

	/**
	 * The customer box: the company when the customer asked for a company invoice, else the person.
	 *
	 * @return array
	 */
	public function buyer_lines() {
		$customer = $this->customer_order();
		$contacts = $this->shows_contacts();
		/* translators: %s: phone number */
		$phone = $contacts ? self::labelled( __( 'Phone: %s', 'nashenski-commerce' ), $customer->get_billing_phone() ) : '';
		/* translators: %s: email address */
		$email = $contacts ? self::labelled( __( 'E-mail: %s', 'nashenski-commerce' ), $customer->get_billing_email() ) : '';

		if ( '1' === (string) $customer->get_meta( '_billing_nashenski_is_company' ) ) {
			$lines = array(
				$customer->get_billing_company(),
				/* translators: %s: company id (EIK) */
				self::labelled( __( 'EIK: %s', 'nashenski-commerce' ), $customer->get_meta( '_billing_nashenski_company_id' ) ),
				/* translators: %s: VAT number */
				self::labelled( __( 'VAT Number: %s', 'nashenski-commerce' ), $customer->get_meta( '_billing_vat_number' ) ),
				/* translators: %s: responsible person (MOL) */
				self::labelled( __( 'MOL: %s', 'nashenski-commerce' ), $customer->get_meta( '_billing_nashenski_manager' ) ),
				self::joined( array( $customer->get_meta( '_billing_nashenski_company_address' ), $customer->get_meta( '_billing_nashenski_company_town' ) ) ),
				$phone,
				$email,
			);
			$lines = apply_filters( 'nashenski_document_buyer_company', $lines, $customer );
		} else {
			$lines = array(
				$customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name(),
				self::joined( array( $customer->get_billing_address_1() . ' ' . $customer->get_billing_address_2(), $customer->get_billing_city() . ' ' . $customer->get_billing_postcode() ) ),
				$phone,
				$email,
			);
			$lines = apply_filters( 'nashenski_document_buyer_person', $lines, $customer );
		}

		return apply_filters( 'nashenski_document_buyer_lines', self::lines( $lines ), $this );
	}

	/**
	 * Labels of the bottom table, matching extra_values().
	 *
	 * @return string[]
	 */
	public function extra_labels() {
		$labels = array_keys( $this->bottom_table() );

		return apply_filters( 'nashenski_document_extra_labels', $labels, $this );
	}

	/**
	 * Values of the bottom table, matching extra_labels().
	 *
	 * @return string[]
	 */
	public function extra_values() {
		$values = array_values( $this->bottom_table() );

		return apply_filters( 'nashenski_document_extra_values', $values, $this );
	}

	/**
	 * The saved number, or the next one of the counter (saved on the order).
	 *
	 * @return mixed
	 * @throws \RuntimeException When no number can be taken.
	 */
	public function number() {
		return Numbering::allocate( $this->wc_order, $this->document_number_meta, $this->document_number_option );
	}

	/**
	 * The date the document is about.
	 *
	 * @return mixed
	 */
	public function issued_on() {
		return $this->wc_order->get_date_created();
	}

	/**
	 * The payment date.
	 *
	 * @return mixed
	 */
	public function due_on() {
		return $this->issued_on();
	}

	/**
	 * Sets the title.
	 *
	 * @param string $title Title.
	 */
	public function title_as( $title ) {
		$this->heading = $title;
	}

	/**
	 * Runs after a file was saved; for documents that need it.
	 */
	public function on_file_saved() {}

	/**
	 * Makes and saves the file in Bulgarian and in English, whatever the site language. Each
	 * language gets a fresh document, so titles, texts and filters follow it.
	 */
	public function write_pdf() {
		$class  = static::class;
		$source = $this->source;
		$copy   = $this->copy;

		foreach ( array(
			'bg_BG' => '',
			'en_US' => '_en',
		) as $locale => $suffix ) {
			\Nashenski\Core\Text::in_locale(
				$locale,
				function () use ( $class, $source, $copy, $suffix ) {
					$document        = new $class( $source, $copy );
					$document->meta .= $suffix;
					$document->build_file();
				}
			);
		}

		// Refund documents saved through their own copy of the refund.
		$this->wc_order->read_meta_data( true );
	}

	/**
	 * A date in the format of the PDF settings; text that is no date comes back as it is.
	 *
	 * @param mixed $date WC_DateTime or a date text.
	 * @return string
	 */
	public function format_date( $date ) {
		if ( $date instanceof \WC_DateTime || $date instanceof \Nashenski\Store\Fluent_Date ) {
			return $date->date_i18n( Pdf_Style::get()['date_format'] ); // The day in the site time zone.
		}

		$time = strtotime( (string) $date );

		return $time ? date_i18n( Pdf_Style::get()['date_format'], $time ) : (string) $date;
	}

	/**
	 * Attachment id of the logo: the PDF setting, else the theme logo, else the site icon.
	 *
	 * @return int
	 */
	public static function get_logo_id() {
		$id = absint( \Nashenski\Core\Settings::get( 'documents', 'pdf_logo' ) );
		$id = $id ? $id : absint( get_theme_mod( 'custom_logo' ) );
		$id = $id ? $id : absint( get_option( 'site_icon' ) );

		return apply_filters( 'nashenski_document_logo', $id );
	}

	/**
	 * The logo as a copy in the plugin's cache folder, sized to the logo box.
	 *
	 * @return array src (file name in the logo folder), width and height; empty without a logo.
	 */
	public static function get_logo_img() {
		return self::logo_img( self::get_logo_id(), Pdf_Style::logo_box() );
	}

	/**
	 * A logo image as a copy in the plugin's cache folder, sized to a box (also for a PDF with a look of its own,
	 * such as the voucher).
	 *
	 * @param int   $id  Attachment id, 0 for none.
	 * @param array $box Width and height of the logo box in pixels.
	 * @return array src (file name in the logo folder), width and height; empty without a logo.
	 */
	public static function logo_img( $id, array $box ) {
		$file  = $id ? get_attached_file( $id ) : false;
		$local = $file && ( wp_is_stream( $file ) || is_readable( $file ) );
		// An offload or CDN plugin can keep the image only at its URL (the file in uploads is gone): fetch it from there.
		$url = $file && ! $local ? (string) wp_get_attachment_url( $id ) : '';

		if ( ! $local && '' === $url ) {
			return array();
		}

		$folder = Cache_Files::cache_folder( 'pdf-logo' );
		$stamp  = $file . '|' . get_post_field( 'post_modified_gmt', $id ) . '|' . ( $local && ! wp_is_stream( $file ) ? filemtime( $file ) : $url );
		$ext    = strtolower( pathinfo( wp_basename( $file ), PATHINFO_EXTENSION ) );
		$name   = md5( $stamp ) . ( preg_match( '/^[a-z0-9]{2,5}$/', $ext ) ? '.' . $ext : '' );
		$copy   = $folder . $name;
		$svg    = 'svg' === $ext;

		// A copy that is not an image (a download cut short) is made again.
		if ( ! is_file( $copy ) || ( ! $svg && ! wp_getimagesize( $copy ) ) ) {
			$bytes = $local ? Cache_Files::fetch_file( $file ) : self::fetch_logo_url( $url );

			if ( ! is_string( $bytes ) || '' === $bytes || ! wp_mkdir_p( $folder ) || ! Cache_Files::write( $copy, $bytes ) ) {
				return array();
			}
		}

		Pdf_Renderer::allow_folder( $folder );

		list( $box_width, $box_height ) = $box;

		$size   = $svg ? false : wp_getimagesize( $copy );
		$width  = (int) ( $size[0] ?? 0 );
		$height = (int) ( $size[1] ?? 0 );

		// An SVG, or an image whose size cannot be read, fills the box height.
		if ( ! $width || ! $height ) {
			return array(
				'src'    => $name,
				'width'  => 0,
				'height' => $box_height,
			);
		}

		$scale = min( 1, $box_width / $width, $box_height / $height );

		return array(
			'src'    => $name,
			'width'  => (int) round( $width * $scale ),
			'height' => (int) round( $height * $scale ),
		);
	}

	/**
	 * The logo from its attachment URL: the body of a 200 image reply, else ''.
	 *
	 * @param string $url Attachment URL.
	 * @return string
	 */
	private static function fetch_logo_url( $url ) {
		// A failed fetch waits 15 minutes, so a run of PDFs does not wait 10 seconds each.
		$miss = 'nashenski_logo_miss_' . md5( $url );
		if ( get_transient( $miss ) ) {
			return '';
		}

		$limit = 2 * MB_IN_BYTES;
		$reply = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'limit_response_size' => $limit,
			)
		);
		$image = ! is_wp_error( $reply ) && 200 === (int) wp_remote_retrieve_response_code( $reply ) && 0 === strpos( (string) wp_remote_retrieve_header( $reply, 'content-type' ), 'image/' );
		$body  = $image ? (string) wp_remote_retrieve_body( $reply ) : '';

		// A body cut at the limit is a broken image: no logo then.
		if ( ! $image || strlen( $body ) >= $limit ) {
			set_transient( $miss, 1, 15 * MINUTE_IN_SECONDS );
			return '';
		}

		return $body;
	}

	/**
	 * Name, address, email and phone of the site for the PDF header.
	 *
	 * @return array
	 */
	public function get_site_details() {
		$details = array();

		if ( 'no' !== \Nashenski\Core\Settings::get( 'documents', 'pdf_site_details' ) ) {
			$home    = wp_parse_url( home_url() );
			$email   = $this->email ? $this->email : get_option( 'woocommerce_email_from_address' );
			$details = array_filter(
				array(
					'name'  => get_bloginfo( 'name' ),
					'url'   => untrailingslashit( ( $home['host'] ?? '' ) . ( $home['path'] ?? '' ) ),
					'email' => $email,
					'phone' => $this->phone_number,
				)
			);
		}

		return apply_filters( 'nashenski_document_site_details', $details, $this );
	}

	/**
	 * Prints the logo and the site details.
	 */
	public function logo_html() {
		$logo = self::get_logo_img();

		if ( $logo ) {
			// "/<name>": Dompdf finds it in its allowed folders (the logo folder, see PDF::allow_folder()), so the
			// path of uploads never goes into the URL: a folder name with a space would become %20, which Dompdf does not decode.
			printf(
				'<img class="site-logo" src="%s"%s height="%d" alt="">',
				esc_url( '/' . $logo['src'] ),
				$logo['width'] ? ' width="' . (int) $logo['width'] . '"' : '',
				(int) $logo['height']
			);
		}

		$details = $this->get_site_details();

		if ( $details ) {
			echo '<div class="site-details">';

			foreach ( $details as $key => $value ) {
				printf( '<p class="site-details__%s">%s</p>', esc_attr( $key ), esc_html( $value ) );
			}

			echo '</div>';
		}
	}

	/**
	 * Prints the QR code, when the document has one.
	 */
	public function render_pdf_qr() {
		$qr = apply_filters( 'nashenski_document_qr', $this->qr, $this );

		if ( ! empty( $qr ) ) {
			echo '<div class="qr">' . wp_kses( $qr, 'post', array_merge( wp_allowed_protocols(), array( 'data' ) ) ) . '</div>';
		}
	}

	/**
	 * The order of the customer (the refunded order on refund documents).
	 *
	 * @return \WC_Order
	 */
	protected function customer_order() {
		return $this->parent_order ? $this->parent_order : $this->wc_order;
	}

	/**
	 * Makes and saves this document's file.
	 */
	protected function build_file() {
		$this->save_pdf( $this->pdf->render() );
	}

	/**
	 * One file with the original and then the copy; with separate copies only the original.
	 *
	 * @param string $copy_title Title of the copy.
	 */
	protected function generate_original_and_copy( $copy_title ) {
		if ( 'yes' === \Nashenski\Core\Settings::get( 'documents', 'copies' ) ) {
			$this->save_pdf( $this->pdf->render() );
			return;
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$parts = array();

		try {
			foreach ( array( $this->heading, $copy_title ) as $title ) {
				$this->title_as( $title );
				$part    = wp_tempnam( 'nashenski-document' );
				$parts[] = $part;
				// A mode is always passed: without one WordPress reads FS_CHMOD_FILE, undefined at checkout, in cron and WP-CLI.
				Cache_Files::filesystem()->put_contents( $part, $this->pdf->render(), 0600 );
			}

			$this->save_pdf( Pdf_Renderer::merge( $parts ) );
		} finally {
			array_map( 'wp_delete_file', $parts );
		}
	}

	/**
	 * Stores the file, replaces the one before and saves the order or refund. A storage failure
	 * changes nothing.
	 *
	 * @param string $contents PDF.
	 */
	protected function save_pdf( $contents ) {
		$name = apply_filters( 'nashenski_document_file_name', uniqid( wp_rand(), true ), $this );
		$id   = Storage::save( $name, 'pdf', $contents );

		if ( ! $id ) {
			return;
		}

		$old = $this->wc_order->get_meta( $this->meta );

		if ( $old ) {
			wp_delete_attachment( $old );
		}

		$this->wc_order->update_meta_data( $this->meta, $id );
		$this->wc_order->save();
		$this->on_file_saved();
	}

	/**
	 * A date plus the payment days of the settings, as d-m-Y; the date itself without them.
	 *
	 * @param mixed $date Date text or WC_DateTime.
	 * @return mixed
	 */
	protected function plus_due_days( $date ) {
		$days = \Nashenski\Core\Settings::get( 'documents', 'due_days' );

		return $days ? date_i18n( 'd-m-Y', strtotime( $date . ' + ' . $days . ' days' ) ) : $date;
	}

	/**
	 * Whether the "Received" box prints.
	 *
	 * @return bool
	 */
	protected function shows_received() {
		return 'no' !== Pdf_Style::get()['show_received'];
	}

	/**
	 * Trimmed lines without the empty ones (keys kept, '0' kept).
	 *
	 * @param array $lines Lines.
	 * @return array
	 */
	protected static function lines( $lines ) {
		return array_filter(
			array_map( 'trim', array_map( 'strval', $lines ) ),
			function ( $line ) {
				return '' !== $line;
			}
		);
	}

	/**
	 * The bottom table, label => value, each part only when it applies.
	 *
	 * @return array
	 */
	private function bottom_table() {
		$table = array();

		if ( ! empty( $this->payment_method ) ) {
			$table[ __( 'Paid by', 'nashenski-commerce' ) ] = $this->payment_method;
		}

		if ( ! $this->refund && 'bacs' === $this->wc_order->get_payment_method() ) {
			$table[ __( 'Bank details', 'nashenski-commerce' ) ] = $this->bank_accounts();
		}

		if ( ! empty( $this->transaction_id ) ) {
			$table[ __( 'Payment ID', 'nashenski-commerce' ) ] = $this->transaction_id;
		}

		if ( ! empty( $this->prepared_by ) || ! empty( $this->identification_code ) ) {
			$table[ __( 'Issued by', 'nashenski-commerce' ) ] = $this->prepared_by . ' ' . $this->identification_code;
		}

		if ( $this->shows_received() ) {
			$customer = $this->customer_order();

			$table[ __( 'Recipient name', 'nashenski-commerce' ) ] = $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name();
		}

		return $table;
	}

	/**
	 * The shop's bank accounts of the bank transfer payment, as HTML.
	 *
	 * @return string
	 */
	private function bank_accounts() {
		$html = '';

		foreach ( (array) get_option( 'woocommerce_bacs_accounts', array() ) as $account ) {
			$html .= '<strong>' . esc_html__( 'Name of the bank', 'nashenski-commerce' ) . ':</strong> ' . esc_html( $account['bank_name'] ?? '' ) . ' <br>'
				. '<strong>IBAN:</strong> ' . esc_html( $account['iban'] ?? '' ) . ' <br>'
				. '<strong>BIC:</strong> ' . esc_html( $account['bic'] ?? '' ) . ' <br>';
		}

		return $html;
	}

	/**
	 * Whether store and customer phone and email print.
	 *
	 * @return bool
	 */
	private function shows_contacts() {
		return 'no' !== Pdf_Style::get()['show_contacts'];
	}

	/**
	 * A head row.
	 *
	 * @param string $label Label.
	 * @param mixed  $value Value.
	 * @return array
	 */
	private static function head( $label, $value ) {
		return array(
			'label' => $label,
			'value' => $value,
		);
	}

	/**
	 * A labelled value, or '' when there is no value.
	 *
	 * @param string $format Text with %s.
	 * @param mixed  $value  Value.
	 * @return string
	 */
	private static function labelled( $format, $value ) {
		return '' === trim( (string) $value ) ? '' : sprintf( $format, $value );
	}

	/**
	 * Non-empty parts joined with a comma.
	 *
	 * @param array $parts Parts.
	 * @return string
	 */
	private static function joined( $parts ) {
		return implode( ', ', self::lines( $parts ) );
	}
}
