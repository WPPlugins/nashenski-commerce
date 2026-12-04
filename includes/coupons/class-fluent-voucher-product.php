<?php
/**
 * The Voucher flag of a FluentCart product (docs/plans/coupons.md, C2).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Request;

defined( 'ABSPATH' ) || exit;

/**
 * "This product sells vouchers", on the product itself, as WooCommerce's product box does (Woo_Voucher).
 * FluentCart's product editor is its own app with no hook for a field, but the tabs above the product
 * (Edit Product, Upgrade Paths, Integrations) come from the filter fluent_cart/product_admin_items
 * (Helpers/AdminHelper.php, getProductMenu()), on its own screen and on the product's post screen. The
 * "Voucher" tab is one more of them and opens a small page of ours with the one checkbox. The flag is the
 * product's post meta Voucher::META, read by Fluent_Voucher::is_product().
 */
class Fluent_Voucher_Product {

	const SLUG   = 'nashenski-voucher-product';
	const ACTION = 'nashenski_fluent_voucher_product';

	/**
	 * Nonce of the tab's link (viewed() checks it before it reads the product from the address).
	 */
	const VIEW = 'nashenski_fluent_voucher_product_view';

	/**
	 * Hooks in (FluentCart active, the coupon module on).
	 */
	public static function start() {
		add_filter( 'fluent_cart/product_admin_items', array( __CLASS__, 'tab' ), 20, 2 );
		// FluentCart fires it right after its own menu, so the parent item exists.
		add_action( 'fluent_cart/admin_submenu_added', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_head', array( __CLASS__, 'hide_page' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
	}

	/**
	 * Whether the user may change products: FluentCart's own right (an administrator has it).
	 *
	 * @return bool
	 */
	private static function may() {
		return class_exists( '\FluentCart\App\Services\Permission\PermissionManager' ) && \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'products/edit' );
	}

	/**
	 * Filter fluent_cart/product_admin_items: the Voucher tab.
	 *
	 * @param mixed $items   Tabs, slug => label and link.
	 * @param mixed $context product_id and base_url.
	 * @return mixed
	 */
	public static function tab( $items, $context ) {
		$id = is_array( $context ) ? absint( $context['product_id'] ?? 0 ) : 0;

		if ( is_array( $items ) && $id && self::may() ) {
			$items['nashenski_voucher'] = array(
				'label' => __( 'Voucher', 'nashenski-commerce' ),
				'link'  => self::url( $id ),
			);
		}

		return $items;
	}

	/**
	 * Address of the page of a product; the link carries a nonce that viewed() checks.
	 *
	 * @param int $id Product id.
	 * @param int $saved 1 after a save.
	 * @return string
	 */
	public static function url( $id, $saved = 0 ) {
		$url = add_query_arg(
			array(
				'page'              => self::SLUG,
				'nashenski_product' => (int) $id,
				'_nashenski_view'   => wp_create_nonce( self::VIEW ),
			),
			admin_url( 'admin.php' )
		);

		return $saved ? Request::notice_url( add_query_arg( 'nashenski_saved', 1, $url ) ) : $url;
	}

	/**
	 * The page, under the FluentCart menu until hide_page() takes it out of the list (the access check has run).
	 */
	public static function add_page() {
		if ( self::may() ) {
			add_submenu_page( 'fluent-cart', __( 'Voucher', 'nashenski-commerce' ), __( 'Voucher', 'nashenski-commerce' ), current_user_can( 'manage_options' ) ? 'manage_options' : 'fluent_cart_admin', self::SLUG, array( __CLASS__, 'render' ) );
		}
	}

	/**
	 * The page is reached from the product's tab only, so it stays out of the menu.
	 */
	public static function hide_page() {
		remove_submenu_page( 'fluent-cart', self::SLUG );
	}

	/**
	 * The product post of an id, or null when it is no FluentCart product.
	 *
	 * @param int $id Post id.
	 * @return \WP_Post|null
	 */
	private static function product( $id ) {
		$post = $id && class_exists( '\FluentCart\App\CPT\FluentProducts' ) ? get_post( $id ) : null;

		return $post && \FluentCart\App\CPT\FluentProducts::CPT_NAME === $post->post_type ? $post : null;
	}

	/**
	 * The page: one checkbox.
	 */
	public static function render() {
		if ( ! self::may() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), 403 );
		}

		if ( ! isset( $_GET['_nashenski_view'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_view'] ) ), self::VIEW ) ) {
			wp_die( esc_html__( 'Open this page from the Voucher tab of a product.', 'nashenski-commerce' ), 404 );
		}

		$id   = isset( $_GET['nashenski_product'] ) ? absint( wp_unslash( $_GET['nashenski_product'] ) ) : 0;
		$post = self::product( $id );

		if ( ! $post ) {
			wp_die( esc_html__( 'Open this page from the Voucher tab of a product.', 'nashenski-commerce' ), 404 );
		}

		/* translators: %s: product name */
		echo '<div class="wrap"><h1>' . esc_html( sprintf( __( 'Voucher: %s', 'nashenski-commerce' ), $post->post_title ) ) . '</h1>';

		if ( '' !== Request::notice_arg( 'nashenski_saved' ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'nashenski-commerce' ) . '</p></div>';
		}

		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=fluent-cart#/products/' . $id ) ) . '">' . esc_html__( 'Back to the product', 'nashenski-commerce' ) . '</a></p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="nashenski_product" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><label><input type="checkbox" name="nashenski_voucher" value="1"' . checked( Fluent_Voucher::is_product( $id ), true, false ) . '> ' . esc_html__( 'This product sells vouchers', 'nashenski-commerce' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'When an order of this product is paid, each unit makes a voucher code, and the customer gets them in a PDF by email. A voucher is sold without VAT. The customer pays VAT when the voucher is spent.', 'nashenski-commerce' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'nashenski-commerce' ) . '</button></p></form></div>';
	}

	/**
	 * Admin-post: saves the flag of one product and goes back to its page. The product right, then the
	 * nonce; the product must be a FluentCart product.
	 */
	public static function save() {
		if ( ! self::may() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'nashenski-commerce' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$id = isset( $_POST['nashenski_product'] ) ? absint( wp_unslash( $_POST['nashenski_product'] ) ) : 0;

		if ( ! self::product( $id ) ) {
			wp_die( esc_html__( 'Product not found.', 'nashenski-commerce' ), 404 );
		}

		Fluent_Voucher::set_product( $id, isset( $_POST['nashenski_voucher'] ) );

		wp_safe_redirect( self::url( $id, 1 ) );
		exit;
	}
}
