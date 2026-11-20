<?php
/**
 * Upgrade Command.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Cli;

use Nashenski\Upgrade\Engine;
use Nashenski\Upgrade\Upgrade;

defined( 'ABSPATH' ) || exit;

/**
 * The command `wp nashenski upgrade status|run|verify|rollback|cleanup`: the 16A data update of this
 * site (on a network, run it per site with --url).
 */
class Upgrade_Command {

	/**
	 * Show the state of the data update.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function status( $args, $assoc ) {
		$state = Upgrade::state();
		$out   = array(
			'schema'   => Upgrade::schema(),
			'source'   => $state['source'],
			'phase'    => $state['phase'],
			'batches'  => (int) $state['batches'],
			'verified' => in_array( $state['phase'], array( 'verified', 'cleaned' ), true ),
			'errors'   => $state['errors'],
		);
		if ( 'json' === ( $assoc['format'] ?? '' ) ) {
			\WP_CLI::line( (string) wp_json_encode( $out ) );
			return;
		}
		foreach ( $out as $key => $value ) {
			\WP_CLI::line( $key . ': ' . ( is_array( $value ) ? implode( '; ', $value ) : (string) wp_json_encode( $value ) ) );
		}
	}

	/**
	 * Run the data update here: the sync step if not done, the batches from the saved cursor, then verify.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : nashenski (0.21 data, default) or woo_bg (import from Bulgarisation for WooCommerce).
	 *
	 * [--max-batches=<n>]
	 * : Stop after this many batches; the next run resumes.
	 *
	 * [--batch-size=<n>]
	 * : Orders (or lines, or customers) a batch.
	 * ---
	 * default: 500
	 * ---
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function run( $args, $assoc ) {
		$source = $assoc['source'] ?? null;
		if ( null !== $source && ! isset( Engine::PREFIXES[ $source ] ) ) {
			\WP_CLI::error( 'The source is nashenski or woo_bg.' );
		}
		try {
			$result = Upgrade::run( $source, (int) ( $assoc['max-batches'] ?? 0 ), max( 1, (int) ( $assoc['batch-size'] ?? Engine::BATCH ) ) );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		if ( 'failed' === $result ) {
			foreach ( Upgrade::state()['errors'] as $line ) {
				\WP_CLI::warning( $line );
			}
			\WP_CLI::error( 'The copy could not be verified; the old data is kept.' );
		}
		\WP_CLI::success( 'verified' === $result ? 'Data update verified.' : sprintf( 'Stopped after %d batches; run again to resume.', Upgrade::state()['batches'] ) );
	}

	/**
	 * Check the copy without changing anything. Exit 1 and the failing keys when it does not hold.
	 */
	public function verify() {
		$bad = Engine::verify( Upgrade::state()['source'] );
		foreach ( $bad as $line ) {
			\WP_CLI::line( $line );
		}
		if ( $bad ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( 'Every old key has its new key.' );
	}

	/**
	 * Put the data back under the 0.21 names, before installing 0.21 again. Not possible after the clean-up.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function rollback( $args, $assoc ) {
		\WP_CLI::confirm( 'Put the data back under the 0.21 names?', $assoc );
		try {
			Upgrade::rollback();
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::success( 'Rolled back. Install 0.21 now.' );
	}

	/**
	 * Delete the old data whose new copy exists. Without --now it only schedules it (30 days after the verify).
	 *
	 * ## OPTIONS
	 *
	 * [--now]
	 * : Delete now.
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * @param array $args  Arguments.
	 * @param array $assoc Options.
	 */
	public function cleanup( $args, $assoc ) {
		$now = ! empty( $assoc['now'] );
		if ( 'verified' !== Upgrade::phase() ) {
			\WP_CLI::error( 'The data update is not verified, so the old data stays.' );
		}
		if ( $now ) {
			\WP_CLI::confirm( 'Delete the old data now? A rollback is not possible afterwards.', $assoc );
		}
		try {
			$result = Upgrade::cleanup( $now );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		\WP_CLI::success( 'cleaned' === $result ? 'Old data removed.' : 'Clean-up scheduled.' );
	}
}
