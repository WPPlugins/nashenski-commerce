<?php
/**
 * Which documents an order gets, and when.
 *
 * @package Nashenski
 */

namespace Nashenski\Documents;

use Nashenski\Settings\Import_Sources;
use Nashenski\Documents\Storage;
use Nashenski\Invoice\Document;
use Nashenski\Documents\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the documents of orders and refunds. A failure never breaks a checkout or a status
 * change: it is logged and noted on the order.
 */
class Order_Files {
	/**
	 * Order meta: documents were skipped while numbering was paused (one note per order).
	 */
	const PAUSED_META = '_nashenski_documents_paused';

	/**
	 * Whether documents are paused for the old N-18 plugin. The order gets one note about it.
	 *
	 * @param \WC_Order|false $order Order.
	 * @return bool
	 */
	public static function paused( $order ) {
		if ( ! Import_Sources::n18_paused() ) {
			return false;
		}

		if ( $order && ! $order->get_meta( self::PAUSED_META ) ) {
			/* translators: %s: why documents are paused */
			$order->add_order_note( sprintf( __( 'No documents were made. %s', 'nashenski-commerce' ), Import_Sources::paused_reason() ) );
			$order->update_meta_data( self::PAUSED_META, 'yes' );
			$order->save();
		}

		return true;
	}

	/**
	 * Whether "Invoices and N-18" is on (the order document is made either way).
	 *
	 * @return bool
	 */
	public static function documents_on() {
		return 'yes' === \Nashenski\Core\Settings::get( 'modules', 'documents' );
	}

	/**
	 * Whether documents are made when the order is placed (the default), not at completion.
	 *
	 * @return bool
	 */
	public static function default_trigger() {
		return in_array( (string) \Nashenski\Core\Settings::get( 'documents', 'issue_on' ), array( '', 'order_created' ), true );
	}

	/**
	 * All documents of an order and its refunds. A bank transfer invoice waits for the payment.
	 *
	 * @param int $order_id Order id.
	 * @return bool Whether the job ran without an error; a paused shop or a job put off for later counts as true.
	 */
	public static function make_documents( $order_id ) {
		return self::guarded(
			$order_id,
			'Documents for order #%1$s were not generated: %2$s',
			function ( $order ) use ( $order_id ) {
				if ( self::paused( $order ) || self::waits( 'make_documents', array( $order_id ) ) ) {
					return;
				}

				self::make( Receipt::class, $order );

				if ( self::documents_on() && self::wants_invoice( $order ) ) {
					$bacs    = 'bacs' === $order->get_payment_method();
					$invoice = ! $bacs || $order->is_paid() || $order->get_meta( '_nashenski_invoice_file' );

					// Invoice, proforma, then the invoice copy: the order the files were always made in.
					if ( $invoice ) {
						self::make( Tax_Invoice::class, $order );
					}

					if ( $bacs ) {
						self::make( Proforma_Invoice::class, $order );
					}

					if ( $invoice ) {
						self::wants_invoice_copy( $order );
					}
				}

				self::refund_documents( $order );
			}
		);
	}

	/**
	 * The invoice of a bank transfer order once it is paid, then the documents of its refunds.
	 *
	 * @param int $order_id Order id.
	 */
	public static function generate_invoice_when_paid( $order_id ) {
		self::guarded(
			$order_id,
			'Invoice for order #%1$s was not generated: %2$s',
			function ( $order ) use ( $order_id ) {
				// The order number is checked: a renewal has it removed until it is numbered.
				$due = $order && 'bacs' === $order->get_payment_method() && $order->get_meta( '_nashenski_receipt_number' ) && self::documents_on()
					&& $order->is_paid() && ! $order->get_meta( '_nashenski_invoice_file' ) && self::wants_invoice( $order );

				if ( $due && ! self::paused( $order ) && ! self::waits( 'generate_invoice_when_paid', array( $order_id ) ) ) {
					self::make( Tax_Invoice::class, $order );
					self::wants_invoice_copy( $order );
					self::refund_documents( $order );
				}
			}
		);
	}

