<?php
/**
 * Tracker.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Carts;

defined( 'ABSPATH' ) || exit;

/**
 * Abandoned carts: keeps the carts that were not ordered in a table of the site's own, and sends up to
 * three reminders to a shopper who typed an email. The email is recorded at checkout even for a
 * logged-out shopper, so a cart is never tracked without a way to reach the owner of it.
 *
 * Reminders go out through the WooCommerce email "Abandoned cart reminder", so the owner edits the
 * subject and body in WooCommerce > Settings > Emails. Each reminder carries a link that refills the
 * cart and a single-use coupon made for that cart. Nothing leaves the site.
 *
 * FluentCart carts come into the same table through Fluent_Carts (session key "fct:" and the FluentCart
 * cart hash, which the row also keeps in fluent_cart): one list, one schedule, the same links. Their
 * reminders go out with wp_mail and the same texts, and name only the manual coupon.
 *
 * Cart row states: open (counts and can get reminders), recovered (an order was placed from it),
 * emptied (the shopper emptied the cart), unsubscribed (the shopper clicked the link in a reminder).
 * A row keeps its session key only while it is open, so each finished cart frees the key for the next one.
 *
 * The carts live in a table of the plugin's own, which WordPress has no API for: every query names the
 * table with %i and prepares its values. Reads go through the object cache (see cache_key()), and every
 * write clears them.
 */
class Tracker {
	const TABLE           = 'nashenski_carts';
	const DB_OPTION       = 'nashenski_carts_db_version';
	const DB_VERSION      = '3';
	const SEND_HOOK       = 'nashenski_job_carts_remind';
	const CLEAN_HOOK      = 'nashenski_job_carts_clean';
	const GROUP           = 'nashenski';
	const UNSUBSCRIBE_VAR = 'nashenski_unsubscribe';
	const RESUME_VAR      = 'nashenski_resume';
	const EMAIL_ID        = 'nashenski_abandoned_cart';

	/** Object cache group of the cart table reads, and how long one read is kept. */
	const CACHE_GROUP = 'nashenski_carts';
	const CACHE_TTL   = HOUR_IN_SECONDS;

	/** Option with the SHA-256 hashes of the unsubscribed emails: they outlive the cart rows, and no address is kept. */
	const UNSUBSCRIBED_OPTION = 'nashenski_carts_unsubscribed';

	/** Reminders are not sent between these hours (site time). */
	const QUIET_FROM = 22;
	const QUIET_TO   = 8;

	/** Rows handled per send run. */
	const BATCH = 100;

