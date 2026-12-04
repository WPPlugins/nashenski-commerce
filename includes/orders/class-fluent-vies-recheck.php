<?php
/**
 * FluentCart orders placed with VAT because VIES did not answer at checkout.
 *
 * @package Nashenski
 */

namespace Nashenski\Orders;

use Nashenski\Checks\Fluent_Phone_Checks;
use Nashenski\Store\Fluent_Order;
use Nashenski\Store\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Vies_Recheck on FluentCart. FluentCart has its own VAT number field and VIES check; when VIES does not
 * answer, the shopper pays VAT and nothing follows up. This class sees that answer through FluentCart's
 * own filter (and passes it on unchanged), marks the order, asks VIES again every hour with FluentCart's
 * check and, once VIES confirms, tells the shop owner to refund the VAT. It never moves money and never
 * writes FluentCart's business_info (its validated flag drives reverse charge when staff edit the order).
 */
class Fluent_Vies_Recheck {
	/**
	 * Order meta: the country VIES is asked for.
	 */
	const COUNTRY = '_nashenski_vies_country';

	/**
	 * Option: FluentCart ids of the orders whose VAT is to be refunded (the admin notice).
	 */
	const REFUNDS = 'nashenski_state_fluent_vies_refunds';

	/**
	 * Job that asks VIES again for one FluentCart order.
	 */
	const JOB = 'nashenski_job_fluent_vies_recheck';

	/**
	 * Admin-post action of the "Check VIES again" button.
	 */
	const ACTION = 'nashenski_fluent_vies_recheck';

	/**
	 * Admin-post action that takes an order off the refund notice.
	 */
	const DONE = 'nashenski_fluent_vies_refund_done';

	/**
	 * Transient prefix: the cart whose VAT number VIES did not answer for, with the country and the number.
	 */
	const CART = 'nashenski_vies_down_';

	/**
	 * FluentCart's codes for "VIES did not answer" and "VIES is busy".
	 */
	const DOWN = array( 'service_unavailable', 'rate_limit' );

	/**
	 * True while we ask VIES ourselves: the filter then lets FluentCart do its own call.
	 *
	 * @var bool
	 */
	private static $asking = false;

