<?php
/**
 * Shipping numbers of the plugin's couriers: the tiles above the orders list (with a filter per tile)
 * and the rows of the Couriers report in WooCommerce > Analytics.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Order;
use Nashenski\Courier\Automation;
use Nashenski\Courier\Waybills;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Reads each courier order of a period once and sorts it into a shipment state.
 */
class Shipping_Stats {

	/**
	 * Query argument of the orders list that keeps only the orders of one tile.
	 */
	const FILTER_ARG = 'nashenski_shipping';

	/**
	 * Cached tiles of the orders list, for five minutes; cleared when a label is made in wp-admin.
	 */
	const CACHE_KEY = 'nashenski_shipping_tiles';

	/**
	 * The same for FluentCart's orders, which have their own ids.
	 */
	const FLUENT_CACHE_KEY = self::CACHE_KEY . '_fluent';

	/**
	 * Days the orders list tiles look back.
	 */
	const DAYS = 30;

	/**
	 * Orders read per wc_get_orders() call.
	 */
	const BATCH = 200;

	/**
	 * Order statuses that never count: unpaid, failed, cancelled or not a real order yet.
	 */
	const SKIPPED_STATUSES = array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft', 'trash', 'auto-draft', 'draft' );

	/**
	 * FluentCart's order statuses that never count (its Status): cancelled, failed, a renewal invoice not paid yet (pending), a draft.
	 */
	const FLUENT_SKIPPED_STATUSES = array( 'canceled', 'failed', 'pending', 'draft' );

