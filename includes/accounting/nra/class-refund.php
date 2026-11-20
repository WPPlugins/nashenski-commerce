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
			'date'          => $oldest ? $oldest->get_date_created()->format( 'Y-m-d' ) : '',
			'return_method' => \Nashenski\Core\Settings::choice( 'nra', 'refund_method', \Nashenski\Core\Lists::refund_ways() ),
		);
	}
}
