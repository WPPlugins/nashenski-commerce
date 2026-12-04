<?php
/**
 * Monthly email of the NRA audit file.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting\Nra;

use Nashenski\Accounting\Month;

defined( 'ABSPATH' ) || exit;

/**
 * On the 1st of each month, the NRA audit file (Ordinance N-18) of the month before goes to the
 * accountant email, when "Email the audit file every month" is on.
 */
class Monthly_Mail {
	const HOOK = 'nashenski_job_nra_monthly';

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'send' ) );
		// The monthly job mails the file even with the audit file screen off, as in a89deee.
		if ( 'yes' === \Nashenski\Core\Settings::get( 'nra', 'audit_file' ) || self::on() ) {
			add_filter( 'woocommerce_email_classes', array( __CLASS__, 'add_email' ) );
		}
	}

	/**
	 * Adds the audit file email to WooCommerce's emails.
	 *
	 * @param array $emails WooCommerce emails.
	 * @return array
	 */
	public static function add_email( $emails ) {
		$emails['WC_Email_Nashenski_Nra_Audit_File'] = new Audit_Mail();

		return $emails;
	}

	/**
	 * Tells whether the monthly email is on and has a recipient.
	 *
	 * @return bool
	 */
	private static function on() {
		return 'yes' === \Nashenski\Core\Settings::get( 'nra', 'monthly_email' ) && '' !== trim( (string) \Nashenski\Core\Settings::get( 'documents', 'accountant_email' ) );
	}

	/**
	 * Schedules or unschedules the monthly job to match the setting.
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$scheduled = as_has_scheduled_action( self::HOOK, array(), 'nashenski' );

		if ( self::on() && ! $scheduled ) {
			// 07:00 UTC on the 1st (Action Scheduler reads cron times in UTC): 09:00 or 10:00 in Bulgaria.
			as_schedule_cron_action( time(), '0 7 1 * *', self::HOOK, array(), 'nashenski' );
		} elseif ( ! self::on() && $scheduled ) {
			as_unschedule_all_actions( self::HOOK, array(), 'nashenski' );
		}
	}

	/**
	 * Send the file of $month ('Y-m', the month before by default). Returns true when sent.
	 *
	 * @param string $month Month as Y-m, or empty for the month before.
	 * @return bool
	 */
	public static function send( $month = '' ) {
		if ( ! self::on() ) {
			return false;
		}

		$month = preg_match( '/^\d{4}-\d{2}$/', (string) $month ) ? $month : wp_date( 'Y-m', strtotime( 'first day of last month' ) );

		// The file waits for the data update: the same month is asked for again in an hour.
		if ( ! \Nashenski\Upgrade\Upgrade::ready() ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + HOUR_IN_SECONDS, self::HOOK, array( $month ), 'nashenski' );
			}

			return false;
		}

		$result = ( new Audit_File( $month, '' ) )->write_xml();
		$id     = empty( $result['attachment_id'] ) ? 0 : $result['attachment_id'];
		$path   = $id ? get_attached_file( $id ) : '';

		$notes = (array) ( $result['errors'] ?? array() );
		$other = Month::other_currency_note( $result['other_currency_orders'] ?? null );

		if ( $other ) {
			$notes[] = $other;
		}

		// No file but something to tell (no sale to report, orders left out): the mail goes without it. No orders at all: no mail.
		if ( ! $path && ! $notes ) {
			return false;
		}

		if ( ! function_exists( 'WC' ) ) {
			return self::send_without_woo( $month, $path, $notes );
		}

		$emails = WC()->mailer()->get_emails();
		$email  = $emails['WC_Email_Nashenski_Nra_Audit_File'] ?? null;

		return $email instanceof Audit_Mail && $email->trigger( $month, $path, $notes );
	}

	/**
	 * A FluentCart-only shop: Audit_Mail's subject and text as a plain wp_mail in the site language, to each
	 * valid address of the accountant setting (as Fluent_Customer::mail_accountant()).
	 *
	 * @param string   $month Month as Y-m.
	 * @param string   $path  File path of the audit file, or '' when no file was made.
	 * @param string[] $notes Problems found while the file was made.
	 * @return bool Whether wp_mail took it.
	 */
	private static function send_without_woo( $month, $path, array $notes ) {
		$to = array_values( array_filter( array_map( 'trim', explode( ',', (string) \Nashenski\Core\Settings::get( 'documents', 'accountant_email' ) ) ), 'is_email' ) );

		if ( ! $to ) {
			return false;
		}

		return (bool) \Nashenski\Core\Text::in_locale(
			get_locale(),
			function () use ( $month, $path, $notes, $to ) {
				$codes   = array(
					'{site_title}' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
					'{month}'      => (string) $month,
				);
				$subject = strtr( __( 'NRA audit file for {month} - {site_title}', 'nashenski-commerce' ), $codes );
				$body    = strtr( $path ? __( 'The audit file (Ordinance N-18) of {site_title} for {month} is attached.', 'nashenski-commerce' ) : __( 'The audit file (Ordinance N-18) of {site_title} for {month} was not made.', 'nashenski-commerce' ), $codes );
				$body    = implode( "\n\n", array_merge( array( $body ), array_map( 'wp_strip_all_tags', $notes ) ) );

				return wp_mail( $to, $subject, $body, array(), $path ? array( $path ) : array() );
			}
		);
	}
}
