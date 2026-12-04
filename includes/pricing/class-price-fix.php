<?php
/**
 * Prices with VAT that no net price in whole cents can give.
 *
 * @package Nashenski
 */

namespace Nashenski\Pricing;

defined( 'ABSPATH' ) || exit;

/**
 * A gross price is possible when some net price in whole cents, with VAT added and rounded to the
 * cent, gives it back. This finds the prices that are not, offers the closest possible one and sets
 * it: a Products submenu page that scans in batches, the data orders-tools.js reads, and two AJAX actions.
 */
class Price_Fix {
	const SCREEN = 'nashenski-impossible-prices';
	const NONCE  = 'nashenski_pricefix';

	/**
	 * Script that shows the notices and runs the scan page.
	 */
	const SCRIPT = 'nashenski-orders-tools';

	/**
	 * How far from the start the searches for a possible price go, in net cents.
	 */
	const REACH = 300;

	/**
	 * Hooks into the admin body class, the menu and the scripts.
	 */
	public function __construct() {
		add_filter( 'admin_body_class', array( __CLASS__, 'mark_admin_body' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_screen' ), 99 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'load_screen_assets' ), 20 );
	}

	/**
	 * The body class the script waits for, on screens that load it.
	 *
	 * @param string $classes Admin body classes.
	 * @return string
	 */
	public static function mark_admin_body( $classes ) {
		return wp_script_is( self::SCRIPT, 'enqueued' ) ? $classes . ' woocommerce_nashenski-price-fix' : $classes;
	}

	/**
	 * The page under Products.
	 */
	public static function register_screen() {
		$title = __( 'Prices that VAT cannot split', 'nashenski-commerce' );

		add_submenu_page( 'edit.php?post_type=product', $title, $title, 'manage_woocommerce', self::SCREEN, array( __CLASS__, 'print_screen' ) );
	}

	/**
	 * The data and texts orders-tools.js reads (nashenskiPriceFix).
	 */
	public static function load_screen_assets() {
		if ( ! wp_script_is( self::SCRIPT, 'enqueued' ) ) {
			return;
		}

		wp_localize_script(
			self::SCRIPT,
			'nashenskiPriceFix',
			array(
				'text'         => self::script_texts(),
				'endpoint'     => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::NONCE ),
				'taxOn'        => wc_tax_enabled(),
				'grossPrices'  => self::prices_include_tax(),
				'rates'        => \Nashenski\Core\Vat::class_rates(),
				'parentRate'   => (float) \Nashenski\Core\Vat::edited_product_rate(),
				'defaultRate'  => self::shop_rate() / 100,
				'roundUpOnTie' => true,
				'decimals'     => (int) wc_get_price_decimals(),
				'groupMark'    => wc_get_price_thousand_separator(),
				'decimalMark'  => wc_get_price_decimal_separator(),
			)
		);
	}

	/**
	 * Texts of the product screen notices and the scan page, by the keys orders-tools.js reads.
	 *
	 * @return array
	 */
	public static function script_texts() {
		$changing = __( 'Changing...', 'nashenski-commerce' );

		return array(
			'cannotSplit'     => __( 'VAT cannot split this price exactly.', 'nashenski-commerce' ),
			'closest'         => __( 'Closest price that works:', 'nashenski-commerce' ),
			'apply'           => __( 'Use it', 'nashenski-commerce' ),
			'success'         => __( 'Price changed. Now update the product.', 'nashenski-commerce' ),
			'gettingReady'    => __( 'Getting ready...', 'nashenski-commerce' ),
			'notStarted'      => __( 'The scan has not run yet.', 'nashenski-commerce' ),
			'startScan'       => __( 'Start the scan', 'nashenski-commerce' ),
			'checking'        => __( 'Checking...', 'nashenski-commerce' ),
			'scanStopped'     => __( 'The scan stopped with an error.', 'nashenski-commerce' ),
			'scanOffline'     => __( 'The scan could not reach the server.', 'nashenski-commerce' ),
			'scanDone'        => __( 'Scan complete.', 'nashenski-commerce' ),
			/* translators: 1: page number, 2: number of pages */
			'pageCount'       => __( 'Working on page %1$s of %2$s', 'nashenski-commerce' ),
			/* translators: 1: prices checked, 2: prices that need a fix */
			'checkedCount'    => __( '%1$s prices checked, %2$s need a fix', 'nashenski-commerce' ),
			'changeAll'       => __( 'Fix every price', 'nashenski-commerce' ),
			'changing'        => $changing,
			'fix'             => __( 'Change it', 'nashenski-commerce' ),
			'edit'            => __( 'Open product', 'nashenski-commerce' ),
			'needsFix'        => __( 'Needs a fix', 'nashenski-commerce' ),
			'fixed'           => __( 'Changed', 'nashenski-commerce' ),
			'noTarget'        => __( 'No price to change to', 'nashenski-commerce' ),
			'ajaxError'       => __( 'Server not reached', 'nashenski-commerce' ),
			'wentWrong'       => __( 'Something went wrong', 'nashenski-commerce' ),
			'allSplit'        => __( 'Every price can be split exactly.', 'nashenski-commerce' ),
			'noneLeft'        => __( 'No price needs a fix any more.', 'nashenski-commerce' ),
			'nothingToChange' => __( 'Nothing to change.', 'nashenski-commerce' ),
			/* translators: 1: prices changed so far, 2: prices to change */
			'changeAllCount'  => __( 'Changed %1$s of %2$s', 'nashenski-commerce' ),
			/* translators: 1: prices changed, 2: prices left as they were */
			'changeAllDone'   => __( '%1$s changed, %2$s left as they were', 'nashenski-commerce' ),
			'rowChanging'     => $changing,
			'percentSign'     => '%',
		);
	}

	/**
	 * The scan page; the script fills its table.
	 */
	public static function print_screen() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Only shop managers can open this page.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		self::print_page( self::prices_include_tax() );
	}

