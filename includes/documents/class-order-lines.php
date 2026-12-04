<?php
/**
 * The lines and totals a document prints for an order or a refund.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Documents\Amount_Words;
use Nashenski\Courier\Fee;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the product table and the totals of one document. The order is only read: the amounts
 * are the ones WooCommerce stored (what the customer was charged).
 */
class Order_Lines {
	/**
	 * The order or refund the document is about; an amount refund equal to its order prints the
	 * order (see lines()).
	 *
	 * @var \WC_Order|\WC_Order_Refund
	 */
	public $wc_order;

	/**
	 * Whether the delivery lines print (the shop collected the delivery).
	 *
	 * @var bool
	 */
	private $delivery_shown;

	/**
	 * Whether the document is an invoice, proforma or credit note: a voucher bought stays off it, because
	 * selling a voucher is no supply of goods (only the order document lists it, in VAT group А).
	 *
	 * @var bool
	 */
	public $invoice = false;

	/**
	 * Percent of the shop's VAT group, null when no group is saved.
	 *
	 * @var string|null
	 */
	private $group_rate;

	/**
	 * Reads who pays the courier and the shop's VAT group.
	 *
	 * @param \WC_Order|\WC_Order_Refund $order Order or refund.
	 */
	public function __construct( $order ) {
		// An order without documents yet gets its courier payer decided first, as the NRA file does.
		Fee::decide( $order );

		$this->wc_order       = $order;
		$this->delivery_shown = Fee::shop_collects( $order );
		$this->group_rate     = \Nashenski\Core\Lists::vat_groups()[ \Nashenski\Core\Settings::get( 'nra', 'vat_group' ) ] ?? null;

		if ( 'yes' === \Nashenski\Core\Settings::get( 'documents', 'amount_words' ) ) {
			add_action( 'nashenski_document_table_printed', array( __CLASS__, 'print_amount_words' ), 10, 2 );
		}
	}

	/**
	 * A price for the table: WooCommerce's price HTML, or the plain price on a shop without WooCommerce.
	 *
	 * @param mixed $amount Amount.
	 * @param array $args   Price arguments with the currency.
	 * @return string
	 */
	private static function money( $amount, $args ) {
		return \Nashenski\Store\Shop::price_html( $amount, (string) ( $args['currency'] ?? '' ) );
	}

	/**
	 * A tax total rounded as WooCommerce rounds it, else to cents.
	 *
	 * @param mixed $amount Tax.
	 * @return mixed
	 */
	private static function round_tax( $amount ) {
		return function_exists( 'wc_round_tax_total' ) ? wc_round_tax_total( $amount ) : round( (float) $amount, 2 );
	}

	/**
	 * Shipping methods whose own tax status counts.
	 *
	 * @return string[]
	 */
	public static function default_delivery_tax_rates() {
		return array( 'local_pickup', 'flat_rate' );
	}

	/**
	 * The table rows: products, fees, then delivery. Each row has name, quantity, vat_rate, price
	 * and total (prices as WooCommerce price HTML, without the sign).
	 *
	 * @return array
	 */
	public function lines() {
		$rows = $this->goods_rows( $this->wc_order );

		if ( ! $rows ) {
			$rows = $this->rows_without_goods();
		}

		foreach ( $this->delivery_shown ? $this->wc_order->get_items( 'shipping' ) : array() as $line ) {
			$rows[] = $this->delivery_row( $line );
		}

		return apply_filters( 'nashenski_document_lines', $rows, $this );
	}

	/**
	 * The total rows: subtotal and discount (with a discount only), total, the taxes, the amount due.
	 *
	 * @return array
	 */
	public function total_rows() {
		$record   = $this->wc_order;
		$refund   = \Nashenski\Store\Orders::is_refund( $record );
		$currency = array( 'currency' => $record->get_currency() );
		$shipping = $this->delivery_shown ? (float) $record->get_shipping_total() : 0.0;
		$subtotal = abs( (float) $record->get_subtotal() + $shipping + (float) $record->get_total_fees() );
		$discount = (float) $record->get_total_discount();
		$off      = $this->invoice ? $this->voucher_amounts( $record ) : array();
		$rows     = array();

		// An amount-only refund has no lines: its total is the subtotal, with or without a reason.
		if ( $refund && 0.0 === $subtotal ) {
			$subtotal = abs( (float) $record->get_total() );
		}

		// The subtotal and the reduction are before discounts, so the voucher lines leave both on that basis.
		if ( $off ) {
			$subtotal = max( 0.0, $subtotal - $off['before'] );
			$discount = max( 0.0, $discount - $off['discount'] );
		}

		// Orders: WooCommerce's own totals table (and the filters on it) says whether a discount row exists.
		$discounted = $refund ? $discount > 0 : isset( $record->get_order_item_totals()['discount'] ) && ( ! $off || $discount > 0 );

		if ( $discounted ) {
			$rows['all'] = array(
				'label' => __( 'Subtotal:', 'nashenski-commerce' ),
				'value' => self::money( $subtotal, $currency ),
			);

			if ( $refund ) {
				$rows['all']['type'] = 'subtotal';
			}

			$rows['discount'] = array(
				'label' => __( 'Price reduction', 'nashenski-commerce' ) . ':',
				'value' => self::money( $discount, $currency ),
			);
		}

		$rows['subtotal'] = array(
			'label' => __( 'Total', 'nashenski-commerce' ) . ':',
			'value' => self::money( $discounted ? $subtotal - $discount : $subtotal, $currency ),
		);

		if ( \Nashenski\Store\Shop::tax_enabled( $record ) ) {
			foreach ( $this->tax_amounts() as $code => $tax ) {
				$rows[ 'tax-' . sanitize_title_with_dashes( $code ) ] = array(
					'label' => esc_html( $tax['label'] ) . ':',
					'value' => self::money( self::round_tax( abs( $tax['amount'] ) ), $currency ),
				);
			}
		}

		$total = (float) $record->get_total();

		if ( ! $this->delivery_shown ) {
			$total = round( $total - (float) $record->get_shipping_total() - (float) $record->get_shipping_tax(), 2 );
		}

		$payable = $off ? max( 0.0, abs( $total ) - $off['paid'] ) : abs( $total );

		$rows['total'] = array(
			'label'        => __( 'Payable total', 'nashenski-commerce' ) . ':',
			'value'        => self::money( $payable, $currency ),
			'value_number' => $payable,
		);

		return apply_filters( 'nashenski_document_totals', $rows, $this );
	}

