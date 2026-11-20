<?php
/**
 * Waybill cell of the orders list: one pill with the courier and the shipment state (a link to the
 * waybill), or "not created" with a link that makes the waybill. Errors of that link show in the cell.
 * Included by Screens::print_part() with $data (Nashenski\Courier\Waybills::waybill()) and $order.
 *
 * @package Nashenski
 */

defined( 'ABSPATH' ) || exit;

$nashenski_courier = (string) ( $data['courier'] ?? '' );
$nashenski_first   = is_array( $data ) && ! empty( $data['number'] ) ? $data : ( $data['items'][0] ?? array() );
$nashenski_state   = $order ? (string) $order->get_meta( \Nashenski\Courier\Automation::STATE_META ) : '';
$nashenski_pills   = array(
	/* translators: %s: courier name */
	'delivered' => array( 'done', __( '%s, delivered', 'nashenski-commerce' ) ),
	/* translators: %s: courier name */
	'returned'  => array( 'bad', __( '%s, going back', 'nashenski-commerce' ) ),
	/* translators: %s: courier name */
	''          => array( 'busy', __( '%s, on the way', 'nashenski-commerce' ) ),
);
$nashenski_pill    = $nashenski_pills[ $nashenski_state ] ?? $nashenski_pills[''];
$nashenski_numbers = ! empty( $data['number'] ) ? array( $data['number'] ) : array_column( (array) ( $data['items'] ?? array() ), 'number' );
?>
<span class="nashenski-waybill__cell">
<?php if ( ! empty( $nashenski_first['number'] ) ) : ?>
	<a class="nashenski-pill nashenski-pill--<?php echo esc_attr( $nashenski_pill[0] ); ?>" target="_blank" href="<?php echo esc_url( $nashenski_first['link'] ?? '' ); ?>" title="<?php echo esc_attr( implode( ', ', $nashenski_numbers ) ); ?>"><?php echo esc_html( sprintf( $nashenski_pill[1], $nashenski_courier ) ); ?></a>
<?php else : ?>
	<?php /* translators: %s: courier name */ ?>
	<span class="nashenski-pill nashenski-pill--needs"><?php echo esc_html( sprintf( __( '%s, not created', 'nashenski-commerce' ), $nashenski_courier ) ); ?></span>
	<a class="nashenski-waybill__create" href="#" data-method="<?php echo esc_attr( $data['method'] ?? '' ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'nashenski_waybill' ) ); ?>" data-order="<?php echo esc_attr( $order ? $order->get_id() : '' ); ?>" data-error="<?php esc_attr_e( 'The request failed. Reload the page and try again.', 'nashenski-commerce' ); ?>"><?php esc_html_e( 'New waybill', 'nashenski-commerce' ); ?></a>
<?php endif; ?>
</span>
