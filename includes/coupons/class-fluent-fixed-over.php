<?php
/**
 * A fixed coupon bigger than the order, on FluentCart (docs/plans/coupons.md, C5d).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the Fixed_Over choice to a FluentCart coupon of the type "Fixed" (a store credit or a voucher is a
 * virtual coupon and keeps what is left on the same code). Choice "min": Fluent_Rules::can_use() asks refusal(),
 * which counts the goods the coupon can discount after the coupons applied before it. Choice "credit": when the
 * order is paid the unused part becomes a store credit locked to the billing email, once; FluentCart's paid
 * email says so; a cancelled or fully refunded order takes it back.
 */
class Fluent_Fixed_Over {

	/**
	 * Hooks in (called when FluentCart is active and the coupon module runs).
	 */
	public static function start() {
		// Before FluentCart's paid email (which Fluent_Voucher also waits for), so the email already names the credit.
		add_action( 'fluent_cart/order_paid', array( __CLASS__, 'paid' ), 5 );
		add_action( 'fluent_cart/order_status_changed_to_canceled', array( __CLASS__, 'closed' ) );
		add_action( 'fluent_cart/order_fully_refunded', array( __CLASS__, 'closed' ) );
		add_action( 'fluent_cart/email/order_entitlements', array( __CLASS__, 'email' ) );
	}

	/**
	 * The reason a coupon is refused when its choice is "min": the goods it can discount, after the coupons applied
	 * before it (FluentCart hands the lines with their coupon discount so far), come to less than its amount. Lines
	 * FluentCart locks, or our product rules skip, are not counted. FluentCart's own product conditions are not
	 * read, and a cart in another currency (multi-currency) is not checked.
	 *
	 * @param object $coupon FluentCart's coupon.
	 * @param array  $rules  Its rules.
	 * @param object $cart   FluentCart's cart.
	 * @param array  $items  The cart's lines as the discount service has them now.
	 * @return string The sentence, '' when the coupon can stay.
	 */
	public static function refusal( $coupon, array $rules, $cart, array $items ) {
		if ( 'fixed' !== (string) $coupon->type || Fixed_Over::MIN !== Fixed_Over::choice( $rules ) ) {
			return '';
		}

		$amount = self::amount( $coupon );
		$left   = 0;

		foreach ( $items as $item ) {
			$item = (array) $item;

			if ( isset( $item['other_info']['fx_base'] ) ) {
				return '';
			}
			if ( 'yes' === ( $item['other_info']['is_locked'] ?? '' ) || Fluent_Rules::skip_item(
				false,
				array(
					'item'   => $item,
					'coupon' => $coupon,
					'cart'   => $cart,
				)
			) ) {
				continue;
			}

			$left += max( 0, (int) ( $item['subtotal'] ?? 0 ) - (int) ( $item['coupon_discount'] ?? 0 ) );
		}

		if ( $amount <= 0 || $left >= $amount ) {
			return '';
		}

		// Prices entered without VAT: the customer sees the goods with VAT, so the sentence names the amount with VAT.
		return Fixed_Over::message( Shop::price( Fixed_Over::needed( $amount / 100, Fluent_Credit::cart_rate( $cart ) ), Shop::currency() ) );
	}

	/**
	 * What a coupon can take off, in cents: its amount, or FluentCart's "maximum discount" of the coupon when that is smaller.
	 *
	 * @param object $coupon FluentCart's coupon.
	 * @return int
	 */
	private static function amount( $coupon ) {
		$amount     = (int) round( (float) $coupon->amount );
		$conditions = is_array( $coupon->conditions ) ? $coupon->conditions : array();
		$max        = (int) ( $conditions['max_discount_amount'] ?? 0 );

		return $max > 0 ? min( $amount, $max ) : $amount;
	}

	/**
	 * Our view of the FluentCart order in event data.
	 *
	 * @param mixed $data Event data (the order model under "order").
	 * @return \Nashenski\Store\Fluent_Order|false
	 */
	private static function view( $data ) {
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$id    = is_object( $model ) ? (int) ( $model->id ?? 0 ) : 0;

		return $id > 0 ? Orders::get( Orders::PREFIX . $id ) : false;
	}

