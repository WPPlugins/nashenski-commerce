<?php
/**
 * Courier label helpers shared by the order screen, the orders list, exports and automation, and
 * the one place every file the plugin sends goes through.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Nashenski\Courier\Pdf_Proxy;
use Nashenski\Core\Cache_Files;
use Nashenski\Courier\Automation;

defined( 'ABSPATH' ) || exit;

/**
 * Label boxes, order notes, waybill data, addresses and downloads.
 */
class Waybills {

	/**
	 * The order meta that holds the saved label of each courier method.
	 */
	const SAVED_LABEL_META = array(
		'nashenski_speedy' => '_nashenski_waybill_speedy',
		'nashenski_econt'  => '_nashenski_waybill_econt',
		'nashenski_boxnow' => '_nashenski_tracking_boxnow',
		'nashenski_pigeon' => '_nashenski_tracking_pigeon',
	);

	/**
	 * Order meta: a label request that went out and got no clear answer (courier and time). New
	 * labels wait until staff check the courier and confirm in the label box.
	 */
	const UNCERTAIN_META = '_nashenski_label_uncertain';

	/**
	 * The last HTTP answer of this request (hear()), null when none came since send_once() started.
	 *
	 * @var array|\WP_Error|null
	 */
	private static $reply = null;

	/**
	 * Action http_api_debug: keeps how the last HTTP request ended, for send_once().
	 *
	 * @param array|\WP_Error $response Answer, or the error of a request with none.
	 */
	public static function hear( $response ) {
		// An unclear answer stays: a later request of another plugin in the same send must not hide it.
		if ( ! self::unclear( self::$reply ) ) {
			self::$reply = $response;
		}
	}

	/**
	 * Sends a label of an order, one request at a time. Every path that makes a label (the boxes, the
	 * checkout, the orders list, the status automation) comes here through the courier's
	 * submit_waybill(). A second request while one runs is refused at once, never kept waiting.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @param callable  $send    Sends the label and saves it on the order; returns what submit_waybill() returns.
	 * @return array What $send returned, or a message.
	 */
	public static function send_once( $order, $courier, callable $send ) {
		global $wpdb;

		// A MySQL lock is server-wide: the database and table prefix keep two shops apart, and the fc- of a FluentCart
		// order's id the two shops of one site. The name stays under 64 characters.
		$lock = 'nashenski_label_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 8 ) . '_' . preg_replace( '/[^a-z0-9-]/', '', (string) $order->get_id() );
		// 1 taken, 0 held by another request, NULL an error or a database without named locks (labels still go out then).
		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.

		if ( '0' === (string) $taken ) {
			return array( 'message' => __( 'A label for this order is being made right now. Wait a moment, then reload the page.', 'nashenski-commerce' ) );
		}

		$data        = array();
		self::$reply = null;

		try {
			$stop = self::stop_reason( $order, $courier );
			$data = '' === $stop ? $send() : array( 'message' => $stop );
		} finally {
			// Saved before the lock goes, so the next request already sees it. A label made with a later box
			// refused (BOX NOW, 'warning') is unsure too: that box may exist at the courier.
			$unsure = ( empty( $data['shipmentStatus'] ) || ! empty( $data['warning'] ) ) && self::unclear( self::$reply );
			try {
				if ( $unsure ) {
					$order->update_meta_data(
						self::UNCERTAIN_META,
						array(
							'courier' => $courier,
							'time'    => time(),
						)
					);
					$order->save();
					$order->add_order_note( self::uncertain_text( $courier ) );
				}
			} finally {
				// Released even when a save or note hook of another plugin throws (long CLI or Action Scheduler runs).
				if ( null !== $taken ) {
					$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
				}
			}
		}

		if ( $unsure ) {
			$data['message'] = trim( ( $data['message'] ?? '' ) . ' ' . self::uncertain_text( $courier ) );
		}

		return $data;
	}

	/**
	 * Why no label may go out now, '' when it may: an earlier request with no clear answer, or a label
	 * another request saved after this one read the order. Read from the database, because the order
	 * object may be older than the lock.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @return string
	 */
	private static function stop_reason( $order, $courier ) {
		$tracking = '_nashenski_tracking_' . $courier;
		$stored   = array();

		foreach ( (array) $order->get_data_store()->read_meta( $order ) as $row ) {
			$stored[ $row->meta_key ] = $row->meta_value;
		}

		if ( ! empty( $stored[ self::UNCERTAIN_META ] ) ) {
			return self::uncertain_text( $courier );
		}

		return ! empty( $stored[ $tracking ] ) && empty( $order->get_meta( $tracking ) ) ? __( 'This order got a label a moment ago. Reload the page to see it.', 'nashenski-commerce' ) : '';
	}

