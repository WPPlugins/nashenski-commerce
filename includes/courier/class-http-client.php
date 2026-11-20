<?php
/**
 * What the Econt, Speedy, Pigeon and BOX NOW clients share: the system they talk to, their cache folder
 * and the error texts of an Econt style error body.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

use Nashenski\Core\Cache_Files;

defined( 'ABSPATH' ) || exit;

/**
 * The using class names its folder in CACHE_NAME and may list the files the weekly clean-up keeps in
 * a public static $fresh. A class with an environment also gives URL_LIVE, URL_TEST,
 * mode() and use_base_url().
 */
trait Http_Client {
	/**
	 * Points the client at the live system only when the saved environment is exactly "live".
	 * Anything else, also a shop that never saved it, talks to the test system.
	 */
	public function read_base_url() {
		$this->use_base_url( 'live' === $this->mode() ? self::URL_LIVE : self::URL_TEST );
	}

	/**
	 * The texts of an error body with "message" and nested "innerErrors": the outer text first,
	 * then the inner ones depth first. Empty texts are left out.
	 *
	 * @param mixed $error Error body.
	 * @return array
	 */
	public static function record_error( $error ) {
		if ( ! is_array( $error ) ) {
			return array();
		}

		$texts = array();
		if ( isset( $error['message'] ) && ' ' !== $error['message'] ) {
			$texts[] = $error['message'];
		}
		foreach ( (array) ( $error['innerErrors'] ?? array() ) as $inner ) {
			$texts = array_merge( $texts, self::record_error( $inner ) );
		}

		return array_filter( $texts );
	}

	/**
	 * This client's folder in the plugin cache, ending in a directory separator. Not created here.
	 *
	 * @return string
	 */
	public static function cache_folder() {
		return Cache_Files::cache_folder( static::CACHE_NAME );
	}

	/**
	 * Deletes the files of this client's cache folder. With $skip_cached_files the files the class
	 * lists in $fresh stay. A folder that was never made is fine.
	 *
	 * @param bool $skip_cached_files Keep the listed files.
	 */
	public static function empty_cache( $skip_cached_files = false ) {
		$folder = static::cache_folder();
		$disk   = Cache_Files::filesystem();
		$found  = $disk->dirlist( $folder );
		if ( ! is_array( $found ) ) {
			return;
		}

		$keep = $skip_cached_files && isset( static::$fresh ) ? (array) static::$fresh : array();
		foreach ( array_keys( $found ) as $name ) {
			if ( ! in_array( (string) $name, $keep, true ) ) {
				$disk->delete( $folder . $name );
			}
		}
	}
}
