<?php
/**
 * Fixed lists the settings, documents and exports choose from.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

use Nashenski\Core\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Lists of VAT groups, payment and refund types, provinces, couriers, and CSV rows.
 */
class Lists {

	/**
	 * Bulgarian provinces in the order of their WooCommerce state codes BG-01 to BG-28.
	 */
	const PROVINCES = array( 'Благоевград', 'Бургас', 'Варна', 'Велико Търново', 'Видин', 'Враца', 'Габрово', 'Добрич', 'Кърджали', 'Кюстендил', 'Ловеч', 'Монтана', 'Пазарджик', 'Перник', 'Плевен', 'Пловдив', 'Разград', 'Русе', 'Силистра', 'Сливен', 'Смолян', 'София', 'София Област', 'Стара Загора', 'Търговище', 'Хасково', 'Шумен', 'Ямбол' );

	/**
	 * The VAT groups of the shop setting (Latin letters) with their rate in percent.
	 *
	 * @return array
	 */
	public static function vat_groups() {
		return array_combine( array( 'a', 'b', 'g' ), array( '0', '20', '9' ) );
	}

	/**
	 * How a refund was paid back, for the refunded order in the NRA audit file.
	 *
	 * @return array Id => array( id, label ).
	 */
	public static function refund_ways() {
		return self::with_ids(
			array(
				1 => __( 'Refund to the payment account', 'nashenski-commerce' ),
				2 => __( 'Refund to the card', 'nashenski-commerce' ),
				3 => __( 'Refund in cash', 'nashenski-commerce' ),
				4 => __( 'Another refund method', 'nashenski-commerce' ),
			)
		);
	}

	/**
	 * Payment types of the NRA audit file, chosen per payment method.
	 *
	 * @return array Id => array( id, label ).
	 */
	public static function payment_kinds() {
		return self::with_ids(
			array(
				1 => __( 'Exempt by Art. 3, paid without a postal money transfer', 'nashenski-commerce' ),
				2 => __( 'Card payment through a virtual POS', 'nashenski-commerce' ),
				3 => __( 'Cash on delivery by postal money transfer', 'nashenski-commerce' ),
				4 => __( 'A provider of payment services', 'nashenski-commerce' ),
				5 => __( 'Another payment type', 'nashenski-commerce' ),
				6 => __( 'Shown on a cash register receipt', 'nashenski-commerce' ),
			)
		);
	}

	/**
	 * The payment type names the audit file uses, by id.
	 *
	 * @return array
	 */
	public static function payment_kind_names() {
		return array_combine( range( 1, 6 ), array( 'WithoutPostPayment', 'VirtualPOSTerminal', 'WithPostPayment', 'PaymentService', 'Other', 'ReflectedWithReceipt' ) );
	}

	/**
	 * WooCommerce tax classes by slug, the standard one first.
	 *
	 * @return array Slug => array( id, label ).
	 */
	public static function tax_classes() {
		$labels = array( 'standard' => __( 'Standard rate', 'nashenski-commerce' ) );
		foreach ( \WC_Tax::get_tax_classes() as $class_name ) {
			$labels[ sanitize_title( $class_name ) ] = esc_html( $class_name );
		}

		return self::with_ids( $labels );
	}

	/**
	 * Key => label pairs as the rows a select in the label scripts reads.
	 *
	 * @param array|null $items      Key => label.
	 * @param bool       $label_ids  Use the label as the id too.
	 * @param array      $extra_keys Keys added to every row (they win over the others).
	 * @return array[]
	 */
	public static function select_rows( $items, $label_ids = false, $extra_keys = array() ) {
		$rows = array();
		foreach ( (array) $items as $key => $label ) {
			$rows[] = array_merge( array_combine( array( 'id', 'orig_key', 'label' ), array( $label_ids ? $label : $key, $key, $label ) ), $extra_keys );
		}

		return $rows;
	}

	/**
	 * Bulgarian provinces by WooCommerce state code, an empty entry first.
	 *
	 * @return array
	 */
	public static function provinces() {
		$codes = array_map( fn( $n ) => sprintf( 'BG-%02d', $n ), range( 1, count( self::PROVINCES ) ) );

		return array( '' => '' ) + array_combine( $codes, self::PROVINCES );
	}

	/**
	 * Whether the customer may open the parcel, and test it, before paying. The keys are stored.
	 *
	 * @return array
	 */
	public static function parcel_checks() {
		return array_combine( array( 'no', 'review', 'test' ), array( __( 'No', 'nashenski-commerce' ), __( 'Open and look', 'nashenski-commerce' ), __( 'Open, look and test', 'nashenski-commerce' ) ) );
	}

	/**
	 * Courier names by slug, in the order of Plugin::COURIERS. Call from hooks at or after init.
	 *
	 * @return array
	 */
	public static function couriers() {
		$names = array(
			'econt'  => __( 'Econt', 'nashenski-commerce' ),
			'speedy' => __( 'Speedy', 'nashenski-commerce' ),
			'boxnow' => __( 'BOX NOW', 'nashenski-commerce' ),
			'pigeon' => __( 'Pigeon Express', 'nashenski-commerce' ),
		);

		return array_merge( array_flip( Commerce::COURIERS ), $names );
	}

	/**
	 * The rows of a CSV file whose first line names the columns. Rows shorter than the header are
	 * left out; cells past it are dropped. A missing file throws RuntimeException.
	 *
	 * @param string $path File.
	 * @return array[] Column => value.
	 */
	public static function csv_rows( $path ) {
		$file = new \SplFileObject( $path );
		$file->setFlags( \SplFileObject::READ_CSV | \SplFileObject::READ_AHEAD | \SplFileObject::SKIP_EMPTY | \SplFileObject::DROP_NEW_LINE );
		$file->setCsvControl( ',', '"', '\\' );
		$columns = null;
		$rows    = array();
		foreach ( $file as $cells ) {
			if ( null === $columns ) {
				$columns = $cells;
			} elseif ( count( $cells ) >= count( $columns ) ) {
				// A column named twice keeps its last cell.
				$rows[] = array_combine( $columns, array_slice( $cells, 0, count( $columns ) ) );
			}
		}

		return $rows;
	}

	/**
	 * Labels by id as rows with the id inside.
	 *
	 * @param array $labels Id => label.
	 * @return array
	 */
	private static function with_ids( $labels ) {
		$rows = array();
		foreach ( $labels as $id => $label ) {
			$rows[ $id ] = compact( 'id', 'label' );
		}

		return $rows;
	}
}
