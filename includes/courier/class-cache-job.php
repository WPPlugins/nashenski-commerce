<?php
/**
 * Weekly clean-up of one courier's cache folder.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * One object per courier turned on. It schedules a weekly WP-Cron event (from wp-admin) that
 * empties the courier's cache folder. The four couriers share the cron hook; each event carries
 * its courier slug as the argument.
 */
class Cache_Job {

	const HOOK = 'nashenski_job_places_cache';

	/**
	 * Courier => arguments for its client's empty_cache(): true keeps the files on the client's
	 * skip list (the towns of Bulgaria). The BOX NOW client has no skip list.
	 */
	private const CLEAR_ARGS = array(
		'econt'  => array( true ),
		'speedy' => array( true ),
		'boxnow' => array(),
		'pigeon' => array( true ),
	);

	/**
	 * Courier slug.
	 *
	 * @var string
	 */
	private $courier;

	/**
	 * Listens for wp-admin requests and for the cron event.
	 *
	 * @param string $courier Courier slug, a key of CLEAR_ARGS.
	 */
	public function __construct( $courier ) {
		$this->courier = $courier;

		add_action( 'admin_init', array( $this, 'job_interval' ) );
		add_action( self::HOOK, array( $this, 'empty_cache' ) );
	}

	/**
	 * Schedules the weekly event unless it is already scheduled.
	 */
	public function job_interval() {
		if ( false === wp_next_scheduled( self::HOOK, array( $this->courier ) ) ) {
			wp_schedule_event( time(), 'weekly', self::HOOK, array( $this->courier ) );
		}
	}

	/**
	 * Empties the cache folder through the courier client, on this courier's event only.
	 *
	 * @param string $courier Courier slug of the event.
	 */
	public function empty_cache( $courier = '' ) {
		if ( $this->courier !== $courier ) {
			return;
		}

		$client = nashenski()->services()->get( $this->courier . '.api' );
		$client::empty_cache( ...self::CLEAR_ARGS[ $this->courier ] );
	}
}
