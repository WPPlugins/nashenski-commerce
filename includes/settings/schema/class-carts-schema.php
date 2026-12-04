<?php
/**
 * Abandoned cart reminders and their coupons.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings\Schema;

use Nashenski\Carts\Tracker;

defined( 'ABSPATH' ) || exit;

/**
 * The defaults here are what the screen shows; the readers keep their own fallbacks.
 */
class Carts_Schema extends Area_Schema {

	const AREA = 'carts';

	/**
	 * Names the tab.
	 */
	public function __construct() {
		$this->name_tab( __( 'Abandoned carts', 'nashenski-commerce' ), 'abandoned_carts' );
	}

	/**
	 * Reminder times, the automatic or manual coupon, and how long carts are kept.
	 */
	public function build_fields() {
		$coupon_help = array(
			'woo'    => __( 'Optional. Used only when the automatic coupon is off. The reminder names this code; create the coupon in WooCommerce yourself.', 'nashenski-commerce' ),
			'both'   => __( 'Optional. The reminder names this code; create the coupon in your shop yourself. FluentCart carts always get this code, as the automatic coupon is made in WooCommerce.', 'nashenski-commerce' ),
			'fluent' => __( 'Optional. The reminder names this code; create the coupon in FluentCart yourself.', 'nashenski-commerce' ),
		);
		$shop        = \Nashenski\Store\Shops::fluent_only() ? 'fluent' : ( \Nashenski\Store\Shops::has_fluent() ? 'both' : 'woo' );
		$carts       = array(
			'remind_after_hours' => array(
				'title'   => __( 'Reminder times', 'nashenski-commerce' ),
				'help'    => __( 'Hours after the last change to the cart. Up to three, separated by commas.', 'nashenski-commerce' ),
				'desc'    => __( 'Example: 1, 24, 72. The first reminder goes one hour after the last change, the next a day later, the last three days later.', 'nashenski-commerce' ),
				'default' => '1, 24, 72',
			),
			'coupon_auto'        => array(
				'type'    => 'check',
				'title'   => __( 'Automatic coupon', 'nashenski-commerce' ),
				'desc'    => __( 'Give each cart its own single-use coupon when the first reminder goes out. The reminder names the code and the resume link applies it.', 'nashenski-commerce' ),
				'default' => 'no',
			),
			'coupon_type'        => array(
				'type'    => 'select',
				'title'   => __( 'Coupon discount', 'nashenski-commerce' ),
				'desc'    => __( 'How the automatic coupon takes money off. Used only with the automatic coupon.', 'nashenski-commerce' ),
				'choices' => Tracker::coupon_types(),
			),
			'coupon_amount'      => array(
				'type'    => 'number',
				'title'   => __( 'Coupon value', 'nashenski-commerce' ),
				'help'    => __( 'A number. Percent for a percentage discount, an amount for a fixed discount. The automatic coupon needs a value above zero.', 'nashenski-commerce' ),
				'default' => '5',
			),
			'coupon_valid_days'  => array(
				'type'    => 'number',
				'title'   => __( 'Coupon expires after (days)', 'nashenski-commerce' ),
				'help'    => __( 'The automatic coupon stops working after this many days. Leave 0 for no expiry.', 'nashenski-commerce' ),
				'default' => '7',
			),
			'coupon_code'        => array(
				'title' => __( 'Manual coupon code', 'nashenski-commerce' ),
				'help'  => $coupon_help[ $shop ],
			),
			'keep_days'          => array(
				'type'    => 'number',
				'title'   => __( 'Keep carts for (days)', 'nashenski-commerce' ),
				'help'    => __( 'Carts older than this are deleted. Shoppers can ask the shop to delete their cart.', 'nashenski-commerce' ),
				'default' => '90',
			),
		);

		$this->fields = apply_filters( 'nashenski_settings_schema', self::build( array( 'abandoned_carts' => $carts ) ), 'carts' );
	}

	/**
	 * Box title (no filter).
	 *
	 * @return array
	 */
	public function section_titles() {
		return array(
			'abandoned_carts' => array(
				'title' => __( 'Abandoned carts', 'nashenski-commerce' ),
				'desc'  => \Nashenski\Store\Shops::fluent_only()
					? __( 'Keeps the FluentCart carts that were not ordered and sends reminders to shoppers who typed an email at checkout. Reminders go out between 08:00 and 22:00 site time. The list is under FluentCart > Abandoned carts.', 'nashenski-commerce' )
					: __( 'Keeps the carts that were not ordered and sends reminders to shoppers who typed an email, even a logged-out shopper at checkout. Reminders go out between 08:00 and 22:00 site time. The subject and the body are edited under WooCommerce > Settings > Emails > Abandoned cart reminder. The list is under WooCommerce > Abandoned carts.', 'nashenski-commerce' ),
			),
		);
	}
}
