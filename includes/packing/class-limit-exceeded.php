<?php
/**
 * Packing limit error.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Packing;

defined( 'ABSPATH' ) || exit;

/**
 * A cart needs more work, units or parcels than a shipping calculation may use.
 */
class Limit_Exceeded extends \RuntimeException {}
