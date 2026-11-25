<?php
/**
 * NRA audit file of a month (Ordinance N-18, Annex 38).
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting\Nra;

use Nashenski\Documents\Storage;
use Nashenski\Accounting\Month;
use Nashenski\Documents\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the month's paid and refunded orders, hands their data to XmlBuilder, saves the file and
 * checks it against the NRA schema. Orders are read as stored and never changed.
 */
class Audit_File {
	/**
	 * Payment type id => name, as order meta stores it.
	 *
	 * @var array
	 */
	public $gateways;

	/**
	 * Numbers of the orders left out for having no payment type, or null.
	 *
	 * @var array|null
	 */
	public $not_included_orders = null;

	/**
	 * Ids of the month's paid orders, oldest first.
	 *
	 * @var int[]
	 */
	public $completed_orders_ids = array();

	/**
	 * Ids of the orders refunded in the month, oldest refund first.
	 *
	 * @var int[]
	 */
	public $refunded_orders_ids = array();

	/**
	 * 'true' makes missing documents before the file is built.
	 *
	 * @var mixed
	 */
	public $generate_files;

	/**
	 * The month, YYYY-MM.
	 *
	 * @var string
	 */
	public $date;

	/**
	 * Not used; kept as a public name.
	 *
	 * @var mixed
	 */
	public $xml_shop;

	/**
	 * Not used; kept as a public name.
	 *
	 * @var mixed
	 */
	public $xml_orders;

	/**
	 * Picks the orders of the month.
	 *
	 * @param string $date           YYYY-MM; anything else is the current month.
	 * @param string $generate_files 'true' to make missing documents.
	 */
	public function __construct( $date, $generate_files ) {
		$this->date           = Month::of( $date );
		$this->generate_files = $generate_files;
		$this->gateways       = \Nashenski\Core\Lists::payment_kind_names();

		// The file reads the 16A document keys: no orders are picked while the data update runs.
		if ( \Nashenski\Upgrade\Upgrade::ready() ) {
			$this->pick_orders();
		}
	}

	/**
	 * The file: null when the month has no orders, else its link, totals and schema errors. While
	 * the data update runs, no file and the update's notice as the error.
	 *
	 * @return array|null
	 */
	public function write_xml() {
		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			return array(
				'file'                => '',
				'attachment_id'       => 0,
				'not_included_orders' => null,
				'totals'              => '',
				'errors'              => array( \Nashenski\Upgrade\Upgrade::blocked_notice() ),
			);
		}

		if ( ! $this->completed_orders_ids && ! $this->refunded_orders_ids ) {
			return null;
		}

		$data = array(
			'tax_rounding_mode' => wc_get_tax_rounding_mode(),
			'shop'              => array(
				'eik'        => (string) \Nashenski\Core\Settings::get( 'store', 'company_id' ),
				'nap_number' => (string) \Nashenski\Core\Settings::get( 'store', 'nra_shop_number' ),
				'domain'     => (string) \Nashenski\Core\Settings::get( 'store', 'domain' ),
				'year'       => substr( $this->date, 0, 4 ),
				'month'      => substr( $this->date, 5, 2 ),
			),
			'orders'            => $this->orders_data(),
			'refunded_orders'   => $this->refunds_data(),
		);

		$built = class_exists( 'XMLWriter' ) ? Xml_Writer::build( $data ) : array(
			'content' => '',
			'error'   => __( 'The PHP XMLWriter extension is required to create the NRA XML file.', 'nashenski-commerce' ),
		);

		if ( empty( $built['content'] ) ) {
			return array(
				'file'                => '',
				'attachment_id'       => 0,
				'not_included_orders' => $this->not_included_orders,
				'totals'              => '',
				'errors'              => $built['error'] ?? __( 'Building the NRA file failed.', 'nashenski-commerce' ),
			);
		}

		$id = Storage::save( uniqid( (string) wp_rand(), true ), 'xml', $built['content'] );

		if ( ! $id ) {
			return array(
				'file'          => '',
				'attachment_id' => 0,
				'errors'        => array( __( 'The file could not be saved.', 'nashenski-commerce' ) ),
			);
		}

		$sums = $built['totals'];

