<?php
/**
 * Store credit rules shared by WooCommerce and FluentCart (docs/plans/coupons.md, C1).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A store credit is a fixed coupon whose amount is a balance: each paid order takes off what it used,
 * a cancelled, failed or refunded order gives it back. The credit comes off the goods before VAT is
 * worked out, so the order charges VAT only on the rest (accountant, owner 2026-11-27).
 */
class Credit {

	/**
	 * The order a credit was given for instead of a refund (WooCommerce coupon meta, FluentCart post meta).
	 */
	const FROM = '_nashenski_credit_from';

	/**
	 * The coupon and order a credit is the unused part of (array: coupon, order), see Fixed_Over.
	 */
	const REST = '_nashenski_credit_rest';

	/**
	 * Starts what works on any shop: the privacy tools always (credit may exist with the module off),
	 * the FluentCart part when FluentCart is active and the module runs, the Store credit screen in wp-admin.
	 */
	public static function start() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		Voucher::start();
		// Always, also with the module off: a credit or voucher is then refused, not a plain coupon.
		add_filter( 'woocommerce_coupon_is_valid', array( Woo_Credit::class, 'refuse_when_off' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( Woo_Rules::class, 'refuse_when_off' ), 10, 2 );

		if ( \Nashenski\Store\Shops::has_fluent() ) {
			// Always, as above: with the module off a FluentCart coupon that carries rules is refused.
			add_filter( 'fluent_cart/coupon/can_use_coupon', array( Fluent_Rules::class, 'refuse_when_off' ), 10, 2 );
			// Always, too: a voucher product sold with the module off says in the order why no voucher came.
			add_action( 'fluent_cart/order_paid', array( Fluent_Voucher::class, 'off_note' ), 5 );
		}
		if ( \Nashenski\Store\Shops::has_fluent() && self::enabled() ) {
			Fluent_Credit::start();
			Fluent_Voucher::start();
			Fluent_Rules::start();
			Fluent_Fixed_Over::start();
		}
		if ( is_admin() && self::enabled() ) {
			Credit_Screen::start();
		}
	}

	/**
	 * Adds store credit to Tools > Export Personal Data.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['nashenski-store-credit'] = array(
			'exporter_friendly_name' => __( 'Store credit', 'nashenski-commerce' ),
			'callback'               => array( __CLASS__, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds store credit to Tools > Erase Personal Data.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['nashenski-store-credit'] = array(
			'eraser_friendly_name' => __( 'Store credit', 'nashenski-commerce' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * The credits of an email address on both shops.
	 *
	 * @param string $email Email address.
	 * @return array Rows tagged with their shop (woo or fluent).
	 */
	private static function credits_of( $email ) {
		$rows = array();

		if ( \Nashenski\Store\Shops::has_woo() ) {
			foreach ( Woo_Credit::for_email( $email ) as $row ) {
				$rows[] = $row + array( 'shop' => 'woo' );
			}
		}
		if ( \Nashenski\Store\Shops::has_fluent() ) {
			foreach ( Fluent_Credit::for_email( $email ) as $row ) {
				$rows[] = $row + array( 'shop' => 'fluent' );
			}
		}

		return $rows;
	}

	/**
	 * Personal data export: code, balance and end date of each credit (one page; at most 100 per shop).
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function export( $email ) {
		$data = array();

		foreach ( self::credits_of( $email ) as $row ) {
			$data[] = array(
				'group_id'    => 'nashenski-store-credit',
				'group_label' => __( 'Store credit', 'nashenski-commerce' ),
				'item_id'     => 'nashenski-credit-' . $row['shop'] . '-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Code', 'nashenski-commerce' ),
						'value' => $row['code'],
					),
					array(
						'name'  => __( 'Balance', 'nashenski-commerce' ),
						'value' => (string) $row['balance'],
					),
					array(
						'name'  => __( 'Valid until', 'nashenski-commerce' ),
						'value' => (string) $row['expires'],
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Personal data erasure: the email comes off each credit, and a credit left without an email goes to the trash.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function erase( $email ) {
		$rows = self::credits_of( $email );

		foreach ( $rows as $row ) {
			if ( 'woo' === $row['shop'] ) {
				Woo_Credit::forget( $row['id'], $email );
			} else {
				Fluent_Credit::forget( $row['id'] );
			}
		}

		return array(
			'items_removed'  => (bool) $rows,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Whether the coupon module runs: switched on and Smart Coupons not active (both would apply the same rules twice).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === Settings::get( 'modules', 'coupons' ) && ! Smart_Coupons::active();
	}

	/**
	 * The shop's name for store credit, renameable (for example "Voucher").
	 *
	 * @return string
	 */
	public static function label() {
		$label = trim( (string) Settings::get( 'coupons', 'label' ) );

		return '' !== $label ? $label : __( 'Store credit', 'nashenski-commerce' );
	}

