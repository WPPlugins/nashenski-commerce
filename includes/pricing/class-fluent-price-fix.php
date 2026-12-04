<?php
/**
 * Prices with VAT that no net price in whole cents can give, on FluentCart products.
 *
 * @package Nashenski
 */

namespace Nashenski\Pricing;

use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Services\Permission\PermissionManager;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce's Products page (Price_Fix) for FluentCart: a page of ours under the FluentCart menu with
 * the same markup, script and math. A FluentCart product's prices live on its variations, in cents:
 * item_price is what the customer pays, compare_price the old price shown crossed out (0 for none). So a
 * variation with compare_price above item_price is on sale: compare_price is the normal price, item_price
 * the price on sale. A fix writes the variation as FluentCart's bulk edit does, then the product's
 * min_price and max_price as its product save does, and fires its variants_updated action.
 */
class Fluent_Price_Fix {
	const SCREEN = 'nashenski-fluent-prices';
	const NONCE  = 'nashenski_fluent_pricefix';
	const SCAN   = 'nashenski_fluent_pricefix_scan';
	const FIX    = 'nashenski_fluent_pricefix_apply';

	/**
	 * Hooks in on shops with FluentCart, when documents and the NRA audit file are on (as Price_Fix).
	 */
	public static function start() {
		if ( ! is_admin() || 'yes' !== \Nashenski\Core\Settings::get( 'modules', 'documents' ) || 'yes' !== \Nashenski\Core\Settings::get( 'nra', 'audit_file' ) ) {
			return;
		}

		// FluentCart fires it right after its own menu, so its parent item exists.
		add_action( 'fluent_cart/admin_submenu_added', array( __CLASS__, 'add_page' ) );
		// After Price_Fix::load_screen_assets() (20): with WooCommerce too, the data printed last is ours.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_assets' ), 30 );
		// With WooCommerce, Price_Fix already hooks it (same start conditions).
		if ( ! \Nashenski\Store\Shops::has_woo() ) {
			add_filter( 'admin_body_class', array( Price_Fix::class, 'mark_admin_body' ) );
		}
		add_action( 'wp_ajax_' . self::SCAN, array( __CLASS__, 'handle_scan' ) );
		add_action( 'wp_ajax_' . self::FIX, array( __CLASS__, 'handle_fix' ) );
	}

	/**
	 * Whether the user has one of FluentCart's product rights.
	 *
	 * @param string $right products/view or products/edit.
	 * @return bool
	 */
	private static function may( $right ) {
		return class_exists( PermissionManager::class ) && PermissionManager::hasPermission( $right );
	}

	/**
	 * The page under FluentCart, for users who may see products. The menu asks what FluentCart's own does.
	 */
	public static function add_page() {
		if ( self::may( 'products/view' ) ) {
			$title = __( 'Prices that VAT cannot split', 'nashenski-commerce' );

			add_submenu_page( 'fluent-cart', $title, $title, current_user_can( 'manage_options' ) ? 'manage_options' : 'fluent_cart_admin', self::SCREEN, array( __CLASS__, 'render' ) );
		}
	}

	/**
	 * The script, its styles and data on our page; the actions and nonce are ours.
	 */
	public static function load_assets() {
		global $plugin_page;

		if ( self::SCREEN !== $plugin_page ) {
			return;
		}

		$assets = nashenski()->base_url() . 'assets/';

		wp_enqueue_style( 'nashenski-admin-screens', $assets . 'css/admin-screens.css', array(), \Nashenski\Core\Commerce::RELEASE );
		wp_enqueue_script( 'nashenski-orders-tools', $assets . 'js/orders-tools.js', array( 'jquery' ), \Nashenski\Core\Commerce::RELEASE, true );
		wp_localize_script(
			'nashenski-orders-tools',
			'nashenskiPriceFix',
			array(
				'text'       => Price_Fix::script_texts(),
				'endpoint'   => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'scanAction' => self::SCAN,
				'fixAction'  => self::FIX,
			)
		);
	}

