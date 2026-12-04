<?php
/**
 * Document storage.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Documents;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Order documents (PDF) and accounting exports (NRA XML, Delta TXT) hold customer data, so they are
 * kept in a private uploads folder and handed out only through download(), which checks who asks.
 *
 * The folder name has a random part: Apache and LiteSpeed obey the .htaccess in it, and on nginx
 * the path is not guessable and is never sent to the browser.
 */
class Storage {
	const DIR_OPTION           = 'nashenski_documents_dir';
	const MIGRATE_HOOK         = 'nashenski_job_documents_move';
	const MIGRATE_BATCH        = 50;
	const MIGRATE_OPTION       = 'nashenski_documents_migration';
	const CLEANUP_HOOK         = 'nashenski_delete_receipts';
	const CLEANUP_OPTION       = 'nashenski_documents[receipts_keep_days]';
	const CLEANUP_BATCH        = 100;
	const RECEIPT_DELETED_META = '_nashenski_order_document_deleted';
	const EXPORT_UNTIL_META    = '_nashenski_export_until';
	const EXPORT_CLEANUP_HOOK  = 'nashenski_delete_export_files';
	const EXPORT_DAYS          = 7;
	const WAIT_HOOK            = 'nashenski_job_documents_wait'; // A document step that waited for the data update (Order_Files::after_update()).
	const WAIT_OPTION          = 'nashenski_state_documents_wait_'; // Prefix of the option a waiting step keeps until it has run (Order_Files::requeue()).

	/** The admin-post action of the download links, and their nonce action. */
	const ACTION = 'nashenski_document';

	/**
	 * The folder documents were public in before 0.11.1.
	 */
	const LEGACY_SUBDIR = 'nashenski';