	/**
	 * The name in lower case, for the middle of a sentence (Cyrillic too, where strtolower does nothing).
	 *
	 * @return string
	 */
	public static function label_lower() {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( self::label(), 'UTF-8' ) : strtolower( self::label() );
	}

	/**
	 * Whether a used-up credit goes to the trash.
	 *
	 * @return bool
	 */
	public static function delete_used() {
		return 'yes' === Settings::get( 'coupons', 'delete_used' );
	}

	/**
	 * "Store credit can pay at most": the percent of the goods with VAT, 1 to 100. 100 (the default), an empty
	 * field, 0 or text mean no cap: a mistyped field must not stop every credit.
	 *
	 * @return int
	 */
	public static function cap() {
		$cap = (int) Settings::get( 'coupons', 'credit_cap' );

		return $cap < 1 ? 100 : min( 100, $cap );
	}

	/**
	 * The most store credit may take off goods worth this much, rounded down to the cent so the customer
	 * always pays at least the rest; null for no cap. Goods and result are in the same terms (with VAT,
	 * or without it on a shop that adds VAT on top: the same share either way).
	 *
	 * @param float $goods Goods before coupons.
	 * @param int   $cap   Percent, as cap().
	 * @return float|null
	 */
	public static function limit( $goods, $cap ) {
		return (int) $cap >= 100 ? null : floor( max( 0.0, (float) $goods ) * (int) $cap + 1e-6 ) / 100;
	}

	/**
	 * The balance after an order used part of it, never below zero.
	 *
	 * @param float $balance  Balance before the order.
	 * @param float $used     Amount the order took.
	 * @param int   $decimals Price decimals of the shop.
	 * @return float
	 */
	public static function spend( $balance, $used, $decimals = 2 ) {
		return round( max( 0.0, (float) $balance - max( 0.0, (float) $used ) ), (int) $decimals );
	}

	/**
	 * The balance after a cancelled, failed or refunded order gave back what it used.
	 *
	 * @param float $balance  Balance now.
	 * @param float $used     Amount the order took.
	 * @param int   $decimals Price decimals of the shop.
	 * @return float
	 */
	public static function give_back( $balance, $used, $decimals = 2 ) {
		return round( max( 0.0, (float) $balance ) + max( 0.0, (float) $used ), (int) $decimals );
	}

	/**
	 * What an order took from a credit: the discount with its VAT. A credit is always a gross amount,
	 * because the customer paid the VAT when they got it (owner 2026-11-27).
	 *
	 * @param float $discount     Discount without VAT.
	 * @param float $discount_tax VAT on the discount.
	 * @return float
	 */
	public static function used( $discount, $discount_tax ) {
		return (float) $discount + (float) $discount_tax;
	}

	/**
	 * The VAT rate of a basket as a fraction: VAT over the amount it is charged on (0 without VAT).
	 *
	 * @param float $tax  VAT.
	 * @param float $base Amount without VAT.
	 * @return float
	 */
	public static function rate( $tax, $base ) {
		return (float) $base > 0 && (float) $tax > 0 ? (float) $tax / (float) $base : 0.0;
	}

	/**
	 * The part of a gross credit that comes off prices entered without VAT, so that with the VAT
	 * added the order takes exactly the gross amount.
	 *
	 * @param float $gross Credit with VAT.
	 * @param float $rate  VAT rate as a fraction.
	 * @return float
	 */
	public static function net( $gross, $rate ) {
		return (float) $gross / ( 1 + max( 0.0, (float) $rate ) );
	}

	/**
	 * A new credit code: letters and digits without look-alike characters.
	 *
	 * @param string $prefix Letters before the dash (CR for a credit, VC for a voucher).
	 * @return string
	 */
	public static function new_code( $prefix = 'CR' ) {
		$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$code  = '';

		for ( $i = 0; $i < 10; $i++ ) {
			$code .= $chars[ wp_rand( 0, strlen( $chars ) - 1 ) ];
		}

		return $prefix . '-' . $code;
	}
}
