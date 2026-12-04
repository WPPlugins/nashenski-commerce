<?php
/**
 * Company fields at the FluentCart checkout.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart has its own company name, legal registration ID and VAT fields (docs/plans/fluentcart.md, F7).
 * As on the WooCommerce checkout (Company_Fields, Company_Billing):
 * - the legal registration ID is the EIK: it is labelled so and, for a buyer from Bulgaria, checked with
 *   Company_Fields::validate_eik();
 * - while invoices are on (Documents\Mode::enabled()), the business section gets the MOL, registered town
 *   and registered address, required for a business order, saved under WooCommerce's order meta names and
 *   shown in a Company box on FluentCart's order screen.
 */
class Fluent_Company {
	/** Posted field => order meta, the names of the WooCommerce company fields. */
	const FIELDS = array(
		'nashenski_manager'         => '_billing_nashenski_manager',
		'nashenski_company_town'    => '_billing_nashenski_company_town',
		'nashenski_company_address' => '_billing_nashenski_company_address',
	);

	/**
	 * Hooks FluentCart's checkout, order screen and labels.
	 */
	public static function start() {
		add_filter( 'fluent_cart/checkout/validate_data', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'fluent_cart/checkout/b2b_extra_fields', array( __CLASS__, 'render' ) );
		add_action( 'fluent_cart/checkout/prepare_other_data', array( __CLASS__, 'save' ) );
		add_filter( 'fluent_cart/widgets/single_order_page', array( __CLASS__, 'widget' ), 10, 2 );
		add_action( 'fluent_cart/loading_app', array( __CLASS__, 'scripts' ) );
		add_filter( 'gettext_fluent-cart', array( __CLASS__, 'label' ), 10, 2 );
		add_filter( 'fluent_cart/tax/country_business_id_labels', array( __CLASS__, 'receipt_labels' ) );
	}

	/**
	 * Whether the shop issues invoices, so the company fields are asked.
	 *
	 * @return bool
	 */
	public static function fields_on() {
		return \Nashenski\Documents\Mode::enabled();
	}

	/**
	 * The added fields' labels at checkout.
	 *
	 * @return array Posted field => label.
	 */
	private static function labels() {
		return array(
			'nashenski_manager'         => __( 'MOL (responsible person)', 'nashenski-commerce' ),
			'nashenski_company_town'    => __( 'Registered town', 'nashenski-commerce' ),
			'nashenski_company_address' => __( 'Registered address', 'nashenski-commerce' ),
		);
	}

	/**
	 * Whether the posted form is a business order: the "I am purchasing as a business" box, or B2B Only Mode.
	 *
	 * @param array $data Posted form or the cart's form data.
	 * @return bool
	 */
	private static function is_business( array $data ) {
		return 'yes' === ( $data['is_business'] ?? '' ) || ( class_exists( \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::class ) && \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::isB2BOnlyMode() );
	}

	/**
	 * Filter fluent_cart/checkout/validate_data: a business order needs the added fields, and from Bulgaria a valid EIK when one is typed.
	 *
	 * @param mixed $errors Errors by field.
	 * @param array $args   data (the posted form) and cart.
	 * @return array
	 */
	public static function validate( $errors, $args ) {
		$errors = is_array( $errors ) ? $errors : array();
		$data   = (array) ( $args['data'] ?? array() );

		if ( ! self::is_business( $data ) ) {
			return $errors;
		}

		if ( self::fields_on() ) {
			foreach ( self::labels() as $name => $label ) {
				if ( '' === trim( (string) ( $data[ $name ] ?? '' ) ) ) {
					/* translators: %s: field label */
					$errors[ $name ]['required'] = esc_html( sprintf( __( '%s is a required field.', 'nashenski-commerce' ), $label ) );
				}
			}
		}

		// A saved address card posts no country; the EIK rule then applies, as for a Bulgarian shop's buyers.
		$country = strtoupper( (string) ( $data['billing_country'] ?? '' ) );

		if ( '' !== $country && 'BG' !== $country ) {
			return $errors;
		}

		$eik = Company_Fields::validate_eik( $data['billing_legal_registration_id'] ?? '' );

		if ( is_wp_error( $eik ) ) {
			// FluentCart prints the message as HTML.
			$errors['billing_legal_registration_id']['nashenski_eik'] = esc_html( $eik->get_error_message() );
		}

		return $errors;
	}

	/**
	 * Action fluent_cart/checkout/b2b_extra_fields: the added fields in FluentCart's business section, in its
	 * own markup, so its script makes them required only while the section shows.
	 *
	 * @param mixed $data cart.
	 */
	public static function render( $data ) {
		if ( ! self::fields_on() ) {
			return;
		}

		$cart    = ( (array) $data )['cart'] ?? null;
		$form    = is_object( $cart ) ? (array) ( ( (array) $cart->checkout_data )['form_data'] ?? array() ) : array();
		$visible = self::is_business( $form );

		foreach ( self::labels() as $name => $label ) {
			printf(
				'<div data-fluent-cart-checkout-page-form-input-wrapper class="fct_input_wrapper" id="%1$s_wrapper" data-fct-label="%2$s" data-fct-field="input"><label for="%1$s" class="sr-only">%3$s</label><input type="text" name="%1$s" id="%1$s" placeholder="%2$s" value="%4$s" aria-label="%3$s" data-b2b-required="yes"%5$s /></div>',
				esc_attr( $name ),
				esc_attr( $label . ' *' ),
				esc_html( $label ),
				esc_attr( (string) ( $form[ $name ] ?? '' ) ),
				$visible ? ' required aria-required="true"' : ''
			);
		}
	}

