<?php
/**
 * Amounts in Bulgarian words, for the "Словом" line of the documents.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

defined( 'ABSPATH' ) || exit;

/**
 * Says a number or an amount in Bulgarian words (0 to 999 999 999).
 */
class Amount_Words {
	/**
	 * Unit names and grammatical genders per currency (euro: the Euro Introduction Act).
	 */
	const UNITS = array(
		'EUR' => array(
			'one'         => 'евро',
			'many'        => 'евро',
			'gender'      => 'n',
			'cent_one'    => 'евроцент',
			'cent_many'   => 'евроцента',
			'cent_gender' => 'm',
		),
		'BGN' => array(
			'one'         => 'лев',
			'many'        => 'лева',
			'gender'      => 'm',
			'cent_one'    => 'стотинка',
			'cent_many'   => 'стотинки',
			'cent_gender' => 'f',
		),
	);

	/**
	 * 0 to 19; the forms of 1 and 2 follow the gender.
	 */
	const SMALL = array( 'нула', '', '', 'три', 'четири', 'пет', 'шест', 'седем', 'осем', 'девет', 'десет', 'единадесет', 'дванадесет', 'тринадесет', 'четиринадесет', 'петнадесет', 'шестнадесет', 'седемнадесет', 'осемнадесет', 'деветнадесет' );

	/**
	 * 1 and 2 by gender.
	 */
	const ONE_TWO = array(
		'm' => array( '', 'един', 'два' ),
		'f' => array( '', 'една', 'две' ),
		'n' => array( '', 'едно', 'две' ),
	);

	/**
	 * Whole tens, 20 to 90, by their first digit.
	 */
	const TENS = array( '', '', 'двадесет', 'тридесет', 'четиридесет', 'петдесет', 'шестдесет', 'седемдесет', 'осемдесет', 'деветдесет' );

	/**
	 * Whole hundreds, 100 to 900, by their first digit.
	 */
	const HUNDREDS = array( '', 'сто', 'двеста', 'триста', 'четиристотин', 'петстотин', 'шестстотин', 'седемстотин', 'осемстотин', 'деветстотин' );

	/**
	 * Whether the currency has its names here (EUR and BGN, exact codes).
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function supports( $currency ) {
		return isset( self::UNITS[ $currency ] );
	}

	/**
	 * A whole number in words. The gender ('m', 'f' or 'n') only changes 1 and 2 at the end.
	 *
	 * @param int    $number Number, 0 to 999 999 999.
	 * @param string $gender Gender of what is counted.
	 * @return string
	 */
	public static function in_words( $number, $gender = 'm' ) {
		$number = (int) $number;

		if ( 0 === $number ) {
			return self::SMALL[0];
		}

		$millions  = intdiv( $number, 1000000 );
		$thousands = intdiv( $number % 1000000, 1000 );
		$units     = $number % 1000;
		$words     = '';

		if ( $millions ) {
			$words = 1 === $millions ? 'един милион' : self::hundreds( $millions, 'm' ) . ' милиона';
		}

		if ( $thousands ) {
			$part  = 1 === $thousands ? 'хиляда' : self::hundreds( $thousands, 'f' ) . ' хиляди';
			$words = self::append( $words, $part, $number % 1000000 );
		}

		if ( $units ) {
			$words = self::append( $words, self::hundreds( $units, $gender ), $units );
		}

		return $words;
	}

	/**
	 * An amount with its unit names: "двадесет и две евро и петдесет евроцента". '' for a currency
	 * without names or from one billion up. The sign is dropped; cents are rounded as number_format() does.
	 *
	 * @param mixed  $amount   Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function amount_in_words( $amount, $currency = 'EUR' ) {
		if ( ! self::supports( $currency ) ) {
			return '';
		}

		$unit                  = self::UNITS[ $currency ];
		list( $whole, $cents ) = array_map( 'intval', explode( '.', number_format( abs( (float) $amount ), 2, '.', '' ) ) );

		if ( $whole >= 1000000000 ) {
			return '';
		}

		$words = self::in_words( $whole, $unit['gender'] ) . ' ' . ( 1 === $whole ? $unit['one'] : $unit['many'] );

		if ( $cents ) {
			$words .= ' и ' . self::in_words( $cents, $unit['cent_gender'] ) . ' ' . ( 1 === $cents ? $unit['cent_one'] : $unit['cent_many'] );
		}

		return $words;
	}

	/**
	 * 1 to 999 in words.
	 *
	 * @param int    $number Number.
	 * @param string $gender Gender for a final 1 or 2.
	 * @return string
	 */
	private static function hundreds( $number, $gender ) {
		$rest = $number % 100;
		$head = $number >= 100 ? self::HUNDREDS[ intdiv( $number, 100 ) ] : '';

		if ( ! $rest ) {
			return $head;
		}

		if ( $rest < 20 ) {
			$tail = self::ONE_TWO[ $gender ][ $rest ] ?? self::SMALL[ $rest ];
		} else {
			$tail = self::TENS[ intdiv( $rest, 10 ) ];
			$tail = $rest % 10 ? $tail . ' и ' . ( self::ONE_TWO[ $gender ][ $rest % 10 ] ?? self::SMALL[ $rest % 10 ] ) : $tail;
		}

		return self::append( $head, $tail, $rest );
	}

	/**
	 * Adds the words of the lower part: "и" in between when that part is said as one group.
	 *
	 * @param string $words Words so far ('' for none).
	 * @param string $part  Words of the lower part.
	 * @param int    $value Value of the lower part.
	 * @return string
	 */
	private static function append( $words, $part, $value ) {
		if ( '' === $words ) {
			return $part;
		}

		return $words . ( self::one_group( $value ) ? ' и ' : ' ' ) . $part;
	}

	/**
	 * Whether a value is said as one group: under 20, a whole ten, a whole hundred, or whole
	 * thousands whose count is itself one group.
	 *
	 * @param int $value Value below one million.
	 * @return bool
	 */
	private static function one_group( $value ) {
		if ( $value >= 1000 ) {
			return 0 === $value % 1000 && self::one_group( intdiv( $value, 1000 ) );
		}

		return $value < 20 || ( $value < 100 && 0 === $value % 10 ) || 0 === $value % 100;
	}
}
