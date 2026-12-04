<?php
/**
 * Abandoned Carts Page.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Carts;

use Nashenski\Carts\Tracker;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Abandoned carts (FluentCart > Abandoned carts on a FluentCart-only shop): the totals and the list of carts (List_Table), with per-cart and
 * bulk actions (send a reminder, edit the contact, delete). Every action checks a nonce and the
 * capability. The bulk form and the list links carry the plugin's own nonces.
 */
class Admin_Page {
	const SLUG = 'nashenski-abandoned-carts';

	/** Carts listed on a page. */
	const PER_PAGE = 20;

	const ACTION_BULK   = 'nashenski_carts_bulk';
	const ACTION_REMIND = 'nashenski_cart_remind';
	const ACTION_DELETE = 'nashenski_cart_delete';
	const ACTION_UPDATE = 'nashenski_cart_update';

	/** Nonce action of the list links (status filter, edit link). */
	const VIEW = 'nashenski_carts_view';

	/** Status keys the screen can filter by, with the label. */
	const VISIBLE = array( 'open', 'recovered', 'emptied', 'unsubscribed' );

	/**
	 * The list table of the screen being shown, for its page number.
	 *
	 * @var List_Table|null
	 */
	private static $table = null;

	/**
	 * Construct.
	 */
	public function __construct() {
		// FluentCart fires its action right after its own menu, so the parent item exists.
		add_action( Shops::fluent_only() ? 'fluent_cart/admin_submenu_added' : 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION_BULK, array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_' . self::ACTION_REMIND, array( __CLASS__, 'handle_remind' ) );
		add_action( 'admin_post_' . self::ACTION_DELETE, array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_' . self::ACTION_UPDATE, array( __CLASS__, 'handle_update' ) );
	}

	/**
	 * Add menu.
	 */
	public static function add_menu() {
		if ( ! Tracker::enabled() ) {
			return;
		}

		add_submenu_page(
			Shops::fluent_only() ? 'fluent-cart' : 'woocommerce',
			__( 'Abandoned carts', 'nashenski-commerce' ),
			__( 'Abandoned carts', 'nashenski-commerce' ),
			Shops::capability(),
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Status labels.
	 *
	 * @return string[]
	 */
	public static function status_labels() {
		return array(
			'open'         => __( 'Open', 'nashenski-commerce' ),
			'recovered'    => __( 'Ordered', 'nashenski-commerce' ),
			'emptied'      => __( 'Emptied', 'nashenski-commerce' ),
			'unsubscribed' => __( 'Unsubscribed', 'nashenski-commerce' ),
		);
	}

	/**
	 * Bulk action of the list: checks the form's nonce and the capability, does the work and goes back.
	 */
	public static function handle_bulk() {
		check_admin_referer( self::ACTION_BULK, '_nashenski_bulk' );
		self::guard();

		$top    = isset( $_POST['nashenski_bulk'] ) ? sanitize_key( wp_unslash( $_POST['nashenski_bulk'] ) ) : '';
		$bottom = isset( $_POST['nashenski_bulk_bottom'] ) ? sanitize_key( wp_unslash( $_POST['nashenski_bulk_bottom'] ) ) : '';
		$action = '' !== $top ? $top : $bottom;
		$ids    = isset( $_POST['carts'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['carts'] ) ) ) : array();
		$count  = 0;

		if ( ! $ids || ! in_array( $action, array( 'remind', 'delete' ), true ) ) {
			self::back( self::ACTION_BULK, 'no_selection', 0, '_nashenski_bulk' );
		}

		if ( 'delete' === $action ) {
			$count = Tracker::delete_rows( $ids );
			self::back( self::ACTION_BULK, 'deleted_many', $count, '_nashenski_bulk' );
		}

		foreach ( $ids as $id ) {
			if ( Tracker::send_now( $id ) ) {
				++$count;
			}
		}
		self::back( self::ACTION_BULK, 'reminded_many', $count, '_nashenski_bulk' );
	}

	/**
	 * Handle remind.
	 */
	public static function handle_remind() {
		check_admin_referer( self::ACTION_REMIND );
		self::guard();

		$id = isset( $_GET['cart'] ) ? absint( wp_unslash( $_GET['cart'] ) ) : 0;

		self::back( self::ACTION_REMIND, Tracker::send_now( $id ) ? 'reminded' : 'send_failed', 0 );
	}

	/**
	 * Handle delete.
	 */
	public static function handle_delete() {
		check_admin_referer( self::ACTION_DELETE );
		self::guard();

		$id = isset( $_GET['cart'] ) ? absint( wp_unslash( $_GET['cart'] ) ) : 0;

		self::back( self::ACTION_DELETE, Tracker::delete_row( $id ) ? 'deleted' : 'no_selection', 0 );
	}

	/**
	 * Handle update.
	 */
	public static function handle_update() {
		check_admin_referer( self::ACTION_UPDATE );
		self::guard();

		$id    = isset( $_POST['cart'] ) ? absint( wp_unslash( $_POST['cart'] ) ) : 0;
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$name  = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$phone = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';

		if ( ! $id || ! is_email( $email ) ) {
			self::back( self::ACTION_UPDATE, 'update_invalid', 0 );
		}

		self::back( self::ACTION_UPDATE, Tracker::update_contact( $id, $email, $name, $phone ) ? 'updated' : 'update_invalid', 0 );
	}

	/**
	 * Guard: the capability. Each handler checks its own nonce.
	 */
	private static function guard() {
		if ( ! current_user_can( Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Goes back to the list with a notice code.
	 *
	 * @param string $action The nonce action of the handler.
	 * @param mixed  $notice Notice.
	 * @param mixed  $count Count.
	 * @param string $field  The nonce field of the handler.
	 */
	private static function back( $action, $notice, $count, $field = '_wpnonce' ) {
		check_admin_referer( $action, $field );

		$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : '';
		$paged  = isset( $_REQUEST['paged'] ) ? max( 1, absint( wp_unslash( $_REQUEST['paged'] ) ) ) : 1;

		wp_safe_redirect(
			\Nashenski\Core\Request::notice_url(
				self::list_url(
					array(
						'status'                 => in_array( $status, self::VISIBLE, true ) ? $status : '',
						'paged'                  => $paged,
						'nashenski_carts_notice' => $notice,
						'nashenski_carts_count'  => (int) $count,
					)
				)
			)
		);
		exit;
	}

	/**
	 * A link to the list, with the nonce that lets the screen read its status filter.
	 *
	 * @param array $args Query values: status, paged.
	 * @return string
	 */
	public static function list_url( $args = array() ) {
		$args = array(
			'page'            => self::SLUG,
			'_nashenski_view' => wp_create_nonce( self::VIEW ),
		) + array_filter( $args );

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The link that opens the edit form of a cart. It carries the list nonce, so the form opens only
	 * from links the screen printed itself.
	 *
	 * @param int $id Cart id.
	 * @return string
	 */
	public static function edit_url( $id ) {
		return add_query_arg(
			'nashenski_edit',
			(int) $id,
			self::list_url(
				array(
					'status' => self::current_filter(),
					'paged'  => self::current_page(),
				)
			)
		);
	}

	/**
	 * The cart to edit, from a link of edit_url(), or 0.
	 *
	 * @return int
	 */
	private static function edit_id() {
		if ( ! isset( $_GET['_nashenski_view'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_view'] ) ), self::VIEW ) ) {
			return 0;
		}

		return isset( $_GET['nashenski_edit'] ) ? absint( wp_unslash( $_GET['nashenski_edit'] ) ) : 0;
	}

	/**
	 * Action url.
	 *
	 * @param mixed $action Action.
	 * @param mixed $id Id.
	 */
	public static function action_url( $action, $id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => $action,
					'cart'   => (int) $id,
					'status' => self::current_filter(),
					'paged'  => self::current_page(),
				),
				admin_url( 'admin-post.php' )
			),
			$action
		);
	}

	/**
	 * The status filter of the list, from a list link (it carries the list nonce), checked against the
	 * known statuses.
	 *
	 * @return string
	 */
	private static function current_filter() {
		$status = '';
		if ( isset( $_GET['_nashenski_view'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_view'] ) ), self::VIEW ) ) {
			$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		}

		return in_array( $status, self::VISIBLE, true ) ? $status : '';
	}

	/**
	 * Current page number of the list, as the list table read it.
	 *
	 * @return int
	 */
	private static function current_page() {
		return self::$table ? self::$table->get_pagenum() : 1;
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( Shops::capability() ) ) {
			return;
		}
		$counts      = Tracker::counts_by_status();
		$table       = new List_Table( self::current_filter() );
		self::$table = $table;
		$table->prepare_items();
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Abandoned carts', 'nashenski-commerce' ); ?></h1>
			<hr class="wp-header-end">

			<?php self::notice(); ?>

			<div class="nashenski-tiles">
				<a class="nashenski-tile" href="<?php echo esc_url( self::list_url( array( 'status' => 'open' ) ) ); ?>">
					<span class="nashenski-tile__label"><?php esc_html_e( 'Open', 'nashenski-commerce' ); ?></span>
					<span class="nashenski-tile__number"><?php echo esc_html( number_format_i18n( (int) ( $counts['open'] ?? 0 ) ) ); ?></span>
					<span class="nashenski-tile__note"><?php echo esc_html( Tracker::price( Tracker::open_value() ) ); ?></span>
				</a>
				<a class="nashenski-tile nashenski-tile--done" href="<?php echo esc_url( self::list_url( array( 'status' => 'recovered' ) ) ); ?>">
					<span class="nashenski-tile__label"><?php esc_html_e( 'Ordered', 'nashenski-commerce' ); ?></span>
					<span class="nashenski-tile__number"><?php echo esc_html( number_format_i18n( (int) ( $counts['recovered'] ?? 0 ) ) ); ?></span>
				</a>
			</div>

			<?php self::render_edit( self::edit_id() ? Tracker::get_row( self::edit_id() ) : null ); ?>

			<?php $table->views(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_BULK ); ?>">
				<input type="hidden" name="status" value="<?php echo esc_attr( self::current_filter() ); ?>">
				<input type="hidden" name="paged" value="<?php echo esc_attr( self::current_page() ); ?>">
				<?php wp_nonce_field( self::ACTION_BULK, '_nashenski_bulk', false ); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * The edit form for one cart, shown above the list when Change is pressed.
	 *
	 * @param mixed $row Row.
	 */
	private static function render_edit( $row ) {
		if ( ! $row ) {
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nashenski-card nashenski-cart-edit">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_UPDATE ); ?>">
			<input type="hidden" name="cart" value="<?php echo esc_attr( $row->id ); ?>">
			<input type="hidden" name="status" value="<?php echo esc_attr( self::current_filter() ); ?>">
			<input type="hidden" name="paged" value="<?php echo esc_attr( self::current_page() ); ?>">
			<?php wp_nonce_field( self::ACTION_UPDATE ); ?>
			<h2 class="nashenski-card__head">
				<?php
				/* translators: %d: cart id */
				printf( esc_html__( 'Edit cart #%d', 'nashenski-commerce' ), (int) $row->id );
				?>
			</h2>
			<div class="nashenski-card__body">
				<div class="nashenski-row">
					<label class="nashenski-row__label" for="nashenski-edit-email"><?php esc_html_e( 'Email', 'nashenski-commerce' ); ?></label>
					<input type="email" class="regular-text" id="nashenski-edit-email" name="email" required value="<?php echo esc_attr( $row->email ); ?>">
				</div>
				<div class="nashenski-row">
					<label class="nashenski-row__label" for="nashenski-edit-name"><?php esc_html_e( 'First name', 'nashenski-commerce' ); ?></label>
					<input type="text" class="regular-text" id="nashenski-edit-name" name="first_name" value="<?php echo esc_attr( $row->first_name ); ?>">
				</div>
				<div class="nashenski-row">
					<label class="nashenski-row__label" for="nashenski-edit-phone"><?php esc_html_e( 'Phone', 'nashenski-commerce' ); ?></label>
					<input type="text" class="regular-text" id="nashenski-edit-phone" name="phone" value="<?php echo esc_attr( $row->phone ); ?>">
				</div>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save cart', 'nashenski-commerce' ); ?></button>
					<a class="button" href="<?php echo esc_url( self::list_url( array( 'status' => self::current_filter() ) ) ); ?>"><?php esc_html_e( 'Cancel', 'nashenski-commerce' ); ?></a>
				</p>
			</div>
		</form>
		<?php
	}

	/**
	 * The notice after a handler's redirect. Nashenski\Core\Request::notice_arg() reads it only with the notice nonce.
	 */
	private static function notice() {
		$code  = sanitize_key( \Nashenski\Core\Request::notice_arg( 'nashenski_carts_notice' ) );
		$count = absint( \Nashenski\Core\Request::notice_arg( 'nashenski_carts_count' ) );

		$messages = array(
			'reminded'       => array( 'success', __( 'Reminder sent.', 'nashenski-commerce' ) ),
			'reminded_many'  => array( 'success', sprintf( /* translators: %d: number of reminders */ _n( '%d reminder sent.', '%d reminders sent.', $count, 'nashenski-commerce' ), $count ) ),
			'deleted'        => array( 'success', __( 'Cart deleted.', 'nashenski-commerce' ) ),
			'deleted_many'   => array( 'success', sprintf( /* translators: %d: number of carts */ _n( '%d cart deleted.', '%d carts deleted.', $count, 'nashenski-commerce' ), $count ) ),
			'updated'        => array( 'success', __( 'Cart updated.', 'nashenski-commerce' ) ),
			'update_invalid' => array( 'error', __( 'Enter a valid email address.', 'nashenski-commerce' ) ),
			'send_failed'    => array( 'error', __( 'The reminder could not be sent. Check the WooCommerce email settings.', 'nashenski-commerce' ) ),
			'no_selection'   => array( 'warning', __( 'Select at least one cart first.', 'nashenski-commerce' ) ),
		);

		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $messages[ $code ][0] ),
			esc_html( $messages[ $code ][1] )
		);
	}
}
