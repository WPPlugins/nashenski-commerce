<?php
/**
 * What every customer check service provides.
 *
 * @package Nashenski
 */

namespace Nashenski\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * A customer check service (Connectix, NepoStop, nekorekten.com, or one added through the
 * nashenski_checks_services filter). Reports also calls a static
 * check_for_reports_on_checkout( $phone ) that returns the report texts for a phone number.
 */
abstract class Service {
	/**
	 * Service name for the screen, already escaped.
	 *
	 * @var string|null
	 */
	private $title;

	/**
	 * Report texts of an order, asking the service when no answer is saved or $force is set.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $force Ask again even when an answer is saved.
	 * @return array With the key 'reports' (string[]).
	 */
	abstract public static function all_answers( $order, $force = false );

	/**
	 * Report texts of an order from the saved answer only.
	 *
	 * @param \WC_Order $order Order.
	 * @return array With the key 'reports' (string[]).
	 */
	abstract public static function saved_answers( $order );

	/**
	 * Prints the service's part of the Reports box.
	 *
	 * @param \WC_Order $order Order.
	 */
	abstract public function print_answers( $order );

	/**
	 * The service name, escaped for HTML.
	 *
	 * @return string|null
	 */
	public function service_name() {
		return $this->title;
	}

	/**
	 * Keeps the service name, escaped for HTML.
	 *
	 * @param string $name Service name.
	 * @return string The escaped name.
	 */
	public function name_service( $name ) {
		$this->title = esc_html( $name );

		return $this->title;
	}
}
