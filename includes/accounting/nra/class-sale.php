<?php
/**
 * One paid order of an NRA audit file.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting\Nra;

use Nashenski\Documents\Order_Files;
use Nashenski\Courier\Fee;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * The data of one <orderenum> element, read from the order as it is stored. Building it never
 * changes or saves the order.
 */
class Sale {
	/**
	 * NRA payment type (1 to 6), or null when the order has none and stays out of the file.
	 *
	 * @var int|string|null
	 */
	public $payment_kind = null;

	/**
	 * Order number printed in the file.
	 *
	 * @var string
	 */
	public $order_id_to_show;

	/**
	 * The order.
	 *
	 * @var \WC_Order
	 */
	public $wc_order;

	/**
	 * Document number of the order, or ''.
	 *
	 * @var string
	 */
	public $order_document_number;

	/**
	 * Payment details saved with the order's documents (type, pos_number, identifier), or empty.
	 *
	 * @var mixed
	 */
	public $payment_method;

	/**
	 * Virtual POS number.
	 *
	 * @var string|null
	 */
	public $pos_number = null;

	/**
	 * Payment processor identifier.
	 *
	 * @var string|null
	 */
	public $identifier = null;

	/**
	 * The shop's VAT group letter.
	 *
	 * @var string
	 */
	public $vat_group;

	/**
	 * VAT group letter => percent.
	 *
	 * @var array
	 */
	public $vat_groups;

	/**
	 * WooCommerce tax helper.
	 *
	 * @var \WC_Tax
	 */
	public $tax;

	/**
	 * Reads the order; with $generate_files 'true' an order without a document number gets its documents first.
	 *
	 * @param \WC_Order $woo_order      Order.
	 * @param string    $generate_files 'true' to make missing documents.
	 */
	public function __construct( $woo_order, $generate_files ) {
		Fee::decide( $woo_order );

		list( $this->vat_group, $this->vat_groups, $this->tax ) = array( \Nashenski\Core\Settings::get( 'nra', 'vat_group' ), \Nashenski\Core\Lists::vat_groups(), class_exists( 'WC_Tax' ) ? new \WC_Tax() : null );

		$this->order_id_to_show = apply_filters( 'nashenski_export_nra_order_number', $woo_order->get_order_number(), $woo_order );
		$this->read_document_number( $woo_order, 'true' === $generate_files );
		$this->read_payment();
	}

	/**
	 * The document number, making the documents first when asked and there is none (the order is
	 * then read again).
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $make  Make missing documents.
	 */
	private function read_document_number( $order, $make ) {
		$number = (string) $order->get_meta( '_nashenski_receipt_number' );

		if ( $make && '' === $number ) {
			$id = $order->get_id();

			Order_Files::make_documents( $id );

			$order  = Orders::get( $id ) ? Orders::get( $id ) : $order;
			$number = (string) $order->get_meta( '_nashenski_receipt_number' );
		}

		$this->wc_order              = $order;
		$this->order_document_number = $number;
	}

	/**
	 * Payment type, POS number and identifier: as saved with the documents, else from the order's
	 * gateway while it is enabled. An unknown or disabled gateway leaves them all null.
	 */
	private function read_payment() {
		$saved                = $this->wc_order->get_meta( '_nashenski_nra_payment' );
		$this->payment_method = $saved;

		// Vouchers paid it all: the payment type is "Another payment type" (the order has no gateway to ask).
		if ( \Nashenski\Coupons\Voucher::pays_all( $this->wc_order ) ) {
			$this->payment_kind = \Nashenski\Coupons\Voucher::PAYM;
			return;
		}

		if ( is_array( $saved ) && $saved ) {
			$this->payment_kind = $saved['type'] ?? null;
			$this->pos_number   = $saved['pos_number'] ?? null;
			$this->identifier   = $saved['identifier'] ?? null;
			return;
		}

		$gateway = self::gateway( $this->wc_order );

		if ( '' === $gateway ) {
			return;
		}

		$this->pos_number   = (string) \Nashenski\Core\Settings::get( 'nra', 'pos_' . $gateway );
		$this->identifier   = (string) \Nashenski\Core\Settings::get( 'nra', 'provider_' . $gateway );
		$this->payment_kind = \Nashenski\Core\Settings::choice( 'nra', 'payment_' . $gateway, \Nashenski\Core\Lists::payment_kinds() );
	}

