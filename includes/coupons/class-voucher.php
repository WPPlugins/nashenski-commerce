<?php
/**
 * PDF vouchers: the rules shared by WooCommerce and FluentCart (docs/plans/coupons.md, C2).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Settings;
use Nashenski\Documents\Pdf_Renderer;
use Nashenski\Documents\Storage;
use Nashenski\Store\Orders;
use Nashenski\Store\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * A voucher is a store credit (Credit) that a paid order made, one for each unit of a voucher product.
 * It is a multi-purpose voucher: selling it carries no VAT (group А, no invoice); spending it is a payment
 * kept apart from discounts, taken off the total after VAT. This class holds what both shops share: the
 * amounts, the end date, the split of a payment over several vouchers, the PDF, and what the documents and
 * the NRA file read. The shop adapters (Woo_Voucher, and FluentCart's later) find the lines and keep the balances.
 */
class Voucher {

	/**
	 * Product meta "yes" on a voucher product; coupon meta holding the id of the order that sold it.
	 */
	const META = '_nashenski_voucher';

	/**
	 * Coupon line meta (WooCommerce): what the order took from this voucher.
	 */
	const PAID = '_nashenski_voucher_paid';

	/**
	 * Order meta: code => amount paid with vouchers. FluentCart keeps it here; WooCommerce keeps it on the coupon lines.
	 */
	const MAP = '_nashenski_voucher_payments';

	/**
	 * Selling order meta: the vouchers it made (id, code, amount, until), set once.
	 */
	const CODES = '_nashenski_voucher_codes';

	/**
	 * Selling order meta: the PDF attachment.
	 */
	const FILE = '_nashenski_voucher_file';

	/**
	 * The VAT rate of a voucher line: group А.
	 */
	const RATE = 0;

	/**
	 * The NRA payment type of an order paid in full with vouchers: "Another payment type".
	 */
	const PAYM = 5;

	/**
	 * Hooks of the documents and of the NRA file, for orders of both shops (they act only on voucher orders).
	 */
	public static function start() {
		add_filter( 'nashenski_vat_line_rate', array( __CLASS__, 'line_rate' ), 10, 3 );
		add_filter( 'nashenski_document_totals', array( __CLASS__, 'total_rows' ), 10, 2 );
		add_filter( 'nashenski_document_wants_invoice', array( __CLASS__, 'wants_invoice' ), 10, 2 );
		add_action( 'nashenski_document_table_printed', array( __CLASS__, 'invoice_note' ), 10, 2 );
	}

	/**
	 * Whether an order line is a voucher bought (a product marked as a voucher).
	 *
	 * @param object $item  Order line.
	 * @param object $order Order or refund.
	 * @return bool
	 */
	public static function is_line( $item, $order ) {
		if ( ! Credit::enabled() ) {
			return false;
		}

		if ( Orders::is_fluent( $order ) ) {
			// FluentCart: its adapter (part 2) answers; without it no line is a voucher.
			return class_exists( Fluent_Voucher::class ) && Fluent_Voucher::is_line( $item );
		}

		return $item instanceof \WC_Order_Item_Product && Woo_Voucher::is_product_id( $item->get_product_id() );
	}

