<?php
/**
 * Upgrade.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Upgrade;

defined( 'ABSPATH' ) || exit;

/**
 * The 16A data update: its state, the gate other parts wait on (ready()), the background batches,
 * the admin notice, the clean-up and rollback buttons. The data work is in Engine.
 *
 * Phases: none, sync, batches, verified, failed, rolled_back, cleaned.
 */
class Upgrade {
	const JOB_BATCH   = 'nashenski_job_upgrade_batch';
	const JOB_CLEANUP = 'nashenski_job_upgrade_cleanup';
	const ACTION      = 'nashenski_upgrade';
	const SECONDS     = 20;
	const KEEP_DAYS   = 30;
	const RETRIES     = 3; // Copies started again by themselves after the first failed check, an hour apart (four checks in all); then only `wp nashenski upgrade run`.

	/**
	 * The gate, cached for the request.
	 *
	 * @var bool|null
	 */
	private static $ready = null;

	/**
	 * Until the sync step runs: option => how the sync will write it (Engine::overlay()).
	 *
	 * @var array
	 */
	private static $overlay = array();

	/**
	 * Pattern meta keys whose getter fallback is added: key => true.
	 *
	 * @var array
	 */
	private static $learned = array();

	/**
	 * Hooks of the update; on the first admin or cron request after the update, the sync step runs
	 * and the batches are scheduled. Call it at the start of the boot, before anything writes settings.
	 */
	public static function start() {
		add_action( self::JOB_BATCH, array( __CLASS__, 'batch_job' ) );
		add_action( self::JOB_CLEANUP, array( __CLASS__, 'cleanup_job' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'resume' ) );
		if ( self::ready() ) {
			return;
		}
		self::fallback();
		$state = self::state();
		if ( ! $state['synced'] ) {
			// Front-end requests come before the sync step too: they read the options as it will write them.
			self::read_through( $state['source'] );
		}
		// After a rollback the old version stores its own version when it runs; only then does this one upgrade again.
		if ( 'rolled_back' === $state['phase'] && get_option( 'nashenski_version' ) !== \Nashenski\Core\Commerce::RELEASE ) {
			// Saved now: a front-end request stores the new version below (Commerce), and the next admin request must still begin.
			$state['phase'] = 'none';
			self::save( $state );
		}
		if ( 'none' === $state['phase'] && ( is_admin() || wp_doing_cron() ) ) {
			try {
				self::begin( 'nashenski' );
			} catch ( \RuntimeException $e ) {
				Engine::log( $e->getMessage(), 'error' );
			}
		}
	}

	/**
	 * On admin and cron requests, once Action Scheduler is ready: restarts a stopped update (its jobs deleted on
	 * deactivation, a job that died, a sync step that threw), a failed check (an hour later, RETRIES times at
	 * most; run() copies again from the start), a clean-up job that is gone and the retry jobs of the document
	 * steps that wait for the update.
	 */
	public static function resume() {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$state = self::state();
		$phase = $state['phase'];
		if ( in_array( $phase, array( 'sync', 'batches' ), true ) && ! as_has_scheduled_action( self::JOB_BATCH ) ) {
			self::schedule( self::JOB_BATCH, time(), false );
		} elseif ( 'failed' === $phase && (int) $state['retries'] <= self::RETRIES && ! as_has_scheduled_action( self::JOB_BATCH ) ) {
			// retries counts the failed checks, the first one too.
			self::schedule( self::JOB_BATCH, time() + HOUR_IN_SECONDS, false );
		} elseif ( 'verified' === $phase && ! as_has_scheduled_action( self::JOB_CLEANUP ) ) {
			try {
				self::cleanup( false );
			} catch ( \RuntimeException $e ) {
				Engine::log( $e->getMessage(), 'error' );
			}
		}
		\Nashenski\Documents\Order_Files::requeue();
	}

