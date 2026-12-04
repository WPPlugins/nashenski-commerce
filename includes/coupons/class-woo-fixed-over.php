<?php
/**
 * A fixed coupon bigger than the order, on WooCommerce (docs/plans/coupons.md, C5d).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the Fixed_Over choice to a "Fixed cart discount" promo coupon (a store credit or a voucher keeps what
 * is left on the same code). Choice "min": Woo_Rules::is_valid() asks refusal(), which works the cart out the way
 * WooCommerce does and refuses the coupon when it could not be spent in full. Choice "credit": when the order is
 * paid (processing or completed; cash on delivery only on completed) the unused part becomes a store credit locked to the billing email, once; the
 * customer's processing and completed emails say so; a cancelled or fully refunded order takes it back.
 */
class Woo_Fixed_Over {

	/**
	 * The customer emails that carry the credit.
	 */
	const EMAILS = array( 'customer_processing_order', 'customer_completed_order' );

	/**
	 * Payment methods whose order is processing before it is paid (WooCommerce's cash on delivery, which our
	 * courier methods use too): the credit waits for completed.
	 */
	const LATE = array( 'cod' );

	/**
	 * Hooks in when the coupon module runs.
	 */
	public function __construct() {
		if ( ! Credit::enabled() ) {
			return;
		}

		// Priority 5, with the order object WooCommerce passes: its own email of the completed status hangs on the same
		// action at 10 and reads that very object, so the email already names the credit.
		foreach ( array( 'processing', 'completed' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'paid' ), 5, 2 );
		}
		foreach ( array( 'cancelled', 'refunded' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'closed' ), 10, 2 );
		}
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email' ), 15, 4 );
	}

	/**
	 * Whether a coupon takes part: a fixed cart promo coupon (not a store credit, not a voucher).
	 *
	 * @param mixed $coupon Coupon.
	 * @return bool
	 */
	private static function applies( $coupon ) {
		return Woo_Rules::is_promo( $coupon ) && 'fixed_cart' === $coupon->get_discount_type();
	}

	/**
	 * The reason a coupon is refused when its choice is "min": worked out as WooCommerce works the cart out, with
	 * the coupons it applies before this one (percent and fixed product first, then fixed cart, the smaller
	 * first), the coupon would take less than its amount, because the goods it can discount, after the others,
	 * come to less. Only the cart is checked; an order on the order screen is the shop's own business.
	 *
	 * @param \WC_Coupon $coupon Coupon.
	 * @param array      $rules  Its rules.
	 * @param mixed      $holder The cart, or the order on the order screen.
	 * @return string The sentence, '' when the coupon can stay.
	 */
	public static function refusal( $coupon, array $rules, $holder ) {
		if ( ! $holder instanceof \WC_Cart || Fixed_Over::MIN !== Fixed_Over::choice( $rules ) || ! self::applies( $coupon ) ) {
			return '';
		}

		$amount = wc_add_number_precision( (float) $coupon->get_amount() );

		if ( $amount <= 0 ) {
			return '';
		}

		// The re-check at Place Order runs outside a totals calculation, where a store credit would come off at its gross
		// value, uncapped; inside one it comes off as the cart worked it out. So the same state is made for the work.
		$own = ! Woo_Credit::is_calculating();

		if ( $own ) {
			Woo_Credit::calculating( $holder );
		}

		try {
			$discounts = new \WC_Discounts( $holder );

			foreach ( $holder->get_coupons() as $other ) {
				if ( $other->get_code() !== $coupon->get_code() && self::before( $other, $coupon ) ) {
					$discounts->apply_coupon( $other, false );
				}
			}

			$discounts->apply_coupon( $coupon, false );
			$by_coupon = $discounts->get_discounts_by_coupon( true );
		} finally {
			if ( $own ) {
				Woo_Credit::calculated();
			}
		}

		// WooCommerce spends a fixed cart coupon to the last cent when the goods allow it, so any shortfall is real.
		if ( (int) ( $by_coupon[ $coupon->get_code() ] ?? 0 ) >= $amount ) {
			return '';
		}

		// Prices entered without VAT: the customer sees the goods with VAT, so the sentence names the amount with VAT.
		$rate = wc_tax_enabled() && ! wc_prices_include_tax() ? Woo_Credit::cart_rate( $holder ) : 0.0;

		return Fixed_Over::message( self::money( Fixed_Over::needed( wc_remove_number_precision( $amount ), $rate, wc_get_price_decimals() ) ) );
	}

	/**
	 * Whether WooCommerce applies the first coupon before the second: by type (fixed product, percent, fixed
	 * cart), then the limit of items, then the smaller amount, then the newer coupon (WC_Cart_Totals).
	 * shortcut: not the "calculate discounts sequentially" setting, which orders by the order they were added; fix if a shop asks.
	 *
	 * @param \WC_Coupon $first  Coupon.
	 * @param \WC_Coupon $second Coupon.
	 * @return bool
	 */
	private static function before( $first, $second ) {
		$rank = array(
			'fixed_product' => 1,
			'percent'       => 2,
			'fixed_cart'    => 3,
		);
		$a    = $rank[ $first->get_discount_type() ] ?? 0;
		$b    = $rank[ $second->get_discount_type() ] ?? 0;

		if ( $a !== $b ) {
			return $a < $b;
		}
		if ( $first->get_limit_usage_to_x_items() !== $second->get_limit_usage_to_x_items() ) {
			return $first->get_limit_usage_to_x_items() < $second->get_limit_usage_to_x_items();
		}
		if ( $first->get_amount() !== $second->get_amount() ) {
			return $first->get_amount() < $second->get_amount();
		}

		return $first->get_id() > $second->get_id();
	}

	/**
	 * The order is paid: makes the credits of its fixed coupons that were bigger than the goods, once. An order paid
	 * on delivery goes to processing when it is placed, long before the money is in, so it waits for completed.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    The order WooCommerce is changing (the one its emails read).
	 */
	public static function paid( $order_id, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order || ( 'completed' !== $order->get_status() && in_array( $order->get_payment_method(), self::LATE, true ) ) ) {
			return;
		}

		Fixed_Over::give( $order, array( __CLASS__, 'rows' ), array( __CLASS__, 'create' ), array( __CLASS__, 'money' ) );
	}

	/**
	 * The order was cancelled or fully refunded.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order    The order WooCommerce is changing.
	 */
	public static function closed( $order_id, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );

		if ( $order instanceof \WC_Order ) {
			Fixed_Over::revoke( $order, array( __CLASS__, 'balance' ) );
		}
	}

	/**
	 * The unused part of each fixed coupon of the order whose choice is "credit": the coupon's amount less what it
	 * took (with its VAT when prices include VAT, else without, and then the rest with the order's VAT rate).
	 *
	 * @param \WC_Order $order Order.
	 * @return array Coupon code => unused amount.
	 */
	public static function rows( $order ) {
		$rows = array();

		// The coupon's amount is in the shop's currency; an order in another (a currency switcher) would not match what it took.
		if ( get_woocommerce_currency() !== $order->get_currency() ) {
			return $rows;
		}

		$decimals = wc_get_price_decimals();
		$includes = $order->get_prices_include_tax();
		$rate     = $includes ? 0.0 : self::rate( $order );

		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$coupon = new \WC_Coupon( $item->get_code() );

			if ( ! $coupon->get_id() || ! self::applies( $coupon ) || Fixed_Over::CREDIT !== Fixed_Over::choice( Woo_Rules::rules_of( $coupon ) ) ) {
				continue;
			}

			$taken  = (float) $item->get_discount() + ( $includes ? (float) $item->get_discount_tax() : 0.0 );
			$unused = Fixed_Over::unused( (float) $coupon->get_amount(), $taken, $rate, $decimals );

			if ( $unused > 0 ) {
				$rows[ $item->get_code() ] = $unused;
			}
		}

		return $rows;
	}

	/**
	 * The VAT rate of the order's goods before coupons, as a fraction (the lines' VAT over their price). Counted on
	 * the lines before the discount, because a coupon that takes all the goods leaves no VAT to divide.
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	private static function rate( $order ) {
		$tax  = 0.0;
		$base = 0.0;

		foreach ( $order->get_items() as $item ) {
			$tax  += (float) $item->get_subtotal_tax();
			$base += (float) $item->get_subtotal();
		}

		return Credit::rate( $tax, $base );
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
		$coupon = Woo_Credit::create( $amount, $email );

		if ( ! $coupon ) {
			return null;
		}

		$coupon->update_meta_data( Credit::REST, $origin );
		$coupon->save();

		return array(
			'id'   => $coupon->get_id(),
			'code' => $coupon->get_code(),
		);
	}

	/**
	 * The balance of a credit, null when it is gone.
	 *
	 * @param int $id Coupon id.
	 * @return float|null
	 */
	public static function balance( $id ) {
		$coupon = new \WC_Coupon( $id );

		return $coupon->get_id() ? (float) $coupon->get_amount( 'edit' ) : null;
	}

	/**
	 * The customer's processing and completed emails: what the unused part of a coupon became.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email goes to the shop.
	 * @param bool      $plain_text    Whether it is plain text.
	 * @param mixed     $email         The email.
	 */
	public static function email( $order, $sent_to_admin, $plain_text = false, $email = null ) {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || ! is_object( $email ) || ! in_array( $email->id ?? '', self::EMAILS, true ) ) {
			return;
		}

		$lines = Fixed_Over::lines( $order, array( __CLASS__, 'money' ) );

		if ( $lines && $plain_text ) {
			echo "\n" . esc_html( implode( "\n\n", $lines ) ) . "\n\n";
		} else {
			foreach ( $lines as $line ) {
				echo '<p>' . esc_html( $line ) . '</p>';
			}
		}
	}

	/**
	 * Plain-text money.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function money( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' );
	}
}
