<?php
/**
 * Text helpers: phone numbers and label texts for the couriers, street and town names for the
 * pickers, shopper texts for e-mails, and the plugin's texts in another language.
 *
 * @package Nashenski
 */

namespace Nashenski\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Text cleaning and formatting.
 */
class Text {

	/**
	 * Street prefixes, tried in this order (Cyrillic, then Latin); only the first that matches goes.
	 */
	const STREET_PREFIXES = array( 'ул.', 'ул ', 'бул.', 'бул ', 'пл.', 'пл ', 'пр.', 'пр ', 'кв.', 'кв ', 'ж.к.', 'ж.к', 'жк.', 'жк', 'ul.', 'ul ', 'bul.', 'bul ', 'pl.', 'pl ', 'pr.', 'pr ', 'kv.', 'kv ', 'zh.k.', 'zh.k', 'zhk.', 'zhk', 'j.k.', 'j.k', 'jk.', 'jk' );

	/**
	 * Words for a kind of settlement that may stand before a town name: Bulgarian, transliterated,
	 * Romanian, Greek (with and without accents, then transliterated) and English. Regex parts.
	 */
	const TOWN_WORDS = array( 'гр', 'град', 'с', 'село', 'к\s*\.?\s*к', 'курортен\s+комплекс', 'gr', 'grad', 's', 'selo', 'k\s*\.?\s*k', 'kurorten\s+kompleks', 'or', 'oraș', 'orașul', 'oraş', 'oraşul', 'oras', 'orasul', 'mun', 'municipiu', 'municipiul', 'com', 'comună', 'comuna', 'sat', 'satul', 'loc', 'localitate', 'localitatea', 'stațiune', 'stațiunea', 'staţiune', 'staţiunea', 'statiune', 'statiunea', 'πόλη', 'πόλις', 'πολη', 'πολις', 'χωριό', 'χωριο', 'κωμόπολη', 'κωμοπολη', 'δήμος', 'δημος', 'κοινότητα', 'κοινοτητα', 'οικισμός', 'οικισμος', 'θέρετρο', 'θερετρο', 'poli', 'polis', 'chorio', 'xhorio', 'komopoli', 'dimos', 'koinotita', 'oikismos', 'theretro', 'city', 'town', 'village', 'municipality', 'community', 'settlement', 'resort' );

	/**
	 * Short Bulgarian words that stay lower case inside a title.
	 */
	const SMALL_WORDS = array( 'и', 'или', 'а', 'но', 'че', 'в', 'във', 'с', 'със', 'у', 'към', 'на', 'за', 'от', 'до', 'по', 'под', 'над', 'пред', 'при', 'през', 'без', 'след', 'преди', 'между', 'сред', 'чрез' );

	/**
	 * Tags the plugin's own forms use, and the attributes each may carry.
	 */
	const FORM_TAGS = array( 'form', 'input', 'select', 'option', 'optgroup', 'textarea', 'button', 'label', 'fieldset', 'legend', 'template' );

	/**
	 * Attributes allowed on the form tags (no event attributes).
	 */
	const FORM_ATTRIBUTES = array( 'class', 'id', 'style', 'title', 'data-*', 'role', 'aria-label', 'aria-describedby', 'aria-expanded', 'aria-hidden', 'aria-controls', 'aria-live', 'name', 'value', 'type', 'for', 'disabled', 'readonly', 'required', 'checked', 'selected', 'hidden', 'placeholder', 'autocomplete', 'inputmode', 'pattern', 'maxlength', 'min', 'max', 'step', 'rows', 'cols', 'multiple', 'tabindex', 'method', 'action', 'novalidate' );

	/**
	 * A Bulgarian phone number in the ten-digit form 0XXXXXXXXX the couriers take: spaces and "+"
	 * go, a leading 359 becomes 0. Other countries are left as they are.
	 *
	 * @param mixed  $phone   Phone number.
	 * @param string $country Country code.
	 * @return mixed
	 */
	public static function phone( $phone, $country = 'BG' ) {
		if ( 'BG' !== $country ) {
			return $phone;
		}
		$number = str_replace( array( ' ', '+' ), '', (string) $phone );
		if ( 0 === strpos( $number, '359' ) ) {
			$number = str_pad( substr( $number, 3 ), 10, '0', STR_PAD_LEFT );
		}

		return str_pad( $number, 10, '0', STR_PAD_LEFT );
	}

