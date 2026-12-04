<?php
/**
 * A FluentCart order as the label code reads a WooCommerce order.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderMeta;

defined( 'ABSPATH' ) || exit;

/**
 * Order_View over FluentCart's Order model (FluentCart 2.3). Its meta (fct_order_meta) is read once; writes
 * wait for save(), as on WooCommerce, which writes them with updateMeta() and deleteMeta() and fires
 * nashenski_fluent_order_saved. Money is in cents at FluentCart and two-decimal text here; FluentCart adds
 * the tax on top only when the order's store_tax_behavior is 1, otherwise its amounts hold the tax and
 * the totals here leave it out. Cash on delivery is FluentCart's offline payment while it is unpaid.
 */
class Fluent_Order implements Order_View {

	/** The address fields get_{billing,shipping}_{field}() answers. */
	const FIELDS = array( 'first_name', 'last_name', 'company', 'phone', 'country', 'state', 'city', 'postcode', 'address_1', 'address_2' );

	/** WooCommerce company meta keys answered from FluentCart's business_info ('' = whether it is a company). */
	const BUSINESS = array(
		'_billing_nashenski_is_company' => '',
		'_billing_nashenski_company_id' => 'legal_registration_id',
		'_billing_vat_number'           => 'tax_number',
	);

	/** Payment statuses of an order that was paid. */
	const PAID = array( 'paid', 'partially_refunded', 'refunded' );

	/**
	 * FluentCart's order.
	 *
	 * @var Order
	 */
	private $model;

	/**
	 * Meta by key, as read and as changed since.
	 *
	 * @var array
	 */
	private $meta;

	/**
	 * Keys changed since the last save: true set, false removed.
	 *
	 * @var array
	 */
	private $changed = array();

	/**
	 * The values the changed keys had before ('' for a key the order did not have).
	 *
	 * @var array
	 */
	private $before = array();

	/**
	 * Lines by type, built on first use.
	 *
	 * @var array|null
	 */
	private $lines = null;

	/**
	 * Addresses by type, built on first use.
	 *
	 * @var array
	 */
	private $addresses = array();

	/**
	 * The view of a FluentCart order, its meta read now.
	 *
	 * @param Order $model FluentCart's order.
	 */
	public function __construct( $model ) {
		$this->model = $model;
		$this->meta  = array();

		foreach ( self::rows( $model->id ) as $row ) {
			$this->meta[ $row->meta_key ] = self::value( $row->meta_value );
		}
	}

	/**
	 * The order of a FluentCart id, or false.
	 *
	 * @param int $id FluentCart order id.
	 * @return Fluent_Order|false
	 */
	public static function load( $id ) {
		$model = $id > 0 ? Order::find( $id ) : null;

		return $model ? new self( $model ) : false;
	}

	/**
	 * FluentCart's order model, for FluentCart's own services.
	 *
	 * @return Order
	 */
	public function model() {
		return $this->model;
	}

	/**
	 * The meta rows of an order as stored: meta_key and the raw meta_value.
	 *
	 * @param int $id FluentCart order id.
	 * @return object[]
	 */
	private static function rows( $id ) {
		$rows = array();

		foreach ( OrderMeta::query()->where( 'order_id', $id )->get() as $row ) {
			$item             = new \stdClass();
			$item->meta_key   = (string) $row->meta_key;
			$item->meta_value = $row->getRawOriginal( 'meta_value' );
			$rows[]           = $item;
		}

		return $rows;
	}

	/**
	 * A stored value as WooCommerce reads meta: JSON objects and lists (FluentCart stores arrays so) as
	 * arrays, anything else as the text it is. FluentCart's own reader would turn "123" into 123.
	 *
	 * @param mixed $raw Stored value.
	 * @return mixed
	 */
	private static function value( $raw ) {
		$raw     = (string) $raw;
		$decoded = '' !== $raw && in_array( $raw[0], array( '{', '[' ), true ) ? json_decode( $raw, true ) : null;

		return is_array( $decoded ) ? $decoded : $raw;
	}

