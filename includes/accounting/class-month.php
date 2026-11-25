<?php
/**
 * The month an export covers.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the month the Export screen or the monthly email asks for into a period and its date range.
 */
class Month {
	/**
	 * The period as YYYY-MM. Anything else, such as a cleared month field, is the current month.
	 *
	 * @param mixed $period Month asked for.
	 * @return string
	 */
	public static function of( $period ) {
		return is_string( $period ) && preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $period ) ? $period : wp_date( 'Y-m' );
	}

	/**
	 * From the first to the last second of the month in the site time zone, as the
	 * "from...to" Unix time range WooCommerce order queries take.
	 *
	 * @param string $period YYYY-MM.
	 * @return string
	 */
	public static function range( $period ) {
		$first = new \DateTimeImmutable( $period . '-01 00:00:00', wp_timezone() );

		return $first->getTimestamp() . '...' . $first->modify( 'last day of this month 23:59:59' )->getTimestamp();
	}

	/**
	 * Ids of the orders and refunds that may hold an invoice or credit note of the month, newest first
	 * (see document_ids()).
	 *
	 * @param string $period YYYY-MM.
	 * @return int[]
	 */
	public static function order_ids( $period ) {
		list( $from, $to ) = array_map( 'intval', explode( '...', self::range( $period ) ) );

		return self::document_ids( $from, $to );
	}

	/**
	 * Ids of the orders and refunds that may hold a document dated from $from to $to (any status but
	 * trash): every one made in that time, then the older orders whose invoice date falls in it (a bank
	 * transfer order is invoiced when it is paid). The caller checks each document's own date (issued()).
	 *
	 * @param int    $from  First second, Unix time.
	 * @param int    $to    Last second, Unix time.
	 * @param string $order DESC (newest first) or ASC.
	 * @return int[]
	 */
	public static function document_ids( $from, $to, $order = 'DESC' ) {
		if ( ! $from || $to < $from ) {
			return array(); // A date that did not parse, or a period that ends before it starts.
		}

		$days = array();
		$end  = new \DateTimeImmutable( '@' . $to );

		// Tax_Invoice saves the invoice date as d-m-Y in site time: the query lists each day of the period.
		for ( $day = ( new \DateTimeImmutable( '@' . $from ) )->setTimezone( wp_timezone() ); $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$days[] = $day->format( 'd-m-Y' );
		}

		$query = array(
			'type'    => array( 'shop_order', 'shop_order_refund' ),
			'limit'   => -1,
			'return'  => 'ids',
			'orderby' => 'date',
			'order'   => $order,
		);
		$made  = wc_get_orders( $query + array( 'date_created' => $from . '...' . $to ) );
		$older = wc_get_orders(
			$query + array(
				'date_created' => '<' . $from,
				'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one key, the period's days: bounded where the date alone cannot be.
					array(
						'key'     => '_nashenski_invoice_date',
						'value'   => $days,
						'compare' => 'IN',
					),
				),
			)
		);

		// Every older order was made before the period: appended on the right side, the list keeps its date order.
		return 'ASC' === $order ? array_merge( $older, $made ) : array_merge( $made, $older );
	}

	/**
	 * The day an invoice or credit note is dated, in the site time zone: its saved date, else the day its
	 * order or refund was made (as Builder\Fields::documents()).
	 *
	 * @param \WC_Order|\WC_Order_Refund $record    Order or refund.
	 * @param string                     $file_meta _nashenski_invoice_file or _nashenski_credit_note_file.
	 * @return \DateTimeImmutable
	 */
	public static function issued( $record, $file_meta ) {
		$key   = '_nashenski_credit_note_file' === $file_meta ? '_nashenski_credit_note_date' : '_nashenski_invoice_date';
		$saved = (string) $record->get_meta( $key );
		$day   = '' !== $saved ? date_create_immutable( $saved, wp_timezone() ) : false;

		return $day ? $day : ( new \DateTimeImmutable( '@' . $record->get_date_created()->getTimestamp() ) )->setTimezone( wp_timezone() );
	}

	/**
	 * Hands each order or refund of a list that still loads to $take, emptying the runtime object
	 * cache every 100 of them so a long month does not fill the memory.
	 *
	 * @param int[]    $ids  Order ids.
	 * @param callable $take Gets each order or refund.
	 */
	public static function load_each( array $ids, callable $take ) {
		foreach ( array_values( $ids ) as $at => $id ) {
			if ( $at && 0 === $at % 100 && function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$order = wc_get_order( $id );

			if ( $order ) {
				$take( $order );
			}
		}
	}
}