	/**
	 * Whether an order sold vouchers (either shop): it made some (CODES) or has a voucher line. An order paid
	 * with a voucher did not. "Store credit instead of a refund" is not offered on an order that sold vouchers.
	 *
	 * @param object $order WooCommerce order or the FluentCart order view.
	 * @return bool
	 */
	public static function sold( $order ) {
		if ( $order->get_meta( self::CODES ) ) {
			return true;
		}

		foreach ( $order->get_items() as $item ) {
			if ( self::is_line( $item, $order ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every product line of the order is a voucher (and there is one).
	 *
	 * @param object $order Order.
	 * @return bool
	 */
	public static function is_only( $order ) {
		$lines = (array) $order->get_items();

		foreach ( $lines as $item ) {
			if ( ! self::is_line( $item, $order ) ) {
				return false;
			}
		}

		return (bool) $lines;
	}

	/**
	 * Whether the order has a voucher line.
	 *
	 * @param object $order Order or refund.
	 * @return bool
	 */
	public static function has_line( $order ) {
		foreach ( (array) $order->get_items() as $item ) {
			if ( self::is_line( $item, $order ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * What the order paid with vouchers: code => amount, in the order the vouchers were applied.
	 *
	 * @param object $order Order or refund.
	 * @return float[]
	 */
	public static function paid_on( $order ) {
		$paid = array();

		foreach ( (array) $order->get_items( 'coupon' ) as $item ) {
			$amount = (float) $item->get_meta( self::PAID );

			if ( $amount > 0 ) {
				$paid[ strtoupper( $item->get_code() ) ] = $amount;
			}
		}

		$map = $order->get_meta( self::MAP );

		return $paid ? $paid : array_filter( array_map( 'floatval', is_array( $map ) ? $map : array() ) );
	}

	/**
	 * Whether vouchers paid the whole order (something was paid with vouchers and nothing is left to pay).
	 *
	 * @param object $order Order.
	 * @return bool
	 */
	public static function pays_all( $order ) {
		return array_sum( self::paid_on( $order ) ) > 0 && (float) $order->get_total() <= 0;
	}

	/**
	 * The amount of each voucher of a line: what the customer paid for it with VAT, discounts taken off,
	 * split over the units; the last unit takes the cent that does not divide.
	 *
	 * @param float $paid     What the customer paid for the whole line.
	 * @param int   $quantity Units.
	 * @param int   $decimals Price decimals of the shop.
	 * @return float[] One amount per voucher.
	 */
	public static function unit_amounts( $paid, $quantity, $decimals = 2 ) {
		$quantity = max( 0, (int) $quantity );
		$paid     = round( (float) $paid, (int) $decimals );

		if ( ! $quantity || $paid <= 0 ) {
			return array();
		}

		$each    = round( $paid / $quantity, (int) $decimals );
		$amounts = array_fill( 0, $quantity, $each );

		$amounts[ $quantity - 1 ] = round( $paid - $each * ( $quantity - 1 ), (int) $decimals );

		return $amounts;
	}

	/**
	 * Splits what is left to pay over the vouchers in the order they were applied; each voucher takes at
	 * most its balance and at most what the vouchers before it left.
	 *
	 * @param float   $due      Order total after VAT, before vouchers.
	 * @param float[] $balances Code => balance.
	 * @param int     $decimals Price decimals of the shop.
	 * @return float[] Code => amount paid.
	 */
	public static function split( $due, array $balances, $decimals = 2 ) {
		$left = max( 0.0, (float) $due );
		$paid = array();

		foreach ( $balances as $code => $balance ) {
			$take          = round( min( max( 0.0, (float) $balance ), $left ), (int) $decimals );
			$paid[ $code ] = $take;
			$left          = round( $left - $take, (int) $decimals );
		}

		return $paid;
	}

	/**
	 * The last day a voucher bought at $time works, Y-m-d in the site's time zone (a sale just after local
	 * midnight is still that day's), or '' when vouchers have no end date.
	 *
	 * @param int $time Time of the sale.
	 * @return string
	 */
	public static function valid_until( $time ) {
		$months = max( 0, (int) Settings::get( 'coupons', 'voucher_months', 12 ) );

		if ( ! $months ) {
			return '';
		}

		$day = new \DateTime( '@' . (int) $time );
		$day->setTimezone( wp_timezone() );

		return $day->modify( '+' . $months . ' months' )->format( 'Y-m-d' );
	}

	/**
	 * Whether the order that sold a voucher was cancelled or fully refunded: the voucher is worth nothing
	 * from then on, and no spending order may give money back to it.
	 *
	 * @param int  $selling_id The selling order's id (what Voucher::META holds).
	 * @param bool $fluent     Whether it is a FluentCart order (ids of the two shops can be the same number).
	 * @return bool
	 */
	public static function is_closed( $selling_id, $fluent = false ) {
		$order = $selling_id ? Orders::get( $fluent ? Orders::PREFIX . (int) $selling_id : (int) $selling_id ) : false;

		// A selling order that cannot be read (deleted) leaves the voucher as it is.
		if ( ! $order ) {
			return false;
		}

		return self::order_is_closed( $order );
	}

	/**
	 * Whether a selling order itself was cancelled or fully refunded (see is_closed()).
	 *
	 * @param object $order Selling order (WooCommerce order or FluentCart order view).
	 * @return bool
	 */
	public static function order_is_closed( $order ) {
		// FluentCart keeps the status of a fully refunded order (completed) and says so in its payment status.
		$refunded = Orders::is_fluent( $order ) && method_exists( $order, 'model' ) && 'refunded' === (string) $order->model()->payment_status;

		return $refunded || in_array( (string) $order->get_status(), array( 'cancelled', 'canceled', 'refunded' ), true );
	}

	/**
	 * The message when a store credit or voucher is used while the coupon module is off.
	 *
	 * @return string
	 */
	public static function off_message() {
		return __( 'Store credit and vouchers are switched off in this shop.', 'nashenski-commerce' );
	}

	/**
	 * The message when a store credit or voucher is applied to a cart that buys a voucher.
	 *
	 * @return string
	 */
	public static function buying_message() {
		return __( 'A voucher or store credit cannot pay for a voucher.', 'nashenski-commerce' );
	}

	/**
	 * The text of what an order paid with a voucher.
	 *
	 * @param string $code Voucher code.
	 * @return string
	 */
	public static function paid_label( $code ) {
		/* translators: %s: voucher code */
		return sprintf( __( 'Paid with voucher %s', 'nashenski-commerce' ), strtoupper( $code ) );
	}

	/**
	 * A voucher is group А: no VAT when it is sold, also on a shop with taxes off, where the shop's group would apply.
	 *
	 * @param mixed  $rate  Rate, or "А - 0" style text with the group.
	 * @param object $item  Order line.
	 * @param object $order Order or refund.
	 * @return mixed
	 */
	public static function line_rate( $rate, $item, $order ) {
		if ( ! self::is_line( $item, $order ) ) {
			return $rate;
		}

		return false !== strpos( (string) $rate, ' - ' ) ? \Nashenski\Core\Vat::with_group( self::RATE ) : self::RATE;
	}

	/**
	 * The documents show what vouchers paid, before the payable total: the goods and their VAT stay in full.
	 *
	 * @param array                            $rows  Total rows.
	 * @param \Nashenski\Documents\Order_Lines $lines Lines and totals of the document.
	 * @return array
	 */
	public static function total_rows( $rows, $lines ) {
		$order = $lines->wc_order;
		$paid  = Orders::is_refund( $order ) ? array() : self::paid_on( $order );

		if ( ! $paid ) {
			return $rows;
		}

		$out = array();

		foreach ( $rows as $key => $row ) {
			if ( 'total' === $key ) {
				foreach ( $paid as $code => $amount ) {
					$out[ 'voucher-' . sanitize_title_with_dashes( $code ) ] = array(
						'label' => self::paid_label( $code ) . ':',
						'value' => Shop::price_html( $amount, (string) $order->get_currency() ),
					);
				}
			}

			$out[ $key ] = $row;
		}

		return $out;
	}

	/**
	 * Selling a voucher is no supply of goods, so an order of vouchers alone gets no invoice (also when
	 * the customer ticked the company box); with goods the invoice covers the goods.
	 *
	 * @param bool   $value Whether the order gets an invoice.
	 * @param object $order Order.
	 * @return bool
	 */
	public static function wants_invoice( $value, $order ) {
		return $value && ! self::is_only( $order );
	}

	/**
	 * One line on an invoice of an order that also sold a voucher: why the voucher is not on it.
	 *
	 * @param object $order Order or refund of the document.
	 * @param object $pdf   The PDF printer.
	 */
	public static function invoice_note( $order, $pdf ) {
		if ( ! empty( $pdf->doc->order_lines->invoice ) && self::has_line( $order ) ) {
			echo '<p class="nashenski-doc__small">' . esc_html__( 'A voucher bought with this order is not on this invoice: selling a voucher is not a supply of goods and carries no VAT.', 'nashenski-commerce' ) . '</p>';
		}
	}

	/**
	 * What a customer's own page (WooCommerce's My Account > Downloads, FluentCart's portal) shows of the voucher PDF
	 * of an order: the voucher names, the order, its date, the end date and the download link, which is the secure
	 * link of the order page (Storage::download() checks who asks; the file's path is never given out).
	 *
	 * @param object $order Selling order (WooCommerce order or FluentCart order view) of the customer.
	 * @return array Empty without a PDF, when its file is gone or cannot be read (the link would end on the 404 page), or when
	 *               the order was cancelled or fully refunded (its vouchers are worth 0).
	 */
	public static function pdf_entry( $order ) {
		$file = absint( $order->get_meta( self::FILE ) );
		$path = $file ? get_attached_file( $file ) : '';

		if ( ! $path || ! is_readable( $path ) || self::order_is_closed( $order ) ) {
			return array();
		}

		$names = array();

		foreach ( (array) $order->get_items() as $item ) {
			if ( self::is_line( $item, $order ) ) {
				$names[] = (string) $item->get_name();
			}
		}

		$until = '';

		// Every voucher of an order is made at once, with the same end date.
		foreach ( (array) $order->get_meta( self::CODES ) as $made ) {
			$until = (string) ( $made['until'] ?? '' );

			if ( '' !== $until ) {
				break;
			}
		}

		$created = $order->get_date_created();
		$format  = get_option( 'date_format' );

		return array(
			'name'  => implode( ', ', array_unique( array_filter( $names, 'strlen' ) ) ),
			'order' => (string) $order->get_order_number(),
			'date'  => $created ? wp_date( $format, $created->getTimestamp() ) : '', // The day in the site time zone: an order at 00:30 local time is that day, not the one before.
			'until' => $until,
			'when'  => '' !== $until ? date_i18n( $format, strtotime( $until ) ) : '',
			'url'   => Storage::order_document_url( $order, self::FILE ),
		);
	}

	/**
	 * The PDF of some vouchers, one page each: the shop's name and logo, the amount, the code, the end date,
	 * the terms and the shop's contacts. How it looks comes from the "Voucher design" settings (Voucher_Style) only,
	 * never from the PDF appearance of the invoices.
	 *
	 * @param array[] $vouchers Rows with code, amount (text) and until (text, '' for no end date).
	 * @return string PDF.
	 */
	public static function render( array $vouchers ) {
		$doc      = self::document( $vouchers );
		$renderer = new Pdf_Renderer( $doc );
		$renderer->use_view( __DIR__ . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'voucher.php' );
		$renderer->use_paper( $doc->style['paper'] );

		return $renderer->render();
	}

	/**
	 * What the voucher template prints: the shop, its logo, the look from the Voucher design settings, the wording
	 * and the vouchers.
	 *
	 * @param array[] $vouchers Rows with code, amount (text) and until (text, '' for no end date).
	 * @return object
	 */
	public static function document( array $vouchers ) {
		$style = Voucher_Style::get();

		return (object) array(
			'shop'       => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'logo'       => Voucher_Style::logo(),
			'style'      => $style,
			'sizes'      => Voucher_Style::sizes( $style['font_size'] ),
			'title'      => '' !== $style['title'] ? $style['title'] : __( 'Voucher', 'nashenski-commerce' ),
			'show_until' => 'no' !== $style['expiry'],
			'contacts'   => 'no' !== $style['contacts'] ? Voucher_Style::contacts() : array(),
			'vouchers'   => $vouchers,
			'terms'      => '' !== $style['note'] ? array( $style['note'] ) : array(
				__( 'Enter the code at checkout. What the order does not use stays on the voucher.', 'nashenski-commerce' ),
				__( 'The voucher cannot be exchanged for cash.', 'nashenski-commerce' ),
			),
		);
	}

	/**
	 * Makes the PDF of an order's vouchers and keeps it in the protected documents folder, in place of
	 * the one made before.
	 *
	 * @param object  $order    Selling order (WooCommerce order or FluentCart order).
	 * @param array[] $vouchers Rows with code, amount (text) and until (text, '' for no end date).
	 * @return int Attachment id, 0 when nothing was stored.
	 */
	public static function write_pdf( $order, array $vouchers ) {
		$id = Storage::save( uniqid( wp_rand(), true ), 'pdf', self::render( $vouchers ) );

		if ( ! $id ) {
			return 0;
		}

		$old = $order->get_meta( self::FILE );

		if ( $old ) {
			wp_delete_attachment( $old );
		}

		$order->update_meta_data( self::FILE, $id );
		$order->save();

		return $id;
	}
}