	/**
	 * Cents as two-decimal text.
	 *
	 * @param mixed $cents Cents.
	 * @return string
	 */
	private static function money( $cents ) {
		return number_format( (float) $cents / 100, 2, '.', '' );
	}

	/**
	 * Whether FluentCart added the tax on top of this order's amounts.
	 *
	 * @return bool
	 */
	private function tax_added() {
		$behavior = $this->meta['store_tax_behavior'] ?? $this->model->tax_behavior;

		return 1 === (int) $behavior;
	}

	/**
	 * An amount without its tax, in cents.
	 *
	 * @param mixed $cents Amount.
	 * @param mixed $tax   Its tax.
	 * @return float
	 */
	private function net( $cents, $tax ) {
		return $this->tax_added() ? (float) $cents : (float) $cents - (float) $tax;
	}

	/**
	 * Order id with fc-, so it never reads as a WooCommerce order.
	 *
	 * @return string
	 */
	public function get_id() {
		return Orders::PREFIX . $this->model->id;
	}

	/**
	 * The number FluentCart's order screen shows (its invoice number is empty until the order is paid).
	 *
	 * @return string
	 */
	public function get_order_number() {
		return (string) $this->model->id;
	}

	/**
	 * Order status.
	 *
	 * @return string
	 */
	public function get_status() {
		return (string) $this->model->status;
	}

