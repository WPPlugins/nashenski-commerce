<?php
/**
 * VAT rates of order lines and delivery, VAT groups, and prices with or without VAT.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * VAT and price helpers.
 */
class Vat {

	/**
	 * VAT Act group letters (Cyrillic) by rate.
	 */
	const GROUP_LETTERS = array(
		'0'  => 'А',
		'9'  => 'Г',
		'20' => 'Б',
	);

	/**
	 * The VAT rate of a delivery, in percent: the courier charges 20% on it, whatever the goods carry.
	 */
	const DELIVERY_RATE = 20;

	/**
	 * The buyer's VAT number saved on an order (ours, or the WooCommerce EU VAT Number plugin's).
	 *
	 * @param mixed $order Order, false or null.
	 * @return string
	 */
	public static function order_vat_number( $order ) {
		$numbers = $order ? array_filter( array( $order->get_meta( '_billing_vat_number' ), $order->get_meta( '_vat_number' ) ) ) : array();

		return (string) reset( $numbers );
	}

	/**
	 * The group letter of a rate of exactly 0, 9 or 20, else an empty text.
	 *
	 * @param mixed $rate Rate.
	 * @return string
	 */
	public static function group_letter( $rate ) {
		return self::GROUP_LETTERS[ (string) $rate ] ?? '';
	}

	/**
	 * "Б - 20" for a rate with a group, the rate unchanged otherwise.
	 *
	 * @param mixed $rate Rate.
	 * @return mixed
	 */
	public static function with_group( $rate ) {
		$letter = self::group_letter( $rate );

		return '' === $letter ? $rate : $letter . ' - ' . $rate;
	}

	/**
	 * The VAT rate of an order line. With taxes off: the default, else the shop's VAT group rate.
	 * With taxes on: the rate of the first order tax the line carries (any sign, so refunds too).
	 * A FluentCart line: the rate of its stored tax; a line without tax gets 0 while FluentCart's taxes are on,
	 * and with them off what a WooCommerce line gets with taxes off.
	 *
	 * @param mixed $item         Order line.
	 * @param mixed $order        Order or refund.
	 * @param bool  $show_group   Prefix the group letter.
	 * @param mixed $default_rate Rate with taxes off (false: the shop's group).
	 * @return mixed
	 */
	public static function line_rate( $item, $order, $show_group = false, $default_rate = false ) {
		$fluent = \Nashenski\Store\Orders::is_fluent( $order );
		$stored = $fluent && method_exists( $item, 'get_tax_rate' ) ? $item->get_tax_rate() : null;
		$taxed  = $fluent && ( null !== $stored || 0.0 !== (float) $item->get_total_tax() || \Nashenski\Store\Shop::tax_enabled( $order ) );

		if ( $taxed ) {
			$found = null !== $stored ? $stored : self::fluent_rate( $item->get_total(), $item->get_total_tax() );
		} elseif ( ! $fluent && wc_tax_enabled() ) {
			$found = self::line_tax_rate( $item->get_taxes(), $order->get_taxes() );
		} else {
			$found = false !== $default_rate ? $default_rate : Lists::vat_groups()[ Settings::get( 'nra', 'vat_group' ) ] ?? 0;
		}

		return apply_filters( 'nashenski_vat_line_rate', $show_group ? self::with_group( $found ) : $found, $item, $order );
	}

	/**
	 * The VAT rate of an order's delivery: the first tax with delivery tax on it; else 20 when a
	 * delivery line was taxed under the fake 20% rate (id 0), which has no tax line of its own. A
	 * FluentCart order: 20 when FluentCart taxed the delivery, else 0.
	 *
	 * @param mixed $order      Order.
	 * @param bool  $show_group Prefix the group letter.
	 * @return mixed
	 */
	public static function delivery_rate( $order, $show_group = false ) {
		if ( \Nashenski\Store\Orders::is_fluent( $order ) ) {
			$found = 0.0 !== (float) $order->get_shipping_tax() ? self::DELIVERY_RATE : 0;
		} else {
			$found = wc_tax_enabled() ? self::delivery_tax_rate( $order ) : 0;
		}

		return apply_filters( 'nashenski_vat_delivery_rate', $show_group ? self::with_group( $found ) : $found, $order );
	}

