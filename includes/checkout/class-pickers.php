<?php
/**
 * Checkout office, locker and address pickers.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

use Nashenski\Pricing\On_Request;
use Nashenski\Pricing\Public_Price;
use Nashenski\Courier\Fee;

defined( 'ABSPATH' ) || exit;

/**
 * Office, locker and address pickers for every checkout, and how the shipping options read.
 *
 * - One picker (assets/js/pickers.js) for the classic checkout, page builder checkouts
 *   (pickers-classic.js) and the block checkout (pickers-block.js). It writes the courier
 *   cookie the shipping methods read, then asks WooCommerce to price the cart again.
 * - A shipping option that still needs an office, locker or address says "Complete the
 *   fields to calculate" instead of a price or "Free".
 * - Office and locker options of a courier that has no login and no public office list are
 *   hidden, because the customer could not choose anything.
 * - The chosen office or address is written into the order address when that is empty.
 * - Each option carries its free shipping total and what the cart still lacks for it, for the
 *   "Free delivery for orders over" hint and the progress bar (Checkout > Shipping options look).
 */
class Pickers {
	const PENDING_META = 'nashenski_pending';

	// Free shipping total of a rate (set by the shipping methods) and what the cart still lacks for it.
	const FREE_OVER_META = 'nashenski_free_over';
	const FREE_LEFT_META = 'nashenski_free_left';

	// Upper end of a BOX NOW band priced 0.00, for "Free delivery up to 1 kg".
	const FREE_UPTO_META = 'nashenski_free_upto';

	/**
	 * The login keys of each courier area.
	 */
	const LOGIN_KEYS = array(
		'econt'  => array( 'account_user', 'account_password' ),
		'speedy' => array( 'account_user', 'account_password' ),
		'boxnow' => array( 'account_id', 'account_secret' ),
		'pigeon' => array( 'account_key', 'account_secret' ),
	);

	/**
	 * Hooks the pickers into the checkout.
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_action( 'woocommerce_after_shipping_rate', array( __CLASS__, 'render_container' ), 5, 2 );
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'add_choice' ) );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'mark_rates' ), 100, 2 );
		add_filter( 'woocommerce_cart_shipping_method_full_label', array( __CLASS__, 'full_label' ), 20, 2 );
		add_filter( 'bricks/dynamic_data/format_value', array( __CLASS__, 'builder_shipping_total' ), 10, 4 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'fill_order_address' ), 5, 3 );
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( __CLASS__, 'drop_free_meta' ) );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'note_delivery_price' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'note_delivery_price' ) );
		// An array callback of this class, so the block checkout runs it too (Block_Checkout).
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_locker' ), 20, 2 );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_action( 'wp_ajax_nashenski_search_towns', array( __CLASS__, 'search_towns' ) );
		add_action( 'wp_ajax_nopriv_nashenski_search_towns', array( __CLASS__, 'search_towns' ) );

		// Late, so add-ons filter the couriers' own data before the names change language.
		add_filter( 'nashenski_places_list', array( __CLASS__, 'localize_list' ), 99, 3 );
	}

	/**
	 * Whether office and locker names show in Latin: the visitor's language is not Bulgarian.
	 *
	 * @param string $locale Locale of the page; the current one when empty.
	 * @return bool
	 */
	public static function latin_names( $locale = '' ) {
		$locale = '' !== $locale ? $locale : determine_locale();

		return (bool) apply_filters( 'nashenski_latin_place_names', 0 !== strpos( $locale, 'bg' ), $locale );
	}

	/**
	 * The nashenski_places_list filter: localize_places() of the list.
	 *
	 * @param mixed  $items   Offices or lockers as the courier sends them.
	 * @param string $kind    List kind.
	 * @param string $courier Courier.
	 * @return mixed
	 */
	public static function localize_list( $items, $kind, $courier ) {
		return self::localize_places( $items, $courier );
	}

	/**
	 * Office and locker lists in the visitor's language, for the checkout pickers. The couriers'
	 * own English names where they have them (Econt, Speedy, BOX NOW), otherwise the Bulgarian
	 * text in Latin letters. Display only: the waybill uses the office or locker ID.
	 *
	 * @param mixed  $items   Offices or lockers as the courier sends them.
	 * @param string $courier econt, speedy, boxnow or pigeon.
	 * @return mixed
	 */
	public static function localize_places( $items, $courier ) {
		$locale = (string) \Nashenski\Core\Request::picker( 'locale' );

		// Only the checkout pickers send the page language; other callers keep the courier's text.
		if ( ! is_array( $items ) || '' === $locale || ! self::latin_names( $locale ) ) {
			return $items;
		}

		$latin = fn( $text ) => \Nashenski\Core\Transliterator::to_latin( (string) $text );
		$own   = array(
			'econt'  => 'nameEn',
			'speedy' => 'nameEn',
			'boxnow' => 'title',
		);

		foreach ( $items as &$item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$name         = (string) ( $item[ $own[ $courier ] ?? '' ] ?? '' );
			$item['name'] = '' !== trim( $name ) && ! \Nashenski\Core\Transliterator::has_cyrillic( $name ) ? $name : $latin( $item['name'] ?? '' );

			if ( is_array( $item['address'] ?? null ) ) {
				foreach ( array( 'fullAddress', 'fullAddressString', 'localAddressString', 'siteAddressString' ) as $key ) {
					if ( isset( $item['address'][ $key ] ) ) {
						$item['address'][ $key ] = $latin( $item['address'][ $key ] );
					}
				}

				// Econt's English address has no town; put it in front, as the Bulgarian one has.
				$english = trim( (string) ( $item['address']['fullAddressEn'] ?? '' ) );
				$town    = trim( (string) ( $item['address']['city']['nameEn'] ?? '' ) );

				if ( '' !== $english && ! \Nashenski\Core\Transliterator::has_cyrillic( $english ) ) {
					$item['address']['fullAddress'] = ( '' !== $town && false === stripos( $english, $town ) ? $town . ', ' : '' ) . $english;
				}
			} elseif ( isset( $item['address'] ) ) {
				$item['address'] = $latin( $item['address'] );
			}

			foreach ( array( 'addressLine1', 'addressLine2' ) as $key ) {
				if ( isset( $item[ $key ] ) ) {
					$item[ $key ] = $latin( $item[ $key ] );
				}
			}
		}
		unset( $item );

		return $items;
	}