	/**
	 * Whether an HTTP answer leaves open whether the courier made the label: a request that went out
	 * and timed out or broke off, or a server error with no readable reply. A host not found, a
	 * refused connection or a blocked request sent nothing.
	 *
	 * @param array|\WP_Error|null $reply The last answer during the send, null when nothing was sent.
	 * @return bool
	 */
	private static function unclear( $reply ) {
		if ( is_wp_error( $reply ) ) {
			return 'http_request_not_executed' !== $reply->get_error_code() && ! preg_match( '/cURL error (6|7):/', $reply->get_error_message() );
		}

		return is_array( $reply ) && (int) wp_remote_retrieve_response_code( $reply ) >= 500 && ! is_array( json_decode( (string) wp_remote_retrieve_body( $reply ), true ) );
	}

	/**
	 * What staff read about a label request with no clear answer: in the order note, the label box
	 * and every refused label.
	 *
	 * @param string $courier Courier slug.
	 * @return string
	 */
	private static function uncertain_text( $courier ) {
		return sprintf(
			/* translators: %s: courier name */
			__( '%s gave no clear answer to the last label request, so the label may exist anyway. Check your account with the courier first. New labels wait until you confirm in the label box.', 'nashenski-commerce' ),
			\Nashenski\Core\Lists::couriers()[ $courier ] ?? $courier
		);
	}

	/**
	 * Prints what staff should know above a label box: a label request with no clear answer, with the
	 * button that allows new labels again, and the courier's recent price errors.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $courier Courier slug.
	 * @param string    $back    Page the price errors' Clear link returns to; '' is the page it was clicked on.
	 */
	public static function print_notes( $order, $courier, $back = '' ) {
		$unsure = $order->get_meta( self::UNCERTAIN_META );

		if ( $unsure ) {
			printf(
				'<div class="notice notice-warning inline"><p>%1$s</p><p><button type="button" class="button" data-nashenski-checked="%2$s" data-nonce="%3$s">%4$s</button></p></div>',
				esc_html( self::uncertain_text( is_array( $unsure ) && is_string( $unsure['courier'] ?? null ) ? $unsure['courier'] : $courier ) ),
				esc_attr( $order->get_id() ),
				esc_attr( wp_create_nonce( Waybill_Box::NONCE ) ),
				esc_html__( 'I checked, allow new labels', 'nashenski-commerce' )
			);
		}

		Quote_Errors::print_notice( $courier, $back );
	}

	/**
	 * Box request: staff checked the courier after a label request with no clear answer, so labels
	 * may go out again.
	 */
	public static function confirm_checked() {
		if ( ! check_ajax_referer( Waybill_Box::NONCE, 'nonce', false ) ) {
			wp_send_json_error( Waybill_Box::expired() );
		}
		if ( ! current_user_can( Waybill_Box::cap( 'manage_woocommerce' ) ) ) {
			wp_send_json_error( Waybill_Box::no_right() );
		}

		$order = \Nashenski\Core\Request::label_order();
		$order->delete_meta_data( self::UNCERTAIN_META );
		$order->save();
		$order->add_order_note( __( 'The courier account was checked. New labels may be made again.', 'nashenski-commerce' ), 0, true );

		wp_send_json_success();
	}

	/**
	 * Adds the courier's label box to the order screen when the order ships with that courier.
	 *
	 * @param string   $slug     Courier slug.
	 * @param string   $title    Box title.
	 * @param callable $callback Prints the box.
	 */
	public static function add_box( $slug, $title, $callback ) {
		global $post, $theorder;
		$order = is_object( $theorder ) ? $theorder : \Nashenski\Store\Orders::get( $post->ID ?? 0 );
		$ours  = $order ? array_filter( $order->get_items( 'shipping' ), fn( $line ) => 'nashenski_' . $slug === $line->get_method_id() ) : array();
		if ( ! $ours ) {
			return;
		}
		$screens = OrderUtil::custom_orders_table_usage_is_enabled()
			? array_filter( array( wc_get_page_screen_id( 'shop-order' ), wc_get_page_screen_id( 'shop_subscription' ) ) )
			: array( 'shop_order', 'shop_subscription' );
		add_meta_box( 'nashenski_' . $slug, $title, $callback, $screens, 'normal', 'default' );
		Tracking_Steps::add_box( $slug, $order );
	}

