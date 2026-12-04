<?php
/**
 * The documents and waybill columns of the orders list.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Settings\Screens;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the columns after the status, on the legacy and the HPOS orders list.
 */
class List_Columns {
	/**
	 * Registers the columns.
	 */
	public function __construct() {
		// The legacy (posts) list and the HPOS list.
		foreach ( array( 'manage_edit-shop_order_columns', 'manage_woocommerce_page_wc-orders_columns' ) as $headings ) {
			add_filter( $headings, array( self::class, 'add_list_column' ), 11 );
		}

		foreach ( array( 'manage_shop_order_posts_custom_column', 'manage_woocommerce_page_wc-orders_custom_column' ) as $cells ) {
			add_filter( $cells, array( self::class, 'print_list_column' ), 11, 2 );
		}
	}

	/**
	 * The documents column (and the waybill column while a courier is on) after the status.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function add_list_column( $columns ) {
		$after = array_search( 'order_status', array_keys( $columns ), true );

		if ( false === $after ) {
			return $columns;
		}

		$ours = array_filter(
			array(
				'order_docs'  => __( 'Order documents', 'nashenski-commerce' ),
				'order_label' => \Nashenski\Core\Settings::any_courier() ? __( 'Waybill', 'nashenski-commerce' ) : '',
			)
		);

		return array_slice( $columns, 0, $after + 1, true ) + $ours + array_slice( $columns, $after + 1, null, true );
	}

	/**
	 * Prints a cell of the two columns.
	 *
	 * @param string                     $column  Column.
	 * @param int|\WC_Order|Fluent_Order $post_id Order id (legacy list), order (HPOS list) or FluentCart's order (the Waybills screen).
	 */
	public static function print_list_column( $column, $post_id ) {
		$order = Orders::is_order( $post_id ) ? $post_id : wc_get_order( $post_id );

		if ( 'order_docs' === $column ) {
			self::print_chips( $order ? \Nashenski\Documents\Order_Files::order_files( $order ) : array() );
		} elseif ( 'order_label' === $column ) {
			$label = \Nashenski\Courier\Waybills::waybill( $post_id );

			// An order on a courier that is gone has no courier name: no cell.
			if ( ! empty( $label['courier'] ) && false !== strpos( (string) ( $label['method'] ?? '' ), 'nashenski' ) ) {
				Screens::print_part(
					'waybill-column',
					array(
						'data'  => $label,
						'order' => $order,
					)
				);
			}
		}
	}

	/**
	 * One small chip per kind of document, opening its PDF; several of a kind show their count
	 * and open the first in the list.
	 *
	 * @param array $files Files of Order_Files::order_files().
	 */
	private static function print_chips( $files ) {
		$short = array(
			'_nashenski_receipt_file' => _x( 'Sale', 'the order document, short name in the orders list', 'nashenski-commerce' ),
			'_nashenski_refund_file'  => __( 'Refund', 'nashenski-commerce' ),
		);
		$chips = array();

		foreach ( $files as $file ) {
			$label = $short[ $file['meta'] ?? '' ] ?? $file['name'];

			$chips[ $label ] ??= array(
				'url'   => $file['file_url'],
				'count' => 0,
			);
			++$chips[ $label ]['count'];
		}

		if ( ! $chips ) {
			return;
		}

		echo '<span class="nashenski-docs__chips">';

		foreach ( $chips as $label => $chip ) {
			printf( '<a class="nashenski-docs__chip" href="%1$s" target="_blank">%2$s</a>', esc_url( $chip['url'] ), esc_html( $chip['count'] > 1 ? $label . ' ×' . $chip['count'] : $label ) );
		}

		echo '</span>';
	}
}
