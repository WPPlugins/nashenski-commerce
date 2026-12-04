<?php
/**
 * The month an export covers.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the month the Export screen or the monthly email asks for into a period and its date range, and
 * holds what the NRA file and the Delta file share about the euro: the month's currency, the rate and
 * the conversion.
 */
class Month {
	/**
	 * Leva per euro, the fixed rate of Council Regulation (EU) 2025/1409.
	 */
	const BGN_PER_EUR = 1.95583;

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
	 * (see document_ids()), then FluentCart's (fc-12, fc-12-r41; Fluent_Month::document_ids()).
	 *
	 * @param string $period YYYY-MM.
	 * @return array
	 */
	public static function order_ids( $period ) {
		list( $from, $to ) = array_map( 'intval', explode( '...', self::range( $period ) ) );

		return array_merge( self::document_ids( $from, $to ), Fluent_Month::document_ids( $from, $to, self::days( $from, $to ) ) );
	}

	/**
	 * Each day from $from to $to as d-m-Y in site time, the format Tax_Invoice saves the invoice date in.
	 *
	 * @param int $from First second, Unix time.
	 * @param int $to   Last second, Unix time.
	 * @return string[]
	 */
	private static function days( $from, $to ) {
		$days = array();
		$end  = new \DateTimeImmutable( '@' . $to );

		for ( $day = ( new \DateTimeImmutable( '@' . $from ) )->setTimezone( wp_timezone() ); $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$days[] = $day->format( 'd-m-Y' );
		}

		return $days;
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
		// A date that did not parse, a period that ends before it starts, or a shop without WooCommerce.
		if ( ! $from || $to < $from || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		// Tax_Invoice saves the invoice date as d-m-Y in site time: the query lists each day of the period.
		$days  = self::days( $from, $to );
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
	 * @param array    $ids  Order ids (FluentCart's fc-12 and fc-12-r41 too).
	 * @param callable $take Gets each order or refund.
	 */
	public static function load_each( array $ids, callable $take ) {
		foreach ( array_values( $ids ) as $at => $id ) {
			if ( $at && 0 === $at % 100 && function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$order = \Nashenski\Store\Orders::get( $id );

			if ( $order ) {
				$take( $order );
			}
		}
	}

	/**
	 * The currency of an export's amounts: leva up to 2025-12, euro from 2026-01 (Annex 38 of Ordinance N-18,
	 * as amended by State Gazette 42/2025).
	 *
	 * @param string $period YYYY-MM.
	 * @return string BGN or EUR.
	 */
	public static function currency( $period ) {
		return $period < '2026-01' ? 'BGN' : 'EUR';
	}

	/**
	 * How to turn an amount in $from into the export currency: array( multiplier, divisor ), so an amount
	 * becomes amount * multiplier / divisor. Leva to euro divides by the fixed rate and euro to leva
	 * multiplies by it, because Regulation (EC) 1103/97 art. 4(3) forbids inverse rates. The same currency
	 * (or none recorded) is 1 and 1. Any other currency takes the nashenski_export_nra_rate filter as the
	 * multiplier. Null when there is no rate: the order or document stays out of the export.
	 *
	 * @param string $from   The amount's currency.
	 * @param string $file   The export's currency (currency()).
	 * @param object $record Order, refund or document the amount comes from.
	 * @return float[]|null
	 */
	public static function rate( $from, $file, $record ) {
		$from = strtoupper( (string) $from );

		if ( '' === $from || $from === $file ) {
			return array( 1.0, 1.0 );
		}

		if ( 'BGN' === $from ) {
			return array( 1.0, self::BGN_PER_EUR );
		}

		if ( 'EUR' === $from ) {
			return array( self::BGN_PER_EUR, 1.0 );
		}

		/**
		 * The rate of a currency the NRA audit file and the Delta file have no fixed rate for.
		 *
		 * @param float|null $rate   Units of the file's currency per 1 unit of the order's; null for none.
		 * @param string     $from   The order's currency.
		 * @param string     $file   The file's currency (BGN or EUR).
		 * @param object     $record Order (NRA file), invoice order or refund (Delta file).
		 */
		$rate = apply_filters( 'nashenski_export_nra_rate', null, $from, $file, $record );

		return is_numeric( $rate ) && $rate > 0 ? array( (float) $rate, 1.0 ) : null;
	}

	/**
	 * An amount in the export's currency, rounded half up to the cent (Regulation (EC) 1103/97 art. 5).
	 *
	 * @param mixed   $amount Amount in its own currency.
	 * @param float[] $rate   From rate(): multiplier, divisor.
	 * @return mixed The amount untouched when both are 1.
	 */
	public static function convert( $amount, $rate ) {
		list( $times, $per ) = $rate;

		return 1.0 === $times && 1.0 === $per ? $amount : round( (float) $amount * $times / $per, 2 );
	}

	/**
	 * The note about orders left out for their currency, or '' when none were.
	 *
	 * @param string[]|null $orders Their numbers.
	 * @return string
	 */
	public static function other_currency_note( $orders ) {
		if ( ! $orders ) {
			return '';
		}

		/* translators: %s: order numbers separated by commas */
		return sprintf( __( 'Some orders are in another currency and were left out. Report them with your accountant. Order numbers: %s', 'nashenski-commerce' ), implode( ', ', $orders ) );
	}
}