	/**
	 * Adds a private order note after a label was made, changed or removed.
	 *
	 * @param mixed           $order   Order.
	 * @param string          $courier Courier name.
	 * @param string          $action  created, updated or deleted.
	 * @param string|string[] $numbers Label number or numbers.
	 */
	public static function add_note( $order, $courier, $action, $numbers = '' ) {
		$phrases = array(
			'created' => __( 'New label made.', 'nashenski-commerce' ),
			'updated' => __( 'Label changed.', 'nashenski-commerce' ),
			'deleted' => __( 'Label removed.', 'nashenski-commerce' ),
		);
		if ( ! \Nashenski\Store\Orders::is_order( $order ) || ! isset( $phrases[ $action ] ) ) {
			return;
		}
		$parts   = array( sanitize_text_field( $courier ) . ':', $phrases[ $action ] );
		$numbers = implode( ', ', array_filter( array_map( 'sanitize_text_field', (array) $numbers ), 'strlen' ) );
		if ( '' !== $numbers ) {
			/* translators: %s: label number, or numbers separated by commas. */
			$parts[] = sprintf( __( 'Number %s.', 'nashenski-commerce' ), $numbers );
		}
		$order->add_order_note( implode( ' ', $parts ) );
	}

	/**
	 * The waybill of an order for the orders list, the export and the automation: number and print
	 * link, or a list of parcels (BOX NOW), the method and the courier name.
	 *
	 * @param int|string $order_id Order id (fc-{id} for a FluentCart order).
	 * @return array
	 */
	public static function waybill( $order_id ) {
		$order = \Nashenski\Store\Orders::get( $order_id );

		return $order ? apply_filters( 'nashenski_tracking_column', self::waybill_data( $order ), $order ) : array();
	}

	/**
	 * The saved label of a delivery line's courier method, or null.
	 *
	 * @param mixed $line Delivery line.
	 * @return mixed
	 */
	public static function saved_label( $line ) {
		$key   = self::SAVED_LABEL_META[ $line->get_method_id() ] ?? '';
		$label = '' === $key ? null : $line->get_order()->get_meta( $key );

		return $label ? $label : null;
	}

	/**
	 * Whether the delivery address differs from the billing one in any field both fill in.
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	public static function ships_elsewhere( $order ) {
		$billing  = $order->get_address();
		$shipping = $order->get_address( 'shipping' );
		$differs  = array_filter(
			array_intersect_key( (array) $billing, (array) $shipping ),
			fn( $value, $field ) => ! empty( $value ) && ! empty( $shipping[ $field ] ) && 0 !== strcmp( $value, $shipping[ $field ] ),
			ARRAY_FILTER_USE_BOTH
		);

		return $billing && $shipping && $differs;
	}

	/**
	 * Sends the headers of a file download and returns its bytes. Without $contents the bytes come
	 * from the temporary file $path, which is then deleted.
	 *
	 * @param string      $path     Temporary file.
	 * @param string      $name     File name the browser sees.
	 * @param string      $type     Content type.
	 * @param bool        $inline   Show in the browser instead of saving.
	 * @param string|null $contents The bytes, when there is no file.
	 * @return string
	 */
	public static function download_start( $path, $name, $type, $inline = false, $contents = null ) {
		if ( null === $contents ) {
			$contents = (string) Cache_Files::filesystem()->get_contents( $path );
			wp_delete_file( $path );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . sanitize_file_name( $name ) . '"' );
		header( 'Content-Length: ' . strlen( $contents ) );
		header( 'X-Content-Type-Options: nosniff' );

		return $contents;
	}

