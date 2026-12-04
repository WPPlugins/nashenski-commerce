<?php
/**
 * A fixed coupon bigger than the order, shared by WooCommerce and FluentCart (docs/plans/coupons.md, C5d).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * What happens when a fixed promo coupon is worth more than the goods it is spent on: the shop allows it as
 * today (allow), gives the unused part as a new store credit (credit), or refuses the coupon until the goods
 * reach its amount (min). One shop-wide default, each coupon can override it (the rule key `over`). The
 * choices are about promo coupons only: store credit and vouchers keep what is left on the same code.
 *
 * The amounts are counted as the prices are entered (with VAT, or without it on a shop that adds VAT on top, where
 * the same share of the goods leaves the same share with VAT). A credit is always a gross amount (owner
 * 2026-11-27), so the unused part on such a shop is multiplied by one plus the order's VAT rate.
 */
class Fixed_Over {

	const ALLOW  = 'allow';
	const CREDIT = 'credit';
	const MIN    = 'min';

	/**
	 * The three choices.
	 */
	const CHOICES = array( self::ALLOW, self::CREDIT, self::MIN );

	/**
	 * The shop-wide default, a setting of the Extended Coupons area.
	 */
	const SETTING = 'fixed_over';

	/**
	 * Order meta: the credits an order made for the unused part of its coupons, each with id, code, amount, the
	 * coupon's code, revoked (a cancelled or refunded order took it back) and trashed (that took it to the trash).
	 */
	const META = '_nashenski_fixed_over';

	/**
	 * Order meta: the note about a missing billing email is written once.
	 */
	const NOTED = '_nashenski_fixed_over_noted';

	/**
	 * Option name start of the short lock an order takes while its credits are made.
	 */
	const LOCK = 'nashenski_fixed_over_lock_';

	/**
	 * Seconds after which a lock is taken as left behind.
	 */
	const LOCK_SECONDS = 60;

	/**
	 * The choices with their texts, for the setting and for a coupon.
	 *
	 * @param bool $with_default Put "Shop default" first (a coupon's own choice).
	 * @return array Value => text.
	 */
	public static function choices( $with_default = false ) {
		$choices = array(
			self::ALLOW  => __( 'Allow it, the rest is lost', 'nashenski-commerce' ),
			self::CREDIT => __( 'Allow it and give the rest as store credit', 'nashenski-commerce' ),
			self::MIN    => __( 'The goods must reach the coupon amount', 'nashenski-commerce' ),
		);

		return $with_default ? array( '' => __( 'Shop default', 'nashenski-commerce' ) ) + $choices : $choices;
	}

	/**
	 * The shop-wide default: what the Extended Coupons setting says, "allow" when it says nothing (as before C5d).
	 *
	 * @return string
	 */
	public static function default_choice() {
		$value = Settings::get( 'coupons', self::SETTING );

		return in_array( $value, self::CHOICES, true ) ? $value : self::ALLOW;
	}

	/**
	 * What applies to a coupon: its own choice, else the shop default.
	 *
	 * @param array $rules The coupon's cleaned rules.
	 * @return string allow, credit or min.
	 */
	public static function choice( array $rules ) {
		return in_array( $rules['over'] ?? '', self::CHOICES, true ) ? $rules['over'] : self::default_choice();
	}

	/**
	 * The unused part of a coupon as a gross credit, rounded to the cent. What the coupon took is subtracted from
	 * its amount in the terms prices are entered in; the rest is multiplied by one plus the VAT rate when
	 * prices are entered without VAT (pass 0 when they include it). A rest of one cent or less is rounding noise
	 * of the discount split, so it gives nothing.
	 *
	 * @param float $amount   The coupon's amount.
	 * @param float $taken    What the order took from the goods, in the same terms (with VAT when prices include it).
	 * @param float $rate     VAT rate as a fraction, 0 when prices include VAT.
	 * @param int   $decimals Price decimals of the shop.
	 * @return float
	 */
	public static function unused( $amount, $taken, $rate, $decimals = 2 ) {
		$rest = round( (float) $amount - (float) $taken, (int) $decimals );

		return $rest <= 1 / pow( 10, (int) $decimals ) + 1e-9 ? 0.0 : round( $rest * ( 1 + max( 0.0, (float) $rate ) ), (int) $decimals );
	}

	/**
	 * What the goods must come to, with VAT, for a coupon of this amount.
	 *
	 * @param float $amount   The coupon's amount as prices are entered.
	 * @param float $rate     VAT rate as a fraction, 0 when prices include VAT.
	 * @param int   $decimals Price decimals of the shop.
	 * @return float
	 */
	public static function needed( $amount, $rate, $decimals = 2 ) {
		return round( (float) $amount * ( 1 + max( 0.0, (float) $rate ) ), (int) $decimals );
	}

