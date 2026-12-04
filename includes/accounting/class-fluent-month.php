<?php
/**
 * FluentCart's orders and refunds of an export month.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting;

use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderMeta;
use FluentCart\App\Models\OrderTransaction;
use Nashenski\Store\Orders;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * The FluentCart side of Month and the NRA audit file. FluentCart stores its dates in UTC, so the
 * month's bounds (site time, as Unix times) are compared as UTC text. Ids come as Orders reads them:
 * fc-12 for an order, fc-12-r41 for its refund transaction 41. Without FluentCart every list is empty.
 */
class Fluent_Month {

	/**
	 * Ids of the FluentCart orders and refunds that may hold an invoice or credit note dated from $from
	 * to $to, newest first: orders and refunds made then, and older orders whose invoice date falls in
	 * it (as Month::document_ids() for WooCommerce). The caller checks each document's own date.
	 *
	 * @param int      $from First second, Unix time.
	 * @param int      $to   Last second, Unix time.
	 * @param string[] $days The period's days as d-m-Y (the invoice date's format).
	 * @return string[]
	 */
	public static function document_ids( $from, $to, array $days ) {
		if ( ! Shops::has_fluent() || ! $from || $to < $from ) {
			return array();
		}

		$made = array();

		foreach ( Order::query()->where( 'created_at', '>=', self::utc( $from ) )->where( 'created_at', '<', self::utc( $to + 1 ) )->orderBy( 'created_at', 'DESC' )->get() as $order ) {
			$made[] = Orders::PREFIX . $order->id;
		}

		foreach ( self::refunds( $from, $to ) as $row ) {
			$made[] = Orders::PREFIX . $row->order_id . '-r' . $row->id;
		}

		$older = array();

		foreach ( $days ? OrderMeta::query()->where( 'meta_key', '_nashenski_invoice_date' )->whereIn( 'meta_value', $days )->orderBy( 'order_id', 'DESC' )->get() : array() as $row ) {
			$older[] = Orders::PREFIX . $row->order_id;
		}

		return array_values( array_unique( array_merge( $made, $older ) ) );
	}

	/**
	 * Ids of the FluentCart orders paid from $from to $to (the paid charge's settled time, else when it
	 * was made: Fluent_Order::get_date_paid()), oldest first.
	 *
	 * @param int $from First second, Unix time.
	 * @param int $to   Last second, Unix time.
	 * @return string[]
	 */
	public static function paid_ids( $from, $to ) {
		if ( ! Shops::has_fluent() ) {
			return array();
		}

		// A charge is saved when it settles, so one paid in the period was made before its end and changed after its start.
		$rows = OrderTransaction::query()
			->where( 'transaction_type', 'charge' )
			->where( 'status', 'succeeded' )
			->where( 'created_at', '<', self::utc( $to + 1 ) )
			->where( 'updated_at', '>=', self::utc( $from ) )
			->orderBy( 'id', 'ASC' )
			->get();
		$ids  = array();

		foreach ( $rows as $row ) {
			$order = \Nashenski\Store\Fluent_Order::load( (int) $row->order_id );
			$paid  = $order ? $order->get_date_paid() : null;

			if ( $paid && $paid->getTimestamp() >= $from && $paid->getTimestamp() <= $to ) {
				$ids[ $order->get_id() ] = $paid->getTimestamp();
			}
		}

		asort( $ids );

		return array_keys( $ids );
	}

	/**
	 * FluentCart's refund transactions made from $from to $to, oldest first; a refund FluentCart has not
	 * counted yet (local_sync pending) is left out, as Fluent_Order::get_refunds() does.
	 *
	 * @param int $from First second, Unix time.
	 * @param int $to   Last second, Unix time.
	 * @return object[]
	 */
	public static function refunds( $from, $to ) {
		if ( ! Shops::has_fluent() ) {
			return array();
		}

		$rows  = OrderTransaction::query()
			->where( 'transaction_type', 'refund' )
			->where( 'status', 'refunded' )
			->where( 'created_at', '>=', self::utc( $from ) )
			->where( 'created_at', '<', self::utc( $to + 1 ) )
			->orderBy( 'id', 'ASC' )
			->get();
		$found = array();

		foreach ( $rows as $row ) {
			if ( 'pending' !== ( \Nashenski\Store\Fluent_Order::row_meta( $row )['local_sync'] ?? '' ) ) {
				$found[] = $row;
			}
		}

		return $found;
	}

	/**
	 * A Unix time as FluentCart stores dates: UTC, Y-m-d H:i:s.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function utc( $time ) {
		return gmdate( 'Y-m-d H:i:s', (int) $time );
	}
}
