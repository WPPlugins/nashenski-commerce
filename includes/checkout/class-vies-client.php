<?php
/**
 * VIES over its REST API.
 *
 * @package Nashenski
 */

namespace Nashenski\Checkout;

use Ddeboer\Vatin\Exception\InvalidInputException;
use Ddeboer\Vatin\Exception\MaxConcurrentRequestsException;
use Ddeboer\Vatin\Exception\MaxConcurrentStateRequestsException;
use Ddeboer\Vatin\Exception\ServiceUnavailableException;
use Ddeboer\Vatin\Exception\ServiceUnreachableException;
use Ddeboer\Vatin\Exception\StateServiceUnavailableException;
use Ddeboer\Vatin\Exception\TimeoutException;
use Ddeboer\Vatin\Exception\ViesException;
use Ddeboer\Vatin\Vies\ClientInterface;
use Ddeboer\Vatin\Vies\Response\CheckVatResponse;

defined( 'ABSPATH' ) || exit;

/**
 * The VIES client of the VAT number check: the EU REST API through the WordPress HTTP API, with a
 * 10-second time limit, in place of the library's SOAP client. Errors are the library's exceptions.
 */
class Vies_Client implements ClientInterface {
	/**
	 * The VIES REST endpoint.
	 */
	const URL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';

	/**
	 * VIES error codes and the library's exception for each (as its SOAP client maps them).
	 */
	const ERRORS = array(
		'INVALID_INPUT'                  => InvalidInputException::class,
		'GLOBAL_MAX_CONCURRENT_REQ'      => MaxConcurrentRequestsException::class,
		'GLOBAL_MAX_CONCURRENT_REQ_TIME' => MaxConcurrentRequestsException::class,
		'MS_MAX_CONCURRENT_REQ'          => MaxConcurrentStateRequestsException::class,
		'MS_MAX_CONCURRENT_REQ_TIME'     => MaxConcurrentStateRequestsException::class,
		'SERVICE_UNAVAILABLE'            => ServiceUnavailableException::class,
		'MS_UNAVAILABLE'                 => StateServiceUnavailableException::class,
		'TIMEOUT'                        => TimeoutException::class,
	);

	/**
	 * Asks VIES whether the number exists.
	 *
	 * @param string $country_code VIES country prefix (EL for Greece).
	 * @param string $vat_number   Number without the prefix.
	 * @return CheckVatResponse
	 * @throws ViesException|ServiceUnreachableException When VIES does not give an answer.
	 */
	public function checkVat( string $country_code, string $vat_number ): CheckVatResponse { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- the library's interface.
		$reply = wp_remote_post(
			self::URL,
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'countryCode' => $country_code,
						'vatNumber'   => $vat_number,
					)
				),
			)
		);
		if ( is_wp_error( $reply ) ) {
			// A time-out or a refused connection: VIES did not answer.
			throw new ServiceUnreachableException();
		}

		$code  = (int) wp_remote_retrieve_response_code( $reply );
		$ok    = $code >= 200 && $code < 300;
		$body  = json_decode( wp_remote_retrieve_body( $reply ), true );
		$error = $body['errorWrappers'][0]['error'] ?? null;
		// VIES sends its error codes with 200 too; a server error without a known code, or a page that is not
		// VIES's JSON (maintenance, a proxy), is an outage. Only a JSON reply VIES did not explain is refused.
		if ( null !== $error || ! $ok || ! isset( $body['valid'] ) ) {
			$fault = is_string( $error ) && isset( self::ERRORS[ $error ] ) ? self::ERRORS[ $error ] : ( $ok && is_array( $body ) ? ViesException::class : ServiceUnreachableException::class );
			throw new $fault();
		}

		// The plugin reads only "valid": name and address are kept when they are text.
		$name    = is_string( $body['name'] ?? null ) ? $body['name'] : null;
		$address = is_string( $body['address'] ?? null ) ? $body['address'] : null;
		return new CheckVatResponse( $country_code, $vat_number, new \DateTimeImmutable(), true === $body['valid'], $name, $address );
	}
}
