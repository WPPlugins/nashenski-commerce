<?php
/**
 * The plugin's services: the courier and customer-check clients, built on first use.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Service ids and the class behind each. A service is built the first time its id is read and the
 * same object comes back after that, until reset(). Reached through nashenski()->services().
 */
class Registry {

	const ECONT_API          = 'econt.api';
	const ECONT_ACCOUNT      = 'econt.account';
	const ECONT_COUNTRY_LIST = 'econt.countries';
	const ECONT_TOWN_LIST    = 'econt.towns';
	const ECONT_OFFICE_LIST  = 'econt.offices';
	const ECONT_STREET_LIST  = 'econt.streets';
	const ECONT_QUARTER_LIST = 'econt.quarters';

	const SPEEDY_API          = 'speedy.api';
	const SPEEDY_ACCOUNT      = 'speedy.account';
	const SPEEDY_TOWN_LIST    = 'speedy.towns';
	const SPEEDY_OFFICE_LIST  = 'speedy.offices';
	const SPEEDY_STREET_LIST  = 'speedy.streets';
	const SPEEDY_QUARTER_LIST = 'speedy.quarters';
	const SPEEDY_COUNTRY_LIST = 'speedy.countries';

	const BOXNOW_API         = 'boxnow.api';
	const BOXNOW_ORIGIN_LIST = 'boxnow.origins';
	const BOXNOW_LOCKER_LIST = 'boxnow.lockers';

	const CONNECTIX_API = 'checks.connectix';
	const NEPOSTOP_API  = 'checks.nepostop';

	const PIGEON_API         = 'pigeon.api';
	const PIGEON_TOWN_LIST   = 'pigeon.towns';
	const PIGEON_OFFICE_LIST = 'pigeon.offices';
	const PIGEON_LOCKER_LIST = 'pigeon.lockers';
	const PIGEON_STREET_LIST = 'pigeon.streets';

	/**
	 * Service id => class. Each class is built with this registry as its one argument. The list and
	 * account ids of a courier each build that courier's Places.
	 */
	const DEFAULTS = array(
		self::ECONT_API           => \Nashenski\Courier\Econt\Api::class,
		self::ECONT_ACCOUNT       => \Nashenski\Courier\Econt\Places::class,
		self::ECONT_COUNTRY_LIST  => \Nashenski\Courier\Econt\Places::class,
		self::ECONT_TOWN_LIST     => \Nashenski\Courier\Econt\Places::class,
		self::ECONT_OFFICE_LIST   => \Nashenski\Courier\Econt\Places::class,
		self::ECONT_STREET_LIST   => \Nashenski\Courier\Econt\Places::class,
		self::ECONT_QUARTER_LIST  => \Nashenski\Courier\Econt\Places::class,
		self::SPEEDY_API          => \Nashenski\Courier\Speedy\Api::class,
		self::SPEEDY_ACCOUNT      => \Nashenski\Courier\Speedy\Places::class,
		self::SPEEDY_TOWN_LIST    => \Nashenski\Courier\Speedy\Places::class,
		self::SPEEDY_OFFICE_LIST  => \Nashenski\Courier\Speedy\Places::class,
		self::SPEEDY_STREET_LIST  => \Nashenski\Courier\Speedy\Places::class,
		self::SPEEDY_QUARTER_LIST => \Nashenski\Courier\Speedy\Places::class,
		self::SPEEDY_COUNTRY_LIST => \Nashenski\Courier\Speedy\Places::class,
		self::BOXNOW_API          => \Nashenski\Courier\Boxnow\Api::class,
		self::BOXNOW_ORIGIN_LIST  => \Nashenski\Courier\Boxnow\Places::class,
		self::BOXNOW_LOCKER_LIST  => \Nashenski\Courier\Boxnow\Places::class,
		self::CONNECTIX_API       => \Nashenski\Checks\Connectix_Api::class,
		self::NEPOSTOP_API        => \Nashenski\Checks\Nepostop_Api::class,
		self::PIGEON_API          => \Nashenski\Courier\Pigeon\Api::class,
		self::PIGEON_TOWN_LIST    => \Nashenski\Courier\Pigeon\Places::class,
		self::PIGEON_OFFICE_LIST  => \Nashenski\Courier\Pigeon\Places::class,
		self::PIGEON_LOCKER_LIST  => \Nashenski\Courier\Pigeon\Places::class,
		self::PIGEON_STREET_LIST  => \Nashenski\Courier\Pigeon\Places::class,
	);

	/**
	 * Services built so far, by id.
	 *
	 * @var array<string, object>
	 */
	private $built = array();

	/**
	 * Services given through set(): an object, or a callable that gets this registry and returns one.
	 *
	 * @var array<string, mixed>
	 */
	private $given = array();

	/**
	 * The service, built on first use, then shared.
	 *
	 * @param string $id Service id.
	 * @return object
	 * @throws \InvalidArgumentException For an id nobody registered.
	 */
	public function get( string $id ): object {
		if ( ! isset( $this->built[ $id ] ) ) {
			if ( array_key_exists( $id, $this->given ) ) {
				$given              = $this->given[ $id ];
				$this->built[ $id ] = is_callable( $given ) ? $given( $this ) : $given;
			} elseif ( isset( self::DEFAULTS[ $id ] ) ) {
				$class              = self::DEFAULTS[ $id ];
				$this->built[ $id ] = new $class( $this );
			} else {
				throw new \InvalidArgumentException( esc_html( 'Unknown service: ' . $id ) );
			}
		}

		return $this->built[ $id ];
	}

	/**
	 * Whether the id names a service.
	 *
	 * @param string $id Service id.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return array_key_exists( $id, $this->given ) || isset( self::DEFAULTS[ $id ] );
	}

	/**
	 * Puts a service in place of the default one (tests, Nashenski Pro).
	 *
	 * @param string $id      Service id.
	 * @param mixed  $service An object, or a callable that gets this registry and returns one.
	 */
	public function set( string $id, $service ): void {
		$this->given[ $id ] = $service;
		unset( $this->built[ $id ] );
	}

	/**
	 * Forgets built services, all or one, so the next get() builds them again (after settings are saved).
	 *
	 * @param string|null $id Service id; null for every service.
	 */
	public function reset( ?string $id = null ): void {
		if ( null === $id ) {
			$this->built = array();
		} else {
			unset( $this->built[ $id ] );
		}
	}

	/**
	 * Every service id.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		return array_keys( self::DEFAULTS + $this->given );
	}
}
