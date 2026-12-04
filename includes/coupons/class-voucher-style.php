<?php
/**
 * How the PDF voucher looks (docs/plans/coupons.md, C2).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Settings;
use Nashenski\Documents\Document;
use Nashenski\Documents\Pdf_Style;
use Nashenski\Upgrade\Upgrade;

defined( 'ABSPATH' ) || exit;

/**
 * The look of the voucher PDF, from the "Voucher design" box of the Extended Coupons settings (nashenski_coupons,
 * keys voucher_pdf_*). It has its own values and reads nothing of Documents > PDF appearance, so changing the
 * invoices never changes a voucher and the other way round (the one exception is adopt_invoice_look(), a single copy
 * of the invoices' logo and colours when a shop updates). It reuses what is shared and does not depend on a
 * setting: the colour, date and logo box lists and the logo copy of the document classes, and the TokenForge palette,
 * which only fills in the colours that were never set here.
 */
class Voucher_Style {

	/**
	 * Settings area of the voucher design.
	 */
	const AREA = 'coupons';

	/**
	 * The settings key of a style value.
	 *
	 * @param string $name Style value name, for example accent_color.
	 * @return string
	 */
	public static function area_key( $name ) {
		return 'voucher_pdf_' . $name;
	}

	/**
	 * Built-in style values: the look a shop gets before it sets anything.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'title_color'  => '#1d2327',
			'accent_color' => '#2271b1',
			'text_color'   => '#2c3338',
			'font'         => 'dejavu sans',
			'font_size'    => 'normal',
			'paper'        => 'A4',
			'logo_size'    => 'medium',
			'date_format'  => 'd.m.Y',
			'expiry'       => 'yes',
			'contacts'     => 'yes',
			'title'        => '',
			'note'         => '',
		);
	}

	/**
	 * The values the settings fields show before anything is saved: the built-in ones, with the colours of
	 * the TokenForge palette when TokenForge is active, so a voucher starts out matching the website.
	 *
	 * @return array
	 */
	public static function field_defaults() {
		return array_merge( self::defaults(), array_intersect_key( Pdf_Style::tokenforge_colors(), array_flip( array( 'title_color', 'accent_color', 'text_color' ) ) ) );
	}

	/**
	 * The settings key that remembers the one-time copy of the invoice look was done (adopt_invoice_look()).
	 */
	const ADOPTED = 'voucher_design_copied';

	/**
	 * One time, on update: the voucher design starts from the invoices' logo and colours the shop saved, because in 0.25.1
	 * a voucher read the invoices' logo and their accent and title colours (its body text colour was fixed, and its end
	 * date used the invoices' date format, which is not copied: the voucher has its own, d.m.Y by default); after that
	 * the two are separate and a change of one never reaches the other.
	 * Only what the owner picked is copied: a colour that the invoices take from TokenForge (only the colours its
	 * palette supplies, Pdf_Style::tokenforge_colors()), is the built-in one or the palette's own (a settings page
	 * stores what its fields showed) stays unset, so the voucher keeps following TokenForge as built.
	 * A value the voucher design already has is never replaced. A new shop (no version stored, no settings of an earlier
	 * version) copies nothing. It waits while the 0.21 data update has not run, and the flag makes a later request, a
	 * rollback or a second run do nothing. Called from both boots (WooCommerce and FluentCart only).
	 *
	 * @param string|false $was The plugin version stored before this request (false on a new shop).
	 */
	public static function adopt_invoice_look( $was = false ) {
		if ( 'yes' === Settings::get( self::AREA, self::ADOPTED ) || ! Upgrade::ready() ) {
			return;
		}

		$mark = array( self::ADOPTED => 'yes' );

		if ( ! $was && false === Settings::get( 'modules', 'documents' ) ) {
			Settings::replace( self::AREA, $mark );

			return;
		}

		$copy = array();

		// While the invoices follow TokenForge, the colours it supplies are what printed; one it cannot supply printed from the saved value.
		$palette = Pdf_Style::follows_tokenforge() ? Pdf_Style::tokenforge_colors() : array();
		$shown   = Pdf_Style::field_defaults();

		foreach ( array( 'title_color', 'accent_color', 'text_color' ) as $key ) {
			$invoice = Settings::get( 'documents', Pdf_Style::area_key( $key ) );
			$own     = Settings::get( self::AREA, self::area_key( $key ) );

			if ( ! isset( $palette[ $key ] ) && is_string( $invoice ) && preg_match( '/^#[0-9a-f]{6}$/i', $invoice ) && strtolower( $invoice ) !== strtolower( $shown[ $key ] ) && ( false === $own || '' === $own ) ) {
				$copy[ self::area_key( $key ) ] = $invoice;
			}
		}

		$logo = absint( Settings::get( 'documents', 'pdf_logo' ) );

		if ( $logo && ! absint( Settings::get( self::AREA, self::area_key( 'logo' ) ) ) ) {
			$copy[ self::area_key( 'logo' ) ] = $logo;
		}

		Settings::replace( self::AREA, $copy + $mark );
	}

