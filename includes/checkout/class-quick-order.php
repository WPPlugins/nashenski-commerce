<?php
/**
 * Quick order.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Checkout;

use Nashenski\Carts\Tracker;

defined( 'ABSPATH' ) || exit;

/**
 * Quick order: a "Quick order" button on the product page and/or the cart opens a short form. The
 * form is loaded by a request, so cached pages still show a fresh nonce. The submission becomes a
 * WooCommerce order with the "Quick order" status. That status reserves no stock and sends no payment
 * link; the owner confirms it by changing the status to "Pending payment" and sending the customer
 * invoice, which carries the payment link.
 *
 * The owner picks a ready-made field template (or builds a custom one), how the form appears
 * (dialog, inline under the button, side panel) and the phone format the form expects. The phone is
 * validated on the server and shaped by a small mask in the browser: Bulgarian numbers only, local
 * or international.
 */
class Quick_Order {
	/** Order status key without the "wc-" prefix (WooCommerce adds it). */
	const STATUS = 'nash-quick';

	const NONCE = 'nashenski_quick_order';

	/** Submissions per IP address in the window below. */
	const RATE_LIMIT  = 5;
	const RATE_WINDOW = 600;

	/** Order meta: when the shopper gave consent to be contacted. */
	const META_CONSENT = '_nashenski_quick_order_consent';

	/** Placement ids; the translated labels come from placements(), which must not run before init. */
	const PLACEMENT_IDS = array( 'product', 'cart', 'both' );

