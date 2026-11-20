<?php
/**
 * Engine.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Upgrade;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the stored data of Nashenski 0.21 (source nashenski) or of Bulgarisation for WooCommerce
 * (source woo_bg) to the 16A names of the legacy name file: a sync step (counters, settings arrays,
 * single options, method option keys, jobs), order, item and user meta in batches, verify, rollback
 * and clean-up. Copies only where the new key is missing; an old key goes only where its new key exists.
 */
class Engine {
	const STATE    = 'nashenski_state_upgrade';
	const SCHEMA   = 'nashenski_schema';
	const LOCK     = 'nashenski_upgrade_lock';
	const BATCH    = 500;
	const LOG      = 'nashenski-upgrade';
	const PREFIXES = array(
		'nashenski' => array( 'nashenski' ),
		'woo_bg'    => array( 'woo_bg', 'bulgarisation' ),
	);

	/**
	 * The legacy name file.
	 *
	 * @return array
	 */
	public static function names() {
		static $names = null;
		if ( null === $names ) {
			$names = require __DIR__ . '/legacy-names.php';
		}
		return $names;
	}

	/**
	 * The text each * stands for when the name fits the pattern, else null.
	 *
	 * @param string $pattern Name with * parts.
	 * @param string $name    Stored name.
	 * @return array|null
	 */
	public static function match( $pattern, $name ) {
		// A * never spans [ or ]: nashenski_state_account_* must not read nashenski_state_account_econt[profiles] (rollback wrote junk options).
		$regex = '/^' . str_replace( '\*', '([^\[\]]+?)', preg_quote( $pattern, '/' ) ) . '$/s';
		return preg_match( $regex, $name, $m ) ? array_slice( $m, 1 ) : null;
	}

	/**
	 * Puts the parts into the * of a pattern, in order.
	 *
	 * @param string $pattern Pattern.
	 * @param array  $parts   Parts.
	 * @return string
	 */
	public static function fill( $pattern, $parts ) {
		foreach ( $parts as $part ) {
			$at = strpos( $pattern, '*' );
			if ( false !== $at ) {
				$pattern = substr_replace( $pattern, $part, $at, 1 );
			}
		}
		return $pattern;
	}

	/**
	 * Exact names first, then the pattern with the longest literal text (16a-scheme.md).
	 *
	 * @param array  $rows Rows.
	 * @param string $key  Row key that holds the name.
	 * @return array
	 */
	private static function by_specificity( $rows, $key ) {
		$rank = fn( $row ) => str_contains( $row[ $key ], '*' ) ? strlen( str_replace( '*', '', $row[ $key ] ) ) : PHP_INT_MAX;
		usort( $rows, fn( $a, $b ) => $rank( $b ) <=> $rank( $a ) );
		return $rows;
	}

	/**
	 * Settings rows: old option name, the new form (nashenski_{area}[{key}] or the single option) and
	 * its autoload, ordered for matching old names (index 0) and new forms (index 1).
	 *
	 * @return array
	 */
	private static function setting_rows() {
		static $rows = null;
		if ( null === $rows ) {
			$list = array();
			foreach ( self::names()['settings'] as $entry ) {
				$list[] = array(
					'old'      => $entry['old'],
					'new'      => isset( $entry['area'] ) ? 'nashenski_' . $entry['area'] . '[' . $entry['key'] . ']' : $entry['option'],
					'autoload' => $entry['autoload'] ?? null,
				);
			}
			$rows = array( self::by_specificity( $list, 'old' ), self::by_specificity( $list, 'new' ) );
		}
		return $rows;
	}

	/**
	 * Where a 0.21 setting option lives in 16A: array( option, key or null, autoload ), null when unmapped.
	 *
	 * @param string $name Option name in its nashenski form.
	 * @return array|null
	 */
	public static function setting_place( $name ) {
		return self::translate( $name, 'old', 'new', 0 );
	}

	/**
	 * The 0.21 option of a 16A setting (nashenski_{area}[{key}] or a single option name), null when unmapped.
	 *
	 * @param string $form New form.
	 * @return string|null
	 */
	public static function setting_old( $form ) {
		$place = self::translate( $form, 'new', 'old', 1 );
		return $place ? $place[0] : null;
	}

	/**
	 * Translates a settings name through the rows.
	 *
	 * @param string $name  Name.
	 * @param string $from  Row side to match.
	 * @param string $to    Row side to fill.
	 * @param int    $order Row order.
	 * @return array|null Option, key or null, autoload.
	 */
	private static function translate( $name, $from, $to, $order ) {
		foreach ( self::setting_rows()[ $order ] as $row ) {
			$parts = self::match( $row[ $from ], $name );
			if ( null === $parts ) {
				continue;
			}
			$target = self::fill( $row[ $to ], $parts );
			return preg_match( '/^(nashenski_[a-z0-9_]+)\[(.+)\]$/', $target, $m ) ? array( $m[1], $m[2], 'yes' ) : array( $target, null, $row['autoload'] ?? 'no' );
		}
		return null;
	}

