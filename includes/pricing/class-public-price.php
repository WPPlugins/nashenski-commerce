<?php
/**
 * Public courier price lists.
 *
 * @package Nashenski
 */

namespace Nashenski\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * Shipping price from a courier's public price list.
 *
 * The courier shipping methods ask the courier through ask() and call fallback() right after.
 * When there is no working login, the courier answered with an error or in a shape the plugin
 * no longer reads, the price comes from the price list instead (always, in Bulgaria), so
 * customers still see a price and can order; the checkout tells them the price may change.
 */
class Public_Price {
	/**
	 * Highest weight in kg on the published Pigeon price page.
	 */
	const PIGEON_MAX_KG = 30;

	/**
	 * Delivery type of a shipping method -> price list column.
	 *
	 * @param string $delivery_type Delivery type.
	 * @return string
	 */
	public static function kind( $delivery_type ) {
		$map = array(
			'office'  => 'office',
			'automat' => 'locker',
			'locker'  => 'locker',
			'apm'     => 'locker',
			'address' => 'address',
		);

		return $map[ $delivery_type ] ?? 'address';
	}

	/**
	 * Price with VAT for one parcel, or null when the list has no price for it.
	 *
	 * @param string $courier     econt, speedy or pigeon.
	 * @param string $kind        office, locker or address.
	 * @param float  $weight      Weight in kg.
	 * @param float  $cod_amount  Amount collected on delivery (0 when not cash on delivery).
	 */
	public static function calculate( $courier, $kind, $weight, $cod_amount = 0.0 ) {
		$list = Price_Lists::get( $courier );

		if ( empty( $list['bands'] ) ) {
			return null;
		}

		$weight = max( 0.0, (float) $weight );
		$price  = null;

		// The published Pigeon page stops at 30 kg: no rate above it, even from an older saved list with bands to 40 kg.
		if ( 'pigeon' === $courier && $weight > self::PIGEON_MAX_KG ) {
			return null;
		}

		foreach ( $list['bands'] as $band ) {
			if ( $weight <= $band['to'] ) {
				$price = $band[ $kind ] ?? null;

				// A column left empty falls back to the address price.
				if ( null === $price ) {
					$price = $band['address'] ?? null;
				}

				// A band covers this weight but has no price: no price, not the over-band formula with a negative gap.
				if ( null === $price ) {
					return null;
				}

				break;
			}
		}

		if ( null === $price ) {
			$last   = end( $list['bands'] );
			$base   = $list['over']['base'][ $kind ] ?? $list['over']['base']['address'] ?? null;
			$per_kg = $list['over']['per_kg'][ $kind ] ?? $list['over']['per_kg']['address'] ?? 0;

			// The published Pigeon page stops at 30 kg: no rate above its last band.
			if ( null === $base || 'pigeon' === $courier ) {
				return null;
			}

			$price = $base + (float) $per_kg * ceil( $weight - $last['to'] );
		}

		$price *= 1 + $list['surcharge'] / 100;

		if ( ! $list['vat_included'] ) {
			$price *= 1.2;
		}

		if ( $cod_amount > 0 && $list['cod']['percent'] > 0 ) {
			$price += max( $list['cod']['min'], $cod_amount * $list['cod']['percent'] / 100 );
		}

		$price = round( (float) apply_filters( 'nashenski_public_price', $price, $courier, $kind, $weight, $cod_amount ), 2 );

		// A shipping rate is never negative.
		return $price < 0 ? null : $price;
	}

	/**
	 * Package weight in kg.
	 *
	 * @param array $package Shipping package.
	 * @return float
	 */
	public static function package_weight( $package ) {
		$weight = 0.0;

		foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
			if ( ! empty( $item['data'] ) && is_object( $item['data'] ) && $item['data']->get_weight() ) {
				$weight += wc_get_weight( (float) $item['data']->get_weight(), 'kg' ) * (int) $item['quantity'];
			}
		}

