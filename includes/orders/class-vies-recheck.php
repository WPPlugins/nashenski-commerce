<?php
/**
 * Orders placed with VAT because VIES did not answer at checkout.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Checkout\Vat_Number as Checkout_Vat;

defined( 'ABSPATH' ) || exit;

/**
 * VAT comes off only for a number VIES confirms. When VIES does not answer, the order is placed with
 * VAT and marked; this class notes it, asks VIES again every hour (and on the order's "Check VIES
 * again" button) and, once VIES confirms, tells the shop owner by email and an admin notice to refund
 * the VAT with a WooCommerce refund (which makes the credit note). It never moves money itself.
 */
class Vies_Recheck {
	/**
	 * Order meta: "yes" while the number waits for VIES.
	 */
	const PENDING = '_nashenski_vies_pending';

	/**
	 * Order meta: how many times VIES was asked again without an answer.
	 */
	const TRIES = '_nashenski_vies_tries';

	/**
	 * Order meta: "yes" once VIES confirmed the number and the VAT is to be refunded.
	 */
	const REFUND = '_nashenski_vies_refund_due';

	/**
	 * Option: ids of the orders whose VAT is to be refunded (the admin notice).
	 */
	const REFUNDS = 'nashenski_state_vies_refunds';

	/**
	 * Job that asks VIES again for one order.
	 */
	const JOB = 'nashenski_job_vies_recheck';

	/**
	 * Admin-post action of the "Check VIES again" button.
	 */
	const ACTION = 'nashenski_vies_recheck';

	/**
	 * Admin-post action that takes an order off the refund notice.
	 */
	const DONE = 'nashenski_vies_refund_done';

	/**
	 * Automatic checks before they stop: one an hour for three days.
	 */
	const MAX_TRIES = 72;