	/**
	 * Prints the amount due in Bulgarian words (action after the product table).
	 *
	 * @param \WC_Order|\WC_Order_Refund $woo_order Order or refund of the document.
	 * @param object                     $pdf       The PDF being printed.
	 */
	public static function print_amount_words( $woo_order, $pdf ) {
		$total = $pdf->doc->order_lines->total_rows()['total']['value_number'] ?? null;
		$words = null === $total ? '' : Amount_Words::amount_in_words( $total, $woo_order->get_currency() );

		if ( '' !== $words ) {
			echo '<p class="nashenski-doc__small"><strong>Словом</strong>: ' . esc_html( $words ) . '</p>';
		}
	}

	/**
	 * What the voucher lines of an order or refund come to (they stay off an invoice): before discounts without
	 * VAT, the discount they got, and what is paid for them with VAT. Empty without a voucher line.
	 *
	 * @param \WC_Order|\WC_Order_Refund $record Order or refund.
	 * @return float[] before, discount, paid.
	 */
	private function voucher_amounts( $record ) {
		$sum = array(
			'before'   => 0.0,
			'discount' => 0.0,
			'paid'     => 0.0,
		);

		foreach ( $record->get_items() as $line ) {
			if ( \Nashenski\Coupons\Voucher::is_line( $line, $record ) ) {
				$sum['before']   += abs( (float) $line->get_subtotal() );
				$sum['discount'] += abs( (float) $line->get_subtotal() ) - abs( (float) $line->get_total() );
				$sum['paid']     += abs( (float) $line->get_total() + (float) $line->get_total_tax() );
			}
		}

		return $sum['paid'] ? $sum : array();
	}

	/**
	 * Rows of the product and fee lines of an order or refund.
	 *
	 * @param \WC_Order|\WC_Order_Refund $record Order or refund (its tax lines give the rates).
	 * @return array
	 */
	private function goods_rows( $record ) {
		$rows = array();

		foreach ( $record->get_items( array( 'line_item', 'fee' ) ) as $line ) {
			if ( $this->invoice && \Nashenski\Coupons\Voucher::is_line( $line, $record ) ) {
				continue;
			}

			$quantity = abs( $line->get_quantity() );
			$quantity = $quantity ? $quantity : 1;
			$amount   = abs( (float) ( method_exists( $line, 'get_subtotal' ) ? $line->get_subtotal() : $line->get_total() ) );
			$currency = array( 'currency' => $record->get_currency() );
			$row      = array(
				'name'     => apply_filters( 'nashenski_document_line_name', $line->get_name(), $line ),
				'quantity' => $quantity,
				'vat_rate' => \Nashenski\Core\Vat::line_rate( $line, $record, 1 ) . '%',
				'price'    => self::money( $amount / $quantity, $currency ),
				'total'    => self::money( $amount, $currency ),
			);

			$rows[] = apply_filters( 'nashenski_document_line', $row, $line, $this );
		}

		return $rows;
	}

	/**
	 * A record with no product or fee line: a refund of the whole order prints the order's lines (and
	 * from then on the order); anything else prints one row with the refund reason and the amount.
	 *
	 * @return array
	 */
	private function rows_without_goods() {
		$record = $this->wc_order;
		$parent = \Nashenski\Store\Orders::get( $record->get_parent_id() );

		if ( $parent && round( abs( (float) $record->get_total() ), 2 ) === round( abs( (float) $parent->get_total() ), 2 ) ) {
			$this->wc_order = $parent;

			return $this->goods_rows( $parent );
		}

		$amount = self::money( abs( (float) $record->get_total() ), array( 'currency' => $record->get_currency() ) );

		return array(
			array(
				'name'     => apply_filters( 'nashenski_document_line_name', method_exists( $record, 'get_reason' ) ? (string) $record->get_reason() : '', null ),
				'quantity' => 1,
				'vat_rate' => '',
				'price'    => $amount,
				'total'    => $amount,
			),
		);
	}