	/**
	 * Public folders documents were in: ours before 0.11.1, and Bulgarisation's (4.x and 5.x), whose
	 * documents the import takes over.
	 */
	const LEGACY_SUBDIRS         = array( 'nashenski', 'woo-bg', 'bulgarisation' );
	const MIGRATE_VERSION_OPTION = 'nashenski_documents_migration_version';
	const MIGRATE_VERSION        = 2;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'download' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'download' ) );
		add_action( self::MIGRATE_HOOK, array( __CLASS__, 'migrate_batch' ) );
		add_action( 'init', array( __CLASS__, 'schedule_migration' ), 20 );
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'delete_receipts' ) );
		add_action( self::EXPORT_CLEANUP_HOOK, array( __CLASS__, 'delete_export_files' ) );
		add_action( self::WAIT_HOOK, array( Order_Files::class, 'after_update' ), 10, 3 );
		add_action( 'init', array( __CLASS__, 'schedule_export_cleanup' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'hide_from_media_library' ) );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'hide_from_media_grid' ) );
		add_filter( 'posts_where', array( __CLASS__, 'hide_documents_where' ), 10, 2 );
		add_action( 'admin_post_' . self::CLEANUP_HOOK, array( __CLASS__, 'delete_receipts_now' ) );
		add_action( 'admin_notices', array( __CLASS__, 'receipts_deleted_notice' ) );
		// The documents settings are one array option: the cleanup is rescheduled when its key changed.
		add_action( 'add_option_nashenski_documents', array( __CLASS__, 'documents_saved' ), 10, 2 );
		add_action( 'update_option_nashenski_documents', array( __CLASS__, 'documents_saved' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'restore_receipt_cleanup' ) );
	}

	/**
	 * Export files (XML, text) are downloaded once; a daily job deletes them after EXPORT_DAYS.
	 */
	public static function schedule_export_cleanup() {
		if ( ! wp_next_scheduled( self::EXPORT_CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::EXPORT_CLEANUP_HOOK );
		}
	}

	/**
	 * Delete export files.
	 */
	public static function delete_export_files() {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => self::CLEANUP_BATCH,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- daily background job.
					array(
						'key'     => self::EXPORT_UNTIL_META,
						'value'   => time(),
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		foreach ( $ids as $id ) {
			wp_delete_attachment( $id, true );
		}
	}

	/**
	 * Keep the private documents out of the Media Library (list and grid): they are for the order screens.
	 *
	 * @param mixed $query Query.
	 */
	public static function hide_from_media_library( $query ) {
		global $pagenow;

		if ( is_admin() && 'upload.php' === $pagenow && $query->is_main_query() ) {
			$query->set( 'nashenski_hide_documents', 1 );
		}
	}

	/**
	 * Hide from media grid.
	 *
	 * @param mixed $args Args.
	 * @return mixed Result.
	 */
	public static function hide_from_media_grid( $args ) {
		$args['nashenski_hide_documents'] = 1;

		return $args;
	}

	/**
	 * Hide documents where.
	 *
	 * @param mixed $where Where.
	 * @param mixed $query Query.
	 * @return mixed Result.
	 */
	public static function hide_documents_where( $where, $query ) {
		global $wpdb;

		if ( $query->get( 'nashenski_hide_documents' ) ) {
			$where .= $wpdb->prepare( " AND %i.ID NOT IN ( SELECT post_id FROM %i WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s )", $wpdb->posts, $wpdb->postmeta, $wpdb->esc_like( 'nashenski-documents-' ) . '%' );
		}

		return $where;
	}

	/**
	 * Daily cleanup while "Delete order documents after" is above 0, set when the setting is saved.
	 */
	public static function schedule_receipt_cleanup() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		as_unschedule_all_actions( self::CLEANUP_HOOK, array(), 'nashenski' );

		if ( self::keep_days() > 0 ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP_HOOK, array(), 'nashenski' );
		}
	}

	/**
	 * The documents settings were added or saved: the cleanup follows "Delete order documents after"
	 * when that key changed.
	 *
	 * @param mixed $old_value The old array (the option name when the option is added).
	 * @param mixed $value     The new array.
	 */
	public static function documents_saved( $old_value, $value ) {
		$before = is_array( $old_value ) ? ( $old_value['receipts_keep_days'] ?? 0 ) : 0;
		$after  = is_array( $value ) ? ( $value['receipts_keep_days'] ?? 0 ) : 0;

		if ( (int) $before !== (int) $after ) {
			self::schedule_receipt_cleanup();
		}
	}

	/**
	 * Days the order documents are kept ("Delete order documents after"); 0 keeps them.
	 *
	 * @return int
	 */
	private static function keep_days() {
		return (int) \Nashenski\Core\Settings::get( 'documents', 'receipts_keep_days', 0 );
	}

	/**
	 * Deactivating the plugin unschedules its jobs; the daily cleanup comes back when the setting is on and the job is missing.
	 */
	public static function restore_receipt_cleanup() {
		if ( function_exists( 'as_has_scheduled_action' ) && self::keep_days() > 0 && ! as_has_scheduled_action( self::CLEANUP_HOOK, array(), 'nashenski' ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP_HOOK, array(), 'nashenski' );
		}
	}

	/**
	 * Delete the order document PDFs (Bulgarian and English; invoices, credit notes and refund
	 * documents stay) of orders older than the setting, or of all orders with $all. Works in
	 * batches and queues the next one while any are left. The number stays on the order, so the
	 * document can be made again and still shows in exports.
	 *
	 * @param bool $all All.
	 */
	public static function delete_receipts( $all = false ) {
		$days = self::keep_days();

		// The orders are picked by the 16A file keys: the clean-up waits for the data update (the daily job comes again).
		if ( ( ! $all && $days < 1 ) || ! \Nashenski\Upgrade\Upgrade::ready() ) {
			return 0;
		}

		$args = array(
			'limit'  => self::CLEANUP_BATCH,
			'return' => 'ids',
			'type'   => 'shop_order',
		);

		if ( ! $all ) {
			$args['date_created'] = '<' . ( time() - $days * DAY_IN_SECONDS );
		}

		$has_document = array(
			'relation' => 'OR',
			array(
				'key'     => '_nashenski_receipt_file',
				'compare' => 'EXISTS',
			),
			array(
				'key'     => '_nashenski_receipt_file_en',
				'compare' => 'EXISTS',
			),
		);
		$legacy       = ! ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() );

		if ( $legacy ) {
			// The legacy post datastore rejects the meta_query argument, so add it to the WP_Query it builds.
			$add = function ( $wp_query_args ) use ( $has_document ) {
				$wp_query_args['meta_query'] = array_merge( isset( $wp_query_args['meta_query'] ) ? (array) $wp_query_args['meta_query'] : array(), array( $has_document ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- batched background job.

				return $wp_query_args;
			};
			add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
		} else {
			$args['meta_query'] = array( $has_document ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- batched background job.
		}

		try {
			$ids = wc_get_orders( $args );
		} finally {
			if ( $legacy ) {
				remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $add );
			}
		}

		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );

			if ( ! $order ) {
				continue;
			}

			foreach ( array( '_nashenski_receipt_file', '_nashenski_receipt_file_en' ) as $meta ) {
				$attach_id = (int) $order->get_meta( $meta );

				if ( $attach_id && 'attachment' === get_post_type( $attach_id ) ) {
					wp_delete_attachment( $attach_id, true );
				}

				$order->delete_meta_data( $meta );
			}

			$order->update_meta_data( self::RECEIPT_DELETED_META, time() );
			$order->save();
		}

		if ( count( $ids ) === self::CLEANUP_BATCH && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::CLEANUP_HOOK, array( (bool) $all ), 'nashenski' );
		}

		return count( $ids );
	}

	/**
	 * The "Delete all now" button of the documents settings.
	 */
	public static function delete_receipts_now() {
		check_admin_referer( self::CLEANUP_HOOK );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'nashenski-commerce' ), 403 );
		}

		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			wp_die( esc_html( \Nashenski\Upgrade\Upgrade::blocked_notice() ), '', array( 'response' => 503 ) );
		}

		// Batches run in the background, so a large store does not time out the click.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::CLEANUP_HOOK, array( true ), 'nashenski' );
		} else {
			self::delete_receipts( true );
		}

		wp_safe_redirect( \Nashenski\Core\Request::notice_url( add_query_arg( 'nashenski-receipts-deleted', 1, wp_get_referer() ? wp_get_referer() : admin_url() ) ) );
		exit;
	}

	/**
	 * Receipts deleted notice.
	 */
	public static function receipts_deleted_notice() {
		// Nashenski\Core\Request::notice_arg() reads the flag only with the nonce of our redirect.
		if ( ! \Nashenski\Core\Request::notice_arg( 'nashenski-receipts-deleted' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Order documents are being deleted in the background.', 'nashenski-commerce' ) . '</p></div>';
	}

	/**
	 * Folder name under uploads, e.g. "nashenski-documents-3f9a…", made once per site.
	 */
	public static function subdir() {
		$subdir = get_option( self::DIR_OPTION );

		if ( ! $subdir || ! preg_match( '/^nashenski-documents-[a-f0-9]{32}$/', $subdir ) ) {
			$subdir = 'nashenski-documents-' . bin2hex( random_bytes( 16 ) );
			update_option( self::DIR_OPTION, $subdir, false );
		}

		return $subdir;
	}

	/**
	 * Filter upload_dir to point uploads at the private folder.
	 *
	 * @param mixed $args Args.
	 */
	public static function redirect_uploads( $args ) {
		$subdir = '/' . self::subdir();

		$args['path']   = $args['basedir'] . $subdir;
		$args['url']    = $args['baseurl'] . $subdir;
		$args['subdir'] = $subdir;

		return $args;
	}

	/**
	 * Absolute path of the private folder, created with its deny rules when missing.
	 */
	public static function path() {
		$uploads = wp_upload_dir( null, false );
		$path    = trailingslashit( $uploads['basedir'] ) . self::subdir();

		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}

		if ( ! file_exists( $path . '/.htaccess' ) ) {
			\Nashenski\Core\Cache_Files::write( $path . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" );
		}

		if ( ! file_exists( $path . '/index.php' ) ) {
			\Nashenski\Core\Cache_Files::write( $path . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		return $path;
	}

	/**
	 * Write $contents as $name.$extension into the private folder as a private attachment.
	 *
	 * @param mixed $name Name.
	 * @param mixed $extension Extension.
	 * @param mixed $contents Contents.
	 * @return int Attachment ID, 0 on failure.
	 */
	public static function save( $name, $extension, $contents ) {
		self::path();

		// The folder and the XML type hold for this one write of the plugin's own file only: nobody can upload XML to the site.
		add_filter( 'upload_dir', array( __CLASS__, 'redirect_uploads' ) );
		add_filter( 'upload_mimes', array( __CLASS__, 'with_xml' ) );
		$file = wp_upload_bits( $name . '.' . $extension, null, $contents );
		remove_filter( 'upload_mimes', array( __CLASS__, 'with_xml' ) );
		remove_filter( 'upload_dir', array( __CLASS__, 'redirect_uploads' ) );

		if ( ! empty( $file['error'] ) ) {
			return 0;
		}

		$attach_id = wp_insert_attachment(
			array(
				'guid'           => $file['file'],
				'post_mime_type' => $file['type'],
				'post_title'     => $name,
				'post_content'   => '',
				'post_status'    => 'private',
			),
			$file['file']
		);

		if ( is_wp_error( $attach_id ) ) {
			return 0;
		}

		if ( 'pdf' !== $extension ) {
			update_post_meta( $attach_id, self::EXPORT_UNTIL_META, time() + self::EXPORT_DAYS * DAY_IN_SECONDS );
		}

		return (int) $attach_id;
	}

	/**
	 * The file types plus XML, the type of the NRA audit file the plugin writes and sends itself.
	 *
	 * @param array $mimes File types by extension.
	 * @return array
	 */
	public static function with_xml( $mimes ) {
		return array_merge( (array) $mimes, array( 'xml' => 'application/xml' ) );
	}

	/**
	 * Link to a document of an order or refund, stored in its $meta (e.g. nashenski_invoice_document_en).
	 *
	 * The link carries a signature that expires, used only for guest orders: the page showing it
	 * (WooCommerce's order-received page) has already checked the order key and, after its grace
	 * period, the email, so a copied link cannot be reused for long. Links are printed on fresh pages
	 * only (never stored or emailed), so they also carry a nonce.
	 *
	 * @param mixed $order Order.
	 * @param mixed $meta Meta.
	 */
	public static function order_document_url( $order, $meta ) {
		$expires = time() + (int) apply_filters( 'nashenski_document_guest_link_lifetime', DAY_IN_SECONDS );

		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'order'    => $order->get_id(),
				'doc'      => $meta,
				'expires'  => $expires,
				'token'    => self::sign( $order->get_id(), $meta, $expires ),
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Sign.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $meta Meta.
	 * @param mixed $expires Expires.
	 * @return mixed Result.
	 */
	private static function sign( $order_id, $meta, $expires ) {
		return hash_hmac( 'sha256', $order_id . '|' . $meta . '|' . $expires, wp_salt( 'auth' ) );
	}

	/**
	 * Link to an accounting export (not tied to one order); staff only.
	 *
	 * @param mixed $attach_id Attach id.
	 */
	public static function export_url( $attach_id ) {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'file'     => absint( $attach_id ),
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Handle admin-post for both kinds of links. The nonce shows the link came from a page of this
	 * site; the signature, or the capability of the logged-in user, decides who gets the file.
	 */
	public static function download() {
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::ACTION ) ) {
			wp_die( esc_html__( 'The document was not found or you do not have access to it.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$order_id = isset( $_GET['order'] ) ? \Nashenski\Store\Orders::from_request( sanitize_key( wp_unslash( $_GET['order'] ) ), true ) : 0;
		$meta     = isset( $_GET['doc'] ) ? sanitize_key( wp_unslash( $_GET['doc'] ) ) : '';
		$expires  = isset( $_GET['expires'] ) ? absint( wp_unslash( $_GET['expires'] ) ) : 0;
		$token    = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$file_id  = isset( $_GET['file'] ) ? absint( wp_unslash( $_GET['file'] ) ) : 0;

		$attach_id = 0;
		$name      = '';

		if ( $order_id ) {
			$order      = \Nashenski\Store\Orders::get( $order_id );
			$main_order = \Nashenski\Store\Orders::is_refund( $order ) ? \Nashenski\Store\Orders::get( $order->get_parent_id() ) : $order;
			$signed     = $expires >= time() && hash_equals( self::sign( $order_id, $meta, $expires ), $token );

			if ( $main_order && self::is_document_meta( $meta ) && self::can_download( $main_order, $signed ) ) {
				$attach_id = absint( $order->get_meta( $meta ) );
				$name      = File_Name::for_record( $order, $meta );
			}
		} elseif ( $file_id && current_user_can( \Nashenski\Store\Shops::capability() ) ) {
			$attach_id = $file_id;
		}

		$path = $attach_id ? get_attached_file( $attach_id ) : '';

		if ( ! $path || ! self::is_stored_here( $path ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'The document was not found or you do not have access to it.', 'nashenski-commerce' ), '', array( 'response' => 404 ) );
		}

		$type = wp_check_filetype( $path, self::with_xml( get_allowed_mime_types() ) );

		// A stored file stays where it is: its bytes are handed over, not its path.
		\Nashenski\Courier\Waybills::download_send( '', $name ? $name : basename( $path ), $type['type'] ? $type['type'] : 'application/octet-stream', 'application/pdf' === $type['type'], (string) \Nashenski\Core\Cache_Files::fetch_file( $path ) );
	}

	/**
	 * Who may open a document of $order, the same rules WooCommerce uses for the order pages:
	 * shop staff; for an order of a registered customer only that customer, logged in (a link alone
	 * is not enough, like WooCommerce's "known shoppers" check); for a guest order a valid,
	 * unexpired signed link.
	 *
	 * @param \WC_Order $order  The order (for a refund: its parent order).
	 * @param bool      $signed The link's signature is valid and not expired.
	 */
	private static function can_download( $order, $signed ) {
		if ( \Nashenski\Store\Orders::is_fluent( $order ) ) {
			// FluentCart: its own right to see orders for staff, the order's customer logged in, a guest by the link.
			if ( \Nashenski\Store\Orders::may_view_fluent() ) {
				$allowed = true;
			} elseif ( $order->get_customer_id() ) {
				$allowed = get_current_user_id() === $order->get_customer_id();
			} else {
				$allowed = $signed;
			}
		} elseif ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_shop_orders' ) ) {
			$allowed = true;
		} elseif ( $order->get_customer_id() ) {
			$allowed = current_user_can( 'view_order', $order->get_id() );
		} else {
			$allowed = $signed;
		}

		return (bool) apply_filters( 'nashenski_document_can_download', $allowed, $order );
	}

	/**
	 * Only the order meta keys that hold document attachments may be requested.
	 *
	 * @param mixed $meta Meta.
	 */
	private static function is_document_meta( $meta ) {
		$documents = array(
			'_nashenski_receipt_file',
			'_nashenski_invoice_file',
			'_nashenski_invoice_copy_file',
			'_nashenski_refund_file',
			'_nashenski_credit_note_file',
			'_nashenski_credit_note_copy_file',
			'_nashenski_proforma_file',
			'_nashenski_voucher_file',
		);

		return in_array( preg_replace( '/_en$/', '', $meta ), $documents, true );
	}

	/**
	 * The file is in the private folder, or in the old public one while it is being migrated.
	 *
	 * @param mixed $path Path.
	 */
	private static function is_stored_here( $path ) {
		$uploads = wp_upload_dir( null, false );
		$base    = wp_normalize_path( trailingslashit( $uploads['basedir'] ) );
		$path    = wp_normalize_path( $path );

		foreach ( array_merge( array( self::subdir() ), self::LEGACY_SUBDIRS ) as $subdir ) {
			if ( 0 === strpos( $path, $base . $subdir . '/' ) && false === strpos( $path, '..' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Start moving documents out of the old public folders, once per site and MIGRATE_VERSION
	 * (version 2 added Bulgarisation's folders), and again after an import ($again).
	 *
	 * @param bool $again Again.
	 */
	public static function schedule_migration( $again = false ) {
		if ( ( ! $again && (int) get_option( self::MIGRATE_VERSION_OPTION ) >= self::MIGRATE_VERSION ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		if ( ! as_has_scheduled_action( self::MIGRATE_HOOK, array(), 'nashenski' ) ) {
			as_enqueue_async_action( self::MIGRATE_HOOK, array(), 'nashenski' );
		}

		if ( ! get_option( self::MIGRATE_OPTION ) ) {
			update_option( self::MIGRATE_OPTION, 'scheduled', false );
		}

		// Autoloaded: init reads it on every request, and an option left out of the autoload set costs a query each time.
		update_option( self::MIGRATE_VERSION_OPTION, self::MIGRATE_VERSION, true );
	}

	/**
	 * Move up to MIGRATE_BATCH old public documents into the private folder and make their
	 * attachments private; queues itself again while any are left.
	 *
	 * @param int $after After.
	 */
	public static function migrate_batch( $after = 0 ) {
		global $wpdb;

		$private = self::path();
		$uploads = wp_upload_dir( null, false );

		// In ID order after $after, so a file that cannot be moved is skipped instead of blocking the rest.
		$ids = array_map(
			'absint',
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration, batched.
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM %i p
			INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
			WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.ID > %d
			AND p.post_mime_type IN ( 'application/pdf', 'application/xml', 'text/xml', 'text/plain' )
			AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s )
			ORDER BY p.ID ASC
			LIMIT %d",
					$wpdb->posts,
					$wpdb->postmeta,
					absint( $after ),
					$wpdb->esc_like( self::LEGACY_SUBDIRS[0] . '/' ) . '%',
					$wpdb->esc_like( self::LEGACY_SUBDIRS[1] . '/' ) . '%',
					$wpdb->esc_like( self::LEGACY_SUBDIRS[2] . '/' ) . '%',
					self::MIGRATE_BATCH
				)
			)
		);

		$failed = array();

		foreach ( $ids as $id ) {
			$old = get_attached_file( $id );
			$new = $private . '/' . basename( $old );

			if ( $old && file_exists( $old ) && ( file_exists( $new ) || ! \Nashenski\Core\Cache_Files::move( $old, $new ) ) ) {
				$failed[] = $id;
				continue;
			}

			if ( file_exists( $new ) ) {
				update_attached_file( $id, $new );
			}

			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'private',
				)
			);
		}

		// Files left public, so a site owner (or support) can find them: the option holds their IDs.
		if ( $failed ) {
			$state           = get_option( self::MIGRATE_OPTION );
			$state           = is_array( $state ) ? $state : array();
			$state['failed'] = array_values( array_unique( array_merge( $state['failed'] ?? array(), $failed ) ) );
			update_option( self::MIGRATE_OPTION, $state, false );
		}

		if ( count( $ids ) === self::MIGRATE_BATCH ) {
			as_enqueue_async_action( self::MIGRATE_HOOK, array( end( $ids ) ), 'nashenski' );
			return;
		}

		// Leftovers of a failed invoice merge before 0.11.1.
		foreach ( array( 'original.pdf', 'copy.pdf' ) as $leftover ) {
			wp_delete_file( trailingslashit( $uploads['basedir'] ) . self::LEGACY_SUBDIR . '/' . $leftover );
		}
	}
}