	/**
	 * The pickers ask for the town themselves when the checkout hides the town or the region
	 * field: every courier needs both. The towns come from Econt's public list, so only with Econt on.
	 */
	public static function town_picker() {
		return 'yes' === \Nashenski\Core\Settings::get( 'modules', 'econt' )
			&& ( 'hidden' === Field_Editor::rule( 'city' ) || 'hidden' === Field_Editor::rule( 'state' ) );
	}

	/**
	 * Towns and villages in Bulgaria for the picker's town search: exact names first, then names
	 * that start with the text, then the rest. Latin text is read as Cyrillic too ("Varna").
	 */
	public static function search_towns() {
		// The checkout pickers send their own nonce, the order screen sends the label one.
		$nonce    = isset( $_REQUEST['nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
		$verified = false;

		foreach ( array( 'nashenski_pickers', 'nashenski_waybill' ) as $action ) {
			if ( wp_verify_nonce( $nonce, $action ) ) {
				$verified = true;
				break;
			}
		}

		if ( ! $verified ) {
			wp_send_json_error( array( 'error' => __( 'This page has expired. Reload it and try again.', 'nashenski-commerce' ) ), 403 );
		}

		// The towns come from Econt: the checkout does not contact it when the shop has not turned the town search on.
		if ( 'nashenski_pickers' === $action && ! self::town_picker() && ! Fluent_Pickers::town_picker() ) {
			wp_send_json_error( array(), 404 );
		}

		$text     = mb_strtolower( trim( \Nashenski\Core\Text::bare_town( \Nashenski\Core\Request::picker( 'query' ) ) ) );
		$cyrillic = mb_strtolower( \Nashenski\Core\Transliterator::latin_to_cyrillic( $text ) );
		$found    = array();

		if ( mb_strlen( $text ) > 1 ) {
			$cities  = nashenski()->services()->get( \Nashenski\Core\Registry::ECONT_TOWN_LIST );
			$regions = array_flip( $cities->regions( 'BG' ) );

			foreach ( $cities->towns( 'BG' )['cities'] ?? array() as $city ) {
				$state = $regions[ $city['regionName'] ?? '' ] ?? '';
				$names = array( mb_strtolower( (string) $city['name'] ), mb_strtolower( (string) ( $city['nameEn'] ?? '' ) ) );
				$rank  = 3;

				foreach ( $names as $name ) {
					foreach ( array( $cyrillic, $text ) as $query ) {
						$at = mb_strpos( $name, $query );

						if ( false !== $at ) {
							$rank = min( $rank, $name === $query ? 0 : ( 0 === $at ? 1 : 2 ) );
						}
					}
				}

				if ( $state && $rank < 3 ) {
					$found[] = array(
						'rank'     => $rank,
						'name'     => $city['name'],
						'state'    => $state,
						'region'   => $city['regionName'],
						'postcode' => (string) ( $city['postCode'] ?? '' ),
					);
				}
			}

			usort(
				$found,
				function ( $a, $b ) {
					return array( $a['rank'], $a['name'] ) <=> array( $b['rank'], $b['name'] );
				}
			);
		}

		wp_send_json_success( array( 'towns' => array_slice( $found, 0, 30 ) ) );
	}

	/**
	 * Courier slug of a rate or method ID such as "nashenski_econt:3", or ''.
	 *
	 * @param string $id Rate or method ID.
	 * @return string
	 */
	public static function courier_of( $id ) {
		return preg_match( '/^nashenski_([a-z]+)/', (string) $id, $match ) && in_array( $match[1], \Nashenski\Core\Commerce::COURIERS, true ) ? $match[1] : '';
	}

	/**
	 * Whether the store entered a login for the courier (not whether it works).
	 *
	 * @param string $courier Courier slug.
	 * @return bool
	 */
	public static function connected( $courier ) {
		foreach ( self::LOGIN_KEYS[ $courier ] ?? array() as $key ) {
			if ( '' === trim( (string) \Nashenski\Core\Settings::courier( $courier, $key ) ) ) {
				return false;
			}
		}

		return isset( self::LOGIN_KEYS[ $courier ] );
	}

	/**
	 * Couriers whose offices customers can choose without a login: Econt publishes its office
	 * list, Speedy has a public office map, Pigeon Express publishes its offices and lockers.
	 * (BOX NOW lockers are public too, but BOX NOW is only offered with a login.)
	 *
	 * @param string $courier Courier slug.
	 * @return bool
	 */
	public static function public_offices( $courier ) {
		return in_array( $courier, array( 'econt', 'speedy', 'pigeon' ), true );
	}

	/**
	 * Delivery type of a rate: office, automat, locker, apm or address.
	 *
	 * @param \WC_Shipping_Rate $rate Shipping rate.
	 * @return string
	 */
	public static function type_of( $rate ) {
		$courier = self::courier_of( $rate->get_id() );

		if ( 'boxnow' === $courier ) {
			return 'apm';
		}

		$meta = $rate->get_meta_data();

		return isset( $meta['_nashenski_delivery'] ) ? (string) $meta['_nashenski_delivery'] : 'office';
	}

	/**
	 * Whether a rate still waits for the customer's office, locker or address.
	 *
	 * @param mixed $rate Shipping rate.
	 * @return bool
	 */
	public static function is_pending( $rate ) {
		if ( ! is_object( $rate ) || ! self::courier_of( $rate->get_id() ) ) {
			return false;
		}

		$meta = $rate->get_meta_data();

		return isset( $meta[ self::PENDING_META ] ) && 'yes' === $meta[ self::PENDING_META ];
	}

	/**
	 * The reason the buyer reads "Price to be agreed" or "Too big for a parcel locker" for; '' for
	 * any other rate, also one that keeps the shop's own price (On_Request::SHOP_PRICE).
	 *
	 * @param array $meta Rate meta.
	 * @return string
	 */
	private static function asked( $meta ) {
		$asked = (string) ( $meta[ On_Request::META ] ?? '' );

		return in_array( $asked, array( On_Request::SIZE, On_Request::ABROAD, On_Request::LOCKER ), true ) ? $asked : '';
	}

	/**
	 * WooCommerce keeps calculated rates until the package changes, and the office or address
	 * choice lives in the courier cookies. With the choice in the package, every request prices
	 * the current choice, also an order placed before the checkout had updated the price.
	 *
	 * @param array $packages Shipping packages.
	 * @return array
	 */
	public static function add_choice( $packages ) {
		$choice = md5(
			wp_json_encode(
				array_map(
					function ( $courier ) {
						return \Nashenski\Core\Cart::picker_cookie( 'nashenski_pickup_' . $courier );
					},
					\Nashenski\Core\Commerce::COURIERS
				)
			)
		);

		// The VAT exemption and the tax address change the delivery taxes: a new package hash, so a rate kept with other VAT is not reused.
		$exempt = ( WC()->customer ?? null ) && WC()->customer->get_is_vat_exempt();
		$taxed  = wc_tax_enabled() && ( WC()->customer ?? null ) ? WC()->customer->get_taxable_address() : null;

		foreach ( $packages as $key => $package ) {
			$packages[ $key ]['nashenski_choice'] = $choice;
			if ( $exempt ) {
				$packages[ $key ]['nashenski_vat_exempt'] = true;
			}
			if ( $taxed ) {
				$packages[ $key ]['nashenski_tax_address'] = $taxed;
			}
		}

		return $packages;
	}

	/**
	 * Mark rates that still wait for the customer's choice, and drop office options nobody can choose.
	 *
	 * @param array $rates   Package rates.
	 * @return array
	 */
	public static function mark_rates( $rates ) {
		$total = null;

		foreach ( $rates as $id => $rate ) {
			$courier = self::courier_of( $id );

			if ( ! $courier ) {
				continue;
			}

			$type = self::type_of( $rate );

			if ( 'address' !== $type && ! self::connected( $courier ) && ! self::public_offices( $courier ) ) {
				unset( $rates[ $id ] );
				continue;
			}

			$meta   = $rate->get_meta_data();
			$free   = ! empty( $meta['free_shipping'] );
			$cookie = isset( $meta['_nashenski_pickup'] ) && is_array( $meta['_nashenski_pickup'] ) ? $meta['_nashenski_pickup'] : array();
			$chosen = 'boxnow' === $courier ? ! empty( $cookie['selectedApm'] ) : ! empty( $meta['validated'] );

			// A locker that cannot take the cart says so at once.
			$pending = (float) $rate->get_cost() <= 0 && ! $free && ! $chosen && On_Request::LOCKER !== ( $meta[ On_Request::META ] ?? '' );

			if ( $pending ) {
				$rate->add_meta_data( self::PENDING_META, 'yes' );
			}

			if ( (float) ( $meta[ self::FREE_OVER_META ] ?? 0 ) > 0 ) {
				// BOX NOW does not take free shipping coupons, the other couriers do. A delivery paid to the courier costs 0 here but is not free.
				$free = $free || ( ! $pending && (float) $rate->get_cost() <= 0 && empty( $meta[ Fee::FEE_META ] ) ) || ( 'boxnow' !== $courier && \Nashenski\Core\Cart::free_shipping_coupon() );
				// Once per call: the total runs every fee hook.
				$total = $total ?? \Nashenski\Core\Cart::package_total();
				$rate->add_meta_data( self::FREE_LEFT_META, self::free_left( $meta[ self::FREE_OVER_META ], $total, $free ) );
			}
		}

		return $rates;
	}

	/**
	 * What the cart still lacks for free shipping: 0 once the option is free.
	 *
	 * @param mixed $over  Free shipping total.
	 * @param mixed $total Cart total that counts (Nashenski\Core\Cart::package_total()).
	 * @param bool  $free  Whether the option is already free.
	 * @return string
	 */
	public static function free_left( $over, $total, $free ) {
		return wc_format_decimal( $free ? 0 : max( 0, (float) $over - (float) $total ), wc_get_price_decimals() );
	}

	/**
	 * The free shipping figures are for the checkout only, not for the order.
	 *
	 * @param \WC_Order_Item_Shipping $item Order shipping item.
	 */
	public static function drop_free_meta( $item ) {
		$item->delete_meta_data( self::FREE_OVER_META );
		$item->delete_meta_data( self::FREE_LEFT_META );
		$item->delete_meta_data( self::FREE_UPTO_META );
	}

	/**
	 * Tells the shop on the order when its delivery price came from the public price list, is to be
	 * agreed with the customer, or is the shop's own for a parcel the courier could not price.
	 *
	 * @param \WC_Order $order New order (classic and block checkout).
	 */
	public static function note_delivery_price( $order ) {
		if ( ! $order instanceof \WC_Order || $order->get_meta( '_nashenski_delivery_price_noted' ) ) {
			return;
		}

		foreach ( $order->get_shipping_methods() as $item ) {
			$note = self::on_request_note( (string) $item->get_meta( On_Request::META ), $item->get_name() );

			if ( '' === $note && Public_Price::is_public( array( 'price_source' => $item->get_meta( 'price_source' ) ) ) ) {
				/* translators: %s: shipping method name, for example Econt office */
				$note = sprintf( __( 'The courier did not answer at checkout, so "%s" was priced from the public price list. The customer was told the price may differ. Check the courier login and the courier page.', 'nashenski-commerce' ), $item->get_name() );
			} elseif ( '' === $note ) {
				continue;
			}

			$order->add_order_note( $note );
			$order->update_meta_data( '_nashenski_delivery_price_noted', 'yes' );
			$order->save_meta_data();
			return;
		}
	}

	/**
	 * The shop's note for a delivery price to be agreed, or for the shop's own price of a parcel the courier
	 * could not price or carry (both shops: Fluent_Pickers::save() too).
	 *
	 * @param string $asked The delivery line's On_Request::META.
	 * @param string $name  Shipping method name.
	 * @return string The note, empty for any other delivery.
	 */
	public static function on_request_note( $asked, $name ) {
		$why = array(
			On_Request::SIZE   => __( 'the parcel is too big for the courier\'s automatic price', 'nashenski-commerce' ),
			On_Request::ABROAD => __( 'the courier could not price the delivery abroad', 'nashenski-commerce' ),
		);

		if ( isset( $why[ $asked ] ) ) {
			/* translators: 1: shipping method name, for example Econt office, 2: the reason */
			return sprintf( __( 'The delivery price of "%1$s" is to be agreed with the customer (%2$s). Contact the customer and add the delivery price to the order.', 'nashenski-commerce' ), $name, $why[ $asked ] );
		}

		if ( On_Request::SHOP_PRICE === $asked ) {
			/* translators: %s: shipping method name, for example Econt office */
			return sprintf( __( 'The courier could not price or carry the parcel of "%s", so the order has the shop\'s own delivery price. Check the delivery with the courier before sending.', 'nashenski-commerce' ), $name );
		}

		return '';
	}

	/**
	 * "Free delivery", or "Free delivery up to 1 kg" for a BOX NOW band priced 0.00.
	 *
	 * @param array $meta Rate meta.
	 * @return string
	 */
	private static function free_text( $meta ) {
		$upto = (string) ( $meta[ self::FREE_UPTO_META ] ?? '' );

		if ( '' === $upto ) {
			return _x( 'Free delivery', 'delivery price', 'nashenski-commerce' );
		}

		/* translators: %s: upper end of the price band, for example 1 kg or 100,00 € */
		return sprintf( __( 'Free delivery up to %s', 'nashenski-commerce' ), $upto );
	}

	/**
	 * Text shown instead of a price while the choice is missing.
	 *
	 * @return string
	 */
	public static function pending_text() {
		return __( 'Complete the fields to calculate', 'nashenski-commerce' );
	}

	/**
	 * Classic checkout and cart: "Econt: Complete the fields to calculate" instead of a bare name.
	 *
	 * @param string            $label Rate label.
	 * @param \WC_Shipping_Rate $rate  Shipping rate.
	 * @return string
	 */
	public static function full_label( $label, $rate ) {
		if ( is_object( $rate ) && self::courier_of( $rate->get_id() ) && 'plain' !== Appearance::layout() ) {
			return self::card_label( $label, $rate );
		}

		if ( self::is_pending( $rate ) ) {
			return $label . ': <span class="nashenski-rate-pending">' . esc_html( self::pending_text() ) . '</span>';
		}

		$meta  = is_object( $rate ) && self::courier_of( $rate->get_id() ) ? $rate->get_meta_data() : array();
		$asked = self::asked( $meta );

		if ( '' !== $asked ) {
			return $label . ': <span class="nashenski-rate-on-request">' . esc_html( On_Request::short( $asked ) ) . '</span><span class="nashenski-rate-note nashenski-rate-public">' . esc_html( On_Request::text( $asked ) ) . '</span>';
		}

		if ( ! empty( $meta['free_shipping'] ) && (float) $rate->get_cost() <= 0 && false === strpos( $label, 'woocommerce-Price-amount' ) ) {
			return $label . ': <span class="nashenski-rate-free">' . esc_html( self::free_text( $meta ) ) . '</span>';
		}

		// A public price (the courier did not answer) says so under the price.
		$public = Public_Price::is_public( $meta ) ? '<span class="nashenski-rate-note nashenski-rate-public">' . esc_html( Public_Price::buyer_note() ) . '</span>' : '';

		if ( ! empty( $meta[ Fee::FEE_META ] ) ) {
			return $label . ': ' . self::courier_fee_html( $meta ) . $public;
		}

		return $label . $public;
	}

	/**
	 * Cards and side by side: the courier name (for screen readers; the logo shows it), then one
	 * short price line. The script adds the logo and the delivery type, and puts the long texts
	 * (data-nashenski-note) once under the options.
	 *
	 * @param string            $label Rate label: "Econt" or "Econt: price".
	 * @param \WC_Shipping_Rate $rate  Shipping rate.
	 * @return string
	 */
	private static function card_label( $label, $rate ) {
		$meta   = $rate->get_meta_data();
		$name   = $rate->get_label();
		$public = Public_Price::is_public( $meta ) ? ' ' . Public_Price::buyer_note() : '';
		$asked  = self::asked( $meta );

		if ( self::is_pending( $rate ) ) {
			$price = '<span class="nashenski-rate-price nashenski-rate-pending" data-nashenski-note="' . esc_attr__( 'Choose your office, locker or address to see the delivery price.', 'nashenski-commerce' ) . '">' . esc_html__( 'Price after address', 'nashenski-commerce' ) . '</span>';
		} elseif ( '' !== $asked ) {
			$price = '<span class="nashenski-rate-price" data-nashenski-note="' . esc_attr( On_Request::text( $asked ) ) . '">' . esc_html( On_Request::short( $asked ) ) . '</span>';
		} elseif ( ! empty( $meta[ Fee::FEE_META ] ) ) {
			$currency = (string) ( $meta[ Fee::CURRENCY_META ] ?? '' );
			$price    = '<span class="nashenski-rate-price" data-nashenski-note="' . esc_attr( wp_strip_all_tags( Fee::text( $meta[ Fee::FEE_META ], $currency ) ) . $public ) . '">' . wp_kses_post( wc_price( $meta[ Fee::FEE_META ], array( 'currency' => $currency ) ) ) . ' <span class="nashenski-rate-note">' . esc_html__( 'to the courier', 'nashenski-commerce' ) . '</span></span>';
		} elseif ( (float) $rate->get_cost() <= 0 ) {
			$price = '<span class="nashenski-rate-price nashenski-rate-free">' . esc_html( self::free_text( $meta ) ) . '</span>';
		} else {
			// WooCommerce and the builder pass "Name: price"; the price part keeps their tax display.
			$price = 0 === strpos( $label, $name . ': ' ) ? substr( $label, strlen( $name ) + 2 ) : wc_price( (float) $rate->get_cost() + array_sum( (array) $rate->get_taxes() ) );
			$note  = '' === $public ? '' : ' data-nashenski-note="' . esc_attr( trim( $public ) ) . '"';
			$price = '<span class="nashenski-rate-price"' . $note . '>' . wp_kses_post( $price ) . '</span>';
		}

		return '<span class="nashenski-rate-courier">' . esc_html( $name ) . '</span>' . $price;
	}

	/**
	 * "6,50 €, paid to the courier on delivery, not included in the total" in the checkout, in the
	 * currency the fee was calculated in (the store's).
	 *
	 * @param array $meta Rate meta with the fee.
	 * @return string
	 */
	private static function courier_fee_html( $meta ) {
		return '<span class="nashenski-rate-courier-fee">' . wp_kses_post( Fee::text( $meta[ Fee::FEE_META ], (string) ( $meta[ Fee::CURRENCY_META ] ?? '' ) ) ) . '</span>';
	}

	/**
	 * The builder's shipping total tag says "Free" for any rate without a price.
	 *
	 * @param mixed  $value   Tag value.
	 * @param string $tag     Dynamic data tag.
	 * @param int    $post_id Post ID.
	 * @param array  $filters Tag filters.
	 * @return mixed
	 */
	public static function builder_shipping_total( $value, $tag, $post_id, $filters ) {
		if ( ! is_string( $tag ) || false === strpos( $tag, 'cart_shipping_total_amount' ) || isset( $filters['value'] ) ) {
			return $value;
		}

		$rate = self::chosen_rate();

		if ( $rate && self::is_pending( $rate ) ) {
			return '<span class="nashenski-rate-pending">' . esc_html( self::pending_text() ) . '</span>';
		}

		$meta  = $rate ? $rate->get_meta_data() : array();
		$asked = self::asked( $meta );

		if ( '' !== $asked ) {
			return '<span class="nashenski-rate-on-request">' . esc_html( On_Request::short( $asked ) ) . '</span>';
		}

		return '' !== (string) ( $meta[ Fee::FEE_META ] ?? '' ) ? self::courier_fee_html( $meta ) : $value;
	}

	/**
	 * Checkout: a parcel locker that cannot take the cart stops the order with the reason.
	 *
	 * @param array     $fields Posted checkout fields.
	 * @param \WP_Error $errors Checkout errors.
	 */
	public static function validate_locker( $fields, $errors ) {
		// A cart that needs no shipping is never recalculated, so a stale locker rate can stay in the session.
		if ( ! WC()->session || ! WC()->cart || ! WC()->cart->needs_shipping() ) {
			return;
		}

		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $key => $rate_id ) {
			$rate = self::courier_of( $rate_id ) ? \Nashenski\Core\Cart::chosen_rate( $key, $rate_id ) : null;

			if ( $rate && On_Request::LOCKER === ( $rate->get_meta_data()[ On_Request::META ] ?? '' ) ) {
				$errors->add( 'validation', On_Request::text( On_Request::LOCKER ) );
			}
		}
	}

	/**
	 * The chosen rate of the first package.
	 *
	 * @return \WC_Shipping_Rate|null
	 */
	private static function chosen_rate() {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->shipping() ) {
			return null;
		}

		$chosen   = WC()->session->get( 'chosen_shipping_methods', array() );
		$packages = WC()->shipping()->get_packages();
		$id       = $chosen[0] ?? '';

		return $id && isset( $packages[0]['rates'][ $id ] ) ? $packages[0]['rates'][ $id ] : null;
	}

