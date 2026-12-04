<?php
/**
 * A FluentCart refund as the documents read a WooCommerce refund.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * The part of WC_Order_Refund the documents call, over one of FluentCart's refund transactions
 * (fct_order_transactions, type refund). Its id is fc-{order}-r{transaction} and its parent fc-{order}.
 * FluentCart keeps no meta of its own for a refund, so ours lives with the order in fct_order_meta as
 * {key}:{transaction} (for example _nashenski_refund_number:41), where numbering and downloads find it.
 *
 * Shortcut: get_items() is empty, so the credit note prints the order's lines for a full refund and one
 * row with the reason and amount for a partial one, as an amount-only WooCommerce refund does; build lines
 * from the transaction's meta.refunded_items when item-level credit notes are wanted.
 */
class Fluent_Refund {

	/**
	 * The refunded order.
	 *
	 * @var Fluent_Order
	 */
	private $order;

	/**
	 * FluentCart's refund transaction.
	 *
	 * @var object
	 */
	private $row;

	/**
	 * A refund of an order.
	 *
	 * @param Fluent_Order $order The refunded order.
	 * @param object       $row   FluentCart's refund transaction.
	 */
	public function __construct( $order, $row ) {
		$this->order = $order;
		$this->row   = $row;
	}

	/**
	 * The refund of an id fc-{order}-r{transaction}, or false.
	 *
	 * @param int $order_id       FluentCart order id.
	 * @param int $transaction_id FluentCart transaction id.
	 * @return Fluent_Refund|false
	 */
	public static function load( $order_id, $transaction_id ) {
		$order = Fluent_Order::load( $order_id );

		foreach ( $order ? $order->get_refunds() : array() as $refund ) {
			if ( $refund->transaction_id() === (int) $transaction_id ) {
				return $refund;
			}
		}

		return false;
	}

	/**
	 * FluentCart's transaction id.
	 *
	 * @return int
	 */
	public function transaction_id() {
		return (int) $this->row->id;
	}

	/**
	 * The refunded order.
	 *
	 * @return Fluent_Order
	 */
	public function order() {
		return $this->order;
	}

	/**
	 * Refund id: fc-{order}-r{transaction}.
	 *
	 * @return string
	 */
	public function get_id() {
		return $this->order->get_id() . '-r' . $this->transaction_id();
	}

	/**
	 * The refunded order's id.
	 *
	 * @return string
	 */
	public function get_parent_id() {
		return $this->order->get_id();
	}

	/**
	 * Record type, as WooCommerce names a refund.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'shop_order_refund';
	}

	/**
	 * The refunded order's number.
	 *
	 * @return string
	 */
	public function get_order_number() {
		return $this->order->get_order_number();
	}

	/**
	 * Amount refunded with tax, two decimals.
	 *
	 * @return string
	 */
	public function get_amount() {
		return number_format( (float) $this->row->total / 100, 2, '.', '' );
	}

	/**
	 * The refund as an order total: negative, as on WooCommerce.
	 *
	 * @return string
	 */
	public function get_total() {
		return number_format( - (float) $this->row->total / 100, 2, '.', '' );
	}

	/**
	 * Why the money went back, as staff typed it.
	 *
	 * @return string
	 */
	public function get_reason() {
		return (string) ( Fluent_Order::row_meta( $this->row )['reason'] ?? '' );
	}