	/**
	 * The row of a delivery line: its price without VAT and the VAT rate the shop charged on it.
	 *
	 * @param \WC_Order_Item_Shipping $line Delivery line.
	 * @return array
	 */
	private function delivery_row( $line ) {
		$order    = $this->wc_order;
		$quantity = abs( $line->get_quantity() );
		$price    = $quantity && (float) $line->get_total() ? (float) $line->get_total() / $quantity : 0;
		$rate     = $this->group_rate;
		$taxable  = true;

		if ( ! \Nashenski\Store\Orders::is_fluent( $order ) && in_array( $line->get_method_id(), self::default_delivery_tax_rates(), true ) ) {
			$method = \WC_Shipping_Zones::get_shipping_method( $line->get_instance_id() );

			if ( $method ) {
				$taxable = 'taxable' === $method->tax_status;
				$rate    = 'none' === $method->tax_status ? 0 : $rate;
			}
		}

		if ( $taxable && \Nashenski\Store\Orders::is_fluent( $order ) ) {
			// FluentCart stored the delivery's own tax (its view already took it out of the price).
			if ( \Nashenski\Store\Shop::tax_enabled( $order ) ) {
				$rate = (float) $line->get_total_tax() ? \Nashenski\Core\Vat::delivery_rate( $order ) : 0;
			}
		} elseif ( $taxable && wc_tax_enabled() ) {
			if ( $line->get_total_tax() ) { // Truthy as in v0.21.12: a stored '0.00' counts as taxed.
				$rate = \Nashenski\Core\Vat::delivery_rate( $order );
			} elseif ( \Nashenski\Core\Vat::delivery_untaxed( $line, $order ) ) {
				$rate = 0;
			} else {
				// The shop charged VAT on this delivery inside its price: print the price without it.
				$price -= \WC_Tax::calc_tax(
					$price,
					array(
						array(
							'rate'     => (float) $rate,
							'compound' => 'yes',
						),
					),
					true
				)[0];
			}
		}

		$currency = array( 'currency' => $order->get_currency() );
		$row      = array(
			/* translators: %s: shipping method name */
			'name'     => apply_filters( 'nashenski_document_line_name', sprintf( __( 'Shipping: %s', 'nashenski-commerce' ), $line->get_name() ), $line ),
			'quantity' => $quantity,
			'vat_rate' => \Nashenski\Core\Vat::with_group( $rate ) . '%',
			'price'    => self::money( abs( $price ), $currency ),
			'total'    => self::money( abs( $price * $quantity ), $currency ),
		);

		return apply_filters( 'nashenski_document_line', $row, $line, $this );
	}

	/**
	 * Tax amounts by rate code with their labels. Without the delivery the tax on it is left out,
	 * and so is a rate no product or fee line carries.
	 *
	 * @return array Code => array( label, amount ).
	 */
	private function tax_amounts() {
		$taxes = array();

		// FluentCart: the order view sums the stored tax of each line by rate, the delivery's only when shown.
		if ( \Nashenski\Store\Orders::is_fluent( $this->wc_order ) ) {
			foreach ( $this->wc_order->get_tax_totals( $this->delivery_shown ) as $code => $tax ) {
				$taxes[ $code ] = array(
					'label'  => $tax->label,
					'amount' => (float) $tax->amount,
				);
			}

			return array_filter( $taxes, fn( $tax ) => 0.0 !== (float) self::round_tax( $tax['amount'] ) );
		}

		foreach ( $this->wc_order->get_tax_totals() as $code => $tax ) {
			$taxes[ $code ] = array(
				'label'  => $tax->label,
				'amount' => (float) $tax->amount,
			);
		}

		if ( $this->delivery_shown ) {
			return $taxes;
		}

		$carried = array();

		foreach ( $this->wc_order->get_items( array( 'line_item', 'fee' ) ) as $line ) {
			$carried += array_flip( array_keys( (array) ( $line->get_taxes()['total'] ?? array() ) ) );
		}

		foreach ( $this->wc_order->get_items( 'tax' ) as $tax ) {
			$code = $tax->get_rate_code();

			if ( ! isset( $taxes[ $code ] ) ) {
				continue;
			}

			if ( ! isset( $carried[ $tax->get_rate_id() ] ) ) {
				unset( $taxes[ $code ] );
				continue;
			}

			$taxes[ $code ]['amount'] -= (float) $tax->get_shipping_tax_total();
		}

		// WooCommerce hid zero taxes before the delivery tax came out: hide the ones it leaves at zero too.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as get_tax_totals() does
		return apply_filters( 'woocommerce_order_hide_zero_taxes', true ) ? array_filter( $taxes, fn( $tax ) => 0.0 !== (float) self::round_tax( $tax['amount'] ) ) : $taxes;
	}
}
