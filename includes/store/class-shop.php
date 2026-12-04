<?php
/**
 * The WooCommerce helpers the label code uses, for either shop.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Each helper is WooCommerce's own function when WooCommerce runs, so its output there stays as it was;
 * without WooCommerce it is FluentCart's helper or plain PHP.
 */
class Shop {

	/**
	 * Whether a setting value means yes (wc_string_to_bool()).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function yes( $value ) {
		if ( function_exists( 'wc_string_to_bool' ) ) {
			return wc_string_to_bool( $value );
		}

		return is_bool( $value ) ? $value : in_array( strtolower( (string) $value ), array( 'yes', 'true', '1' ), true );
	}

	/**
	 * An amount as text with the store's price decimals (wc_format_decimal()). FluentCart keeps cents,
	 * so two decimals there.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	public static function decimal( $amount ) {
		if ( function_exists( 'wc_format_decimal' ) ) {
			return wc_format_decimal( $amount, wc_get_price_decimals() );
		}

		return number_format( round( (float) $amount, 2 ), 2, '.', '' );
	}

	/**
	 * The store's price decimals (wc_get_price_decimals()); two on FluentCart, which keeps cents.
	 *
	 * @return int
	 */
	public static function decimals() {
		return function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
	}

	/**
	 * The weight of a product in kg. A FluentCart line already answers in kg.
	 *
	 * @param object $product Product, or a Fluent_Line.
	 * @return float
	 */
	public static function kg( $product ) {
		return $product instanceof Fluent_Line ? (float) $product->get_weight() : (float) wc_get_weight( $product->get_weight(), 'kg' );
	}

	/**
	 * A side of a product in cm (wc_get_dimension() from the store's unit). A FluentCart line already
	 * answers in cm.
	 *
	 * @param float  $value   Side in the store's unit.
	 * @param object $product Product, or a Fluent_Line.
	 * @param string $unit    The store's dimension unit.
	 * @return float|int
	 */
	public static function cm( $value, $product, $unit ) {
		return $product instanceof Fluent_Line ? $value : wc_get_dimension( $value, 'cm', $unit );
	}

	/**
	 * The store's currency.
	 *
	 * @return string
	 */
	public static function currency() {
		return function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : (string) \FluentCart\App\Helpers\Helper::shopConfig( 'currency' );
	}

	/**
	 * A price as plain text with its currency, for example "4,72 €".
	 *
	 * @param mixed  $amount   Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function price( $amount, $currency ) {
		$html = function_exists( 'wc_price' )
			? wc_price( $amount, array( 'currency' => $currency ) )
			: \FluentCart\App\Helpers\Helper::toDecimal( \FluentCart\App\Helpers\Helper::toCent( $amount ), true, $currency );

		return html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * The sign of a currency, as HTML entities.
	 *
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function currency_sign( $currency ) {
		return function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol( $currency ) : \FluentCart\App\Helpers\CurrenciesHelper::getCurrencySign( (string) $currency );
	}

	/**
	 * The site's date and time format.
	 *
	 * @return string
	 */
	public static function date_time_format() {
		return function_exists( 'wc_date_format' ) ? wc_date_format() . ' ' . wc_time_format() : get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	}

	/**
	 * Whether the shop of a record works out taxes: FluentCart's tax switch for its orders, else
	 * WooCommerce's.
	 *
	 * @param mixed $record Order or refund, or null for WooCommerce's.
	 * @return bool
	 */
	public static function tax_enabled( $record = null ) {
		if ( null !== $record && Orders::is_fluent( $record ) ) {
			$settings = get_option( 'fluent_cart_tax_configuration_settings', array() );

			return is_array( $settings ) && 'yes' === ( $settings['enable_tax'] ?? 'no' );
		}

		return function_exists( 'wc_tax_enabled' ) && wc_tax_enabled();
	}

	/**
	 * A price for a document: WooCommerce's price HTML, else the plain price escaped.
	 *
	 * @param mixed  $amount   Amount.
	 * @param string $currency Currency.
	 * @return string
	 */
	public static function price_html( $amount, $currency ) {
		return function_exists( 'wc_price' ) ? wc_price( $amount, array( 'currency' => $currency ) ) : esc_html( self::price( $amount, $currency ) );
	}

	/**
	 * An error for the shop's log: WooCommerce's (source nashenski), else FluentCart's.
	 *
	 * @param string $text Text.
	 */
	public static function log( $text ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $text, array( 'source' => 'nashenski' ) );
		} elseif ( function_exists( 'fluent_cart_warning_log' ) ) {
			fluent_cart_warning_log( 'Nashenski Commerce', $text );
		}
	}
}