	/**
	 * Whether a delivery line prints without VAT: no tax on it, on the order, or on any product or
	 * fee line before discounts (a 100% coupon leaves no tax, yet the goods print with VAT). A
	 * refund is judged by the order it refunds.
	 *
	 * @param mixed $item  Delivery line.
	 * @param mixed $order Order or refund.
	 * @return bool
	 */
	public static function delivery_untaxed( $item, $order ) {
		$refunded = $order instanceof \WC_Order_Refund ? wc_get_order( $order->get_parent_id() ) : false;
		$order    = $refunded ? $refunded : $order;
		$taxes    = array( $item->get_total_tax(), $order->get_total_tax() );
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $line ) {
			// Product lines keep their tax before discounts; fee lines have only their total tax.
			$taxes[] = method_exists( $line, 'get_subtotal_tax' ) ? $line->get_subtotal_tax() : $line->get_total_tax();
		}

		return array() === array_filter( $taxes, fn( $tax ) => 0.0 !== (float) $tax );
	}

	/**
	 * A price without VAT, two decimals. VAT is taken out when taxes are on or when forced.
	 *
	 * @param mixed $price Price with VAT.
	 * @param mixed $rate  Rate in percent.
	 * @param bool  $force Take VAT out with taxes off too.
	 * @return string
	 */
	public static function net_price( $price, $rate = 20, $force = false ) {
		$net = ( function_exists( 'wc_tax_enabled' ) && wc_tax_enabled() ) || $force ? $price - (float) self::vat_in( $price, $rate ) : $price;

		return self::cents( $net );
	}

	/**
	 * A line's total with its tax, added first and rounded once, so it matches the order total.
	 *
	 * @param mixed $item Product or fee line.
	 * @return string
	 */
	public static function line_gross( $item ) {
		return self::cents( (float) $item->get_total() + (float) $item->get_total_tax() );
	}

	/**
	 * The VAT inside a price, two decimals (WooCommerce's maths, so its tax filters apply). Without
	 * WooCommerce the same sum for one compound rate, rounded to WooCommerce's 6 decimals.
	 *
	 * @param mixed $price Price with VAT.
	 * @param mixed $rate  Rate in percent.
	 * @return string
	 */
	public static function vat_in( $price, $rate = 20 ) {
		$taxes = class_exists( 'WC_Tax' ) ? \WC_Tax::calc_tax( $price, array( self::rate_row( $rate ) ), true ) : array( round( (float) $price - (float) $price / ( 1 + (float) $rate / 100 ), 6 ) );

		return number_format( round( $taxes[0], 3 ), 2, '.', '' );
	}

	/**
	 * A FluentCart line's VAT rate in whole percent, from its amount without tax and its tax.
	 *
	 * @param mixed $net Amount without tax.
	 * @param mixed $tax Its tax.
	 * @return int
	 */
	public static function fluent_rate( $net, $tax ) {
		// shortcut: worked back from the stored amounts, so an amount under about 1.00 may round to a neighbouring percent; a product line uses the rate FluentCart stored when there is one (Fluent_Line::get_tax_rate()), so only a product line with no stored rate comes here.
		return (float) $net > 0 ? (int) round( (float) $tax / (float) $net * 100 ) : 0;
	}

	/**
	 * The taxes of a delivery price, rate id => amount. A delivery the shop charges is part of the goods'
	 * taxable amount (VAT Directive art. 78, ЗДДС чл. 26), so it takes the goods' place and rate:
	 * WooCommerce's own shipping tax rates (the customer's tax address, the shipping tax class, "based
	 * on cart items" by default). No rate set up means no tax, as for the goods. None for a VAT-exempt
	 * shopper (a VIES-confirmed company): WooCommerce keeps the taxes a rate brings, so they are left
	 * out here, as WooCommerce leaves them out of its own methods.
	 *
	 * @param mixed        $price    Delivery price without VAT.
	 * @param string|array $location An order's tax location (WooCommerce's calculate_tax_for); a country
	 *                               code is read only without a cart (the cart's shopper counts there).
	 * @param bool|null    $exempt   VAT exempt; null reads the cart's shopper (an order's recalculation passes false: WooCommerce skips exempt orders itself).
	 * @param mixed        $gross    The price the shop typed with VAT, when $price was split from it: a
	 *                               rounding cent goes into the tax, so the shopper pays exactly that price.
	 * @return array
	 */
	public static function delivery_taxes( $price, $location = 'BG', $exempt = null, $gross = null ) {
		if ( ! wc_tax_enabled() ) {
			return array();
		}
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( null === $exempt ) {
			$exempt = ( $wc->cart ?? null ) && ( $wc->customer ?? null ) && $wc->customer->get_is_vat_exempt();
		}
		if ( $exempt ) {
			return array();
		}

		$taxes = \WC_Tax::calc_tax( $price, self::delivery_rates( $location ), false );
		if ( null === $gross || ! $taxes ) {
			return $taxes;
		}
		$rounded = array_map( fn( $tax ) => round( (float) $tax, 2 ), $taxes );
		$cent    = round( (float) $gross - (float) $price - array_sum( $rounded ), 2 );
		// Only a rounding cent: a split at another rate (the nashenski_rate_flat_vat filter) is left as it is.
		if ( 0.0 === $cent || abs( $cent ) > 0.011 ) {
			return $taxes;
		}
		$rounded[ array_search( max( $rounded ), $rounded, true ) ] += $cent; // The largest tax, so a -0.01 never makes one negative.

		return $rounded;
	}

	/**
	 * The VAT percent a delivery gets (0 when no rate is set up or taxes are off), for taking VAT out
	 * of a price the shop typed with VAT: the shopper then pays exactly that price.
	 *
	 * @param string|array $location As delivery_taxes().
	 * @return float|int
	 */
	public static function delivery_percent( $location = 'BG' ) {
		if ( ! wc_tax_enabled() ) {
			return 0;
		}
		$wc   = function_exists( 'WC' ) ? WC() : null;
		$base = ! is_array( $location ) && ( $wc->cart ?? null ) && ( $wc->customer ?? null ) && $wc->customer->get_is_vat_exempt();
		// A VAT-exempt company's typed price loses the shop's own VAT, as WooCommerce takes it out of the goods.
		$shop = fn() => array_values( self::base_location() );
		if ( $base ) {
			add_filter( 'woocommerce_customer_taxable_address', $shop, PHP_INT_MAX );
		}
		try {
			return array_sum( array_column( self::delivery_rates( $location ), 'rate' ) );
		} finally {
			remove_filter( 'woocommerce_customer_taxable_address', $shop, PHP_INT_MAX );
		}
	}

	/**
	 * The VAT percent of an order's delivery, for a price the shop typed with VAT (a waybill's fixed fee):
	 * the order's tax address and shipping tax class, as WooCommerce's recalculation picks them.
	 *
	 * @param \WC_Order $order Order.
	 * @return float|int
	 */
	public static function order_delivery_percent( $order ) {
		$tax_class = get_option( 'woocommerce_shipping_tax_class', 'inherit' );
		if ( 'inherit' === $tax_class ) {
			$classes   = array_intersect( array_merge( array( '' ), \WC_Tax::get_tax_class_slugs() ), $order->get_items_tax_classes() );
			$tax_class = $classes ? current( $classes ) : ( count( $order->get_items() ) === 0 ? '' : false );
		}
		if ( false === $tax_class ) {
			return 0;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, as its recalculation reads it
		$exempt   = apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order );
		$location = $exempt ? self::base_location() : $order->get_taxable_location();

		return self::delivery_percent( array( 'tax_class' => $tax_class ) + $location );
	}

	/**
	 * The shop's own tax address, as WooCommerce's taxable addresses list it.
	 *
	 * @return array
	 */
	private static function base_location() {
		$shop = WC()->countries;

		return array(
			'country'  => $shop->get_base_country(),
			'state'    => $shop->get_base_state(),
			'postcode' => $shop->get_base_postcode(),
			'city'     => $shop->get_base_city(),
		);
	}

	/**
	 * The goods' tax rates for their delivery: an order's location as given, else the cart's shopper, else
	 * the country. WooCommerce picks the class and the place; a rate counts whatever its "Shipping" box
	 * says, as a delivery the shop charges is always taxed like the goods (and 0.21 always taxed it).
	 *
	 * @param string|array $location As delivery_taxes().
	 * @return array
	 */
	private static function delivery_rates( $location ) {
		$wc  = function_exists( 'WC' ) ? WC() : null;
		$all = fn( $rates ) => array_map( fn( $rate ) => array( 'shipping' => 'yes' ) + (array) $rate, (array) $rates );
		add_filter( 'woocommerce_find_rates', $all, PHP_INT_MAX );
		try {
			if ( is_array( $location ) ) {
				return \WC_Tax::find_shipping_rates( $location );
			}
			if ( ( $wc->cart ?? null ) && ( $wc->customer ?? null ) ) {
				return \WC_Tax::get_shipping_tax_rates();
			}
			return \WC_Tax::find_shipping_rates( array( 'country' => $location ) );
		} finally {
			// Also when another plugin's tax filter throws: WooCommerce's own lookups keep the "Shipping" box.
			remove_filter( 'woocommerce_find_rates', $all, PHP_INT_MAX );
		}
	}

	/**
	 * The rates of a tax class added up, as a fraction (0.2).
	 *
	 * @param string $tax_class Class slug ('' is the standard class).
	 * @return float|int
	 */
	public static function class_rate( $tax_class ) {
		return array_sum( array_column( \WC_Tax::get_rates( $tax_class ), 'rate' ) ) / 100;
	}

	/**
	 * Every tax class with its rate fraction, the standard class under ''.
	 *
	 * @return array
	 */
	public static function class_rates() {
		$slugs = array_merge( array( '' ), array_map( 'strval', \WC_Tax::get_tax_class_slugs() ) );

		return array_combine( $slugs, array_map( array( __CLASS__, 'class_rate' ), $slugs ) );
	}

	/**
	 * The tax rate fraction of the product being edited, 0 when it is not taxable.
	 *
	 * @return float|int
	 */
	public static function edited_product_rate() {
		$post    = $GLOBALS['post'] ?? null;
		$product = 'product' === get_post_type( $post ) ? wc_get_product( $post->ID ) : null;
		$taxed   = $product instanceof \WC_Product && 'taxable' === $product->get_tax_status();

		return $taxed ? self::class_rate( $product->get_tax_class() ) : 0.0;
	}

	/**
	 * The rate of the first order tax a line carries, 0 when none. A line discounted to zero
	 * keeps its rate through its tax before discounts.
	 *
	 * @param mixed $line_taxes  The line's taxes: total and subtotal, by rate id.
	 * @param array $order_taxes The order's tax items.
	 * @return mixed
	 */
	private static function line_tax_rate( $line_taxes, $order_taxes ) {
		foreach ( $order_taxes as $tax ) {
			$id = $tax->get_rate_id();
			if ( 0.0 !== (float) ( $line_taxes['total'][ $id ] ?? 0 ) || 0.0 !== (float) ( $line_taxes['subtotal'][ $id ] ?? 0 ) ) {
				return $tax->get_rate_percent();
			}
		}

		return 0;
	}

	/**
	 * The delivery rate of an order with taxes on.
	 *
	 * @param mixed $order Order.
	 * @return mixed
	 */
	private static function delivery_tax_rate( $order ) {
		$taxed = array_filter( $order->get_items( 'tax' ), fn( $tax ) => (bool) $tax->get_shipping_tax_total() );
		$first = reset( $taxed );
		$found = $first ? self::tax_item_rate( $first ) : 0;
		if ( ! $found ) {
			foreach ( $order->get_items( 'shipping' ) as $line ) {
				$found = empty( $line->get_taxes()['total'][0] ) ? $found : 20;
			}
		}

		return $found;
	}

	/**
	 * The percent of a tax item; 20 for the fake delivery rate (id 0).
	 *
	 * @param mixed $tax Tax item.
	 * @return mixed
	 */
	private static function tax_item_rate( $tax ) {
		return 0 === (int) $tax->get_rate_id() ? 20 : $tax->get_rate_percent();
	}

	/**
	 * One compound rate as WooCommerce's tax maths takes it.
	 *
	 * @param mixed $rate Rate in percent.
	 * @return array
	 */
	private static function rate_row( $rate ) {
		return array(
			'rate'     => $rate,
			'compound' => 'yes',
		);
	}

	/**
	 * An amount rounded to cents and printed with two decimals. Rounding to 8 decimals first drops
	 * float noise, so PHP 8.4 and newer give the same cents as older PHP.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private static function cents( $amount ) {
		return number_format( round( round( $amount, 8 ), 2 ), 2, '.', '' );
	}
}
