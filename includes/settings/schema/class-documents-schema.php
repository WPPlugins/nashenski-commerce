<?php
/**
 * Documents section: company details, invoices and N-18, VAT, shipping and payment methods on
 * documents, and the look of the PDF.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Documents\Storage;
use Nashenski\Documents\Pdf_Style;

defined( 'ABSPATH' ) || exit;

/**
 * The fields filter sees the groups nap, invoice and shop only (Eu_Vat adds to invoice there).
 * The groups built from the store after it: other shipping methods, one per enabled payment
 * method, then the PDF look.
 */
class Documents_Schema extends Area_Schema {

	const AREA = 'documents';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Sales documents', 'nashenski-commerce' ), 'documents' );

		add_action( 'update_option_nashenski_documents', array( Pdf_Style::class, 'note_color_change' ), 10, 2 );
		add_action( 'nashenski_settings_saved', array( Pdf_Style::class, 'stop_following_on_own_color' ) );
	}

	/**
	 * All document settings, group by group.
	 */
	public function build_fields() {
		$own = apply_filters(
			'nashenski_settings_schema',
			self::build(
				array(
					'nap'     => self::in_area( 'store', self::company() ),
					'invoice' => self::invoices(),
					'shop'    => self::in_area( 'nra', self::vat_and_refunds() ),
				)
			),
			'documents'
		);

		$store = array();

		// WooCommerce's shipping methods; a shop without WooCommerce has none here.
		foreach ( function_exists( 'WC' ) ? (array) WC()->shipping->get_shipping_methods() : array() as $method ) {
			// Our couriers are couriers; the others are asked.
			if ( 0 !== strpos( $method->id, 'nashenski_' ) ) {
				$store['shippings'][ 'courier_service_' . $method->id ] = array(
					'area' => 'shipping',
					'check',
					/* translators: %s: shipping method name */
					sprintf( __( '%s is a courier service', 'nashenski-commerce' ), $method->method_title ),
				);
			}
		}

		foreach ( self::enabled_gateways() as $gateway ) {
			$store[ $gateway->id ] = self::in_area(
				'nra',
				array(
					'payment_' . $gateway->id  => array(
						'type'    => 'select',
						'title'   => __( 'Payment type for the NRA', 'nashenski-commerce' ),
						'help'    => __( 'How the NRA audit file shows this payment.', 'nashenski-commerce' ),
						'choices' => \Nashenski\Core\Lists::payment_kinds(),
					),
					'pos_' . $gateway->id      => array( 'title' => __( 'Virtual POS number', 'nashenski-commerce' ) ),
					'provider_' . $gateway->id => array( 'title' => __( 'Payment provider ID', 'nashenski-commerce' ) ),
					'refund_' . $gateway->id   => array(
						'type'    => 'select',
						'title'   => __( 'Refund method', 'nashenski-commerce' ),
						'choices' => array( '' => __( 'Use the store default', 'nashenski-commerce' ) ) + \Nashenski\Core\Lists::refund_ways(),
					),
				)
			);
		}

		$this->fields = array_replace( $own, self::build( $store ), array( 'pdf' => self::pdf_fields() ) );
	}

	/**
	 * Company details for the documents and the NRA file.
	 *
	 * @return array Field specs.
	 */
	private static function company() {
		return array(
			'company_name'        => array(
				'title' => __( 'Company Name', 'nashenski-commerce' ),
				'help'  => __( 'As written in the company register.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'manager'             => array(
				'title' => __( 'MOL', 'nashenski-commerce' ),
				'help'  => __( 'The materially responsible person of the company.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'company_id'          => array(
				'title' => __( 'EIK', 'nashenski-commerce' ),
				'help'  => __( 'The company\'s EIK from the register.', 'nashenski-commerce' ),
				'rules' => 'required|eik',
			),
			'vat_exempt_113_9'    => array( 'check', __( 'The company is registered under Art. 113(9) of the VAT Act', 'nashenski-commerce' ) ),
			'vat_number'          => array(
				'title' => __( 'VAT Number', 'nashenski-commerce' ),
				'help'  => __( 'Fill in only if the company is registered for VAT.', 'nashenski-commerce' ),
			),
			'vat_number_required' => array( 'check', __( 'Make the VAT number a required checkout field', 'nashenski-commerce' ) ),
			'phone'               => array(
				'title' => __( 'Company phone Number', 'nashenski-commerce' ),
				'help'  => __( 'A phone number to reach the company.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'town'                => array(
				'title' => __( 'Town or village', 'nashenski-commerce' ),
				'help'  => __( 'Town or village in the company register.', 'nashenski-commerce' ),
			),
			'address'             => array(
				'title' => __( 'Registered address', 'nashenski-commerce' ),
				'help'  => __( 'The address in the company register.', 'nashenski-commerce' ),
				'rules' => 'required',
			),
			'email'               => array(
				'title' => __( 'Shop contact email', 'nashenski-commerce' ),
				'rules' => 'required|email',
			),
			'nra_shop_number'     => array(
				'title' => __( 'NRA shop registration number', 'nashenski-commerce' ),
				'help'  => __( 'The NRA gives it when you register the shop under Art. 52p, Annex 33.', 'nashenski-commerce' ),
			),
			'domain'              => array(
				'title' => __( 'Shop website', 'nashenski-commerce' ),
				'help'  => __( 'The shop\'s web address, written exactly as in your Art. 52p, Annex 33 notice to the NRA.', 'nashenski-commerce' ),
			),
		);
	}

	/**
	 * N-18 and invoices, numbering, texts, copies and the accountant, document clean-up.
	 *
	 * @return array Field specs.
	 */
	private static function invoices() {
		$cleanup = sprintf(
			'<details><summary>%1$s</summary>%2$s <a class="button button-link-delete" href="%3$s">%4$s</a></details>',
			esc_html__( 'Delete all order documents now', 'nashenski-commerce' ),
			esc_html__( 'The order document PDFs of all orders are deleted. Invoices stay.', 'nashenski-commerce' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . Storage::CLEANUP_HOOK ), Storage::CLEANUP_HOOK ) ),
			esc_html__( 'Yes, delete them', 'nashenski-commerce' )
		);

		return array(
			'audit_file'         => array(
				'area' => 'nra',
				'check',
				__( 'N-18 audit file', 'nashenski-commerce' ),
				__( 'Turn on the NRA audit file (XML) in Data exports. The order document is made for every order either way.', 'nashenski-commerce' ),
			),
			'invoices'           => array( 'check', __( 'Enable invoices', 'nashenski-commerce' ), __( 'Add "I want an invoice for a company" to the checkout and make an invoice for every order where it is ticked.', 'nashenski-commerce' ) ),
			// The first choice is the unsaved default (read through Invoice\Mode).
			'invoice_mode'       => array(
				'type'    => 'select',
				'title'   => __( 'How to issue invoices', 'nashenski-commerce' ),
				'desc'    => __( 'Not in the NRA audit file: orders with an invoice are left out of the file and the monthly audit email. In the NRA audit file: they stay in it. That choice needs "N-18 audit file" on.', 'nashenski-commerce' ),
				'choices' => array(
					'request'     => __( 'On request, not in the NRA audit file', 'nashenski-commerce' ),
					'request_nra' => __( 'On request, in the NRA audit file', 'nashenski-commerce' ),
				),
			),
			'issue_on'           => array(
				'type'    => 'select',
				'title'   => __( 'Create documents', 'nashenski-commerce' ),
				'choices' => array(
					'order_created'   => __( 'When the order is placed', 'nashenski-commerce' ),
					'order_completed' => __( 'When the order is completed', 'nashenski-commerce' ),
				),
			),
			'counter_invoice'    => array(
				'area'  => '',
				'title' => __( 'Number of the next NRA document', 'nashenski-commerce' ),
				'help'  => __( 'The next order gets this number.', 'nashenski-commerce' ),
				'rules' => 'required|digits',
			),
			'counter_receipt'    => array(
				'area'  => '',
				'title' => __( 'Number of the next invoice or credit note', 'nashenski-commerce' ),
				'help'  => __( 'When filled, invoices get their own numbers, apart from the NRA documents.', 'nashenski-commerce' ),
				'rules' => 'digits',
			),
			'due_days'           => array(
				'title' => __( 'Days to pay', 'nashenski-commerce' ),
				'help'  => __( 'The due date is the document date plus these days.', 'nashenski-commerce' ),
				'rules' => 'digits',
			),
			'author'             => array(
				'title' => __( 'Document author', 'nashenski-commerce' ),
				'help'  => __( 'This name is printed on every document the plugin makes.', 'nashenski-commerce' ),
			),
			'author_code'        => array(
				'title' => __( 'Signature code', 'nashenski-commerce' ),
				'desc'  => __( 'A code printed on invoices and credit notes in place of a signature.', 'nashenski-commerce' ),
			),
			'footer'             => array( 'title' => __( 'Document footer', 'nashenski-commerce' ) ),
			'amount_words'       => array( 'check', __( 'Total in words', 'nashenski-commerce' ), __( 'Print the total in Bulgarian words under the table, in euro. Older orders in leva stay in leva.', 'nashenski-commerce' ) ),
			'copies'             => array( 'check', __( 'Copies as separate documents', 'nashenski-commerce' ), __( 'Invoice and credit note copies become separate documents, not pages of the original. You can send them to your accountant.', 'nashenski-commerce' ) ),
			'accountant_email'   => array(
				'title' => __( 'Your accountant\'s email', 'nashenski-commerce' ),
				'help'  => __( 'Separate several addresses with commas. Gets the invoice and credit notice copies when separate copy documents are on, and the monthly audit file when that is on.', 'nashenski-commerce' ),
			),
			'monthly_email'      => array(
				'area' => 'nra',
				'check',
				__( 'Email the audit file every month', 'nashenski-commerce' ),
				__( 'On the 1st of each month, the NRA audit file (XML, Ordinance N-18) of the month before goes to the accountant email.', 'nashenski-commerce' ),
			),
			'receipts_keep_days' => array(
				'type'    => 'number',
				'title'   => __( 'Delete order documents after (days)', 'nashenski-commerce' ),
				'help'    => __( 'Saves disk space: the order document PDFs (Bulgarian and English) of older orders are deleted once a day. Invoices, credit notes and refund documents are kept. The document number stays on the order, so the document can be made again. Leave 0 to keep them all.', 'nashenski-commerce' ),
				'desc'    => $cleanup,
				'default' => '0',
			),
		);
	}

	/**
	 * VAT group and how refunds are paid back.
	 *
	 * @return array Field specs.
	 */
	private static function vat_and_refunds() {
		return array(
			'vat_group'     => array(
				'type'    => 'select',
				'title'   => __( 'Tax group', 'nashenski-commerce' ),
				'desc'    => __( 'A: sales exempt from VAT, taxed at 0% or with no VAT charged. B: sales taxed at 20%. G: sales taxed at 9%. Combined: each product gets its own group.', 'nashenski-commerce' ),
				'choices' => array(
					'a' => __( 'Tax group A', 'nashenski-commerce' ),
					'b' => __( 'Tax group B', 'nashenski-commerce' ),
					'g' => __( 'Tax group G', 'nashenski-commerce' ),
				),
			),
			'refund_method' => array(
				'type'    => 'select',
				'title'   => __( 'Refund method', 'nashenski-commerce' ),
				'help'    => __( 'How the customer gets the money back after a cancelled order.', 'nashenski-commerce' ),
				'choices' => \Nashenski\Core\Lists::refund_ways(),
			),
		);
	}

	/**
	 * The PDF look: logo, colours (from TokenForge when it is active), font, paper, spacing,
	 * date format and which boxes print. Defaults come from Invoice\PDF\Style.
	 *
	 * @return array List of fields.
	 */
	public static function pdf_fields() {
		$defaults = Pdf_Style::field_defaults();
		$sizes    = array(
			'small'  => __( 'Small', 'nashenski-commerce' ),
			'medium' => __( 'Mid-size', 'nashenski-commerce' ),
			'large'  => __( 'Large', 'nashenski-commerce' ),
		);
		$look     = array(
			'pdf_logo'         => array(
				'type'  => 'image',
				'title' => __( 'Logo', 'nashenski-commerce' ),
				'desc'  => __( 'Shown at the top of every document. Without one, the site logo from the theme or the site icon is used.', 'nashenski-commerce' ),
			),
			'pdf_logo_size'    => array(
				'type'    => 'select',
				'title'   => __( 'Logo size', 'nashenski-commerce' ),
				'choices' => $sizes,
				'default' => $defaults['logo_size'],
			),
			'pdf_site_details' => array(
				'type'    => 'check',
				'title'   => __( 'Website details', 'nashenski-commerce' ),
				'desc'    => __( 'Show the website name, address, email and phone under the logo', 'nashenski-commerce' ),
				'default' => 'yes',
			),
		);

		if ( Pdf_Style::tokenforge_active() ) {
			$look['pdf_follow_tokenforge'] = array(
				'type'    => 'check',
				'title'   => __( 'Follow TokenForge colours', 'nashenski-commerce' ),
				'desc'    => __( 'Use the TokenForge palette for the colours below, now and after you change it', 'nashenski-commerce' ),
				'default' => 'yes',
			);
		}

		$colours = array(
			'title_color'  => array( __( 'Title colour', 'nashenski-commerce' ), __( 'Document title and website name.', 'nashenski-commerce' ) ),
			'accent_color' => array( __( 'Highlight colour', 'nashenski-commerce' ), __( 'Lines under the header and above the footer.', 'nashenski-commerce' ) ),
			'text_color'   => array( __( 'Text colour', 'nashenski-commerce' ), '' ),
			'table_color'  => array( __( 'Table header background', 'nashenski-commerce' ), '' ),
		);

		foreach ( $colours as $name => list( $title, $desc ) ) {
			$look[ 'pdf_' . $name ] = array(
				'type'    => 'color',
				'title'   => $title,
				'desc'    => $desc,
				'default' => $defaults[ $name ],
			);
		}

		$look += array(
			'pdf_font'        => array(
				'type'    => 'select',
				'title'   => __( 'Font', 'nashenski-commerce' ),
				'desc'    => __( 'Both fonts print Cyrillic and Latin.', 'nashenski-commerce' ),
				'choices' => array(
					'dejavu sans'  => __( 'Sans serif (DejaVu Sans)', 'nashenski-commerce' ),
					'dejavu serif' => __( 'Serif (DejaVu Serif)', 'nashenski-commerce' ),
				),
			),
			'pdf_font_size'   => array(
				'type'    => 'select',
				'title'   => __( 'Text size', 'nashenski-commerce' ),
				'choices' => array(
					'small'  => $sizes['small'],
					'normal' => __( 'Normal', 'nashenski-commerce' ),
					'large'  => $sizes['large'],
				),
				'default' => 'normal',
			),
			'pdf_paper'       => array(
				'type'    => 'select',
				'title'   => __( 'Paper size', 'nashenski-commerce' ),
				'choices' => array(
					'A4'     => __( 'A4', 'nashenski-commerce' ),
					'letter' => __( 'Letter', 'nashenski-commerce' ),
				),
			),
			'pdf_density'     => array(
				'type'    => 'select',
				'title'   => __( 'Spacing', 'nashenski-commerce' ),
				'desc'    => __( 'Line spacing of the supplier and customer boxes and padding of the tables.', 'nashenski-commerce' ),
				'choices' => array(
					'compact'  => __( 'Compact', 'nashenski-commerce' ),
					'normal'   => __( 'Normal', 'nashenski-commerce' ),
					'spacious' => __( 'Spacious', 'nashenski-commerce' ),
				),
				'default' => 'compact',
			),
			'pdf_date_format' => array(
				'type'    => 'select',
				'title'   => __( 'Date format', 'nashenski-commerce' ),
				'choices' => Pdf_Style::date_formats(),
				'default' => 'd.m.Y',
			),
			'pdf_contacts'    => array(
				'type'    => 'check',
				'title'   => __( 'Phone and email', 'nashenski-commerce' ),
				'desc'    => __( 'Show the phone and email of the supplier and the customer', 'nashenski-commerce' ),
				'default' => 'yes',
			),
			'pdf_received_by' => array(
				'type'    => 'check',
				'title'   => __( 'Recipient signature box', 'nashenski-commerce' ),
				'desc'    => __( 'Show the "Received" box with the customer name', 'nashenski-commerce' ),
				'default' => 'yes',
			),
		);

		return self::build( array( 'pdf' => $look ) )['pdf'];
	}

	/**
	 * Payment gateways that are turned on: WooCommerce's, then FluentCart's (id fluent_{slug}; "(FluentCart)"
	 * after the name while WooCommerce runs too).
	 *
	 * @return array
	 */
	private static function enabled_gateways() {
		$gateways = function_exists( 'WC' ) ? WC()->payment_gateways->payment_gateways() : array();
		$gateways = is_array( $gateways ) ? array_filter(
			$gateways,
			function ( $gateway ) {
				return wc_string_to_bool( $gateway->enabled );
			}
		) : array();

		foreach ( \Nashenski\Store\Fluent_Gateways::enabled() as $slug => $title ) {
			$id              = \Nashenski\Store\Fluent_Gateways::PREFIX . $slug;
			$gateways[ $id ] = (object) array(
				'id'    => $id,
				'title' => function_exists( 'WC' ) ? $title . ' (FluentCart)' : $title,
			);
		}

		return $gateways;
	}

	/**
	 * Box titles, with one per enabled payment method, then the filter.
	 *
	 * @return array
	 */
	public function section_titles() {
		$titles = array(
			'nap'       => array(
				'title' => __( 'Company details', 'nashenski-commerce' ),
				'desc'  => __( 'Printed on invoices and used in the NRA audit file.', 'nashenski-commerce' ),
			),
			'invoice'   => array( 'title' => __( 'Invoices and documents', 'nashenski-commerce' ) ),
			'shop'      => array( 'title' => __( 'VAT and refunds', 'nashenski-commerce' ) ),
			'shippings' => array( 'title' => __( 'Shipping on documents', 'nashenski-commerce' ) ),
			'pdf'       => array(
				'title' => __( 'PDF appearance', 'nashenski-commerce' ),
				'desc'  => Pdf_Style::tokenforge_active() ? __( 'TokenForge is active: its colours fill in the fields below, and with "Follow TokenForge colours" on, documents keep matching the website.', 'nashenski-commerce' ) : __( 'Logo, colours, font and paper of invoices, credit notes and order documents.', 'nashenski-commerce' ),
			),
		);

		foreach ( self::enabled_gateways() as $gateway ) {
			/* translators: %s: payment method name */
			$titles[ $gateway->id ] = array( 'title' => sprintf( __( 'Payment by %s', 'nashenski-commerce' ), $gateway->title ) );
		}

		return apply_filters( 'nashenski_settings_sections', $titles, 'documents' );
	}
}