	/**
	 * Meta entries that move (a pattern that literal entries fit only says how the code builds them).
	 *
	 * @return array Old key => entry.
	 */
	public static function meta_entries() {
		$meta    = self::names()['meta'];
		$literal = array_filter( array_keys( $meta ), fn( $k ) => ! str_contains( $k, '*' ) );
		return array_filter(
			$meta,
			fn( $entry, $old ) => isset( $entry['new'] ) && ! ( str_contains( $old, '*' ) && array_filter( $literal, fn( $k ) => null !== self::match( $old, $k ) ) ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * The keys one step moves: old (with the source prefix), new, item limits.
	 *
	 * @param string $scope    order, item or user.
	 * @param int    $level    Batch order 1 to 4.
	 * @param array  $prefixes Source prefixes.
	 * @return array
	 */
	public static function specs( $scope, $level, $prefixes ) {
		$out = array();
		foreach ( self::meta_entries() as $old => $entry ) {
			if ( (int) ( $entry['order'] ?? 3 ) !== $level || ! in_array( $scope, (array) $entry['scope'], true ) ) {
				continue;
			}
			$user = 'user' === $scope;
			foreach ( $prefixes as $prefix ) {
				$from         = preg_replace( '/^(_?)nashenski_/', '${1}' . $prefix . '_', $user ? ( $entry['user_old'] ?? ltrim( $old, '_' ) ) : $old );
				$out[ $from ] = array(
					'old'          => $from,
					'new'          => $user ? ( $entry['user_new'] ?? ltrim( $entry['new'], '_' ) ) : $entry['new'],
					'item_type'    => $entry['item_type'] ?? '',
					'only_methods' => $entry['only_methods'] ?? array(),
				);
			}
		}
		return array_values( $out );
	}

	/**
	 * Specs with old and new swapped (rollback).
	 *
	 * @param array $specs Specs.
	 * @return array
	 */
	private static function swapped( $specs ) {
		return array_map(
			fn( $s ) => array_merge(
				$s,
				array(
					'old' => $s['new'],
					'new' => $s['old'],
				)
			),
			$specs
		);
	}

	/**
	 * Values that match a spec's old key and build its new key in the meta queries: the LIKE pattern of
	 * the old key, and the parts of CONCAT( start, SUBSTRING( key, from, CHAR_LENGTH( key ) - cut ), end ).
	 * A literal key is a pattern with an empty middle part.
	 *
	 * @param array $spec Spec.
	 * @return array LIKE pattern, expression values.
	 */
	private static function key( $spec ) {
		global $wpdb;
		$star                   = str_contains( $spec['old'], '*' );
		list( $before, $after ) = $star ? explode( '*', $spec['old'], 2 ) : array( $spec['old'], '' );
		list( $start, $end )    = $star ? explode( '*', $spec['new'], 2 ) : array( $spec['new'], '' );
		return array(
			$wpdb->esc_like( $before ) . ( $star ? '%' . $wpdb->esc_like( $after ) : '' ),
			array( $start, strlen( $before ) + 1, strlen( $before ) + strlen( $after ), $end ),
		);
	}

	/**
	 * Shipping methods of the item limit; one empty value when the spec has none (the IN list needs one).
	 *
	 * @param array $spec Spec.
	 * @return array
	 */
	private static function methods( $spec ) {
		// shortcut: item entries of the legacy file always name their methods; one without would copy no line.
		return $spec['only_methods'] ? $spec['only_methods'] : array( '' );
	}

	/**
	 * Values of the two switched conditions of the copy and verify queries (a switch of 0 turns its
	 * condition off): the item limit (item meta of our shipping lines only), then the number guard (a
	 * Bulgarisation document number already used by another order under the new key is skipped and left
	 * out of verify, as 0.21's import did).
	 *
	 * @param array  $step   Step.
	 * @param string $source Source.
	 * @param array  $spec   Spec.
	 * @param array  $expr   New key expression values.
	 * @return array
	 */
	private static function filter_args( $step, $source, $spec, $expr ) {
		global $wpdb;
		return array_merge(
			array( $spec['item_type'] ? 1 : 0, $wpdb->prefix . 'woocommerce_order_items', $step[3], $spec['item_type'], $wpdb->prefix . 'woocommerce_order_itemmeta', $step[3] ),
			self::methods( $spec ),
			array( 'woo_bg' === $source && 1 === $step[1] ? 1 : 0, $step[2] ),
			$expr,
			array( $step[3], $step[3] )
		);
	}

	/**
	 * Throws on a database error of the query just run, else returns its result.
	 *
	 * @param mixed $out Result.
	 * @return mixed
	 * @throws \RuntimeException On a database error.
	 */
	private static function no_error( $out ) {
		global $wpdb;
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Database error: ' . esc_html( $wpdb->last_error ) );
		}
		return $out;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	private static function has_table( $table ) {
		global $wpdb;
		return self::no_error(
			$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
				$wpdb->prepare( 'SHOW TABLES LIKE %s', array( $wpdb->esc_like( $table ) ) )
			)
		) === $table;
	}

	/**
	 * Order meta tables of this site, the authoritative one first: table, object column.
	 *
	 * @return array
	 */
	private static function order_tables() {
		global $wpdb;
		$posts  = array( $wpdb->postmeta, 'post_id' );
		$custom = array( $wpdb->prefix . 'wc_orders_meta', 'order_id' );
		if ( ! self::has_table( $custom[0] ) ) {
			return array( $posts );
		}
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return $hpos ? array( $custom, $posts ) : array( $posts, $custom );
	}

	/**
	 * The batch steps of this site in order: scope, level, table, object column.
	 *
	 * @param array $prefixes Source prefixes.
	 * @param bool  $users    Whether the user meta step is in (copy and verify: every site; rollback and clean-up: main site).
	 * @return array Step key => step.
	 */
	public static function steps( $prefixes, $users ) {
		global $wpdb;
		$steps = array();
		foreach ( array( 1, 2, 3, 4 ) as $level ) {
			$tables = array_map( fn( $t ) => array_merge( array( 'order' ), $t ), self::order_tables() );
			if ( 3 === $level ) {
				$tables[] = array( 'item', $wpdb->prefix . 'woocommerce_order_itemmeta', 'order_item_id' );
				if ( $users ) {
					$tables[] = array( 'user', $wpdb->usermeta, 'user_id' );
				}
			}
			foreach ( $tables as list( $scope, $table, $column ) ) {
				if ( self::specs( $scope, $level, $prefixes ) ) {
					$steps[ "$scope:$level:$table" ] = array( $scope, $level, $table, $column );
				}
			}
		}
		return $steps;
	}

	/**
	 * One batch of a step: the objects in the $size ids from the first object after the cursor that has
	 * a key (at most $size objects). Returns false when the step has no object left.
	 *
	 * @param array  $step     Step.
	 * @param array  $prefixes Source prefixes.
	 * @param string $source   Source.
	 * @param int    $cursor   Last object done.
	 * @param int    $size     Object ids per batch.
	 * @return array|false New cursor and rows copied.
	 */
	public static function batch( $step, $prefixes, $source, $cursor, $size ) {
		global $wpdb;
		list( $scope, $level, $table, $col ) = $step;
		$specs                               = self::specs( $scope, $level, $prefixes );
		// MIN per key reads the key's index; an ordered LIMIT would scan the object index to the end for a rare key.
		$first = null;
		foreach ( $specs as $spec ) {
			$min = self::no_error(
				$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
					$wpdb->prepare( 'SELECT MIN( o.%i ) FROM %i o WHERE o.%i > %d AND o.meta_key LIKE %s', array( $col, $table, $col, $cursor, self::key( $spec )[0] ) )
				)
			);
			if ( null !== $min && ( null === $first || (int) $min < $first ) ) {
				$first = (int) $min;
			}
		}
		if ( null === $first ) {
			return false;
		}
		$last = $first + $size - 1;
		$rows = 0;
		foreach ( $specs as $spec ) {
			list( $like, $expr ) = self::key( $spec );
			$methods             = self::methods( $spec );
			$rows               += (int) self::no_error(
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
					$wpdb->prepare(
						'INSERT INTO %i ( %i, meta_key, meta_value )'
						. ' SELECT o.%i, CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s ), o.meta_value FROM %i o'
						. ' WHERE o.%i > %d AND o.%i <= %d AND o.meta_key LIKE %s'
						. " AND ( %d = 0 OR ( EXISTS ( SELECT 1 FROM %i i WHERE i.order_item_id = o.%i AND i.order_item_type = %s ) AND EXISTS ( SELECT 1 FROM %i mm WHERE mm.order_item_id = o.%i AND mm.meta_key = 'method_id' AND mm.meta_value IN ( " . implode( ', ', array_fill( 0, count( $methods ), '%s' ) ) . ' ) ) ) )'
						. ' AND ( %d = 0 OR NOT EXISTS ( SELECT 1 FROM %i x WHERE x.meta_key = CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s ) AND x.meta_value = o.meta_value AND x.%i <> o.%i ) )'
						. ' AND NOT EXISTS ( SELECT 1 FROM %i n WHERE n.%i = o.%i AND n.meta_key = CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s ) )',
						array_merge( array( $table, $col, $col ), $expr, array( $table, $col, $cursor, $col, $last, $like ), self::filter_args( $step, $source, $spec, $expr ), array( $table, $col, $col ), $expr )
					)
				)
			);
		}
		self::flush_caches( false );
		return array( $last, $rows );
	}

