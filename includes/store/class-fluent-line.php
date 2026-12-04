<?php
/**
 * A line of a FluentCart order as the label code reads WooCommerce order lines.
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * A product, fee or the one delivery line of a Fluent_Order, under WC_Order_Item's method names. A
 * product line is its own product (get_product() returns the line), already in kg and cm. The line
 * reads as an array too ($line['quantity']), as WooCommerce lines do. Writes throw: a FluentCart order
 * keeps the lines its checkout set.
 */
class Fluent_Line implements \ArrayAccess {

	/** Centimetres in one unit of FluentCart's package sizes (its dimension units). */
	const CM = array(
		'mm' => 0.1,
		'cm' => 1,
		'm'  => 100,
		'in' => 2.54,
	);

	/**
	 * The order.
	 *
	 * @var Fluent_Order
	 */
	private $order;

	/**
	 * Line type: line_item, fee or shipping.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * Line data: id, product_id (FluentCart product), name, quantity, total, total_tax, weight (kg), length, width, height (cm), method_id, meta.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * A line.
	 *
	 * @param Fluent_Order $order Order.
	 * @param string       $type  Line type.
	 * @param array        $data  Line data.
	 */
	public function __construct( $order, $type, array $data ) {
		$this->order = $order;
		$this->type  = $type;
		$this->data  = $data + array(
			'id'        => 0,
			'name'      => '',
			'quantity'  => 1,
			'total'     => '0.00',
			'total_tax' => '0.00',
			'rate'      => null,
			'weight'    => 0.0,
			'length'    => 0.0,
			'width'     => 0.0,
			'height'    => 0.0,
			'method_id' => '',
			'meta'      => array(),
		);
	}

	/**
	 * FluentCart cart lines as a WooCommerce shipping package, for the box packers and the locker checks. As
	 * FluentCart packs them (BoxPacker): the physical lines of one shipping package share its box, split into
	 * more boxes only where the package's most weight makes it, so each box is an item of the package's sides
	 * in cm with its share of the weight in kg. A line whose package has no sides stays its own unsized item,
	 * so the packers carry its weight, as a WooCommerce product without sizes. A box's name lists the names of
	 * its lines.
	 *
	 * @param mixed $items    FluentCart cart lines (a quote's items or a cart's cart_data), or order items as arrays.
	 * @param bool  $snapshot Read each line's package from the copy FluentCart kept on the order item, not the shop's packages now.
	 * @return array contents: data (a Fluent_Line without an order) and quantity (the boxes, or the line's units).
	 */
	public static function package( $items, $snapshot = false ) {
		$helper = \FluentCart\App\Helpers\Helper::class;
		$store  = $helper::shopConfig( 'weight_unit' );
		$store  = $store ? $store : 'kg';
		$rows   = array();
		$boxes  = array();

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! is_array( $item ) || 'physical' !== ( $item['fulfillment_type'] ?? '' ) ) {
				continue;
			}

			$info = (array) ( $item['other_info'] ?? array() );
			$slug = (string) ( $info['package_slug'] ?? '' );
			// shortcut: FluentCart's package is the box the products ship in, used as their size (as FluentCart packs and labels them); give products their own sizes if FluentCart adds them.
			$box  = $snapshot ? self::snapshot( $info ) : (array) $helper::getPackageBySlug( $slug );
			$cm   = self::CM[ $box['dimension_unit'] ?? 'cm' ] ?? 1;
			$qty  = (int) ( $item['quantity'] ?? 1 );
			$line = new self(
				null,
				'line_item',
				array(
					'name'     => (string) ( $item['post_title'] ?? $item['title'] ?? '' ),
					'quantity' => $qty,
					'weight'   => (float) $helper::convertWeight( (float) ( $info['weight'] ?? 0 ), $info['weight_unit'] ?? $store, 'kg' ),
					'length'   => (float) ( $box['length'] ?? 0 ) * $cm,
					'width'    => (float) ( $box['width'] ?? 0 ) * $cm,
					'height'   => (float) ( $box['height'] ?? 0 ) * $cm,
				)
			);

			if ( null === \Nashenski\Packing\Box_Size::sides_mm( $line ) ) {
				$rows[] = array(
					'data'     => $line,
					'quantity' => $qty,
				);
				continue;
			}

			// FluentCart's box key: the package found (a blank or stale slug falls back to the default one).
			$key = 'box:' . (string) ( $box['slug'] ?? $slug );

			if ( ! isset( $boxes[ $key ] ) ) {
				$rows[]        = $key;
				$boxes[ $key ] = array(
					'line'  => $line,
					'kg'    => 0.0,
					'max'   => (float) $helper::convertWeight( (float) ( $box['max_weight'] ?? 0 ), $box['weight_unit'] ?? $store, 'kg' ),
					'names' => array(),
				);
			}