	/**
	 * Holder for the picker under each Nashenski Commerce shipping option. The script fills the
	 * one of the chosen option.
	 *
	 * @param \WC_Shipping_Rate $rate  Shipping rate.
	 */
	public static function render_container( $rate ) {
		$courier = self::courier_of( $rate->get_id() );

		if ( ! $courier ) {
			return;
		}

		$meta = $rate->get_meta_data();

		printf(
			'<div class="nashenski-company__fields" data-rate="%1$s" data-courier="%2$s" data-type="%3$s" data-pending="%4$s" data-free-over="%5$s" data-free-left="%6$s"></div>',
			esc_attr( $rate->get_id() ),
			esc_attr( $courier ),
			esc_attr( self::type_of( $rate ) ),
			self::is_pending( $rate ) ? '1' : '0',
			esc_attr( $meta[ self::FREE_OVER_META ] ?? '' ),
			esc_attr( $meta[ self::FREE_LEFT_META ] ?? '' )
		);
	}

	/**
	 * Delivery type of every Nashenski Commerce shipping method in the shipping zones, by rate ID.
	 * The block checkout does not print our holders, so the script needs this to label the options.
	 */
	public static function rate_types() {
		$types   = array();
		$zones   = \WC_Shipping_Zones::get_zones();
		$zones[] = array( 'shipping_methods' => ( new \WC_Shipping_Zone( 0 ) )->get_shipping_methods() );

		foreach ( $zones as $zone ) {
			foreach ( $zone['shipping_methods'] ?? array() as $method ) {
				$courier = self::courier_of( $method->id );

				if ( $courier ) {
					$types[ $method->id . ':' . $method->instance_id ] = array(
						'courier' => $courier,
						'type'    => 'boxnow' === $courier ? 'apm' : (string) $method->get_option( 'delivery', 'office' ),
					);
				}
			}
		}

		return $types;
	}

