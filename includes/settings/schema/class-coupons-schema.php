<?php
/**
 * Extended Coupons: store credit and vouchers (docs/plans/coupons.md).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Coupons\Voucher_Style;

defined( 'ABSPATH' ) || exit;

/**
 * The store credit name, its cap, what happens to a used-up credit, a fixed coupon bigger than the order, and the vouchers.
 */
class Coupons_Schema extends Area_Schema {

	const AREA = 'coupons';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Extended Coupons', 'nashenski-commerce' ), 'coupons' );

		add_action( 'nashenski_settings_saved', array( Voucher_Style::class, 'keep_following' ) );
	}

	/**
	 * The fields.
	 */
	public function build_fields() {
		$coupons = array(
			'label'          => array(
				'title' => __( 'Name of store credit', 'nashenski-commerce' ),
			),
			'credit_cap'     => array(
				'type'    => 'number',
				'title'   => __( 'Store credit can pay at most (%)', 'nashenski-commerce' ),
				'default' => '100',
			),
			'delete_used'    => array(
				'type'    => 'check',
				'title'   => __( 'Delete used-up credit', 'nashenski-commerce' ),
				'desc'    => __( 'Move a store credit to the trash when nothing is left. A cancelled or refunded order brings it back.', 'nashenski-commerce' ),
				'default' => 'no',
			),
			'fixed_over'     => array(
				'type'    => 'select',
				'title'   => __( 'Fixed coupon bigger than the order', 'nashenski-commerce' ),
				'choices' => \Nashenski\Coupons\Fixed_Over::choices(),
				'default' => \Nashenski\Coupons\Fixed_Over::ALLOW,
			),
			'voucher_months' => array(
				'type'    => 'number',
				'title'   => __( 'Vouchers valid for (months)', 'nashenski-commerce' ),
				'default' => '12',
			),
		);

		$boxes = array(
			'coupons'        => $coupons,
			'voucher_design' => self::voucher_design(),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( $boxes ), 'coupons' );
	}

	/**
	 * The look of the voucher PDF: its own logo, wording, colours, font, paper and what it prints. These values are
	 * the voucher's alone (Voucher_Style); the invoices' PDF appearance does not touch them.
	 *
	 * @return array Key => spec.
	 */
	private static function voucher_design() {
		$defaults = Voucher_Style::field_defaults();
		$sizes    = array(
			'small'  => __( 'Small', 'nashenski-commerce' ),
			'medium' => __( 'Mid-size', 'nashenski-commerce' ),
			'large'  => __( 'Large', 'nashenski-commerce' ),
		);
		$colours  = array(
			'title_color'  => array( __( 'Title colour', 'nashenski-commerce' ), __( 'Shop name and amount.', 'nashenski-commerce' ) ),
			'accent_color' => array( __( 'Highlight colour', 'nashenski-commerce' ), __( 'Frame of the page, the line under the shop name and the box round the code.', 'nashenski-commerce' ) ),
			'text_color'   => array( __( 'Text colour', 'nashenski-commerce' ), '' ),
		);
		$design   = array(
			'voucher_pdf_logo'      => array(
				'type'  => 'image',
				'title' => __( 'Logo', 'nashenski-commerce' ),
				'desc'  => __( 'Shown at the top of each voucher. Without one, the site logo from the theme or the site icon is used. The logo of your invoices is not used.', 'nashenski-commerce' ),
			),
			'voucher_pdf_logo_size' => array(
				'type'    => 'select',
				'title'   => __( 'Logo size', 'nashenski-commerce' ),
				'choices' => $sizes,
				'default' => $defaults['logo_size'],
			),
			'voucher_pdf_title'     => array(
				'title' => __( 'Title', 'nashenski-commerce' ),
				'desc'  => __( 'Printed under the shop name. Leave empty for "Voucher".', 'nashenski-commerce' ),
			),
			'voucher_pdf_note'      => array(
				'title' => __( 'Terms', 'nashenski-commerce' ),
				'desc'  => __( 'One line printed in place of the two standard lines ("Enter the code at checkout..." and "The voucher cannot be exchanged for cash."). Leave empty to keep them.', 'nashenski-commerce' ),
			),
		);

		foreach ( $colours as $name => list( $title, $desc ) ) {
			$design[ Voucher_Style::area_key( $name ) ] = array(
				'type'    => 'color',
				'title'   => $title,
				'desc'    => $desc,
				'default' => $defaults[ $name ],
			);
		}

		return $design + array(
			'voucher_pdf_font'        => array(
				'type'    => 'select',
				'title'   => __( 'Font', 'nashenski-commerce' ),
				'desc'    => __( 'Both fonts print Cyrillic and Latin.', 'nashenski-commerce' ),
				'choices' => array(
					'dejavu sans'  => __( 'Sans serif (DejaVu Sans)', 'nashenski-commerce' ),
					'dejavu serif' => __( 'Serif (DejaVu Serif)', 'nashenski-commerce' ),
				),
				'default' => $defaults['font'],
			),
			'voucher_pdf_font_size'   => array(
				'type'    => 'select',
				'title'   => __( 'Text size', 'nashenski-commerce' ),
				'choices' => array(
					'small'  => $sizes['small'],
					'normal' => __( 'Normal', 'nashenski-commerce' ),
					'large'  => $sizes['large'],
				),
				'default' => $defaults['font_size'],
			),
			'voucher_pdf_paper'       => array(
				'type'    => 'select',
				'title'   => __( 'Paper size', 'nashenski-commerce' ),
				'choices' => array(
					'A4'     => __( 'A4', 'nashenski-commerce' ),
					'letter' => __( 'Letter', 'nashenski-commerce' ),
				),
				'default' => $defaults['paper'],
			),
			'voucher_pdf_date_format' => array(
				'type'    => 'select',
				'title'   => __( 'Date format', 'nashenski-commerce' ),
				'choices' => \Nashenski\Documents\Pdf_Style::date_formats(),
				'default' => $defaults['date_format'],
			),
			'voucher_pdf_expiry'      => array(
				'type'    => 'check',
				'title'   => __( 'End date', 'nashenski-commerce' ),
				'desc'    => __( 'Print the end date, or "No end date", on each voucher', 'nashenski-commerce' ),
				'default' => 'yes',
			),
			'voucher_pdf_contacts'    => array(
				'type'    => 'check',
				'title'   => __( 'Shop contacts', 'nashenski-commerce' ),
				'desc'    => __( 'Print the website address, email and phone of the shop at the foot of each voucher', 'nashenski-commerce' ),
				'default' => 'yes',
			),
		);
	}

	/**
	 * Box title (no filter).
	 *
	 * @return array
	 */
	public function section_titles() {
		return array(
			'coupons'        => array(
				'title' => __( 'Store credit and vouchers', 'nashenski-commerce' ),
				'desc'  => self::intro(),
			),
			'voucher_design' => array(
				'title' => __( 'Voucher design', 'nashenski-commerce' ),
				'desc'  => \Nashenski\Documents\Pdf_Style::tokenforge_active() ? __( 'The look of the PDF a customer gets with a voucher. It has its own settings: changing the PDF appearance of your invoices does not change it. TokenForge is active, so its colours fill in the colour fields until you pick your own.', 'nashenski-commerce' ) : __( 'The look of the PDF a customer gets with a voucher. It has its own settings: changing the PDF appearance of your invoices does not change it.', 'nashenski-commerce' ),
			),
		);
	}

	/**
	 * What the section is for, with links to the Store credit screen and the products list (HTML).
	 *
	 * @return string
	 */
	private static function intro() {
		$shops    = \Nashenski\Store\Shops::class;
		$credit   = '<a href="' . esc_url( \Nashenski\Coupons\Credit_Screen::url() ) . '">' . esc_html( \Nashenski\Coupons\Credit::label() ) . '</a>';
		$vouchers = array();

		if ( $shops::has_woo() ) {
			/* translators: %s: link to the WooCommerce products list */
			$vouchers[] = sprintf( esc_html__( 'On WooCommerce, open a product in %s and tick "Voucher" next to "Virtual".', 'nashenski-commerce' ), '<a href="' . esc_url( admin_url( 'edit.php?post_type=product' ) ) . '">' . esc_html__( 'Products', 'nashenski-commerce' ) . '</a>' );
		}
		if ( $shops::has_fluent() ) {
			$vouchers[] = esc_html__( 'On FluentCart, open the product and use its "Voucher" tab (next to "Edit Product"): tick "This product sells vouchers".', 'nashenski-commerce' );
		}

		return implode(
			' ',
			array_merge(
				/* translators: %s: link to the Store credit screen */
				array( sprintf( esc_html__( 'Store credit is an amount a customer can spend, kept on a code. Add it and see the balances in %s. Each order takes off what it used when it is placed, and a cancelled, failed or refunded order gives it back. It comes off the goods before VAT.', 'nashenski-commerce' ), $credit ) ),
				array( esc_html__( 'A voucher is store credit the customer buys: a product that, once paid, gives a code and a printable PDF. To sell vouchers:', 'nashenski-commerce' ) ),
				$vouchers,
				$shops::has_fluent()
					/* translators: %s: link to the Coupon restrictions page of FluentCart */
					? array( sprintf( esc_html__( 'The restrictions of FluentCart coupons (payment and shipping methods, user roles, earlier orders, towns, products and quantity) are set under FluentCart > %s.', 'nashenski-commerce' ), '<a href="' . esc_url( \Nashenski\Coupons\Fluent_Rules::url() ) . '">' . esc_html__( 'Coupon restrictions', 'nashenski-commerce' ) . '</a>' ) )
					: array(),
				array( esc_html__( 'While the module is off, or Smart Coupons is active, store credit and vouchers are refused at checkout. If this plugin is deactivated that cannot be guarded: they stay ordinary fixed cart coupons that come off before VAT.', 'nashenski-commerce' ) )
			)
		);
	}
}
