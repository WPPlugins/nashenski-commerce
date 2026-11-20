<?php
/**
 * Courier Command.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Cli;

defined( 'ABSPATH' ) || exit;

/**
 * The command `wp nashenski courier reload|check`: the two buttons on each courier's settings tab, from the command line.
 */
class Courier_Command {

	/**
	 * Download the courier's offices, cities and profile again.
	 *
	 * Same as "Reload offices and cities" on the courier tab. The data also refreshes itself once a week.
	 *
	 * ## OPTIONS
	 *
	 * <courier>
	 * : econt, speedy, boxnow or pigeon.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nashenski courier reload econt
	 *
	 * @param mixed $args Args.
	 */
	public function reload( $args ) {
		$courier = self::courier( $args[0] );
		$class   = nashenski()->services()->get( $courier . '.api' );

		$class::empty_cache();

		if ( method_exists( $class, 'forget_account' ) ) {
			$class::forget_account();
		}

		\WP_CLI::success( sprintf( '%s offices, cities and profile will be downloaded again the next time they are needed.', ucfirst( $courier ) ) );
	}

	/**
	 * Check the courier login now, the way saving its tab does, and print whether it works.
	 *
	 * ## OPTIONS
	 *
	 * <courier>
	 * : econt, speedy, boxnow or pigeon.
	 *
	 * ## EXAMPLES
	 *
	 *     wp nashenski courier check boxnow
	 *
	 * @param mixed $args Args.
	 */
	public function check( $args ) {
		$courier = self::courier( $args[0] );
		$tab     = \Nashenski\Settings\Screens::part( self::tab_class( $courier ) );

		\Nashenski\Settings\Catalog::saved( array( $tab::AREA ) );

		$connected = method_exists( $tab, 'connected' ) && $tab->connected();

		\WP_CLI::line( sprintf( '%s login: %s', ucfirst( $courier ), $connected ? 'works' : 'does not work (see the courier tab for the reason)' ) );
	}

	/**
	 * Courier.
	 *
	 * @param mixed $name Name.
	 */
	private static function courier( $name ) {
		$name = strtolower( (string) $name );

		if ( ! in_array( $name, \Nashenski\Core\Commerce::COURIERS, true ) ) {
			\WP_CLI::error( 'Use one of: ' . implode( ', ', \Nashenski\Core\Commerce::COURIERS ) . '.' );
		}

		return $name;
	}

	/**
	 * Tab class.
	 *
	 * @param mixed $courier Courier.
	 */
	private static function tab_class( $courier ) {
		$map = array(
			'econt'  => \Nashenski\Settings\Schema\Econt_Schema::class,
			'speedy' => \Nashenski\Settings\Schema\Speedy_Schema::class,
			'boxnow' => \Nashenski\Settings\Schema\Boxnow_Schema::class,
			'pigeon' => \Nashenski\Settings\Schema\Pigeon_Schema::class,
		);

		return $map[ $courier ];
	}
}