	/**
	 * Whether the stored data has its 16A names: schema 2, or a site that never had 0.21 data.
	 *
	 * @param bool $fresh Read the schema from the database, not the request's cache (under the number lock: a
	 *                    rollback may have started since this request first asked).
	 * @return bool
	 */
	public static function ready( $fresh = false ) {
		if ( $fresh ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the gate must see another request's rollback; the options cache of this request is older.
			return 2 <= (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Engine::SCHEMA ) );
		}
		if ( null === self::$ready ) {
			$schema = self::schema();
			if ( 0 === $schema ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per site: whether 0.21 settings exist; no WordPress API lists options by prefix.
				$old    = $wpdb->get_var( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s LIMIT 1', $wpdb->options, $wpdb->esc_like( 'nashenski_settings_' ) . '%' ) );
				$schema = $old ? 1 : 2;
				update_option( Engine::SCHEMA, $schema, true );
			}
			self::$ready = 2 <= $schema;
		}
		return self::$ready;
	}

	/**
	 * Option nashenski_schema: 1 for 0.21 data, 2 after the update (0 before the first check).
	 *
	 * @return int
	 */
	public static function schema() {
		return (int) get_option( Engine::SCHEMA, 0 );
	}

	/**
	 * Option nashenski_state_upgrade with defaults.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( Engine::STATE );
		return array_merge( self::fresh( 'nashenski' ), is_array( $state ) ? $state : array() );
	}

	/**
	 * The phase.
	 *
	 * @return string
	 */
	public static function phase() {
		return self::state()['phase'];
	}

	/**
	 * The sentence screens show while ready() is false.
	 *
	 * @return string
	 */
	public static function blocked_notice() {
		return __( 'Nashenski Commerce is updating its stored data. Try again when the update has finished.', 'nashenski-commerce' );
	}

	/**
	 * While not ready, an order's meta under the 0.21 name of a 16A key ('' once ready): for a row the update has
	 * not copied yet. The getter fallbacks cover literal keys only, not keys built at run time (the check answers).
	 *
	 * @param \WC_Data $data Order.
	 * @param string   $key  16A meta key.
	 * @return mixed
	 */
	public static function old_meta( $data, $key ) {
		$old = self::ready() ? null : self::old_meta_key( $key );
		return null === $old ? '' : $data->get_meta( $old );
	}

	/**
	 * The 0.21 meta key of a 16A order or item meta key, null when it had none.
	 *
	 * @param string $new_key New key.
	 * @return string|null
	 */
	public static function old_meta_key( $new_key ) {
		foreach ( Engine::names()['meta'] as $old => $entry ) {
			$parts = isset( $entry['new'] ) ? Engine::match( $entry['new'], $new_key ) : null;
			if ( null !== $parts ) {
				return Engine::fill( $old, $parts );
			}
		}
		return null;
	}

	/**
	 * A new state.
	 *
	 * @param string $source Source.
	 * @return array
	 */
	private static function fresh( $source ) {
		return array(
			'source'   => $source,
			'phase'    => 'none',
			'synced'   => false,
			'step'     => '',
			'cursor'   => 0,
			'batches'  => 0,
			'rows'     => 0,
			'report'   => array(),
			'start'    => 0,
			'verified' => 0,
			'errors'   => array(),
			'retries'  => 0,
		);
	}

	/**
	 * Saves the state.
	 *
	 * @param array $state State.
	 */
	private static function save( $state ) {
		update_option( Engine::STATE, $state, true ); // Autoloaded: resume() reads it on every admin and cron request.
		self::$ready = null;
	}

