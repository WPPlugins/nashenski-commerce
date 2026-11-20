<?php
/**
 * BOX NOW's place lists: the lockers a customer can pick and the shop's sender locations.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier\Boxnow;

use Nashenski\Core\Registry;
use Nashenski\Core\Cache_Files;
use Nashenski\Documents\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Lockers, optionally only those with a compartment of a given size, cached in
 * lockers-<live|demo>-<size or all>.json in the BOX NOW folder; and the sender locations
 * (warehouses and lockers the account sends from), kept in the private documents folder because
 * they are the shop's own addresses.
 */
class Places {

	const PATH_LOCKERS = '/api/v1/destinations';
	const PATH_ORIGINS = '/api/v1/origins';
	const PUBLIC_URL   = 'https://locationapi-%s.boxnow.bg/v1/apms_bg-BG.json';

	/**
	 * Transient set for 5 minutes when BOX NOW gave no sender locations.
	 */
	const ORIGINS_FAILED = 'nashenski_boxnow_origins_failed';

	/**
	 * List => API path.
	 */
	private const LISTS = array(
		'lockers' => self::PATH_LOCKERS,
		'origins' => self::PATH_ORIGINS,
	);

	/**
	 * Part => registry id.
	 */
	private const IDS = array(
		'api'     => Registry::BOXNOW_API,
		'lockers' => Registry::BOXNOW_LOCKER_LIST,
		'origins' => Registry::BOXNOW_ORIGIN_LIST,
	);

	/**
	 * The registry; the BOX NOW client is taken from it when first needed (making it can log in).
	 *
	 * @var \Nashenski\Core\Registry
	 */
	private $services;

	/**
	 * Locker lists of this request by size.
	 *
	 * @var array
	 */
	private $lockers = array();

	/**
	 * Sender locations of this request; empty until loaded.
	 *
	 * @var array|null
	 */
	private $origin_rows;

	/**
	 * Keeps the registry.
	 *
	 * @param \Nashenski\Core\Registry $services Services.
	 */
	public function __construct( $services ) {
		$this->services = $services;
	}

	/**
	 * The BOX NOW module's read of the service registry: the service that answers for a part
	 * (this class, or the API client for 'api').
	 *
	 * @param string $part     Key of IDS.
	 * @param mixed  $services Registry to read; the plugin's when null.
	 * @return object|null Null when the registry has no such service.
	 */
	public static function of( $part, $services = null ) {
		$services = $services ?? nashenski()->services();
		$id       = self::IDS[ $part ];

		return $services->has( $id ) ? $services->get( $id ) : null;
	}

	/**
	 * Asks BOX NOW for a list.
	 *
	 * @param string $name  Key of LISTS.
	 * @param array  $query Query.
	 * @return array|null The rows, none when BOX NOW answered without rows, null when nothing was asked (no login).
	 */
	private function download( $name, $query = array() ) {
		$reply = self::of( 'api', $this->services )->send_request( self::LISTS[ $name ], $query, 'GET' );
		if ( null === $reply ) {
			return null;
		}

		return ! empty( $reply['data'] ) && is_array( $reply['data'] ) ? $reply['data'] : array();
	}

	/**
	 * A saved non-empty list, or null.
	 *
	 * @param string $file Path.
	 * @return array|null
	 */
	private static function saved( $file ) {
		$list = json_decode( (string) Cache_Files::fetch_file( $file ), true );

		return ! empty( $list ) && is_array( $list ) ? $list : null;
	}

	/**
	 * The lockers that take a compartment of $size, or every locker for an empty size; null when there are none.
	 *
	 * @param mixed $size Size code (1, 2, 3), or empty for every locker.
	 * @return array|null
	 */
	public function locker_list( $size = '' ) {
		$size = $size ? $size : 'all';
		if ( empty( $this->lockers[ $size ] ) ) {
			$this->lockers[ $size ] = $this->fetch_lockers( $size );
		}

		return $this->lockers[ $size ];
	}

