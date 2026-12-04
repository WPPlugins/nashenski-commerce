<?php
/**
 * The order as the label code (and later the documents) reads it, under WooCommerce's own method names.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The part of WC_Order the shop-neutral code calls. On WooCommerce the WC_Order itself is the view (no
 * wrapper, so every WooCommerce path and filter argument stays as it was); on FluentCart Fluent_Order
 * answers the same calls over FluentCart's order (docs/plans/fluentcart-f3c.md, section 1). Fluent_Order
 * also answers get_{billing,shipping}_{field}() for the fields of Fluent_Order::FIELDS, because the
 * label code builds those names ($order->{"get_{$from}_city"}()).
 *
 * Writes of totals (calculate_totals(), calculate_shipping(), update_taxes()) throw on FluentCart: its
 * order keeps the totals its checkout set.
 */
interface Order_View {

	/**
	 * Order id. FluentCart orders answer fc-{id}, so an id names its shop.
	 *
	 * @return int|string
	 */
	public function get_id();

	/**
	 * The number the shop shows for the order.
	 *
	 * @return string
	 */
	public function get_order_number();

	/**
	 * Order status.
	 *
	 * @return string
	 */
	public function get_status();

	/**
	 * When the order was made, or null.
	 *
	 * @return \DateTimeInterface|null An object with date( $format ) in the site's time zone.
	 */
	public function get_date_created();

	/**
	 * An order meta value, '' when the order has none.
	 *
	 * @param string $key     Meta key.
	 * @param bool   $single  Kept for WooCommerce's signature.
	 * @param string $context Kept for WooCommerce's signature.
	 * @return mixed
	 */
	public function get_meta( $key = '', $single = true, $context = 'view' );

	/**
	 * Whether the order has the meta key.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public function meta_exists( $key = '' );

	/**
	 * Sets a meta value; it is written by save().
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 * @param int    $meta_id Kept for WooCommerce's signature.
	 */
	public function update_meta_data( $key, $value, $meta_id = 0 );

	/**
	 * Removes a meta value; it is written by save().
	 *
	 * @param string $key Meta key.
	 */
	public function delete_meta_data( $key );

	/**
	 * Writes the changed meta.
	 *
	 * @return int|string Order id.
	 */
	public function save();

	/**
	 * Writes the changed meta.
	 */
	public function save_meta_data();

	/**
	 * The store whose read_meta( $order ) reads the meta rows again from the database.
	 *
	 * @return object
	 */
	public function get_data_store();

	/**
	 * A note for staff on the order.
	 *
	 * @param string $note              Text.
	 * @param int    $is_customer_note  Kept for WooCommerce's signature.
	 * @param bool   $added_by_user     Kept for WooCommerce's signature.
	 * @return int
	 */
	public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false );

	/**
	 * Order currency.
	 *
	 * @return string
	 */
	public function get_currency();

	/**
	 * Order total with tax, two decimals.
	 *
	 * @return string
	 */
	public function get_total();

	/**
	 * Delivery price without its tax, two decimals.
	 *
	 * @return string
	 */
	public function get_shipping_total();

	/**
	 * Tax of the delivery, two decimals.
	 *
	 * @return string
	 */
	public function get_shipping_tax();

	/**
	 * Payment method id: cod for an order paid on delivery.
	 *
	 * @return string
	 */
	public function get_payment_method();

	/**
	 * The customer's note from the checkout.
	 *
	 * @return string
	 */
	public function get_customer_note();

	/**
	 * Billing email.
	 *
	 * @return string
	 */
	public function get_billing_email();

	/**
	 * First and last name of the delivery address.
	 *
	 * @return string
	 */
	public function get_formatted_shipping_full_name();

	/**
	 * Billing or delivery address by WooCommerce's field names.
	 *
	 * @param string $type billing or shipping.
	 * @return array
	 */
	public function get_address( $type = 'billing' );

	/**
	 * Order lines by id: line_item, fee or shipping, or a list of types.
	 *
	 * @param string|string[] $types Line types.
	 * @return array
	 */
	public function get_items( $types = 'line_item' );

	/**
	 * Totals again from the lines.
	 *
	 * @param bool $and_taxes Kept for WooCommerce's signature.
	 */
	public function calculate_totals( $and_taxes = true );

	/**
	 * Delivery total again from the delivery lines.
	 */
	public function calculate_shipping();

	/**
	 * Taxes again from the lines.
	 */
	public function update_taxes();
}