	/**
	 * Runs the callback while no other update request runs on this site.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 * @throws \RuntimeException When another request holds the lock.
	 */
	private static function locked( $callback ) {
		global $wpdb;
		// A database lock: it goes with the connection, so a request that dies cannot leave it behind.
		$name = 'nashenski_upgrade_' . md5( DB_NAME . ':' . $wpdb->options );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for a named lock.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) ) ) {
			throw new \RuntimeException( 'Another data update request is running.' );
		}
		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress has no API for a named lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
	}

	/**
	 * Refuses a source while an update from another source has not finished (its rows after the cursor would never be copied).
	 *
	 * @param array  $state  Stored state.
	 * @param string $source Source asked for.
	 * @throws \RuntimeException While the other update runs or failed.
	 */
	private static function not_busy( $state, $source ) {
		if ( $state['source'] !== $source && in_array( $state['phase'], array( 'sync', 'batches', 'failed' ), true ) ) {
			throw new \RuntimeException( esc_html( "The data update from {$state['source']} has not finished; finish it before an update from $source." ) );
		}
	}

	/**
	 * Starts an update from a source: the sync step now, the batches in the background.
	 *
	 * @param string $source nashenski or woo_bg.
	 * @return array Report of the sync step.
	 */
	public static function begin( $source ) {
		return self::locked(
			function () use ( $source ) {
				self::not_busy( self::state(), $source );
				$state          = self::fresh( $source );
				$state['phase'] = 'sync';
				$state['start'] = time();
				update_option( Engine::SCHEMA, 1, true );
				self::save( $state );
				self::$overlay   = array(); // The sync reads and writes the stored values.
				$state['report'] = Engine::sync( $source );
				$state['synced'] = true;
				$state['phase']  = 'batches';
				self::save( $state );
				self::schedule( self::JOB_BATCH, time(), true );
				Engine::log( "Data update from $source: sync step done." );
				return $state['report'];
			}
		);
	}

	/**
	 * Runs the update: the sync step if not done, the batches from the saved cursor, then verify.
	 *
	 * @param string|null $source  nashenski or woo_bg; null keeps the running one.
	 * @param int         $max     Batches at most (0: no limit).
	 * @param int         $size    Objects per batch.
	 * @param int         $seconds Seconds at most (0: no limit).
	 * @return string verified, paused or failed.
	 * @throws \RuntimeException On a database error (the cursor stays, so a later run resumes).
	 */
	public static function run( $source = null, $max = 0, $size = Engine::BATCH, $seconds = 0 ) {
		return self::locked(
			function () use ( $source, $max, $size, $seconds ) {
				$state  = self::state();
				$source = $source ? $source : $state['source'];
				$same   = $state['source'] === $source;
				if ( $same && in_array( $state['phase'], array( 'verified', 'cleaned' ), true ) ) {
					return 'verified';
				}
				if ( ! $same ) {
					self::not_busy( $state, $source );
				}
				if ( ! $same || in_array( $state['phase'], array( 'none', 'rolling_back', 'rolled_back' ), true ) ) {
					$state          = self::fresh( $source );
					$state['start'] = time();
				}
				if ( 'failed' === $state['phase'] ) {
					$state['step']   = '';
					$state['cursor'] = 0;
				}
				update_option( Engine::SCHEMA, 1, true );
				try {
					if ( ! $state['synced'] ) {
						$state['phase'] = 'sync';
						self::save( $state );
						self::$overlay   = array();
						$state['report'] = Engine::sync( $source );
						$state['synced'] = true;
					}
					$state['phase'] = 'batches';
					self::save( $state );
					$prefixes = Engine::PREFIXES[ $source ];
					$steps    = Engine::steps( $prefixes, true ); // Customer meta on every site (see Engine::verify()).
					$keys     = array_keys( $steps );
					$total    = count( $keys );
					$at       = 'done' === $state['step'] ? $total : array_search( $state['step'], $keys, true );
					if ( false === $at ) {
						// Not started, or the step list changed (order storage switched): start over, copies skip what exists.
						$at              = 0;
						$state['cursor'] = 0;
					}
					$until = $seconds ? time() + $seconds : 0;
					$done  = 0;
					$moved = false;
					while ( $at < $total ) {
						$moved = true;
						if ( ( $max && $done >= $max ) || ( $until && time() >= $until ) ) {
							return 'paused';
						}
						$state['step'] = $keys[ $at ];
						$batch         = Engine::batch( $steps[ $keys[ $at ] ], $prefixes, $source, (int) $state['cursor'], $size );
						if ( false === $batch ) {
							++$at;
							$state['step']   = $keys[ $at ] ?? 'done';
							$state['cursor'] = 0;
						} else {
							list( $state['cursor'], $rows ) = $batch;
							$state['rows']                 += $rows;
							++$state['batches'];
							++$done;
						}
						self::save( $state );
					}
				} catch ( \RuntimeException $e ) {
					$state['errors'] = array_slice( array_merge( $state['errors'], array( $e->getMessage() ) ), -20 );
					self::save( $state );
					Engine::log( $e->getMessage(), 'error' );
					throw $e;
				}
				// A job verifies in a job of its own: the full-table check after 20 s of batches could pass a host's time limit.
				return $until && $moved ? 'paused' : self::finish( $state );
			}
		);
	}

	/**
	 * Verifies a finished copy: schema 2 and the clean-up in 30 days, or failed with the old data kept.
	 *
	 * @param array $state State.
	 * @return string verified or failed.
	 */
	private static function finish( $state ) {
		$bad = Engine::verify( $state['source'] );
		if ( $bad ) {
			$state['phase']  = 'failed';
			$state['errors'] = array_slice( $bad, 0, 20 );
			++$state['retries'];
			self::save( $state );
			foreach ( $state['errors'] as $line ) {
				Engine::log( "Verify: $line", 'error' );
			}
			return 'failed';
		}
		// Order, item and user meta cached during the update have no 16A keys, and the old-key fallback ends with schema 2.
		Engine::flush_caches();
		$state['phase']    = 'verified';
		$state['verified'] = time();
		$state['errors']   = array();
		self::save( $state );
		update_option( Engine::SCHEMA, 2, true );
		self::unschedule( self::JOB_BATCH );
		self::schedule( self::JOB_CLEANUP, time() + self::KEEP_DAYS * DAY_IN_SECONDS, true );
		Engine::log( sprintf( 'Data update from %s verified: %d batches, %d rows copied.', $state['source'], $state['batches'], $state['rows'] ) );
		return 'verified';
	}

	/**
	 * Puts the 0.21 names back (until the clean-up). Then the old version can be installed.
	 *
	 * @throws \RuntimeException After the clean-up, or after a Bulgarisation import.
	 */
	public static function rollback() {
		self::locked(
			function () {
				$state = self::state();
				if ( 'cleaned' === $state['phase'] ) {
					throw new \RuntimeException( 'The old data was removed by the clean-up: restore the database backup instead.' );
				}
				if ( 'woo_bg' === $state['source'] ) {
					throw new \RuntimeException( 'A Bulgarisation import has no 0.21 data to go back to.' );
				}
				Engine::with_number_lock(
					function () use ( $state ) {
						// First, under the number lock: no request gives a 16A number while the keys move back (Numbering re-reads the schema under it).
						$state['phase'] = 'rolling_back';
						self::save( $state );
						update_option( Engine::SCHEMA, 1, true );
						Engine::rollback( is_main_site() );
					}
				);
				$state          = self::fresh( 'nashenski' );
				$state['phase'] = 'rolled_back';
				self::save( $state );
				update_option( Engine::SCHEMA, 1, true );
				self::unschedule( self::JOB_BATCH );
				self::unschedule( self::JOB_CLEANUP );
				Engine::log( 'Data update rolled back.' );
			}
		);
	}

	/**
	 * Deletes the old data now, or schedules it for 30 days after the verify.
	 *
	 * @param bool $now Now.
	 * @return string cleaned or scheduled.
	 * @throws \RuntimeException When the update is not verified.
	 */
	public static function cleanup( $now ) {
		return self::locked(
			function () use ( $now ) {
				$state = self::state();
				if ( 'verified' !== $state['phase'] ) {
					throw new \RuntimeException( 'The data update is not verified, so the old data stays.' );
				}
				if ( ! $now ) {
					self::schedule( self::JOB_CLEANUP, (int) $state['verified'] + self::KEEP_DAYS * DAY_IN_SECONDS, true );
					return 'scheduled';
				}
				Engine::remove_old( is_main_site(), $state['source'] );
				$state['phase'] = 'cleaned';
				self::save( $state );
				self::unschedule( self::JOB_CLEANUP );
				Engine::log( 'Old data removed.' );
				return 'cleaned';
			}
		);
	}

	/**
	 * Action Scheduler job: batches for up to 20 seconds, then the next job (or verify).
	 */
	public static function batch_job() {
		try {
			if ( 'paused' === self::run( null, 0, Engine::BATCH, self::SECONDS ) ) {
				self::schedule( self::JOB_BATCH, time(), false );
			}
		} catch ( \RuntimeException $e ) {
			// The cursor stays: a later job resumes from it.
			self::schedule( self::JOB_BATCH, time() + 5 * MINUTE_IN_SECONDS, false );
		}
	}

	/**
	 * Action Scheduler job: the clean-up 30 days after the verify.
	 */
	public static function cleanup_job() {
		try {
			self::cleanup( true );
		} catch ( \RuntimeException $e ) {
			Engine::log( $e->getMessage(), 'error' );
		}
	}

	/**
	 * Schedules a single action in the plugin's group (the hook named in each call, for the contract scanner).
	 *
	 * @param string $hook  Hook.
	 * @param int    $time  When.
	 * @param bool   $check Skip when one is already pending or running.
	 */
	private static function schedule( $hook, $time, $check ) {
		// Before Action Scheduler is ready (the sync step at boot) nothing can be scheduled: resume() does it then.
		if ( ! did_action( 'action_scheduler_init' ) || ( $check && as_has_scheduled_action( $hook ) ) ) {
			return;
		}
		if ( self::JOB_BATCH === $hook ) {
			as_schedule_single_action( $time, self::JOB_BATCH, array(), 'nashenski' );
		} else {
			as_schedule_single_action( $time, self::JOB_CLEANUP, array(), 'nashenski' );
		}
	}

	/**
	 * Unschedules the actions of a hook.
	 *
	 * @param string $hook Hook.
	 */
	private static function unschedule( $hook ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Until the sync step runs, the options it writes read as it will write them (option and
	 * default_option filters), so prices and settings are right on the first front-end requests.
	 *
	 * @param string $source Source.
	 */
	private static function read_through( $source ) {
		self::$overlay = array_merge( Engine::overlay( $source, false ), Engine::overlay( $source, true ) );
		foreach ( array_keys( self::$overlay ) as $option ) {
			add_filter( 'option_' . $option, array( __CLASS__, 'read_option' ), 10, 2 );
			add_filter( 'default_option_' . $option, array( __CLASS__, 'read_option' ), 10, 2 );
		}
	}

	/**
	 * An option as the sync step will write it (until it runs).
	 *
	 * @param mixed  $value  Stored value or default.
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function read_option( $value, $option ) {
		return isset( self::$overlay[ $option ] ) ? Engine::overlaid( $value, self::$overlay[ $option ] ) : $value;
	}

	/**
	 * While the batches run, a missing new order or item meta key reads its old key (WooCommerce's
	 * meta getter filters, view context). A pattern key (a check answer per phone) is known only from
	 * the rows an order or item loads, so its getter filter is added then, once per key.
	 */
	private static function fallback() {
		$hooks    = array(
			'order' => array( 'woocommerce_order_get_', 'woocommerce_order_refund_get_' ),
			'item'  => array( 'woocommerce_order_item_get_' ),
		);
		$patterns = array();
		foreach ( Engine::meta_entries() as $old => $entry ) {
			foreach ( array_intersect_key( $hooks, array_flip( (array) $entry['scope'] ) ) as $scope => $prefixes ) {
				if ( str_contains( $old, '*' ) ) {
					$patterns[ $scope ][ $old ] = $entry['new'];
					continue;
				}
				foreach ( $prefixes as $prefix ) {
					add_filter( $prefix . $entry['new'], self::reader( $old ), 10, 2 );
				}
			}
		}
		foreach ( array_intersect_key(
			array(
				'order' => 'post',
				'item'  => 'order_item',
			),
			$patterns
		) as $scope => $type ) {
			add_filter(
				"woocommerce_data_store_wp_{$type}_read_meta",
				function ( $rows ) use ( $scope, $patterns, $hooks ) {
					foreach ( is_array( $rows ) ? $rows : array() as $row ) {
						$key = is_object( $row ) && isset( $row->meta_key ) ? (string) $row->meta_key : '';
						foreach ( isset( self::$learned[ $scope . $key ] ) ? array() : $patterns[ $scope ] as $old => $new ) {
							$parts = str_starts_with( $key, strstr( $old, '*', true ) ) ? Engine::match( $old, $key ) : null;
							if ( null !== $parts ) {
								self::$learned[ $scope . $key ] = true;
								foreach ( $hooks[ $scope ] as $prefix ) {
									add_filter( $prefix . Engine::fill( $new, $parts ), self::reader( $key ), 10, 2 );
								}
							}
						}
					}
					return $rows;
				}
			);
		}
	}

	/**
	 * Getter filter: the value under the old key when the new key has none.
	 *
	 * @param string $old Old key.
	 * @return \Closure
	 */
	private static function reader( $old ) {
		return function ( $value, $data ) use ( $old ) {
			if ( '' !== $value && null !== $value && array() !== $value ) {
				return $value;
			}
			return $data->get_meta( $old, ! is_array( $value ), 'edit' );
		};
	}

	/**
	 * Admin notice: progress while the update runs, a failed verify, and on Tools the clean-up and
	 * rollback buttons until the clean-up.
	 */
	public static function notice() {
		$screen = function_exists( 'get_current_screen' ) && get_current_screen() ? get_current_screen()->id : '';
		// Not on every screen: the Dashboard, Plugins, Tools and the WooCommerce screens (the plugin's are among them).
		$here = in_array( $screen, array( 'dashboard', 'plugins', 'tools' ), true ) || str_starts_with( $screen, 'woocommerce_page_' ) || ( function_exists( 'wc_get_screen_ids' ) && in_array( $screen, wc_get_screen_ids(), true ) );
		if ( ! $here || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$state = self::state();
		if ( in_array( $state['phase'], array( 'sync', 'batches' ), true ) ) {
			/* translators: %d: batches done */
			$text = sprintf( __( 'Nashenski Commerce is updating its stored data in the background (%d batches done). Document numbers and exports wait until it finishes.', 'nashenski-commerce' ), (int) $state['batches'] );
			echo '<div class="notice notice-info"><p>' . esc_html( $text ) . '</p></div>';
		} elseif ( 'failed' === $state['phase'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Nashenski Commerce could not verify its data update. Document numbers and exports wait until it passes. It tries again by itself up to three times, an hour apart; after that, run "wp nashenski upgrade run". Details are in WooCommerce > Status > Logs (nashenski-upgrade).', 'nashenski-commerce' ) . '</p></div>';
		} elseif ( 'verified' === $state['phase'] && 'tools' === $screen && current_user_can( 'activate_plugins' ) ) {
			/* translators: 1: date of the update, 2: date the old data is removed */
			$text = sprintf( __( 'Nashenski Commerce updated its stored data on %1$s. The old data is removed on %2$s.', 'nashenski-commerce' ), wp_date( get_option( 'date_format' ), (int) $state['verified'] ), wp_date( get_option( 'date_format' ), (int) $state['verified'] + self::KEEP_DAYS * DAY_IN_SECONDS ) );
			?>
			<div class="notice notice-info">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<p><?php echo esc_html( $text ); ?></p>
					<p>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
						<?php wp_nonce_field( self::ACTION ); ?>
						<button class="button" name="nashenski_upgrade_task" value="cleanup"><?php esc_html_e( 'Remove the old data now', 'nashenski-commerce' ); ?></button>
					</p>
					<?php // Two steps instead of a script confirm: the rollback button shows only after opening this. ?>
					<details>
						<summary><?php esc_html_e( 'Roll back the data update', 'nashenski-commerce' ); ?></summary>
						<p><?php esc_html_e( 'Put the data back under the old names, for the previous version of the plugin?', 'nashenski-commerce' ); ?></p>
						<p><button class="button" name="nashenski_upgrade_task" value="rollback"><?php esc_html_e( 'Roll back the data update', 'nashenski-commerce' ); ?></button></p>
					</details>
				</form>
			</div>
			<?php
		}
	}

	/**
	 * The clean-up and rollback buttons.
	 */
	public static function handle() {
		// Site-wide and lasting (a rollback pauses numbering, a clean-up ends the rollback path): plugin managers only, as the imports.
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$do = isset( $_POST['nashenski_upgrade_task'] ) ? sanitize_key( wp_unslash( $_POST['nashenski_upgrade_task'] ) ) : '';
		try {
			if ( 'cleanup' === $do ) {
				self::cleanup( true );
			} elseif ( 'rollback' === $do ) {
				self::rollback();
			}
		} catch ( \RuntimeException $e ) {
			Engine::log( $e->getMessage(), 'error' );
		}
		wp_safe_redirect( admin_url( 'tools.php' ) );
		exit;
	}
}