	/**
	 * Action fluent_cart/checkout/prepare_other_data: the added fields on a business order.
	 *
	 * @param array $data order, request_data (the posted form) and more.
	 */
	public static function save( $data ) {
		$order   = $data['order'] ?? null;
		$request = (array) ( $data['request_data'] ?? array() );

		if ( ! self::fields_on() || ! self::is_business( $request ) || ! is_object( $order ) || ! method_exists( $order, 'updateMeta' ) ) {
			return;
		}

		foreach ( self::FIELDS as $name => $meta ) {
			$order->updateMeta( $meta, sanitize_text_field( wp_unslash( (string) ( $request[ $name ] ?? '' ) ) ) );
		}
	}

	/**
	 * Filter fluent_cart/widgets/single_order_page: the added fields for FluentCart's "Business Information"
	 * block. FluentCart draws that block from a fixed list, so assets/js/fluent-company.js copies these rows
	 * (in the block's own markup) into it, found by the order's company name, EIK or VAT number, and hides this
	 * card; without that block the card shows them itself.
	 *
	 * @param mixed $widgets Widgets.
	 * @param mixed $data    order_id, order_uuid, order.
	 * @return array
	 */
	public static function widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$order   = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! \Nashenski\Store\Orders::may_view_fluent() || ! is_object( $order ) || ! method_exists( $order, 'getMeta' ) ) {
			return $widgets;
		}

		$labels = array(
			'_billing_nashenski_manager'         => __( 'MOL', 'nashenski-commerce' ),
			'_billing_nashenski_company_town'    => __( 'Town of the registered office', 'nashenski-commerce' ),
			'_billing_nashenski_company_address' => __( 'Address of the registered office', 'nashenski-commerce' ),
		);
		$rows   = '';

		foreach ( $labels as $meta => $label ) {
			$value = trim( (string) $order->getMeta( $meta, '' ) );
			$rows .= '' === $value ? '' : sprintf( '<div class="flex items-baseline gap-1 nashenski-company-row"><strong class="shrink-0">%s:</strong><span>%s</span></div>', esc_html( $label ), esc_html( $value ) );
		}

		if ( '' === $rows ) {
			return $widgets;
		}

		$business  = method_exists( $order, 'getBusinessInfo' ) ? (array) $order->getBusinessInfo() : array();
		$anchors   = array_values( array_filter( array_map( 'strval', array_intersect_key( $business, array_flip( array( 'legal_registration_id', 'company_name', 'tax_number' ) ) ) ), 'strlen' ) );
		$widgets[] = array(
			'type'    => 'html',
			'title'   => __( 'Company', 'nashenski-commerce' ),
			'content' => sprintf( '<div class="nashenski-fluent-company flex flex-col gap-2" data-anchors="%s">%s</div>', esc_attr( (string) wp_json_encode( $anchors ) ), $rows ),
		);

		return $widgets;
	}

	/**
	 * Action fluent_cart/loading_app: the script that moves the company rows into "Business Information".
	 */
	public static function scripts() {
		if ( self::fields_on() ) {
			wp_enqueue_script( 'nashenski-fluent-company', nashenski()->base_url() . 'assets/js/fluent-company.js', array(), \Nashenski\Core\Commerce::RELEASE . '-' . filemtime( nashenski()->base_path() . 'assets/js/fluent-company.js' ), true );
		}
	}

	/**
	 * Filter gettext_fluent-cart: FluentCart's "Legal Registration ID" (and "Reg. ID" on its order screen, whose
	 * texts come from its PHP translation table) reads EIK.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Original text.
	 * @return string
	 */
	public static function label( $translation, $text ) {
		return 'Legal Registration ID' === $text || 'Reg. ID' === $text ? __( 'EIK', 'nashenski-commerce' ) : $translation;
	}

	/**
	 * Filter fluent_cart/tax/country_business_id_labels: a Bulgarian shop's own EIK line on receipts and emails.
	 *
	 * @param mixed $labels Country => field => sprintf format.
	 * @return array
	 */
	public static function receipt_labels( $labels ) {
		$labels = is_array( $labels ) ? $labels : array();

		/* translators: %1$s: the EIK */
		$labels['BG']['legal_registration_id'] = __( 'EIK: %1$s', 'nashenski-commerce' );
		/* translators: %1$s: the VAT number */
		$labels['BG']['seller_vat_id'] = __( 'VAT number: %1$s', 'nashenski-commerce' );

		return $labels;
	}
}