	/**
	 * Whether the page uses the block cart or checkout.
	 *
	 * @return bool
	 */
	public static function is_block_checkout() {
		return is_singular() && ( has_block( 'woocommerce/checkout' ) || has_block( 'woocommerce/cart' ) );
	}

	/**
	 * Adds the layout class on the cart and checkout.
	 *
	 * @param array $classes Body classes.
	 * @return array
	 */
	public static function body_class( $classes ) {
		if ( Courier_Logos::is_cart_or_checkout() ) {
			$classes[] = 'nashenski-shipping--' . Appearance::layout();
		}

		return $classes;
	}

	/**
	 * Loads the picker styles and scripts on the cart and checkout.
	 */
	public static function enqueue() {
		if ( ! Courier_Logos::is_cart_or_checkout() ) {
			return;
		}

		$url = nashenski()->base_url() . 'assets/';
		$dir = nashenski()->base_path() . 'assets/';
		$ver = function ( $file ) use ( $dir ) {
			return \Nashenski\Core\Commerce::RELEASE . '-' . filemtime( $dir . $file );
		};

		wp_enqueue_style( 'nashenski-checkout', $url . 'css/checkout.css', array(), $ver( 'css/checkout.css' ) );
		wp_add_inline_style( 'nashenski-checkout', wp_strip_all_tags( Appearance::css() ) );

		// The block checkout ignores the "hidden" rule for the country, so hide it here when only Bulgaria is allowed.
		if ( array( 'BG' ) === Sell_Countries::countries() ) {
			wp_add_inline_style( 'nashenski-checkout', '.wc-block-components-address-form__country{display:none!important}' );
		}

		wp_enqueue_script( 'nashenski-pickers', $url . 'js/pickers.js', array( 'wp-element' ), $ver( 'js/pickers.js' ), true );
		wp_localize_script( 'nashenski-pickers', 'nashenskiPickers', self::config() );

		if ( self::is_block_checkout() ) {
			wp_add_inline_style( 'nashenski-checkout', wp_strip_all_tags( Field_Editor::block_css() ) );
			wp_enqueue_script( 'nashenski-pickers-block', $url . 'js/pickers-block.js', array( 'nashenski-pickers', 'wp-data', 'wp-plugins', 'wc-blocks-checkout', 'wc-blocks-data-store' ), $ver( 'js/pickers-block.js' ), true );
		} else {
			wp_enqueue_script( 'nashenski-pickers-classic', $url . 'js/pickers-classic.js', array( 'nashenski-pickers', 'jquery' ), $ver( 'js/pickers-classic.js' ), true );
		}
	}

