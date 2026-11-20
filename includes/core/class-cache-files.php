<?php
/**
 * File helpers: the courier cache folder and writes a reader never sees half done.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes files through WordPress's direct filesystem class.
 */
class Cache_Files {
	/**
	 * The plugin's cache folder in uploads, or one subfolder of it, ending in a directory separator.
	 * The folder is not created here; writers create it.
	 *
	 * @param string $sub Subfolder, such as a courier name.
	 * @return string
	 */
	public static function cache_folder( $sub = '' ) {
		$uploads = wp_upload_dir( null, false );
		$folder  = trailingslashit( $uploads['basedir'] ) . 'nashenski-data' . DIRECTORY_SEPARATOR;

		return empty( $sub ) ? $folder : $folder . $sub . DIRECTORY_SEPARATOR;
	}

	/**
	 * The direct filesystem, always. WP_Filesystem() is not used: on hosts set to FTP without
	 * details it gives an object with no connection, which ended in a TypeError.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public static function filesystem() {
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			foreach ( array( 'base', 'direct' ) as $part ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-' . $part . '.php';
			}
		}

		return new \WP_Filesystem_Direct( null );
	}

	/**
	 * Writes a file in one step: the data goes to a temporary file next to it, which then takes
	 * its place. If that last step fails, the data is written to the file directly.
	 *
	 * @param string $file Full path; its folder must exist.
	 * @param string $data Contents.
	 * @return bool True when the file holds the data.
	 */
	public static function write( $file, $data ) {
		$fs   = self::filesystem();
		$mode = self::mode_for( dirname( $file ) );
		$temp = $file . '.' . wp_generate_password( 8, false ) . '.tmp';

		if ( ! $fs->put_contents( $temp, $data, $mode ) ) {
			$fs->delete( $temp );
			return false;
		}

		if ( self::replace( $fs, $temp, $file ) ) {
			return true;
		}

		$fs->delete( $temp );

		return $fs->put_contents( $file, $data, $mode );
	}

	/**
	 * Moves a file; a file already at the target stays and the move fails.
	 *
	 * @param string $from Full path.
	 * @param string $to   Full path.
	 * @return bool
	 */
	public static function move( $from, $to ) {
		return self::filesystem()->move( $from, $to );
	}

	/**
	 * The contents of a file: '' when it does not exist, false when it cannot be read.
	 *
	 * @param string $file Full path.
	 * @return string|false
	 */
	public static function fetch_file( $file ) {
		if ( ! file_exists( $file ) ) {
			return '';
		}

		return self::filesystem()->get_contents( $file );
	}

	/**
	 * Puts the temporary file in place of the target.
	 *
	 * @param \WP_Filesystem_Direct $fs     Filesystem.
	 * @param string                $temp   Temporary file.
	 * @param string                $target Target.
	 * @return bool
	 */
	private static function replace( $fs, $temp, $target ) {
		// Windows cannot rename onto an existing file: the filesystem class removes the target first,
		// so a reader may briefly find no file, never half of one.
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return $fs->move( $temp, $target, true );
		}

		return rename( $temp, $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- one atomic step on POSIX, which the filesystem class does not offer; a failure is handled by the caller.
	}

	/**
	 * File mode for a new file: FS_CHMOD_FILE when the site sets it, else the read and write bits of
	 * the folder, else owner only. Always a mode: the constant is only defined once WP_Filesystem() ran.
	 *
	 * @param string $folder Folder of the file.
	 * @return int
	 */
	private static function mode_for( $folder ) {
		if ( defined( 'FS_CHMOD_FILE' ) ) {
			return FS_CHMOD_FILE;
		}

		$bits = is_dir( $folder ) ? fileperms( $folder ) & 0666 : 0;

		return $bits ? $bits : 0600;
	}
}
