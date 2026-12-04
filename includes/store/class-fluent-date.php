<?php
/**
 * A FluentCart order date with WC_DateTime's date().
 *
 * @package Nashenski
 */

namespace Nashenski\Store;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart keeps dates in GMT; date( $format ) shows them in the site's time zone, as WC_DateTime does.
 */
class Fluent_Date extends \DateTimeImmutable {

	/**
	 * The date in the site's time zone.
	 *
	 * @param string $format Date format.
	 * @return string
	 */
	public function date( $format ) {
		return (string) wp_date( $format, $this->getTimestamp() );
	}

	/**
	 * The date in the site's time zone and language, as WC_DateTime::date_i18n().
	 *
	 * @param string $format Date format.
	 * @return string
	 */
	public function date_i18n( $format = 'Y-m-d' ) {
		return $this->date( $format );
	}
}
