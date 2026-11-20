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
	 * Ids of every order and refund made in the month (any status but trash), newest first.
	 *
	 * @param string $period YYYY-MM.
	 * @return int[]
	 */
	public static function order_ids( $period ) {
		return wc_get_orders(
			array(
				'date_created' => self::range( $period ),
				'limit'        => -1,
				'return'       => 'ids',
			)
		);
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