	/**
	 * The saved list, else the API (sizes only: the public list has none), else the public list. A list
	 * from the public source is saved as the full list only, so a sized request asks the API again next
	 * time. When nothing comes, no request is made for 5 minutes.
	 *
	 * @param mixed $size Size code or "all".
	 * @return array|null
	 */
	protected function fetch_lockers( $size ) {
		$file = $this->locker_file( $size );
		$list = self::saved( $file );
		if ( $list ) {
			return $list;
		}
		$failed = 'nashenski_boxnow_dest_failed_' . md5( $file );
		if ( get_transient( $failed ) ) {
			return 'all' === $size ? null : ( self::saved( $this->locker_file( 'all' ) ) ? self::saved( $this->locker_file( 'all' ) ) : null );
		}

		if ( 'all' !== $size ) {
			$list = $this->download( 'lockers', array( 'requiredSize' => $size ) );
			if ( $list ) {
				self::save_lockers( $file, $list );
				return $list;
			}
			// Asked and got nothing (null means no login, so nothing was asked): wait 5 minutes before asking again.
			if ( null !== $list ) {
				set_transient( $failed, 1, 5 * MINUTE_IN_SECONDS );
			}
			// Not connected or no answer: the customer still sees every locker.
			$file = $this->locker_file( 'all' );
			$list = self::saved( $file );
			if ( $list ) {
				return $list;
			}
		}

		$list = $this->public_list();
		if ( $list ) {
			self::save_lockers( $file, $list );
			return $list;
		}
		set_transient( $failed, 1, 5 * MINUTE_IN_SECONDS );

		return null;
	}

	/**
	 * BOX NOW's public locker list (no login), or null.
	 *
	 * @return array|null
	 */
	private function public_list() {
		$response = wp_remote_get( sprintf( self::PUBLIC_URL, $this->live() ? 'production' : 'stage' ), array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return ! empty( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : null;
	}

	/**
	 * Whether the client uses the live system.
	 *
	 * @return bool
	 */
	private function live() {
		return 'live' === self::of( 'api', $this->services )->mode();
	}

	/**
	 * Cache file of the lockers of a size.
	 *
	 * @param mixed $size Size code or "all".
	 * @return string
	 */
	private function locker_file( $size ) {
		$client = self::of( 'api', $this->services );

		return $client::cache_folder() . 'lockers-' . ( $this->live() ? 'live' : 'demo' ) . '-' . $size . '.json';
	}

	/**
	 * Saves a locker list, making the folder when needed.
	 *
	 * @param string $file    Path.
	 * @param array  $lockers Lockers.
	 */
	private static function save_lockers( $file, $lockers ) {
		wp_mkdir_p( dirname( $file ) );
		Cache_Files::write( $file, wp_json_encode( $lockers ) );
	}

	/**
	 * Every sender location, or null.
	 *
	 * @return array|null
	 */
	public function origins() {
		if ( empty( $this->origin_rows ) ) {
			$this->origin_rows = self::saved( self::origin_file() ) ?? $this->fetch_origins();
		}

		return $this->origin_rows;
	}

	/**
	 * Settings choices "originID-<id>" with the location type and "Name (<line 2 without spaces> <line 1>)".
	 * The locations then leave memory.
	 *
	 * @return array
	 */
	public function origin_choices() {
		$choices = array();
		foreach ( (array) $this->origins() as $place ) {
			$id             = 'originID-' . ( $place['id'] ?? '' );
			$line_two       = empty( $place['addressLine2'] ) ? '' : str_replace( ' ', '', $place['addressLine2'] );
			$choices[ $id ] = array(
				'id'    => $id,
				'type'  => $place['type'] ?? '',
				'label' => sprintf( '%s (%s %s)', $place['name'] ?? '', $line_two, $place['addressLine1'] ?? '' ),
			);
		}
		$this->origin_rows = null;

		return $choices;
	}

	/**
	 * Deletes the saved sender locations and forgets a failed load, so a fixed login shows them at once.
	 */
	public static function clear_origins() {
		$file = self::origin_file();
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		delete_transient( self::ORIGINS_FAILED );
	}

	/**
	 * BOX NOW's sender locations, saved for later. No request for 5 minutes after one that gave none.
	 *
	 * @return array|null
	 */
	protected function fetch_origins() {
		if ( get_transient( self::ORIGINS_FAILED ) ) {
			return null;
		}

		$rows = $this->download( 'origins' );
		if ( ! $rows ) {
			set_transient( self::ORIGINS_FAILED, 1, 5 * MINUTE_IN_SECONDS );
			return null;
		}
		Cache_Files::write( self::origin_file(), wp_json_encode( $rows ) );

		return $rows;
	}

	/**
	 * Path of the saved sender locations.
	 *
	 * @return string
	 */
	private static function origin_file() {
		return Storage::path() . '/origin-list.json';
	}
}
