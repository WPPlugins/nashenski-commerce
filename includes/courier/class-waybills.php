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
	 * Adds the courier's label box to the order screen when the order ships with that courier.
	 *
	 * @param string   $slug     Courier slug.
	 * @param string   $title    Box title.
	 * @param callable $callback Prints the box.
	 */
	public static function add_box( $slug, $title, $callback ) {
		global $post, $theorder;
		$order = is_object( $theorder ) ? $theorder : wc_get_order( $post->ID ?? 0 );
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
		if ( ! $order instanceof \WC_Order || ! isset( $phrases[ $action ] ) ) {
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
	 * @param int $order_id Order id.
	 * @return array
	 */
	public static function waybill( $order_id ) {
		$order = wc_get_order( $order_id );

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
