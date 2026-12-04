<?php
/**
 * The look of our rates at the FluentCart checkout: free delivery, the free shipping bar, the layout.
 *
 * @package Nashenski
 */

namespace Nashenski\Checkout;

use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\MultiCurrency\Services\BaseCurrency;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;
use Nashenski\Core\Commerce;
use Nashenski\Core\Settings;
use Nashenski\Courier\Fluent_Carrier;
use Nashenski\Pricing\Delivery_Price;
use Nashenski\Pricing\On_Request;
use Nashenski\Pricing\Price_Lists;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart 2.3.3 prints a rate as its title, price and description only (ShippingMethodsRender::renderItems()),
 * with no filter on that markup. What assets/js/look-fluent.js needs per rate of ours (free, a price on request,
 * the free shipping total and what is left) is read from the rates FluentCart lists (fluent_cart/shipping/available_rates,
 * extra keys such as nashenski_on_request stay on a rate) and goes to the page as JSON in a hidden element of ours:
 * printed with the page, sent again with every list FluentCart draws again after an address change
 * (fluent_cart/checkout/after_patch_checkout_data_fragments), and with the list the script asks for after a coupon
 * or cart change (fluent_cart/checkout/route_response, FluentCart's place for an add-on's own checkout call).
 */
class Fluent_Look {
	/** The hidden element that holds the JSON. */
	const ID = 'nashenski-fluent-rates';

	/** Our checkout call: the rate list drawn again (fc_checkout_action). */
	const ACTION = 'nashenski_shipping';

	/** FluentCart's holder of the rate list (ShippingMethodsRender::render()), the selector of its fragment. */
	const LIST_SELECTOR = '[data-fluent-cart-checkout-page-shipping-methods-wrapper]';

	/**
	 * Rate id => what the script needs, of the lists drawn in this request.
	 *
	 * @var array
	 */
	private static $rates = array();

