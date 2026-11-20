<?php
/**
 * Bulgarian Cyrillic to Latin and back, for addresses and place names.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Text converters. Cyrillic to Latin follows the Bulgarian Transliteration Act; Latin to Cyrillic
 * reads the spellings shoppers type (sht, zh, ts, ya and so on) back into Cyrillic.
 */
class Transliterator {
	/**
	 * Cyrillic letter => Latin, per the Transliteration Act. Capitals give title case (Ж => Zh).
	 */
	private const LATIN_OF = array(
		'А' => 'A',
		'а' => 'a',
		'Б' => 'B',
		'б' => 'b',
		'В' => 'V',
		'в' => 'v',
		'Г' => 'G',
		'г' => 'g',
		'Д' => 'D',
		'д' => 'd',
		'Е' => 'E',
		'е' => 'e',
		'Ж' => 'Zh',
		'ж' => 'zh',
		'З' => 'Z',
		'з' => 'z',
		'И' => 'I',
		'и' => 'i',
		'Й' => 'Y',
		'й' => 'y',
		'К' => 'K',
		'к' => 'k',
		'Л' => 'L',
		'л' => 'l',
		'М' => 'M',
		'м' => 'm',
		'Н' => 'N',
		'н' => 'n',
		'О' => 'O',
		'о' => 'o',
		'П' => 'P',
		'п' => 'p',
		'Р' => 'R',
		'р' => 'r',
		'С' => 'S',
		'с' => 's',
		'Т' => 'T',
		'т' => 't',
		'У' => 'U',
		'у' => 'u',
		'Ф' => 'F',
		'ф' => 'f',
		'Х' => 'H',
		'х' => 'h',
		'Ц' => 'Ts',
		'ц' => 'ts',
		'Ч' => 'Ch',
		'ч' => 'ch',
		'Ш' => 'Sh',
		'ш' => 'sh',
		'Щ' => 'Sht',
		'щ' => 'sht',
		'Ъ' => 'A',
		'ъ' => 'a',
		'Ь' => 'Y',
		'ь' => 'y',
		'Ю' => 'Yu',
		'ю' => 'yu',
		'Я' => 'Ya',
		'я' => 'ya',
	);

	/**
	 * Latin spelling (lower case) => Cyrillic, longest spellings first in the lookup.
	 */
	private const CYRILLIC_OF = array(
		'sht' => 'щ',
		'zh'  => 'ж',
		'ts'  => 'ц',
		'ch'  => 'ч',
		'sh'  => 'ш',
		'yu'  => 'ю',
		'iu'  => 'ю',
		'ya'  => 'я',
		'ia'  => 'ия',
		'yo'  => 'йо',
		'a'   => 'а',
		'b'   => 'б',
		'c'   => 'ц',
		'd'   => 'д',
		'e'   => 'е',
		'f'   => 'ф',
		'g'   => 'г',
		'h'   => 'х',
		'i'   => 'и',
		'j'   => 'ж',
		'k'   => 'к',
		'l'   => 'л',
		'm'   => 'м',
		'n'   => 'н',
		'o'   => 'о',
		'p'   => 'п',
		'q'   => 'я',
		'r'   => 'р',
		's'   => 'с',
		't'   => 'т',
		'u'   => 'у',
		'v'   => 'в',
		'w'   => 'в',
		'x'   => 'кс',
		'y'   => 'ъ',
		'z'   => 'з',
	);

	/**
	 * Whole words whose usual Latin spelling does not convert letter by letter.
	 */
	private const SPECIAL_WORDS = array(
		'sofia'    => 'софия',
		'bulgaria' => 'българия',
		'tarnovo'  => 'търново',
		'turnovo'  => 'търново',
		'vratsa'   => 'враца',
		'dobrich'  => 'добрич',
	);

	/**
	 * Whether the text has a Cyrillic letter.
	 *
	 * @param mixed $text Text.
	 * @return bool
	 */
	public static function has_cyrillic( $text ) {
		return 1 === preg_match( '/\p{Cyrillic}/u', (string) $text );
	}

