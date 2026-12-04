<?php
/**
 * Document number allocation.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Nashenski\Store\Orders;
use Nashenski\Store\Shops;
use Nashenski\Upgrade\Upgrade;

defined( 'ABSPATH' ) || exit;

/** Serialize all issuers, including shared order/refund and manually typed numbers. */
class Numbering {
	/**
	 * Whether this request holds the numbering lock.
	 *
	 * @var bool
	 */
	private static $issuing = false;

	/** Cache group for reads inside one locked section; see forget(). */
	const CACHE_GROUP = 'nashenski_numbers';

	/**
	 * Cache key salt of the current locked section.
	 *
	 * @var string
	 */
	private static $token = '';

	/**
	 * Reads are cached only for the current locked section: every lock, write and save changes
	 * the token, so no read is ever served from before them, and the token never repeats across
	 * requests even if a persistent object cache ignores the non-persistent group.
	 */
	private static function forget() {
		self::$token = wp_generate_uuid4();
	}

	/**
	 * Cache key of a read in the current locked section.
	 *
	 * @param string $query Read name.
	 * @param array  $args  Read arguments.
	 * @return string
	 */
	private static function key( $query, $args ) {
		return md5( self::$token . $query . wp_json_encode( $args ) );
	}

	/**
	 * Run the callback while holding the numbering lock.
	 *
	 * @param callable $callback Code to run.
	 * @return mixed
	 * @throws \RuntimeException When the lock cannot be taken.
	 */
	private static function locked( $callback ) {
		global $wpdb;
		$lock = 'nashenski_numbers_' . md5( DB_NAME . ':' . $wpdb->options );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for a named lock, and its result must never be cached.
		if ( self::$issuing || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			throw new \RuntimeException( 'Could not lock document numbering. Please retry.' );
		}
		self::$issuing = true;
		wp_cache_add_non_persistent_groups( self::CACHE_GROUP );
		self::forget();
		try {
			self::not_updating( true );
			return $callback();
		} finally {
			self::$issuing = false;
			self::forget();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for a named lock, and releasing it cannot be cached.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * The option of a sequence's counter: next_invoice_number is nashenski_counter_invoice,
	 * next_invoice_separate_number is nashenski_counter_receipt.
	 *
	 * @param string $name Sequence (its 0.21 setting name).
	 * @return string
	 */
	private static function counter( $name ) {
		return 'next_invoice_separate_number' === $name ? 'nashenski_counter_receipt' : 'nashenski_counter_invoice';
	}

	/**
	 * A numbering setting, read from the database.
	 *
	 * @param string $name Setting name.
	 * @return string|null
	 * @throws \RuntimeException When the read fails.
	 */
	private static function option( $name ) {
		global $wpdb;
		$args = array( $wpdb->options, self::counter( $name ) );
		$key  = self::key( 'option', $args );
		$hit  = wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $hit ) ) {
			return $hit[0];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- get_option() can still hold a value cached before the lock was taken; the counter must be read from the database.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $args[0], $args[1] ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read document numbering.' );
		}
		wp_cache_set( $key, array( $value ), self::CACHE_GROUP, MINUTE_IN_SECONDS );
		return $value;
	}

