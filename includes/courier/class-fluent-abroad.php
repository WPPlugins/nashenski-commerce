<?php
/**
 * The courier's own price of a delivery abroad, for the FluentCart carriers.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCart quotes from the address before the shopper picks an office, so a foreign delivery is
 * priced per town: the door of the town, or the town's first office or locker of the kind (the list the
 * picker shows). The courier's calculate call gets the sender of the settings, one parcel of the cart
 * weight and the shop as payer (abroad the sender pays, as on WooCommerce: Econt paymentSenderMethod,
 * Speedy service 202 and SENDER). Prices are the courier's amounts with VAT.
 */
class Fluent_Abroad {
	/** Speedy's Greece: one office list for the whole country (town 0). */
	const SPEEDY_GREECE = '300';

	/**
	 * The price of one delivery type to a foreign address.
	 *
	 * @param string $courier     econt or speedy.
	 * @param string $type        The courier's delivery type: office, automat or address.
	 * @param array  $destination FluentCart's address: country, state, city, postcode, and address_1, name, phone once FluentCart has them.
	 * @param float  $kg          Cart weight.
	 * @return float|null|\WP_Error Price with VAT; null when the town has no such place or is not known;
	 *                              a WP_Error with http_code 0 when the courier cannot be asked, 400 when it refused.
	 */
	public static function price( $courier, $type, $destination, $kg ) {
		$to = array_map( 'strval', array_merge( array_fill_keys( array( 'country', 'state', 'city', 'postcode', 'address_1', 'name', 'phone' ), '' ), array_filter( (array) $destination, 'is_scalar' ) ) );

		if ( '' === trim( $to['city'] ) && '' === trim( $to['postcode'] ) ) {
			return null;
		}

		return 'econt' === $courier ? self::econt( $type, $to, $kg ) : self::speedy( $type, $to, $kg );
	}

	/**
	 * Econt: its calculate of a label with the office code, or the town that Econt finds abroad from the
	 * country, name and post code.
	 *
	 * @param string $type office, automat or address.
	 * @param array  $to   Address.
	 * @param float  $kg   Weight.
	 * @return float|null|\WP_Error
	 */
	private static function econt( $type, $to, $kg ) {
		$person = array(
			'name'   => $to['name'],
			'phones' => array( $to['phone'] ),
		);
		$label  = array(
			'receiverClient'      => $person + array( 'juridicalEntity' => false ),
			'receiverAgent'       => $person,
			'packCount'           => 1,
			'shipmentType'        => 'PACK',
			'weight'              => $kg,
			'packs'               => array( array_fill_keys( array( 'width', 'height', 'length' ), 17 ) + array( 'weight' => $kg ) ),
			'paymentSenderMethod' => Econt\Places::of( 'account' )->sender_pay_method(),
		);

		if ( 'address' === $type ) {
			// Econt\Api fills the town from the country, name and post code below; Econt refuses an address without
			// text, so the street line once FluentCart passes it, else the town (the price goes by town).
			$label['receiverAddress'] = array(
				'city'  => array(),
				'other' => '' === trim( $to['address_1'] ) ? $to['city'] : $to['address_1'],
			);
		} else {
			$office = self::econt_place( $type, $to );
			if ( null === $office ) {
				return null;
			}
			$label['receiverOfficeCode'] = $office;
		}

		$label = Econt\Waybill::change_sender( $label );
		if ( isset( $label['senderOfficeCode'] ) ) {
			unset( $label['senderAddress'] );
		}

		$reply = Econt\Places::of( 'api' )->send_waybill(
			'calculate',
			array(
				'label' => $label,
				'mode'  => 'calculate',
			),
			array(
				'country_code' => $to['country'],
				'name'         => $to['city'],
				'post_code'    => $to['postcode'],
			)
		);

		// No login, no connection or no JSON: Econt cannot be asked.
		if ( ! is_array( $reply ) || false === ( $reply['success'] ?? null ) ) {
			return self::failed( 0, is_array( $reply ) ? (string) ( $reply['error'] ?? '' ) : '' );
		}
		if ( isset( $reply['label']['senderDueAmount'] ) && is_numeric( $reply['label']['senderDueAmount'] ) ) {
			return (float) $reply['label']['senderDueAmount'];
		}

		return self::failed( 400, is_scalar( $reply['message'] ?? null ) ? (string) $reply['message'] : '' );
	}