	/**
	 * The scan page's markup, also FluentCart's (Fluent_Price_Fix).
	 *
	 * @param bool $gross Whether the shop's prices are entered with tax.
	 */
	public static function print_page( $gross ) {
		$texts    = self::script_texts();
		$headings = array(
			__( 'Product ID', 'nashenski-commerce' ),
			__( 'Product', 'nashenski-commerce' ),
			__( 'Product type', 'nashenski-commerce' ),
			__( 'Item code', 'nashenski-commerce' ),
			__( 'Which price', 'nashenski-commerce' ),
			__( 'Price now', 'nashenski-commerce' ),
			__( 'VAT rate', 'nashenski-commerce' ),
			__( 'Suggested', 'nashenski-commerce' ),
			__( 'Lower', 'nashenski-commerce' ),
			__( 'Higher', 'nashenski-commerce' ),
			__( 'Status', 'nashenski-commerce' ),
			__( 'Tools', 'nashenski-commerce' ),
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Prices that VAT cannot split', 'nashenski-commerce' ); ?></h1>
			<p><?php esc_html_e( 'The scan lists the product prices that need a fix.', 'nashenski-commerce' ); ?> <?php esc_html_e( 'For such a price with VAT, no net price rounded to the cent gives it back once VAT is added.', 'nashenski-commerce' ); ?></p>
			<p><strong><?php esc_html_e( 'Prices in this shop:', 'nashenski-commerce' ); ?></strong> <?php echo esc_html( $gross ? __( 'entered with tax', 'nashenski-commerce' ) : __( 'entered without tax', 'nashenski-commerce' ) ); ?></p>
			<?php if ( ! $gross ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The check matters most when prices are entered with tax.', 'nashenski-commerce' ); ?></p></div>
			<?php endif; ?>
			<p>
				<button type="button" class="button button-primary" id="nashenski-pricefix-start"><?php echo esc_html( $texts['startScan'] ); ?></button>
				<button type="button" class="button button-secondary" id="nashenski-pricefix-all" disabled><?php echo esc_html( $texts['changeAll'] ); ?></button>
			</p>
			<div id="nashenski-pricefix-progress"><div id="nashenski-pricefix-bar"></div></div>
			<p id="nashenski-pricefix-percent">0%</p>
			<p id="nashenski-pricefix-state"><?php echo esc_html( $texts['notStarted'] ); ?></p>
			<p id="nashenski-pricefix-count"></p>
			<p id="nashenski-pricefix-summary"></p>
			<div id="nashenski-pricefix-found">
				<table class="widefat striped" id="nashenski-pricefix-list">
					<thead><tr>
						<?php foreach ( $headings as $heading ) : ?>
							<th><?php echo esc_html( $heading ); ?></th>
						<?php endforeach; ?>
					</tr></thead>
					<tbody></tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX: one page of products, with a row for each impossible price.
	 */
	public static function handle_scan() {
		check_ajax_referer( self::NONCE, 'nonce' );
		self::stop_without_capability();

		$page     = max( 1, absint( wp_unslash( $_POST['page'] ?? 1 ) ) );
		$per_page = min( 250, max( 1, absint( wp_unslash( $_POST['per_page'] ?? 100 ) ) ) );
		$query    = new \WP_Query(
			array(
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'DESC',
				'paged'                  => $page,
				'posts_per_page'         => $per_page,
				'no_found_rows'          => false,
				'post_status'            => array( 'publish', 'private', 'draft', 'pending' ),
				'post_type'              => array( 'product', 'product_variation' ),
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
			)
		);
		$rows     = array();

		foreach ( $query->posts as $id ) {
			$product = wc_get_product( $id );

			if ( $product ) {
				array_push( $rows, ...self::rows( $product ) );
			}
		}

		$pages = (int) $query->max_num_pages;

		wp_send_json_success(
			array(
				'page'          => $page,
				'page_total'    => $pages,
				'batch_checked' => count( $query->posts ),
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

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Only shop managers can do this.', 'nashenski-commerce' ) ), 403 );
		}

		$id     = absint( wp_unslash( $_POST['product_id'] ?? 0 ) );
		$key    = sanitize_key( wp_unslash( $_POST['price_key'] ?? '' ) );
		$target = wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['wanted_price'] ?? '' ) ), 2 );

		if ( ! $id || ! in_array( $key, array( 'regular_price', 'sale_price' ), true ) || '' === $target ) {
			self::fail( __( 'The request is incomplete.', 'nashenski-commerce' ), 400 );
		}

		$product = wc_get_product( $id );

		if ( ! $product ) {
			self::fail( __( 'This product no longer exists.', 'nashenski-commerce' ), 404 );
		}

		$row = self::row( $product, $key );

		if ( ! $row ) {
			self::fail( __( 'This price no longer needs a fix.', 'nashenski-commerce' ), 400 );
		}

		$target = self::cents( (float) $target );

		if ( $row['best_raw'] !== $target ) {
			self::fail( __( 'The suggested price has changed. Scan again.', 'nashenski-commerce' ), 400 );
		}

		if ( 'sale_price' === $key ) {
			$product->set_sale_price( $target );
		} else {
			$product->set_regular_price( $target );
		}

		$note = self::keep_sale_below_regular( $product );
		$product->save();

		wp_send_json_success(
			array(
				'message'              => __( 'Price changed.', 'nashenski-commerce' ),
				'product_id'           => $product->get_id(),
				'price_key'            => $key,
				'target_price_raw'     => $target,
				'target_price_display' => self::shown( $target ),
				'change_note'          => $note,
				'new_regular_price'    => self::shown( $product->get_regular_price() ),
				'new_sale_price'       => self::shown( $product->get_sale_price() ),
				'rows_now'             => self::rows( $product ),
			)
		);
	}

	/**
	 * A sale price no longer below the regular one becomes the highest possible price below it, or
	 * goes when there is none or the product's rate is not one rate.
	 *
	 * @param \WC_Product $product Product, not saved yet.
	 * @return string What changed, or ''.
	 */
	private static function keep_sale_below_regular( $product ) {
		$regular = $product->get_regular_price();
		$sale    = $product->get_sale_price();

		if ( '' === (string) $regular || '' === (string) $sale || (float) wc_format_decimal( $sale, 2 ) < (float) wc_format_decimal( $regular, 2 ) ) {
			return '';
		}

		$rate  = self::product_rate( $product );
		$below = null === $rate ? '' : self::highest_below( (float) wc_format_decimal( $regular, 2 ), $rate );

		$product->set_sale_price( $below );

		if ( '' === $below ) {
			return __( 'The sale price was not below the normal price, so it was removed.', 'nashenski-commerce' );
		}

		/* translators: %s: the new sale price */
		return sprintf( __( 'The sale price is now %s, so it stays under the normal price.', 'nashenski-commerce' ), self::shown( $below ) );
	}

	/**
	 * The rows of a product's impossible prices: regular, then sale.
	 *
	 * @param \WC_Product $product Product.
	 * @return array[]
	 */
	private static function rows( $product ) {
		return array_values( array_filter( array( self::row( $product, 'regular_price' ), self::row( $product, 'sale_price' ) ) ) );
	}

	/**
	 * The row of one price, or null when it is empty, possible, or its product has several rates.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $key     regular_price or sale_price.
	 * @return array|null
	 */
	private static function row( $product, $key ) {
		$price = 'sale_price' === $key ? $product->get_sale_price() : $product->get_regular_price();
		$rate  = self::prices_include_tax() && wc_tax_enabled() ? self::product_rate( $product ) : self::shop_rate();

		if ( '' === (string) $price || null === $rate ) {
			return null;
		}

		$prices = self::price_fields( (float) wc_format_decimal( $price, 2 ), $rate, array( __CLASS__, 'shown' ) );

		if ( ! $prices ) {
			return null;
		}

		$link = $product->get_id();

		// A variation has no edit screen of its own: its product's screen holds it.
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() ) {
			$link = $product->get_parent_id();
		}

		return array(
			'product_id'  => $product->get_id(),
			'name'        => $product->get_name(),
			'type'        => $product->get_type(),
			'sku'         => $product->get_sku(),
			'price_key'   => $key,
			'which_price' => 'sale_price' === $key ? __( 'Price on sale', 'nashenski-commerce' ) : __( 'Normal price', 'nashenski-commerce' ),
		) + $prices + array( 'product_link' => get_edit_post_link( $link, '' ) );
	}