	/**
	 * Direct SQL bypasses the object cache: order, item and user meta caches go per batch.
	 *
	 * @param bool $full Empty the whole cache when the groups could not be flushed (end of the update, rollback, clean-up).
	 */
	public static function flush_caches( $full = true ) {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			// WooCommerce keys the meta of orders and order items by a group prefix: a new prefix works on every cache.
			foreach ( array( 'orders', 'order-items' ) as $group ) {
				\WC_Cache_Helper::invalidate_cache_group( $group );
			}
		}
		$flushed = function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' );
		foreach ( $flushed ? array( 'orders', 'order-items', 'post_meta', 'order_item_meta', 'user_meta' ) : array() as $group ) {
			// Redis Object Cache 3.0 says it flushes groups, yet returns false and deletes nothing when its key prefix holds [ or ].
			$flushed = wp_cache_flush_group( $group ) && $flushed;
		}
		// Between batches the old-key fallback covers stale reads; the end of the update empties the cache.
		if ( ! $flushed && $full && ! wp_cache_flush() ) {
			self::log( 'The object cache could not be emptied. Empty it by hand (for example wp cache flush) so the new names are read.', 'error' );
		}
	}

	/**
	 * Old rows of a step that have no new key. Presence only: a value edited during the update is a legitimate
	 * difference (the copy moves the same bytes; tests/upgrade/check.php compares the values).
	 *
	 * @param array  $step     Step.
	 * @param array  $prefixes Source prefixes.
	 * @param string $source   Source.
	 * @return array Problems.
	 */
	private static function verify_step( $step, $prefixes, $source ) {
		global $wpdb;
		list( $scope, $level, $table, $col ) = $step;
		$bad                                 = array();
		foreach ( self::specs( $scope, $level, $prefixes ) as $spec ) {
			list( $like, $expr ) = self::key( $spec );
			$methods             = self::methods( $spec );
			$filter              = self::filter_args( $step, $source, $spec, $expr );
			$missing             = (int) self::no_error(
				$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i o WHERE o.meta_key LIKE %s'
						. " AND ( %d = 0 OR ( EXISTS ( SELECT 1 FROM %i i WHERE i.order_item_id = o.%i AND i.order_item_type = %s ) AND EXISTS ( SELECT 1 FROM %i mm WHERE mm.order_item_id = o.%i AND mm.meta_key = 'method_id' AND mm.meta_value IN ( " . implode( ', ', array_fill( 0, count( $methods ), '%s' ) ) . ' ) ) ) )'
						. ' AND ( %d = 0 OR NOT EXISTS ( SELECT 1 FROM %i x WHERE x.meta_key = CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s ) AND x.meta_value = o.meta_value AND x.%i <> o.%i ) )'
						. ' AND NOT EXISTS ( SELECT 1 FROM %i n WHERE n.%i = o.%i AND n.meta_key = CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s ) )',
						array_merge( array( $table, $like ), $filter, array( $table, $col, $col ), $expr )
					)
				)
			);
			if ( $missing ) {
				$bad[] = sprintf( '%s %s: %d old rows without the new key', $table, $spec['old'], $missing );
			}
		}
		return $bad;
	}

	/**
	 * Old option names of the sources and their values: name => value.
	 *
	 * @param string $like LIKE pattern.
	 * @return array
	 */
	private static function options_like( $like ) {
		global $wpdb;
		$out   = array();
		$names = self::no_error(
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
				$wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', array( $wpdb->options, $like ) )
			)
		);
		foreach ( (array) $names as $name ) {
			$out[ $name ] = get_option( $name );
		}
		return $out;
	}

	/**
	 * A Bulgarisation value as 0.21's import left it: its prefix inside strings and array keys is ours.
	 *
	 * @param mixed  $value  Value.
	 * @param string $prefix Old prefix.
	 * @return mixed
	 */
	public static function swap_prefix( $value, $prefix ) {
		if ( 'nashenski' === $prefix ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return str_replace( $prefix . '_', 'nashenski_', $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ is_string( $key ) ? str_replace( $prefix . '_', 'nashenski_', $key ) : $key ] = self::swap_prefix( $item, $prefix );
			}
			return $out;
		}
		return $value;
	}

	/**
	 * The settings of a source in their 16A places: option => key => value (key '' for a single option).
	 * Unmapped settings are logged and dropped.
	 *
	 * @param array $prefixes Source prefixes.
	 * @param bool  $quiet    No log lines (verify).
	 * @return array
	 */
	private static function source_settings( $prefixes, $quiet = false ) {
		global $wpdb;
		$out = array();
		foreach ( $prefixes as $prefix ) {
			foreach ( self::options_like( $wpdb->esc_like( $prefix . '_settings_' ) . '%' ) as $name => $value ) {
				$place = self::setting_place( str_replace( $prefix, 'nashenski', $name ) );
				if ( ! $place ) {
					$quiet || self::log( "Dropped $name: no 16A setting." );
					continue;
				}
				$out[ $place[0] ][ $place[1] ?? '' ] = array( self::swap_prefix( $value, $prefix ), $place[2], $name );
			}
		}
		return $out;
	}

	/**
	 * Renamed options of the sources: old name => new name.
	 *
	 * @param array $prefixes Source prefixes.
	 * @return array
	 */
	private static function renamed( $prefixes ) {
		$out = array();
		foreach ( self::names()['options'] as $old => $entry ) {
			foreach ( isset( $entry['new'] ) ? $prefixes : array() as $prefix ) {
				$out[ preg_replace( '/^nashenski_/', $prefix . '_', $old ) ] = $entry + array( 'prefix' => $prefix );
			}
		}
		return $out;
	}

	/**
	 * Method instance options with inner keys: option name => old key => new key.
	 *
	 * @return array
	 */
	private static function inner_options() {
		global $wpdb;
		$out = array();
		foreach ( self::names()['options'] as $pattern => $entry ) {
			foreach ( isset( $entry['inner'] ) ? self::options_like( implode( '%', array_map( array( $wpdb, 'esc_like' ), explode( '*', $pattern ) ) ) ) : array() as $name => $value ) {
				if ( is_array( $value ) && null !== self::match( $pattern, $name ) ) {
					$out[ $name ] = array( $value, $entry['inner'] );
				}
			}
		}
		return $out;
	}

	/**
	 * The sync step: counters, settings arrays, single options, renamed options, the source's own
	 * extras, method option keys, jobs, the old cache folder. Old values win over what the new code
	 * wrote before this step (first-start defaults).
	 *
	 * @param string $source Source.
	 * @return array Report counts.
	 */
	public static function sync( $source ) {
		$prefixes = self::PREFIXES[ $source ];
		$report   = array(
			'settings' => 0,
			'options'  => 0,
		);
		$places   = self::source_settings( $prefixes );
		$counters = array_filter( $places, fn( $o ) => str_starts_with( $o, 'nashenski_counter_' ), ARRAY_FILTER_USE_KEY );
		self::with_number_lock(
			function () use ( $counters ) {
				foreach ( $counters as $option => $values ) {
					$old = $values[''][0];
					$now = get_option( $option );
					// Never lower a counter: an issued number would come again.
					if ( '' !== $old && ( ! is_numeric( $now ) || ( is_numeric( $old ) && (int) $old > (int) $now ) ) ) {
						update_option( $option, $old, false );
					}
				}
			}
		);
		$aside = 'nashenski' === $source ? self::extra_fields() : array();
		if ( $aside ) {
			// shortcut: customer extra fields move on the main site only; a subsite that copies customers first leaves a spare {slug}_extra copy of the company value.
			self::move_extra( $aside, true, is_main_site() );
			$report['extra_fields_moved'] = $aside;
		}
		$report['settings'] = array_sum( array_map( 'count', array_diff_key( $places, $counters ) ) );
		self::write( self::overlay( $source, false ) );
		if ( 'woo_bg' === $source ) {
			foreach ( $prefixes as $prefix ) {
				$report = array_merge( $report, Bulgarisation_Import::sync( $prefix ) );
			}
		}
		$late              = self::overlay( $source, true );
		$report['options'] = count( array_filter( $late, fn( $how ) => 'set' === $how[0] ) );
		self::write( $late );
		if ( 'nashenski' === $source ) {
			self::move_jobs( true );
			// Place lists are not copied: the new folder is filled again on demand.
			$cache = wp_upload_dir( null, false )['basedir'] . '/nashenski-cache';
			if ( is_dir( $cache ) ) {
				\Nashenski\Core\Cache_Files::filesystem()->rmdir( $cache, true );
			}
		}
		// The extra fields and the woo_bg shipping lines were renamed by direct SQL.
		self::flush_caches( false );
		return $report;
	}

	/**
	 * What the sync step writes over the stored options, counters left out: option => array( how, data,
	 * autoload ). How: merge (keys over the stored array), set (the whole value), inner (method option
	 * keys, old => new). Upgrade reads options through it until the sync step ran, so a read before the
	 * sync equals a read after it. Reads only.
	 *
	 * @param string $source Source.
	 * @param bool   $late   The part the sync writes after the source's own extras: renamed options and method option keys.
	 * @return array
	 */
	public static function overlay( $source, $late ) {
		$prefixes = self::PREFIXES[ $source ];
		$out      = array();
		if ( ! $late ) {
			$aside = 'nashenski' === $source ? self::extra_fields() : array();
			foreach ( self::source_settings( $prefixes, true ) as $option => $values ) {
				if ( str_starts_with( $option, 'nashenski_counter_' ) ) {
					continue;
				}
				if ( isset( $values['field_rows'] ) ) {
					$values['field_rows'][0] = self::rename_rows( $values['field_rows'][0], $aside );
				}
				$out[ $option ] = isset( $values[''] ) ? array( 'set', $values[''][0], 'yes' === $values[''][1] ) : array( 'merge', array_map( fn( $v ) => $v[0], $values ), true );
			}
			return $out;
		}
		foreach ( self::renamed( array_merge( $prefixes, array( 'nashenski' ) ) ) as $old => $entry ) {
			$value = get_option( $old );
			if ( false !== $value ) {
				$out[ $entry['new'] ] = array( 'set', self::swap_prefix( $value, $entry['prefix'] ), 'yes' === ( $entry['autoload'] ?? 'yes' ) );
			}
		}
		foreach ( self::inner_options() as $name => list( , $keys ) ) {
			$out[ $name ] = array( 'inner', $keys, null );
		}
		return $out;
	}

	/**
	 * A stored option value with its overlay entry applied.
	 *
	 * @param mixed $value Stored value (false or the default when the option is missing).
	 * @param array $how   Entry of overlay().
	 * @return mixed
	 */
	public static function overlaid( $value, $how ) {
		if ( 'set' === $how[0] ) {
			return $how[1];
		}
		if ( 'merge' === $how[0] ) {
			return array_merge( is_array( $value ) ? $value : array(), $how[1] );
		}
		foreach ( is_array( $value ) ? $how[1] : array() as $old_key => $new_key ) {
			if ( array_key_exists( $old_key, $value ) ) {
				$value[ $new_key ] = $value[ $old_key ];
			}
		}
		return $value;
	}

	/**
	 * Writes an overlay into the options (update_option() skips a value that did not change).
	 *
	 * @param array $overlay Overlay.
	 */
	private static function write( $overlay ) {
		foreach ( $overlay as $option => $how ) {
			update_option( $option, self::overlaid( get_option( $option, array() ), $how ), $how[2] );
		}
	}

	/**
	 * Extra checkout fields of 0.21's field editor (rows custom_{slug}, stored as _billing_nashenski_{slug})
	 * whose slug is now a company field key: slug => the slug they move to ({slug}_extra).
	 *
	 * @return array
	 */
	public static function extra_fields() {
		$old     = self::setting_old( 'nashenski_checkout[field_rows]' );
		$rows    = $old ? get_option( $old ) : false;
		$company = array();
		foreach ( self::meta_entries() as $entry ) {
			if ( str_starts_with( $entry['new'], '_billing_nashenski_' ) ) {
				$company[] = substr( $entry['new'], strlen( '_billing_nashenski_' ) );
			}
		}
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = is_array( $row ) ? (string) ( $row['key'] ?? '' ) : '';
			if ( str_starts_with( $key, 'custom_' ) && in_array( substr( $key, 7 ), $company, true ) ) {
				// shortcut: assumes no other extra field is already named {slug}_extra.
				$out[ substr( $key, 7 ) ] = substr( $key, 7 ) . '_extra';
			}
		}
		return $out;
	}

	/**
	 * Moves the values of colliding extra fields to their own key before the company fields are
	 * copied (forward), or back after the rollback deleted the copies.
	 *
	 * @param array $aside   Slug => slug aside.
	 * @param bool  $forward Forward.
	 * @param bool  $users   Customer meta too (main site).
	 */
	private static function move_extra( $aside, $forward, $users ) {
		global $wpdb;
		// Table => key prefix: order meta keys start with an underscore, customer meta keys do not.
		$tables = array_fill_keys( array_column( self::order_tables(), 0 ), '_billing_nashenski_' ) + ( $users ? array( $wpdb->usermeta => 'billing_nashenski_' ) : array() );
		foreach ( $aside as $slug => $other ) {
			list( $from, $to ) = $forward ? array( $slug, $other ) : array( $other, $slug );
			foreach ( $tables as $table => $prefix ) {
				self::no_error(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
						$wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE meta_key = %s', array( $table, $prefix . $to, $prefix . $from ) )
					)
				);
			}
			self::log( "Extra checkout field $from moved to $to: its name is a company field now." );
		}
	}

	/**
	 * Field editor rows with the extra field keys renamed.
	 *
	 * @param mixed $rows  Rows.
	 * @param array $slugs Slug => new slug.
	 * @return mixed
	 */
	private static function rename_rows( $rows, $slugs ) {
		if ( ! is_array( $rows ) || ! $slugs ) {
			return $rows;
		}
		foreach ( $rows as $i => $row ) {
			$key = is_array( $row ) ? (string) ( $row['key'] ?? '' ) : '';
			if ( str_starts_with( $key, 'custom_' ) && isset( $slugs[ substr( $key, 7 ) ] ) ) {
				$rows[ $i ]['key'] = 'custom_' . $slugs[ substr( $key, 7 ) ];
			}
		}
		return $rows;
	}

	/**
	 * Runs the callback under the document number lock (the one Documents\Numbering takes).
	 *
	 * @param callable $callback Callback.
	 * @throws \RuntimeException When the lock cannot be taken.
	 */
	public static function with_number_lock( $callback ) {
		global $wpdb;
		$lock   = 'nashenski_numbers_' . md5( DB_NAME . ':' . $wpdb->options );
		$locked = self::no_error(
			$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
				$wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', array( $lock ) )
			)
		);
		if ( '1' !== (string) $locked ) {
			throw new \RuntimeException( 'Could not lock document numbering.' );
		}
		try {
			$callback();
		} finally {
			self::no_error(
				$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
					$wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', array( $lock ) )
				)
			);
		}
	}

	/**
	 * Moves the jobs of the map to their new names (forward) or back.
	 *
	 * @param bool $forward Forward.
	 */
	public static function move_jobs( $forward ) {
		global $wpdb;
		$crons   = _get_cron_array();
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$has_as  = self::has_table( $actions );
		foreach ( self::names()['cron'] as $old => $entry ) {
			$new = $entry['new'] ?? null;
			if ( ! $forward && ! $new ) {
				continue; // Unscheduled only: it never comes back.
			}
			list( $from, $to ) = $forward ? array( $old, $new ) : array( $new, $old );
			foreach ( is_array( $crons ) ? $crons : array() as $time => $hooks ) {
				foreach ( $hooks[ $from ] ?? array() as $event ) {
					// A merged job carries its bound arguments; the old job had none (shortcut: true for the one merged family).
					if ( ! $forward && $entry['args'] && $event['args'] !== $entry['args'] ) {
						continue;
					}
					$args = $entry['args'] ? ( $forward ? $entry['args'] : array() ) : $event['args'];
					if ( $to && ! wp_next_scheduled( $to, $args ) ) {
						$event['schedule'] ? wp_schedule_event( $time, $event['schedule'], $to, $args ) : wp_schedule_single_event( $time, $to, $args );
					}
					wp_unschedule_event( $time, $from, $event['args'] );
				}
			}
			if ( $has_as ) {
				// Pending actions keep their schedule and arguments (a documents move keeps its cursor); one the new code already scheduled wins.
				// shortcut: no merged family runs on Action Scheduler, so arguments are never rewritten here.
				$pending = $to && self::no_error(
					$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
						$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE hook = %s AND status = 'pending'", array( $actions, $to ) )
					)
				);
				if ( $to && ! $pending ) {
					self::no_error(
						$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
							$wpdb->prepare( "UPDATE %i SET hook = %s WHERE hook = %s AND status = 'pending'", array( $actions, $to, $from ) )
						)
					);
				}
				self::no_error(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
						$wpdb->prepare( "UPDATE %i SET status = 'canceled' WHERE hook = %s AND status = 'pending'", array( $actions, $from ) )
					)
				);
			}
		}
	}

	/**
	 * Checks the copy by presence: every old key has its new key, every old setting has its 16A place,
	 * the old jobs are gone. Reads only.
	 *
	 * @param string $source Source.
	 * @return array Problems.
	 */
	public static function verify( $source ) {
		$prefixes = self::PREFIXES[ $source ];
		$bad      = array();
		// Another request can store back a "missing" list from before sync() wrote a counter (persistent caches; staging).
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		foreach ( self::source_settings( $prefixes, true ) as $option => $values ) {
			$now = get_option( $option );
			foreach ( $values as $key => $value ) {
				// sync() never copies an empty old counter, so there is no new one to find.
				if ( '' === $key && '' === $value[0] && str_starts_with( $option, 'nashenski_counter_' ) ) {
					continue;
				}
				if ( '' === $key ? false === $now : ( ! is_array( $now ) || ! array_key_exists( $key, $now ) ) ) {
					$bad[] = "settings: {$value[2]} has no value in $option" . ( '' === $key ? '' : "[$key]" );
				}
			}
		}
		foreach ( self::renamed( $prefixes ) as $old => $entry ) {
			if ( false !== get_option( $old ) && false === get_option( $entry['new'] ) ) {
				$bad[] = "options: $old has no {$entry['new']}";
			}
		}
		foreach ( self::inner_options() as $name => list( $value, $keys ) ) {
			foreach ( $keys as $old_key => $new_key ) {
				if ( array_key_exists( $old_key, $value ) && ! array_key_exists( $new_key, $value ) ) {
					$bad[] = "options: $name [$old_key] has no [$new_key]";
				}
			}
		}
		// Customer meta on every site: a subsite shop whose main site never runs the plugin needs it too; a copy only adds what is missing.
		foreach ( self::steps( $prefixes, true ) as $step ) {
			$bad = array_merge( $bad, self::verify_step( $step, $prefixes, $source ) );
		}
		if ( 'nashenski' === $source ) {
			foreach ( array_keys( self::names()['cron'] ) as $hook ) {
				if ( wp_next_scheduled( $hook ) || ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( $hook ) ) ) {
					$bad[] = "jobs: $hook is still scheduled";
				}
			}
		}
		return $bad;
	}

	/**
	 * Whether customer meta is in a CUSTOM_USER_META_TABLE, usually shared by several installs.
	 *
	 * @return bool
	 */
	private static function custom_users() {
		global $wpdb;
		return $wpdb->base_prefix . 'usermeta' !== $wpdb->usermeta;
	}

	/**
	 * Puts the 16A values back under the 0.21 names (meta, settings, single and renamed options,
	 * method option keys, jobs) and deletes the new copies, so a later upgrade copies again.
	 *
	 * @param bool $users Whether user meta goes back here (main site).
	 */
	public static function rollback( $users ) {
		global $wpdb;
		$aside = self::extra_fields(); // From the 0.21 layout, which stays as it was until the clean-up.
		foreach ( self::steps( array( 'nashenski' ), $users ) as list( $scope, $level, $table, $col ) ) {
			// Each spec from its 16A key (n) to its 0.21 key (o): update where both exist, insert where only the new one does, then delete the new one.
			foreach ( self::swapped( self::specs( $scope, $level, array( 'nashenski' ) ) ) as $spec ) {
				list( $like, list( $start, $at, $cut, $end ) ) = self::key( $spec );
				self::no_error(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
						$wpdb->prepare(
							'UPDATE %i o JOIN %i n ON n.%i = o.%i AND o.meta_key = CONCAT( %s, SUBSTRING( n.meta_key, %d, CHAR_LENGTH( n.meta_key ) - %d ), %s )'
							. ' SET o.meta_value = n.meta_value WHERE n.meta_key LIKE %s AND BINARY o.meta_value <> BINARY n.meta_value',
							$table,
							$table,
							$col,
							$col,
							$start,
							$at,
							$cut,
							$end,
							$like
						)
					)
				);
				self::no_error(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
						$wpdb->prepare(
							'INSERT INTO %i ( %i, meta_key, meta_value )'
							. ' SELECT n.%i, CONCAT( %s, SUBSTRING( n.meta_key, %d, CHAR_LENGTH( n.meta_key ) - %d ), %s ), n.meta_value FROM %i n WHERE n.meta_key LIKE %s'
							. ' AND NOT EXISTS ( SELECT 1 FROM %i o WHERE o.%i = n.%i AND o.meta_key = CONCAT( %s, SUBSTRING( n.meta_key, %d, CHAR_LENGTH( n.meta_key ) - %d ), %s ) )',
							$table,
							$col,
							$col,
							$start,
							$at,
							$cut,
							$end,
							$table,
							$like,
							$table,
							$col,
							$col,
							$start,
							$at,
							$cut,
							$end
						)
					)
				);
				if ( 'user' === $scope && self::custom_users() ) {
					continue; // The values went back; the 16A keys stay for the other installs on the shared table.
				}
				self::no_error(
					$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
						$wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', array( $table, $like ) )
					)
				);
			}
		}
		// The company copies are gone: the extra fields get their names back (not in a shared table, where the copies stay).
		self::move_extra( $aside, false, $users && ! self::custom_users() );
		self::flush_caches();
		foreach ( self::options_like( $wpdb->esc_like( 'nashenski_' ) . '%' ) as $name => $value ) {
			$moved = false;
			if ( is_array( $value ) && isset( $value['field_rows'] ) && null !== self::setting_old( "{$name}[field_rows]" ) ) {
				$value['field_rows'] = self::rename_rows( $value['field_rows'], array_flip( $aside ) );
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $item ) {
					$old = self::setting_old( "{$name}[{$key}]" );
					if ( $old ) {
						self::put_back( $old, $item );
						$moved = true;
					}
				}
			}
			$old = self::setting_old( $name );
			if ( $old ) {
				$now = get_option( $old );
				// A counter never goes down.
				self::put_back( $old, is_numeric( $now ) && is_numeric( $value ) && (int) $now > (int) $value ? $now : $value );
				$moved = true;
			}
			if ( $moved ) {
				delete_option( $name );
			}
		}
		foreach ( self::renamed( array( 'nashenski' ) ) as $old => $entry ) {
			$value = get_option( $entry['new'] );
			if ( false !== $value ) {
				self::put_back( $old, $value );
				delete_option( $entry['new'] );
			}
		}
		foreach ( self::inner_options() as $name => list( $value, $keys ) ) {
			$old = $value;
			foreach ( $keys as $old_key => $new_key ) {
				if ( array_key_exists( $new_key, $old ) ) {
					$old[ $old_key ] = $old[ $new_key ];
					unset( $old[ $new_key ] );
				}
			}
			if ( $old !== $value ) {
				update_option( $name, $old );
			}
		}
		self::move_jobs( false );
	}

	/**
	 * Writes an old option only when its value differs (an unchanged option keeps its row as it was).
	 *
	 * @param string $name  Option.
	 * @param mixed  $value Value.
	 */
	private static function put_back( $name, $value ) {
		if ( get_option( $name ) !== $value ) {
			update_option( $name, $value );
		}
	}

	/**
	 * Deletes the 0.21 data whose 16A copy exists: meta per object, settings and single options,
	 * renamed options, method option keys, the old jobs. An old key whose new key is missing stays.
	 * Never touches Bulgarisation's rows; after a Bulgarisation import the shared meta names
	 * (cookie_data, the company fields) stay too.
	 *
	 * @param bool   $users  Whether user meta is cleaned here (main site).
	 * @param string $source Source of the upgrade.
	 */
	public static function remove_old( $users, $source = 'nashenski' ) {
		global $wpdb;
		// Shared names stay after any Bulgarisation import, also one 0.21 made: Bulgarisation-era orders hold them as its own rows.
		$own = 'nashenski' === $source && ! get_option( Bulgarisation_Import::DONE_OPTION );
		// A CUSTOM_USER_META_TABLE is shared by other installs that may still read the 0.21 keys.
		$users = $users && ! self::custom_users();
		foreach ( self::steps( array( 'nashenski' ), $users ) as list( $scope, $level, $table, $col ) ) {
			$specs = array_filter( self::specs( $scope, $level, array( 'nashenski' ) ), fn( $s ) => $own || preg_match( '/^_?nashenski[_-]/', $s['old'] ) );
			$top   = (int) self::no_error(
				$wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
					$wpdb->prepare( 'SELECT MAX( %i ) FROM %i', array( $col, $table ) )
				)
			);
			foreach ( $specs as $spec ) {
				list( $like, list( $start, $at, $cut, $end ) ) = self::key( $spec );
				for ( $from = 0; $from < $top; $from += 5000 ) {
					self::no_error(
						$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- data update of the plugin's own rows (one time, rollback, clean-up); no WordPress API copies or deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
							$wpdb->prepare(
								'DELETE o FROM %i o JOIN %i n ON n.%i = o.%i AND n.meta_key = CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s )'
								. ' WHERE o.%i > %d AND o.%i <= %d AND o.meta_key LIKE %s',
								$table,
								$table,
								$col,
								$col,
								$start,
								$at,
								$cut,
								$end,
								$col,
								$from,
								$col,
								$from + 5000,
								$like
							)
						)
					);
				}
			}
		}
		self::flush_caches();
		foreach ( self::source_settings( array( 'nashenski' ), true ) as $option => $values ) {
			$now = get_option( $option );
			foreach ( $values as $key => $value ) {
				if ( '' === $key ? false !== $now : ( is_array( $now ) && array_key_exists( $key, $now ) ) ) {
					delete_option( $value[2] );
				}
			}
		}
		foreach ( self::renamed( array( 'nashenski' ) ) as $old => $entry ) {
			if ( false !== get_option( $entry['new'] ) ) {
				delete_option( $old );
			}
		}
		foreach ( self::inner_options() as $name => list( $value, $keys ) ) {
			$new = array_diff_key( $value, array_filter( $keys, fn( $new_key ) => array_key_exists( $new_key, $value ) ) );
			if ( $new !== $value ) {
				update_option( $name, $new );
			}
		}
		foreach ( array_keys( self::names()['cron'] ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook );
			}
		}
	}

	/**
	 * Writes a line to the WooCommerce log (source nashenski-upgrade).
	 *
	 * @param string $text  Text.
	 * @param string $level Level.
	 */
	public static function log( $text, $level = 'info' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $text, array( 'source' => self::LOG ) );
		}
	}
}
