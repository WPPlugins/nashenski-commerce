<?php
/**
 * The "Nashenski delivery" advanced filter of FluentCart's orders list.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Core\Lists;
use Nashenski\Core\Settings;
use Nashenski\Courier\Automation;
use Nashenski\Courier\Waybills;

defined( 'ABSPATH' ) || exit;

/**
 * Two filters in FluentCart's own orders list (its advanced filter, which FluentCart runs with FluentCart Pro): the
 * courier of the order (config.shipping_carrier) and the state of its waybill: none yet, made, delivered or returned.
 * A filter that holds several values follows the operator FluentCart passes, as it does for its own: "in" keeps an
 * order that matches any of them, "in all" one that matches every one, "not in" and "not in all" one that matches none.
 * Only values of the fixed lists below reach the query, each as a bound value, never a part of the SQL.
 */
class Fluent_Delivery_Filter {

	/**
	 * Key of the filter group, and its two filters.
	 */
	const GROUP = 'nashenski';

	/**
	 * Waybill states the filter offers, by value.
	 */
	const STATES = array( 'none', 'made', 'delivered', 'returned' );

	/**
	 * The operators that leave out what the filter names, as FluentCart's own Order Type filter reads them.
	 */
	const EXCLUDING = array( 'not_in', 'not_contains', 'not_in_all' );

	/**
	 * Hooks the filter options.
	 */
	public static function start() {
		add_filter( 'fluent_cart/orders_filter_options', array( __CLASS__, 'options' ) );
	}

	/**
	 * The courier ids FluentCart stores (config.shipping_carrier) with the courier names.
	 *
	 * @return array
	 */
	private static function carriers() {
		$carriers = array();

		foreach ( Lists::couriers() as $slug => $name ) {
			$carriers[ 'nashenski_' . $slug ] = $name;
		}

		return $carriers;
	}

	/**
	 * Filter fluent_cart/orders_filter_options: the group "Nashenski delivery" with its two filters, while a courier is on.
	 * The callbacks are closures, as FluentCart's own: FluentCart passes these options to its admin script, where a closure is an empty object.
	 *
	 * @param mixed $filters FluentCart's filter groups by key.
	 * @return mixed
	 */
	public static function options( $filters ) {
		if ( ! is_array( $filters ) || ! Settings::any_courier() ) {
			return $filters;
		}

		$filters[ self::GROUP ] = array(
			'label'    => __( 'Nashenski delivery', 'nashenski-commerce' ),
			'value'    => self::GROUP,
			'children' => array(
				array(
					'label'       => __( 'Courier', 'nashenski-commerce' ),
					'value'       => 'courier',
					'type'        => 'selections',
					'filter_type' => 'custom',
					'options'     => self::carriers(),
					'is_multiple' => true,
					'is_only_in'  => true,
					'callback'    => static fn( $query, $item ) => self::courier( $query, $item ),
				),
				array(
					'label'       => __( 'Waybill', 'nashenski-commerce' ),
					'value'       => 'waybill',
					'type'        => 'selections',
					'filter_type' => 'custom',
					'options'     => array(
						'none'      => __( 'None yet', 'nashenski-commerce' ),
						'made'      => __( 'Made', 'nashenski-commerce' ),
						'delivered' => __( 'Delivered', 'nashenski-commerce' ),
						'returned'  => __( 'Returned', 'nashenski-commerce' ),
					),
					'is_multiple' => true,
					'is_only_in'  => true,
					'callback'    => static fn( $query, $item ) => self::waybill( $query, $item ),
				),
			),
		);

		return $filters;
	}

	/**
	 * What the filter item holds that the fixed list allows.
	 *
	 * @param mixed    $item    FluentCart's filter item: value and operator.
	 * @param string[] $allowed The fixed list.
	 * @return string[]
	 */
	private static function picked( $item, $allowed ) {
		return array_values( array_intersect( array_map( 'strval', (array) ( is_array( $item ) ? $item['value'] ?? array() : array() ) ), $allowed ) );
	}

	/**
	 * Whether the filter item excludes what it names ("not in" and the operators of EXCLUDING).
	 *
	 * @param mixed $item FluentCart's filter item.
	 * @return bool
	 */
	private static function excludes( $item ) {
		return is_array( $item ) && in_array( $item['operator'] ?? '', self::EXCLUDING, true );
	}