	/**
	 * The price columns of a row, or null when the price is possible; Fluent_Price_Fix uses them too.
	 *
	 * @param float    $gross Price with VAT.
	 * @param float    $rate  VAT in percent.
	 * @param callable $shown Formats an amount for the screen.
	 * @return array|null
	 */
	public static function price_fields( $gross, $rate, $shown ) {
		if ( self::is_possible( $gross, $rate ) ) {
			return null;
		}

		$near = self::neighbours( $gross, $rate );

		return array(
			'entered_price_raw' => self::cents( $gross ),
			'price_now_text'    => $shown( $gross ),
			'tax_percent_raw'   => self::cents( $rate ),
			'rate_text'         => $shown( $rate ),
			'best_raw'          => $near['nearest'],
			'best_text'         => $shown( $near['nearest'] ),
			'lower_raw'         => $near['down'],
			'lower_text'        => $shown( $near['down'] ),
			'higher_raw'        => $near['up'],
			'higher_text'       => $shown( $near['up'] ),
		);
	}

	/**
	 * Whether a gross price comes out of some net price in whole cents. A negative price never does.
	 *
	 * @param float $gross Price with VAT.
	 * @param float $rate  VAT in percent.
	 * @return bool
	 */
	public static function is_possible( $gross, $rate ) {
		if ( $gross < 0 ) {
			return false;
		}

		if ( $rate <= 0 ) {
			return true;
		}

		$factor = 1 + $rate / 100;
		$last   = (int) ceil( ( $gross / $factor + 1 ) * 100 );

		for ( $cents = max( 0, (int) floor( ( $gross / $factor - 1 ) * 100 ) ); $cents <= $last; $cents++ ) {
			if ( abs( self::gross_of( $cents, $factor ) - $gross ) < 0.00001 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The possible prices closest to a gross price: below or equal (down), above or equal (up) and
	 * the closest of all (on a tie the higher), as 2-decimal strings, '' when there is none.
	 *
	 * @param float $gross Price with VAT.
	 * @param float $rate  VAT in percent.
	 * @return array nearest, down, up.
	 */
	public static function neighbours( $gross, $rate ) {
		$found = array( $gross );

		if ( $rate > 0 ) {
			$factor = 1 + $rate / 100;
			$middle = (int) round( $gross / $factor * 100 );
			$found  = array();

			for ( $cents = max( 0, $middle - self::REACH ); $cents <= $middle + self::REACH; $cents++ ) {
				$candidate                          = self::gross_of( $cents, $factor );
				$found[ self::cents( $candidate ) ] = $candidate;
			}

			sort( $found );
		}

		$down    = null;
		$up      = null;
		$nearest = null;

		foreach ( $found as $candidate ) {
			if ( $candidate <= $gross ) {
				$down = $candidate;
			}

			if ( null === $up && $candidate >= $gross ) {
				$up = $candidate;
			}

			// Ascending order: a later candidate as close as the best one is the higher of a tie.
			if ( null === $nearest || abs( $candidate - $gross ) <= abs( $nearest - $gross ) + 0.00001 ) {
				$nearest = $candidate;
			}
		}

		return array(
			'nearest' => null === $nearest ? '' : self::cents( $nearest ),
			'down'    => null === $down ? '' : self::cents( $down ),
			'up'      => null === $up ? '' : self::cents( $up ),
		);
	}

	/**
	 * The highest possible price strictly below a limit, as a 2-decimal string, or ''.
	 *
	 * @param float $limit Price to stay under.
	 * @param float $rate  VAT in percent.
	 * @return string
	 */
	public static function highest_below( $limit, $rate ) {
		if ( $limit <= 0 ) {
			return '';
		}

		if ( $rate <= 0 ) {
			return $limit - 0.01 < 0 ? '' : self::cents( $limit - 0.01 );
		}

		$factor = 1 + $rate / 100;
		$middle = (int) floor( $limit / $factor * 100 );
		$best   = null;

		for ( $cents = max( 0, $middle - self::REACH ); $cents <= $middle + self::REACH; $cents++ ) {
			$candidate = self::gross_of( $cents, $factor );

			if ( $candidate < $limit && ( null === $best || $candidate > $best ) ) {
				$best = $candidate;
			}
		}

		return null === $best ? '' : self::cents( $best );
	}

	/**
	 * The gross price of a net price in cents, rounded to the cent.
	 *
	 * @param int   $cents  Net price in cents.
	 * @param float $factor 1 plus the rate.
	 * @return float
	 */
	private static function gross_of( $cents, $factor ) {
		return round( ( $cents / 100 ) * $factor, 2 );
	}

	/**
	 * The product's one tax rate in percent: 0 when it is not taxed, null when its tax class has
	 * several different rates.
	 *
	 * @param \WC_Product $product Product.
	 * @return float|null
	 */
	private static function product_rate( $product ) {
		if ( ! wc_tax_enabled() || 'taxable' !== $product->get_tax_status() ) {
			return 0.0;
		}

		$rates = array_unique( array_map( 'floatval', wp_list_pluck( \WC_Tax::get_rates( $product->get_tax_class() ), 'rate' ) ) );

		if ( ! $rates ) {
			return 0.0;
		}

		return 1 === count( $rates ) ? reset( $rates ) : null;
	}

	/**
	 * Percent of the shop's VAT group, 0 when it has none.
	 *
	 * @return float
	 */
	public static function shop_rate() {
		return (float) ( \Nashenski\Core\Lists::vat_groups()[ \Nashenski\Core\Settings::get( 'nra', 'vat_group' ) ] ?? 0 );
	}

	/**
	 * Whether prices are entered with tax.
	 *
	 * @return bool
	 */
	private static function prices_include_tax() {
		return 'yes' === get_option( 'woocommerce_prices_include_tax' );
	}

	/**
	 * An amount as a 2-decimal string with a dot.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function cents( $amount ) {
		return number_format( (float) $amount, 2, '.', '' );
	}

	/**
	 * An amount with the shop's decimal separator and two decimals; '' stays ''.
	 *
	 * @param mixed $amount Amount.
	 * @return string
	 */
	private static function shown( $amount ) {
		return '' === (string) $amount ? '' : wc_format_localized_decimal( wc_format_decimal( $amount, 2 ) );
	}

	/**
	 * Answers 403 to a user who may not manage the shop.
	 */
	private static function stop_without_capability() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			self::fail( __( 'Only shop managers can do this.', 'nashenski-commerce' ), 403 );
		}
	}

	/**
	 * Ends the request with an error message (plain text: the script shows it as text).
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function fail( $message, $status ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}
}