	/**
	 * Action nashenski_settings_saved: a colour saved as the value its field showed (the built-in colour, or the TokenForge
	 * one while TokenForge is active) was not picked by the owner, so it is forgotten and the voucher keeps following
	 * TokenForge; the first save of the page would otherwise store the palette and freeze it.
	 *
	 * @param string $area Saved settings area.
	 */
	public static function keep_following( $area ) {
		if ( self::AREA !== $area ) {
			return;
		}

		$shown = self::field_defaults();

		foreach ( array( 'title_color', 'accent_color', 'text_color' ) as $key ) {
			$saved = Settings::get( self::AREA, self::area_key( $key ) );

			if ( is_string( $saved ) && strtolower( $saved ) === strtolower( $shown[ $key ] ) ) {
				Settings::forget( self::AREA, self::area_key( $key ) );
			}
		}
	}

	/**
	 * The style in use: saved values over the defaults, each checked.
	 *
	 * @return array
	 */
	public static function get() {
		$style = self::field_defaults();

		foreach ( array_keys( $style ) as $key ) {
			$value = Settings::get( self::AREA, self::area_key( $key ) );

			if ( false !== $value && '' !== $value ) {
				$style[ $key ] = $value;
			}
		}

		$built_in = self::defaults();

		foreach ( array( 'title_color', 'accent_color', 'text_color' ) as $key ) {
			if ( ! preg_match( '/^#[0-9a-f]{6}$/i', (string) $style[ $key ] ) ) {
				$style[ $key ] = $built_in[ $key ];
			}
		}

		$allowed = array(
			'font'        => array( 'dejavu sans', 'dejavu serif' ),
			'font_size'   => array( 'small', 'normal', 'large' ),
			'paper'       => array( 'A4', 'letter' ),
			'logo_size'   => array_keys( Pdf_Style::logo_boxes() ),
			'date_format' => array_keys( Pdf_Style::date_formats() ),
		);

		foreach ( $allowed as $key => $values ) {
			if ( ! in_array( $style[ $key ], $values, true ) ) {
				$style[ $key ] = $built_in[ $key ];
			}
		}

		foreach ( array( 'title', 'note' ) as $key ) {
			$style[ $key ] = trim( (string) $style[ $key ] );
		}

		return $style;
	}

	/**
	 * Font sizes in pixels of the parts of the voucher for a text size setting.
	 *
	 * @param string $size small, normal or large.
	 * @return int[] Part => pixels.
	 */
	public static function sizes( $size ) {
		$scale = array(
			'small'  => 0.9,
			'normal' => 1,
			'large'  => 1.12,
		);
		$base  = array(
			'body'     => 12,
			'shop'     => 22,
			'title'    => 15,
			'amount'   => 40,
			'label'    => 10,
			'code'     => 24,
			'until'    => 13,
			'terms'    => 10,
			'contacts' => 10,
		);

		return array_map( fn( $pixels ) => (int) round( $pixels * ( $scale[ $size ] ?? 1 ) ), $base );
	}

	/**
	 * Attachment id of the voucher logo: its own setting, else the theme logo, else the site icon. The logo
	 * of the invoices is not used.
	 *
	 * @return int
	 */
	public static function logo_id() {
		$id = absint( Settings::get( self::AREA, self::area_key( 'logo' ) ) );
		$id = $id ? $id : absint( get_theme_mod( 'custom_logo' ) );

		return $id ? $id : absint( get_option( 'site_icon' ) );
	}

	/**
	 * The logo as a copy in the plugin's cache folder, sized to the voucher's logo box.
	 *
	 * @return array src, width and height (Document::logo_img()); empty without a logo.
	 */
	public static function logo() {
		$boxes = Pdf_Style::logo_boxes();

		return Document::logo_img( self::logo_id(), $boxes[ self::get()['logo_size'] ] );
	}

	/**
	 * A day (Y-m-d) in the date format of the voucher.
	 *
	 * @param string $day Day as Y-m-d.
	 * @return string
	 */
	public static function date( $day ) {
		return date_i18n( self::get()['date_format'], strtotime( (string) $day ) );
	}

	/**
	 * The shop's contacts for the foot of the voucher: its address on the web, email and phone, as many as are known.
	 *
	 * @return string[]
	 */
	public static function contacts() {
		$home  = wp_parse_url( home_url() );
		$email = Settings::get( 'store', 'email' );
		$email = $email ? $email : get_option( 'woocommerce_email_from_address' );

		return array_values( array_map( 'strval', array_filter( array( untrailingslashit( ( $home['host'] ?? '' ) . ( $home['path'] ?? '' ) ), $email, Settings::get( 'store', 'phone' ) ) ) ) );
	}
}