	/**
	 * Code of the first office (or automat) of the town in Econt's list.
	 *
	 * @param string $type office or automat.
	 * @param array  $to   Address.
	 * @return string|null
	 */
	private static function econt_place( $type, $to ) {
		$towns = Econt\Places::of( 'towns' );
		$found = $towns->towns_filtered( $to['city'], $towns->regions( $to['country'] )[ $to['state'] ] ?? '', $to['country'], $to['postcode'] );
		$town  = false === ( $found['city_key'] ?? false ) ? null : ( $found['cities'][ $found['city_key'] ]['id'] ?? null );

		if ( null === $town ) {
			return null;
		}

		foreach ( (array) ( Econt\Places::of( 'offices' )->offices( $town, $to['country'] )['offices'] ?? array() ) as $office ) {
			if ( ( 'automat' === $type ) === ! empty( $office['isAPS'] ) && '' !== (string) ( $office['code'] ?? '' ) ) {
				return (string) $office['code'];
			}
		}

		return null;
	}

	/**
	 * Speedy: its calculate with service 202 to the town's door (site id, else the post code) or to the
	 * town's first office or automat.
	 *
	 * @param string $type office, automat or address.
	 * @param array  $to   Address.
	 * @param float  $kg   Weight.
	 * @return float|null|\WP_Error
	 */
	private static function speedy( $type, $to, $kg ) {
		$country = Speedy\Places::of( 'countries' )->country_id( $to['country'] );

		if ( null === $country ) {
			return null;
		}

		$greece = self::SPEEDY_GREECE === (string) $country;
		$found  = $greece ? array() : Speedy\Places::of( 'towns' )->towns_filtered( $to['city'], $to['state'], $country, $to['postcode'] );
		$town   = false === ( $found['city_key'] ?? false ) ? null : ( $found['cities'][ $found['city_key'] ]['id'] ?? null );

		if ( 'address' === $type ) {
			if ( null === $town && '' === trim( $to['postcode'] ) ) {
				return null;
			}
			$recipient = array( 'addressLocation' => array( 'countryId' => $country ) + ( null === $town ? array( 'postCode' => $to['postcode'] ) : array( 'siteId' => $town ) ) );
		} else {
			$office = $greece || null !== $town ? self::speedy_place( $type, $greece ? 0 : $town, $country ) : null;
			if ( null === $office ) {
				return null;
			}
			$recipient = array( 'pickupOfficeId' => $office );
		}

		$body  = Speedy\Waybill::change_sender( array() ) + array(
			'recipient' => array( 'privatePerson' => true ) + $recipient,
			'service'   => array(
				'autoAdjustPickupDate' => true,
				'serviceIds'           => array( '202' ),
			),
			'content'   => array(
				'package' => 'BOX',
				'parcels' => array(
					array(
						'seqNo'  => 1,
						'weight' => round( $kg, 3 ),
					),
				),
			),
			'payment'   => array( 'courierServicePayer' => 'SENDER' ),
		);
		$reply = Speedy\Places::of( 'api' )->send_waybill( 'calculate', $body );

		// No answer, or no login (Speedy's code 1): Speedy cannot be asked.
		if ( ! is_array( $reply ) || 1 === ( $reply['error']['code'] ?? null ) ) {
			return self::failed( 0, '' );
		}

		$error = $reply['calculations'][0]['error'] ?? $reply['error'] ?? null;
		if ( null === $error && isset( $reply['calculations'][0]['price']['total'] ) && is_numeric( $reply['calculations'][0]['price']['total'] ) ) {
			return (float) $reply['calculations'][0]['price']['total'];
		}

		return self::failed( 400, is_array( $error ) ? (string) ( $error['message'] ?? '' ) : (string) $error );
	}

	/**
	 * Id of the first office (or automat, type APT) of a Speedy town.
	 *
	 * @param string     $type    office or automat.
	 * @param int|string $town    Speedy site id (0 for Greece).
	 * @param int|string $country Speedy country id.
	 * @return string|null
	 */
	private static function speedy_place( $type, $town, $country ) {
		foreach ( (array) ( Speedy\Places::of( 'offices' )->offices( $town, $country )['offices'] ?? array() ) as $office ) {
			if ( ( 'automat' === $type ) === ( 'APT' === ( $office['type'] ?? '' ) ) && '' !== (string) ( $office['id'] ?? '' ) ) {
				return (string) $office['id'];
			}
		}

		return null;
	}

	/**
	 * A failed quote as FluentCart's live rates read it: http_code 0 backs off every visitor for a minute,
	 * another code skips only this address for a while.
	 *
	 * @param int    $code    HTTP code.
	 * @param string $message The courier's reason.
	 * @return \WP_Error
	 */
	private static function failed( $code, $message ) {
		return new \WP_Error( 'nashenski_quote_abroad', '' === trim( $message ) ? 'The courier gave no price.' : trim( $message ), array( 'http_code' => $code ) );
	}
}