	/**
	 * Hooks of the orders list (HPOS and the older posts screen).
	 */
	public function __construct() {
		add_filter( 'views_woocommerce_page_wc-orders', array( __CLASS__, 'print_tiles' ), 5 );
		add_filter( 'views_edit-shop_order', array( __CLASS__, 'print_tiles' ), 5 );
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', array( __CLASS__, 'filter_hpos_list' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_posts_list' ) );
		// Only a label the owner makes; checkouts, auto labels, status changes and the tracking job
		// wait for the five minutes, or a busy shop would read 30 days of orders on almost every list view.
		if ( is_admin() ) {
			add_action( 'nashenski_waybill_created', array( __CLASS__, 'forget' ) );
		}
	}

	/**
	 * Clears the cached tiles.
	 */
	public static function forget() {
		delete_transient( self::CACHE_KEY );
		delete_transient( self::FLUENT_CACHE_KEY );
	}

	/**
	 * The shipment state of one courier order row.
	 *
	 * @param array $row Keys: status (with "wc-"), saved (whether a waybill is saved), state ("delivered", "returned" or "").
	 * @return string to_make, on_way, delivered, back, or "" (shipped another way or nothing to do).
	 */
	public static function classify( $row ) {
		$state = (string) ( $row['state'] ?? '' );
		if ( 'delivered' === $state ) {
			return 'delivered';
		}
		if ( 'returned' === $state ) {
			return 'back';
		}
		if ( ! empty( $row['saved'] ) ) {
			// A completed order is done: without courier tracking nothing marks it delivered, so it would stay "on the way" for 30 days.
			return 'wc-completed' === ( $row['status'] ?? '' ) ? 'delivered' : 'on_way';
		}

		return in_array( $row['status'] ?? '', array( 'wc-processing', 'wc-on-hold' ), true ) ? 'to_make' : '';
	}

	/**
	 * Totals per shipment state and per courier for a list of rows.
	 *
	 * @param array[] $rows Rows from rows(), each with order_id, status, payment, total, cost, method, state, saved.
	 * @return array { states: { state: { count, ids[], cod } }, couriers: { method: { orders, waybills, delivered, back, cod, cost } } }
	 */
	public static function summarize( $rows ) {
		$states   = array();
		$couriers = array();
		foreach ( array( 'to_make', 'on_way', 'delivered', 'back' ) as $state ) {
			$states[ $state ] = array(
				'count'   => 0,
				'ids'     => array(),
				'cod'     => 0.0,
				'cod_ids' => array(),
			);
		}
		foreach ( $rows as $row ) {
			$state  = self::classify( $row );
			$method = (string) $row['method'];
			$cod    = 'cod' === ( $row['payment'] ?? '' ) ? (float) $row['total'] : 0.0;
			if ( ! isset( $couriers[ $method ] ) ) {
				$couriers[ $method ] = array_fill_keys( array( 'orders', 'waybills', 'delivered', 'back', 'cod', 'cost' ), 0 );
			}
			++$couriers[ $method ]['orders'];
			$couriers[ $method ]['cost'] += (float) ( $row['cost'] ?? 0 );
			$couriers[ $method ]['cod']  += $cod;
			if ( ! empty( $row['saved'] ) || in_array( $state, array( 'delivered', 'back' ), true ) ) {
				++$couriers[ $method ]['waybills'];
			}
			if ( 'delivered' === $state ) {
				++$couriers[ $method ]['delivered'];
			} elseif ( 'back' === $state ) {
				++$couriers[ $method ]['back'];
			}
			if ( '' === $state ) {
				continue;
			}
			++$states[ $state ]['count'];
			$states[ $state ]['ids'][] = (int) $row['order_id'];
			if ( 'cod' === ( $row['payment'] ?? '' ) ) {
				$states[ $state ]['cod']      += $cod;
				$states[ $state ]['cod_ids'][] = (int) $row['order_id'];
			}
		}

		return array(
			'states'   => $states,
			'couriers' => $couriers,
		);
	}

	/**
	 * Every order of the period that ships with one of the plugin's couriers, one row per order and
	 * courier. Read through wc_get_orders() in pages, so HPOS and the posts tables both work.
	 *
	 * @param string      $since    GMT date "Y-m-d H:i:s", inclusive.
	 * @param string|null $until    GMT date, exclusive; null for now.
	 * @param string[]    $skipped  Order statuses (with "wc-") left out.
	 * @return array[]
	 */
	public static function rows( $since, $until = null, $skipped = self::SKIPPED_STATUSES ) {
		$until    = $until ? $until : gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$statuses = array_values( array_diff( array_keys( wc_get_order_statuses() ), $skipped ) );
		$rows     = array();
		if ( ! $statuses ) {
			return $rows;
		}
		// shortcut: loads every order of the period in pages (the list tiles and the report keep the result 5 minutes); if very large shops find it slow, a grouped read needs a direct query the WordPress.org matrix does not allow.
		for ( $page = 1; ; $page++ ) {
			// A page at a time: the next one starts with an empty object cache, so memory stays flat.
			if ( $page > 1 && function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => $statuses,
					'date_created' => strtotime( $since . ' UTC' ) . '...' . ( strtotime( $until . ' UTC' ) - 1 ),
					'limit'        => self::BATCH,
					'page'         => $page,
					'orderby'      => 'ID',
					'order'        => 'ASC',
				)
			);
			foreach ( $orders as $order ) {
				array_push( $rows, ...self::order_rows( $order ) );
			}
			if ( count( $orders ) < self::BATCH ) {
				return $rows;
			}
		}
	}

	/**
	 * The rows of one order: one per courier it ships with (the highest cost when a courier has two lines).
	 *
	 * @param \WC_Order $order Order.
	 * @return array[]
	 */
	public static function order_rows( $order ) {
		$rows  = array();
		$saved = 0;
		foreach ( array_unique( Waybills::SAVED_LABEL_META ) as $key ) {
			// The saved label is an array; truthy as in Waybills::saved_label().
			$saved = $order->get_meta( $key ) ? 1 : $saved;
		}
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$method = (string) $line->get_method_id();
			if ( ! isset( Waybills::SAVED_LABEL_META[ $method ] ) ) {
				continue;
			}
			$cost            = (float) $line->get_total();
			$rows[ $method ] = array(
				'order_id' => $order->get_id(),
				'status'   => 'wc-' . $order->get_status(),
				'payment'  => $order->get_payment_method(),
				'total'    => $order->get_total(),
				'method'   => $method,
				'cost'     => isset( $rows[ $method ] ) ? max( $rows[ $method ]['cost'], $cost ) : $cost,
				'state'    => (string) $order->get_meta( Automation::STATE_META ),
				'saved'    => $saved,
			);
		}

		return array_values( $rows );
	}

	/**
	 * Keeps a FluentCart order query to the orders that ship with one of the plugin's carriers (nashenski_econt and so on),
	 * or with one of $carriers; with $exclude to all other orders, those with no config included. The config column is json: MariaDB keeps the compact
	 * text FluentCart writes, MySQL reads it back with a space after the colon, so both spellings match. "_" is escaped
	 * because LIKE reads it as any one character.
	 *
	 * @param object   $query    FluentCart's order query, or a group of it.
	 * @param string[] $carriers Carrier ids of a fixed list; empty for all of ours.
	 * @param bool     $exclude  The order must ship with none of them.
	 * @return object The query.
	 */
	public static function where_fluent_carrier( $query, array $carriers = array(), $exclude = false ) {
		$likes = array();

		foreach ( $carriers ? array_map( fn( $carrier ) => $carrier . '"', $carriers ) : array( 'nashenski_' ) as $value ) {
			foreach ( array( '', ' ' ) as $space ) {
				$likes[] = '%"shipping_carrier":' . $space . '"' . str_replace( '_', '\_', $value ) . '%';
			}
		}

		return $query->where(
			function ( $group ) use ( $likes, $exclude ) {
				if ( $exclude ) {
					// A NULL config is no carrier of ours, but NOT LIKE on NULL is never true.
					$group->whereNull( 'config' )->orWhere(
						function ( $none ) use ( $likes ) {
							foreach ( $likes as $like ) {
								$none->where( 'config', 'not like', $like );
							}
						}
					);

					return;
				}

				foreach ( $likes as $at => $like ) {
					$group->{ $at ? 'orWhere' : 'where' }( 'config', 'like', $like );
				}
			}
		);
	}

	/**
	 * The rows of rows() for FluentCart's orders of the period that ship with one of the plugin's carriers (config.shipping_carrier),
	 * read in pages by id. order_id is FluentCart's own number, so the ids never meet WooCommerce's. FluentCart makes every
	 * checkout order on-hold with the payment pending and moves it to processing when it is paid, so an order whose payment is
	 * pending or failed counts only when it is cash on delivery (the offline payment).
	 *
	 * @param string      $since GMT date "Y-m-d H:i:s", inclusive.
	 * @param string|null $until GMT date, exclusive; null for no end (the tiles).
	 * @return array[]
	 */
	public static function fluent_rows( $since, $until = null ) {
		$rows     = array();
		$after    = 0;
		$currency = strtoupper( (string) Helper::shopConfig( 'currency' ) );
		// shortcut: each order is read whole (its meta and lines), as the list tiles keep the result 5 minutes; a shop with thousands of courier orders a month may want a grouped read.
		do {
			$models = self::where_fluent_carrier( Order::query() )
				->where( 'created_at', '>=', $since )
				->where( 'created_at', '<', $until ?? '9999-12-31 23:59:59' )
				->whereNotIn( 'status', self::FLUENT_SKIPPED_STATUSES )
				->where(
					function ( $paid ) {
						$paid->whereNotIn( 'payment_status', array( 'pending', 'failed' ) )->orWhere( 'payment_method', 'offline_payment' );
					}
				)
				->where( 'id', '>', $after )
				->orderBy( 'id', 'ASC' )
				->limit( self::BATCH )
				->get();

			foreach ( $models as $model ) {
				$order = new Fluent_Order( $model );

				foreach ( self::order_rows( $order ) as $row ) {
					// Cash on delivery is the stored method, paid or not (get_payment_method() says cod only while unpaid, for the waybill);
					// each order is in its own currency, so its cash and delivery count only in the shop's.
					$own            = strtoupper( $order->get_currency() ) === $currency;
					$row['payment'] = 'offline_payment' === $model->payment_method ? ( $own ? 'cod' : 'offline_payment' ) : $row['payment'];
					$row['cost']    = $own ? $row['cost'] : 0.0;
					$rows[]         = array( 'order_id' => (int) $model->id ) + $row;
				}
				$after = (int) $model->id;
			}

			$more = count( $models ) === self::BATCH;
		} while ( $more );

		return $rows;
	}

	/**
	 * The orders list tiles of the last DAYS days, cached for five minutes.
	 *
	 * @return array Same shape as summarize().
	 */
	public static function list_summary() {
		return self::cached( self::CACHE_KEY, false );
	}

	/**
	 * The same tiles for FluentCart's orders.
	 *
	 * @return array Same shape as summarize().
	 */
	public static function fluent_summary() {
		return self::cached( self::FLUENT_CACHE_KEY, true );
	}

	/**
	 * A summary of the last DAYS days kept in a transient for five minutes.
	 *
	 * @param string $key     Transient.
	 * @param bool   $fluent  FluentCart's orders instead of WooCommerce's.
	 * @return array
	 */
	private static function cached( $key, $fluent ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$since   = gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
		$summary = self::summarize( $fluent ? self::fluent_rows( $since ) : self::rows( $since ) );
		set_transient( $key, $summary, 5 * MINUTE_IN_SECONDS );

		return $summary;
	}

	/**
	 * Whether the shop uses at least one of the plugin's couriers.
	 *
	 * @return bool
	 */
	private static function couriers_on() {
		foreach ( array( 'econt', 'speedy', 'boxnow', 'pigeon' ) as $slug ) {
			if ( 'yes' === \Nashenski\Core\Settings::get( 'modules', $slug ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The tile the list is filtered by, or "".
	 *
	 * @return string
	 */
	private static function current_filter() {
		$value = '';
		if ( isset( $_GET['_nashenski_tile'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_tile'] ) ), self::FILTER_ARG ) ) {
			$value = isset( $_GET[ self::FILTER_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER_ARG ] ) ) : '';
		}

		return in_array( $value, array( 'to_make', 'on_way', 'back', 'cod' ), true ) ? $value : '';
	}

	/**
	 * Prints the tiles right above the status links of the orders list; the views pass through.
	 *
	 * @param array $views Status links.
	 * @return array
	 */
	public static function print_tiles( $views ) {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! self::couriers_on() ) {
			return $views;
		}
		$summary = self::list_summary()['states'];

		self::print_tile_row( $summary, wp_strip_all_tags( wc_price( $summary['on_way']['cod'] ) ), remove_query_arg( array( self::FILTER_ARG, '_nashenski_tile', 'paged' ) ) );

		return $views;
	}

	/**
	 * Prints the tiles of FluentCart's courier orders, each a link to the Waybills screen kept to that tile; the caller checks the right to see orders.
	 *
	 * @param string $base Address the tile links start from, without the tile arguments.
	 */
	public static function print_fluent_tiles( $base ) {
		$summary = self::fluent_summary()['states'];

		self::print_tile_row( $summary, Shop::price( $summary['on_way']['cod'], (string) Helper::shopConfig( 'currency' ) ), $base );
	}

	/**
	 * Prints the four tiles; the one the address names is marked and links back to the unfiltered list.
	 *
	 * @param array  $summary The 'states' of summarize().
	 * @param string $cash    The cash on delivery amount as plain text.
	 * @param string $base    Address the tile links start from, without the tile arguments.
	 */
	private static function print_tile_row( $summary, $cash, $base ) {
		$current = self::current_filter();
		$cod_ids = $summary['on_way']['cod_ids'];
		$tiles   = array(
			'to_make' => array( __( 'Waybill to make', 'nashenski-commerce' ), number_format_i18n( $summary['to_make']['count'] ), __( 'Processing or on hold', 'nashenski-commerce' ), $summary['to_make']['count'] ? 'needs' : '' ),
			'on_way'  => array( __( 'On the way', 'nashenski-commerce' ), number_format_i18n( $summary['on_way']['count'] ), __( 'Waybill made, not delivered yet', 'nashenski-commerce' ), '' ),
			'back'    => array( __( 'Coming back', 'nashenski-commerce' ), number_format_i18n( $summary['back']['count'] ), __( 'Refused or returned', 'nashenski-commerce' ), $summary['back']['count'] ? 'bad' : '' ),
			'cod'     => array(
				__( 'Cash on delivery out', 'nashenski-commerce' ),
				$cash,
				/* translators: %s: number of parcels. */
				sprintf( _n( 'In %s parcel on the way', 'In %s parcels on the way', count( $cod_ids ), 'nashenski-commerce' ), number_format_i18n( count( $cod_ids ) ) ),
				'',
			),
		);

		echo '<div class="nashenski-tiles" role="navigation" aria-label="' . esc_attr__( 'Shipping in the last 30 days', 'nashenski-commerce' ) . '">';
		foreach ( $tiles as $key => $tile ) {
			$url   = $current === $key ? $base : add_query_arg(
				array(
					self::FILTER_ARG  => $key,
					'_nashenski_tile' => wp_create_nonce( self::FILTER_ARG ),
				),
				$base
			);
			$class = 'nashenski-tile' . ( $tile[3] ? ' nashenski-tile--' . $tile[3] : '' ) . ( $current === $key ? ' is-current' : '' );
			printf(
				'<a class="%1$s" href="%2$s"%3$s><span class="nashenski-tile__label">%4$s</span><span class="nashenski-tile__number">%5$s</span><span class="nashenski-tile__note">%6$s</span></a>',
				esc_attr( $class ),
				esc_url( $url ),
				$current === $key ? ' aria-current="true"' : '',
				esc_html( $tile[0] ),
				esc_html( $tile[1] ),
				esc_html( $tile[2] )
			);
		}
		echo '</div>';
	}

	/**
	 * The order ids of the current tile, or null when the list is not filtered.
	 *
	 * @return int[]|null
	 */
	private static function filtered_ids() {
		if ( '' === self::current_filter() || ! current_user_can( 'edit_shop_orders' ) ) {
			return null;
		}

		return self::tile_ids( self::list_summary()['states'] );
	}

	/**
	 * The FluentCart order ids of the current tile, or null when the Waybills screen is not filtered; the caller checks the right to see orders.
	 *
	 * @return int[]|null
	 */
	public static function fluent_filtered_ids() {
		return '' === self::current_filter() ? null : self::tile_ids( self::fluent_summary()['states'] );
	}

	/**
	 * The ids a tile holds.
	 *
	 * @param array $states The 'states' of summarize().
	 * @return int[]
	 */
	private static function tile_ids( $states ) {
		$current = self::current_filter();
		$ids     = 'cod' === $current ? $states['on_way']['cod_ids'] : $states[ $current ]['ids'];

		// An empty list would mean "every order" to the query, so it gets an id that never exists.
		return $ids ? $ids : array( 0 );
	}

	/**
	 * HPOS orders list: keep the orders of the current tile.
	 *
	 * @param array $args wc_get_orders() arguments.
	 * @return array
	 */
	public static function filter_hpos_list( $args ) {
		$ids = self::filtered_ids();
		if ( null !== $ids ) {
			$args['id'] = $ids;
		}

		return $args;
	}

	/**
	 * Posts orders list (HPOS off): keep the orders of the current tile.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_posts_list( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() || 'shop_order' !== $query->get( 'post_type' ) ) {
			return;
		}
		$ids = self::filtered_ids();
		if ( null !== $ids ) {
			$query->set( 'post__in', $ids );
		}
	}
}