	/**
	 * Settings and texts for the picker script.
	 *
	 * @return array
	 */
	public static function config() {
		return array_merge(
			self::list_config(),
			array(
				'rates'      => self::rate_types(),
				'townPicker' => self::town_picker(),
				'logos'      => Courier_Logos::for_checkout(),
				'showType'   => 'no' !== \Nashenski\Core\Settings::get( 'checkout', 'look_delivery_kind' ),
				'pending'    => self::pending_text(),
				'publicNote' => Public_Price::buyer_note(),
				// Short texts of the block checkout's option cards (the long ones go to its summary).
				'cardTexts'  => 'plain' === Appearance::layout() ? null : array(
					'pending'   => __( 'Price after address', 'nashenski-commerce' ),
					'toCourier' => __( 'to the courier', 'nashenski-commerce' ),
				),
				/* translators: %s: delivery price, for example 6,50 € */
				'courierFee' => __( '%s, paid to the courier on delivery, not included in the total', 'nashenski-commerce' ),
				'freeOver'   => 'yes' === \Nashenski\Core\Settings::get( 'checkout', 'look_free_label' ),
				'freeBar'    => 'yes' === \Nashenski\Core\Settings::get( 'checkout', 'look_free_bar' ),
				// The store's money format, for amounts the script writes ("Free shipping over 50,00 €").
				'currency'   => array(
					'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
					'format'   => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' ),
					'decimals' => wc_get_price_decimals(),
					'decimal'  => wc_get_price_decimal_separator(),
					'thousand' => wc_get_price_thousand_separator(),
				),
				// Fees paid to the courier are in the store's currency (Courier_Fee::rate()).
				'feeSymbol'  => html_entity_decode( get_woocommerce_currency_symbol( get_option( 'woocommerce_currency' ) ), ENT_QUOTES, 'UTF-8' ),
			)
		);
	}