	/**
	 * When the order was made (stored in GMT).
	 *
	 * @return Fluent_Date|null
	 */
	public function get_date_created() {
		$made = (string) $this->model->getRawOriginal( 'created_at' );

		return '' === $made ? null : new Fluent_Date( $made, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * When the order was last changed (stored in GMT), else when it was made.
	 *
	 * @return Fluent_Date|null
	 */
	public function get_date_modified() {
		$changed = (string) $this->model->getRawOriginal( 'updated_at' );

		return '' === $changed ? $this->get_date_created() : new Fluent_Date( $changed, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * An order meta value, '' when the order has none.
	 *
	 * @param string $key     Meta key.
	 * @param bool   $single  Kept for WooCommerce's signature.
	 * @param string $context Kept for WooCommerce's signature.
	 * @return mixed
	 */
	public function get_meta( $key = '', $single = true, $context = 'view' ) {
		if ( isset( self::BUSINESS[ $key ] ) && ! array_key_exists( $key, $this->meta ) ) {
			return $this->business( $key );
		}

		return $this->meta[ $key ] ?? '';
	}

	/**
	 * The WooCommerce company keys from FluentCart's business_info: a company when it has a company name
	 * or a legal registration id (EIK).
	 *
	 * @param string $key One of BUSINESS.
	 * @return string
	 */
	private function business( $key ) {
		$info = $this->meta['business_info'] ?? array();
		$info = is_array( $info ) ? $info : array();

		if ( '' === self::BUSINESS[ $key ] ) {
			return '' !== trim( (string) ( $info['company_name'] ?? '' ) ) || '' !== trim( (string) ( $info['legal_registration_id'] ?? '' ) ) ? '1' : '';
		}

		return trim( (string) ( $info[ self::BUSINESS[ $key ] ] ?? '' ) );
	}

	/**
	 * Whether the order has the meta key.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public function meta_exists( $key = '' ) {
		return array_key_exists( $key, $this->meta );
	}

	/**
	 * Sets a meta value; save() writes it.
	 *
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value.
	 * @param int    $meta_id Kept for WooCommerce's signature.
	 */
	public function update_meta_data( $key, $value, $meta_id = 0 ) {
		$this->remember( $key );
		$this->meta[ $key ]    = $value;
		$this->changed[ $key ] = true;
	}

	/**
	 * Removes a meta value; save() writes it.
	 *
	 * @param string $key Meta key.
	 */
	public function delete_meta_data( $key ) {
		$this->remember( $key );
		unset( $this->meta[ $key ] );
		$this->changed[ $key ] = false;
	}

	/**
	 * Keeps the value a key had at the last save, the first time it changes.
	 *
	 * @param string $key Meta key.
	 */
	private function remember( $key ) {
		if ( ! array_key_exists( $key, $this->before ) ) {
			$this->before[ $key ] = $this->meta[ $key ] ?? '';
		}
	}

	/**
	 * Writes the changed meta, then fires nashenski_fluent_order_saved( $order, $keys, $before ) with the
	 * changed keys and what they held before.
	 *
	 * @return string Order id.
	 */
	public function save() {
		$changed = $this->changed;
		$before  = $this->before;

		$this->changed = array();
		$this->before  = array();

		foreach ( $changed as $key => $set ) {
			if ( $set ) {
				$this->model->updateMeta( $key, $this->meta[ $key ] );
			} else {
				$this->model->deleteMeta( $key );
			}
		}

		if ( $changed ) {
			do_action( 'nashenski_fluent_order_saved', $this, array_keys( $changed ), $before );
		}

		return $this->get_id();
	}

	/**
	 * Writes the changed meta.
	 */
	public function save_meta_data() {
		$this->save();
	}

	/**
	 * Reads the meta again from the database; changes not saved yet are dropped.
	 *
	 * @param bool $force_read Kept for WooCommerce's signature.
	 */
	public function read_meta_data( $force_read = false ) {
		$this->meta    = array();
		$this->changed = array();
		$this->before  = array();
		$this->lines   = null;

		foreach ( self::rows( $this->model->id ) as $row ) {
			$this->meta[ $row->meta_key ] = self::value( $row->meta_value );
		}
	}

	/**
	 * Drops a change of the key not saved yet (Documents\Numbering after a failed save).
	 *
	 * @param string $key Meta key.
	 */
	public function discard( $key ) {
		if ( array_key_exists( $key, $this->before ) ) {
			if ( '' === $this->before[ $key ] ) {
				unset( $this->meta[ $key ] );
			} else {
				$this->meta[ $key ] = $this->before[ $key ];
			}
		}

		unset( $this->changed[ $key ], $this->before[ $key ] );
	}

	/**
	 * FluentCart's order id, the key of its fct_order_meta rows.
	 *
	 * @return int
	 */
	public function meta_owner() {
		return (int) $this->model->id;
	}

	/**
	 * The fct_order_meta key a meta of this record is stored under (an order: the key itself).
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public function stored_key( $key ) {
		return $key;
	}

	/**
	 * The store whose read_meta() reads the order's meta rows again (Courier\Waybills::send_once()).
	 *
	 * @return object
	 */
	public function get_data_store() {
		return new class() {
			/**
			 * The meta rows as stored now: meta_key and meta_value.
			 *
			 * @param Fluent_Order $order Order.
			 * @return object[]
			 */
			public function read_meta( $order ) {
				return Fluent_Order::stored_rows( $order );
			}
		};
	}

	/**
	 * The meta rows of the order as stored now.
	 *
	 * @param Fluent_Order $order Order.
	 * @return object[]
	 */
	public static function stored_rows( $order ) {
		return self::rows( $order->model()->id );
	}

	/**
	 * A note for staff, in FluentCart's activity log of the order: FluentCart has no order notes.
	 *
	 * @param string $note              Text.
	 * @param int    $is_customer_note  Kept for WooCommerce's signature.
	 * @param bool   $added_by_user     Kept for WooCommerce's signature.
	 * @return int
	 */
	public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ) {
		$this->model->addLog( 'Nashenski Commerce', (string) $note );

		return 0;
	}

	/**
	 * Order currency.
	 *
	 * @return string
	 */
	public function get_currency() {
		return (string) $this->model->currency;
	}

	/**
	 * Order total with tax.
	 *
	 * @return string
	 */
	public function get_total() {
		return self::money( $this->model->total_amount );
	}

	/**
	 * Delivery price without its tax.
	 *
	 * @return string
	 */
	public function get_shipping_total() {
		return self::money( $this->delivery_cents()[0] );
	}

	/**
	 * Tax of the delivery.
	 *
	 * @return string
	 */
	public function get_shipping_tax() {
		return self::money( $this->delivery_cents()[1] );
	}

	/**
	 * The delivery's price without tax and its tax, in cents. A delivery FluentCart taxed carries the
	 * courier's 20% inside the price the customer paid, whatever rate FluentCart charged; one it did not
	 * tax (taxes off, reverse charge, exempt) keeps its stored amounts.
	 *
	 * @return float[] Net and tax.
	 */
	private function delivery_cents() {
		$tax = (float) $this->model->shipping_tax;

		if ( 0.0 === $tax ) {
			return array( (float) $this->model->shipping_total, 0.0 );
		}

		// The net first and the tax the rest, as Xml_Writer::item_amounts() splits a gross: a half cent falls the same way on the receipt and in the NRA file.
		$gross = (float) $this->model->shipping_total + ( $this->tax_added() ? $tax : 0.0 );
		$net   = round( $gross * 100 / ( 100 + \Nashenski\Core\Vat::DELIVERY_RATE ) );

		return array( $net, $gross - $net );
	}

	/**
	 * Payment method: cod while FluentCart's offline payment waits for the money, else FluentCart's id.
	 *
	 * @return string
	 */
	public function get_payment_method() {
		$method = (string) $this->model->payment_method;

		return 'offline_payment' === $method && 'pending' === $this->model->payment_status ? 'cod' : $method;
	}

	/**
	 * The customer's note from the checkout.
	 *
	 * @return string
	 */
	public function get_customer_note() {
		return (string) $this->model->note;
	}

	/**
	 * The billing company: the company of the order's business information, else the address's.
	 *
	 * @return string
	 */
	public function get_billing_company() {
		$info = $this->meta['business_info'] ?? array();
		$name = is_array( $info ) ? trim( (string) ( $info['company_name'] ?? '' ) ) : '';

		return '' !== $name ? $name : $this->get_address()['company'];
	}

	/**
	 * Billing name, first and last.
	 *
	 * @return string
	 */
	public function get_formatted_billing_full_name() {
		$address = $this->get_address();

		return trim( $address['first_name'] . ' ' . $address['last_name'] );
	}

	/**
	 * Record type, as WooCommerce names an order.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'shop_order';
	}

	/**
	 * An order has no parent.
	 *
	 * @return int
	 */
	public function get_parent_id() {
		return 0;
	}

	/**
	 * Whether the order was paid (also when refunded since).
	 *
	 * @return bool
	 */
	public function is_paid() {
		return in_array( (string) $this->model->payment_status, self::PAID, true );
	}

	/**
	 * The payment method's name as FluentCart stored it on the order.
	 *
	 * @return string
	 */
	public function get_payment_method_title() {
		return (string) $this->model->payment_method_title;
	}

	/**
	 * The payment provider's id of the paid charge, '' for cash on delivery and unpaid orders.
	 *
	 * @return string
	 */
	public function get_transaction_id() {
		$charge = $this->charge();

		return $charge ? (string) $charge->vendor_charge_id : '';
	}

	/**
	 * When the order was paid: the charge's settled time, else when the charge was made; null unpaid.
	 *
	 * @return Fluent_Date|null
	 */
	public function get_date_paid() {
		$charge = $this->is_paid() ? $this->charge() : null;

		if ( ! $charge ) {
			return null;
		}

		$settled = (string) ( self::row_meta( $charge )['settled_at'] ?? '' );
		$when    = '' !== $settled ? $settled : (string) $charge->getRawOriginal( 'created_at' );

		return '' === $when ? null : new Fluent_Date( $when, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * The WordPress user of the order's customer, 0 for a guest.
	 *
	 * @return int
	 */
	public function get_customer_id() {
		return (int) ( $this->model->customer->user_id ?? 0 );
	}

	/**
	 * The succeeded charge of the order, or null.
	 *
	 * @return object|null
	 */
	private function charge() {
		return \FluentCart\App\Models\OrderTransaction::query()
			->where( 'order_id', (int) $this->model->id )
			->where( 'transaction_type', 'charge' )
			->where( 'status', 'succeeded' )
			->orderBy( 'id', 'DESC' )
			->first();
	}

	/**
	 * A transaction's meta as an array (FluentCart casts it; a raw row holds JSON).
	 *
	 * @param object $row Transaction.
	 * @return array
	 */
	public static function row_meta( $row ) {
		$meta = $row->meta;

		if ( is_string( $meta ) ) {
			$meta = json_decode( $meta, true );
		}

		return is_array( $meta ) ? $meta : (array) $meta;
	}

	/**
	 * The refunds of the order, newest first, as WooCommerce lists them.
	 *
	 * @return Fluent_Refund[]
	 */
	public function get_refunds() {
		$refunds = array();
		$rows    = \FluentCart\App\Models\OrderTransaction::query()
			->where( 'order_id', (int) $this->model->id )
			->where( 'transaction_type', 'refund' )
			->where( 'status', 'refunded' )
			->orderBy( 'id', 'DESC' )
			->get();

		foreach ( $rows as $row ) {
			// A refund FluentCart has not counted yet (local_sync pending) is not one yet.
			if ( 'pending' !== ( self::row_meta( $row )['local_sync'] ?? '' ) ) {
				$refunds[] = new Fluent_Refund( $this, $row );
			}
		}

		return $refunds;
	}

	/**
	 * Products before their discounts, without tax.
	 *
	 * @return string
	 */
	public function get_subtotal() {
		return self::sum( $this->get_items(), 'get_subtotal' );
	}

	/**
	 * Fees without tax.
	 *
	 * @return string
	 */
	public function get_total_fees() {
		return self::sum( $this->get_items( 'fee' ), 'get_total' );
	}

	/**
	 * Discount of the products without tax.
	 *
	 * @return string
	 */
	public function get_total_discount() {
		return number_format( (float) $this->get_subtotal() - (float) self::sum( $this->get_items(), 'get_total' ), 2, '.', '' );
	}

	/**
	 * Tax of the products, fees and delivery.
	 *
	 * @return string
	 */
	public function get_total_tax() {
		return number_format( (float) self::sum( $this->get_items( array( 'line_item', 'fee' ) ), 'get_total_tax' ) + (float) $this->get_shipping_tax(), 2, '.', '' );
	}

	/**
	 * The rows of the totals table the documents ask about: a discount row when there is a discount.
	 *
	 * @return array
	 */
	public function get_order_item_totals() {
		$discount = (float) $this->get_total_discount();

		return $discount > 0 ? array(
			'discount' => array(
				'label' => __( 'Discount:', 'nashenski-commerce' ),
				'value' => Shop::price( $discount, $this->get_currency() ),
			),
		) : array();
	}

	/**
	 * Tax by rate as WooCommerce's get_tax_totals() gives it (code => label, amount), from the stored tax of
	 * each line; the delivery's tax only when asked (it is when the shop collects the delivery).
	 *
	 * @param bool $with_delivery Count the delivery's tax.
	 * @return object[]
	 */
	public function get_tax_totals( $with_delivery = true ) {
		$amounts = array();
		$lines   = $this->get_items( $with_delivery ? array( 'line_item', 'fee', 'shipping' ) : array( 'line_item', 'fee' ) );

		foreach ( $lines as $line ) {
			$tax = (float) $line->get_total_tax();

			if ( 0.0 !== $tax ) {
				$rate             = (string) round( (float) ( $line->get_tax_rate() ?? \Nashenski\Core\Vat::fluent_rate( $line->get_total(), $tax ) ), 2 );
				$amounts[ $rate ] = ( $amounts[ $rate ] ?? 0.0 ) + $tax;
			}
		}

		ksort( $amounts, SORT_NUMERIC );
		$totals = array();

		foreach ( $amounts as $rate => $amount ) {
			$totals[ 'VAT-' . $rate ] = (object) array(
				/* translators: %s: VAT rate in percent */
				'label'  => sprintf( __( 'VAT %s%%', 'nashenski-commerce' ), $rate ),
				'amount' => round( $amount, 2 ),
			);
		}

		return $totals;
	}

	/**
	 * Two-decimal sum of a getter over lines.
	 *
	 * @param array  $lines  Lines.
	 * @param string $getter Method.
	 * @return string
	 */
	private static function sum( $lines, $getter ) {
		$sum = 0.0;

		foreach ( $lines as $line ) {
			$sum += (float) $line->{$getter}();
		}

		return number_format( $sum, 2, '.', '' );
	}

	/**
	 * The customer's email: FluentCart keeps it on the customer.
	 *
	 * @return string
	 */
	public function get_billing_email() {
		return $this->get_address()['email'];
	}

	/**
	 * Name of the delivery address.
	 *
	 * @return string
	 */
	public function get_formatted_shipping_full_name() {
		$address = $this->get_address( 'shipping' );

		return trim( $address['first_name'] . ' ' . $address['last_name'] );
	}

	/**
	 * Billing or delivery address by WooCommerce's field names. FluentCart keeps one name (the first word
	 * is the first name), and the phone and company in the address meta.
	 *
	 * @param string $type billing or shipping.
	 * @return array
	 */
	public function get_address( $type = 'billing' ) {
		$type = 'shipping' === $type ? 'shipping' : 'billing';

		if ( ! isset( $this->addresses[ $type ] ) ) {
			$row     = 'shipping' === $type ? $this->model->shipping_address : $this->model->billing_address;
			$name    = $row ? preg_split( '/\s+/', trim( (string) $row->name ), 2 ) : array();
			$address = array(
				'first_name' => (string) ( $name[0] ?? '' ),
				'last_name'  => (string) ( $name[1] ?? '' ),
				'company'    => $row ? (string) $row->company_name : '',
				'phone'      => $row ? (string) $row->phone : '',
			);

			foreach ( array( 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
				$address[ $field ] = $row ? (string) $row->{$field} : '';
			}

			if ( 'billing' === $type ) {
				$address['email'] = (string) ( $this->model->customer->email ?? '' );
			}

			$this->addresses[ $type ] = $address;
		}

		return $this->addresses[ $type ];
	}

	/**
	 * The address getters of WooCommerce, get_billing_city() and the rest of FIELDS.
	 *
	 * @param string $name Method.
	 * @param array  $args Arguments.
	 * @return string
	 * @throws \BadMethodCallException For any other method.
	 */
	public function __call( $name, $args ) {
		if ( preg_match( '/^get_(billing|shipping)_([a-z0-9_]+)$/', $name, $match ) && in_array( $match[2], self::FIELDS, true ) ) {
			return $this->get_address( $match[1] )[ $match[2] ];
		}

		throw new \BadMethodCallException( esc_html( 'A FluentCart order has no ' . $name . '().' ) );
	}

	/**
	 * The delivery line, as WC_Order::get_shipping_methods() (On_Request::in_order() reads it).
	 *
	 * @return Fluent_Line[]
	 */
	public function get_shipping_methods() {
		return $this->get_items( 'shipping' );
	}

	/**
	 * Order lines by id, in the order of the types asked.
	 *
	 * @param string|string[] $types line_item, fee, shipping.
	 * @return Fluent_Line[]
	 */
	public function get_items( $types = 'line_item' ) {
		$this->lines = $this->lines ?? $this->build_lines();
		$found       = array();

		foreach ( (array) $types as $type ) {
			$found += $this->lines[ $type ] ?? array();
		}

		return $found;
	}

	/**
	 * The boxes a waybill sends, as the checkout packed them (Fluent_Line::package() over the package each
	 * item kept): the units of one package share its box. get_items() stays one line per order item, for the
	 * documents and the other couriers.
	 *
	 * @return array contents: data (a Fluent_Line) and quantity (the boxes, or the units of an unsized line).
	 */
	public function package() {
		$lines = $this->get_items();
		$items = array();

		foreach ( $this->model->order_items as $item ) {
			// A signup fee or a bundle's child is saved as its own item with the parent's fulfillment type but no package: the checkout never packed it.
			if ( isset( $lines[ (int) $item->id ] ) && ! in_array( (string) $item->payment_type, array( 'signup_fee', 'bundle' ), true ) ) {
				$items[] = array(
					'fulfillment_type' => (string) ( $item->fulfillment_type ?? '' ),
					'quantity'         => (int) $item->quantity,
					// The line's name, with its variation, as the label named it before.
					'post_title'       => $lines[ (int) $item->id ]->get_name(),
					'other_info'       => (array) $item->other_info,
				);
			}
		}

		return Fluent_Line::package( $items, true );
	}

	/**
	 * The lines: FluentCart's order items (a fee item is a fee line) and one delivery line from the
	 * order's chosen rate.
	 *
	 * @return array
	 */
	private function build_lines() {
		$lines = array(
			'line_item' => array(),
			'fee'       => array(),
			'shipping'  => array(),
		);
		$store = Helper::shopConfig( 'weight_unit' );
		$cm    = Fluent_Line::CM;

		foreach ( $this->model->order_items as $item ) {
			$type  = 'fee' === $item->payment_type ? 'fee' : 'line_item';
			$info  = (array) $item->other_info;
			$name  = (string) ( $item->post_title ? $item->post_title : $item->title );
			$size  = $cm[ $info['package_dimension_unit'] ?? 'cm' ] ?? 1;
			$unit  = (string) ( $info['weight_unit'] ?? ( $store ? $store : 'kg' ) );
			$extra = (string) $item->title;

			// A variation shows as "Product - Variation", as FluentCart's own shipment list names it.
			if ( 'simple' !== ( $info['variation_type'] ?? '' ) && '' !== $extra && $extra !== $name ) {
				$name .= ' - ' . $extra;
			}

			$lines[ $type ][ (int) $item->id ] = new Fluent_Line(
				$this,
				$type,
				array(
					'id'         => (int) $item->id,
					'product_id' => (int) $item->post_id,
					'name'       => $name,
					'quantity'   => (int) $item->quantity,
					'total'      => self::money( $this->net( $item->line_total, $item->tax_amount ) ),
					'total_tax'  => self::money( $item->tax_amount ),
					'rate'       => self::stored_rate( $item->line_meta ),
				) + $this->before_discount( $item ) + array(
					'weight' => (float) Helper::convertWeight( (float) ( $info['weight'] ?? 0 ), $unit, 'kg' ),
					'length' => (float) ( $info['package_length'] ?? 0 ) * $size,
					'width'  => (float) ( $info['package_width'] ?? 0 ) * $size,
					'height' => (float) ( $info['package_height'] ?? 0 ) * $size,
				)
			);
		}

		$config = (array) $this->model->config;

		if ( ! empty( $config['shipping_carrier'] ) || ! empty( $config['shipping_method_id'] ) ) {
			// Who collects the delivery, as the checkout stored it (Courier\Fluent_Fee); orders from before it: the shop, as F3a charged them.
			$payer                = (string) $this->get_meta( \Nashenski\Courier\Fee::PAYER_META );
			$lines['shipping'][0] = new Fluent_Line(
				$this,
				'shipping',
				array(
					'name'      => (string) ( $config['shipping_method_title'] ?? '' ),
					'total'     => $this->get_shipping_total(),
					'total_tax' => $this->get_shipping_tax(),
					'rate'      => 0.0 !== (float) $this->get_shipping_tax() ? \Nashenski\Core\Vat::DELIVERY_RATE : null,
					'method_id' => (string) ( $config['shipping_carrier'] ?? '' ),
					'meta'      => array(
						'_nashenski_delivery'              => $this->delivery_type( (string) ( $config['shipping_method_id'] ?? '' ) ),
						'_nashenski_pickup'                => $this->get_meta( '_nashenski_pickup' ),
						\Nashenski\Courier\Fee::PAYER_META => '' === $payer ? 'shop' : $payer,
						\Nashenski\Courier\Fee::FEE_META   => (string) $this->get_meta( \Nashenski\Courier\Fee::FEE_META ),
						\Nashenski\Courier\Fee::CURRENCY_META => (string) $this->get_meta( \Nashenski\Courier\Fee::CURRENCY_META ),
						// The delivery price to be agreed, as the checkout saved it (Checkout\Fluent_Pickers::save()).
						\Nashenski\Pricing\On_Request::META => (string) $this->get_meta( \Nashenski\Pricing\On_Request::META ),
					),
				)
			);
		}

		return $lines;
	}

	/**
	 * The delivery type of the order's courier rate, as the WooCommerce delivery line keeps it: what the picker
	 * saved (office, automat, locker, apm), else the type the rate id names (nashenski_econt:address), because
	 * an address rate saves no place and so no type.
	 *
	 * @param string $rate FluentCart's rate id of the order.
	 * @return string
	 */
	private function delivery_type( $rate ) {
		$saved = (string) $this->get_meta( '_nashenski_delivery' );

		if ( '' !== $saved || ! preg_match( '/^nashenski_([a-z]+):([a-z]+)$/', $rate, $match ) ) {
			return $saved;
		}

		return \Nashenski\Pricing\Delivery_Price::TYPES[ $match[1] ][ $match[2] ] ?? '';
	}

	/**
	 * The VAT rate FluentCart's tax module stored on a line (line_meta.tax_config.rates, the shipping
	 * ones left out), or null without one.
	 *
	 * @param mixed $line_meta Item line_meta (array, or JSON from a raw row).
	 * @return float|null
	 */
	private static function stored_rate( $line_meta ) {
		$line_meta = is_string( $line_meta ) ? json_decode( $line_meta, true ) : (array) $line_meta;
		$rates     = (array) ( $line_meta['tax_config']['rates'] ?? array() );
		$found     = null;

		foreach ( $rates as $rate ) {
			$rate = (array) $rate;

			if ( empty( $rate['for_shipping'] ) && isset( $rate['rate_percent'] ) ) {
				$found = ( $found ?? 0.0 ) + (float) $rate['rate_percent'];
			}
		}

		return $found;
	}

	/**
	 * A product line before its discount, without tax: subtotal and subtotal_tax. Without a discount these
	 * are the stored total and tax; with one the tax before it is worked out at the line's rate.
	 *
	 * @param object $item FluentCart order item.
	 * @return array
	 */
	private function before_discount( $item ) {
		$gross = null === $item->subtotal ? (float) $item->line_total : (float) $item->subtotal;
		$tax   = (float) $item->tax_amount;

		if ( (float) $item->line_total === $gross || 0.0 === $tax ) {
			$tax = $gross === (float) $item->line_total ? $tax : 0.0;

			return array(
				'subtotal'     => self::money( $this->net( $gross, $tax ) ),
				'subtotal_tax' => self::money( $tax ),
			);
		}

		$rate = self::stored_rate( $item->line_meta ) ?? \Nashenski\Core\Vat::fluent_rate( $this->net( $item->line_total, $tax ), $tax );
		$tax  = $this->tax_added() ? $gross * $rate / 100 : $gross - $gross / ( 1 + $rate / 100 );

		return array(
			'subtotal'     => self::money( $this->net( $gross, $tax ) ),
			'subtotal_tax' => self::money( $tax ),
		);
	}

	/**
	 * Not on FluentCart: the order keeps the totals its checkout set.
	 *
	 * @param bool $and_taxes Kept for WooCommerce's signature.
	 * @throws \LogicException Always.
	 */
	public function calculate_totals( $and_taxes = true ) {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @throws \LogicException Always.
	 */
	public function calculate_shipping() {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @throws \LogicException Always.
	 */
	public function update_taxes() {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Throws for a write of the totals.
	 *
	 * @param string $method Method.
	 * @throws \LogicException Always.
	 */
	private static function refuse( $method ) {
		throw new \LogicException( esc_html( 'A FluentCart order keeps the totals its checkout set: ' . $method . '() is not available.' ) );
	}
}