	/**
	 * The scan page, the same as WooCommerce's.
	 */
	public static function render() {
		if ( ! self::may( 'products/view' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		Price_Fix::print_page( 'included' === ( self::tax()['tax_inclusion'] ?? 'included' ) );
	}

	/**
	 * AJAX: one page of variations, with a row for each impossible price.
	 */
	public static function handle_scan() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::stop_without( 'products/view' );

		$page       = max( 1, absint( wp_unslash( $_POST['page'] ?? 1 ) ) );
		$per_page   = min( 250, max( 1, absint( wp_unslash( $_POST['per_page'] ?? 100 ) ) ) );
		$pages      = (int) ceil( ProductVariation::query()->count() / $per_page );
		$variations = ProductVariation::query()->with( array( 'product', 'product_detail' ) )->orderBy( 'id', 'DESC' )->offset( ( $page - 1 ) * $per_page )->limit( $per_page )->get();
		$rates      = self::rates( $variations );
		$rows       = array();

		foreach ( $variations as $variation ) {
			array_push( $rows, ...self::rows( $variation, $rates[ (int) $variation->id ] ) );
		}

		wp_send_json_success(
			array(
				'page'          => $page,
				'page_total'    => $pages,
				'batch_checked' => count( $rates ),
				'rows'          => $rows,
				'done'          => 0 === $pages || $page >= $pages,
			)
		);
	}

	/**
	 * AJAX: sets a price to the closest possible one, which the server works out again itself.
	 */
	public static function handle_fix() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::stop_without( 'products/edit' );

		$id     = absint( wp_unslash( $_POST['product_id'] ?? 0 ) );
		$key    = sanitize_key( wp_unslash( $_POST['price_key'] ?? '' ) );
		$target = sanitize_text_field( wp_unslash( $_POST['wanted_price'] ?? '' ) );

		if ( ! $id || ! in_array( $key, array( 'item_price', 'compare_price' ), true ) || ! is_numeric( $target ) ) {
			self::fail( __( 'The request is incomplete.', 'nashenski-commerce' ), 400 );
		}

		$variation = self::variation( $id );

		if ( ! $variation ) {
			self::fail( __( 'This product no longer exists.', 'nashenski-commerce' ), 404 );
		}

		$rate = self::rates( array( $variation ) )[ $id ];
		$row  = self::row( $variation, $key, $rate );

		if ( ! $row ) {
			self::fail( __( 'This price no longer needs a fix.', 'nashenski-commerce' ), 400 );
		}

		$target = Price_Fix::cents( (float) $target );

		if ( $row['best_raw'] !== $target ) {
			self::fail( __( 'The suggested price has changed. Scan again.', 'nashenski-commerce' ), 400 );
		}

		$changes = array( $key => (int) round( (float) $target * 100 ) );
		$note    = self::keep_sale_below_regular( $variation, $changes, $rate );

		self::save( $variation, $changes );
		$variation = self::variation( $id );

		wp_send_json_success(
			array(
				'message'              => __( 'Price changed.', 'nashenski-commerce' ),
				'product_id'           => $id,
				'price_key'            => $key,
				'target_price_raw'     => $target,
				'target_price_display' => self::shown( $target ),
				'change_note'          => $note,
				'rows_now'             => self::rows( $variation, self::rates( array( $variation ) )[ $id ] ),
			)
		);
	}