	/** Rows per page of a personal data export or erase. */
	const PRIVACY_PAGE = 100;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'unsubscribe' ) );
		add_action( 'template_redirect', array( __CLASS__, 'resume' ) );
		add_action( self::SEND_HOOK, array( __CLASS__, 'send_due' ) );
		add_action( self::CLEAN_HOOK, array( __CLASS__, 'clean_old' ) );
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'register_email' ) );
		// Old rows may exist with the feature off, so these are always on.
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_text' ) );

		if ( ! self::enabled() ) {
			return;
		}

		add_action( 'init', array( __CLASS__, 'install' ) );
		add_action( 'woocommerce_cart_updated', array( __CLASS__, 'record_cart' ) );
		// The Store API empties the cart without firing cart_updated, so the emptied hook is needed too.
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'mark_emptied' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'capture_from_checkout' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'capture_from_store_api' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'mark_recovered' ) );
		// The block checkout does not fire checkout_order_created.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mark_recovered' ) );
	}

	/**
	 * Registers the reminder as a WooCommerce email, so it is edited and sent the WooCommerce way.
	 *
	 * @param mixed $emails Emails.
	 */
	public static function register_email( $emails ) {
		$emails[ self::EMAIL_ID ] = new Reminder_Mail();

		return $emails;
	}

	/**
	 * Enabled.
	 *
	 * @return mixed
	 */
	public static function enabled() {
		return 'yes' === \Nashenski\Core\Settings::get( 'modules', 'carts' );
	}

	/**
	 * Table.
	 *
	 * @return mixed
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Hours after the last cart change for each reminder, from the setting (default 1, 24, 72).
	 * Up to three, sorted.
	 */
	public static function steps() {
		$hours = array_filter(
			array_map( 'floatval', explode( ',', (string) \Nashenski\Core\Settings::get( 'carts', 'remind_after_hours' ) ) ),
			function ( $hour ) {
				return $hour > 0;
			}
		);

		if ( ! $hours ) {
			$hours = array( 1, 24, 72 );
		}

		sort( $hours );

		return array_slice( array_values( $hours ), 0, 3 );
	}

	/**
	 * Retention days.
	 *
	 * @return mixed
	 */
	public static function retention_days() {
		$days = (int) \Nashenski\Core\Settings::get( 'carts', 'keep_days' );

		return $days > 0 ? $days : 90;
	}

	/**
	 * The discount types the auto coupon can use, as WooCommerce names them.
	 */
	public static function coupon_types() {
		return array(
			'percent'       => __( 'Percentage off', 'nashenski-commerce' ),
			'fixed_cart'    => __( 'Fixed amount off the cart', 'nashenski-commerce' ),
			'fixed_product' => __( 'Fixed amount off each product', 'nashenski-commerce' ),
		);
	}

	/**
	 * Creates the table, once per DB version, and schedules the send and clean-up jobs.
	 */
	public static function install() {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_key varchar(64) DEFAULT NULL,
			email varchar(190) NOT NULL DEFAULT '',
			first_name varchar(100) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			step varchar(20) NOT NULL DEFAULT 'cart',
			cart longtext NOT NULL,
			cart_total decimal(19,4) NOT NULL DEFAULT 0,
			currency varchar(10) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'open',
			token varchar(64) NOT NULL DEFAULT '',
			coupon_code varchar(120) NOT NULL DEFAULT '',
			coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
			emails_sent tinyint(3) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			last_activity datetime NOT NULL,
			last_email datetime DEFAULT NULL,
			fluent_cart varchar(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY session_key (session_key),
			KEY status_activity (status,last_activity),
			KEY token (token),
			KEY email (email)
		) {$charset};"
		);

		if ( function_exists( 'as_has_scheduled_action' ) ) {
			if ( ! as_has_scheduled_action( self::SEND_HOOK, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, self::SEND_HOOK, array(), self::GROUP );
			}

			if ( ! as_has_scheduled_action( self::CLEAN_HOOK, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEAN_HOOK, array(), self::GROUP );
			}
		}

		update_option( self::DB_OPTION, self::DB_VERSION );
	}

	/**
	 * Cache key of one read of the cart table. It ends with the time of the last write to the table,
	 * and every write deletes that time (`wp_cache_delete( 'last_changed', self::CACHE_GROUP )`), so no
	 * read is ever answered from before a write.
	 *
	 * @param mixed ...$args The read and its arguments.
	 * @return string
	 */
	private static function cache_key( ...$args ) {
		return md5( (string) wp_json_encode( $args ) ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
	}

	/**
	 * Session key.
	 *
	 * @return mixed
	 */
	private static function session_key() {
		return WC()->session ? (string) WC()->session->get_customer_id() : '';
	}

	/**
	 * The cart contents and totals as a row, ready to insert or merge into an update. Each item keeps
	 * its product and variation ids, so a reminder link can put the very same items back in the cart.
	 */
	private static function cart_data() {
		$items = array();

		if ( WC()->cart && ! WC()->cart->is_empty() ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$product = $item['data'];
				$items[] = array(
					'name'         => $product->get_name(),
					'quantity'     => (int) $item['quantity'],
					'total'        => (float) $item['line_total'],
					'url'          => $product->get_permalink(),
					'product_id'   => (int) $item['product_id'],
					'variation_id' => (int) $item['variation_id'],
					'variation'    => isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array(),
				);
			}
		}

		return array(
			'cart'          => wp_json_encode( $items ),
			'cart_total'    => ( WC()->cart && ! WC()->cart->is_empty() ) ? (float) WC()->cart->get_total( 'edit' ) : 0,
			'currency'      => get_woocommerce_currency(),
			'last_activity' => current_time( 'mysql', true ),
		);
	}

	/**
	 * Saves the cart on every change. An emptied cart stops being tracked.
	 */
	public static function record_cart() {
		$key = self::session_key();

		if ( '' === $key || ! WC()->cart ) {
			return;
		}

		global $wpdb;
		$table = self::table();

		if ( WC()->cart->is_empty() ) {
			// WooCommerce fires cart_updated on every page view of a visitor with an empty cart: write only when this session has a cart row.
			$has_session = ! is_callable( array( WC()->session, 'has_session' ) ) || WC()->session->has_session();

			if ( $has_session && self::session_row( $key ) ) {
				self::mark_emptied();
			}

			return;
		}

		$id = self::session_row( $key );

		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->update( $table, self::cart_data(), array( 'id' => (int) $id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->insert(
				$table,
				self::cart_data() + array(
					'session_key' => $key,
					'status'      => 'open',
					'step'        => 'cart',
					'token'       => wp_generate_password( 32, false ),
					'created_at'  => current_time( 'mysql', true ),
				)
			);
		}

		wp_cache_delete( 'last_changed', self::CACHE_GROUP );
	}

	/**
	 * The id of the cart row of a session, 0 when it has none.
	 *
	 * @param string $key Session key.
	 * @return int
	 */
	public static function session_row( $key ) {
		global $wpdb;

		$cache = self::cache_key( 'session', $key );
		$id    = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE session_key = %s', self::table(), $key ) );
			wp_cache_set( $cache, $id, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return (int) $id;
	}

	/**
	 * The shopper emptied the cart: it is no longer tracked, so its reminders stop.
	 * An order placed from the cart is marked recovered first, so this does nothing after it.
	 * Logging out also empties the cart, but keeps the saved one ($clear_persistent_cart false): that cart is still open.
	 *
	 * @param bool $clear_persistent_cart Clear persistent cart.
	 */
	public static function mark_emptied( $clear_persistent_cart = true ) {
		$key = self::session_key();

		if ( '' === $key || ! $clear_persistent_cart ) {
			return;
		}

		self::close_open( $key, 'emptied' );
	}

	/**
	 * Closes the open cart of a session: it gets its final status and frees the session key.
	 *
	 * @param string $key    Session key.
	 * @param string $status New status: emptied or recovered.
	 */
	public static function close_open( $key, $status ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, session_key = NULL WHERE session_key = %s AND status = %s', self::table(), $status, $key, 'open' ) );
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );
	}

	/**
	 * Saves a cart by its session key: updates the open row, or makes one when $create. Used for the
	 * FluentCart carts (Fluent_Carts).
	 *
	 * @param string $key    Session key.
	 * @param array  $fields Columns to write.
	 * @param bool   $create Make a row when the key has none.
	 * @return bool Whether a row was written.
	 */
	public static function record( $key, $fields, $create ) {
		global $wpdb;

		$id = self::session_row( $key );

		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->update( self::table(), $fields, array( 'id' => $id ) );
		} elseif ( $create ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->insert(
				self::table(),
				$fields + array(
					'session_key' => $key,
					'status'      => 'open',
					'step'        => 'cart',
					'token'       => wp_generate_password( 32, false ),
					'created_at'  => current_time( 'mysql', true ),
				)
			);
		} else {
			return false;
		}

		wp_cache_delete( 'last_changed', self::CACHE_GROUP );

		return true;
	}

	/**
	 * One more reminder was sent for the cart.
	 *
	 * @param int $id Row id.
	 */
	private static function count_reminder( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET emails_sent = emails_sent + 1, last_email = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), (int) $id ) );
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );
	}

	/**
	 * Classic checkout sends the whole form on every change (the field values arrive as one string).
	 *
	 * @param mixed $post_data Post data.
	 */
	public static function capture_from_checkout( $post_data ) {
		parse_str( (string) $post_data, $data );

		self::save_contact(
			isset( $data['billing_email'] ) ? $data['billing_email'] : '',
			isset( $data['billing_first_name'] ) ? $data['billing_first_name'] : '',
			isset( $data['billing_phone'] ) ? $data['billing_phone'] : '',
			'checkout'
		);
	}

	/**
	 * The block checkout sends the billing address with each update.
	 *
	 * @param mixed $customer Customer.
	 * @param mixed $request  Request.
	 */
	public static function capture_from_store_api( $customer, $request ) {
		$billing = $request->get_param( 'billing_address' );

		if ( ! is_array( $billing ) ) {
			return;
		}

		self::save_contact(
			isset( $billing['email'] ) ? $billing['email'] : '',
			isset( $billing['first_name'] ) ? $billing['first_name'] : '',
			isset( $billing['phone'] ) ? $billing['phone'] : '',
			'checkout'
		);
	}

	/**
	 * Keeps the email the shopper typed at checkout. A logged-out shopper has no account, so if no row
	 * was recorded yet the cart is stored right here; the email is never dropped just because the cart
	 * did not change before checkout.
	 *
	 * @param mixed $email Email.
	 * @param mixed $name  Name.
	 * @param mixed $phone Phone.
	 * @param mixed $step  Step.
	 */
	private static function save_contact( $email, $name, $phone, $step ) {
		$key   = self::session_key();
		$email = sanitize_email( (string) $email );

		if ( '' === $key || ! is_email( $email ) ) {
			return;
		}

		global $wpdb;
		$table = self::table();

		$cache = self::cache_key( 'open_session', $key );
		$id    = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE session_key = %s AND status = %s', $table, $key, 'open' ) );
			wp_cache_set( $cache, $id, self::CACHE_GROUP, self::CACHE_TTL );
		}

		$contact = array(
			'email'      => $email,
			'first_name' => sanitize_text_field( (string) $name ),
			'phone'      => sanitize_text_field( (string) $phone ),
			'step'       => sanitize_key( $step ),
		);

		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->update( $table, $contact, array( 'id' => (int) $id ) );
		} else {
			// No open row for this session: make one from the current cart so the email is kept.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->insert(
				$table,
				self::cart_data() + $contact + array(
					'session_key' => $key,
					'status'      => 'open',
					'token'       => wp_generate_password( 32, false ),
					'created_at'  => current_time( 'mysql', true ),
				)
			);
		}

		wp_cache_delete( 'last_changed', self::CACHE_GROUP );
	}

	/**
	 * An order was placed from this session's cart (checkout, or a quick order from the cart).
	 */
	public static function mark_recovered() {
		$key = self::session_key();

		// Quick order calls this too, and the table only exists once the feature was turned on.
		if ( '' === $key || ! get_option( self::DB_OPTION ) ) {
			return;
		}

		self::close_open( $key, 'recovered' );
	}

	/**
	 * Sends the reminders that are due. Runs every 15 minutes through Action Scheduler.
	 */
	public static function send_due() {
		if ( ! self::enabled() ) {
			return;
		}

		$hour = (int) current_time( 'G' );

		if ( $hour >= self::QUIET_FROM || $hour < self::QUIET_TO ) {
			return;
		}

		global $wpdb;
		$table = self::table();
		$steps = self::steps();
		// The last change before which each reminder (first, second, third) is due; only due rows fill the batch.
		$until = array_map( fn( $hours ) => gmdate( 'Y-m-d H:i:s', (int) ( time() - $hours * HOUR_IN_SECONDS ) ), array_pad( $steps, 3, max( $steps ) ) );
		$cache = self::cache_key( 'due', count( $steps ), $until );
		$rows  = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $rows ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE status = %s AND email <> %s AND emails_sent < %d
				AND last_activity <= CASE emails_sent WHEN 0 THEN %s WHEN 1 THEN %s ELSE %s END
				AND email NOT IN (SELECT email FROM %i WHERE status = %s) ORDER BY last_activity LIMIT %d',
					$table,
					'open',
					'',
					count( $steps ),
					$until[0],
					$until[1],
					$until[2],
					$table,
					'unsubscribed',
					self::BATCH
				)
			);
			wp_cache_set( $cache, $rows, self::CACHE_GROUP, self::CACHE_TTL );
		}

		foreach ( (array) $rows as $row ) {
			// Each reminder waits its own number of hours after the last cart change.
			// ponytail: the wait runs from the last cart change, not the first abandonment; add a column when that matters.
			$due = strtotime( $row->last_activity . ' UTC' ) + $steps[ (int) $row->emails_sent ] * HOUR_IN_SECONDS;

			// Unsubscribed earlier, and that cart row is already cleaned up: this cart gets the status too.
			if ( self::is_unsubscribed( $row->email ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
				$wpdb->update(
					$table,
					array(
						'status'      => 'unsubscribed',
						'session_key' => null,
					),
					array( 'id' => (int) $row->id )
				);
				wp_cache_delete( 'last_changed', self::CACHE_GROUP );
				continue;
			}

			if ( time() < $due || ! self::send( $row ) ) {
				continue;
			}

			self::count_reminder( $row->id );
		}
	}

	/**
	 * Sends one reminder now, whatever the schedule says. Used by the "Send reminder" button.
	 *
	 * @param mixed $id Id.
	 */
	public static function send_now( $id ) {
		$row = self::get_row( $id );

		// Only open carts: a shopper who ordered, emptied the cart or unsubscribed is not reminded, not even by hand.
		if ( ! $row || 'open' !== $row->status || ! is_email( $row->email ) || self::is_unsubscribed( $row->email ) ) {
			return false;
		}

		if ( ! self::send( $row ) ) {
			return false;
		}

		self::count_reminder( $row->id );

		return true;
	}

	/**
	 * Sends one reminder through WooCommerce's email "Abandoned cart reminder". Returns true when the
	 * mailer took it.
	 *
	 * @param mixed $row Row.
	 */
	private static function send( $row ) {
		$coupon = self::coupon_for( $row );
		$data   = self::email_data( $row, $coupon );

		if ( ! empty( $row->fluent_cart ) ) {
			return Fluent_Carts::send( $row, $data );
		}

		$mailer = function_exists( 'WC' ) && WC()->mailer() ? WC()->mailer() : null;

		if ( $mailer && isset( $mailer->emails[ self::EMAIL_ID ] ) && $mailer->emails[ self::EMAIL_ID ] instanceof Reminder_Mail ) {
			return (bool) $mailer->emails[ self::EMAIL_ID ]->send_reminder( $row, $data );
		}

		// Another plugin removed the email: nothing goes out, and the screen says the reminder failed.
		return false;
	}

	/**
	 * The values the placeholders take in a reminder.
	 *
	 * @param mixed $row    Row.
	 * @param mixed $coupon Coupon.
	 */
	public static function email_data( $row, $coupon = null ) {
		$coupon = null === $coupon ? self::coupon_for( $row ) : $coupon;
		$items  = json_decode( (string) $row->cart, true );
		$lines  = array();

		foreach ( (array) $items as $item ) {
			$lines[] = sprintf( '- %s x %d', isset( $item['name'] ) ? $item['name'] : '', isset( $item['quantity'] ) ? (int) $item['quantity'] : 1 );
		}

		$total = self::price( $row->cart_total, $row->currency );

		return array(
			// The name is typed by anyone at checkout: no web addresses in a mail the shop sends.
			'name'             => '' !== \Nashenski\Core\Text::without_links( $row->first_name ) ? \Nashenski\Core\Text::without_links( $row->first_name ) : __( 'there', 'nashenski-commerce' ),
			'items'            => implode( "\n", $lines ),
			'cart_total'       => $total,
			'coupon'           => $coupon,
			'coupon_line'      => '' !== $coupon
				/* translators: %s: coupon code */
				? sprintf( __( 'Use the code %s when you order. It works once.', 'nashenski-commerce' ), $coupon )
				: '',
			'resume_link'      => add_query_arg( self::RESUME_VAR, $row->token, home_url( '/' ) ),
			'unsubscribe_link' => add_query_arg( self::UNSUBSCRIBE_VAR, $row->token, home_url( '/' ) ),
			'cart_url'         => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
			'site_title'       => get_bloginfo( 'name' ),
			'email'            => $row->email,
		);
	}

	/**
	 * An amount as plain text in the shop's price format: WooCommerce's when it is active, else
	 * FluentCart's (FluentCart-only shops).
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function price( $amount, $currency = '' ) {
		if ( function_exists( 'wc_price' ) ) {
			$html = wc_price( (float) $amount, '' !== (string) $currency ? array( 'currency' => (string) $currency ) : array() );
		} elseif ( class_exists( \FluentCart\App\Helpers\Helper::class ) ) {
			$html = \FluentCart\App\Helpers\Helper::toDecimal( (int) round( (float) $amount * 100 ) );
		} else {
			$html = number_format_i18n( (float) $amount, 2 ) . ' ' . $currency;
		}

		return trim( html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * The default subject, heading and body of a reminder, with the placeholders in braces.
	 *
	 * @return string[]
	 */
	public static function reminder_texts() {
		return array(
			/* translators: %s: site name (the {site_title} placeholder) */
			'subject' => __( 'You left items in your cart at {site_title}', 'nashenski-commerce' ),
			'heading' => __( 'You left something in your cart', 'nashenski-commerce' ),
			'message' => sprintf(
				/* translators: 1: link back to the cart, 2: link that stops the emails. The words in braces are filled in when the email is sent. */
				__( "Hello {name},\n\nYou left these items in your cart:\n\n{items}\n\nTotal: {cart_total}\n\n{coupon_line}\n\n%1\$s\n\nDo not want these emails? %2\$s", 'nashenski-commerce' ),
				'<a href="{resume_link}">' . esc_html__( 'Go back to your cart', 'nashenski-commerce' ) . '</a>',
				'<a href="{unsubscribe_link}">' . esc_html__( 'Unsubscribe here', 'nashenski-commerce' ) . '</a>'
			),
		);
	}

	/**
	 * The coupon code to name in a reminder. With auto coupons on, the cart gets its own single-use
	 * coupon, made once and kept on the row. Otherwise the manually saved code is used.
	 *
	 * @param mixed $row Row.
	 */
	public static function coupon_for( $row ) {
		// The automatic coupon is a WooCommerce coupon, which a FluentCart checkout does not take.
		if ( ! empty( $row->fluent_cart ) ) {
			return self::manual_coupon();
		}

		$amount = (float) str_replace( ',', '.', (string) \Nashenski\Core\Settings::get( 'carts', 'coupon_amount' ) );

		if ( 'yes' !== \Nashenski\Core\Settings::get( 'carts', 'coupon_auto' ) || $amount <= 0 ) {
			return self::manual_coupon();
		}

		$code = isset( $row->coupon_code ) ? trim( (string) $row->coupon_code ) : '';

		// A code kept on the row is only trusted while the coupon behind it exists. A row saved by an
		// older build can carry a code that was never created, and naming such a code would leave the
		// shopper with something WooCommerce does not know, so it is replaced by a real coupon.
		if ( '' !== $code && self::coupon_exists( $code ) ) {
			return $code;
		}

		return self::create_coupon( $row, $amount );
	}

	/**
	 * Whether WooCommerce has a coupon with this code.
	 *
	 * @param mixed $code Code.
	 */
	private static function coupon_exists( $code ) {
		if ( '' === $code ) {
			return false;
		}

		// Without the lookup the stored code is the only evidence there is, so it is kept as it was.
		if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
			return true;
		}

		return (int) wc_get_coupon_id_by_code( $code ) > 0;
	}

	/**
	 * Manual coupon.
	 *
	 * @return mixed
	 */
	public static function manual_coupon() {
		return sanitize_text_field( (string) \Nashenski\Core\Settings::get( 'carts', 'coupon_code' ) );
	}

	/**
	 * Create coupon.
	 *
	 * @param mixed $row    Row.
	 * @param mixed $amount Amount.
	 * @return mixed
	 */
	private static function create_coupon( $row, $amount ) {
		if ( ! class_exists( 'WC_Coupon' ) ) {
			return self::manual_coupon();
		}

		try {
			$code   = 'NASH-' . strtoupper( wp_generate_password( 8, false, false ) );
			$coupon = new \WC_Coupon();

			$coupon->set_code( $code );
			$coupon->set_discount_type( \Nashenski\Core\Settings::choice( 'carts', 'coupon_type', self::coupon_types() ) );
			$coupon->set_amount( $amount );
			$coupon->set_usage_limit( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			$coupon->set_individual_use( true );

			if ( is_email( $row->email ) ) {
				$coupon->set_email_restrictions( array( $row->email ) );
			}

			$days = (int) \Nashenski\Core\Settings::get( 'carts', 'coupon_valid_days' );

			if ( $days > 0 ) {
				$coupon->set_date_expires( time() + $days * DAY_IN_SECONDS );
			}

			/* translators: %s: shopper's email */
			$coupon->set_description( sprintf( __( 'Abandoned cart coupon for %s', 'nashenski-commerce' ), $row->email ) );
			$saved = $coupon->save();

			// Nothing is remembered for the row unless the coupon really exists in WooCommerce, so a
			// reminder can never name a code that was not created.
			if ( ! $saved || $coupon->get_id() <= 0 ) {
				return '';
			}

			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->update(
				self::table(),
				array(
					'coupon_code' => $code,
					'coupon_id'   => (int) $coupon->get_id(),
				),
				array( 'id' => (int) $row->id )
			);
			wp_cache_delete( 'last_changed', self::CACHE_GROUP );

			$row->coupon_code = $code;

			return $code;
		} catch ( \Exception $e ) {
			return '';
		}
	}

	/**
	 * Registers the two links of a reminder email as public query vars, so WordPress parses them.
	 *
	 * @param array $vars Public query vars.
	 * @return array
	 */
	public static function query_vars( $vars ) {
		$vars[] = self::RESUME_VAR;
		$vars[] = self::UNSUBSCRIBE_VAR;

		return $vars;
	}

	/**
	 * The link in a reminder that refills the cart from the row and applies its coupon.
	 */
	public static function resume() {
		// A link in an email cannot carry a nonce (guests, days later): the cart's secret token is the check.
		$token = get_query_var( self::RESUME_VAR );

		if ( '' === $token ) {
			return;
		}

		$token = is_scalar( $token ) ? sanitize_text_field( (string) $token ) : '';
		$row   = null;

		if ( '' !== $token && get_option( self::DB_OPTION ) ) {
			global $wpdb;

			$cache = self::cache_key( 'token', $token );
			$row   = wp_cache_get( $cache, self::CACHE_GROUP );

			if ( false === $row ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', self::table(), $token ) );
				wp_cache_set( $cache, $row, self::CACHE_GROUP, self::CACHE_TTL );
			}
		}

		// A FluentCart cart opens again in FluentCart's checkout.
		if ( $row && ! empty( $row->fluent_cart ) && \Nashenski\Store\Shops::has_fluent() ) {
			wp_safe_redirect( Fluent_Carts::resume_url( $row ) );
			exit;
		}

		// A link we cannot use goes to the home page: with a registered query var in the address WordPress would show the posts list, not the static front page.
		if ( ! $row || ! empty( $row->fluent_cart ) || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		if ( ! WC()->cart->is_empty() ) {
			WC()->cart->empty_cart();
		}

		$added = 0;

		foreach ( (array) json_decode( (string) $row->cart, true ) as $item ) {
			$product_id   = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$variation_id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			$variation    = isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array();
			$quantity     = isset( $item['quantity'] ) ? max( 1, (int) $item['quantity'] ) : 1;

			if ( $product_id && WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation ) ) {
				++$added;
			}
		}

		$coupon = sanitize_text_field( (string) $row->coupon_code );

		if ( $added && '' !== $coupon ) {
			WC()->cart->apply_coupon( $coupon );
		}

		WC()->session->set_customer_session_cookie( true );

		if ( $added ) {
			wc_add_notice( __( 'We put the items back in your cart.', 'nashenski-commerce' ), 'success' );
		} else {
			wc_add_notice( __( 'The items from the reminder are no longer available.', 'nashenski-commerce' ), 'error' );
		}

		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	/**
	 * The one-click link in a reminder. Stops all reminders to that email.
	 */
	public static function unsubscribe() {
		// A link in an email cannot carry a nonce (guests, days later): the cart's secret token is the check.
		$token = get_query_var( self::UNSUBSCRIBE_VAR );

		if ( '' === $token ) {
			return;
		}

		$token = is_scalar( $token ) ? sanitize_text_field( (string) $token ) : '';

		// Not usable (feature never set up): to the home page, see resume().
		if ( '' === $token || ! get_option( self::DB_OPTION ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		global $wpdb;
		$table = self::table();
		$cache = self::cache_key( 'token_email', $token );
		$email = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$email = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT email FROM %i WHERE token = %s', $table, $token ) );
			wp_cache_set( $cache, $email, self::CACHE_GROUP, self::CACHE_TTL );
		}

		if ( $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, session_key = NULL WHERE (email = %s AND status = %s) OR token = %s', $table, 'unsubscribed', $email, 'open', $token ) );
			wp_cache_delete( 'last_changed', self::CACHE_GROUP );

			// The row is deleted after the retention period; the hash keeps the email unsubscribed.
			$hashes = (array) get_option( self::UNSUBSCRIBED_OPTION, array() );

			if ( ! in_array( self::email_hash( $email ), $hashes, true ) ) {
				$hashes[] = self::email_hash( $email );
				update_option( self::UNSUBSCRIBED_OPTION, $hashes, false );
			}
		}

		// The same answer whether or not the token exists, so the link reveals nothing.
		wp_die(
			esc_html__( 'You will not get more reminders from this shop.', 'nashenski-commerce' ),
			esc_html__( 'Unsubscribed', 'nashenski-commerce' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * The hash an unsubscribed email is remembered by.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	private static function email_hash( $email ) {
		return hash( 'sha256', strtolower( trim( (string) $email ) ) );
	}

	/**
	 * Whether the email unsubscribed from the reminders, also after its cart rows were deleted.
	 *
	 * @param string $email Email.
	 * @return bool
	 */
	public static function is_unsubscribed( $email ) {
		return in_array( self::email_hash( $email ), (array) get_option( self::UNSUBSCRIBED_OPTION, array() ), true );
	}

	/**
	 * Deletes carts whose last change is older than the retention setting. Runs even with the feature off.
	 * Unsubscribed rows go too: UNSUBSCRIBED_OPTION keeps their emails unsubscribed.
	 */
	public static function clean_old() {
		if ( ! get_option( self::DB_OPTION ) ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE last_activity < %s',
				self::table(),
				gmdate( 'Y-m-d H:i:s', time() - self::retention_days() * DAY_IN_SECONDS )
			)
		);
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );
	}

	/**
	 * Adds the abandoned carts to Tools > Export Personal Data.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['nashenski-abandoned-carts'] = array(
			'exporter_friendly_name' => __( 'Abandoned carts', 'nashenski-commerce' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);

		return $exporters;
	}

	/**
	 * Adds the abandoned carts to Tools > Erase Personal Data.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['nashenski-abandoned-carts'] = array(
			'eraser_friendly_name' => __( 'Abandoned carts', 'nashenski-commerce' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);

		return $erasers;
	}

	/**
	 * One page of the carts of an email address, for the personal data export.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array
	 */
	public static function export_personal_data( $email, $page = 1 ) {
		global $wpdb;

		// No table yet: the feature was never turned on.
		$offset = ( max( 1, (int) $page ) - 1 ) * self::PRIVACY_PAGE;
		$cache  = self::cache_key( 'export', $email, $offset );
		$rows   = get_option( self::DB_OPTION ) ? wp_cache_get( $cache, self::CACHE_GROUP ) : array();

		if ( false === $rows ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id LIMIT %d OFFSET %d', self::table(), $email, self::PRIVACY_PAGE, $offset ) );
			wp_cache_set( $cache, $rows, self::CACHE_GROUP, self::CACHE_TTL );
		}

		$fields = array(
			'email'         => __( 'Email', 'nashenski-commerce' ),
			'first_name'    => __( 'First name', 'nashenski-commerce' ),
			'phone'         => __( 'Phone', 'nashenski-commerce' ),
			'cart'          => __( 'Cart', 'nashenski-commerce' ),
			'cart_total'    => __( 'Cart total', 'nashenski-commerce' ),
			'currency'      => __( 'Currency', 'nashenski-commerce' ),
			'status'        => __( 'Status', 'nashenski-commerce' ),
			'created_at'    => __( 'Created', 'nashenski-commerce' ),
			'last_activity' => __( 'Last activity', 'nashenski-commerce' ),
		);
		$data   = array();

		foreach ( (array) $rows as $row ) {
			$values = array();

			foreach ( $fields as $key => $name ) {
				$values[] = array(
					'name'  => $name,
					'value' => (string) ( $row->$key ?? '' ),
				);
			}

			$data[] = array(
				'group_id'    => 'nashenski-abandoned-carts',
				'group_label' => __( 'Abandoned carts', 'nashenski-commerce' ),
				'item_id'     => 'nashenski-cart-' . $row->id,
				'data'        => $values,
			);
		}

		return array(
			'data' => $data,
			'done' => count( $data ) < self::PRIVACY_PAGE,
		);
	}

	/**
	 * Deletes up to one page of the carts of an email address, for the personal data eraser, with
	 * their reminder coupons (they name the email). A coupon already used on an order is kept for
	 * the store's accounts. The next page starts again from the first remaining row, so the page
	 * number is not needed.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public static function erase_personal_data( $email ) {
		global $wpdb;

		$coupons  = array();
		$removed  = 0;
		$retained = false;

		// No table yet: the feature was never turned on.
		if ( get_option( self::DB_OPTION ) ) {
			$cache   = self::cache_key( 'coupons', $email );
			$coupons = wp_cache_get( $cache, self::CACHE_GROUP );

			if ( false === $coupons ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
				$coupons = $wpdb->get_col( $wpdb->prepare( 'SELECT coupon_id FROM %i WHERE email = %s ORDER BY id LIMIT %d', self::table(), $email, self::PRIVACY_PAGE ) );
				wp_cache_set( $cache, $coupons, self::CACHE_GROUP, self::CACHE_TTL );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$removed = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s ORDER BY id LIMIT %d', self::table(), $email, self::PRIVACY_PAGE ) );
			wp_cache_delete( 'last_changed', self::CACHE_GROUP );
		}

		foreach ( array_filter( array_map( 'absint', (array) $coupons ) ) as $coupon_id ) {
			if ( ! class_exists( 'WC_Coupon' ) || 'shop_coupon' !== get_post_type( $coupon_id ) ) {
				continue;
			}

			$coupon = new \WC_Coupon( $coupon_id );

			if ( $coupon->get_usage_count() > 0 ) {
				$retained = true;
			} else {
				$removed += (int) $coupon->delete( true );
			}
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'Cart reminder coupons already used on an order are kept for the store\'s accounts.', 'nashenski-commerce' ) ) : array(),
			'done'           => count( (array) $coupons ) < self::PRIVACY_PAGE,
		);
	}

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy).
	 */
	public static function privacy_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$lines = array(
			__( 'When abandoned carts are on, the store keeps the email, first name, phone and cart of shoppers who start the checkout and do not order. They are used only to send cart reminder emails.', 'nashenski-commerce' ),
			__( 'A reminder coupon is made for the email of its cart and is deleted with the cart\'s personal data, unless it was already used on an order.', 'nashenski-commerce' ),
			/* translators: %d: number of days */
			sprintf( __( 'A cart is deleted %d days after its last change.', 'nashenski-commerce' ), self::retention_days() ),
			__( 'When a shopper unsubscribes from the reminders, the store keeps a code made from the email, not the email itself, so no reminder goes to it again.', 'nashenski-commerce' ),
			__( 'The courier the customer chooses (Econt, Speedy, BOX NOW or Pigeon Express) gets the delivery details when a delivery price or a waybill is made: name, phone, address, office or locker, the parcel and the cash on delivery amount.', 'nashenski-commerce' ),
			__( 'When the customer opens the office map at checkout, the map page of Econt or Speedy loads with the town of the delivery. The Speedy map uses Google Maps.', 'nashenski-commerce' ),
			__( 'When the store turns on customer checks, the phone number of the order is sent to the services it chose: nekorekten.com, Connectix or NepoStop. A report the store sends to nekorekten.com carries the name, phone and email of that order.', 'nashenski-commerce' ),
			__( 'A VAT number a company types at checkout is sent to the VIES service of the European Commission to be checked.', 'nashenski-commerce' ),
			__( 'When the store turns on the company lookup, the EIK a company types at checkout is sent to CompanyBook to fill in the company details.', 'nashenski-commerce' ),
			__( 'Nothing is sent to nashenski.com, the plugin author\'s site. Only the plugin\'s help page in the admin links to it.', 'nashenski-commerce' ),
		);

		wp_add_privacy_policy_content( 'Nashenski Commerce', '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>' );
	}

	// The read and write helpers the WooCommerce > Abandoned carts screen uses.

	/**
	 * Gets one cart row.
	 *
	 * @param int $id Row id.
	 * @return object|null
	 */
	public static function get_row( $id ) {
		global $wpdb;

		$cache = self::cache_key( 'row', (int) $id );
		$row   = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ) );
			wp_cache_set( $cache, $row, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $row;
	}

	/**
	 * A page of carts, newest first, optionally only one status.
	 *
	 * @param string $status Status.
	 * @param int    $limit  Limit.
	 * @param int    $offset Offset.
	 */
	public static function get_rows( $status = '', $limit = 20, $offset = 0 ) {
		global $wpdb;

		$cache = self::cache_key( 'rows', $status, (int) $limit, (int) $offset );
		$rows  = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $rows ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ( %s = %s OR status = %s ) ORDER BY last_activity DESC LIMIT %d OFFSET %d', self::table(), $status, '', $status, $limit, $offset ) );
			wp_cache_set( $cache, $rows, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $rows;
	}

	/**
	 * Count rows.
	 *
	 * @param string $status Status.
	 * @return mixed
	 */
	public static function count_rows( $status = '' ) {
		global $wpdb;

		$cache = self::cache_key( 'count', $status );
		$count = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ( %s = %s OR status = %s )', self::table(), $status, '', $status ) );
			wp_cache_set( $cache, $count, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return (int) $count;
	}

	/**
	 * The value of the open carts, for the summary line.
	 */
	public static function open_value() {
		global $wpdb;

		$cache = self::cache_key( 'open_value' );
		$value = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( false === $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
			$value = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(cart_total),0) FROM %i WHERE status = %s', self::table(), 'open' ) );
			wp_cache_set( $cache, $value, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return (float) $value;
	}

	/**
	 * Counts per status, for the summary row: array( 'open' => 3, ... ).
	 */
	public static function counts_by_status() {
		global $wpdb;

		$cache  = self::cache_key( 'counts' );
		$counts = wp_cache_get( $cache, self::CACHE_GROUP );

		if ( is_array( $counts ) ) {
			return $counts;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS found FROM %i GROUP BY status', self::table() ) );
		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ $row->status ] = (int) $row->found;
		}

		wp_cache_set( $cache, $counts, self::CACHE_GROUP, self::CACHE_TTL );

		return $counts;
	}

	/**
	 * Update contact.
	 *
	 * @param mixed $id    Id.
	 * @param mixed $email Email.
	 * @param mixed $name  Name.
	 * @param mixed $phone Phone.
	 * @return mixed
	 */
	public static function update_contact( $id, $email, $name, $phone ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$updated = (bool) $wpdb->update(
			self::table(),
			array(
				'email'      => sanitize_email( (string) $email ),
				'first_name' => sanitize_text_field( (string) $name ),
				'phone'      => sanitize_text_field( (string) $phone ),
			),
			array( 'id' => (int) $id )
		);
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );

		return $updated;
	}

	/**
	 * Delete row.
	 *
	 * @param mixed $id Id.
	 * @return mixed
	 */
	public static function delete_row( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$deleted = (bool) $wpdb->delete( self::table(), array( 'id' => (int) $id ) );
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );

		return $deleted;
	}

	/**
	 * Deletes cart rows.
	 *
	 * @param int[] $ids Row ids.
	 * @return int Rows removed.
	 */
	public static function delete_rows( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );

		if ( ! $ids ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own carts table; WordPress has no API for it.
		$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table() ), $ids ) ) );
		wp_cache_delete( 'last_changed', self::CACHE_GROUP );

		return $deleted;
	}
}