	/**
	 * Whether the text has a plain Latin letter (A to Z, no accents).
	 *
	 * @param mixed $text Text.
	 * @return bool
	 */
	public static function has_latin( $text ) {
		return 1 === preg_match( '/[a-z]/i', (string) $text );
	}

	/**
	 * Cyrillic to Latin. Anything that is not a Bulgarian letter stays as typed.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function to_latin( $text ) {
		$text = strtr(
			(string) $text,
			array(
				'България' => 'Bulgaria',
				'БЪЛГАРИЯ' => 'BULGARIA',
			)
		);

		// The Act writes a final "ия" as "ia" (София gives Sofia). Invalid UTF-8 gives ''.
		$text = (string) preg_replace_callback(
			'/ия(?=\P{L}|$)/iu',
			static function ( $found ) {
				return 'И' === mb_substr( $found[0], 0, 1, 'UTF-8' ) ? 'Ia' : 'ia';
			},
			$text
		);

		return strtr( $text, self::LATIN_OF );
	}

	/**
	 * Latin spellings to Cyrillic, word by word (a word is a run of A to Z). Other text stays.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function to_cyrillic( $text ) {
		$special = apply_filters( 'nashenski_transliteration_words', self::SPECIAL_WORDS );

		return (string) preg_replace_callback(
			'/[a-z]+/i',
			static function ( $found ) use ( $special ) {
				return self::cyrillic_word( $found[0], $special );
			},
			(string) $text
		);
	}

	/**
	 * Old name of to_cyrillic(), kept for the courier lookups.
	 *
	 * @param string $word Text.
	 * @return string
	 */
	public static function latin_to_cyrillic( $word ) {
		return self::to_cyrillic( $word );
	}

	/**
	 * One Latin word in Cyrillic, with the letter case of the word.
	 *
	 * @param string $word    Letters A to Z.
	 * @param array  $special Special words, lower case Latin => Cyrillic.
	 * @return string
	 */
	private static function cyrillic_word( $word, $special ) {
		$lower  = strtolower( $word );
		$result = $special[ $lower ] ?? self::spell( $lower );

		if ( strlen( $word ) > 1 && ctype_upper( $word ) ) {
			return mb_strtoupper( $result, 'UTF-8' );
		}

		if ( ctype_upper( $word[0] ) ) {
			return mb_strtoupper( mb_substr( $result, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $result, 1, null, 'UTF-8' );
		}

		return $result;
	}

	/**
	 * Lower-case Latin letters to Cyrillic, taking the longest known spelling at each step.
	 *
	 * @param string $lower Letters a to z.
	 * @return string
	 */
	private static function spell( $lower ) {
		$vowel = static function ( $letter ) {
			return '' !== $letter && false !== strpos( 'aeiou', $letter );
		};
		$out   = '';
		$at    = 0;
		$end   = strlen( $lower );

		while ( $at < $end ) {
			// A "y" between a vowel and a consonant (or the end) is "й": Nikolay, boy.
			if ( 'y' === $lower[ $at ] && $at > 0 && $vowel( $lower[ $at - 1 ] ) && ! $vowel( (string) substr( $lower, $at + 1, 1 ) ) ) {
				$out .= 'й';
				++$at;
				continue;
			}

			for ( $size = 3; $size > 0; $size-- ) {
				$piece = substr( $lower, $at, $size );
				// "ia" is "ия" only at the end of the word (Maria); inside it is two letters (Mariana).
				$inside = 'ia' === $piece && $at + 2 < $end;

				if ( strlen( $piece ) === $size && isset( self::CYRILLIC_OF[ $piece ] ) && ! $inside ) {
					$out .= self::CYRILLIC_OF[ $piece ];
					$at  += $size;
					continue 2;
				}
			}
		}

		return $out;
	}
}