	/**
	 * When the refund was made (stored in GMT).
	 *
	 * @return Fluent_Date|null
	 */
	public function get_date_created() {
		$made = (string) $this->row->getRawOriginal( 'created_at' );

		return '' === $made ? null : new Fluent_Date( $made, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Currency of the refund.
	 *
	 * @return string
	 */
	public function get_currency() {
		$currency = (string) $this->row->currency;

		return '' !== $currency ? $currency : $this->order->get_currency();
	}

	/**
	 * The payment method of the order.
	 *
	 * @return string
	 */
	public function get_payment_method() {
		return $this->order->get_payment_method();
	}

	/**
	 * The payment method's name of the order.
	 *
	 * @return string
	 */
	public function get_payment_method_title() {
		return $this->order->get_payment_method_title();
	}

	/**
	 * No lines: see the class note.
	 *
	 * @param string|string[] $types Line types.
	 * @return array
	 */
	public function get_items( $types = 'line_item' ) {
		unset( $types ); // Kept for WooCommerce's signature.

		return array();
	}

	/**
	 * No product amount of its own.
	 *
	 * @return string
	 */
	public function get_subtotal() {
		return '0.00';
	}

	/**
	 * No fees of its own.
	 *
	 * @return string
	 */
	public function get_total_fees() {
		return '0.00';
	}

	/**
	 * No discount of its own.
	 *
	 * @return string
	 */
	public function get_total_discount() {
		return '0.00';
	}

	/**
	 * No delivery amount of its own (FluentCart keeps none per refund).
	 *
	 * @return string
	 */
	public function get_shipping_total() {
		return '0.00';
	}

	/**
	 * No delivery tax of its own.
	 *
	 * @return string
	 */
	public function get_shipping_tax() {
		return '0.00';
	}

	/**
	 * No tax split (FluentCart keeps none per refund).
	 *
	 * @return string
	 */
	public function get_total_tax() {
		return '0.00';
	}

	/**
	 * No tax rows.
	 *
	 * @param bool $with_delivery Kept for Fluent_Order's signature.
	 * @return array
	 */
	public function get_tax_totals( $with_delivery = true ) {
		unset( $with_delivery ); // Kept for the signature of Fluent_Order.

		return array();
	}

	/**
	 * A meta value of the refund.
	 *
	 * @param string $key     Meta key.
	 * @param bool   $single  Kept for WooCommerce's signature.
	 * @param string $context Kept for WooCommerce's signature.
	 * @return mixed
	 */
	public function get_meta( $key = '', $single = true, $context = 'view' ) {
		unset( $single, $context ); // Kept for WooCommerce's signature.

		return $this->order->get_meta( $this->stored_key( $key ) );
	}

	/**
	 * Whether the refund has the meta key.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public function meta_exists( $key = '' ) {
		return $this->order->meta_exists( $this->stored_key( $key ) );
	}

	/**
	 * Sets a meta value; save() writes it.
	 *
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 * @param int    $meta_id Kept for WooCommerce's signature.
	 */
	public function update_meta_data( $key, $value, $meta_id = 0 ) {
		unset( $meta_id ); // Kept for WooCommerce's signature.

		$this->order->update_meta_data( $this->stored_key( $key ), $value );
	}

	/**
	 * Removes a meta value; save() writes it.
	 *
	 * @param string $key Meta key.
	 */
	public function delete_meta_data( $key ) {
		$this->order->delete_meta_data( $this->stored_key( $key ) );
	}

	/**
	 * Drops a change not saved yet.
	 *
	 * @param string $key Meta key.
	 */
	public function discard( $key ) {
		$this->order->discard( $this->stored_key( $key ) );
	}

	/**
	 * Writes the changed meta (with the order's).
	 *
	 * @return string Refund id.
	 */
	public function save() {
		$this->order->save();

		return $this->get_id();
	}

	/**
	 * Writes the changed meta.
	 */
	public function save_meta_data() {
		$this->save();
	}

	/**
	 * Reads the meta again.
	 *
	 * @param bool $force_read Kept for WooCommerce's signature.
	 */
	public function read_meta_data( $force_read = false ) {
		$this->order->read_meta_data( $force_read );
	}

	/**
	 * A note on the order's activity log.
	 *
	 * @param string $note             Text.
	 * @param int    $is_customer_note Kept for WooCommerce's signature.
	 * @param bool   $added_by_user    Kept for WooCommerce's signature.
	 * @return int
	 */
	public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ) {
		unset( $is_customer_note, $added_by_user ); // Kept for WooCommerce's signature.

		return $this->order->add_order_note( $note );
	}

	/**
	 * FluentCart's order id, which owns the meta rows.
	 *
	 * @return int
	 */
	public function meta_owner() {
		return $this->order->meta_owner();
	}

	/**
	 * The fct_order_meta key of a refund meta: {key}:{transaction}.
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public function stored_key( $key ) {
		return $key . ':' . $this->transaction_id();
	}
}