	/**
	 * A sale (item_price under compare_price) that the change put at or over the normal price becomes the
	 * highest possible price below it, or ends (the normal price is charged, no old price) when there is
	 * none or the rate is not one rate. Without a sale an old price equal to the price (FluentCart shows
	 * no sale then) goes to 0, as FluentCart's bulk edit does with an old price under the price, so no sale appears.
	 *
	 * @param object     $variation FluentCart variation, as stored.
	 * @param int[]      $changes   Columns to write, in cents; changed here.
	 * @param float|null $rate      VAT in percent, null for several rates.
	 * @return string What changed, or ''.
	 */
	private static function keep_sale_below_regular( $variation, &$changes, $rate ) {
		$price   = $changes['item_price'] ?? (int) $variation->item_price;
		$regular = $changes['compare_price'] ?? (int) $variation->compare_price;

		if ( (int) $variation->compare_price <= (int) $variation->item_price ) {
			if ( (int) $variation->compare_price > 0 ) {
				$changes['compare_price'] = 0;
			}

			return '';
		}

		if ( $price < $regular ) {
			return '';
		}

		$below = null === $rate ? '' : Price_Fix::highest_below( $regular / 100, $rate );

		if ( '' === $below ) {
			$changes = array(
				'item_price'    => $regular,
				'compare_price' => 0,
			);

			return __( 'The sale price was not below the normal price, so it was removed.', 'nashenski-commerce' );
		}

		$changes['item_price'] = (int) round( (float) $below * 100 );

		/* translators: %s: the new sale price */
		return sprintf( __( 'The sale price is now %s, so it stays under the normal price.', 'nashenski-commerce' ), self::shown( $below ) );
	}

	/**
	 * Writes a variation's prices as FluentCart's bulk edit does, then the product's price range as its
	 * product save does (lowest and highest item_price of its variations).
	 *
	 * @param object $variation FluentCart variation.
	 * @param int[]  $changes   Columns in cents.
	 */
	private static function save( $variation, $changes ) {
		$product = (int) $variation->post_id;

		ProductVariation::query()->where( 'id', (int) $variation->id )->update( $changes + array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );

		$prices = array();
		foreach ( ProductVariation::query()->where( 'post_id', $product )->get() as $sibling ) {
			$prices[] = (float) $sibling->item_price;
		}

		if ( $prices ) {
			ProductDetail::query()->where( 'post_id', $product )->update(
				array(
					'min_price' => min( $prices ),
					'max_price' => max( $prices ),
				)
			);
		}

		$updated = array(
			'post_id'  => $product,
			'variants' => array( array( 'id' => (int) $variation->id ) + $changes ),
		);
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- FluentCart's own action, fired as its bulk edit fires it.
		do_action( 'fluent_cart/product/variants_updated', $updated );
	}

	/**
	 * A variation with its product and product details, or null.
	 *
	 * @param int $id Variation id.
	 * @return object|null
	 */
	private static function variation( $id ) {
		return ProductVariation::query()->with( array( 'product', 'product_detail' ) )->where( 'id', $id )->first();
	}

	/**
	 * The VAT rate of each variation in percent, null when it has several. With FluentCart's taxes on and
	 * the price entered with tax, FluentCart's own calculator gives the variation's rates at the shop's
	 * country (Bulgaria when none is set); otherwise the shop's VAT group, as Price_Fix does. A variation set
	 * to prices without tax in a shop with prices with tax is skipped (null): its price is net.
	 *
	 * @param iterable $variations FluentCart variations.
	 * @return array Variation id => rate.
	 */
	private static function rates( $variations ) {
		$rates = array();
		$lines = array();

		foreach ( $variations as $variation ) {
			$rates[ (int) $variation->id ] = Price_Fix::shop_rate();
			$lines[]                       = array(
				'post_id'   => (int) $variation->post_id,
				'object_id' => (int) $variation->id,
				'quantity'  => 1,
				'subtotal'  => (int) $variation->item_price,
			);
		}

		if ( ! $lines || 'yes' !== ( self::tax()['enable_tax'] ?? 'no' ) || ! class_exists( '\FluentCart\App\Modules\Tax\TaxCalculator' ) ) {
			return $rates;
		}

		$country    = class_exists( '\FluentCart\Api\StoreSettings' ) ? (string) ( new \FluentCart\Api\StoreSettings() )->get( 'store_country', '' ) : '';
		$calculator = new \FluentCart\App\Modules\Tax\TaxCalculator( $lines, array( 'country' => '' !== $country ? $country : 'BG' ) );

		$gross = 'included' === ( self::tax()['tax_inclusion'] ?? 'included' );

		foreach ( $calculator->getTaxedLines() as $line ) {
			$config = $line['line_meta']['tax_config'] ?? array();

			if ( empty( $config['inclusive'] ) ) {
				if ( $gross ) {
					$rates[ (int) $line['object_id'] ] = null;
				}
				continue;
			}

			$found = array_unique( array_map( 'floatval', array_column( (array) ( $config['rates'] ?? array() ), 'rate_percent' ) ) );

			$rates[ (int) $line['object_id'] ] = $found ? ( 1 === count( $found ) ? reset( $found ) : null ) : 0.0;
		}

		return $rates;
	}