			$boxes[ $key ]['kg']     += $line->get_weight() * max( 1, $qty );
			$boxes[ $key ]['names'][] = $line->get_name();
		}

		foreach ( $rows as $n => $row ) {
			if ( is_string( $row ) ) {
				$group      = $boxes[ $row ];
				$count      = $group['max'] > 0 && $group['kg'] > $group['max'] ? (int) ceil( $group['kg'] / $group['max'] ) : 1;
				$rows[ $n ] = array(
					'data'     => new self(
						null,
						'line_item',
						array(
							'name'     => implode( ', ', array_unique( $group['names'] ) ),
							'quantity' => $count,
							'weight'   => $group['kg'] / $count,
						) + $group['line']->data
					),
					'quantity' => $count,
				);
			}
		}

		return array( 'contents' => $rows );
	}

	/**
	 * The package FluentCart copied onto an order item at checkout, in getPackageBySlug()'s keys. FluentCart
	 * copies the package it found (its default one for a blank or deleted slug) but keeps the slug as stored,
	 * so the box is keyed by what it copied, never by package_slug: items the checkout put in one box share it.
	 *
	 * @param array $info The item's other_info.
	 * @return array
	 */
	private static function snapshot( array $info ) {
		$box = array();
		$key = array( $info['package_name'] ?? '' );

		// A package without weight_unit reads in the shop's unit; FluentCart's copy writes kg.
		foreach ( array( 'length', 'width', 'height', 'dimension_unit', 'max_weight', 'weight_unit' ) as $field ) {
			if ( isset( $info[ 'package_' . $field ] ) ) {
				$box[ $field ] = $info[ 'package_' . $field ];
			}

			$key[] = $box[ $field ] ?? '';
		}

		$box['slug'] = implode( ' ', $key );

		return $box;
	}

	/**
	 * Line id (FluentCart's order item id; 0 for the delivery line).
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->data['id'];
	}

	/**
	 * Line type.
	 *
	 * @return string
	 */
	public function get_type() {
		return $this->type;
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function get_name() {
		return $this->data['name'];
	}

	/**
	 * Quantity.
	 *
	 * @return int
	 */
	public function get_quantity() {
		return $this->data['quantity'];
	}

	/**
	 * Total without tax, two decimals.
	 *
	 * @return string
	 */
	public function get_total() {
		return $this->data['total'];
	}

	/**
	 * Tax, two decimals.
	 *
	 * @return string
	 */
	public function get_total_tax() {
		return $this->data['total_tax'];
	}

	/**
	 * Before the line's discount, without tax (the delivery and fees have none: their total).
	 *
	 * @return string
	 */
	public function get_subtotal() {
		return $this->data['subtotal'] ?? $this->data['total'];
	}

	/**
	 * Tax before the line's discount.
	 *
	 * @return string
	 */
	public function get_subtotal_tax() {
		return $this->data['subtotal_tax'] ?? $this->data['total_tax'];
	}

	/**
	 * The VAT rate FluentCart stored for the line (its tax rates added up), or null when it stored none.
	 * The delivery's is the courier's 20% when FluentCart taxed it.
	 *
	 * @return float|null
	 */
	public function get_tax_rate() {
		return $this->data['rate'];
	}

	/**
	 * Weight of one unit in kg.
	 *
	 * @return float
	 */
	public function get_weight() {
		return $this->data['weight'];
	}

	/**
	 * Length of the package in cm.
	 *
	 * @return float
	 */
	public function get_length() {
		return $this->data['length'];
	}

	/**
	 * Width of the package in cm.
	 *
	 * @return float
	 */
	public function get_width() {
		return $this->data['width'];
	}

	/**
	 * Height of the package in cm.
	 *
	 * @return float
	 */
	public function get_height() {
		return $this->data['height'];
	}

	/**
	 * Delivery line: the FluentCart carrier, nashenski_{courier} for ours.
	 *
	 * @return string
	 */
	public function get_method_id() {
		return $this->data['method_id'];
	}

	/**
	 * FluentCart carriers have no zone instances.
	 *
	 * @return int
	 */
	public function get_instance_id() {
		return 0;
	}

	/**
	 * A meta value of the line, '' when it has none.
	 *
	 * @param string $key     Meta key.
	 * @param bool   $single  Kept for WooCommerce's signature.
	 * @param string $context Kept for WooCommerce's signature.
	 * @return mixed
	 */
	public function get_meta( $key = '', $single = true, $context = 'view' ) {
		return $this->data['meta'][ $key ] ?? '';
	}

	/**
	 * The order of the line.
	 *
	 * @return Fluent_Order
	 */
	public function get_order() {
		return $this->order;
	}

	/**
	 * A product line is its own product; other lines have none.
	 *
	 * @return Fluent_Line|null
	 */
	public function get_product() {
		return 'line_item' === $this->type ? $this : null;
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param mixed $value Value.
	 * @throws \LogicException Always.
	 */
	public function set_total( $value ) {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param mixed $value Value.
	 * @throws \LogicException Always.
	 */
	public function set_taxes( $value ) {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param array $args Arguments.
	 * @throws \LogicException Always.
	 */
	public function calculate_taxes( $args = array() ) {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 * @param int    $id    Meta id.
	 * @throws \LogicException Always.
	 */
	public function update_meta_data( $key, $value, $id = 0 ) {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param string $key Meta key.
	 * @throws \LogicException Always.
	 */
	public function delete_meta_data( $key ) {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @throws \LogicException Always.
	 */
	public function save() {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Whether a key of the line reads as an array value.
	 *
	 * @param mixed $offset Key.
	 * @return bool
	 */
	public function offsetExists( $offset ): bool {
		return isset( $this->data[ $offset ] );
	}

	/**
	 * A key of the line, as $line['quantity'].
	 *
	 * @param mixed $offset Key.
	 * @return mixed
	 */
	public function offsetGet( $offset ): mixed {
		return $this->data[ $offset ] ?? null;
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param mixed $offset Key.
	 * @param mixed $value  Value.
	 * @throws \LogicException Always.
	 */
	public function offsetSet( $offset, $value ): void {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Not on FluentCart.
	 *
	 * @param mixed $offset Key.
	 * @throws \LogicException Always.
	 */
	public function offsetUnset( $offset ): void {
		self::refuse( __FUNCTION__ );
	}

	/**
	 * Throws for a write.
	 *
	 * @param string $method Method.
	 * @throws \LogicException Always.
	 */
	private static function refuse( $method ) {
		throw new \LogicException( esc_html( 'A FluentCart order line keeps what its checkout set: ' . $method . '() is not available.' ) );
	}
}