	/**
	 * Hooks FluentCart's VIES check, checkout, refunds, order page, thank-you page and paid email.
	 */
	public static function start() {
		add_filter( 'fluent_cart/tax/validate_eu_vat_number', array( __CLASS__, 'observe' ), 99, 2 );
		// After FluentCart saves business_info (9).
		add_action( 'fluent_cart/checkout/prepare_other_data', array( __CLASS__, 'mark' ), 20 );
		add_action( self::JOB, array( __CLASS__, 'run' ) );
		add_filter( 'fluent_cart/widgets/single_order_page', array( __CLASS__, 'widget' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'press' ) );
		add_action( 'admin_post_' . self::DONE, array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
		add_action( 'fluent_cart/order_refunded', array( __CLASS__, 'refunded' ) );
		add_action( 'fluent_cart/receipt/thank_you/before_footer_buttons', array( __CLASS__, 'thank_you' ) );
		add_action( 'fluent_cart/email/order_entitlements', array( __CLASS__, 'email' ) );
	}

	/**
	 * Filter fluent_cart/tax/validate_eu_vat_number: gets FluentCart's own answer (when no one gave one) and
	 * returns it unchanged; when VIES did not answer, the cart is remembered for a day.
	 *
	 * @param mixed $answer null, an array (valid) or a WP_Error.
	 * @param mixed $args   country_code and vat_number (FluentCart takes the country prefix off).
	 * @return mixed
	 */
	public static function observe( $answer, $args = array() ) {
		// Only the shopper's check at checkout: FluentCart's admin order edit asks too, and must not touch a staff member's cart.
		if ( self::$asking || ! ( doing_action( 'wp_ajax_fluent_cart_validate_vat' ) || doing_action( 'wp_ajax_nopriv_fluent_cart_validate_vat' ) ) ) {
			return $answer;
		}

		$country = strtoupper( (string) ( is_array( $args ) ? ( $args['country_code'] ?? '' ) : '' ) );
		$number  = (string) ( is_array( $args ) ? ( $args['vat_number'] ?? '' ) : '' );

		if ( null === $answer ) {
			// Listeners below 99 run twice (FluentCart's call and ours); listeners above 99 see this answer, not null.
			$answer = self::ask( $country, $number );

			// Without SoapClient FluentCart answers service_unavailable for good: no VIES outage to wait out.
			if ( ! class_exists( '\SoapClient' ) ) {
				return $answer;
			}
		}

		$cart = class_exists( '\FluentCart\App\Helpers\CartHelper' ) ? \FluentCart\App\Helpers\CartHelper::getCart() : null;
		$hash = is_object( $cart ) ? (string) $cart->cart_hash : '';

		if ( '' !== $hash && self::down( $answer ) ) {
			set_transient(
				self::CART . $hash,
				array(
					'country' => $country,
					'number'  => $number,
				),
				DAY_IN_SECONDS
			);
		} elseif ( '' !== $hash && null !== $answer ) {
			delete_transient( self::CART . $hash );
		}

		return $answer;
	}

	/**
	 * Action fluent_cart/checkout/prepare_other_data: the order of a cart VIES did not answer for, with the
	 * same number not validated, waits for VIES: a note and the first check in an hour.
	 *
	 * @param mixed $data cart and order.
	 */
	public static function mark( $data ) {
		$cart  = is_array( $data ) ? ( $data['cart'] ?? null ) : null;
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$hash  = is_object( $cart ) ? (string) $cart->cart_hash : '';
		$seen  = '' !== $hash ? get_transient( self::CART . $hash ) : false;

		if ( ! is_object( $model ) || ! (int) $model->id ) {
			return;
		}

		$order   = new Fluent_Order( $model );
		$info    = $order->get_meta( 'business_info' );
		$info    = is_array( $info ) ? $info : array();
		$seen    = is_array( $seen ) ? $seen : array();
		$country = (string) ( $seen['country'] ?? '' );
		$number  = self::normalize( $info['tax_number'] ?? '', $country );
		$waits   = 'yes' === $order->get_meta( Vies_Recheck::PENDING );

		// FluentCart 2.3.3 sends GR to VIES and compares the answer's EL with GR, so it never takes the VAT off a Greek number.
		if ( ! $seen || 'GR' === $country || '' === $number || ! empty( $info['tax_number_validated'] ) || self::normalize( $seen['number'] ?? '', $country ) !== $number ) {
			// FluentCart reuses the order on a retried checkout: a mark of an earlier try that no longer holds goes (its job then finds nothing).
			if ( $waits ) {
				self::clear( $order );
				$order->save();
			}
			return;
		}

		if ( $waits ) {
			return;
		}

		$order->update_meta_data( Vies_Recheck::PENDING, 'yes' );
		$order->update_meta_data( self::COUNTRY, $country );
		$order->save();

		// A retried checkout of the same order: one note, one chain of checks.
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::JOB, array( (int) $model->id ), 'nashenski' ) ) {
			return;
		}