	/**
	 * Action fluent_cart/order_paid (also an order an admin marked paid later): makes the credits once.
	 *
	 * @param array $data The order under "order".
	 */
	public static function paid( $data ) {
		$view = self::view( $data );

		if ( $view ) {
			Fixed_Over::give(
				$view,
				static function () use ( $data ) {
					return self::rows( $data['order'] );
				},
				array( __CLASS__, 'create' ),
				array( __CLASS__, 'money' )
			);
		}
	}

	/**
	 * Actions fluent_cart/order_status_changed_to_canceled and fluent_cart/order_fully_refunded.
	 *
	 * @param array $data The order under "order".
	 */
	public static function closed( $data ) {
		$view = self::view( $data );

		if ( $view ) {
			Fixed_Over::revoke( $view, array( __CLASS__, 'balance' ) );
		}
	}

	/**
	 * The unused part of each fixed coupon of the order whose choice is "credit": the coupon's amount less what it
	 * took, and on prices entered without VAT the rest with the VAT rate the order kept (Fluent_Credit::RATE). An
	 * order in another currency than the shop's makes none: the coupon's amount and what it took would not match.
	 *
	 * @param object $order FluentCart order.
	 * @return array Coupon code => unused amount.
	 */
	public static function rows( $order ) {
		$rows = array();

		if ( ! class_exists( '\FluentCart\App\Models\Coupon' ) || Shop::currency() !== (string) $order->currency ) {
			return $rows;
		}

		$rate            = (float) $order->getMeta( Fluent_Credit::RATE, 0 );
		$applied_coupons = $order->getRelationValue( 'appliedCoupons' );

		// A FluentCart collection is iterable; casting it to an array would give its properties instead.
		foreach ( is_iterable( $applied_coupons ) ? $applied_coupons : array() as $applied ) {
			$coupon = empty( $applied->coupon_id ) ? null : \FluentCart\App\Models\Coupon::find( (int) $applied->coupon_id );

			if ( ! $coupon || 'fixed' !== (string) $coupon->type || Fixed_Over::CREDIT !== Fixed_Over::choice( Fluent_Rules::rules_of( $coupon ) ) ) {
				continue;
			}

			$unused = Fixed_Over::unused( self::amount( $coupon ) / 100, (float) $applied->amount / 100, $rate, 2 );

			if ( $unused > 0 ) {
				$rows[ (string) $applied->code ] = $unused;
			}
		}

		return $rows;
	}

	/**
	 * Makes one credit, locked to the billing email, and marks where it came from.
	 *
	 * @param float  $amount Balance.
	 * @param string $email  Billing email.
	 * @param array  $origin The coupon and the order number.
	 * @return array|null id and code.
	 */
	public static function create( $amount, $email, array $origin ) {
		$credit = Fluent_Credit::find( Fluent_Credit::create( $amount, $email ) );

		if ( ! $credit ) {
			return null;
		}

		update_post_meta( $credit['id'], Credit::REST, $origin );

		return array(
			'id'   => $credit['id'],
			'code' => $credit['code'],
		);
	}

	/**
	 * The balance of a credit, null when it is gone.
	 *
	 * @param int $id Credit id.
	 * @return float|null
	 */
	public static function balance( $id ) {
		return Fluent_Credit::TYPE === get_post_type( $id ) ? Fluent_Credit::row( $id )['balance'] : null;
	}

	/**
	 * FluentCart's paid-order email (the customer's, and the receipt): what the unused part of a coupon became.
	 * FluentCart prints what listeners echo, so the text is escaped here.
	 *
	 * @param array $data order and context (order_paid_customer or payment_receipt).
	 */
	public static function email( $data ) {
		$view = is_array( $data ) && in_array( $data['context'] ?? '', array( 'order_paid_customer', 'payment_receipt' ), true ) ? self::view( $data ) : false;

		foreach ( $view ? Fixed_Over::lines( $view, array( __CLASS__, 'money' ) ) : array() as $line ) {
			echo '<p style="margin:0 0 12px">' . esc_html( $line ) . '</p>';
		}
	}

	/**
	 * Plain-text money in the shop currency.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function money( $amount ) {
		return Shop::price( (float) $amount, Shop::currency() );
	}
}