		return $weight;
	}

	/**
	 * Goods value of a package with tax, the amount collected on delivery.
	 *
	 * @param array $package Shipping package.
	 * @return float
	 */
	public static function package_value( $package ) {
		$value = 0.0;

		foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
			$value += (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 );
		}

		return $value;
	}

	/**
	 * Use the public price when the courier gave none.
	 *
	 * @param string $courier      econt, speedy or pigeon.
	 * @param array  $request_data What the method got from the courier: array( 'price' => ... ) or array( 'errors' => ... ).
	 * @param object $method       The shipping method (delivery_type, package, cookie_data).
	 * @return array The same shape, with 'price' and 'public_price' => true when the list was used.
	 */
	public static function fallback( $courier, $request_data, $method ) {
		// The courier answered with a price ("0" is a free delivery); a reply with no price at all is not read as free.
		$price = $request_data['price'] ?? null;
		if ( empty( $request_data['errors'] ) && is_scalar( $price ) && '' !== (string) $price ) {
			return $request_data;
		}

		// Always on (owner, 2026-11-18): a courier that changes its API without notice must not stop orders.
		$package = is_array( $method->package ?? null ) ? $method->package : array();
		$cookie  = is_array( $method->cookie_data ?? null ) ? $method->cookie_data : array();
		$cod     = isset( $cookie['payment'] ) && 'cod' === $cookie['payment'] ? self::package_value( $package ) : 0.0;
		$gross   = self::calculate( $courier, self::kind( $method->delivery_type ?? '' ), self::package_weight( $package ), $cod );

		if ( null === $gross ) {
			return $request_data;
		}

		self::record_use( $courier );

		return array(
			'price'        => \Nashenski\Core\Vat::net_price( $gross ),
			'public_price' => true,
		);
	}

	/**
	 * The courier's price, or an error when asking it failed in any way (an API that changed shape
	 * can throw), so fallback() can still price the order. The courier's errors are kept for the shop
	 * owner (Courier\Quote_Errors).
	 *
	 * @param callable $ask     Asks the courier, returns array( 'price' => ... ) or array( 'errors' => ... ).
	 * @param string   $courier Courier slug; '' keeps no errors.
	 * @return array
	 * @throws \Nashenski\Packing\Limit_Exceeded When the cart cannot ship at all.
	 */
	public static function ask( callable $ask, $courier = '' ) {
		try {
			$quote = $ask();
		} catch ( \Nashenski\Packing\Limit_Exceeded $refusal ) {
			// The cart cannot ship at all (packing limits): no rate, not a public price.
			throw $refusal;
		} catch ( \Throwable $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning( 'Courier price failed: ' . $e->getMessage(), array( 'source' => 'nashenski-commerce' ) );
			}

			$quote = null;
		}

		$quote = is_array( $quote ) ? $quote : array( 'errors' => __( 'The delivery price could not be calculated. Try again in a minute.', 'nashenski-commerce' ) );

		if ( '' !== $courier && ! empty( $quote['errors'] ) ) {
			\Nashenski\Courier\Quote_Errors::record( $courier, $quote['errors'] );
		}

		return $quote;
	}

	/**
	 * Whether a shipping rate's or order item's meta says the price came from the public list.
	 *
	 * @param array $meta Rate meta (key => value).
	 * @return bool
	 */
	public static function is_public( $meta ) {
		return 'public' === ( $meta['price_source'] ?? '' );
	}

	/**
	 * What the buyer reads under a public price.
	 *
	 * @return string
	 */
	public static function buyer_note() {
		return __( 'The courier connection is unavailable right now. This is the courier\'s public price, so you may pay more or less than shown here.', 'nashenski-commerce' );
	}

	/**
	 * Option with the last time the checkout used this courier's public prices.
	 *
	 * @param string $courier econt, speedy or pigeon.
	 * @return string
	 */
	public static function used_option( $courier ) {
		return 'nashenski_public_price_used_' . $courier;
	}

	/**
	 * Remembers when the public prices were last used, for the courier page. At most one write in 10 minutes.
	 *
	 * @param string $courier econt, speedy or pigeon.
	 */
	private static function record_use( $courier ) {
		if ( time() - (int) get_option( self::used_option( $courier ), 0 ) > 600 ) {
			update_option( self::used_option( $courier ), time(), false );
		}
	}
}