		return array(
			'file'                => Storage::export_url( $id ),
			'attachment_id'       => $id,
			'not_included_orders' => $this->not_included_orders,
			/* translators: 1: sales total, 2: their VAT, 3: refunded total (prices with currency) */
			'totals'              => sprintf( __( 'Sales %1$s, VAT %2$s, refunds %3$s', 'nashenski-commerce' ), wc_price( $sums['orders_total'] ), wc_price( $sums['orders_total_vat'] ), wc_price( $sums['returned_orders_total'] ) ),
			'errors'              => self::schema_errors( get_attached_file( $id ) ),
		);
	}

	/**
	 * Fills the two id lists. A refund also brings in its order when that order was paid this month.
	 */
	private function pick_orders() {
		$range = Month::range( $this->date );
		$paid  = array();
		$back  = array();

		// A sale paid this month stays in its file after a later refund (the refund goes in the refund's month).
		$this->each_order(
			array(
				'date_paid' => $range,
				'status'    => apply_filters( 'nashenski_export_nra_statuses', array( 'wc-completed', 'wc-processing', 'wc-refunded', 'wc-cancelled' ) ),
			),
			false,
			function ( $order ) use ( &$paid ) {
				if ( $order instanceof \WC_Order_Refund || Mode::out_of_nra( $order ) ) {
					return;
				}

				// COD gets date_paid at checkout, so a cancelled order is a sale only when a refund shows money came in.
				if ( 'cancelled' === $order->get_status() && ! $order->get_refunds() ) {
					return;
				}

				$paid[] = $order->get_id();
			}
		);

		$this->each_order(
			array(
				'type'         => 'shop_order_refund',
				'date_created' => $range,
				'status'       => apply_filters( 'nashenski_export_nra_refund_statuses', array( 'wc-completed', 'wc-refunded' ) ),
			),
			true,
			function ( $refund ) use ( &$paid, &$back ) {
				if ( ! $refund instanceof \WC_Order_Refund ) {
					return;
				}

				$order = $refund->get_parent_id() ? wc_get_order( $refund->get_parent_id() ) : $refund;

				if ( ! $order || Mode::out_of_nra( $order ) ) {
					return;
				}

				$back[]  = $order->get_id();
				$paid_on = $order instanceof \WC_Order ? $order->get_date_paid() : null;

				if ( $paid_on && wp_date( 'Y-m', $paid_on->getTimestamp() ) === $this->date ) {
					$paid[] = $order->get_id();
				}
			}
		);

		// Queries list newest first; the file lists oldest first.
		$this->completed_orders_ids = array_reverse( array_values( array_unique( $paid ) ) );
		$this->refunded_orders_ids  = array_reverse( array_values( array_unique( $back ) ) );
	}

	/**
	 * Runs $take on every order of a query. With a callback on the query's orders filter the whole
	 * result goes through it at once; otherwise the ids come in pages and the object cache is emptied
	 * after each.
	 *
	 * @param array    $query   wc_get_orders() arguments.
	 * @param bool     $refunds The refunds query (its own filter).
	 * @param callable $take    Gets each order or refund.
	 */
	private function each_order( array $query, $refunds, callable $take ) {
		$filtered = $refunds
			? \Nashenski\Compat\Hook_Bridge::heard( 'nashenski_export_nra_refunds' )
			: \Nashenski\Compat\Hook_Bridge::heard( 'nashenski_export_nra_orders' );

		if ( $filtered ) {
			$orders = wc_get_orders( $query + array( 'limit' => -1 ) );
			$orders = $refunds
				? apply_filters( 'nashenski_export_nra_refunds', $orders, $this )
				: apply_filters( 'nashenski_export_nra_orders', $orders, $this );

			foreach ( $orders as $order ) {
				$take( $order );
			}

			return;
		}

		$size = max( 1, (int) apply_filters( 'nashenski_export_nra_batch', 100, $this ) );
		$page = 0;

		do {
			++$page;

			$ids = wc_get_orders(
				$query + array(
					'limit'  => $size,
					'page'   => $page,
					'return' => 'ids',
				)
			);

			Month::load_each( $ids, $take );

			// A page at a time: the next one starts with an empty object cache.
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$full_page = count( $ids ) === $size;
		} while ( $full_page );
	}

	/**
	 * Data of the paid orders that go in the file.
	 *
	 * @return array[]
	 */
	private function orders_data() {
		$rows = array();

		Month::load_each(
			$this->completed_orders_ids,
			function ( $woo ) use ( &$rows ) {
				$order = new Sale( $woo, $this->generate_files );

				// Documents made just now may have moved the order out of the file.
				if ( Mode::out_of_nra( $order->wc_order ) ) {
					return;
				}

				if ( empty( $order->payment_kind ) ) {
					$this->not_included_orders[] = $order->order_id_to_show;
					return;
				}

				$data = $order->to_row();

				if ( $data['items'] ) {
					$rows[] = $data;
				}
			}
		);

		return $rows;
	}

	/**
	 * Data of the refunded orders (a refund loaded on its own has no refunds and is passed over).
	 *
	 * @return array[]
	 */
	private function refunds_data() {
		$rows = array();

		Month::load_each(
			$this->refunded_orders_ids,
			function ( $woo ) use ( &$rows ) {
				if ( method_exists( $woo, 'get_refunds' ) ) {
					$rows[] = ( new Refund( $woo, $this->date ) )->to_row();
				}
			}
		);

		return $rows;
	}

	/**
	 * The NRA schema's error messages for a saved file, or null when it is valid.
	 *
	 * @param string|false $path File.
	 * @return string[]|null
	 */
	private static function schema_errors( $path ) {
		$own_errors = libxml_use_internal_errors( true );
		$document   = new \DOMDocument();
		$valid      = $path && $document->load( $path ) && $document->schemaValidate( __DIR__ . '/dex-audit-schema.xml' );
		$messages   = $valid ? null : wp_list_pluck( libxml_get_errors(), 'message' );

		libxml_clear_errors();
		libxml_use_internal_errors( $own_errors );

		return $messages;
	}
}