	/**
	 * The sentence for a coupon refused because the goods do not reach its amount.
	 *
	 * @param string $amount The amount with the currency.
	 * @return string
	 */
	public static function message( $amount ) {
		/* translators: %s: amount with currency */
		return sprintf( __( 'To use this coupon, your goods must come to at least %s after other discounts.', 'nashenski-commerce' ), $amount );
	}

	/**
	 * Makes the credits for an order once, when it is paid, and gives back what a cancel took when a re-opened
	 * order is paid again. Works on WooCommerce's order and on FluentCart's view of an order.
	 *
	 * @param \Nashenski\Store\Order_View|\WC_Order $order  Order.
	 * @param callable                              $rows   Gives coupon code => unused amount.
	 * @param callable                              $create Makes a credit: ( amount, email, origin ) to array( id, code ), or null.
	 * @param callable                              $money  Amount to text with the currency.
	 */
	public static function give( $order, callable $rows, callable $create, callable $money ) {
		$made = self::listed( $order->get_meta( self::META ) );

		if ( $made ) {
			$made = self::restore( $order, $made, $money );
		}

		// Each paid status asks again, so a credit that could not be made is tried on the next one; one made is never doubled.
		$rows = self::missing( (array) $rows( $order ), $made );

		if ( ! $rows ) {
			return;
		}

		$email = (string) $order->get_billing_email();

		if ( ! is_email( $email ) ) {
			if ( ! $order->get_meta( self::NOTED ) ) {
				$order->add_order_note( __( 'No store credit made for the unused part of a coupon: the order has no billing email.', 'nashenski-commerce' ) );
				$order->update_meta_data( self::NOTED, 'yes' );
				$order->save();
			}
			return;
		}

		if ( ! self::lock( $order ) ) {
			return;
		}

		try {
			// A webhook and the return page can both be here: what the other made while this order was read counts.
			$stored = self::stored( $order );
			$made   = $stored ? $stored : $made;
			$rows   = self::missing( $rows, $made );
			$before = count( $made );

			foreach ( $rows as $coupon => $amount ) {
				$credit = $create(
					$amount,
					$email,
					array(
						'coupon' => strtoupper( (string) $coupon ),
						'order'  => (string) $order->get_order_number(),
					)
				);

				if ( ! $credit ) {
					continue;
				}

				$made[] = array(
					'id'      => (int) $credit['id'],
					'code'    => (string) $credit['code'],
					'amount'  => (float) $amount,
					'coupon'  => strtoupper( (string) $coupon ),
					'revoked' => false,
				);
				/* translators: 1: the shop's name for store credit, 2: code, 3: amount, 4: coupon code, 5: email */
				$order->add_order_note( sprintf( __( '%1$s %2$s made for %3$s: the unused part of coupon %4$s, for %5$s.', 'nashenski-commerce' ), Credit::label(), $credit['code'], $money( $amount ), strtoupper( (string) $coupon ), $email ) );
			}

			if ( count( $made ) > $before ) {
				$order->update_meta_data( self::META, $made );
				$order->save();
			}
		} finally {
			delete_option( self::LOCK . $order->get_id() );
		}
	}

