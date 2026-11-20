<?php
/**
 * The handshake with Nashenski Pro: an older Pro gets a notice and none of the plugin's screens.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Pro says its version in NashenskiPro\VERSION when its file loads; this plugin says its API in
 * NASHENSKI_COMMERCE_API (main file). Nothing here runs when Pro is not installed: no upsell.
 */
class Pro_Handshake {

	/**
	 * The oldest Pro that knows this plugin's API (2).
	 */
	const MIN_PRO = '0.10.0';

	/**
	 * Hooks of the plugin's settings tab that Pro adds its screens to.
	 */
	const TAB_HOOKS = array( 'woocommerce_get_sections_nashenski', 'woocommerce_settings_nashenski', 'woocommerce_settings_save_nashenski' );

	/**
	 * Admin-post action and nonce of the notice's Dismiss link.
	 */
	const DISMISS = 'nashenski_pro_notice_dismiss';

	/**
	 * Option: the old Pro version whose notice was dismissed (a different old version shows it again).
	 */
	const DISMISSED = 'nashenski_state_notice_pro';

	/**
	 * Starts the handshake: for an older Pro, the notice and a silent settings tab.
	 */
	public static function start() {
		if ( '' === self::old_pro() ) {
			return;
		}
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
		add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_init', array( __CLASS__, 'silence' ), PHP_INT_MAX );
	}

	/**
	 * The version of an installed Pro older than MIN_PRO; '' when Pro is missing or new enough.
	 *
	 * @return string
	 */
	public static function old_pro() {
		if ( ! defined( 'NashenskiPro\VERSION' ) ) {
			return '';
		}
		$version = (string) constant( 'NashenskiPro\VERSION' );

		return version_compare( $version, self::MIN_PRO, '<' ) ? $version : '';
	}

	/**
	 * Removes what an older Pro hooked to the settings tab.
	 */
	public static function silence() {
		global $wp_filter;
		foreach ( self::TAB_HOOKS as $hook ) {
			foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$owner = is_array( $callback['function'] ) ? $callback['function'][0] : $callback['function'];
					$owner = is_object( $owner ) ? get_class( $owner ) : (string) $owner;
					if ( 0 === strpos( ltrim( $owner, '\\' ), 'NashenskiPro\\' ) ) {
						remove_filter( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * The notice for an older Pro: on the Plugins screen and the plugin's settings tab, until dismissed.
	 */
	public static function show_notice() {
		if ( ! current_user_can( 'activate_plugins' ) || get_option( self::DISMISSED ) === self::old_pro() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! \Nashenski\Settings\Page_Links::is_current() && ! ( $screen && 'plugins' === $screen->id ) ) {
			return;
		}
		/* translators: 1: installed Nashenski Pro version, 2: lowest Nashenski Pro version that works. */
		$text = sprintf( __( 'Nashenski Pro %1$s is paused: this Nashenski Commerce needs Nashenski Pro %2$s or newer. Download the new version from your Nashenski Pro account and upload it in Plugins > Add New Plugin.', 'nashenski-commerce' ), self::old_pro(), self::MIN_PRO );
		echo '<div class="notice notice-warning"><p>' . esc_html( $text ) . ' <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ) . '">' . esc_html__( 'Dismiss', 'nashenski-commerce' ) . '</a></p></div>';
	}

	/**
	 * Dismiss link: hides the notice for this old Pro version.
	 */
	public static function dismiss() {
		check_admin_referer( self::DISMISS );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}
		update_option( self::DISMISSED, self::old_pro(), false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}
}