	/**
	 * Whether the filter item wants every value it names ("in all").
	 *
	 * @param mixed $item FluentCart's filter item.
	 * @return bool
	 */
	private static function wants_all( $item ) {
		return is_array( $item ) && 'in_all' === ( $item['operator'] ?? '' );
	}

	/**
	 * The "Courier" filter of FluentCart's advanced filter: the order's carrier is, or is not, one of the chosen ones; an
	 * order has one carrier, so "in all" of several matches nothing.
	 *
	 * @param object $query FluentCart's order query (the group the filter adds to).
	 * @param mixed  $item  FluentCart's filter item.
	 */
	private static function courier( $query, $item ) {
		$carriers = self::picked( $item, array_keys( self::carriers() ) );

		if ( ! $carriers ) {
			return;
		}

		if ( self::excludes( $item ) ) {
			foreach ( $carriers as $carrier ) {
				$query->where( 'config', 'not like', self::like( $carrier ) );
			}

			return;
		}

		if ( count( $carriers ) > 1 && self::wants_all( $item ) ) {
			$query->whereRaw( '1 = 0' );

			return;
		}

		$query->where(
			function ( $any ) use ( $carriers ) {
				foreach ( $carriers as $carrier ) {
					$any->orWhere( 'config', 'like', self::like( $carrier ) );
				}
			}
		);
	}

	/**
	 * The LIKE pattern of one carrier id in the order's JSON config ("_" escaped, as in Shipping_Stats).
	 *
	 * @param string $carrier Carrier id of the fixed list.
	 * @return string
	 */
	private static function like( $carrier ) {
		return '%"shipping_carrier":"' . str_replace( '_', '\_', $carrier ) . '"%';
	}

	/**
	 * The "Waybill" filter: for each chosen state the order is in it ("in": any of them, "in all": every one) or is not
	 * ("not in": none of them).
	 * None yet is an order of our carriers with no saved label; made is one with a saved label (delivered and returned
	 * orders have one); delivered and returned are the state the hourly check noted.
	 *
	 * @param object $query FluentCart's order query (the group the filter adds to).
	 * @param mixed  $item  FluentCart's filter item.
	 */
	private static function waybill( $query, $item ) {
		$states  = self::picked( $item, self::STATES );
		$exclude = self::excludes( $item );
		$every   = $exclude || self::wants_all( $item );

		if ( ! $states ) {
			return;
		}

		$query->where(
			function ( $group ) use ( $states, $exclude, $every ) {
				foreach ( $states as $state ) {
					$group->{ $every ? 'where' : 'orWhere' }(
						function ( $one ) use ( $state, $exclude ) {
							self::in_state( $one, $state, $exclude );
						}
					);
				}
			}
		);
	}

	/**
	 * One state as a condition: the order is in it, or with $exclude is not.
	 *
	 * @param object $query   Query group.
	 * @param string $state   One of STATES.
	 * @param bool   $exclude The order must not be in the state.
	 */
	private static function in_state( $query, $state, $exclude ) {
		$label = function ( $meta ) {
			$meta->whereIn( 'meta_key', array_values( array_unique( Waybills::SAVED_LABEL_META ) ) )->where( 'meta_value', '!=', '' );
		};

		if ( 'none' === $state ) {
			// Not "none yet" is an order of another carrier or one with a label.
			if ( $exclude ) {
				$query->where( 'config', 'not like', Shipping_Stats::FLUENT_CARRIER_LIKE )->orWhereHas( 'orderMeta', $label );
			} else {
				$query->where( 'config', 'like', Shipping_Stats::FLUENT_CARRIER_LIKE )->whereDoesntHave( 'orderMeta', $label );
			}

			return;
		}

		$has = 'made' === $state ? $label : function ( $meta ) use ( $state ) {
			$meta->where( 'meta_key', Automation::STATE_META )->where( 'meta_value', $state );
		};

		if ( $exclude ) {
			$query->whereDoesntHave( 'orderMeta', $has );
		} else {
			$query->whereHas( 'orderMeta', $has );
		}
	}
}
