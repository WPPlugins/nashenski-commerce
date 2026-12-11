<?php
/**
 * What one order gave back in the month of an NRA audit file.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting\Nra;

defined( 'ABSPATH' ) || exit;

/**
 * The data of one <rorderenum> element: an order's refunds made in the export month, as one row.
 */
class Refund {
	/**
	 * Not used; kept as a public name.
	 *
	 * @var mixed
	 */
	public $return_methods;

	/**
	 * The refunded order.
	 *
	 * @var \WC_Order
	 */
	public $wc_order;

	/**
	 * The export month, YYYY-MM.
	 *
	 * @var string
	 */
	public $export_date;

	/**
	 * Keeps the order and the month.
	 *
	 * @param \WC_Order $woo_order   Order with refunds.
	 * @param string    $export_date YYYY-MM.
	 */
	public function __construct( $woo_order, $export_date ) {
		$this->wc_order    = $woo_order;
		$this->export_date = $export_date;
	}

	/**
	 * Order number, refunded amount, refund date and return method of the month.
	 *
	 * @return array
	 */
	public function to_row() {
		$month = array_values(
			array_filter(
				$this->wc_order->get_refunds(),
				function ( $refund ) {
					return wp_date( 'Y-m', $refund->get_date_created()->getTimestamp() ) === $this->export_date;
				}
			)
		);
		$sum   = array_sum(
			array_map(
				function ( $refund ) {
					return apply_filters( 'nashenski_export_nra_refund_total', $refund->get_amount(), $refund );
				},
				$month
			)
		);
		// WooCommerce lists refunds newest first: the row carries the day of the month's oldest one.
		$oldest = end( $month );

		return array(
			'order_id'      => apply_filters( 'nashenski_export_nra_refund_number', $this->wc_order->get_order_number(), $this->wc_order ),
			'total'         => abs( $sum ),
			'date'          => $oldest ? Sale::day( $oldest->get_date_created() ) : '',
			'return_method' => self::method( $this->wc_order ),
		);
	}

	/**
	 * How the money of the order went back: its payment method's refund row, else the store's refund method.
	 *
	 * @param \WC_Order $order Refunded order.
	 * @return int|string Refund way id.
	 */
	public static function method( $order ) {
		$own = self::gateway_method( $order );

		return '' !== $own ? $own : \Nashenski\Core\Settings::choice( 'nra', 'refund_method', \Nashenski\Core\Lists::refund_ways() );
	}

	/**
	 * The refund way chosen for the order's payment method (nra[refund_{gateway}]), or '' when none is
	 * chosen. An order paid all by vouchers has no payment method. A method turned off since keeps its row:
	 * its orders can still be refunded.
	 *
	 * @param \WC_Order|null $order Refunded order.
	 * @return string
	 */
	public static function gateway_method( $order ) {
		if ( ! $order || \Nashenski\Coupons\Voucher::pays_all( $order ) ) {
			return '';
		}

		$gateway = Sale::gateway( $order, true );
		$own     = '' === $gateway ? '' : (string) \Nashenski\Core\Settings::get( 'nra', 'refund_' . $gateway );

		return isset( \Nashenski\Core\Lists::refund_ways()[ $own ] ) ? $own : '';
	}
}