	/**
	 * Card gateways set the transaction id after checkout, so the sale document made then has none
	 * in its text and QR code. Once the payment is complete with an id, that document and an invoice
	 * made with it are made again under the same numbers.
	 *
	 * @param int $order_id Order id.
	 */
	public static function refresh_when_paid( $order_id ) {
		self::guarded(
			$order_id,
			'Documents for order #%1$s were not updated after the payment: %2$s',
			function ( $order ) use ( $order_id ) {
				if ( ! $order || '' === (string) $order->get_transaction_id() || ! $order->get_meta( Receipt::FILE_META ) ) {
					return;
				}

				if ( self::paused( $order ) || self::waits( 'refresh_when_paid', array( $order_id ) ) ) {
					return;
				}

				self::make( Receipt::class, $order );

				// Only files that exist: the copy is not mailed to the accountant a second time.
				$invoice_files = array(
					Tax_Invoice::FILE_META         => false,
					'_nashenski_invoice_copy_file' => true,
				);

				foreach ( $invoice_files as $meta => $copy ) {
					if ( $order->get_meta( $meta ) ) {
						self::make( Tax_Invoice::class, $order, $copy );
					}
				}
			}
		);
	}

	/**
	 * The proforma of a bank transfer order at checkout.
	 *
	 * @param int $order_id Order id.
	 */
	public static function make_proforma( $order_id ) {
		self::guarded(
			$order_id,
			'Proforma for order #%1$s was not generated: %2$s',
			function ( $order ) {
				if ( self::documents_on() && self::wants_proforma( $order ) && 'bacs' === $order->get_payment_method() && ! self::paused( $order ) ) {
					self::make( Proforma_Invoice::class, $order );
				}
			}
		);
	}

	/**
	 * Whether the order gets an invoice: it has one, or invoices are on and the customer asked for one.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function wants_invoice( $order ) {
		$value = $order->get_meta( '_nashenski_invoice_file' ) || ( Mode::enabled() && $order->get_meta( '_billing_nashenski_is_company' ) );

		return apply_filters( 'nashenski_document_wants_invoice', $value, $order );
	}

	/**
	 * Whether a bank transfer order gets a proforma (as it gets an invoice, unless filtered).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function wants_proforma( $order ) {
		return apply_filters( 'nashenski_document_wants_proforma', self::wants_invoice( $order ), $order );
	}

	/**
	 * The documents of one refund: always its order document; the credit note when the order has
	 * (or gets) an invoice. A bank transfer order waits for its invoice under the default trigger.
	 *
	 * @param int $refund_id Refund id.
	 * @param int $order_id  Order id.
	 */
	public static function make_refund_documents( $refund_id, $order_id ) {
		$order = \Nashenski\Store\Orders::get( $order_id );

		if ( self::paused( $order ) || self::waits( 'make_refund_documents', array( $refund_id, $order_id ) ) ) {
			return;
		}

		self::make( Receipt::class, $refund_id );

		// Under the default trigger a bank transfer order gets credit notes once its invoice exists.
		$invoiced = 'bacs' !== $order->get_payment_method() || ! self::default_trigger() || $order->get_meta( '_nashenski_invoice_file' );

		if ( $invoiced && self::documents_on() && self::wants_invoice( $order ) ) {
			self::make( Credit_Note::class, $refund_id );
			self::wants_credit_note_copy( $refund_id, $order_id );
		}
	}

	/**
	 * The invoice copy as its own file, sent to the accountant (separate copies on).
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function wants_invoice_copy( $order ) {
		if ( self::separate_copies() ) {
			self::mail_accountant( $order->get_id(), self::make( Tax_Invoice::class, $order, true ) );
		}
	}

	/**
	 * The credit note copy as its own file, sent to the accountant (separate copies on).
	 *
	 * @param int $refund_id Refund id.
	 * @param int $order_id  Order id.
	 */
	public static function wants_credit_note_copy( $refund_id, $order_id ) {
		if ( self::separate_copies() ) {
			self::mail_accountant( $order_id, self::make( Credit_Note::class, $refund_id, true ) );
		}
	}

	/**
	 * Emails a document's Bulgarian file to the accountant, when an address is saved and the file exists.
	 *
	 * @param int    $order_id Order id.
	 * @param object $document Document.
	 */
	public static function mail_accountant( $order_id, $document ) {
		$file = \Nashenski\Core\Settings::get( 'documents', 'accountant_email' ) ? $document->wc_order->get_meta( $document->meta ) : 0;
		$path = $file ? get_attached_file( $file ) : false;

		if ( ! $path || ! file_exists( $path ) ) {
			return;
		}

		// The accountant mail is a WooCommerce email; FluentCart-only shops send its texts with wp_mail.
		if ( ! function_exists( 'WC' ) ) {
			Fluent_Customer::mail_accountant( $order_id, $path, File_Name::for_record( $document->wc_order, $document->meta ) );
			return;
		}

		WC()->mailer();
		( new Accountant_Mail() )->trigger( $order_id, array( $path ) );
	}