	/**
	 * Text a courier label takes: Cyrillic and Latin letters, digits and spaces, cut to a length.
	 *
	 * @param mixed $text       Text.
	 * @param int   $max_length Most characters.
	 * @return string
	 */
	public static function for_label( $text, $max_length = 200 ) {
		$clean = (string) preg_replace( '/[^\p{Cyrillic}a-zA-Z0-9 ]+/u', '', (string) $text );

		return mb_substr( $clean, 0, $max_length, 'UTF-8' );
	}

	/**
	 * A shopper's text without web addresses, for the e-mails the shop sends. Initials and
	 * abbreviations stay: a domain needs a first part of three or more characters with no letter,
	 * digit or dot before it.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	public static function without_links( $text ) {
		$text = (string) preg_replace( '~(?:https?://|www\.)\S*~iu', '', (string) $text );
		$text = (string) preg_replace( '~(?<![\p{L}\p{N}.])(?:[^\s@]+@)?[a-z0-9-]{3,}(?:\.[a-z0-9-]+)*\.[a-z]{2,24}\b\S*~iu', '', $text );

		return trim( $text );
	}

	/**
	 * A short HTML text as plain text for an e-mail: line breaks kept, links as "text address".
	 *
	 * @param mixed $html HTML.
	 * @return string
	 */
	public static function plain( $html ) {
		$text = (string) preg_replace( '~<br\s*/?>~i', "\n", (string) $html );
		$text = (string) preg_replace( '~<a\s[^>]*?href="([^"]*)"[^>]*>(.*?)</a>~is', '$2 $1', $text );

		return wp_strip_all_tags( $text );
	}

	/**
	 * A street name for the street search: its prefix ("ул.", "бул.", "ж.к." and so on) removed and a
	 * space put after every dot that has none.
	 *
	 * @param mixed $street Street.
	 * @return string
	 */
	public static function bare_street( $street ) {
		$street = (string) $street;
		foreach ( self::STREET_PREFIXES as $prefix ) {
			if ( 0 === mb_stripos( $street, $prefix ) ) {
				$street = ltrim( mb_substr( $street, mb_strlen( $prefix ) ) );
				break;
			}
		}

		return preg_replace( '/\.(?=\S)/u', '. ', $street );
	}

	/**
	 * A town name without the word for its kind ("гр.", "село", "oraș", "city" ...), which must be
	 * followed by a dot, comma, colon or dash, or by white space. Null for text that is not UTF-8.
	 *
	 * @param mixed $town Town.
	 * @return string|null
	 */
	public static function bare_town( $town ) {
		return preg_replace( '/^(?:' . implode( '|', self::TOWN_WORDS ) . ')(?:\s*[.,:-]\s*|\s+)/iu', '', trim( (string) $town ) );
	}

	/**
	 * A name in title case: every word capitalised, also after a dot inside it, except the small
	 * Bulgarian words after the first word. White space runs become one space.
	 *
	 * @param string $text     Text.
	 * @param string $encoding Encoding.
	 * @return string
	 */
	public static function title( string $text, string $encoding = 'UTF-8' ) {
		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $words ) {
			return '';
		}
		foreach ( $words as $i => $word ) {
			$word = mb_strtolower( $word, $encoding );
			if ( 0 === $i || ! in_array( $word, self::SMALL_WORDS, true ) ) {
				$word = preg_replace_callback(
					'/(^|\.)(\p{L})/u',
					function ( $found ) use ( $encoding ) {
						return $found[1] . mb_strtoupper( $found[2], $encoding );
					},
					$word
				);
			}
			$words[ $i ] = $word;
		}

