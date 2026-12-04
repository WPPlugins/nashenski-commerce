<?php
/**
 * The Store credit screen, one for both shops (docs/plans/coupons.md, "UX as built").
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Store\Shop;
use Nashenski\Store\Shops;

defined( 'ABSPATH' ) || exit;

/**
 * Says what store credit is, lists the credits with their balance and origin, and adds one for a
 * customer: a WooCommerce store credit coupon locked to the email, or a FluentCart credit. WooCommerce
 * shops find it in Marketing (beside WooCommerce's coupons), FluentCart-only shops under FluentCart.
 */
class Credit_Screen {

	const SLUG = 'nashenski-store-credit';
	const ADD  = 'nashenski_credit_add';
	const NOTE = '_nashenski_credit_note';

	/**
	 * Hooks in (wp-admin, module on).
	 */
	public static function start() {
		// Late, so WooCommerce's Marketing menu exists; FluentCart fires its action right after its own menu.
		add_action( Shops::fluent_only() ? 'fluent_cart/admin_submenu_added' : 'admin_menu', array( __CLASS__, 'add_menu' ), 99 );
		add_action( 'admin_post_' . self::ADD, array( __CLASS__, 'add' ) );
	}

	/**
	 * The menu item: WooCommerce > Marketing (WooCommerce > when Marketing is turned off), or FluentCart.
	 */
	public static function add_menu() {
		$parent = 'fluent-cart';
		if ( ! Shops::fluent_only() ) {
			$parent = empty( $GLOBALS['admin_page_hooks']['woocommerce-marketing'] ) ? 'woocommerce' : 'woocommerce-marketing';
		}

		add_submenu_page( $parent, Credit::label(), Credit::label(), Shops::capability(), self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * The screen's address.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array( 'page' => self::SLUG ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The shops a credit can be made on: woo, fluent or both.
	 *
	 * @return string[]
	 */
	private static function shops() {
		return array_keys(
			array_filter(
				array(
					'woo'    => Shops::has_woo(),
					'fluent' => Shops::has_fluent(),
				)
			)
		);
	}

	/**
	 * Prints the screen.
	 */
	public static function render() {
		if ( ! current_user_can( Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ) );
		}

		$shops = self::shops();

		echo '<div class="wrap"><h1>' . esc_html( Credit::label() ) . '</h1>';
		self::notice();
		echo '<p>' . esc_html__( 'Store credit is an amount a customer can spend in your shop, kept on a code that works only with their email.', 'nashenski-commerce' ) . ' '
			. esc_html__( 'They type the code at checkout: each order takes off what it uses, and the rest stays for the next one.', 'nashenski-commerce' ) . '</p>';
		if ( Credit::cap() < 100 ) {
			/* translators: %d: percent */
			echo '<p>' . esc_html( sprintf( __( 'Store credit pays at most %d%% of the goods with VAT, never the delivery.', 'nashenski-commerce' ), Credit::cap() ) ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Add store credit', 'nashenski-commerce' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ADD ) . '">';
		wp_nonce_field( self::ADD );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="nashenski-credit-amount">' . esc_html__( 'Amount', 'nashenski-commerce' ) . '</label></th><td><input type="number" id="nashenski-credit-amount" name="nashenski_credit_amount" step="0.01" min="0.01" required class="small-text"> ' . esc_html( Shop::currency() ) . '</td></tr>';
		echo '<tr><th scope="row"><label for="nashenski-credit-email">' . esc_html__( 'Customer email', 'nashenski-commerce' ) . '</label></th><td><input type="email" id="nashenski-credit-email" name="nashenski_credit_email" required class="regular-text"><p class="description">' . esc_html__( 'Only this customer can use the code.', 'nashenski-commerce' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="nashenski-credit-expires">' . esc_html__( 'Valid until', 'nashenski-commerce' ) . '</label></th><td><input type="date" id="nashenski-credit-expires" name="nashenski_credit_expires"><p class="description">' . esc_html__( 'Optional. Leave empty for no end date.', 'nashenski-commerce' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="nashenski-credit-note">' . esc_html__( 'Note', 'nashenski-commerce' ) . '</label></th><td><input type="text" id="nashenski-credit-note" name="nashenski_credit_note" class="regular-text"><p class="description">' . esc_html__( 'For you only, for example why it was given.', 'nashenski-commerce' ) . '</p></td></tr>';
		if ( count( $shops ) > 1 ) {
			echo '<tr><th scope="row"><label for="nashenski-credit-shop">' . esc_html__( 'Shop', 'nashenski-commerce' ) . '</label></th><td><select id="nashenski-credit-shop" name="nashenski_credit_shop"><option value="woo">WooCommerce</option><option value="fluent">FluentCart</option></select></td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Email', 'nashenski-commerce' ) . '</th><td><label><input type="checkbox" name="nashenski_credit_send" value="1" checked> ' . esc_html__( 'Email the code to the customer', 'nashenski-commerce' ) . '</label></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Add store credit', 'nashenski-commerce' ) );
		echo '</form>';

		$rows = self::rows( $shops );
		echo '<h2>' . esc_html( Credit::label() ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'nashenski-commerce' ) . '</p></div>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Code', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Customer email', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Balance', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'Valid until', 'nashenski-commerce' ) . '</th><th>' . esc_html__( 'From', 'nashenski-commerce' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><a href="' . esc_url( (string) get_edit_post_link( $row['id'] ) ) . '"><code>' . esc_html( $row['code'] ) . '</code></a>' . ( count( $shops ) > 1 ? ' <small>' . esc_html( 'woo' === $row['shop'] ? 'WooCommerce' : 'FluentCart' ) . '</small>' : '' ) . '</td>'
				. '<td>' . esc_html( $row['email'] ) . '</td>'
				. '<td>' . esc_html( self::money( $row['balance'] ) . ( '' !== (string) $row['original'] ? ' / ' . self::money( $row['original'] ) : '' ) ) . '</td>'
				. '<td>' . esc_html( '' !== $row['expires'] ? $row['expires'] : __( 'No end date', 'nashenski-commerce' ) ) . '</td>'
				. '<td>' . esc_html( self::origin( $row ) ) . ( '' !== $row['note'] ? '<br><small>' . esc_html( $row['note'] ) . '</small>' : '' ) . '</td></tr>';
		}
		/* translators: %d: number of rows */
		echo '</tbody></table><p class="description">' . esc_html( sprintf( __( 'The newest %d of each shop.', 'nashenski-commerce' ), 100 ) ) . '</p></div>';
	}

	/**
	 * Where a credit came from, in words.
	 *
	 * @param array $row Row of rows().
	 * @return string
	 */
	public static function origin( $row ) {
		if ( $row['voucher'] ) {
			/* translators: %s: order number */
			return sprintf( __( 'Voucher bought in order %s', 'nashenski-commerce' ), $row['voucher'] );
		}
		$rest = $row['rest'] ?? array();
		if ( is_array( $rest ) && ! empty( $rest['coupon'] ) ) {
			/* translators: 1: coupon code, 2: order number */
			return sprintf( __( 'Rest of coupon %1$s in order %2$s', 'nashenski-commerce' ), $rest['coupon'], $rest['order'] ?? '' );
		}
		if ( '' !== (string) $row['from'] ) {
			/* translators: %s: order number */
			return sprintf( __( 'Instead of a refund for order %s', 'nashenski-commerce' ), $row['from'] );
		}

		return __( 'Given by hand', 'nashenski-commerce' );
	}

	/**
	 * The newest credits and vouchers of each shop.
	 * shortcut: the newest 100 per shop, no paging or search; add a list table if shops keep more.
	 *
	 * @param string[] $shops woo, fluent.
	 * @return array Rows: shop, id, code, email, balance, original, expires, voucher, from, rest, note.
	 */
	private static function rows( $shops ) {
		$rows = array();

		if ( in_array( 'woo', $shops, true ) ) {
			$ids = get_posts(
				array(
					'post_type'      => 'shop_coupon',
					'post_status'    => 'publish',
					'fields'         => 'ids',
					'posts_per_page' => 100,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one admin screen, 100 rows.
					'meta_key'       => Woo_Credit::FLAG,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one admin screen, 100 rows.
					'meta_value'     => 'yes',
				)
			);
			foreach ( $ids as $id ) {
				$coupon  = new \WC_Coupon( $id );
				$expires = $coupon->get_date_expires();
				$rows[]  = array(
					'shop'     => 'woo',
					'id'       => $id,
					'code'     => $coupon->get_code(),
					'email'    => implode( ', ', $coupon->get_email_restrictions() ),
					'balance'  => (float) $coupon->get_amount( 'edit' ),
					'original' => (string) $coupon->get_meta( Woo_Credit::ORIGINAL ),
					'expires'  => $expires ? $expires->date_i18n( get_option( 'date_format' ) ) : '',
					'voucher'  => (int) $coupon->get_meta( Voucher::META ),
					'from'     => (string) $coupon->get_meta( Credit::FROM ),
					'rest'     => $coupon->get_meta( Credit::REST ),
					'note'     => $coupon->get_description( 'edit' ),
				);
			}
		}

		if ( in_array( 'fluent', $shops, true ) && post_type_exists( Fluent_Credit::TYPE ) ) {
			$ids = get_posts(
				array(
					'post_type'      => Fluent_Credit::TYPE,
					'post_status'    => 'publish',
					'fields'         => 'ids',
					'posts_per_page' => 100,
				)
			);
			foreach ( $ids as $id ) {
				$rows[] = array(
					'shop'     => 'fluent',
					'original' => (string) get_post_meta( $id, Fluent_Credit::ORIGINAL, true ),
					'from'     => (string) get_post_meta( $id, Credit::FROM, true ),
					'rest'     => get_post_meta( $id, Credit::REST, true ),
					'note'     => (string) get_post_meta( $id, self::NOTE, true ),
				) + Fluent_Credit::row( $id );
			}
		}

		return $rows;
	}

	/**
	 * The form: makes the credit, emails the code when asked, goes back to the screen.
	 */
	public static function add() {
		if ( ! current_user_can( Shops::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ) );
		}
		check_admin_referer( self::ADD );

		$amount  = round( (float) str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['nashenski_credit_amount'] ?? '' ) ) ), 2 );
		$email   = sanitize_email( wp_unslash( $_POST['nashenski_credit_email'] ?? '' ) );
		$expires = sanitize_text_field( wp_unslash( $_POST['nashenski_credit_expires'] ?? '' ) );
		$expires = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires ) ? $expires : '';
		$note    = sanitize_text_field( wp_unslash( $_POST['nashenski_credit_note'] ?? '' ) );
		$shops   = self::shops();
		$shop    = sanitize_key( wp_unslash( $_POST['nashenski_credit_shop'] ?? '' ) );
		$shop    = in_array( $shop, $shops, true ) ? $shop : $shops[0];

		if ( $amount <= 0 || ! is_email( $email ) ) {
			wp_safe_redirect( \Nashenski\Core\Request::notice_url( self::url( array( 'nashenski_credit_state' => 'invalid' ) ) ) );
			exit;
		}

		$made = self::make( $shop, $amount, $email, $expires, $note );
		if ( ! $made ) {
			wp_safe_redirect( \Nashenski\Core\Request::notice_url( self::url( array( 'nashenski_credit_state' => 'failed' ) ) ) );
			exit;
		}

		$sent = ! empty( $_POST['nashenski_credit_send'] ) && self::send( $made['code'], $amount, $email, $expires );

		wp_safe_redirect(
			\Nashenski\Core\Request::notice_url(
				self::url(
					array(
						'nashenski_credit_state' => $sent ? 'sent' : 'added',
						'nashenski_credit_id'    => $made['id'],
					)
				)
			)
		);
		exit;
	}

	/**
	 * A new credit on one shop, locked to the email.
	 *
	 * @param string $shop    woo or fluent.
	 * @param float  $amount  Balance.
	 * @param string $email   Customer email.
	 * @param string $expires Last day, Y-m-d, or ''.
	 * @param string $note    Note for the shop.
	 * @return array|null id and code.
	 */
	public static function make( $shop, $amount, $email, $expires = '', $note = '' ) {
		if ( 'fluent' === $shop ) {
			$credit = Fluent_Credit::find( Fluent_Credit::create( $amount, $email, $expires ) );
			if ( ! $credit ) {
				return null;
			}
			if ( '' !== $note ) {
				update_post_meta( $credit['id'], self::NOTE, $note );
			}

			return array(
				'id'   => $credit['id'],
				'code' => $credit['code'],
			);
		}

		$coupon = Woo_Credit::create( $amount, $email );
		if ( ! $coupon ) {
			return null;
		}
		// WooCommerce's expiry date ends the coupon at 00:00 of that day; "valid until" means through it, as on FluentCart.
		if ( '' !== $expires ) {
			$coupon->set_date_expires( $expires . ' 23:59:59' );
		}
		$coupon->set_description( $note );
		$coupon->save();

		return array(
			'id'   => $coupon->get_id(),
			'code' => $coupon->get_code(),
		);
	}

	/**
	 * Emails the code: WooCommerce's mailer and look when WooCommerce is there, else wp_mail as plain text.
	 *
	 * @param string $code    Code.
	 * @param float  $amount  Balance.
	 * @param string $email   Customer email.
	 * @param string $expires Last day, Y-m-d, or ''.
	 * @return bool Sent.
	 */
	public static function send( $code, $amount, $email, $expires = '' ) {
		$shop    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = self::subject( $shop );
		$lines   = self::lines( $code, self::money( $amount ), $shop, '' !== $expires ? date_i18n( get_option( 'date_format' ), strtotime( $expires ) ) : '' );

		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			$mailer = WC()->mailer();

			return (bool) $mailer->send( $email, $subject, $mailer->wrap_message( $subject, wpautop( esc_html( implode( "\n\n", $lines ) ) ) ) );
		}

		return wp_mail( $email, $subject, implode( "\n\n", $lines ) );
	}

	/**
	 * The email's subject.
	 *
	 * @param string $shop Shop name.
	 * @return string
	 */
	public static function subject( $shop ) {
		/* translators: 1: the shop's name for store credit, 2: shop name */
		return sprintf( __( '%1$s from %2$s', 'nashenski-commerce' ), Credit::label(), $shop );
	}

	/**
	 * The email's lines, plain text.
	 *
	 * @param string $code    Code.
	 * @param string $amount  Amount with currency.
	 * @param string $shop    Shop name.
	 * @param string $expires End date as shown, or ''.
	 * @return string[]
	 */
	public static function lines( $code, $amount, $shop, $expires = '' ) {
		$lines = array(
			/* translators: 1: amount, 2: shop name */
			sprintf( __( 'You have %1$s to spend at %2$s.', 'nashenski-commerce' ), $amount, $shop ),
			/* translators: %s: code */
			sprintf( __( 'Your code: %s', 'nashenski-commerce' ), $code ),
			__( 'Type the code at checkout. What an order does not use stays for the next one.', 'nashenski-commerce' ),
			__( 'It works only with this email address.', 'nashenski-commerce' ),
		);
		if ( '' !== $expires ) {
			/* translators: %s: date */
			$lines[] = sprintf( __( 'Valid until %s.', 'nashenski-commerce' ), $expires );
		}

		return $lines;
	}

	/**
	 * The message after the form.
	 */
	private static function notice() {
		// A message after our own redirect, read only with its notice nonce; nothing is changed.
		$state = sanitize_key( \Nashenski\Core\Request::notice_arg( 'nashenski_credit_state' ) );
		$id    = absint( \Nashenski\Core\Request::notice_arg( 'nashenski_credit_id', 0 ) );

		if ( 'invalid' === $state ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Enter an amount above 0 and a valid email address.', 'nashenski-commerce' ) . '</p></div>';
		} elseif ( 'failed' === $state ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The store credit could not be saved. Try again.', 'nashenski-commerce' ) . '</p></div>';
		} elseif ( $id && in_array( $state, array( 'added', 'sent' ), true ) ) {
			if ( 'sent' === $state ) {
				/* translators: %s: code */
				$text = sprintf( __( 'Store credit %s added and emailed to the customer.', 'nashenski-commerce' ), get_the_title( $id ) );
			} else {
				/* translators: %s: code */
				$text = sprintf( __( 'Store credit %s added.', 'nashenski-commerce' ), get_the_title( $id ) );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Plain-text money in the shop currency.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function money( $amount ) {
		return Shop::price( (float) $amount, Shop::currency() );
	}
}