	/**
	 * The files of an order and its refunds, with their links.
	 *
	 * @param \WC_Order $main_order Order.
	 * @return array Each with meta, name, file_url and file_url_en ('' without an English file).
	 */
	public static function order_files( $main_order ) {
		$names = array(
			'_nashenski_receipt_file'          => __( 'Order document', 'nashenski-commerce' ),
			'_nashenski_invoice_file'          => __( 'Invoice', 'nashenski-commerce' ),
			'_nashenski_invoice_copy_file'     => __( 'Invoice copy', 'nashenski-commerce' ),
			'_nashenski_refund_file'           => __( 'Refund document', 'nashenski-commerce' ),
			'_nashenski_credit_note_file'      => __( 'Credit note', 'nashenski-commerce' ),
			'_nashenski_credit_note_copy_file' => __( 'Credit note copy', 'nashenski-commerce' ),
			'_nashenski_proforma_file'         => __( 'Proforma', 'nashenski-commerce' ),
		);
		$files = array();

		foreach ( array_merge( array( $main_order ), $main_order->get_refunds() ) as $record ) {
			foreach ( $names as $meta => $name ) {
				if ( $record->get_meta( $meta ) ) {
					$files[] = array(
						'meta'        => $meta,
						'name'        => $name,
						'file_url'    => Storage::order_document_url( $record, $meta ),
						'file_url_en' => $record->get_meta( $meta . '_en' ) ? Storage::order_document_url( $record, $meta . '_en' ) : '',
					);
				}
			}
		}

		return apply_filters( 'nashenski_document_files', $files, $main_order );
	}

	/**
	 * The customer's links to the invoice and credit notes (and their copies), each with its English file:
	 * the customer's order page on WooCommerce, the thank-you page and portal on FluentCart.
	 *
	 * @param object $order Order.
	 * @return string HTML, '' without any.
	 */
	public static function customer_links( $order ) {
		$labels = array(
			'_nashenski_invoice_file'          => __( 'Download the invoice', 'nashenski-commerce' ),
			'_nashenski_invoice_copy_file'     => __( 'Download the invoice copy', 'nashenski-commerce' ),
			'_nashenski_credit_note_file'      => __( 'Download the credit note', 'nashenski-commerce' ),
			'_nashenski_credit_note_copy_file' => __( 'Download the credit note copy', 'nashenski-commerce' ),
		);
		$html   = '';

		foreach ( self::order_files( $order ) as $file ) {
			if ( ! isset( $labels[ $file['meta'] ] ) ) {
				continue;
			}

			$html .= '<p><a target="_blank" href="' . esc_url( $file['file_url'] ) . '" class="nashenski-ui button nashenski-docs__button">' . esc_html( $labels[ $file['meta'] ] ) . '</a>';

			if ( $file['file_url_en'] ) {
				$html .= ' <a target="_blank" href="' . esc_url( $file['file_url_en'] ) . '" class="nashenski-ui button nashenski-docs__button" lang="en">' . esc_html__( 'English', 'nashenski-commerce' ) . '</a>';
			}

			$html .= '</p>';
		}

		return $html;
	}

	/**
	 * Runs a document step that waited for the data update (the Storage::WAIT_HOOK job).
	 *
	 * @param string     $step     make_documents, generate_invoice_when_paid, refresh_when_paid or make_refund_documents.
	 * @param int|string $id       Order id, or refund id (FluentCart's fc-12, fc-12-r41).
	 * @param int|string $order_id Order id of the refund.
	 */
	public static function after_update( $step, $id, $order_id = 0 ) {
		list( $id, $order_id ) = self::job_ids( array( $id, $order_id ) );

		$option = Storage::WAIT_OPTION . implode( '_', array_filter( array( $step, $id, $order_id ) ) );

		// An order or refund deleted meanwhile has nothing to make: its step stops waiting.
		if ( ! \Nashenski\Store\Orders::get( $id ) || ( $order_id && ! \Nashenski\Store\Orders::get( $order_id ) ) ) {
			\Nashenski\Store\Shop::log( sprintf( 'Documents step %s for #%s dropped: the order or refund no longer exists.', $step, $id ) );
			delete_option( $option );
			return;
		}

		if ( 'make_refund_documents' === $step ) {
			self::guarded(
				$order_id,
				'Refund documents for order #%1$s were not generated: %2$s',
				function () use ( $id, $order_id ) {
					self::make_refund_documents( $id, $order_id );
				}
			);
		} elseif ( in_array( $step, array( 'make_documents', 'generate_invoice_when_paid', 'refresh_when_paid' ), true ) ) {
			self::$step( $id );
		}
		// The step has run; one that waited again keeps its option (waits()).
		if ( \Nashenski\Upgrade\Upgrade::ready() ) {
			delete_option( $option );
		}
	}

