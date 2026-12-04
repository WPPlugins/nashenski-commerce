<?php
/**
 * Overview switches: what the plugin does in this store, and the customer checks.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The modules switches decide which other screen parts exist (Screens::screens()). The first
 * box of a row carries the row's title, so "Couriers" is the Econt switch. The checks switches
 * belong to the checks area.
 */
class Modules_Schema extends Area_Schema {

	const AREA = 'modules';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Main settings', 'nashenski-commerce' ), 'settings' );
	}

	/**
	 * Groups apis (features) and reports (customer checks).
	 */
	public function build_fields() {
		$features                = self::checkbox_row(
			array(
				'econt'  => array( 'check', __( 'Couriers', 'nashenski-commerce' ), __( 'Delivery to Econt offices, lockers and addresses', 'nashenski-commerce' ) ),
				'speedy' => array( 'check', __( 'Speedy', 'nashenski-commerce' ), __( 'Delivery to Speedy offices, lockers and addresses', 'nashenski-commerce' ) ),
				'boxnow' => array( 'check', __( 'BOX NOW', 'nashenski-commerce' ), __( 'Delivery to BOX NOW lockers', 'nashenski-commerce' ) ),
				'pigeon' => array( 'check', __( 'Pigeon Express', 'nashenski-commerce' ), __( 'Delivery to Pigeon Express offices, lockers and addresses', 'nashenski-commerce' ) ),
			)
		);
		$features['documents']   = array( 'check', __( 'Invoices and N-18', 'nashenski-commerce' ), __( 'Order documents, invoices, credit notes and the NRA audit file', 'nashenski-commerce' ) );
		$features['quick_order'] = array( 'check', __( 'Quick order', 'nashenski-commerce' ), __( 'A "Quick order" button on the product page and cart. The shopper sends a short form, and the order waits for your confirmation', 'nashenski-commerce' ) );
		$features['carts']       = array( 'check', __( 'Abandoned carts', 'nashenski-commerce' ), __( 'Keep the carts that were not ordered and send reminders to shoppers who typed an email', 'nashenski-commerce' ) );
		$features['coupons']     = array( 'check', __( 'Extended Coupons', 'nashenski-commerce' ), __( 'Store credit, PDF vouchers and coupon restrictions, on the coupons of your shop', 'nashenski-commerce' ) );

		$checks                  = self::checkbox_row(
			array(
				'nekorekten' => array( 'check', __( 'Services', 'nashenski-commerce' ), __( "Reports about the customer's phone number from nekorekten.com", 'nashenski-commerce' ) ),
				'connectix'  => array( 'check', __( 'Connectix', 'nashenski-commerce' ), __( 'Delivery history of the customer from connectix.bg', 'nashenski-commerce' ) ),
				'nepostop'   => array( 'check', __( 'NepoStop', 'nashenski-commerce' ), __( "Share of refused parcels for the customer's phone number from nepostop.com", 'nashenski-commerce' ) ),
			)
		);
		$checks['orders_column'] = array( 'check', __( 'Orders list', 'nashenski-commerce' ), __( 'Add a "Reports" column to the orders list', 'nashenski-commerce' ) );
		$checks['at_checkout']   = array(
			'check',
			__( 'Cash on delivery guard', 'nashenski-commerce' ),
			__( 'Check the phone number at checkout and hide cash on delivery when reports are found', 'nashenski-commerce' ) . '<br><small>' . __( 'nekorekten.com answers at most 10 checks a minute; Nashenski Commerce remembers answers for 10 minutes.', 'nashenski-commerce' ) . '</small>',
		);

		// The first choice is the unsaved default (Core\Text::load_bundled() reads anything else as auto).
		$language = array(
			'language' => array(
				'type'    => 'select',
				'title'   => __( 'Plugin language', 'nashenski-commerce' ),
				'desc'    => __( 'The language of this plugin\'s texts in wp-admin, at checkout, in emails and on pages. WordPress and WooCommerce texts do not change.', 'nashenski-commerce' ),
				'choices' => array(
					'auto' => __( 'Auto (the site language)', 'nashenski-commerce' ),
					'bg'   => __( 'Bulgarian', 'nashenski-commerce' ),
					'en'   => __( 'English', 'nashenski-commerce' ),
				),
			),
		);

		$this->fields = apply_filters(
			'nashenski_settings_schema',
			self::build(
				array(
					'apis'     => $features,
					'reports'  => self::in_area( 'checks', $checks ),
					'language' => $language,
				)
			),
			'modules'
		);
	}

	/**
	 * Box titles of the groups.
	 *
	 * @return array
	 */
	public function section_titles() {
		return apply_filters(
			'nashenski_settings_sections',
			array(
				'apis'     => array(
					'title' => __( 'What Nashenski Commerce does in this store', 'nashenski-commerce' ),
					'desc'  => __( 'Turn on the couriers you work with and the documents you need. Each one adds its own settings: couriers in the Couriers section, documents in the Documents section. Quick order, abandoned carts and coupons each have their own section, with the on/off switch.', 'nashenski-commerce' ),
				),
				'reports'  => array(
					'title' => __( 'Customer checks', 'nashenski-commerce' ),
					'desc'  => __( 'Find out before shipping whether a customer tends to refuse parcels. Turn on a service, save, and enter its API key below.', 'nashenski-commerce' ),
				),
				'language' => array(
					'title' => __( 'Language', 'nashenski-commerce' ),
				),
			),
			'modules'
		);
	}
}