	/**
	 * Hooks the rate data, the fragments, the refresh call and the script.
	 */
	public static function start() {
		add_filter( 'fluent_cart/shipping/available_rates', array( __CLASS__, 'note' ), 20, 2 );
		add_filter( 'fluent_cart/checkout/after_patch_checkout_data_fragments', array( __CLASS__, 'fragments' ) );
		add_filter( 'fluent_cart/checkout/route_response', array( __CLASS__, 'refresh' ), 10, 2 );
		// After Fluent_Pickers::enqueue() (15), before the footer scripts print (20).
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 16 );
	}

	/**
	 * Filter fluent_cart/shipping/available_rates: notes each rate of ours, the list unchanged. A rate costing 0
	 * is free unless it carries nashenski_on_request (a price to agree, set by the carrier; the shop's own price
	 * kept, SHOP_PRICE, counts as no reason). With the bar on and
	 * the checkout in the base currency (as the free delivery hint), a rate also gets the courier's free total,
	 * what is left of it and that amount in the store's money format.
	 *
	 * @param mixed $rates   FluentCart's rates.
	 * @param array $context items, destination (country) and currency of the quote.
	 * @return mixed
	 */
	public static function note( $rates, $context = array() ) {
		$country = strtoupper( (string) ( $context['destination']['country'] ?? '' ) );
		$bar     = 'yes' === Settings::get( 'checkout', 'look_free_bar' ) && BaseCurrency::is( (string) ( $context['currency'] ?? '' ) );
		$goods   = null;

		foreach ( is_array( $rates ) ? $rates : array() as $rate ) {
			if ( ! is_array( $rate ) || ! preg_match( '/^' . Fluent_Carrier::PREFIX . '([a-z]+):/', (string) ( $rate['id'] ?? '' ), $match ) ) {
				continue;
			}

			$asked = (string) ( $rate[ On_Request::META ] ?? '' );
			// A rate keeping the shop's own price (SHOP_PRICE) shows as any other, as Pickers::asked() on WooCommerce.
			$asked = in_array( $asked, array( On_Request::SIZE, On_Request::ABROAD, On_Request::LOCKER ), true ) ? $asked : '';
			$info  = array(
				'free'  => '' === $asked && (int) ( $rate['cost'] ?? 0 ) <= 0,
				'asked' => $asked,
			);
			// The free totals as Fluent_Carrier::getRates() reads them: Bulgaria, else the country's of the abroad list.
			$over = $bar && '' === $asked ? Price_Lists::free_over( $country, Settings::courier( $match[1], 'free_over' ), Settings::courier( $match[1], 'free_over_abroad', '' ) ) : 0;

			if ( is_numeric( $over ) && (float) $over > 0 ) {
				$goods = $goods ?? Fluent_Carrier::goods(
					array(
						'items' => $context['items'] ?? array(),
						'cart'  => CartHelper::getCart(),
					)
				) / 100;
				// A rate free already (a price list or BOX NOW band of 0) has nothing left, as Pickers::free_left() on WooCommerce.
				$left  = $info['free'] || Delivery_Price::reached( $over, $goods ) ? 0 : round( max( 0, (float) $over - $goods ), 2 );
				$info += array(
					'over' => (float) $over,
					'left' => $left,
					'more' => Helper::toDecimal( Helper::toCent( $left ), true, BaseCurrency::get() ),
				);
			}

			self::$rates[ $rate['id'] ] = $info;
		}

		return $rates;
	}

	/**
	 * The JSON the script reads: the layout, the free text and the rates noted in this request.
	 *
	 * @return string
	 */
	public static function json() {
		return (string) wp_json_encode(
			array(
				'layout' => Appearance::layout(),
				'free'   => _x( 'Free delivery', 'delivery price', 'nashenski-commerce' ),
				'rates'  => (object) self::$rates,
			)
		);
	}

	/**
	 * FluentCart's fragment that fills our element with the JSON (its fragments set the inner HTML).
	 *
	 * @return array
	 */
	private static function fragment() {
		return array(
			'selector' => '#' . self::ID,
			'content'  => esc_html( self::json() ),
			'type'     => 'replace',
		);
	}

	/**
	 * Filter fluent_cart/checkout/after_patch_checkout_data_fragments: a list drawn again brings its data.
	 *
	 * @param mixed $fragments FluentCart's fragments.
	 * @return mixed
	 */
	public static function fragments( $fragments ) {
		if ( is_array( $fragments ) && in_array( self::LIST_SELECTOR, array_column( $fragments, 'selector' ), true ) ) {
			$fragments[] = self::fragment();
		}

		return $fragments;
	}

	/**
	 * Filter fluent_cart/checkout/route_response: our call after a coupon or cart change, which FluentCart answers
	 * without the rate list (WebCheckoutHandler::handleApplyCouponAjax(), handleRemoveCouponAjax(),
	 * handleGetCheckoutSummaryViewAjax()). The list as FluentCart draws it after an address change
	 * (CheckoutRenderer::getFragment()), so the prices, the hint and the bar follow the cart. Drawing it can save
	 * the chosen rate (CartHelper::resolveAutoSelectShippingMethod() drops one no longer offered or picks the only
	 * one); then the summary goes too, as patchCheckoutData() sends it.
	 *
	 * @param mixed $result  The answer so far (null for a call no one took).
	 * @param array $context action: the fc_checkout_action asked for.
	 * @return mixed
	 */
	public static function refresh( $result, $context ) {
		if ( self::ACTION !== ( $context['action'] ?? '' ) ) {
			return $result;
		}

		$cart = CartHelper::getCart();

		if ( ! $cart || ! $cart->requireShipping() ) {
			return array( 'fragments' => array() );
		}

		$before    = ( (array) $cart->checkout_data )['shipping_data'] ?? null;
		$fragments = array(
			array(
				'selector' => self::LIST_SELECTOR,
				'content'  => ( new CheckoutRenderer( $cart ) )->getFragment( 'shipping_methods' ),
				'type'     => 'replace',
			),
			self::fragment(),
		);

		if ( ( ( (array) $cart->checkout_data )['shipping_data'] ?? null ) !== $before ) {
			$modal = new ModalCheckoutRenderer( $cart );
			$parts = array(
				'[data-fluent-cart-checkout-page-cart-items-wrapper]' => ( new CheckoutRenderer( $cart ) )->getFragment( 'cart_summary_fragment' ),
				'[data-fct-modal-checkout-summary-group]' => $modal->getFragment( 'summary_group' ),
				'[data-fct-modal-checkout-summary]'       => $modal->getFragment( 'checkout_summary' ),
			);

			foreach ( $parts as $selector => $content ) {
				$fragments[] = array(
					'selector' => $selector,
					'content'  => $content,
					'type'     => 'replace',
				);
			}
		}

		return array( 'fragments' => $fragments );
	}

	/**
	 * Action wp_footer: the script and the JSON wherever FluentCart loads its checkout script (Fluent_Pickers).
	 */
	public static function footer() {
		if ( ! wp_script_is( Fluent_Pickers::FLUENT_SCRIPT ) || ! wp_script_is( 'nashenski-pickers' ) ) {
			return;
		}

		$file = 'assets/js/look-fluent.js';

		wp_enqueue_script( 'nashenski-look-fluent', nashenski()->base_url() . $file, array( 'nashenski-pickers' ), Commerce::RELEASE . '-' . filemtime( nashenski()->base_path() . $file ), true );
		printf( '<div id="%s" hidden>%s</div>', esc_attr( self::ID ), esc_html( self::json() ) );
	}
}