	/**
	 * Sends a file and ends the request: the one place where the plugin prints raw bytes.
	 *
	 * @param string      $path     Temporary file.
	 * @param string      $name     File name the browser sees.
	 * @param string      $type     Content type.
	 * @param bool        $inline   Show in the browser instead of saving.
	 * @param string|null $contents The bytes, when there is no file.
	 * @return never
	 */
	public static function download_send( $path, $name, $type, $inline = false, $contents = null ) {
		echo self::download_start( $path, $name, $type, $inline, $contents ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the bytes of a file with its content type and nosniff; escaping would corrupt it.
		exit;
	}

	/**
	 * The waybill fields of an order: the label of its first delivery line, read as the method of
	 * its last line says, then the method and the courier name.
	 *
	 * @param mixed $order Order.
	 * @return array
	 */
	private static function waybill_data( $order ) {
		$lines    = $order->get_items( 'shipping' );
		$label    = $lines ? self::saved_label( reset( $lines ) ) : null;
		$method   = $lines ? end( $lines )->get_method_id() : '';
		$couriers = \Nashenski\Core\Lists::couriers();
		$slug     = 0 === strpos( $method, 'nashenski_' ) ? substr( $method, strlen( 'nashenski_' ) ) : '';
		$fields   = $label ? self::label_fields( $method, $label, $order ) : array();

		return array_merge(
			$fields,
			array_filter(
				array(
					'method'  => $method,
					'courier' => $couriers[ $slug ] ?? '',
				)
			)
		);
	}

	/**
	 * Number and print link of a saved label (a list of parcels for BOX NOW), by courier method.
	 *
	 * @param string $method Method id.
	 * @param array  $label  Saved label.
	 * @param mixed  $order  Order.
	 * @return array
	 */
	private static function label_fields( $method, $label, $order ) {
		// The action name is appended later; add_query_arg() would drop the "=" of an empty value.
		$print_link = add_query_arg(
			array(
				'cache-buster' => wp_rand(),
				'nonce'        => wp_create_nonce( 'nashenski_waybill' ),
			),
			admin_url( 'admin-ajax.php' )
		) . '&action=';
		if ( 'nashenski_boxnow' === $method ) {
			return self::boxnow_parcels( $label, $order, $print_link );
		}
		$number = '';
		$link   = '';
		if ( 'nashenski_speedy' === $method && $order->get_meta( '_nashenski_tracking_speedy' ) ) {
			$number = $label['id'] ?? '';
			$ids    = array_column( (array) ( $order->get_meta( '_nashenski_tracking_speedy' )['parcels'] ?? array() ), 'id' );
			$link   = $print_link . 'nashenski_waybill_print_speedy&parcels=' . implode( '|', $ids ) . '&size=A6';
		} elseif ( 'nashenski_econt' === $method && $order->get_meta( '_nashenski_tracking_econt' ) ) {
			$number = $label['label']['shipmentNumber'] ?? '';
			// Waybills imported from another plugin may have no PDF address: link to tracking then.
			$link = Pdf_Proxy::url( $order->get_meta( '_nashenski_tracking_econt' )['label']['pdfURL'] ?? '', '10x9' );
			$link = $link ? $link : Automation::tracking_url( 'econt', $number );
		} elseif ( 'nashenski_pigeon' === $method && $order->get_meta( '_nashenski_tracking_pigeon' ) ) {
			$number = $label['data']['reference_number'] ?? '';
			$link   = $print_link . 'nashenski_waybill_print_pigeon&order-id=' . $order->get_id();
		}

		return $number ? compact( 'number', 'link' ) : array();
	}

	/**
	 * Every parcel of a BOX NOW order: those of its first label and of the extra labels.
	 *
	 * @param array  $status     Shipment status of the first label.
	 * @param mixed  $order      Order.
	 * @param string $print_link Print link up to the action name.
	 * @return array
	 */
	private static function boxnow_parcels( $status, $order, $print_link ) {
		$extra   = $order->get_meta( '_nashenski_extra_waybills_boxnow' );
		$extra   = is_array( $extra ) ? $extra : array();
		$parcels = is_array( $status['parcels'] ?? null ) ? $status['parcels'] : array();
		foreach ( $extra as $other ) {
			$parcels = array_merge( $parcels, is_array( $other['shipmentStatus']['parcels'] ?? null ) ? $other['shipmentStatus']['parcels'] : array() );
		}
		$fields = $extra ? array( 'other_labels' => $extra ) : array();
		if ( $parcels ) {
			$fields['items'] = array_map( fn( $parcel ) => array_combine( array( 'number', 'link' ), array( $parcel['id'], $print_link . 'nashenski_waybill_print_boxnow&parcel_id=' . $parcel['id'] ) ), array_values( $parcels ) );
		}

		return $fields;
	}
}