	/**
	 * Schedules the retry job again for each step that still waits and has none: deactivating the plugin
	 * deletes its jobs. Upgrade::resume() calls it on admin and cron requests.
	 */
	public static function requeue() {
		foreach ( wp_load_alloptions() as $name => $value ) {
			if ( 0 !== strpos( $name, Storage::WAIT_OPTION ) ) {
				continue;
			}
			$ids  = explode( ',', (string) $value );
			$args = array_merge( array( array_shift( $ids ) ), self::job_ids( $ids ) );
			// Pending or running: never a second job for the same step.
			if ( ! as_has_scheduled_action( Storage::WAIT_HOOK, $args, 'nashenski' ) ) {
				as_schedule_single_action( time(), Storage::WAIT_HOOK, $args, 'nashenski' );
			}
		}
	}

	/**
	 * Order and refund ids as a waiting step keeps them: FluentCart's fc-12 and fc-12-r41 as they are,
	 * any other as a whole number.
	 *
	 * @param array $ids Ids.
	 * @return array
	 */
	private static function job_ids( array $ids ) {
		return array_map(
			function ( $id ) {
				return \Nashenski\Store\Orders::from_request( $id, true );
			},
			$ids
		);
	}

	/**
	 * While the data update runs no document number is taken, so a step that takes one waits: it
	 * runs again from Action Scheduler every 5 minutes until the update has finished.
	 *
	 * @param string $step Method of this class.
	 * @param int[]  $ids  Its arguments.
	 * @return bool Whether the step waits.
	 */
	private static function waits( $step, $ids ) {
		if ( \Nashenski\Upgrade\Upgrade::ready() ) {
			return false;
		}

		$args = array_merge( array( $step ), self::job_ids( $ids ) );
		// One autoloaded option per step, so two orders never overwrite a shared list; requeue() reads it.
		add_option( Storage::WAIT_OPTION . implode( '_', $args ), implode( ',', $args ), '', true );

		// Pending only: the retry job that runs this step now still counts as scheduled, and must not stop the next one.
		$pending = array(
			'hook'     => Storage::WAIT_HOOK,
			'args'     => $args,
			'group'    => 'nashenski',
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		);
		if ( function_exists( 'as_schedule_single_action' ) && ! as_get_scheduled_actions( $pending, 'ids' ) ) {
			as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, Storage::WAIT_HOOK, $args, 'nashenski' );
		}

		return true;
	}

	/**
	 * Logs a document failure and notes it on the order (a failing note is logged too).
	 *
	 * @param int             $order_id Order id.
	 * @param \WC_Order|false $order    Order.
	 * @param string          $line     Log line.
	 * @param string          $message  The error, for the note.
	 */
	public static function log_failure( $order_id, $order, $line, $message ) {
		\Nashenski\Store\Shop::log( $line );

		try {
			/* translators: %s: the error */
			$order->add_order_note( sprintf( __( 'Some documents were not generated: %s', 'nashenski-commerce' ), $message ) );
		} catch ( \Throwable $e ) {
			\Nashenski\Store\Shop::log( sprintf( 'Order note for order #%s was not added: %s', $order_id, $e->getMessage() ) );
		}
	}

	/**
	 * Runs a document job on an order; any failure is logged and noted.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $line     Log line with %1$s for the id and %2$s for the error.
	 * @param callable $job      Job, given the order.
	 * @return bool Whether the job ran without an error.
	 */
	private static function guarded( $order_id, $line, $job ) {
		$order = \Nashenski\Store\Orders::get( $order_id );

		try {
			$job( $order );
			return true;
		} catch ( \Throwable $e ) {
			self::log_failure( $order_id, $order, sprintf( $line, $order_id, $e->getMessage() ), $e->getMessage() );
			return false;
		}
	}

	/**
	 * Makes a document's files.
	 *
	 * @param string $type   Document class.
	 * @param mixed  $source Order, or refund id.
	 * @param bool   $copy   The copy as a file of its own.
	 * @return object The document.
	 */
	private static function make( $type, $source, $copy = false ) {
		$document = new $type( $source, $copy );
		$document->write_pdf();

		return $document;
	}

	/**
	 * Whether the copies are files of their own ("Generate separate copy documents").
	 *
	 * @return bool
	 */
	private static function separate_copies() {
		return 'yes' === \Nashenski\Core\Settings::get( 'documents', 'copies' );
	}

	/**
	 * The documents of every refund of an order.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function refund_documents( $order ) {
		foreach ( $order->get_refunds() as $refund ) {
			self::make_refund_documents( $refund->get_id(), $refund->get_parent_id() );
		}
	}
}
