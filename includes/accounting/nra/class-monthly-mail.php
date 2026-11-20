<?php
/**
 * Monthly email of the NRA audit file.
 *
 * @package Nashenski
 */

namespace Nashenski\Accounting\Nra;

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

		if ( ! $path ) {
			return false;
		}

		$emails = WC()->mailer()->get_emails();
		$email  = $emails['WC_Email_Nashenski_Nra_Audit_File'] ?? null;

		return $email instanceof Audit_Mail && $email->trigger( $month, $path, (array) ( $result['errors'] ?? array() ) );
	}
}