		return implode( ' ', $words );
	}

	/**
	 * The HTML the plugin's screens and forms may print: post HTML plus the form tags.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		return array_merge( wp_kses_allowed_html( 'post' ), array_fill_keys( self::FORM_TAGS, array_fill_keys( self::FORM_ATTRIBUTES, true ) ) );
	}

	/**
	 * Action admin_init: FluentCart's shopper requests (Place Order, cart and checkout updates) go through
	 * admin-ajax, where WordPress answers in the logged-in user's profile language, while the page the
	 * shopper sees is in the site's. Those requests switch to the site's language, so FluentCart's texts
	 * and ours match the page. The request is not read: the switch hangs on the first place of each
	 * shopper action (its own wp_ajax_ hooks, for a guest and for a signed-in user), which only the
	 * requested action runs.
	 */
	public static function shop_ajax_locale() {
		global $wp_filter;

		if ( ! wp_doing_ajax() ) {
			return;
		}

		foreach ( array_keys( (array) $wp_filter ) as $guest ) {
			if ( str_starts_with( (string) $guest, 'wp_ajax_nopriv_fluent_cart' ) ) {
				$signed_in = str_replace( 'wp_ajax_nopriv_', 'wp_ajax_', (string) $guest );
				add_action( $guest, array( self::class, 'site_locale' ), 0 );
				add_action( $signed_in, array( self::class, 'site_locale' ), 0 );
			}
		}
	}

	/**
	 * Action wp_ajax_(nopriv_)fluent_cart_*: the rest of the request runs in the site's language.
	 */
	public static function site_locale() {
		switch_to_locale( get_locale() );
	}

	/**
	 * Runs a callback with the plugin's texts in a language, then puts the language back.
	 *
	 * @param string   $locale   Locale, for example bg_BG.
	 * @param callable $callback Callback.
	 * @return mixed What the callback returns.
	 */
	public static function in_locale( $locale, $callback ) {
		$switched = switch_to_locale( $locale );
		try {
			self::load_bundled( $locale );
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
			self::load_bundled();
		}
	}

	/**
	 * Loads the plugin's texts for the current or a given language: a WordPress.org language pack when
	 * there is one, else the file in /languages. While Bulgarian is loaded, document texts a pack lacks
	 * come from the Bulgarian table (Ordinance N-18 documents are always in Bulgarian).
	 *
	 * With no locale, and on a locale switch, the "Plugin language" setting (modules.language) decides:
	 * auto follows the current language, bg loads Bulgarian, en loads nothing. A locale given by a caller
	 * (in_locale(): documents, customer emails) always wins.
	 *
	 * @param string|null $locale Locale; the current one when empty.
	 */
	public static function load_bundled( $locale = null ) {
		$given = is_string( $locale ) && '' !== $locale;
		// The change_locale hook passes a locale too, but there the setting decides, as with none.
		$language = $given && ! doing_action( 'change_locale' ) ? 'auto' : (string) Settings::get( 'modules', 'language' );
		$locale   = $given ? $locale : determine_locale();
		unload_textdomain( 'nashenski-commerce' );
		remove_filter( 'gettext_nashenski-commerce', 'Nashenski\\Core\\Text::document_bg' );
		if ( 'en' === $language ) {
			// Also when nothing was loaded yet, so WordPress does not load the texts just in time: an unload that a
			// filter overrides still marks the domain as unloaded (the filter is this closure, which goes right after).
			$keep = static function () {
				return true;
			};
			add_filter( 'override_unload_textdomain', $keep );
			unload_textdomain( 'nashenski-commerce' );
			remove_filter( 'override_unload_textdomain', $keep );
			return;
		}
		$key = $locale;
		if ( 'bg' === $language ) {
			// Kept under the language WordPress translates in now: a load under bg_BG would switch every other plugin's texts too.
			$key    = \WP_Translation_Controller::get_instance()->get_locale();
			$locale = 'bg_BG';
		}
		$pack = WP_LANG_DIR . '/plugins/nashenski-commerce-' . $locale;
		$file = file_exists( $pack . '.mo' ) || file_exists( $pack . '.l10n.php' ) ? $pack . '.mo' : dirname( __DIR__, 2 ) . '/languages/nashenski-commerce-' . $locale . '.mo';
		load_textdomain( 'nashenski-commerce', $file, $key );
		if ( 'bg_BG' === $locale ) {
			add_filter( 'gettext_nashenski-commerce', 'Nashenski\\Core\\Text::document_bg', 10, 2 );
		}
	}

	/**
	 * The Bulgarian of a document text that has no translation, from includes/documents/document-texts-bg.php
	 * (read once). Singular texts only: the table has no plural or context entries.
	 *
	 * @param string $translation Translation.
	 * @param string $text        Original text.
	 * @return string|null
	 */
	public static function document_bg( $translation, $text ) {
		static $bulgarian = null;
		if ( $translation !== $text ) {
			return $translation;
		}
		if ( null === $bulgarian ) {
			$bulgarian = array();
			foreach ( (array) include dirname( __DIR__ ) . '/documents/document-texts-bg.php' as $entry ) {
				$bulgarian[ $entry['singular'] ] = isset( $entry['translations'][0] ) ? $entry['translations'][0] : null;
			}
		}

		return array_key_exists( $text, $bulgarian ) ? $bulgarian[ $text ] : $translation;
	}
}