		/* translators: %s: VAT number */
		$order->add_order_note( sprintf( __( 'VIES did not answer at checkout, so the VAT number %s could not be checked and VAT was charged. It is checked again every hour; once VIES confirms it, you get an email to refund the VAT.', 'nashenski-commerce' ), (string) $info['tax_number'] ) );
		self::schedule( (int) $model->id );
	}

	/**
	 * The job: asks VIES again for an order that waits. Confirmed means the VAT is to be refunded, not valid
	 * means it stays, no answer means another try in an hour (for three days).
	 *
	 * @param int  $order_id FluentCart order id.
	 * @param bool $by_hand  Pressed on the order page: no new job, a note when VIES still does not answer.
	 */
	public static function run( $order_id, $by_hand = false ) {
		$order = class_exists( '\FluentCart\App\Models\Order' ) ? Fluent_Order::load( (int) $order_id ) : false;

		if ( ! $order || 'yes' !== $order->get_meta( Vies_Recheck::PENDING ) ) {
			return;
		}

		$model = $order->model();

		if ( in_array( (string) $model->status, array( 'canceled', 'failed' ), true ) || in_array( (string) $model->payment_status, array( 'refunded', 'failed' ), true ) ) {
			// Nothing was paid, or all was given back: no VAT to refund.
			self::clear( $order );
			$order->save();
			$order->add_order_note( __( 'The order is cancelled, failed or refunded, so its VAT number is no longer checked in VIES.', 'nashenski-commerce' ) );
			return;
		}

		// Not paid yet: wait, a paid order is what the refund is for. Cash on delivery stays unpaid until staff mark it, so it is asked.
		if ( ! $by_hand && 'pending' === (string) $model->payment_status && 'cod' !== $order->get_payment_method() ) {
			self::no_answer( $order, false );
			return;
		}

		$country = (string) $order->get_meta( self::COUNTRY );
		$shown   = (string) $order->get_meta( '_billing_vat_number' );
		$answer  = self::ask( $country, self::normalize( $shown, $country ) );

		if ( null === $answer || self::down( $answer ) ) {
			self::no_answer( $order, $by_hand );
			return;
		}

		$valid = is_array( $answer ) && ! empty( $answer['valid'] );

		self::clear( $order );
		$order->update_meta_data( '_nashenski_vat_number_is_validated', 'true' );
		$order->update_meta_data( '_nashenski_vat_number_is_valid', $valid ? 'true' : 'false' );

		if ( ! $valid ) {
			$order->save();
			/* translators: %s: VAT number */
			$order->add_order_note( sprintf( __( 'VIES says the VAT number %s is not valid, so the VAT charged stays.', 'nashenski-commerce' ), $shown ) );
			return;
		}

		$info = $order->get_meta( 'business_info' );

		// No VAT on the order, or FluentCart validated the number since (its reverse charge applies): nothing to refund.
		if ( (int) $model->tax_total + (int) $model->shipping_tax <= 0 || ( is_array( $info ) && ! empty( $info['tax_number_validated'] ) ) ) {
			$order->save();
			return;
		}

		$tax = class_exists( '\FluentCart\App\Modules\Tax\TaxModule' ) ? new \FluentCart\App\Modules\Tax\TaxModule() : null;

		if ( ! $tax || ! method_exists( $tax, 'canApplyVatValidation' ) || ! $tax->canApplyVatValidation( $country ) || self::excluded( $tax, $model ) ) {
			$order->save();
			/* translators: %s: VAT number */
			$order->add_order_note( sprintf( __( 'VIES confirmed the VAT number %s. The VAT charged stays: this order would not have been free of VAT.', 'nashenski-commerce' ), $shown ) );
			return;
		}

		$text = self::refund_text( $order );
		$order->update_meta_data( Vies_Recheck::REFUND, 'yes' );
		$order->save();
		$order->add_order_note( $text );

		$id  = (int) $model->id;
		$ids = array_map( 'absint', (array) get_option( self::REFUNDS, array() ) );
		update_option( self::REFUNDS, array_values( array_unique( array_merge( $ids, array( $id ) ) ) ), false );

		/* translators: %s: order number */
		$subject = sprintf( __( 'Refund the VAT of order %s', 'nashenski-commerce' ), $order->get_order_number() );
		wp_mail( get_option( 'admin_email' ), $subject, $text . "\n\n" . __( 'Open the order', 'nashenski-commerce' ) . ': ' . self::order_url( $id ) );
	}

	/**
	 * Filter fluent_cart/widgets/single_order_page: a "VAT number" box with the number and the check's answer
	 * and, while the number waits for VIES, "Check VIES again" for staff who may change orders.
	 *
	 * @param mixed $widgets Widgets.
	 * @param mixed $data    Page data, FluentCart's order under "order".
	 * @return array
	 */
	public static function widget( $widgets, $data ) {
		$widgets = is_array( $widgets ) ? $widgets : array();
		$model   = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! Orders::may_view_fluent() || ! is_object( $model ) || ! (int) $model->id ) {
			return $widgets;
		}

		$order  = new Fluent_Order( $model );
		$number = (string) $order->get_meta( '_billing_vat_number' );

		if ( '' === $number ) {
			return $widgets;
		}

		$waits = 'yes' === $order->get_meta( Vies_Recheck::PENDING );
		$info  = $order->get_meta( 'business_info' );
		$pill  = array( '', __( 'Not checked', 'nashenski-commerce' ) );

		if ( $waits ) {
			$pill = array( ' nashenski-pill--busy', __( 'Waiting for VIES', 'nashenski-commerce' ) );
		} elseif ( $order->meta_exists( '_nashenski_vat_number_is_valid' ) ) {
			$pill = 'true' === $order->get_meta( '_nashenski_vat_number_is_valid' ) ? array( ' nashenski-pill--done', __( 'Valid', 'nashenski-commerce' ) ) : array( ' nashenski-pill--bad', __( 'Not valid', 'nashenski-commerce' ) );
		} elseif ( is_array( $info ) && ! empty( $info['tax_number_validated'] ) ) {
			$pill = array( ' nashenski-pill--done', __( 'Valid', 'nashenski-commerce' ) );
		}

		$content = '<p class="nashenski-vat-line">' . esc_html( $number ) . ' <span class="nashenski-pill' . esc_attr( $pill[0] ) . '">' . esc_html( $pill[1] ) . '</span></p>';

		if ( $waits && Fluent_Phone_Checks::may() ) {
			// FluentCart draws widgets with innerHTML, so the button is a plain form to admin-post.php.
			$content .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
				. '<input type="hidden" name="nashenski_vies_order" value="' . esc_attr( (string) (int) $model->id ) . '">'
				. wp_nonce_field( self::ACTION, '_wpnonce', false, false )
				. '<button type="submit" class="el-button el-button--small">' . esc_html__( 'Check VIES again', 'nashenski-commerce' ) . '</button></form>';
		}

		$widgets[] = array(
			'type'    => 'html',
			'title'   => __( 'VAT number', 'nashenski-commerce' ),
			'content' => $content,
		);

		return $widgets;
	}

	/**
	 * Admin-post of "Check VIES again": asks VIES now and goes back to the FluentCart order.
	 */
	public static function press() {
		wp_safe_redirect( self::order_url( self::pressed() ) );
		exit;
	}

	/**
	 * The work of press(): refuses (403) a request without the nonce or the right, asks VIES for the order.
	 *
	 * @return int FluentCart order id.
	 */
	public static function pressed() {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		$id = isset( $_POST['nashenski_vies_order'] ) ? absint( wp_unslash( $_POST['nashenski_vies_order'] ) ) : 0;

		if ( ! $id || ! Fluent_Phone_Checks::may() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		self::run( $id, true );

		return $id;
	}

	/**
	 * Action admin_notices: one warning per FluentCart order whose VAT is to be refunded, for staff who may
	 * change orders.
	 */
	public static function show_notice() {
		$ids = (array) get_option( self::REFUNDS, array() );

		if ( ! $ids || ! Fluent_Phone_Checks::may() ) {
			return;
		}

		foreach ( array_slice( array_map( 'absint', $ids ), 0, 10 ) as $id ) {
			$order = Fluent_Order::load( $id );

			if ( ! $order ) {
				self::forget( $id );
				continue;
			}

			printf(
				'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a> | <a href="%4$s">%5$s</a></p></div>',
				esc_html( self::refund_text( $order ) ),
				esc_url( self::order_url( $id ) ),
				esc_html__( 'Open the order', 'nashenski-commerce' ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DONE . '&order=' . $id ), self::DONE ) ),
				esc_html__( 'Dismiss', 'nashenski-commerce' )
			);
		}
	}

	/**
	 * Dismiss link of the notice: the order leaves the list.
	 */
	public static function dismiss() {
		check_admin_referer( self::DONE );
		if ( ! class_exists( '\FluentCart\App\Services\Permission\PermissionManager' ) || ! \FluentCart\App\Services\Permission\PermissionManager::hasPermission( 'orders/can_refund' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nashenski-commerce' ), '', array( 'response' => 403 ) );
		}

		self::forget( absint( wp_unslash( $_GET['order'] ?? 0 ) ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Action fluent_cart/order_refunded: a full refund, or refunds that reach the order's VAT, end its notice.
	 *
	 * @param mixed $data order, refunded_amount, type (full or partial).
	 */
	public static function refunded( $data ) {
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;

		if ( ! is_object( $model ) || ! (int) $model->id ) {
			return;
		}

		// shortcut: FluentCart refunds carry no tax split, so a goods refund as large as the VAT also ends the notice; read the refund's lines if that misleads.
		if ( 'full' === ( $data['type'] ?? '' ) || (int) $model->total_refund >= (int) $model->tax_total + (int) $model->shipping_tax ) {
			self::forget( (int) $model->id );
		}
	}

	/**
	 * Action fluent_cart/receipt/thank_you/before_footer_buttons: why VAT was charged, while the number waits.
	 *
	 * @param mixed $config FluentCart's page data, the order under "order".
	 */
	public static function thank_you( $config ) {
		if ( self::waits( $config ) ) {
			echo '<p class="nashenski-note">' . esc_html( self::charged_text() ) . '</p>';
		}
	}

	/**
	 * Action fluent_cart/email/order_entitlements: the same text in the customer's paid email (not the
	 * payment_receipt context, which admin templates use too). FluentCart prints what listeners echo, so it is
	 * escaped here.
	 *
	 * @param mixed $data order and context.
	 */
	public static function email( $data ) {
		if ( is_array( $data ) && 'order_paid_customer' === ( $data['context'] ?? '' ) && self::waits( $data ) ) {
			echo '<p style="margin:16px 0">' . esc_html( self::charged_text() ) . '</p>';
		}
	}

	/**
	 * A VAT number as VIES takes it: upper case, letters and digits only, the country prefix taken off
	 * (Greece is EL at VIES and GR at FluentCart).
	 *
	 * @param mixed  $number  VAT number as typed.
	 * @param string $country Country code.
	 * @return string
	 */
	public static function normalize( $number, $country ) {
		$number = (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $number ) );

		foreach ( 'GR' === $country ? array( 'EL', 'GR' ) : array( $country ) as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $number, $prefix ) ) {
				return substr( $number, strlen( $prefix ) );
			}
		}

		return $number;
	}

	/**
	 * FluentCart's own VIES check, with this class's filter out of the way.
	 *
	 * @param string $country Country code.
	 * @param string $number  VAT number without the prefix.
	 * @return mixed The answer, null without FluentCart's tax module.
	 */
	private static function ask( $country, $number ) {
		if ( ! class_exists( '\FluentCart\App\Modules\Tax\TaxModule' ) || ! method_exists( '\FluentCart\App\Modules\Tax\TaxModule', 'validateVatForAdmin' ) ) {
			return null;
		}

		self::$asking = true;

		try {
			return ( new \FluentCart\App\Modules\Tax\TaxModule() )->validateVatForAdmin( $country, $number );
		} finally {
			self::$asking = false;
		}
	}

	/**
	 * FluentCart's excluded categories: with local reverse charge on, VAT stays when any product of the order is in
	 * one of them (TaxModule::handleVatValidation(), OrderResource's admin recalculation). Fee and sign-up fee lines
	 * are not products.
	 *
	 * @param object $tax   FluentCart's TaxModule.
	 * @param object $model FluentCart's order.
	 * @return bool
	 */
	private static function excluded( $tax, $model ) {
		$settings = method_exists( $tax, 'getSettings' ) ? (array) $tax->getSettings() : array();
		$rules    = (array) ( $settings['eu_vat_settings'] ?? array() );
		$excluded = array_map( 'intval', (array) ( $rules['vat_reverse_excluded_categories'] ?? array() ) );
		$items    = $model->order_items;
		$ids      = array();

		if ( 'yes' !== ( $rules['local_reverse_charge'] ?? 'no' ) || ! $excluded ) {
			return false;
		}

		foreach ( is_iterable( $items ) ? $items : array() as $item ) {
			if ( ! in_array( (string) $item->payment_type, array( 'fee', 'signup_fee' ), true ) && (int) $item->post_id ) {
				$ids[] = (int) $item->post_id;
			}
		}

		if ( ! $ids ) {
			return false;
		}

		$ids = array_values( array_unique( $ids ) );
		// As FluentCart's TaxModule::getTermsByProductIds() (protected): every term of the products, by term_taxonomy_id.
		$terms = wp_get_object_terms( $ids, get_taxonomies(), array( 'fields' => 'tt_ids' ) );
		$terms = is_wp_error( $terms ) ? array() : $terms;

		return (bool) array_intersect( array_map( 'intval', (array) $terms ), $excluded );
	}

	/**
	 * Whether an answer says VIES did not answer or was busy.
	 *
	 * @param mixed $answer Answer.
	 * @return bool
	 */
	private static function down( $answer ) {
		return is_wp_error( $answer ) && in_array( $answer->get_error_code(), self::DOWN, true );
	}

	/**
	 * Whether the order in hook data waits for VIES.
	 *
	 * @param mixed $data Hook data, the order (a model or an array with an id) under "order".
	 * @return bool
	 */
	private static function waits( $data ) {
		$model = is_array( $data ) ? ( $data['order'] ?? null ) : null;
		$id    = is_object( $model ) ? (int) ( $model->id ?? 0 ) : ( is_array( $model ) ? (int) ( $model['id'] ?? 0 ) : 0 );
		$order = $id > 0 && class_exists( '\FluentCart\App\Models\Order' ) ? Fluent_Order::load( $id ) : false;

		return $order && 'yes' === $order->get_meta( Vies_Recheck::PENDING );
	}

	/**
	 * VIES still does not answer: another try in an hour, or a note when the tries are used up or the
	 * button was pressed.
	 *
	 * @param Fluent_Order $order   Order.
	 * @param bool         $by_hand Pressed on the order page.
	 */
	private static function no_answer( $order, $by_hand ) {
		if ( $by_hand ) {
			$order->add_order_note( __( 'VIES still did not answer. Try again later.', 'nashenski-commerce' ) );
			return;
		}

		$tries = (int) $order->get_meta( Vies_Recheck::TRIES ) + 1;
		$order->update_meta_data( Vies_Recheck::TRIES, $tries );
		$order->save();

		if ( $tries < Vies_Recheck::MAX_TRIES ) {
			self::schedule( (int) $order->model()->id );
		} else {
			$order->add_order_note( __( 'The automatic VIES checks stopped after three days. Press "Check VIES again" on the order to try once more.', 'nashenski-commerce' ) );
		}
	}

	/**
	 * The number no longer waits (save() writes it).
	 *
	 * @param Fluent_Order $order Order.
	 */
	private static function clear( $order ) {
		$order->delete_meta_data( Vies_Recheck::PENDING );
		$order->delete_meta_data( Vies_Recheck::TRIES );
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
	 * The text of the activity log note, the email and the notice once VIES confirms.
	 *
	 * @param Fluent_Order $order Order.
	 * @return string
	 */
	private static function refund_text( $order ) {
		/* translators: 1: VAT number, 2: order number */
		return sprintf( __( 'VIES has now confirmed the VAT number %1$s of order %2$s, which was placed with VAT because VIES did not answer. Refund the VAT with a refund on the order in FluentCart; when the order has an invoice, the refund makes the credit note.', 'nashenski-commerce' ), (string) $order->get_meta( '_billing_vat_number' ), $order->get_order_number() );
	}

	/**
	 * FluentCart's order page.
	 *
	 * @param int $id FluentCart order id.
	 * @return string
	 */
	private static function order_url( $id ) {
		return admin_url( 'admin.php?page=fluent-cart#/orders/' . (int) $id . '/view' );
	}

	/**
	 * The next check of one order, in an hour.
	 *
	 * @param int $order_id FluentCart order id.
	 */
	private static function schedule( $order_id ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, self::JOB, array( $order_id ), 'nashenski' );
		}
	}

	/**
	 * Takes an order off the refund notice.
	 *
	 * @param int $order_id FluentCart order id.
	 */
	private static function forget( $order_id ) {
		$ids = array_map( 'absint', (array) get_option( self::REFUNDS, array() ) );

		if ( in_array( (int) $order_id, $ids, true ) ) {
			update_option( self::REFUNDS, array_values( array_diff( $ids, array( (int) $order_id ) ) ), false );
		}
	}
}