	/**
	 * The rows of a variation's impossible prices: normal, then sale. Not for a product in the bin.
	 *
	 * @param object     $variation FluentCart variation.
	 * @param float|null $rate      VAT in percent.
	 * @return array[]
	 */
	private static function rows( $variation, $rate ) {
		$status = $variation->product ? (string) $variation->product->post_status : '';

		if ( ! in_array( $status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
			return array();
		}

		return array_values( array_filter( array( self::row( $variation, 'compare_price', $rate ), self::row( $variation, 'item_price', $rate ) ) ) );
	}

	/**
	 * The row of one price, or null when it is possible or the rate is not one rate. The old price counts
	 * only on sale: FluentCart shows it only when it is above the price. product_id is the variation the fix
	 * names; shown_id, the product, is what the Product ID column shows.
	 *
	 * @param object     $variation FluentCart variation.
	 * @param string     $key       item_price or compare_price.
	 * @param float|null $rate      VAT in percent.
	 * @return array|null
	 */
	private static function row( $variation, $key, $rate ) {
		$cents = (float) $variation->$key;
		$sale  = (float) $variation->compare_price > (float) $variation->item_price;

		if ( null === $rate || ( 'compare_price' === $key && ! $sale ) ) {
			return null;
		}

		$prices = Price_Fix::price_fields( $cents / 100, $rate, array( __CLASS__, 'shown' ) );

		if ( ! $prices ) {
			return null;
		}

		$title = $variation->product ? (string) $variation->product->post_title : '';
		$name  = trim( (string) $variation->variation_title );
		$sale  = $sale && 'item_price' === $key;

		return array(
			'product_id'  => (int) $variation->id,
			'shown_id'    => (int) $variation->post_id,
			'name'        => '' === $name || $name === $title ? $title : $title . ' - ' . $name,
			'type'        => $variation->product_detail ? (string) $variation->product_detail->variation_type : '',
			'sku'         => (string) $variation->sku,
			'price_key'   => $key,
			'which_price' => $sale ? __( 'Price on sale', 'nashenski-commerce' ) : __( 'Normal price', 'nashenski-commerce' ),
		) + $prices + array( 'product_link' => admin_url( 'admin.php?page=fluent-cart#/products/' . (int) $variation->post_id ) );
	}

	/**
	 * FluentCart's tax settings.
	 *
	 * @return array
	 */
	private static function tax() {
		$settings = get_option( 'fluent_cart_tax_configuration_settings', array() );

		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * An amount with two decimals and FluentCart's decimal mark; '' stays ''.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	public static function shown( $amount ) {
		if ( '' === (string) $amount ) {
			return '';
		}

		$comma = class_exists( '\FluentCart\App\Helpers\Helper' ) && 'comma' === \FluentCart\App\Helpers\Helper::shopConfig( 'decimal_separator' );

		return str_replace( '.', $comma ? ',' : '.', Price_Fix::cents( $amount ) );
	}

	/**
	 * Answers 403 to a user without the FluentCart product right.
	 *
	 * @param string $right products/view or products/edit.
	 */
	private static function stop_without( $right ) {
		if ( ! self::may( $right ) ) {
			self::fail( __( 'You do not have permission to perform this action.', 'nashenski-commerce' ), 403 );
		}
	}

	/**
	 * Ends the request with an error message.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function fail( $message, $status ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}
}