	/**
	 * Save the next number of a sequence.
	 *
	 * @param string $name Setting name.
	 * @param int    $next Next number.
	 * @throws \RuntimeException When the write fails.
	 */
	private static function advance( $name, $next ) {
		global $wpdb;
		$key   = self::counter( $name );
		$value = str_pad( $next, 10, '0', STR_PAD_LEFT );
		self::forget();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- update_option() cannot do an atomic upsert of the counter.
		if ( false === $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = %s",
				$wpdb->options,
				$key,
				$value,
				$value
			)
		) ) {
			throw new \RuntimeException( 'Could not reserve document number.' );
		}
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Order meta table, its order id column and its row id column.
	 *
	 * @return array
	 */
	public static function storage() {
		global $wpdb;
		return OrderUtil::custom_orders_table_usage_is_enabled()
			? array( $wpdb->prefix . 'wc_orders_meta', 'order_id', 'id' )
			: array( $wpdb->postmeta, 'post_id', 'meta_id' );
	}

	/**
	 * FluentCart's order meta table: table, order id column, row id column.
	 *
	 * @return array
	 */
	private static function fluent_storage() {
		global $wpdb;
		return array( $wpdb->prefix . 'fct_order_meta', 'order_id', 'id' );
	}

	/**
	 * The meta tables that hold numbers: WooCommerce's with WooCommerce, FluentCart's with FluentCart.
	 * One sequence runs across both shops, so a number is free only when neither has it.
	 *
	 * @return array[] Each table, order id column, whether it is FluentCart's.
	 */
	private static function tables() {
		$tables = array();

		if ( ! Shops::fluent_only() ) { // WooCommerce, or a test or tool without either shop loaded.
			list( $table, $column ) = self::storage();
			$tables[]               = array( $table, $column, false );
		}

		if ( Shops::has_fluent() ) {
			list( $table, $column ) = self::fluent_storage();
			$tables[]               = array( $table, $column, true );
		}

		return $tables;
	}

	/**
	 * The saved number row of an order, or an empty row.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $meta  Meta key.
	 * @return object
	 * @throws \RuntimeException When the read fails.
	 */
	private static function saved( $order, $meta ) {
		global $wpdb;
		// A FluentCart order or refund: its row in fct_order_meta (a refund's under {key}:{transaction}).
		if ( Orders::is_fluent( $order ) ) {
			list( $table, $column, $id ) = self::fluent_storage();
			$owner                       = $order->meta_owner();
			$meta                        = $order->stored_key( $meta );
		} else {
			list( $table, $column, $id ) = self::storage();
			$owner                       = $order->get_id();
		}

		$args = array( $id, $table, $column, $owner, $meta, $id );
		$key  = self::key( 'saved', $args );
		$rows = wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- reads the stored meta rows with their meta_id, past the HPOS metadata cache; no WordPress API returns them.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS meta_id, meta_value FROM %i WHERE %i = %d AND meta_key = %s ORDER BY %i', $args[0], $args[1], $args[2], $args[3], $args[4], $args[5] ) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( 'Could not read saved document number.' );
			}
			wp_cache_set( $key, $rows, self::CACHE_GROUP, MINUTE_IN_SECONDS );
		}
		if ( $rows ) {
			return $rows[0];
		}
		$empty             = new \stdClass();
		$empty->meta_id    = 0;
		$empty->meta_value = '';
		return $empty;
	}

	/**
	 * Put the number on the order object, tied to its database row.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $meta   Meta key.
	 * @param string    $number Number.
	 * @param object    $row    Saved row.
	 * @param bool      $clean  Mark the meta as saved.
	 */
	private static function sync( $order, $meta, $number, $row, $clean = false ) {
		$order->update_meta_data( $meta, $number );
		// FluentCart writes meta by key (updateMeta() finds the row itself), so there is no row id to keep.
		if ( Orders::is_fluent( $order ) ) {
			return;
		}
		// A stale order may not know the row inserted by another request. Keep its ID
		// so a later WooCommerce save updates that row rather than inserting a duplicate.
		foreach ( $order->get_meta_data() as $item ) {
			if ( $item->key === $meta ) {
				$item->id = (int) $row->meta_id;
				if ( $clean ) {
					$item->apply_changes();
				}
			}
		}
	}

	/**
	 * Meta keys that share a sequence.
	 *
	 * @param string $option Sequence setting.
	 * @return array
	 */
	private static function keys( $option ) {
		if ( 'next_invoice_separate_number' === $option ) {
			return array( '_nashenski_invoice_number' );
		}
		$keys = array( '_nashenski_receipt_number', '_nashenski_refund_number' );
		if ( ! self::option( 'next_invoice_separate_number' ) ) {
			$keys[] = '_nashenski_invoice_number';
		}
		return $keys;
	}

	/**
	 * The meta keys as exactly three values (the first one repeated), for the three placeholders of the queries.
	 *
	 * @param array $keys One to three meta keys.
	 * @return array
	 */
	private static function padded( $keys ) {
		return array_pad( array_values( $keys ), 3, reset( $keys ) );
	}

	/**
	 * The record that holds the number under the keys, from the table of a shop (cached for a minute).
	 *
	 * @param bool  $fluent FluentCart's table, else WooCommerce's.
	 * @param array $args   The values of the placeholders, in order.
	 * @return string|null
	 * @throws \RuntimeException When the read fails.
	 */
	private static function read_used( $fluent, $args ) {
		global $wpdb;
		$key = self::key( 'used', $args );
		$hit = wp_cache_get( $key, self::CACHE_GROUP );

		if ( is_array( $hit ) ) {
			return $hit[0];
		}

		if ( $fluent ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- one lookup of a number across all orders under the lock; wc_get_orders() cannot compare meta as a number.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE ( meta_key IN (%s, %s, %s) OR meta_key LIKE %s ) AND CAST(meta_value AS UNSIGNED) = %d AND NOT ( %i = %d AND meta_key LIKE %s AND meta_key NOT LIKE %s ) LIMIT 1', $args[0], $args[1], $args[2], $args[3], $args[4], $args[5], $args[6], $args[7], $args[8], $args[9], $args[10] ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- one lookup of a number across all orders under the lock; wc_get_orders() cannot compare meta as a number.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE meta_key IN (%s, %s, %s) AND CAST(meta_value AS UNSIGNED) = %d AND %i <> %d LIMIT 1', $args[0], $args[1], $args[2], $args[3], $args[4], $args[5], $args[6], $args[7] ) );
		}

		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read document numbering.' );
		}

		wp_cache_set( $key, array( $value ), self::CACHE_GROUP, MINUTE_IN_SECONDS );

		return $value;
	}

	/**
	 * The highest number under the keys, from the table of a shop (cached for a minute).
	 *
	 * @param bool  $fluent FluentCart's table, else WooCommerce's.
	 * @param array $args   The values of the placeholders, in order.
	 * @return string|null
	 * @throws \RuntimeException When the read fails.
	 */
	private static function read_highest( $fluent, $args ) {
		global $wpdb;
		$key = self::key( 'highest', $args );
		$hit = wp_cache_get( $key, self::CACHE_GROUP );

		if ( is_array( $hit ) ) {
			return $hit[0];
		}

		if ( $fluent ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the highest number across all orders under the lock; no WordPress API returns an aggregate of meta values.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM %i WHERE meta_key IN (%s, %s, %s) OR meta_key LIKE %s', $args[0], $args[1], $args[2], $args[3], $args[4] ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the highest number across all orders under the lock; no WordPress API returns an aggregate of meta values.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM %i WHERE meta_key IN (%s, %s, %s)', $args[0], $args[1], $args[2], $args[3] ) );
		}

		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read document numbering.' );
		}

		wp_cache_set( $key, array( $value ), self::CACHE_GROUP, MINUTE_IN_SECONDS );

		return $value;
	}

	/**
	 * Id of an order that already uses the number in the sequence, or null.
	 *
	 * @param int    $number Number.
	 * @param string $option Sequence setting.
	 * @param int    $except Order id to leave out.
	 * @return string|null
	 * @throws \RuntimeException When the read fails.
	 */
	private static function used( $number, $option, $except = 0 ) {
		$keys  = self::padded( self::keys( $option ) );
		$value = null;

		foreach ( self::tables() as list( $table, $column, $fluent ) ) {
			if ( ! $fluent ) {
				// A FluentCart record's id reads as 0 here: no WooCommerce order is left out.
				$args = array_merge( array( $column, $table ), $keys, array( $number, $column, is_int( $except ) || ctype_digit( (string) $except ) ? (int) $except : 0 ) );
			} else {
				list( $refunds, $skip_order, $skip_like, $skip_unlike ) = self::fluent_except( $keys, $except );

				$args = array_merge( array( $column, $table ), $keys, array( $refunds, $number, $column, $skip_order, $skip_like, $skip_unlike ) );
			}

			$value = self::read_used( $fluent, $args );

			if ( null !== $value ) {
				return $fluent ? Orders::PREFIX . $value : $value;
			}
		}

		return $value;
	}

	/**
	 * The FluentCart part of a used() check: the LIKE of the refund keys of the sequence, and which rows
	 * belong to the record left out (its order id and a LIKE of its keys: an order's have no ":", a refund's
	 * end in ":{transaction}").
	 *
	 * @param array      $keys   Meta keys of the sequence.
	 * @param int|string $except Id of the record left out: fc-{id}, fc-{id}-r{transaction}, or another.
	 * @return array LIKE of refund keys ('' when the sequence has none), order id to skip (0 none), and the
	 *               LIKE and NOT LIKE that pick that record's keys.
	 */
	private static function fluent_except( $keys, $except ) {
		global $wpdb;
		$refunds = in_array( '_nashenski_refund_number', $keys, true ) ? $wpdb->esc_like( '_nashenski_refund_number:' ) . '%' : '';

		if ( ! preg_match( '/^fc-([1-9][0-9]*)(?:-r([1-9][0-9]*))?$/', (string) $except, $match ) ) {
			return array( $refunds, 0, '', '' );
		}

		// A refund's keys end in :{transaction}; an order's have no ":" at all.
		return isset( $match[2] )
			? array( $refunds, (int) $match[1], '%' . $wpdb->esc_like( ':' . $match[2] ), '' )
			: array( $refunds, (int) $match[1], '%', '%:%' );
	}

	/**
	 * Highest number saved under the meta keys.
	 *
	 * @param array $keys Meta keys.
	 * @return string|null
	 * @throws \RuntimeException When the read fails.
	 */
	private static function highest( $keys ) {
		$keys    = self::padded( $keys );
		$highest = null;

		foreach ( self::tables() as list( $table, $column, $fluent ) ) {
			if ( $fluent ) {
				list( $refunds ) = self::fluent_except( $keys, 0 );

				$args = array_merge( array( $table ), $keys, array( $refunds ) );
			} else {
				$args = array_merge( array( $table ), $keys );
			}

			$value = self::read_highest( $fluent, $args );

			if ( null !== $value && ( null === $highest || (int) $value > (int) $highest ) ) {
				$highest = $value;
			}
		}

		return $highest;
	}

	/**
	 * Save the number on the order and check it was written.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $meta   Meta key.
	 * @param int       $number Number.
	 * @param object    $row    Saved row.
	 * @throws \RuntimeException When the number was not saved.
	 * @throws \Throwable When the order save fails.
	 */
	private static function persist( $order, $meta, $number, $row ) {
		$padded = str_pad( $number, 10, '0', STR_PAD_LEFT );
		self::sync( $order, $meta, $padded, $row );
		try {
			$stored = $order->save();
			self::forget(); // The save wrote to the meta table; read it back from there.
			if ( ! $stored || (string) self::saved( $order, $meta )->meta_value !== $padded ) {
				throw new \RuntimeException( 'Could not save document number.' );
			}
		} catch ( \Throwable $error ) {
			// Do not leave a failed assignment queued for a later, unlocked order save.
			if ( Orders::is_fluent( $order ) ) {
				$order->discard( $meta );
				throw $error;
			}
			foreach ( $order->get_meta_data() as $item ) {
				if ( $item->key === $meta ) {
					if ( ! $item->id ) {
						$item->value = null;
					}
					$item->apply_changes();
				}
			}
			throw $error;
		}
	}

	/**
	 * No numbers while another plugin gives out the same ones (Import_Sources::n18_paused()).
	 *
	 * @throws \RuntimeException While numbering is paused.
	 */
	private static function not_paused() {
		if ( class_exists( \Nashenski\Settings\Import_Sources::class ) && \Nashenski\Settings\Import_Sources::n18_paused() ) {
			throw new \RuntimeException( esc_html( \Nashenski\Settings\Import_Sources::paused_reason() ) );
		}
	}

	/**
	 * No numbers while the data update copies the stored numbers to their 16A keys: the sequence
	 * reads only the new keys, so it could hand out a number an order still holds under the old one.
	 *
	 * @param bool $fresh Read the schema from the database (under the lock: a rollback may have started).
	 * @throws \RuntimeException While the update runs (the message is Upgrade::blocked_notice()).
	 */
	private static function not_updating( $fresh = false ) {
		if ( ! Upgrade::ready( $fresh ) ) {
			throw new \RuntimeException( esc_html( Upgrade::blocked_notice() ) );
		}
	}

	/**
	 * Continue the sequences after numbers another plugin gave out: under the numbering lock, each
	 * counter lower than the highest number moves to the number after it.
	 *
	 * @param callable $highest Returns sequence setting => highest number used elsewhere; called under the lock.
	 * @return int Counters moved.
	 */
	public static function continue_after( $highest ) {
		return self::locked(
			function () use ( $highest ) {
				$moved = 0;
				foreach ( $highest() as $option => $number ) {
					if ( (int) $number && (int) $number + 1 > (int) self::option( $option ) ) {
						self::advance( $option, (int) $number + 1 );
						++$moved;
					}
				}
				return $moved;
			}
		);
	}

	/**
	 * The order's document number: the saved one, or the next one of the sequence.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $meta    Meta key.
	 * @param string    $option  Sequence setting.
	 * @param bool      $replace Replace a number another order also has.
	 * @return mixed
	 */
	public static function allocate( $order, $meta, $option, $replace = false ) {
		self::not_updating();
		self::not_paused();
		// Who pays the courier is settled before the first document number (quick, admin and REST orders).
		if ( $order instanceof \WC_Order && class_exists( '\Nashenski\Courier\Fee' ) ) {
			\Nashenski\Courier\Fee::decide( $order );
		}
		return self::locked(
			function () use ( $order, $meta, $option, $replace ) {
				if ( ! $order->get_id() || ! in_array( $option, array( 'next_invoice_number', 'next_invoice_separate_number' ), true ) || ! in_array( $meta, self::keys( $option ), true ) ) {
						throw new \InvalidArgumentException( 'Invalid document numbering sequence.' );
				}
				$row = self::saved( $order, $meta );
				if ( $row->meta_value && ! $replace ) {
					self::sync( $order, $meta, $row->meta_value, $row, true );
					return $row->meta_value;
				}
				// Renewals replace an existing reference; unnumbered orders remain untouched.
				if ( $replace && ! $row->meta_value ) {
					return '';
				}
				// A number this order already owns (e.g. issued at checkout) stays; only another order's number is replaced.
				if ( $replace && ! self::used( (int) $row->meta_value, $option, $order->get_id() ) ) {
					self::sync( $order, $meta, $row->meta_value, $row, true );
					return $row->meta_value;
				}
				$number = max( 1, (int) self::option( $option ) );
				if ( self::used( $number, $option ) ) {
					$number = max( $number, (int) self::highest( self::keys( $option ) ) + 1 );
				}
				if ( ! is_int( $number ) || $number >= PHP_INT_MAX ) {
					throw new \RuntimeException( 'Document numbering sequence exhausted.' );
				}
				self::advance( $option, $number + 1 ); // Keep this reservation even if saving fails.
				self::persist( $order, $meta, $number, $row );
				return $number;
			}
		);
	}

	/**
	 * An invoice number typed in on the order screen ("Make invoice"); the sequence continues after it.
	 *
	 * @param \WC_Order  $order  Order.
	 * @param int|string $number Invoice number.
	 * @return string Error message, or ''.
	 */
	public static function manual( $order, $number ) {
		self::not_updating();
		self::not_paused();
		return self::locked(
			function () use ( $order, $number ) {
				$option = self::option( 'next_invoice_separate_number' ) ? 'next_invoice_separate_number' : 'next_invoice_number';
				if ( self::used( (int) $number, $option, $order->get_id() ) ) {
						/* translators: %s: invoice number */
						return sprintf( __( 'Number %s is already used by another order. Choose another invoice number.', 'nashenski-commerce' ), str_pad( (int) $number, 10, '0', STR_PAD_LEFT ) );
				}
				if ( (int) $number >= (int) self::option( $option ) ) {
					self::advance( $option, (int) $number + 1 );
				}
				self::persist( $order, '_nashenski_invoice_number', (int) $number, self::saved( $order, '_nashenski_invoice_number' ) );
				return '';
			}
		);
	}

	/**
	 * Keep historical references unchanged, but never import one over another order's number.
	 *
	 * @param \WC_Order  $order  Order.
	 * @param string     $meta   Meta key.
	 * @param int|string $number Imported number.
	 * @param string     $option Sequence setting.
	 * @return bool Whether the number was imported.
	 */
	public static function import_number( $order, $meta, $number, $option ) {
		self::not_updating();
		return self::locked(
			function () use ( $order, $meta, $number, $option ) {
				$row = self::saved( $order, $meta );
				if ( $row->meta_value ) {
						self::sync( $order, $meta, $row->meta_value, $row, true );
						return false;
				}
				// Shared numbering (empty separate counter) draws from the shared pool, so check every key it uses.
				$check = ( 'next_invoice_separate_number' === $option && ! self::option( $option ) ) ? 'next_invoice_number' : $option;
				if ( ! preg_match( '/^\d{1,10}$/', (string) $number ) || ! (int) $number || self::used( (int) $number, $check, $order->get_id() ) ) {
					throw new \RuntimeException( 'Cannot import a conflicting or invalid document number. The historical reference was not changed.' );
				}
				// $check is the shared counter when the separate one is empty; advancing the empty one would switch the shop to separate numbering.
				if ( (int) $number >= (int) self::option( $check ) ) {
					self::advance( $check, (int) $number + 1 );
				}
				self::persist( $order, $meta, (int) $number, $row );
				return true;
			}
		);
	}
}