	/**
	 * The picker settings and texts that need no WooCommerce: the lists, the map and the messages. The
	 * FluentCart checkout uses only these (Fluent_Pickers).
	 *
	 * @return array
	 */
	public static function list_config() {
		$connected = array();

		foreach ( \Nashenski\Core\Commerce::COURIERS as $courier ) {
			$connected[ $courier ] = self::connected( $courier );
		}

		$on_request = array();

		foreach ( array( On_Request::SIZE, On_Request::ABROAD, On_Request::LOCKER ) as $reason ) {
			$on_request[ $reason ] = array(
				'short' => On_Request::short( $reason ),
				'text'  => On_Request::text( $reason ),
			);
		}

		return array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'nashenski_pickers' ),
			'locale'    => determine_locale(),
			'latin'     => self::latin_names(),
			'connected' => $connected,
			// Price to be agreed, or a locker that cannot take the cart: the price text and the note, by reason.
			'onRequest' => $on_request,
			'types'     => array(
				'office'  => __( 'To an office', 'nashenski-commerce' ),
				'automat' => __( 'To a parcel locker', 'nashenski-commerce' ),
				'locker'  => __( 'To a parcel locker', 'nashenski-commerce' ),
				'apm'     => __( 'To a parcel locker', 'nashenski-commerce' ),
				'address' => __( 'To your address', 'nashenski-commerce' ),
			),
			'i18n'      => array(
				'office'       => __( 'Office', 'nashenski-commerce' ),
				'automat'      => __( 'Parcel locker', 'nashenski-commerce' ),
				'locker'       => __( 'Parcel locker', 'nashenski-commerce' ),
				'apm'          => __( 'Parcel locker', 'nashenski-commerce' ),
				'searchOffice' => __( 'Search by town, name or address', 'nashenski-commerce' ),
				'change'       => __( 'Change', 'nashenski-commerce' ),
				'map'          => __( 'Choose on the map', 'nashenski-commerce' ),
				'mapTitle'     => __( 'Choose an office on the map', 'nashenski-commerce' ),
				'close'        => _x( 'Close', 'button that closes a window', 'nashenski-commerce' ),
				'loading'      => __( 'Please wait...', 'nashenski-commerce' ),
				'none'         => __( 'Nothing found. Check the town in the address above.', 'nashenski-commerce' ),
				'noMatch'      => __( 'No match. Try another word.', 'nashenski-commerce' ),
				'enterCity'    => __( 'Enter your town in the address above to see the list.', 'nashenski-commerce' ),
				'mapOnly'      => __( 'Choose it on the map. The price comes from the courier\'s public price list.', 'nashenski-commerce' ),
				'notLocker'    => __( 'This is an office. Choose a parcel locker, or pick the office delivery option.', 'nashenski-commerce' ),
				'notOffice'    => __( 'This is a parcel locker. Choose an office, or pick the parcel locker delivery option.', 'nashenski-commerce' ),
				'street'       => __( 'Street / quarter', 'nashenski-commerce' ),
				'streetSearch' => __( 'Type a street or quarter name', 'nashenski-commerce' ),
				'streetFree'   => __( 'Street and number', 'nashenski-commerce' ),
				'streetNumber' => __( 'Number', 'nashenski-commerce' ),
				'block'        => __( 'Block', 'nashenski-commerce' ),
				'entrance'     => __( 'Entrance', 'nashenski-commerce' ),
				'floor'        => __( 'Floor', 'nashenski-commerce' ),
				'apartment'    => __( 'Apartment', 'nashenski-commerce' ),
				'other'        => __( 'Note for the courier (optional)', 'nashenski-commerce' ),
				'error'        => __( 'The list could not be loaded. Please try again.', 'nashenski-commerce' ),
				'retry'        => __( 'Try again', 'nashenski-commerce' ),
				'choose'       => __( 'Pick an option', 'nashenski-commerce' ),
				'town'         => __( 'Town or village', 'nashenski-commerce' ),
				'townSearch'   => __( 'Start typing your town or village', 'nashenski-commerce' ),
				/* translators: %s: order total for free shipping, for example 50,00 € */
				'freeOver'     => __( 'Free delivery for orders over %s', 'nashenski-commerce' ),
				/* translators: %s: amount still missing, for example 23,40 € */
				'freeLeft'     => __( 'Add %s more for free shipping.', 'nashenski-commerce' ),
				'freeDone'     => __( 'Your order ships for free.', 'nashenski-commerce' ),
				/* translators: %s: upper end of the price band, for example 1 kg or 100,00 € */
				'freeUpto'     => __( 'Free delivery up to %s', 'nashenski-commerce' ),
				/* translators: %s: region name */
				'region'       => __( '%s region', 'nashenski-commerce' ),
			),
			'maps'      => array(
				'econt'  => 'https://officelocator.econt.com/',
				'speedy' => 'https://services.speedy.bg/office_locator_widget_v3/office_locator.php',
			),
		);
	}

	/**
	 * Office, locker or address text of a courier choice, as the customer saw it.
	 *
	 * @param mixed  $cookie Courier choice.
	 * @param string $type   Delivery type.
	 * @return string
	 */
	public static function describe_choice( $cookie, $type ) {
		if ( ! is_array( $cookie ) ) {
			return '';
		}

		if ( 'address' === $type ) {
			$street = $cookie['selectedAddress']['label'] ?? '';
			$parts  = array();

			if ( ! empty( $cookie['streetNumber'] ) ) {
				$street .= ' ' . $cookie['streetNumber'];
			}

			$details = array(
				'blockNumber'     => __( 'bl.', 'nashenski-commerce' ),
				'entranceNumber'  => __( 'entr.', 'nashenski-commerce' ),
				'floorNumber'     => __( 'fl.', 'nashenski-commerce' ),
				'apartmentNumber' => __( 'ap.', 'nashenski-commerce' ),
			);

			foreach ( $details as $key => $short ) {
				if ( ! empty( $cookie[ $key ] ) ) {
					$parts[] = $short . ' ' . $cookie[ $key ];
				}
			}

			return trim( implode( ', ', array_filter( array_merge( array( trim( $street ) ), $parts ) ) ) );
		}

		return (string) ( $cookie['selectedLabel'] ?? '' );
	}

	/**
	 * Put the chosen office or address into the order address when the customer did not type one
	 * (stores often hide the address fields for office delivery). With the street field hidden the
	 * choice always wins, so an address saved from an earlier order cannot end up on this one.
	 *
	 * @param int       $order_id Order ID.
	 * @param array     $posted   Posted checkout data.
	 * @param \WC_Order $order    The order.
	 */
	public static function fill_order_address( $order_id, $posted = array(), $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$courier = self::courier_of( $item->get_method_id() );

			if ( ! $courier ) {
				continue;
			}

			$type   = 'boxnow' === $courier ? 'apm' : (string) $item->get_meta( '_nashenski_delivery' );
			$cookie = $item->get_meta( '_nashenski_pickup' );
			$text   = self::describe_choice( $cookie, $type );

			if ( '' === $text ) {
				return;
			}

			$changed = false;
			$hidden  = 'hidden' === Field_Editor::rule( 'address_1' );

			foreach ( array( 'billing', 'shipping' ) as $kind ) {
				if ( $hidden ? $text !== $order->{"get_{$kind}_address_1"}() : '' === (string) $order->{"get_{$kind}_address_1"}() ) {
					$order->{"set_{$kind}_address_1"}( $text );
					$changed = true;
				}
			}

			// The town the picker asked for when the checkout hides the town or region field.
			foreach ( array( 'city', 'state', 'postcode' ) as $field ) {
				$value = is_array( $cookie ) ? (string) ( $cookie[ $field ] ?? '' ) : '';

				foreach ( array( 'billing', 'shipping' ) as $kind ) {
					if ( '' !== $value && $value !== $order->{"get_{$kind}_{$field}"}() && ( 'hidden' === Field_Editor::rule( $field ) || '' === $order->{"get_{$kind}_{$field}"}() ) ) {
						$order->{"set_{$kind}_{$field}"}( $value );
						$changed = true;
					}
				}
			}

			foreach ( array( 'city', 'state', 'country', 'first_name', 'last_name' ) as $field ) {
				if ( '' === (string) $order->{"get_shipping_{$field}"}() && '' !== (string) $order->{"get_billing_{$field}"}() ) {
					$order->{"set_shipping_{$field}"}( $order->{"get_billing_{$field}"}() );
					$changed = true;
				}
			}

			if ( $changed ) {
				$order->save();
			}

			return;
		}
	}
}