	/**
	 * Hooks into the classic checkout, the job, the order screen, refunds and the customer emails.
	 */
	public function __construct() {
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'start' ) );
		add_action( self::JOB, array( __CLASS__, 'run' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'print_button' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'press_button' ) );
		add_action( 'admin_post_' . self::DONE, array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'refunded' ) );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email_text' ), 15, 3 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'thankyou_text' ) );
	}

	/**
	 * A new order that waits for VIES: an order note and the first check in an hour.
	 *
	 * @param \WC_Order $order Order just created.
	 */
	public static function start( $order ) {
		// A retried checkout fires this again for the same order: one note, one chain of checks.
		if ( ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( self::PENDING ) || ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::JOB, array( $order->get_id() ), 'nashenski' ) ) ) {
			return;
		}

		/* translators: %s: VAT number */
		$order->add_order_note( sprintf( __( 'VIES did not answer at checkout, so the VAT number %s could not be checked and VAT was charged. It is checked again every hour; once VIES confirms it, you get an email to refund the VAT.', 'nashenski-commerce' ), \Nashenski\Core\Vat::order_vat_number( $order ) ) );
		self::schedule( $order->get_id() );
	}

	/**
	 * Asks VIES again for an order that waits: confirmed means the VAT is to be refunded, not valid
	 * means it stays, no answer means another try in an hour (for three days).
	 *
	 * @param int  $order_id Order id.
	 * @param bool $by_hand  Pressed on the order screen: no new job, a note when VIES still does not answer.
	 */
	public static function run( $order_id, $by_hand = false ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || 'yes' !== $order->get_meta( self::PENDING ) ) {
			return;
		}

		if ( $order->has_status( array( 'cancelled', 'failed', 'refunded' ) ) ) {
			// Nothing was paid, or all was given back: no VAT to refund.
			$order->delete_meta_data( self::PENDING );
			$order->delete_meta_data( self::TRIES );
			$order->add_order_note( __( 'The order is cancelled, failed or refunded, so its VAT number is no longer checked in VIES.', 'nashenski-commerce' ) );
			$order->save();
			return;
		}

		if ( ! $by_hand && $order->has_status( 'pending' ) ) {
			// Not paid yet: wait, a paid order is what the refund is for.
			self::no_answer( $order, false );
			return;
		}

		if ( ! Checkout_Vat::vies_on() ) {
			// A format check is no confirmation: the number keeps waiting for VIES.
			$order->add_order_note( __( 'The VIES check is switched off, so the VAT number was not checked again.', 'nashenski-commerce' ) );
			return;
		}

		$number = \Nashenski\Core\Vat::order_vat_number( $order );
		$result = Checkout_Vat::is_number_valid( $number, $order->get_billing_country() );

		if ( is_wp_error( $result ) && 'vies_down' === $result->get_error_data() ) {
			self::no_answer( $order, $by_hand );
			return;
		}

		$order->delete_meta_data( self::PENDING );
		$order->delete_meta_data( self::TRIES );

		if ( is_wp_error( $result ) ) {
			$order->add_order_note( $result->get_error_message() );
		} else {
			$order->update_meta_data( '_nashenski_vat_number_is_validated', 'true' );
			$order->update_meta_data( '_nashenski_vat_number_is_valid', $result ? 'true' : 'false' );
		}

		if ( false === $result ) {
			/* translators: %s: VAT number */
			$order->add_order_note( sprintf( __( 'VIES says the VAT number %s is not valid, so the VAT charged stays.', 'nashenski-commerce' ), $number ) );
		} elseif ( true === $result ) {
			self::confirmed( $order, $number );
		}

		$order->save();
	}

	/**
	 * The "Check VIES again" button under the billing address while the number waits.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function print_button( $order ) {
		if ( ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( self::PENDING ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		printf(
			'<p><a class="button" href="%1$s">%2$s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&order=' . $order->get_id() ), self::ACTION ) ),
			esc_html__( 'Check VIES again', 'nashenski-commerce' )
		);
	}

	/**
	 * The button: asks VIES now and goes back to the order.
	 */
	public static function press_button() {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		self::run( absint( wp_unslash( $_GET['order'] ?? 0 ) ), true );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * One warning per order whose VAT is to be refunded, for those who can edit orders.
	 */
	public static function show_notice() {
		$ids = (array) get_option( self::REFUNDS, array() );

		if ( ! $ids || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		foreach ( array_slice( $ids, 0, 10 ) as $id ) {
			$order = wc_get_order( $id );

			if ( ! $order ) {
				continue;
			}

			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a> | <a href="%4$s">%5$s</a></p></div>',
				esc_html( self::refund_text( $order ) ),
				esc_url( $order->get_edit_order_url() ),
				esc_html__( 'Open the order', 'nashenski-commerce' ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DONE . '&order=' . absint( $id ) ), self::DONE ) ),
				esc_html__( 'Dismiss', 'nashenski-commerce' )
			);
		}
	}

	/**
	 * Dismiss link of the notice: the order leaves the list.
	 */
	public static function dismiss() {
		check_admin_referer( self::DONE );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		self::forget( absint( wp_unslash( $_GET['order'] ?? 0 ) ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * A refund that gives back all the order's tax ends its notice (a partial one for a returned item
	 * does not), and so does a full refund typed as one amount, which WooCommerce records with no tax.
	 *
	 * @param int $order_id Order id.
	 */
	public static function refunded( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( $order && ( (float) $order->get_total_tax_refunded() >= (float) $order->get_total_tax() - 0.005 || (float) $order->get_remaining_refund_amount() <= 0 ) ) {
			self::forget( $order_id );
		}
	}

	/**
	 * The thank-you page of an order that waits for VIES says why VAT was charged.
	 *
	 * @param int $order_id Order id.
	 */
	public static function thankyou_text( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( $order && 'yes' === $order->get_meta( self::PENDING ) ) {
			echo '<p class="nashenski-note">' . esc_html( self::charged_text() ) . '</p>';
		}
	}

	/**
	 * Customer emails of an order that still waits for VIES say why VAT was charged.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Sent to the shop.
	 * @param bool      $plain_text    Plain text email.
	 */
	public static function email_text( $order, $sent_to_admin, $plain_text ) {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || 'yes' !== $order->get_meta( self::PENDING ) ) {
			return;
		}

		$text = self::charged_text();

		echo $plain_text ? "\n" . esc_html( $text ) . "\n" : '<p style="margin:16px 0">' . esc_html( $text ) . '</p>';
	}

	/**
	 * The customer's text: VIES did not answer, VAT was charged and is refunded once VIES confirms.
	 *
	 * @return string
	 */
	private static function charged_text() {
		return __( 'The EU VIES service did not answer when you ordered, so your VAT number could not be checked and VAT was charged. We check the number again and refund the VAT once VIES confirms it.', 'nashenski-commerce' );
	}

	/**
	 * VIES confirmed: a note, and when the VAT would have come off, the refund mark, notice and email.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $number VAT number.
	 */
	private static function confirmed( $order, $number ) {
		$billing  = $order->get_billing_country();
		$shipping = $order->get_shipping_country() ? $order->get_shipping_country() : $billing;

		if ( ! apply_filters( 'nashenski_vat_exempt', Checkout_Vat::may_exempt( $billing ), false, $billing, $shipping ) ) {
			/* translators: %s: VAT number */
			$order->add_order_note( sprintf( __( 'VIES confirmed the VAT number %s. The VAT charged stays: this order would not have been free of VAT.', 'nashenski-commerce' ), $number ) );
			return;
		}

		$text = self::refund_text( $order );
		$order->update_meta_data( self::REFUND, 'yes' );
		$order->add_order_note( $text );

		$ids = array_map( 'absint', (array) get_option( self::REFUNDS, array() ) );
		update_option( self::REFUNDS, array_values( array_unique( array_merge( $ids, array( $order->get_id() ) ) ) ), false );

		$mailer = WC()->mailer();
		/* translators: %s: order number */
		$subject = sprintf( __( 'Refund the VAT of order %s', 'nashenski-commerce' ), $order->get_order_number() );
		$mailer->send( get_option( 'admin_email' ), $subject, $mailer->wrap_message( $subject, '<p>' . esc_html( $text ) . '</p><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'nashenski-commerce' ) . '</a></p>' ) );
	}

	/**
	 * VIES still does not answer: another try in an hour, or a note when the tries are used up or
	 * the button was pressed.
	 *
	 * @param \WC_Order $order   Order.
	 * @param bool      $by_hand Pressed on the order screen.
	 */
	private static function no_answer( $order, $by_hand ) {
		if ( $by_hand ) {
			$order->add_order_note( __( 'VIES still did not answer. Try again later.', 'nashenski-commerce' ) );
			return;
		}

		$tries = (int) $order->get_meta( self::TRIES ) + 1;
		$order->update_meta_data( self::TRIES, $tries );

		if ( $tries < self::MAX_TRIES ) {
			self::schedule( $order->get_id() );
		} else {
			$order->add_order_note( __( 'The automatic VIES checks stopped after three days. Press "Check VIES again" on the order to try once more.', 'nashenski-commerce' ) );
		}

		$order->save();
	}

	/**
	 * The text of the order note, the email and the notice once VIES confirms.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function refund_text( $order ) {
		/* translators: 1: VAT number, 2: order number */
		return sprintf( __( 'VIES has now confirmed the VAT number %1$s of order %2$s, which was placed with VAT because VIES did not answer. Refund the VAT with a WooCommerce refund on the order; the refund makes the credit note.', 'nashenski-commerce' ), \Nashenski\Core\Vat::order_vat_number( $order ), $order->get_order_number() );
	}

	/**
	 * The next check of one order, in an hour.
	 *
	 * @param int $order_id Order id.
	 */
	private static function schedule( $order_id ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::JOB, array( $order_id ), 'nashenski' );
		}
	}

	/**
	 * Takes an order off the refund notice.
	 *
	 * @param int $order_id Order id.
	 */
	private static function forget( $order_id ) {
		$ids = array_map( 'absint', (array) get_option( self::REFUNDS, array() ) );

		if ( in_array( (int) $order_id, $ids, true ) ) {
			update_option( self::REFUNDS, array_values( array_diff( $ids, array( (int) $order_id ) ) ), false );
		}
	}
}
