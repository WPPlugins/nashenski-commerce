<?php
/**
 * Living beside Smart Coupons for WooCommerce, and moving its store credit over (docs/plans/coupons.md).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Settings;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * While Smart Coupons is active the coupon module does not start (both would apply the same rules twice)
 * and one notice says why. Once it is deactivated its store credit coupons and settings can be imported:
 * a Smart Coupons store credit becomes a fixed cart coupon with our store credit box ticked, keeping its
 * balance, allowed emails and expiry.
 */
class Smart_Coupons {

	const ACTION = 'nashenski_import_smart_coupons';

	/**
	 * Hooks in on admin screens when the coupon module is switched on.
	 */
	public function __construct() {
		if ( 'yes' !== Settings::get( 'modules', 'coupons' ) ) {
			return;
		}

		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'import' ) );
	}

	/**
	 * Whether Smart Coupons for WooCommerce is active (its main file defines the constant when it loads).
	 *
	 * @return bool
	 */
	public static function active() {
		return defined( 'WC_SC_PLUGIN_FILE' ) || class_exists( 'WC_Smart_Coupons', false );
	}

	/**
	 * The notice on the Plugins, Coupons and WooCommerce settings screens.
	 */
	public static function notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! current_user_can( Shops::capability() ) || ! $screen || ! in_array( $screen->id, array( 'plugins', 'edit-shop_coupon', 'woocommerce_page_wc-settings' ), true ) ) {
			return;
		}

		if ( self::active() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Extended Coupons are paused while Smart Coupons is active, so the same rules do not run twice. Deactivate Smart Coupons to use them. Its store credit can be imported afterwards.', 'nashenski-commerce' ) . '</p></div>';
			return;
		}

		// A count to show after the redirect (read only with its notice nonce, nothing is changed).
		$count_arg = \Nashenski\Core\Request::notice_arg( 'nashenski_sc_imported' );
		$imported  = '' === $count_arg ? -1 : absint( $count_arg );

		if ( $imported >= 0 ) {
			/* translators: %d: number of coupons */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%d Smart Coupons store credit imported.', '%d Smart Coupons store credits imported.', $imported, 'nashenski-commerce' ), $imported ) ) . '</p></div>';
			return;
		}

		$count = count( self::pending_ids() );

		if ( ! $count ) {
			return;
		}

		echo '<div class="notice notice-info"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		/* translators: %d: number of coupons */
		echo esc_html( sprintf( _n( 'Found %d store credit coupon of Smart Coupons. Import it to keep its balance working with Nashenski Commerce.', 'Found %d store credit coupons of Smart Coupons. Import them to keep their balance working with Nashenski Commerce.', $count, 'nashenski-commerce' ), $count ) );
		echo ' <input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Import', 'nashenski-commerce' ) . '</button></p></form></div>';
	}

	/**
	 * Smart Coupons store credit coupons not imported yet.
	 *
	 * @return int[]
	 */
	public static function pending_ids() {
		return get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'fields'         => 'ids',
				'posts_per_page' => -1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a one-off import.
				'meta_key'       => 'discount_type',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a one-off import.
				'meta_value'     => 'smart_coupon',
			)
		);
	}

	/**
	 * The import button: the coupons, then the settings.
	 */
	public static function import() {
		if ( ! current_user_can( Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ) );
		}
		check_admin_referer( self::ACTION );
		if ( self::active() ) {
			wp_die( esc_html__( 'Deactivate Smart Coupons first.', 'nashenski-commerce' ) );
		}

		$ids = self::pending_ids();

		foreach ( $ids as $id ) {
			foreach ( self::coupon_meta( get_post_meta( $id, 'coupon_amount', true ), get_post_meta( $id, 'wc_sc_original_amount', true ) ) as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			clean_post_cache( $id );
		}

		foreach ( self::settings( Settings::all( 'coupons' ), get_option( 'sc_store_credit_singular_text', '' ), get_option( 'woocommerce_delete_smart_coupon_after_usage', 'no' ) ) as $key => $value ) {
			Settings::set( 'coupons', $key, $value );
		}

		wp_safe_redirect( \Nashenski\Core\Request::notice_url( add_query_arg( 'nashenski_sc_imported', count( $ids ), wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=shop_coupon' ) ) ) );
		exit;
	}

	/**
	 * The meta a Smart Coupons store credit gets. Its balance (coupon_amount), allowed emails and expiry
	 * are core WooCommerce fields and stay as they are; older credits have no original amount saved.
	 *
	 * @param mixed $amount   Balance (coupon_amount).
	 * @param mixed $original Starting amount (wc_sc_original_amount), may be empty.
	 * @return array
	 */
	public static function coupon_meta( $amount, $original ) {
		$original = '' !== (string) $original ? $original : $amount;

		return array(
			'discount_type'      => 'fixed_cart',
			Woo_Credit::FLAG     => 'yes',
			Woo_Credit::ORIGINAL => (string) (float) $original,
		);
	}

	/**
	 * Our coupon settings from the Smart Coupons ones; a label the shop already set is kept.
	 *
	 * @param array  $ours        Our coupon settings now.
	 * @param string $label       Smart Coupons singular store credit label.
	 * @param string $delete_used Smart Coupons "Automatic deletion" (yes or no).
	 * @return array Settings to save.
	 */
	public static function settings( $ours, $label, $delete_used ) {
		$set = array( 'delete_used' => 'yes' === $delete_used ? 'yes' : 'no' );

		if ( '' === trim( (string) ( $ours['label'] ?? '' ) ) && '' !== trim( (string) $label ) ) {
			$set['label'] = trim( (string) $label );
		}

		return $set;
	}
}