	/**
	 * The order's payment method as the NRA settings name it (payment_, pos_, provider_ and refund_ rows),
	 * or '' when it is unknown, or turned off unless $any.
	 *
	 * @param \WC_Order $order Order (WooCommerce or FluentCart).
	 * @param bool      $any   Also a payment method that is turned off now.
	 * @return string
	 */
	public static function gateway( $order, $any = false ) {
		$gateway = (string) $order->get_payment_method();

		if ( Orders::is_fluent( $order ) ) {
			// FluentCart's methods have their own rows (fluent_{slug}); the view calls unpaid cash on delivery cod.
			$slug = 'cod' === $gateway ? 'offline_payment' : $gateway;

			return $any || isset( \Nashenski\Store\Fluent_Gateways::enabled()[ $slug ] ) ? \Nashenski\Store\Fluent_Gateways::PREFIX . $slug : '';
		}

		if ( $any ) {
			return $gateway;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();

		return ! empty( $gateways[ $gateway ] ) && wc_string_to_bool( $gateways[ $gateway ]->enabled ) ? $gateway : '';
	}

	/**
	 * The order as XmlBuilder takes it.
	 *
	 * @return array
	 */
	public function to_row() {
		$order    = $this->wc_order;
		$discount = $order->get_total_discount();

		if ( ! Shop::tax_enabled( $order ) ) {
			$discount = \Nashenski\Core\Vat::net_price( $discount, $this->shop_rate(), true );
		}

		return array(
			'order_id'              => $this->order_id_to_show,
			'date_created'          => self::day( $order->get_date_created() ),
			'order_document_number' => $this->order_document_number,
			'date_modified'         => self::day( $order->get_date_modified() ),
			'total_discount'        => apply_filters( 'nashenski_export_nra_discount', $discount, $order ),
			'payment_method_type'   => $this->payment_kind,
			'pos_number'            => $this->pos_number,
			'transaction_id'        => $order->get_transaction_id(),
			'identifier'            => $this->identifier,
			'items'                 => $this->sale_lines(),
		);
	}

	/**
	 * The file's lines: products, then fees, then delivery (only when the shop collected it).
	 *
	 * @return array[]
	 */
	protected function sale_lines() {
		$order = $this->wc_order;
		$lines = array();

		foreach ( $order->get_items() as $item ) {
			// A line with no amount before discount stays out; a fully discounted one stays in.
			if ( $this->has_amount( $item->get_subtotal() ) ) {
				$lines[] = $this->goods_line( $item, round( $item->get_subtotal() + $item->get_subtotal_tax(), 2 ), $item->get_total() );
			}
		}

		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( $this->has_amount( $item->get_total() ) ) {
				$gross   = $item->get_total() + $item->get_total_tax();
				$lines[] = $this->goods_line( $item, $gross, $gross );
			}
		}

		// The customer paid the courier: the file holds the order without its delivery, like the invoice.
		$shipping = Fee::shop_collects( $order ) ? $order->get_items( 'shipping' ) : array();

		foreach ( $shipping as $item ) {
			if ( $this->has_amount( $item->get_total() ) ) {
				$lines[] = $this->delivery_line( $item );
			}
		}

		return apply_filters( 'nashenski_export_nra_lines', $lines, $order );
	}

	/**
	 * A product or fee line, with the VAT left after discount.
	 *
	 * @param \WC_Order_Item $item  Line.
	 * @param float          $gross Amount with VAT that the file shows.
	 * @param mixed          $net   Amount the VAT is taken from when taxes are off.
	 * @return array
	 */
	private function goods_line( $item, $gross, $net ) {
		$taxes = Shop::tax_enabled( $this->wc_order );
		$line  = $this->line( $item, $item->get_name(), $gross, \Nashenski\Core\Vat::line_rate( $item, $this->wc_order ) );

		$line['line_tax'] = $taxes ? $item->get_total_tax() : \Nashenski\Core\Vat::vat_in( $net, $line['vat_rate'] );

		return $line;
	}

	/**
	 * A delivery line: the shop's VAT group, the order's delivery VAT when the line is taxed, 0% when
	 * the order carries no VAT at all. XmlBuilder works out its VAT from the total.
	 *
	 * @param \WC_Order_Item_Shipping $item Delivery line.
	 * @return array
	 */
	private function delivery_line( $item ) {
		$order = $this->wc_order;
		$rate  = $this->shop_rate();

		$taxes = Shop::tax_enabled( $order );

		if ( $taxes && $item->get_total_tax() ) { // Truthy as in v0.21.12: a stored '0.00' counts as taxed.
			$rate = \Nashenski\Core\Vat::delivery_rate( $order );
		} elseif ( $taxes && \Nashenski\Core\Vat::delivery_untaxed( $item, $order ) ) {
			$rate = 0;
		}

		/* translators: %s: delivery method name */
		$name = sprintf( __( 'Shipping: %s', 'nashenski-commerce' ), $item->get_name() );

		return $this->line( $item, $name, apply_filters( 'nashenski_export_nra_line_price', $item->get_total() + $item->get_total_tax(), $item, $order ), $rate );
	}

	/**
	 * The keys every line has; the rate goes through the item_vat filter.
	 *
	 * @param \WC_Order_Item $item  Line.
	 * @param string         $name  Name in the file.
	 * @param mixed          $gross Amount with VAT.
	 * @param mixed          $rate  VAT rate in percent.
	 * @return array
	 */
	private function line( $item, $name, $gross, $rate ) {
		return array(
			'name'     => $name,
			'qty'      => $item->get_quantity(),
			'total'    => $gross,
			'vat_rate' => apply_filters( 'nashenski_export_nra_line_vat', $rate, $item, $this->wc_order ),
		);
	}

	/**
	 * Whether a line amount counts. A FluentCart line gives "0.00" for nothing, so it is read as a number;
	 * a WooCommerce line keeps the test it always had (its file output stays the same).
	 *
	 * @param mixed $amount Amount.
	 * @return bool
	 */
	private function has_amount( $amount ) {
		return Orders::is_fluent( $this->wc_order ) ? 0.0 !== (float) $amount : (bool) $amount;
	}

	/**
	 * A date as the day in the site time zone (WooCommerce dates carry that zone; FluentCart's are UTC).
	 *
	 * @param \DateTimeInterface $date Date.
	 * @return string Y-m-d.
	 */
	public static function day( $date ) {
		return wp_date( 'Y-m-d', $date->getTimestamp() );
	}

	/**
	 * Percent of the shop's VAT group, 0 when it has none.
	 *
	 * @return mixed
	 */
	private function shop_rate() {
		return $this->vat_groups[ $this->vat_group ] ?? 0;
	}
}