	/** The phone field's pattern with Bulgaria as the country: (+359), +359, 00359 or 0, then 9 digits from 8 or 9, separators allowed. */
	const BG_MOBILE_PATTERN = '(?:\\(?(?:\\+|00)?359\\)?|0)[\\s.\\/\\-]*[89](?:[\\s.\\/\\-]*[0-9]){8}[\\s]*';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', array( __CLASS__, 'register_status' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_status' ) );
		// The posts-table orders list prints label_count as is; the HPOS list adds the grey count itself.
		add_filter( 'views_edit-shop_order', array( __CLASS__, 'grey_count' ) );
		// Quick orders wait for the owner, so they count in the Orders menu bubble with the processing ones.
		add_filter( 'woocommerce_menu_order_count', array( __CLASS__, 'menu_count' ) );

		if ( ! self::enabled() ) {
			return;
		}

		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'add_email' ) );

		$placement = \Nashenski\Core\Settings::choice( 'quick_order', 'place', array_flip( self::PLACEMENT_IDS ) );

		if ( in_array( $placement, array( 'product', 'both' ), true ) ) {
			add_action( 'woocommerce_after_add_to_cart_form', array( __CLASS__, 'button' ) );
		}

		if ( in_array( $placement, array( 'cart', 'both' ), true ) ) {
			add_action( 'woocommerce_after_cart_totals', array( __CLASS__, 'button' ) );
		}

		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'wp_ajax_nashenski_quick_order_submit', array( __CLASS__, 'submit_ajax' ) );
		add_action( 'wp_ajax_nopriv_nashenski_quick_order_submit', array( __CLASS__, 'submit_ajax' ) );
	}

	/**
	 * Enabled.
	 *
	 * @return string Result.
	 */
	public static function enabled() {
		return 'yes' === \Nashenski\Core\Settings::get( 'modules', 'quick_order' );
	}

	/**
	 * Placements.
	 *
	 * @return array Result.
	 */
	public static function placements() {
		return array(
			'product' => __( 'Product page', 'nashenski-commerce' ),
			'cart'    => __( 'Cart', 'nashenski-commerce' ),
			'both'    => __( 'Product page and cart', 'nashenski-commerce' ),
		);
	}

	/**
	 * How the form appears when the button is pressed.
	 */
	public static function appearances() {
		return array(
			'modal'  => __( 'Dialog window (a pop-up in the middle)', 'nashenski-commerce' ),
			'inline' => __( 'Inline, under the button', 'nashenski-commerce' ),
			'side'   => __( 'Sliding panel from the right', 'nashenski-commerce' ),
		);
	}

	/**
	 * Ready-made field templates. "Custom" leaves the field list to the per-field toggles.
	 */
	public static function templates() {
		$all = array_keys( self::optional_fields() );

		return array(
			'minimal'  => array(
				'label'  => __( 'Minimal (name, phone, email)', 'nashenski-commerce' ),
				'fields' => array(),
			),
			'callback' => array(
				'label'  => __( 'Callback request', 'nashenski-commerce' ),
				'fields' => array( 'preferred_time', 'message' ),
			),
			'standard' => array(
				'label'  => __( 'Short order (town, address, quantity)', 'nashenski-commerce' ),
				'fields' => array( 'town', 'address', 'quantity' ),
			),
			'full'     => array(
				'label'  => __( 'Full order (every field)', 'nashenski-commerce' ),
				'fields' => $all,
			),
			'custom'   => array(
				'label'  => __( 'Custom (choose the fields below)', 'nashenski-commerce' ),
				'fields' => null,
			),
		);
	}

	/**
	 * The phone formats the form can ask for. Both end in the same canonical value.
	 */
	public static function phone_formats() {
		return array(
			'local'         => __( 'National (0888 123 456)', 'nashenski-commerce' ),
			'international' => __( 'International (+359 88 123 4567)', 'nashenski-commerce' ),
		);
	}

	/**
	 * Phone format.
	 *
	 * @return mixed Result.
	 */
	public static function phone_format() {
		return \Nashenski\Core\Settings::choice( 'quick_order', 'phone_format', self::phone_formats() );
	}

	/**
	 * Dial codes for the countries the form can be set to. A country not in the table is still
	 * accepted, it is only checked by length.
	 */
	public static function dial_codes() {
		return array(
			'AL' => '355',
			'AT' => '43',
			'AU' => '61',
			'BE' => '32',
			'BG' => '359',
			'BR' => '55',
			'CA' => '1',
			'CH' => '41',
			'CY' => '357',
			'CZ' => '420',
			'DE' => '49',
			'DK' => '45',
			'EE' => '372',
			'ES' => '34',
			'FI' => '358',
			'FR' => '33',
			'GB' => '44',
			'GR' => '30',
			'HR' => '385',
			'HU' => '36',
			'IE' => '353',
			'IL' => '972',
			'IN' => '91',
			'IS' => '354',
			'IT' => '39',
			'JP' => '81',
			'LT' => '370',
			'LU' => '352',
			'LV' => '371',
			'MT' => '356',
			'MX' => '52',
			'NL' => '31',
			'NO' => '47',
			'NZ' => '64',
			'PL' => '48',
			'PT' => '351',
			'RO' => '40',
			'RS' => '381',
			'SE' => '46',
			'SI' => '386',
			'SK' => '421',
			'TR' => '90',
			'US' => '1',
			'ZA' => '27',
		);
	}

	/**
	 * The country the phone numbers are in: the saved setting, else the shop country, else Bulgaria.
	 */
	public static function phone_country() {
		$saved = \Nashenski\Core\Settings::get( 'quick_order', 'phone_country' );
		$codes = self::dial_codes();

		if ( $saved && isset( $codes[ $saved ] ) ) {
			return $saved;
		}

		if ( function_exists( 'wc_get_base_location' ) ) {
			$base = (string) wc_get_base_location()['country'];
			if ( $base && isset( $codes[ $base ] ) ) {
				return $base;
			}
		}

		return 'BG';
	}

	/**
	 * The dial code of the chosen country, without the plus, or '' when it is not known.
	 */
	public static function phone_dial() {
		$codes = self::dial_codes();
		$iso   = self::phone_country();

		return isset( $codes[ $iso ] ) ? $codes[ $iso ] : '';
	}

	/**
	 * Optional form fields the owner can turn on. Name and phone and email are always there.
	 */
	public static function optional_fields() {
		return array(
			'address'        => __( 'Address', 'nashenski-commerce' ),
			'town'           => __( 'Town', 'nashenski-commerce' ),
			'quantity'       => __( 'Quantity', 'nashenski-commerce' ),
			'product_notes'  => __( 'Product notes', 'nashenski-commerce' ),
			'preferred_time' => __( 'Preferred delivery time', 'nashenski-commerce' ),
			'message'        => __( 'Your message', 'nashenski-commerce' ),
		);
	}

	/**
	 * The optional fields the current template asks for, keyed like optional_fields().
	 */
	public static function active_fields() {
		$templates = self::templates();
		$template  = \Nashenski\Core\Settings::choice( 'quick_order', 'form_template', $templates );
		$all       = self::optional_fields();
		$keys      = $templates[ $template ]['fields'];

		if ( null === $keys ) {
			$keys = array_keys(
				array_filter(
					$all,
					function ( $key ) {
						return 'yes' === \Nashenski\Core\Settings::get( 'quick_order', 'field_' . $key );
					},
					ARRAY_FILTER_USE_KEY
				)
			);
		}

		$fields = array();

		foreach ( $keys as $key ) {
			if ( isset( $all[ $key ] ) ) {
				$fields[ $key ] = $all[ $key ];
			}
		}

		return $fields;
	}

	/**
	 * Register status.
	 */
	public static function register_status() {
		register_post_status(
			'wc-' . self::STATUS,
			array(
				'label'                     => _x( 'Quick order', 'Order status', 'nashenski-commerce' ),
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of quick orders */
				'label_count'               => _n_noop( 'Quick order (%s)', 'Quick orders (%s)', 'nashenski-commerce' ),
			)
		);
	}

	/**
	 * Add status.
	 *
	 * @param mixed $statuses Statuses.
	 * @return mixed Result.
	 */
	public static function add_status( $statuses ) {
		$statuses[ 'wc-' . self::STATUS ] = _x( 'Quick order', 'Order status', 'nashenski-commerce' );

		return $statuses;
	}

	/**
	 * Wraps the number of the status link in the grey count span, so the translatable text stays plain.
	 *
	 * @param mixed $views Status links of the orders list.
	 * @return mixed Result.
	 */
	public static function grey_count( $views ) {
		$key = 'wc-' . self::STATUS;
		if ( is_array( $views ) && isset( $views[ $key ] ) && false === strpos( $views[ $key ], 'class="count"' ) ) {
			$views[ $key ] = preg_replace( '/\(([^()<>]*)\)(\s*<\/a>)/', '<span class="count">($1)</span>$2', $views[ $key ] );
		}

		return $views;
	}

	/**
	 * Menu count.
	 *
	 * @param mixed $count Count.
	 * @return mixed Result.
	 */
	public static function menu_count( $count ) {
		return (int) $count + wc_orders_count( self::STATUS );
	}

	/**
	 * The button, and the script that opens the form dialog. Shown to every visitor; logged-in
	 * shoppers get the form prefilled from their account.
	 */
	public static function button() {
		$context = is_cart() ? 'cart' : 'product';
		$product = 'product' === $context ? wc_get_product( get_the_ID() ) : null;

		// A variable product needs its variation picked, which the form does not do.
		if ( $product && ! $product->is_type( 'simple' ) ) {
			return;
		}

		// Under the minimum order there is no quick order: one unit of the product, or the cart as it is now.
		// The cart page still gets the script: "Update cart" can bring the button back without a page load.
		if ( '' !== ( $product ? Minimum_Order::for_product( $product, 1 ) : Minimum_Order::for_cart( WC()->cart ) ) ) {
			if ( ! $product ) {
				self::enqueue_script();
			}

			return;
		}

		printf(
			'<button type="button" class="button nashenski-quick-order-open" data-context="%1$s" data-product-id="%2$d">%3$s</button>',
			esc_attr( $context ),
			absint( $product ? $product->get_id() : 0 ),
			esc_html__( 'Quick order', 'nashenski-commerce' )
		);

		self::enqueue_script();
	}

	/**
	 * Enqueue script.
	 */
	private static function enqueue_script() {
		if ( wp_script_is( 'nashenski-quick-order', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_script( 'nashenski-quick-order', nashenski()->base_url() . 'assets/js/quick-order.js', array(), \Nashenski\Core\Commerce::RELEASE . '-' . filemtime( nashenski()->base_path() . 'assets/js/quick-order.js' ), true );
		wp_localize_script( 'nashenski-quick-order', 'nashenskiQuickOrder', self::config() );

		// The form's look, loaded only with the script. The inline rule spaces the button away from the add-to-cart button and quantity above it, so it does not look stuck.
		wp_enqueue_style( 'nashenski-quick-order', nashenski()->base_url() . 'assets/css/quick-order.css', array(), \Nashenski\Core\Commerce::RELEASE . '-' . filemtime( nashenski()->base_path() . 'assets/css/quick-order.css' ) );
		wp_add_inline_style( 'nashenski-quick-order', '.nashenski-quick-order-open{display:inline-block;margin-top:12px}' );
	}

	/**
	 * What assets/js/quick-order.js needs: where to ask for the form, how to show it and the phone format.
	 */
	private static function config() {
		return array(
			'ajax'        => admin_url( 'admin-ajax.php' ),
			'formUrl'     => esc_url_raw( rest_url( 'nashenski/v1/quick-order/form' ) ),
			// A logged-in shopper's request needs it to stay logged in (the form is then filled in from the account). A guest sends none.
			'restNonce'   => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'appearance'  => \Nashenski\Core\Settings::choice( 'quick_order', 'look', self::appearances() ),
			'phoneFormat' => self::phone_format(),
			'phoneDial'   => self::phone_dial(),
			'errorText'   => __( 'Something went wrong. Please try again.', 'nashenski-commerce' ),
			'closeText'   => _x( 'Close', 'button that closes a window', 'nashenski-commerce' ),
		);
	}

	/**
	 * The route the script reads the form from on each click, so a cached page still gets a form
	 * with a fresh nonce in it (the one submit_ajax() checks).
	 */
	public static function register_route() {
		register_rest_route(
			'nashenski/v1',
			'/quick-order/form',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'form_rest' ),
				// Public and read-only: the order form every visitor may open. It reads three values, changes nothing and stores nothing.
				'permission_callback' => '__return_true',
				'args'                => array(
					'context'    => array(
						'type'              => 'string',
						'enum'              => array( 'product', 'cart' ),
						'default'           => 'product',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'product_id' => array(
						'type'              => 'integer',
						'minimum'           => 0,
						'default'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					// Whatever the quantity box holds (empty, 0, a decimal from another plugin): at least 1, as before the REST route.
					'quantity'   => array(
						'default'           => 1,
						'sanitize_callback' => static fn( $value ) => max( 1, absint( $value ) ),
					),
				),
			)
		);
	}

	/**
	 * The form, as an HTML fragment for the dialog.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function form_rest( $request ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'nashenski_quick_order_off', __( 'Quick orders are turned off.', 'nashenski-commerce' ), array( 'status' => 404 ) );
		}

		// The fragment is escaped in its template; wp_kses_post would strip the form tags.
		$response = new \WP_REST_Response( array( 'html' => wp_kses( self::form_html( $request['context'], $request['product_id'], $request['quantity'] ), \Nashenski\Core\Text::allowed_html() ) ) );

		// The form carries a nonce: no cache may keep it.
		$response->header( 'Cache-Control', 'no-store, private' );

		return $response;
	}

	/**
	 * Form html.
	 *
	 * @param mixed $context Context.
	 * @param mixed $product_id Product id.
	 * @param mixed $quantity Quantity.
	 * @return mixed Result.
	 */
	private static function form_html( $context, $product_id, $quantity ) {
		$user   = wp_get_current_user();
		$fields = self::active_fields();
		$format = self::phone_format();

		$privacy      = get_privacy_policy_url();
		$privacy_link = $privacy ? sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $privacy ), esc_html__( 'privacy policy', 'nashenski-commerce' ) ) : esc_html__( 'privacy policy', 'nashenski-commerce' );

		ob_start();
		?>
		<form class="nashenski-quick-order-form" method="post">
			<h2><?php esc_html_e( 'Quick order', 'nashenski-commerce' ); ?></h2>
			<p><?php esc_html_e( 'Leave your details and we will contact you to confirm the order.', 'nashenski-commerce' ); ?></p>
			<?php // Honeypot: people do not see it, bots fill it in. ?>
			<p class="nashenski-quick-order-hp" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">
				<label><?php esc_html_e( 'Website', 'nashenski-commerce' ); ?> <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
			</p>
			<p><label><?php esc_html_e( 'Name', 'nashenski-commerce' ); ?> <span aria-hidden="true">*</span><br>
				<input type="text" name="name" required autocomplete="name" value="<?php echo esc_attr( trim( $user->first_name . ' ' . $user->last_name ) ); ?>"></label></p>
			<p><label><?php esc_html_e( 'Phone', 'nashenski-commerce' ); ?> <span aria-hidden="true">*</span><br>
				<input type="tel" name="phone" required autocomplete="tel" inputmode="tel" data-nashenski-phone placeholder="<?php echo esc_attr( self::phone_example() ); ?>"<?php echo self::bg_mobile() ? ' pattern="' . esc_attr( self::BG_MOBILE_PATTERN ) . '"' : ''; ?> title="<?php echo esc_attr( self::phone_error() ); ?>"></label>
				<span class="description">
				<?php
					/* translators: %s: example phone number */
					echo esc_html( sprintf( __( 'Phone number, for example %s.', 'nashenski-commerce' ), self::phone_example() ) );
				?>
				</span></p>
			<p><label><?php esc_html_e( 'Email', 'nashenski-commerce' ); ?> <span aria-hidden="true">*</span><br>
				<input type="email" name="email" required autocomplete="email" inputmode="email" title="<?php esc_attr_e( 'Enter a valid email address.', 'nashenski-commerce' ); ?>" value="<?php echo esc_attr( $user->user_email ); ?>"></label></p>

			<?php if ( isset( $fields['address'] ) ) : ?>
				<p><label><?php echo esc_html( $fields['address'] ); ?><br><input type="text" name="address" autocomplete="street-address"></label></p>
			<?php endif; ?>
			<?php if ( isset( $fields['town'] ) ) : ?>
				<p><label><?php echo esc_html( $fields['town'] ); ?><br><input type="text" name="town" autocomplete="address-level2"></label></p>
			<?php endif; ?>
			<?php if ( isset( $fields['quantity'] ) ) : ?>
				<p><label><?php echo esc_html( $fields['quantity'] ); ?><br><input type="number" name="quantity" min="1" step="1" value="<?php echo esc_attr( $quantity ); ?>"></label></p>
			<?php else : ?>
				<input type="hidden" name="quantity" value="<?php echo esc_attr( $quantity ); ?>">
			<?php endif; ?>
			<?php if ( isset( $fields['product_notes'] ) ) : ?>
				<p><label><?php echo esc_html( $fields['product_notes'] ); ?><br><textarea name="product_notes" rows="2"></textarea></label></p>
			<?php endif; ?>
			<?php if ( isset( $fields['preferred_time'] ) ) : ?>
				<p><label><?php echo esc_html( $fields['preferred_time'] ); ?><br><input type="text" name="preferred_time"></label></p>
			<?php endif; ?>
			<?php if ( isset( $fields['message'] ) ) : ?>
				<p><label><?php echo esc_html( $fields['message'] ); ?><br><textarea name="message" rows="3"></textarea></label></p>
			<?php endif; ?>

			<p><label><input type="checkbox" name="consent" value="yes" required>
				<?php
				/* translators: %s: link to the privacy policy */
				echo wp_kses_post( sprintf( __( 'I agree that the store may contact me about this order. I have read the %s.', 'nashenski-commerce' ), $privacy_link ) );
				?>
				<span aria-hidden="true">*</span></label></p>

			<input type="hidden" name="action" value="nashenski_quick_order_submit">
			<input type="hidden" name="context" value="<?php echo esc_attr( $context ); ?>">
			<input type="hidden" name="product_id" value="<?php echo esc_attr( $product_id ); ?>">
			<?php wp_nonce_field( self::NONCE, '_nonce' ); ?>
			<p class="nashenski-quick-order-error" role="alert"></p>
			<p class="nashenski-quick-order-actions"><button type="submit" class="button alt"><?php esc_html_e( 'Send', 'nashenski-commerce' ); ?></button></p>
		</form>
		<?php
		return ob_get_clean();
	}

	/**
	 * Checks the submission and creates the order.
	 */
	public static function submit_ajax() {
		if ( ! self::enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Quick orders are turned off.', 'nashenski-commerce' ) ) );
		}

		if ( ! isset( $_POST['_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_nonce'] ) ), self::NONCE ) ) {
			wp_send_json_error( array( 'message' => __( 'The form has expired. Reload the page and try again.', 'nashenski-commerce' ) ) );
		}

		// A filled-in honeypot means a bot. It gets the same answer as a person, and no order. Checked raw: sanitizing could empty it.
		if ( ! empty( $_POST['website'] ) ) {
			wp_send_json_success( array( 'message' => self::thanks_text() ) );
		}

		// Only the form's own fields, each sanitized for its type: the notes keep their line breaks.
		$post = array();

		foreach ( array_merge( array( 'name', 'email', 'phone', 'consent', 'context', 'product_id' ), array_keys( self::optional_fields() ) ) as $key ) {
			$post[ $key ] = '';

			if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) {
				$post[ $key ] = in_array( $key, array( 'product_notes', 'message' ), true ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}

		if ( self::too_many_requests() ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Try again in a few minutes.', 'nashenski-commerce' ) ) );
		}

		self::count_request();

		$name  = sanitize_text_field( isset( $post['name'] ) ? $post['name'] : '' );
		$email = isset( $post['email'] ) ? $post['email'] : '';
		$phone = self::order_phone( isset( $post['phone'] ) ? $post['phone'] : '' );

		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Enter your name.', 'nashenski-commerce' ) ) );
		}

		if ( '' === $phone ) {
			wp_send_json_error( array( 'message' => self::phone_error() ) );
		}

		// Checked as typed: sanitize_email() would drop the characters that make it wrong.
		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid email address.', 'nashenski-commerce' ) ) );
		}

		$email = sanitize_email( $email );

		if ( ! isset( $post['consent'] ) || 'yes' !== $post['consent'] ) {
			wp_send_json_error( array( 'message' => __( 'Tick the box to agree to be contacted.', 'nashenski-commerce' ) ) );
		}

		$context    = isset( $post['context'] ) && 'cart' === $post['context'] ? 'cart' : 'product';
		$product_id = isset( $post['product_id'] ) ? absint( $post['product_id'] ) : 0;
		$quantity   = isset( $post['quantity'] ) ? max( 1, absint( $post['quantity'] ) ) : 1;

		$items = array();

		if ( 'cart' === $context ) {
			if ( ! WC()->cart || WC()->cart->is_empty() ) {
				wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'nashenski-commerce' ) ) );
			}

			foreach ( WC()->cart->get_cart() as $item ) {
				// The variation's chosen attributes too: an "Any ..." attribute lives only in the cart line.
				$items[] = array( $item['data'], (int) $item['quantity'], (array) ( $item['variation'] ?? array() ) );
			}
		} else {
			$product = $product_id ? wc_get_product( $product_id ) : false;

			if ( ! $product || ! $product->is_type( 'simple' ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				wp_send_json_error( array( 'message' => __( 'This product cannot be ordered now.', 'nashenski-commerce' ) ) );
			}

			$items[] = array( $product, $quantity );
		}

		// The checkout's minimum order applies here too.
		$short = 'cart' === $context ? Minimum_Order::for_cart( WC()->cart ) : Minimum_Order::for_product( $product, $quantity );

		if ( '' !== $short ) {
			wp_send_json_error( array( 'message' => $short ) );
		}

		// shortcut: the cart's fees are left out (they follow a payment and shipping choice the quick order does not have yet, such as the cash on delivery fee), copy them when a shop needs that.
		$coupons = 'cart' === $context ? WC()->cart->get_applied_coupons() : array();
		$order   = self::create_order( $items, $post, compact( 'name', 'phone', 'email' ), $coupons );

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'The order could not be saved. Please try again.', 'nashenski-commerce' ) ) );
		}

		// The cart became the order: empty it, so it is not ordered twice or tracked again as abandoned.
		if ( 'cart' === $context ) {
			Tracker::mark_recovered();
			WC()->cart->empty_cart();
		}

		self::notify_owner( $order );

		if ( 'yes' === \Nashenski\Core\Settings::get( 'quick_order', 'confirm_email' ) ) {
			self::notify_shopper( $order );
		}

		wp_send_json_success( array( 'message' => self::thanks_text() ) );
	}

	/**
	 * A phone number, however it was typed, as +<dial><national>. The country comes from the setting,
	 * and a number typed with an explicit +<dial> is taken as it was typed. Returns '' when invalid.
	 *
	 * @param mixed $raw Raw.
	 */
	public static function normalize_phone( $raw ) {
		$raw    = trim( (string) $raw );
		$digits = preg_replace( '/[^0-9]/', '', $raw );

		if ( '' === $digits ) {
			return '';
		}

		// An explicit +<dial> is trusted as written, whichever country it belongs to.
		if ( 0 === strpos( $raw, '+' ) ) {
			if ( strlen( $digits ) < 7 || strlen( $digits ) > 15 ) {
				return '';
			}

			return '+' . $digits;
		}

		// "00" is the international prefix people often type instead of the plus.
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}

		$dial = self::phone_dial();

		if ( '' !== $dial && 0 === strpos( $digits, $dial ) ) {
			$national = substr( $digits, strlen( $dial ) );
		} elseif ( '0' === $digits[0] ) {
			$national = substr( $digits, 1 );
		} else {
			$national = $digits;
		}

		// The national significant number: 5 to 12 digits covers every country in the table.
		if ( ! preg_match( '/^[1-9][0-9]{4,11}$/', $national ) ) {
			return '';
		}

		if ( '' === $dial ) {
			return '+' . $national;
		}

		return '+' . $dial . $national;
	}

	/**
	 * The phone of a quick order, normalised as normalize_phone() does, or '' when it is not valid. Only
	 * digits, a plus and the separators people type (spaces, dashes, dots, slashes, brackets) are taken, and
	 * with Bulgaria as the country it must be a mobile: +359 and 9 digits starting with 8 or 9.
	 *
	 * @param mixed $raw As typed.
	 * @return string
	 */
	public static function order_phone( $raw ) {
		$phone = preg_match( '#^[0-9+\s().\-/]+$#', trim( (string) $raw ) ) ? self::normalize_phone( $raw ) : '';

		return ! self::bg_mobile() || preg_match( '/^\+359[89][0-9]{8}$/', $phone ) ? $phone : '';
	}

	/**
	 * Whether the form asks for a Bulgarian mobile number (the phone country is Bulgaria).
	 *
	 * @return bool
	 */
	public static function bg_mobile() {
		return '359' === self::phone_dial();
	}

	/**
	 * The phone example shown as placeholder and named in the error message, for the chosen country.
	 */
	public static function phone_example() {
		$dial = self::phone_dial();

		if ( 'international' === self::phone_format() ) {
			return $dial ? '+' . $dial . ' 88 123 4567' : '+CC 88 123 4567';
		}

		return '0888 123 456';
	}

	/**
	 * Phone error.
	 *
	 * @return mixed Result.
	 */
	private static function phone_error() {
		if ( self::bg_mobile() ) {
			return __( 'Enter a mobile phone number, for example 0888 123 456 or +359 888 123 456.', 'nashenski-commerce' );
		}

		return sprintf(
			/* translators: %s: example phone number */
			__( 'Enter a valid phone number, for example %s.', 'nashenski-commerce' ),
			self::phone_example()
		);
	}

	/**
	 * Thanks text.
	 *
	 * @return mixed Result.
	 */
	private static function thanks_text() {
		// Plain text: the script shows it with textContent.
		return __( 'Thank you. We have your details and will contact you to confirm the order.', 'nashenski-commerce' );
	}

	/**
	 * Create order.
	 *
	 * @param mixed    $items   Items: product, quantity and the cart line's variation attributes.
	 * @param mixed    $post    Post.
	 * @param mixed    $contact Contact.
	 * @param string[] $coupons Coupon codes of the cart.
	 * @return bool|mixed Result.
	 */
	private static function create_order( $items, $post, $contact, $coupons = array() ) {
		$order = wc_create_order(
			array(
				'status'      => self::STATUS,
				'customer_id' => get_current_user_id(),
			)
		);

		if ( is_wp_error( $order ) || ! $order ) {
			return false;
		}

		$country = WC()->countries ? WC()->countries->get_base_country() : 'BG';
		$order->set_billing_first_name( $contact['name'] );
		$order->set_billing_phone( $contact['phone'] );
		$order->set_billing_email( $contact['email'] );
		$order->set_billing_country( $country );

		if ( ! empty( $post['address'] ) ) {
			$order->set_billing_address_1( sanitize_text_field( $post['address'] ) );
		}

		if ( ! empty( $post['town'] ) ) {
			$order->set_billing_city( sanitize_text_field( $post['town'] ) );
		}

		foreach ( $items as $item ) {
			$order->add_product( $item[0], $item[1], empty( $item[2] ) ? array() : array( 'variation' => $item[2] ) );
		}

		// The cart's coupons (a reminder coupon among them); one the order refuses is left out.
		foreach ( $coupons as $code ) {
			$order->apply_coupon( $code );
		}

		$order->calculate_totals();

		// Owner-chosen extras go to the order as the customer note, one line each.
		$fields = self::active_fields();
		$notes  = array();

		foreach ( array(
			'product_notes'  => __( 'Product notes', 'nashenski-commerce' ),
			'preferred_time' => __( 'Preferred delivery time', 'nashenski-commerce' ),
			'message'        => __( 'Your message', 'nashenski-commerce' ),
		) as $key => $label ) {
			if ( isset( $fields[ $key ] ) && ! empty( $post[ $key ] ) ) {
				$notes[] = $label . ': ' . sanitize_textarea_field( $post[ $key ] );
			}
		}

		if ( $notes ) {
			$order->set_customer_note( implode( "\n", $notes ) );
		}

		$order->update_meta_data( self::META_CONSENT, current_time( 'mysql' ) );
		$order->add_order_note( __( 'Quick order from the shop. No stock is reserved and no payment link is sent until the status is changed to Pending payment.', 'nashenski-commerce' ) );
		$order->save();

		return $order;
	}

	/**
	 * The owner gets WooCommerce's own "New order" email, like for any order (its recipients and on/off
	 * setting apply). It is marked sent, so confirming the quick order later does not send it again.
	 *
	 * @param mixed $order Order.
	 */
	private static function notify_owner( $order ) {
		$emails = WC()->mailer()->get_emails();

		if ( isset( $emails['WC_Email_New_Order'] ) ) {
			$emails['WC_Email_New_Order']->trigger( $order->get_id(), $order );
		}
	}

	/**
	 * The shopper's confirmation, through WooCommerce's email "Quick order received".
	 *
	 * @param mixed $order Order.
	 */
	private static function notify_shopper( $order ) {
		$emails = WC()->mailer()->get_emails();

		if ( isset( $emails['WC_Email_Nashenski_Quick_Order'] ) ) {
			$emails['WC_Email_Nashenski_Quick_Order']->trigger( $order );
		}
	}

	/**
	 * Adds the shopper's confirmation to WooCommerce's emails.
	 *
	 * @param array $emails WooCommerce emails.
	 * @return array
	 */
	public static function add_email( $emails ) {
		$emails['WC_Email_Nashenski_Quick_Order'] = new Quick_Order_Mail();

		return $emails;
	}

	/**
	 * The visitor's address for rate limits (also the checkout's customer checks).
	 *
	 * @return string
	 */
	public static function client_ip() {
		// Not WC_Geolocation: it trusts X-Forwarded-For, which a bot can spoof to dodge the limit.
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );

		// Shops behind a proxy can return the real address here.
		return (string) apply_filters( 'nashenski_quick_order_client_ip', $ip );
	}

	/**
	 * Too many requests.
	 *
	 * @return mixed Result.
	 */
	private static function too_many_requests() {
		$count = (int) get_transient( self::rate_key() );

		return $count >= self::RATE_LIMIT;
	}

	/**
	 * Count request.
	 */
	private static function count_request() {
		// Not atomic: two requests at the same moment can both pass. Enough to slow a bot down.
		set_transient( self::rate_key(), (int) get_transient( self::rate_key() ) + 1, self::RATE_WINDOW );
	}

	/**
	 * Rate key.
	 *
	 * @return string Result.
	 */
	private static function rate_key() {
		return 'nashenski_qo_' . md5( self::client_ip() );
	}
}
