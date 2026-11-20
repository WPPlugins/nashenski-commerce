<?php
/**
 * The list of WooCommerce > Abandoned carts on WordPress's own list table: status views, bulk
 * actions, row actions and paging come from WP_List_Table.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Carts;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Carts table. The rows come from Tracker; the actions are handled by Admin_Page.
 */
class List_Table extends \WP_List_Table {

	/**
	 * Status filter of the list ("" for all).
	 *
	 * @var string
	 */
	private $status;

	/**
	 * Number of reminder steps, for the "sent / steps" column.
	 *
	 * @var int
	 */
	private $steps;

	/**
	 * Builds the table for one status filter.
	 *
	 * @param string $status Status filter, already checked against Admin_Page::VISIBLE.
	 */
	public function __construct( $status = '' ) {
		parent::__construct(
			array(
				'singular' => 'nashenski-cart',
				'plural'   => 'nashenski-carts',
				'ajax'     => false,
				'screen'   => get_current_screen(),
			)
		);
		$this->status = $status;
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'          => '<input type="checkbox">',
			'owner'       => __( 'Cart owner', 'nashenski-commerce' ),
			'last_change' => __( 'Last change', 'nashenski-commerce' ),
			'items'       => __( 'Items', 'nashenski-commerce' ),
			'total'       => __( 'Total', 'nashenski-commerce' ),
			'coupon'      => __( 'Coupon', 'nashenski-commerce' ),
			'step'        => __( 'Last step', 'nashenski-commerce' ),
			'reminders'   => __( 'Reminders', 'nashenski-commerce' ),
			'status'      => __( 'Status', 'nashenski-commerce' ),
		);
	}

	/**
	 * The column that carries the row actions.
	 *
	 * @return string
	 */
	protected function get_primary_column_name() {
		return 'owner';
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array(
			'remind' => __( 'Send reminder', 'nashenski-commerce' ),
			'delete' => __( 'Delete', 'nashenski-commerce' ),
		);
	}

	/**
	 * The bulk action select. It posts as "nashenski_bulk" because the form goes to admin-post.php,
	 * where "action" names the handler.
	 *
	 * @param string $which top or bottom.
	 */
	protected function bulk_actions( $which = '' ) {
		$bottom = 'bottom' === $which;
		printf(
			'<label for="%1$s" class="screen-reader-text">%2$s</label><select name="%3$s" id="%1$s">',
			esc_attr( 'nashenski-carts-bulk-' . ( $bottom ? 'bottom' : 'top' ) ),
			esc_html__( 'Select bulk action', 'nashenski-commerce' ),
			esc_attr( $bottom ? 'nashenski_bulk_bottom' : 'nashenski_bulk' )
		);
		printf( '<option value="">%s</option>', esc_html__( 'Bulk actions', 'nashenski-commerce' ) );
		foreach ( $this->get_bulk_actions() as $value => $label ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $value ), esc_html( $label ) );
		}
		echo '</select>';
		printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Apply', 'nashenski-commerce' ) );
	}

	/**
	 * Status links with counts.
	 *
	 * @return array
	 */
	protected function get_views() {
		$counts = Tracker::counts_by_status();
		$views  = array();
		foreach ( array_merge( array( '' => __( 'All', 'nashenski-commerce' ) ), Admin_Page::status_labels() ) as $key => $label ) {
			$count         = '' === $key ? array_sum( $counts ) : (int) ( $counts[ $key ] ?? 0 );
			$current       = $this->status === $key;
			$views[ $key ] = sprintf(
				'<a href="%1$s" class="%2$s"%3$s>%4$s <span class="count">(%5$s)</span></a>',
				esc_url( Admin_Page::list_url( array( 'status' => $key ) ) ),
				$current ? 'current' : '',
				$current ? ' aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) )
			);
		}

		return $views;
	}

	/**
	 * Loads the page of carts.
	 */
	public function prepare_items() {
		$this->steps           = count( Tracker::steps() );
		$per_page              = Admin_Page::PER_PAGE;
		$total                 = Tracker::count_rows( $this->status );
		$this->items           = (array) Tracker::get_rows( $this->status, $per_page, ( $this->get_pagenum() - 1 ) * $per_page );
		$this->_column_headers = array( $this->get_columns(), array(), array(), $this->get_primary_column_name() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Message when there are no carts.
	 */
	public function no_items() {
		esc_html_e( 'No carts found.', 'nashenski-commerce' );
	}

	/**
	 * Checkbox.
	 *
	 * @param object $item Cart row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="carts[]" value="%d">', (int) $item->id );
	}

	/**
	 * Name, email and phone.
	 *
	 * @param object $item Cart row.
	 * @return string
	 */
	protected function column_owner( $item ) {
		$lines = array( '<strong>' . esc_html( '' !== trim( $item->first_name ) ? $item->first_name : __( 'Guest', 'nashenski-commerce' ) ) . '</strong>' );
		if ( $item->email ) {
			$lines[] = '<a href="mailto:' . esc_attr( $item->email ) . '">' . esc_html( $item->email ) . '</a>';
		}
		if ( $item->phone ) {
			$lines[] = esc_html( $item->phone );
		}

		return implode( '<br>', $lines );
	}

	/**
	 * Change, Send reminder and Delete under the owner.
	 *
	 * @param object $item        Cart row.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $primary !== $column_name ) {
			return '';
		}
		$actions = array(
			'edit' => sprintf( '<a href="%s">%s</a>', esc_url( Admin_Page::edit_url( (int) $item->id ) ), esc_html__( 'Change', 'nashenski-commerce' ) ),
		);
		if ( is_email( $item->email ) && 'open' === $item->status ) {
			$actions['remind'] = sprintf( '<a href="%s">%s</a>', esc_url( Admin_Page::action_url( Admin_Page::ACTION_REMIND, (int) $item->id ) ), esc_html__( 'Send reminder', 'nashenski-commerce' ) );
		}
		$actions['delete'] = sprintf(
			'<a href="%1$s" class="submitdelete" data-nashenski-confirm="%2$s">%3$s</a>',
			esc_url( Admin_Page::action_url( Admin_Page::ACTION_DELETE, (int) $item->id ) ),
			esc_attr__( 'Delete this cart?', 'nashenski-commerce' ),
			esc_html__( 'Delete', 'nashenski-commerce' )
		);

		return $this->row_actions( $actions );
	}

	/**
	 * The other columns.
	 *
	 * @param object $item        Cart row.
	 * @param string $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'last_change':
				return esc_html( get_date_from_gmt( $item->last_activity, 'Y-m-d H:i' ) );
			case 'items':
				$names = array();
				foreach ( (array) json_decode( (string) $item->cart, true ) as $line ) {
					$names[] = sprintf( '%s x %d', $line['name'] ?? '', $line['quantity'] ?? 1 );
				}
				return esc_html( implode( ', ', $names ) );
			case 'total':
				return wp_kses_post( wc_price( (float) $item->cart_total, array( 'currency' => $item->currency ) ) );
			case 'coupon':
				return esc_html( $item->coupon_code );
			case 'step':
				return esc_html( 'checkout' === $item->step ? __( 'Checkout', 'nashenski-commerce' ) : __( 'Cart', 'nashenski-commerce' ) );
			case 'reminders':
				return esc_html( (int) $item->emails_sent . ' / ' . $this->steps );
			case 'status':
				$labels = Admin_Page::status_labels();
				$tone   = array(
					'open'      => 'busy',
					'recovered' => 'done',
				);
				$class  = 'nashenski-pill' . ( isset( $tone[ $item->status ] ) ? ' nashenski-pill--' . $tone[ $item->status ] : '' );
				return sprintf( '<span class="%s">%s</span>', esc_attr( $class ), esc_html( $labels[ $item->status ] ?? $item->status ) );
		}

		return '';
	}
}
