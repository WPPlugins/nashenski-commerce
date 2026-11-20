<?php
/**
 * The saved courier account of a place list (Econt client profiles, Speedy contract clients).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Courier;

use Nashenski\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The shop's account at a courier, saved whole in the option nashenski_state_account_<courier>.
 * The saved login state and account are read on the first question about the account; when no
 * account is saved the courier is asked, at most once per 5 minutes while the login fails.
 *
 * The class that uses this has the property $courier (settings area and the courier part of the
 * option and transient names), the constant ACCOUNT_ROWS (key of the list in the account data)
 * and download_account().
 */
trait Account {

	/**
	 * Account data in use (saved, or the courier's last answer).
	 *
	 * @var mixed
	 */
	private $account;

	/**
	 * Whether the settings tab found the login working.
	 *
	 * @var bool
	 */
	private $login_works = false;

	/**
	 * Whether the saved login state and account were read in this page.
	 *
	 * @var bool
	 */
	private $account_read = false;

	/**
	 * Asks the courier for the account and saves it when the login works.
	 *
	 * @return mixed The courier's answer.
	 */
	abstract public function download_account();

	/**
	 * Reads the saved login state and account once per page; with no account saved this asks the
	 * courier (see ask_once()).
	 */
	private function read_account() {
		if ( ! $this->account_read ) {
			$this->account_read = true;
			$this->has_valid_account( true );
			$this->account_data( true );
		}
	}

	/**
	 * The chosen row of the account: the one under the setting sender_profile, else the first.
	 *
	 * @param bool $forced Read the saved account again; ask the courier when none is saved.
	 * @return array|null
	 */
	public function account_data( $forced = false ) {
		$this->read_account();
		if ( $forced ) {
			$saved         = Settings::single( 'state_account_' . $this->courier );
			$this->account = $saved ? $saved : $this->ask_once( $saved );
		}

		$rows = $this->account[ self::ACCOUNT_ROWS ] ?? null;
		if ( empty( $rows ) || ! is_array( $rows ) ) {
			return null;
		}
		$key = Settings::courier( $this->courier, 'sender_profile' );

		return $rows[ $key ? $key : 0 ] ?? reset( $rows );
	}

	/**
	 * Asks the courier for the account, at most once in five minutes while it saves none.
	 *
	 * @param mixed $saved What is saved now (empty).
	 * @return mixed The courier's answer, or $saved during the pause.
	 */
	private function ask_once( $saved ) {
		$pause = 'nashenski_' . $this->courier . '_profile_failed';
		if ( get_transient( $pause ) ) {
			return $saved;
		}

		$answer = $this->download_account();
		if ( empty( Settings::single( 'state_account_' . $this->courier ) ) ) {
			set_transient( $pause, 1, 5 * MINUTE_IN_SECONDS );
		}

		return $answer;
	}

	/**
	 * Whether the settings tab found the login working.
	 *
	 * @param bool $forced Read the option again.
	 * @return bool
	 */
	public function has_valid_account( $forced = false ) {
		$this->read_account();
		if ( $forced ) {
			$this->login_works = filter_var( Settings::single( 'state_login_' . $this->courier ), FILTER_VALIDATE_BOOLEAN );
		}

		return $this->login_works;
	}

	/**
	 * Saves the account data and clears the failure marker.
	 *
	 * @param mixed $data Account data.
	 */
	private function keep_account( $data ) {
		Settings::set_single( 'state_account_' . $this->courier, $data );
		delete_transient( 'nashenski_' . $this->courier . '_profile_failed' );
	}
}