	/**
	 * The credits listed in an order's meta, as a list.
	 *
	 * @param mixed $value Meta value.
	 * @return array
	 */
	private static function listed( $value ) {
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/**
	 * The coupons that have no credit made yet.
	 *
	 * @param array $rows Coupon code => unused amount.
	 * @param array $made The credits the order made.
	 * @return array
	 */
	private static function missing( array $rows, array $made ) {
		$done = array_column( $made, 'coupon' );

		return array_filter(
			$rows,
			static function ( $code ) use ( $done ) {
				return ! in_array( strtoupper( (string) $code ), $done, true );
			},
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * The credits the database holds for the order now (the order object may be older than another request).
	 *
	 * @param \Nashenski\Store\Order_View|\WC_Order $order Order.
	 * @return array
	 */
	private static function stored( $order ) {
		foreach ( (array) $order->get_data_store()->read_meta( $order ) as $row ) {
			if ( self::META === $row->meta_key ) {
				$value = maybe_unserialize( $row->meta_value );
				$value = is_string( $value ) && '' !== $value && in_array( $value[0], array( '[', '{' ), true ) ? json_decode( $value, true ) : $value;

				return self::listed( $value );
			}
		}

		return array();
	}

	/**
	 * Takes the order's short lock: false when another request holds it. A lock older than LOCK_SECONDS was left
	 * behind by a request that died, and is taken over.
	 *
	 * @param \Nashenski\Store\Order_View|\WC_Order $order Order.
	 * @return bool
	 */
	private static function lock( $order ) {
		$name = self::LOCK . $order->get_id();

		if ( add_option( $name, time(), '', 'no' ) ) {
			return true;
		}
		if ( time() - (int) get_option( $name, 0 ) <= self::LOCK_SECONDS ) {
			return false;
		}

		delete_option( $name );

		return add_option( $name, time(), '', 'no' );
	}

	/**
	 * A cancelled or fully refunded order takes its credits back: one nobody has used goes to the trash, one that
	 * was used stays and the order gets a note. Once for each credit.
	 *
	 * @param \Nashenski\Store\Order_View|\WC_Order $order   Order.
	 * @param callable                              $balance Gives the balance of a credit by its id, null when it is gone.
	 */
	public static function revoke( $order, callable $balance ) {
		$made = $order->get_meta( self::META );

		if ( ! is_array( $made ) || ! $made ) {
			return;
		}

		$changed = false;

		foreach ( $made as $at => $row ) {
			if ( ! empty( $row['revoked'] ) ) {
				continue;
			}

			$made[ $at ]['revoked'] = true;
			$changed                = true;
			$left                   = $balance( (int) $row['id'] );

			if ( null === $left ) {
				continue;
			}

			if ( round( (float) $left, 2 ) >= round( (float) $row['amount'], 2 ) ) {
				wp_trash_post( (int) $row['id'] );
				// Only a credit trashed here is brought back when the order is paid again; not one trashed by "Delete used-up credit" or by hand.
				$made[ $at ]['trashed'] = true;
				/* translators: 1: the shop's name for store credit, 2: code */
				$order->add_order_note( sprintf( __( '%1$s %2$s was removed: the order was cancelled or refunded and nobody had used it.', 'nashenski-commerce' ), Credit::label(), $row['code'] ) );
			} else {
				/* translators: 1: the shop's name for store credit, 2: code */
				$order->add_order_note( sprintf( __( '%1$s %2$s stays: the order was cancelled or refunded, but part of it was already used. Check it by hand.', 'nashenski-commerce' ), Credit::label(), $row['code'] ) );
			}
		}

		if ( $changed ) {
			$order->update_meta_data( self::META, $made );
			$order->save();
		}
	}

	/**
	 * A paid order that made credits and lost them to a cancel gets them back.
	 *
	 * @param \Nashenski\Store\Order_View|\WC_Order $order Order.
	 * @param array                                 $made  The credits the order made.
	 * @param callable                              $money Amount to text with the currency.
	 * @return array The credits, as they are now.
	 */
	private static function restore( $order, array $made, callable $money ) {
		$changed = false;

		foreach ( $made as $at => $row ) {
			if ( empty( $row['revoked'] ) ) {
				continue;
			}

			$made[ $at ]['revoked'] = false;
			$changed                = true;

			if ( ! empty( $row['trashed'] ) ) {
				unset( $made[ $at ]['trashed'] );
			}

			if ( ! empty( $row['trashed'] ) && 'trash' === get_post_status( (int) $row['id'] ) ) {
				wp_untrash_post( (int) $row['id'] );
				wp_publish_post( (int) $row['id'] );
				/* translators: 1: the shop's name for store credit, 2: code, 3: amount */
				$order->add_order_note( sprintf( __( '%1$s %2$s is back: the order is paid again. Balance %3$s.', 'nashenski-commerce' ), Credit::label(), $row['code'], $money( $row['amount'] ) ) );
			}
		}

		if ( $changed ) {
			$order->update_meta_data( self::META, $made );
			$order->save();
		}

		return $made;
	}

	/**
	 * The lines the customer's order email carries about the credits the order made, none when it made none.
	 *
	 * @param \Nashenski\Store\Order_View|\WC_Order $order Order.
	 * @param callable                              $money Amount to text with the currency.
	 * @return string[]
	 */
	public static function lines( $order, callable $money ) {
		$made  = $order->get_meta( self::META );
		$lines = array();

		foreach ( is_array( $made ) ? $made : array() as $row ) {
			if ( empty( $row['revoked'] ) ) {
				/* translators: 1: coupon code, 2: amount, 3: the shop's name for store credit in lower case, 4: code */
				$lines[] = sprintf( __( 'The coupon %1$s was worth more than your goods. The unused %2$s is now %3$s: code %4$s.', 'nashenski-commerce' ), $row['coupon'], $money( $row['amount'] ), Credit::label_lower(), $row['code'] );
			}
		}

		if ( $lines ) {
			$lines[] = __( 'Type the code at checkout. What an order does not use stays for the next one.', 'nashenski-commerce' );
			$lines[] = __( 'It works only with this email address.', 'nashenski-commerce' );
		}

		return $lines;
	}
}
