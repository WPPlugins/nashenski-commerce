<?php
/**
 * The settings screen without its host.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The Nashenski settings screen: sections, cards, field rows, notes and the work after a save.
 *
 * Every section is built from the screen parts (Schema\*_Schema::build_fields()); each field is a
 * setting nashenski_{area}[{key}] (Catalog turns a field into a WooCommerce-style setting row). Two
 * hosts show it: Page, the tab in WooCommerce > Settings, renders and saves the rows with WooCommerce;
 * Fluent_Page, under the FluentCart menu on shops without WooCommerce, with Fields. Without WooCommerce
 * the parts that need it are left out.
 */
class Screen {
	const RELOAD = 'nashenski_reload_courier_data';

	/**
	 * Custom row types, each printed by output_field(). Both hosts read this one list.
	 */
	const FIELD_TYPES = array( 'nashenski_box', 'nashenski_cols', 'nashenski_more', 'nashenski_rows', 'nashenski_methods', 'nashenski_image', 'nashenski_price_list', 'nashenski_style', 'nashenski_field_layout' );

	/**
	 * Sanitizers run on every saved row, in this order: priority, then callable( $value, $row, $raw_value ).
	 * Both hosts and the command line read this one list.
	 */
	const SANITIZERS = array(
		array( 5, array( self::class, 'keep_secret' ) ),
		array( 6, array( self::class, 'sanitize_rules_field' ) ),
		array( 10, array( self::class, 'sanitize_rows_field' ) ),
		array( 10, array( self::class, 'sanitize_methods_field' ) ),
		array( 10, array( self::class, 'sanitize_image_field' ) ),
		array( 10, array( self::class, 'sanitize_price_list_field' ) ),
		array( 10, array( '\Nashenski\Checkout\Appearance', 'sanitize_style_field' ) ),
		array( 10, array( '\Nashenski\Checkout\Field_Editor', 'sanitize_layout_field' ) ),
	);

	/**
	 * Rows that only drive a WooCommerce feature, left out without WooCommerce until their FluentCart phase
	 * (the orders list column of the customer checks stays: FluentCart's list has no way to add a column).
	 */
	const WOO_ONLY = array( 'nashenski_modules[quick_order]', 'nashenski_checks[orders_column]', 'nashenski_carts[coupon_auto]', 'nashenski_carts[coupon_type]', 'nashenski_carts[coupon_amount]', 'nashenski_carts[coupon_valid_days]' );

	/**
	 * Screen parts keyed by their slug.
	 *
	 * @var \Nashenski\Settings\Schema\Area_Schema[]|null
	 */
	private $tabs = null;

	/**
	 * Login checks of this page load: part slug => the error, '' when the login works.
	 *
	 * @var string[]
	 */
	private $login_errors = array();

	/**
	 * Whether the host is WooCommerce (everything shows) or not (the WooCommerce parts are left out).
	 *
	 * @var bool
	 */
	private $woo;

	/**
	 * Errors and messages of this save when WooCommerce does not collect them.
	 *
	 * @var string[][]
	 */
	private static $notes = array(
		'error'   => array(),
		'updated' => array(),
	);

	/**
	 * Courier options shown under "More options" (closed): keys by box.
	 */
	const MORE_OPTIONS = array(
		'econt'            => array( 'variations_in_contents', 'auto_waybill', 'insure', 'locker_size', 'cod_agreement', 'sender_pay_method', 'paper_document' ),
		'speedy'           => array( 'cod_postal_transfer', 'cod_cash_receipt', 'admin_fee', 'variations_in_contents', 'auto_waybill', 'insure', 'locker_size' ),
		'boxnow_send_from' => array( 'returns', 'auto_waybill' ),
		'pigeon'           => array( 'auto_waybill', 'locker_size' ),
		'pigeon_services'  => array( 'service_pos_payment', 'service_insure', 'service_paper_receipt', 'service_receipt', 'service_return_papers', 'service_id_check', 'service_cod_card_fee' ),
	);

	/**
	 * Sender details built with the courier account box; shown in the "Where you send from" box.
	 */
	const SENDER_FIELDS = array( 'sender_name', 'sender_phone', 'sender_email', 'sender_kind' );

	/**
	 * Shown in place of a saved login, key or secret (Catalog::SECRET_MASK).
	 */
	const SECRET_MASK = Catalog::SECRET_MASK;

	/**
	 * A screen for one host.
	 *
	 * @param bool $woo Whether the host is WooCommerce's settings tab (Page); false for Fluent_Page.
	 */
	public function __construct( $woo = true ) {
		$this->woo = $woo;
	}

	/**
	 * A save error: WooCommerce shows it on its settings screen, Fluent_Page reads notes().
	 *
	 * @param string $text Text.
	 */
	public static function add_error( $text ) {
		self::note( 'error', $text );
	}

	/**
	 * A save message, kept like an error.
	 *
	 * @param string $text Text.
	 */
	public static function add_message( $text ) {
		self::note( 'updated', $text );
	}

	/**
	 * Keeps a note with WooCommerce when it is there, else here.
	 *
	 * @param string $kind error or updated.
	 * @param string $text Text.
	 */
	private static function note( $kind, $text ) {
		if ( class_exists( 'WC_Admin_Settings' ) ) {
			'error' === $kind ? \WC_Admin_Settings::add_error( $text ) : \WC_Admin_Settings::add_message( $text );
			return;
		}

		self::$notes[ $kind ][] = $text;
	}

	/**
	 * The notes kept here: errors, or the messages when there is no error (as WooCommerce shows them).
	 *
	 * @return array Class => texts.
	 */
	public static function notes() {
		return self::$notes['error'] ? array( 'error' => self::$notes['error'] ) : array( 'updated' => self::$notes['updated'] );
	}

	/**
	 * Who may change the settings: WooCommerce's shop managers, or administrators without WooCommerce.
	 *
	 * @return string
	 */
	public function capability() {
		return $this->woo ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * The tab objects that hold the field definitions, created once and only when this page is used.
	 */
	private function tabs() {
		if ( null === $this->tabs ) {
			$this->tabs = array();

			foreach ( Screens::screens() as $tab ) {
				$this->tabs[ $tab->screen_slug() ] = $tab;
			}
		}

		return $this->tabs;
	}

	/**
	 * Tab.
	 *
	 * @param mixed $slug Slug.
	 * @return mixed Result.
	 */
	private function tab( $slug ) {
		$tabs = $this->tabs();

		return $tabs[ $slug ] ?? null;
	}

	/**
	 * Courier slugs that are turned on, in display order.
	 */
	private function couriers() {
		return array_values( array_intersect( \Nashenski\Core\Commerce::COURIERS, array_keys( $this->tabs() ) ) );
	}

	/**
	 * Current courier.
	 *
	 * @return mixed Result.
	 */
	private function current_courier() {
		$couriers = $this->couriers();
		$courier  = $this->requested_courier();

		return in_array( $courier, $couriers, true ) ? $courier : ( $couriers[0] ?? '' );
	}

	/**
	 * The courier the request names: the form being saved names its own (the host's settings
	 * nonce, checked again here), a link carries the nonce of Settings::courier_url(). Otherwise
	 * none, and the first courier shows.
	 *
	 * @return string
	 */
	private function requested_courier() {
		// One check for each host's settings form; a nonce of the other host's action never verifies.
		if ( isset( $_POST['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'woocommerce-settings' ) ) {
			return isset( $_POST['nashenski_courier'] ) ? sanitize_key( wp_unslash( $_POST['nashenski_courier'] ) ) : '';
		}

		if ( isset( $_POST['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), Fluent_Page::NONCE ) ) {
			return isset( $_POST['nashenski_courier'] ) ? sanitize_key( wp_unslash( $_POST['nashenski_courier'] ) ) : '';
		}

		if ( isset( $_GET['_nashenski_courier'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_nashenski_courier'] ) ), 'nashenski_courier' ) ) {
			return isset( $_GET['courier'] ) ? sanitize_key( wp_unslash( $_GET['courier'] ) ) : '';
		}

		return '';
	}

	/**
	 * The sections and what each one shows. A part is array( tab slug, groups or null for all groups, optional field names ).
	 */
	private function layout() {
		$layout = array(
			''                => array(
				'label' => __( 'Overview', 'nashenski-commerce' ),
				'parts' => array( array( 'settings', array( 'apis', 'language' ) ) ),
			),
			'couriers'        => array(
				'label' => __( 'Couriers', 'nashenski-commerce' ),
				'parts' => $this->current_courier() ? array( array( $this->current_courier(), null ) ) : array(),
			),
			'checkout'        => array(
				'label' => __( 'Checkout', 'nashenski-commerce' ),
				'parts' => array( array( 'shipping', null ), array( 'fields', null ) ),
			),
			// Always in the menu: the on/off switch first, the settings once it is on.
			'quick_order'     => array(
				'label' => __( 'Quick order', 'nashenski-commerce' ),
				'parts' => array( array( 'settings', array( 'apis' ), array( 'quick_order' ) ), array( 'quick_order', null ) ),
			),
			'abandoned_carts' => array(
				'label' => __( 'Abandoned carts', 'nashenski-commerce' ),
				'parts' => array( array( 'settings', array( 'apis' ), array( 'carts' ) ), array( 'abandoned_carts', null ) ),
			),
			'coupons'         => array(
				'label' => __( 'Extended Coupons', 'nashenski-commerce' ),
				'parts' => array( array( 'settings', array( 'apis' ), array( 'coupons' ) ), array( 'coupons', null ) ),
			),
			'documents'       => array(
				'label' => __( 'Sales documents', 'nashenski-commerce' ),
				'parts' => array( array( 'documents', null ) ),
			),
			'checks'          => array(
				'label' => __( 'Customer checks', 'nashenski-commerce' ),
				'parts' => array( array( 'settings', array( 'reports' ) ), array( 'nekorekten', null ), array( 'connectix', null ), array( 'nepostop', null ) ),
			),
			'exports'         => array(
				'label' => __( 'Data exports', 'nashenski-commerce' ),
				'page'  => 'export',
			),
			'help'            => array(
				'label' => __( 'Help and tips', 'nashenski-commerce' ),
				'page'  => 'help',
			),
		);

		/**
		 * Filter nashenski_settings_screen: the sections of the settings screen, on WooCommerce and FluentCart alike.
		 * An add-on adds its own section here, with parts naming an area it added through nashenski_settings_areas;
		 * a part whose area is missing is dropped below, as for the core's own sections. A section that prints itself
		 * names an 'output' callable instead of parts (given $woo, returns true to show the Save button) and may name a
		 * 'save' callable (given $woo), which runs after the host checked the capability and its nonce.
		 *
		 * @param array $layout Section id => array( 'label' => string, 'parts' => array( array( area slug, groups or null ) ) )
		 *                      or array( 'label' => string, 'output' => callable, 'save' => callable ).
		 * @param bool  $woo    True on the WooCommerce settings tab, false on the FluentCart page.
		 */
		$filtered = apply_filters( 'nashenski_settings_screen', $layout, $this->woo );
		$layout   = is_array( $filtered ) ? $filtered : $layout;

		foreach ( $layout as $id => $section ) {
			// A badly shaped add-on section is dropped, so it cannot take the screen down.
			if ( ! is_array( $section ) || ( ! isset( $section['page'] ) && ! isset( $section['output'] ) && ! is_array( $section['parts'] ?? null ) ) ) {
				unset( $layout[ $id ] );
				continue;
			}

			if ( isset( $section['page'] ) || isset( $section['output'] ) ) {
				continue;
			}

			$layout[ $id ]['parts'] = array_values(
				array_filter(
					$section['parts'],
					function ( $part ) {
						return is_array( $part ) && is_string( $part[0] ?? null ) && $this->tab( $part[0] );
					}
				)
			);

			// With documents off the section would only hold the company fields, which nothing uses.
			if ( ( ! $layout[ $id ]['parts'] || ( 'documents' === $id && ! $this->tab( 'documents' ) ) ) && '' !== $id ) {
				unset( $layout[ $id ] );
			}
		}

		if ( $this->woo ) {
			return $layout;
		}

		// Quick order works on WooCommerce only, so far; of the checkout the minimum order and the company lookup work on FluentCart.
		if ( isset( $layout['checkout'] ) ) {
			$layout['checkout']['parts'] = array( array( 'fields', array( 'minimum_order', 'company_lookup' ) ) );
		}

		return array_diff_key( $layout, array_flip( array( 'quick_order' ) ) );
	}

	/**
	 * Section labels by id.
	 *
	 * @return string[]
	 */
	public function sections() {
		return wp_list_pluck( $this->layout(), 'label' );
	}

	/**
	 * Section.
	 *
	 * @param mixed $id Id.
	 * @return mixed Result.
	 */
	private function section( $id ) {
		$layout = $this->layout();

		return $layout[ $id ] ?? null;
	}

	/**
	 * Section tabs.
	 *
	 * @param mixed $id Id.
	 * @return \Nashenski\Settings\Schema\Area_Schema[] The tab objects shown in a section.
	 */
	private function section_tabs( $id ) {
		$section = $this->section( $id );
		$tabs    = array();

		foreach ( $section['parts'] ?? array() as $part ) {
			$tabs[ $part[0] ] = $this->tab( $part[0] );
		}

		return array_filter( $tabs );
	}

	/**
	 * The setting rows of a section, in WooCommerce's settings format.
	 *
	 * @param mixed $section_id Section id.
	 * @return array
	 */
	public function settings( $section_id ) {
		$section  = $this->section( $section_id );
		$settings = array();

		if ( ! $section || isset( $section['page'] ) || isset( $section['output'] ) ) {
			return $settings;
		}

		foreach ( $section['parts'] as $part ) {
			$tab = $this->tab( $part[0] );

			// Checkout reads top to bottom: countries, the field table, then order notes.
			if ( 'checkout' === $section_id && 'fields' === $part[0] && $this->woo ) {
				$settings = array_merge( $settings, \Nashenski\Checkout\Field_Editor::settings() );
			}

			if ( ! $tab || ! method_exists( $tab, 'build_fields' ) ) {
				continue;
			}

			$tab->build_fields();
			$titles = method_exists( $tab, 'section_titles' ) ? $tab->section_titles() : array();
			// Without WooCommerce there is no Quick order section to point to.
			if ( ! $this->woo && isset( $titles['apis'] ) ) {
				$titles['apis']['desc'] = __( 'Turn on the couriers you work with and the documents you need. Each one adds its own settings: couriers in the Couriers section, documents in the Documents section. Abandoned carts and Extended Coupons each have their own section, with the on/off switch.', 'nashenski-commerce' );
			}
			// Nor a quick order form.
			if ( ! $this->woo && isset( $titles['minimum_order'] ) ) {
				$titles['minimum_order']['desc'] = __( 'Customers see how much more they need to add, in the cart and at checkout.', 'nashenski-commerce' );
			}
			// Courier options stay visible but greyed out until the login works; only the login itself is editable.
			$locked = method_exists( $tab, 'connected' ) && ! $tab->connected();
			$login  = array_merge( array( 'mode' ), \Nashenski\Checkout\Pickers::LOGIN_KEYS[ $part[0] ] ?? array() );

			// Pairs of ( box, field ): a field moved to another box keeps its own area and key.
			$groups = array();

			foreach ( (array) $tab->fields() as $group => $fields ) {
				foreach ( (array) $fields as $field ) {
					$groups[ $group ][] = array( $group, $field );
				}
			}

			// Couriers: the account box holds the connection, the send-from box the sender (name, phone, email, choice).
			$send_from = $part[0] . '_send_from';

			if ( 'couriers' === $section_id && isset( $groups[ $part[0] ], $groups[ $send_from ] ) ) {
				$sender = array();

				foreach ( $groups[ $part[0] ] as $i => $pair ) {
					if ( in_array( $pair[1]->field_name(), self::SENDER_FIELDS, true ) ) {
						$sender[] = $pair;
						unset( $groups[ $part[0] ][ $i ] );
					}
				}

				$groups[ $send_from ] = array_merge( $sender, $groups[ $send_from ] );
			}

			$columns = 'couriers' === $section_id && ! empty( $groups[ $part[0] ] ) && ! empty( $groups[ $send_from ] );

			foreach ( $groups as $group => $pairs ) {
				if ( empty( $pairs ) || ( null !== $part[1] && ! in_array( $group, $part[1], true ) ) ) {
					continue;
				}

				// Account and send-from boxes sit side by side (admin.css).
				if ( $columns && $group === $part[0] ) {
					$settings[] = array( 'type' => 'nashenski_cols' );
				}

				$title = array(
					'type'  => 'title',
					'id'    => 'nashenski_' . $group,
					// A part that picks single fields (a feature switch) shows them without the group heading.
					'title' => isset( $titles[ $group ]['title'] ) && ! isset( $part[2] ) ? wp_strip_all_tags( $titles[ $group ]['title'] ) : '',
					'desc'  => trim( ( isset( $part[2] ) ? '' : ( $titles[ $group ]['desc'] ?? '' ) ) . ( $locked && $group !== $part[0] ? ' ' . __( 'Available once the courier login works.', 'nashenski-commerce' ) : '' ) ),
				);

				// The courier account card shows the login check of this page load as a pill in its head.
				if ( 'couriers' === $section_id && $group === $part[0] && isset( $this->login_errors[ $group ] ) ) {
					$title['nashenski_pill'] = '' === $this->login_errors[ $group ];
				}

				$settings[] = $title;

				$more = array();

				foreach ( $pairs as list( $from, $field ) ) {
					if ( isset( $part[2] ) && ! in_array( $field->field_name(), $part[2], true ) ) {
						continue;
					}

					$setting = Catalog::setting( $field, $from );
					$setting = $locked && ! ( $from === $part[0] && in_array( $field->field_name(), $login, true ) ) ? self::lock( $setting ) : $setting;

					// Without WooCommerce: no WooCommerce-only switch and no list of WooCommerce payment methods (a list marked nashenski_any_host stays).
					if ( ! $this->woo && ( in_array( $setting['id'], self::WOO_ONLY, true ) || ( 'nashenski_methods' === $setting['type'] && empty( $setting['nashenski_any_host'] ) ) ) ) {
						continue;
					}

					if ( 'couriers' === $section_id && in_array( $field->field_name(), self::MORE_OPTIONS[ $from ] ?? array(), true ) ) {
						$more[] = $setting;
					} else {
						$settings[] = $setting;
					}
				}

				// The rarer courier options sit in one closed group below the main fields.
				if ( $more ) {
					$settings = array_merge(
						$settings,
						array( array( 'type' => 'nashenski_more' ) ),
						$more,
						array(
							array(
								'type' => 'nashenski_more',
								'end'  => true,
							),
						)
					);
				}

				$settings[] = array(
					'type' => 'sectionend',
					'id'   => 'nashenski_' . $group,
				);

				if ( $columns && $group === $send_from ) {
					$settings[] = array(
						'type' => 'nashenski_cols',
						'end'  => true,
					);
				}
			}
		}

		if ( 'couriers' === $section_id ) {
			$settings = array_merge( $settings, $this->price_list_settings( $this->current_courier() ) );
		}

		// Waybills and order statuses: the WooCommerce order statuses on WooCommerce's tab, FluentCart's paid row where FluentCart runs.
		if ( '' === $section_id ) {
			$settings = array_merge( $settings, \Nashenski\Courier\Automation::settings( $this->woo, \Nashenski\Store\Shops::has_fluent() ) );
		}

		if ( 'checkout' === $section_id && $this->woo ) {
			$look = \Nashenski\Checkout\Appearance::settings();
			// The colour and size fields (one run of rows) sit in a closed group under layout and delivery type.
			$styles = array_keys( wp_list_pluck( $look, 'type' ), 'nashenski_style', true );

			if ( $styles ) {
				array_splice(
					$look,
					end( $styles ) + 1,
					0,
					array(
						array(
							'type' => 'nashenski_more',
							'end'  => true,
						),
					)
				);
				array_splice(
					$look,
					$styles[0],
					0,
					array(
						array(
							'type'  => 'nashenski_more',
							'title' => __( 'Colours and sizes', 'nashenski-commerce' ),
						),
					)
				);
			}

			$settings = array_merge( $settings, $look, \Nashenski\Checkout\Withdrawal::settings() );
		}

		// Without WooCommerce the look card holds what the FluentCart checkout uses: the logos, the free delivery hint, the logo height.
		if ( 'checkout' === $section_id && ! $this->woo ) {
			$settings = array_merge( $settings, $this->fluent_look() );
		}

		$settings = self::boxes( self::features( Help_Text::apply( $settings ), '' === $section_id ) );

		// A heading id can equal an area option (nashenski_checkout): WooCommerce would save the whole posted array over it.
		foreach ( $settings as &$row ) {
			if ( in_array( $row['type'] ?? '', array( 'title', 'sectionend' ), true ) ) {
				$row['is_option'] = false;
			}
		}
		unset( $row );

		return $settings;
	}

	/**
	 * The "Shipping options look" card without WooCommerce: the courier logos switch (a row of the shipping
	 * tab) first, then the rows of the look card that the FluentCart checkout uses, the layout, the free
	 * delivery hint, the free shipping bar and the logo height, between the card's own title and end.
	 *
	 * @return array
	 */
	private function fluent_look() {
		$keep = array( 'nashenski_appearance', 'nashenski_checkout[look_layout]', 'nashenski_checkout[look_free_label]', 'nashenski_checkout[look_free_bar]', 'nashenski_checkout[look_logo_height]' );
		$rows = array_values( array_filter( \Nashenski\Checkout\Appearance::settings(), fn( $row ) => in_array( $row['id'] ?? '', $keep, true ) ) );
		$tab  = $this->tab( 'shipping' );

		if ( $tab ) {
			$tab->build_fields();

			foreach ( (array) ( $tab->fields()['checkout'] ?? array() ) as $field ) {
				if ( 'courier_logos' === $field->field_name() ) {
					array_splice( $rows, 1, 0, array( Catalog::setting( $field, 'checkout' ) ) );
				}
			}
		}

		return $rows;
	}

	/**
	 * The feature switches (modules area) as one row each: its own name, its help line and, on the
	 * Overview, a "Set up" link to its section once it is on. admin.css draws the rows and switches.
	 *
	 * @param array $settings Settings.
	 * @param bool  $links    Add the "Set up" links.
	 * @return array
	 */
	private static function features( $settings, $links ) {
		$couriers = \Nashenski\Core\Lists::couriers();
		$sections = array(
			'documents'   => 'documents',
			'quick_order' => 'quick_order',
			'carts'       => 'abandoned_carts',
			'coupons'     => 'coupons',
		);

		foreach ( $settings as &$setting ) {
			$place = Catalog::place( $setting['id'] ?? '' );

			if ( 'checkbox' !== ( $setting['type'] ?? '' ) || 'modules' !== ( $place[0] ?? '' ) ) {
				continue;
			}

			$key  = $place[1];
			$name = $couriers[ $key ] ?? $setting['title'];
			$url  = isset( $couriers[ $key ] ) ? Page_Links::courier_url( $key ) : ( isset( $sections[ $key ] ) ? Page_Links::url( $sections[ $key ] ) : '' );
			$tip  = is_string( $setting['desc_tip'] ?? null ) ? esc_html( $setting['desc_tip'] ) : '';
			$link = $links && $url && 'yes' === \Nashenski\Core\Settings::get( 'modules', $key )
				? ' <a class="nashenski-feature-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Set up', 'nashenski-commerce' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></a>'
				: '';

			// WooCommerce prints a checkbox's tip as a line under it: the help, then the link.
			unset( $setting['checkboxgroup'] );
			$setting['title']    = $name;
			$setting['desc_tip'] = '' !== trim( $tip . $link ) ? trim( $tip . $link ) : false;
		}

		unset( $setting );

		return $settings;
	}

	/**
	 * Greyed out until the courier login works. WooCommerce skips it on save, so the saved value stays.
	 *
	 * @param mixed $setting Setting.
	 */
	private static function lock( $setting ) {
		$setting['custom_attributes']['disabled'] = 'disabled';
		$setting['is_option']                     = false;

		if ( 'select' === $setting['type'] && empty( $setting['options'] ) ) {
			$setting['options'] = array( '' => __( 'Available once the courier login works', 'nashenski-commerce' ) );
		}

		return $setting;
	}

	/**
	 * Each group in its own card; the cards sit in two columns on wide screens (admin.css). The card
	 * head shows the group title, WooCommerce prints the description and the fields in the body.
	 *
	 * @param mixed $settings Settings.
	 */
	private static function boxes( $settings ) {
		$boxed = array();

		foreach ( $settings as $setting ) {
			if ( 'title' === ( $setting['type'] ?? '' ) ) {
				// The feature switches (modules area) are the group "apis".
				$features         = 'nashenski_apis' === ( $setting['id'] ?? '' );
				$boxed[]          = array(
					'type'  => 'nashenski_box',
					'title' => $setting['title'] ?? '',
					'class' => $features ? 'nashenski-card--features' : '',
					'pill'  => $setting['nashenski_pill'] ?? null,
				);
				$setting['title'] = '';
			}

			$boxed[] = $setting;

			if ( 'sectionend' === ( $setting['type'] ?? '' ) ) {
				$boxed[] = array(
					'type' => 'nashenski_box',
					'end'  => true,
				);
			}
		}

		return $boxed;
	}

	/**
	 * Prints a row of a custom type (FIELD_TYPES): nashenski_{name} is printed by output_{name}().
	 *
	 * @param array $value Setting row.
	 */
	public static function output_field( $value ) {
		$name = substr( (string) ( $value['type'] ?? '' ), strlen( 'nashenski_' ) );

		if ( in_array( 'nashenski_' . $name, self::FIELD_TYPES, true ) ) {
			call_user_func( array( self::class, 'output_' . $name ), $value );
		}
	}

	/**
	 * The colour and size fields of the checkout look.
	 *
	 * @param array $value Setting row.
	 */
	public static function output_style( $value ) {
		\Nashenski\Checkout\Appearance::output_style_field( $value );
	}

	/**
	 * The checkout field table.
	 *
	 * @param array $value Setting row.
	 */
	public static function output_field_layout( $value ) {
		\Nashenski\Checkout\Field_Editor::output_layout_field( $value );
	}

	/**
	 * Output more.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_more( $value ) {
		echo empty( $value['end'] )
			? '</table><details class="nashenski-more"><summary>' . esc_html( ! empty( $value['title'] ) ? $value['title'] : __( 'More options', 'nashenski-commerce' ) ) . '</summary><table class="form-table">'
			: '</table></details><table class="form-table">';
	}

	/**
	 * Output cols.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_cols( $value ) {
		echo empty( $value['end'] ) ? '<div class="nashenski-cols">' : '</div>';
	}

	/**
	 * Opens a card with its head, or closes it.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_box( $value ) {
		if ( ! empty( $value['end'] ) ) {
			echo '</div></div>';
			return;
		}

		echo '<div class="' . esc_attr( trim( 'nashenski-card ' . ( $value['class'] ?? '' ) ) ) . '">';

		if ( '' !== (string) ( $value['title'] ?? '' ) ) {
			echo '<h2 class="nashenski-card__head">' . esc_html( $value['title'] );

			// The courier account card: whether the login works.
			if ( isset( $value['pill'] ) ) {
				printf(
					' <span class="nashenski-pill %1$s">%2$s</span>',
					esc_attr( $value['pill'] ? 'nashenski-pill--done' : 'nashenski-pill--bad' ),
					$value['pill'] ? esc_html__( 'Connected', 'nashenski-commerce' ) : esc_html__( 'Not connected', 'nashenski-commerce' )
				);
			}

			echo '</h2>';
		}

		echo '<div class="nashenski-card__body">';
	}

	/**
	 * Brand strip, flag line and the section tabs. The host gives the sections and their links;
	 * Help sits in the strip. Sections of Nashenski Pro (ids starting with "pro") follow a divider, with
	 * the label Pro gives them. The list keeps WooCommerce's subsubsub class, which Pro's badges target.
	 *
	 * @param array    $sections Section id => label.
	 * @param string   $current  Current section id.
	 * @param callable $link     Gives the address of a section id.
	 */
	public function header( $sections, $current, $link ) {
		$own = array();
		$pro = array();

		foreach ( $sections as $id => $label ) {
			$id = (string) $id;

			if ( 'help' !== $id ) {
				if ( 0 === strpos( $id, 'pro' ) ) {
					$pro[ $id ] = $label;
				} else {
					$own[ $id ] = $label;
				}
			}
		}
		?>
		<div class="nashenski-head">
			<img src="<?php echo esc_url( nashenski()->base_url() . 'assets/images/logo.png' ); ?>" width="28" height="28" alt="">
			<span class="nashenski-head__name"><?php esc_html_e( 'Nashenski Commerce', 'nashenski-commerce' ); ?></span>
			<span class="nashenski-head__version"><?php echo esc_html( \Nashenski\Core\Commerce::RELEASE ); ?></span>
			<span class="nashenski-head__links">
				<a href="<?php echo esc_url( Setup_Wizard::url() ); ?>"><?php esc_html_e( 'Run the setup again', 'nashenski-commerce' ); ?></a>
				<a href="<?php echo esc_url( Page_Links::url( 'help' ) ); ?>"<?php echo 'help' === $current ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Help and tips', 'nashenski-commerce' ); ?></a>
			</span>
		</div>
		<div class="nashenski-flag" aria-hidden="true"></div>
		<nav class="nashenski-tabs" aria-label="<?php esc_attr_e( 'Nashenski Commerce', 'nashenski-commerce' ); ?>">
			<ul class="subsubsub nashenski-tabs__list">
				<?php foreach ( $own + $pro as $id => $label ) : ?>
					<li<?php echo array_key_first( $pro ) === $id ? ' class="nashenski-tabs__item--pro"' : ''; ?>>
						<a class="nashenski-tabs__link" href="<?php echo esc_url( $link( $id ) ); ?>"<?php echo $current === $id ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<?php
	}

	/**
	 * The body of a section: notices, the courier links and notes, and the cards, whose rows the host
	 * prints. A section that is a page of its own (exports, help) prints that page instead.
	 *
	 * @param string   $id     Section id.
	 * @param callable $fields Prints the rows of the section.
	 * @return bool Whether the section has a Save button.
	 */
	public function body( $id, $fields ) {
		$section = $this->section( $id );

		// Imports of other WooCommerce plugins.
		if ( $this->woo ) {
			\Nashenski\Upgrade\Bulgarisation_Import::render();
			Import_Sources::render();
		}
		$this->output_price_update_notice();

		if ( ! $section ) {
			return true;
		}

		// An add-on's section that prints itself (nashenski_settings_screen).
		if ( isset( $section['output'] ) ) {
			return is_callable( $section['output'] ) && (bool) call_user_func( $section['output'], $this->woo );
		}

		if ( isset( $section['page'] ) ) {
			if ( 'export' === $section['page'] ) {
				if ( $this->tab( 'export' ) ) {
					self::output_export();
				} else {
					echo '<p class="nashenski-builder__note">' . esc_html__( 'Turn on documents in the Overview to also get the NRA audit file, the invoice archive and the Microinvest Delta file here.', 'nashenski-commerce' ) . '</p>';
				}

				// The custom export builder reads WooCommerce orders only.
				if ( $this->woo ) {
					\Nashenski\Accounting\Builder\Screen::output();
				}
			} else {
				Help_Page::output( $this->woo );
			}

			return false;
		}

		if ( 'couriers' === $id ) {
			// The save reads the courier from the form, not from a link that may have expired.
			echo '<input type="hidden" name="nashenski_courier" value="' . esc_attr( $this->current_courier() ) . '">';
			$this->output_courier_nav();
			$this->maybe_reload_courier_data( $this->current_courier() );
		}

		foreach ( $this->section_tabs( $id ) as $slug => $tab ) {
			$this->output_tab_notes( $slug, $tab );
		}

		// Checkout boxes stack in one column so the screen reads top to bottom; Overview checkboxes are switches (admin.css).
		echo '<div class="nashenski-boxes' . ( 'checkout' === $id ? ' nashenski-boxes--stack' : '' ) . ( '' === $id ? ' nashenski-boxes--overview' : '' ) . '">';
		$fields();
		echo '</div>';

		return true;
	}

	/**
	 * Second row of links in the Couriers section: one segment per courier that is turned on, with a
	 * dot that says whether its login works.
	 */
	private function output_courier_nav() {
		$couriers = $this->couriers();
		$current  = $this->current_courier();
		$logos    = \Nashenski\Checkout\Courier_Logos::get_logos();

		if ( count( $couriers ) < 2 ) {
			return;
		}

		echo '<nav class="nashenski-courier-nav" aria-label="' . esc_attr__( 'Couriers', 'nashenski-commerce' ) . '">';

		foreach ( $couriers as $courier ) {
			$connected = $this->courier_connected( $courier );

			printf(
				'<a href="%1$s" class="nashenski-courier-nav__item%2$s"%3$s>%4$s<span>%5$s</span><span class="nashenski-courier-nav__dot%6$s" aria-hidden="true"></span><span class="screen-reader-text">%7$s</span></a>',
				esc_url( Page_Links::courier_url( $courier ) ),
				$courier === $current ? ' is-current' : '',
				$courier === $current ? ' aria-current="page"' : '',
				isset( $logos[ $courier ] ) ? '<img src="' . esc_url( $logos[ $courier ] ) . '" alt="">' : '',
				esc_html( $this->tab( $courier )->screen_title() ),
				$connected ? ' nashenski-courier-nav__dot--on' : '',
				$connected ? esc_html__( 'Connected', 'nashenski-commerce' ) : esc_html__( 'Not connected', 'nashenski-commerce' )
			);
		}

		echo '</nav>';
	}

	/**
	 * Whether a courier's login works: the check of this page load for the courier on screen, else the
	 * result saved by the last check (BOX NOW saves none: its client's cached token), so the links to the
	 * other couriers do not check every login again.
	 *
	 * @param string $courier Courier slug.
	 * @return bool
	 */
	private function courier_connected( $courier ) {
		if ( $courier === $this->current_courier() ) {
			return '' === $this->login_error( $courier, $this->tab( $courier ) );
		}

		return 'boxnow' === $courier ? (bool) $this->tab( $courier )->connected() : filter_var( \Nashenski\Core\Settings::single( 'state_login_' . $courier ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * The login check of a courier or customer check part, once per page load: '' when it works.
	 *
	 * @param string $slug Part slug.
	 * @param object $tab  Part.
	 * @return string
	 */
	private function login_error( $slug, $tab ) {
		if ( ! isset( $this->login_errors[ $slug ] ) ) {
			// test_login() may call the service.
			$error                       = method_exists( $tab, 'test_login' ) ? trim( (string) $tab->test_login() ) : '';
			$this->login_errors[ $slug ] = '' !== trim( wp_strip_all_tags( $error, true ) ) ? $error : '';
		}

		return $this->login_errors[ $slug ];
	}

	/**
	 * Why a login failed, and the reload button of courier and customer check parts. A working courier
	 * login shows as a pill in the account card instead.
	 *
	 * @param mixed $slug Slug.
	 * @param mixed $tab Tab.
	 */
	private function output_tab_notes( $slug, $tab ) {
		$is_courier = in_array( $slug, $this->couriers(), true );
		$error      = $this->login_error( $slug, $tab );

		if ( '' !== $error ) {
			echo '<div class="notice notice-warning inline">' . wp_kses_post( $error ) . '</div>';
		}

		// BOX NOW gives no rate until the price type is saved (Shipping\BoxNow\Method).
		if ( 'boxnow' === $slug && ! \Nashenski\Core\Settings::get( 'courier_boxnow', 'pricing' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'BOX NOW delivery is off. Click Save to choose how prices are set. After you save, BOX NOW delivery will work.', 'nashenski-commerce' ) . '</p></div>';
		}

		if ( $is_courier ) {
			\Nashenski\Courier\Quote_Errors::print_notice( $slug );
			\Nashenski\Courier\Default_Weight::print_notice();

			$url = wp_nonce_url( add_query_arg( self::RELOAD, 1, Page_Links::courier_url( $slug ) ), self::RELOAD );

			printf(
				'<p class="nashenski-section-actions"><a class="button" href="%1$s">%2$s</a> <span class="description">%3$s</span></p>',
				esc_url( $url ),
				esc_html__( 'Reload offices and cities', 'nashenski-commerce' ),
				esc_html__( 'Downloads the latest cities, offices and lockers (and your profile) from the courier. They also update by themselves once a week.', 'nashenski-commerce' )
			);
		}
	}

	/**
	 * Maybe reload courier data.
	 *
	 * @param mixed $courier Courier.
	 */
	private function maybe_reload_courier_data( $courier ) {
		// Only the Reload link carries this nonce.
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::RELOAD ) ) {
			return;
		}

		if ( ! in_array( $courier, \Nashenski\Core\Commerce::COURIERS, true ) || ! current_user_can( $this->capability() ) ) {
			return;
		}

		$class = nashenski()->services()->get( $courier . '.api' );
		$class::empty_cache();

		if ( method_exists( $class, 'forget_account' ) ) {
			$class::forget_account();
		}

		echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Offices and cities will be downloaded again the next time they are needed.', 'nashenski-commerce' ) . '</p></div>';
	}

	/**
	 * Saves a section: the host stores the posted rows, then the screen catches up with the new values.
	 * A section that is a page of its own has nothing to save.
	 *
	 * @param string   $id    Section id.
	 * @param callable $store Stores the rows of the section.
	 */
	public function save( $id, $store ) {
		$section = $this->section( $id );

		// An add-on's section saves itself; the host checked the capability and its nonce before this.
		if ( isset( $section['output'] ) ) {
			if ( isset( $section['save'] ) && is_callable( $section['save'] ) ) {
				call_user_func( $section['save'], $this->woo );
			}
			return;
		}

		if ( ! $section || isset( $section['page'] ) ) {
			return;
		}

		$store();

		// A feature switch may have changed: rebuild the tab list so its settings show on this same page load.
		$this->tabs = null;

		// WooCommerce read the settings before saving them, which built the courier clients from the old
		// login and environment. Rebuild them so the login check below and the page use the saved ones.
		nashenski()->services()->reset();

		// Courier and customer check parts check the login and fill profile data after saving.
		$areas = array();
		foreach ( $this->section_tabs( $id ) as $tab ) {
			$areas[] = defined( get_class( $tab ) . '::AREA' ) ? $tab::AREA : '';
		}
		Catalog::saved( array_filter( $areas ) );
	}

	/**
	 * The weekly check found published prices that differ from the saved ones.
	 */
	private function output_price_update_notice() {
		// Only the Dismiss link below carries this nonce.
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'nashenski_dismiss_prices' ) ) {
			if ( current_user_can( $this->capability() ) ) {
				\Nashenski\Pricing\Updater::forget();
			}
		}

		$found = get_option( \Nashenski\Pricing\Updater::NOTICE_OPTION, array() );

		if ( empty( $found ) || ! is_array( $found ) ) {
			return;
		}

		$names = \Nashenski\Core\Lists::couriers();
		$links = array();

		foreach ( $found as $courier => $date ) {
			if ( isset( $names[ $courier ] ) ) {
				$links[] = '<a href="' . esc_url( Page_Links::courier_url( $courier ) ) . '">' . esc_html( $names[ $courier ] ) . '</a>';
			}
		}

		if ( $links ) {
			echo '<div class="notice notice-info inline"><p>' . wp_kses_post(
				sprintf(
				/* translators: %s: courier names with links */
					__( 'New published prices were found for %s. Open the courier, press "Check the courier website" and decide whether to use them.', 'nashenski-commerce' ),
					implode( ', ', $links )
				)
			) . ' <a href="' . esc_url( wp_nonce_url( add_query_arg( 'nashenski_dismiss_prices', 1 ), 'nashenski_dismiss_prices' ) ) . '">' . esc_html__( 'Dismiss', 'nashenski-commerce' ) . '</a></p></div>';
		}
	}

	/**
	 * Couriers section: the "Public prices" group of the current courier.
	 *
	 * @param mixed $courier Courier.
	 */
	private function price_list_settings( $courier ) {
		if ( ! in_array( $courier, \Nashenski\Pricing\Price_Lists::COURIERS, true ) ) {
			return array();
		}

		$list = \Nashenski\Pricing\Price_Lists::get( $courier );
		$used = (int) get_option( \Nashenski\Pricing\Public_Price::used_option( $courier ), 0 );
		$free = $this->free_rows( $courier );
		$text = $this->woo
			/* translators: 1: link to the courier price list, 2: date */
			? __( 'Always used in Bulgaria when this courier is not connected, does not answer or answers with an error, so customers can always order. The customer then reads that the courier connection is unavailable and the price may differ, and the order gets a note. The starting prices are the %1$s from %2$s and may be out of date. Check the courier website for newer prices, or enter your own prices instead, for example from a contract price sheet the courier gave you.', 'nashenski-commerce' )
			/* translators: 1: link to the courier price list, 2: date */
			: __( 'The delivery prices at the FluentCart checkout in Bulgaria, by weight. The starting prices are the %1$s from %2$s and may be out of date. Check the courier website for newer prices, or enter your own prices instead, for example from a contract price sheet the courier gave you.', 'nashenski-commerce' );

		$desc = sprintf(
			$text,
			'<a href="' . esc_url( $list['source'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'courier\'s published price list', 'nashenski-commerce' ) . '</a>',
			esc_html( \Nashenski\Pricing\Price_Lists::date_text( \Nashenski\Pricing\Price_Lists::defaults( $courier ) ) )
		);

		// The fallback counter means something only where the courier is asked first (WooCommerce).
		if ( $this->woo ) {
			$desc .= ' <strong>' . esc_html(
				$used
					/* translators: %s: date and time */
					? sprintf( __( 'Last used at checkout: %s.', 'nashenski-commerce' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $used ) )
					: __( 'Not used at checkout so far.', 'nashenski-commerce' )
			) . '</strong>';
		}

		return array_merge(
			array(
				array(
					'type'  => 'title',
					'id'    => 'nashenski_prices_' . $courier,
					'title' => __( 'Public prices', 'nashenski-commerce' ),
					'desc'  => $desc,
				),
				array(
					'type'    => 'nashenski_price_list',
					'id'      => \Nashenski\Pricing\Price_Lists::option_name( $courier ),
					'title'   => __( 'Price list', 'nashenski-commerce' ),
					'courier' => $courier,
					'summary' => \Nashenski\Pricing\Price_Lists::summary( $courier, $this->tab( $courier )->screen_title() ),
				),
			),
			$free,
			array(
				array(
					'type' => 'sectionend',
					'id'   => 'nashenski_prices_' . $courier,
				),
			)
		);
	}

	/**
	 * The FluentCart free delivery totals of a courier's Public prices card. FluentCart prices every delivery
	 * from this list (the courier is asked only for labels and abroad) and has no shipping zones to hold the
	 * free totals, so they sit here; beside WooCommerce too, whose methods keep their own.
	 *
	 * @param string $courier Courier slug.
	 * @return array Rows, none while FluentCart is not active.
	 */
	private function free_rows( $courier ) {
		if ( $this->woo && ! \Nashenski\Store\Shops::has_fluent() ) {
			return array();
		}

		$note = $this->woo ? ' ' . __( 'For the FluentCart checkout. The WooCommerce shipping methods have their own.', 'nashenski-commerce' ) : '';
		$free = array(
			array(
				'type'              => 'number',
				'id'                => 'nashenski_courier_' . $courier . '[free_over]',
				'title'             => __( 'Free delivery for orders over', 'nashenski-commerce' ),
				'desc'              => __( 'Orders at or above this total ship for free with this courier. Leave empty for no free shipping.', 'nashenski-commerce' ) . $note,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.01',
				),
			),
		);
		// Abroad the courier prices FluentCart's rates live ("Ship abroad"); the free totals by country as on the WooCommerce methods.
		if ( isset( \Nashenski\Pricing\Delivery_Price::ABROAD[ $courier ] ) ) {
			$free[] = array(
				'type'        => 'text',
				'id'          => 'nashenski_courier_' . $courier . '[free_over_abroad]',
				'title'       => __( 'Free shipping over, abroad', 'nashenski-commerce' ),
				'desc'        => __( 'Country code and order total, for example RO=150, GR=200. Countries not listed get no free shipping.', 'nashenski-commerce' ) . $note,
				'placeholder' => 'RO=150, GR=200',
			);
		}

		return $free;
	}

	/**
	 * Editable price list: weight rows with office, locker and address prices, the rule above the
	 * last row, VAT, surcharge and cash on delivery fee.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_price_list( $value ) {
		$courier = $value['courier'];
		$list    = \Nashenski\Pricing\Price_Lists::get( $courier );
		$name    = $value['id'];
		$kinds   = array(
			'office'  => __( 'To an office', 'nashenski-commerce' ),
			'locker'  => __( 'To a locker', 'nashenski-commerce' ),
			'address' => __( 'To an address', 'nashenski-commerce' ),
		);
		$number  = function ( $field, $current, $step = '0.01' ) {
			return sprintf( '<input type="number" min="0" step="%1$s" name="%2$s" value="%3$s">', esc_attr( $step ), esc_attr( $field ), esc_attr( null === $current ? '' : $current ) );
		};
		// Closed unless the weekly check found newer prices for this courier (the notice sends the owner here).
		$open = isset( ( (array) get_option( \Nashenski\Pricing\Updater::NOTICE_OPTION, array() ) )[ $courier ] );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label><?php echo esc_html( $value['title'] ); ?></label></th>
			<td class="forminp nashenski-price-list" data-name="<?php echo esc_attr( $name ); ?>" data-courier="<?php echo esc_attr( $courier ); ?>" data-defaults="<?php echo esc_attr( wp_json_encode( \Nashenski\Pricing\Price_Lists::normalize( \Nashenski\Pricing\Price_Lists::defaults( $courier ), $courier ) ) ); ?>">
				<details class="nashenski-price-list__details"<?php echo $open ? ' open' : ''; ?>>
					<summary><?php echo esc_html( $value['summary'] ?? $value['title'] ); ?></summary>
					<table class="widefat striped nashenski-price-list__table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Up to (kg)', 'nashenski-commerce' ); ?></th>
								<?php foreach ( $kinds as $label ) : ?>
									<th><?php echo esc_html( $label ); ?></th>
								<?php endforeach; ?>
								<th class="nashenski-rows__remove"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'nashenski-commerce' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $list['bands'] as $i => $band ) : ?>
								<tr>
									<td><?php echo wp_kses( $number( $name . '[bands][' . $i . '][to]', $band['to'], '0.001' ), \Nashenski\Core\Text::allowed_html() ); ?></td>
									<?php foreach ( array_keys( $kinds ) as $kind ) : ?>
										<td><?php echo wp_kses( $number( $name . '[bands][' . $i . '][' . $kind . ']', $band[ $kind ] ), \Nashenski\Core\Text::allowed_html() ); ?></td>
									<?php endforeach; ?>
									<td class="nashenski-rows__remove"><button type="button" class="button-link nashenski-price-list__delete" aria-label="<?php esc_attr_e( 'Remove row', 'nashenski-commerce' ); ?>">&times;</button></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot>
							<tr>
								<th><?php esc_html_e( 'Heavier: base', 'nashenski-commerce' ); ?></th>
								<?php foreach ( array_keys( $kinds ) as $kind ) : ?>
									<td><?php echo wp_kses( $number( $name . '[over][base][' . $kind . ']', $list['over']['base'][ $kind ] ), \Nashenski\Core\Text::allowed_html() ); ?></td>
								<?php endforeach; ?>
								<td></td>
							</tr>
							<tr>
								<th><?php esc_html_e( '+ per kg above the last row', 'nashenski-commerce' ); ?></th>
								<?php foreach ( array_keys( $kinds ) as $kind ) : ?>
									<td><?php echo wp_kses( $number( $name . '[over][per_kg][' . $kind . ']', $list['over']['per_kg'][ $kind ] ), \Nashenski\Core\Text::allowed_html() ); ?></td>
								<?php endforeach; ?>
								<td></td>
							</tr>
						</tfoot>
					</table>
					<p><button type="button" class="button nashenski-price-list__add"><?php esc_html_e( 'Add row', 'nashenski-commerce' ); ?></button></p>

					<div class="nashenski-price-list__extras">
						<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[vat_included]" value="1" <?php checked( $list['vat_included'] ); ?>> <?php esc_html_e( 'Prices include VAT', 'nashenski-commerce' ); ?></label>
						<label><?php esc_html_e( 'Extra surcharge (fuel, toll) %', 'nashenski-commerce' ); ?> <?php echo wp_kses( $number( $name . '[surcharge]', $list['surcharge'] ), \Nashenski\Core\Text::allowed_html() ); ?></label>
						<label><?php esc_html_e( 'Cash on delivery fee %', 'nashenski-commerce' ); ?> <?php echo wp_kses( $number( $name . '[cod][percent]', $list['cod']['percent'] ), \Nashenski\Core\Text::allowed_html() ); ?></label>
						<label><?php esc_html_e( 'at least', 'nashenski-commerce' ); ?> <?php echo wp_kses( $number( $name . '[cod][min]', $list['cod']['min'] ), \Nashenski\Core\Text::allowed_html() ); ?></label>
						<label><?php esc_html_e( 'Valid from', 'nashenski-commerce' ); ?> <input type="date" name="<?php echo esc_attr( $name ); ?>[valid_from]" value="<?php echo esc_attr( $list['valid_from'] ); ?>"></label>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[source]" value="<?php echo esc_attr( $list['source'] ); ?>">
					</div>

					<p class="nashenski-price-list__actions">
						<?php if ( has_action( 'wp_ajax_nashenski_check_prices' ) ) : // Pricing\Updater answers it, on both kinds of shop (Commerce::boot_fluent()). ?>
							<button type="button" class="button nashenski-price-list__check" data-nonce="<?php echo esc_attr( wp_create_nonce( 'nashenski_check_prices' ) ); ?>"><?php esc_html_e( 'Check the courier website', 'nashenski-commerce' ); ?></button>
						<?php endif; ?>
						<button type="button" class="button-link nashenski-price-list__restore">
							<?php
							/* translators: %s: date */
							echo esc_html( sprintf( __( 'Reset to the published prices from %s', 'nashenski-commerce' ), \Nashenski\Pricing\Price_Lists::date_text( \Nashenski\Pricing\Price_Lists::defaults( $courier ) ) ) );
							?>
						</button>
						<span class="spinner"></span>
					</p>
					<div class="nashenski-price-list__result" aria-live="polite"></div>
					<p class="description"><?php esc_html_e( 'Prices are for parcels you hand in at a courier office. Changes take effect after you save.', 'nashenski-commerce' ); ?></p>
				</details>
			</td>
		</tr>
		<?php
	}

	/**
	 * A login, key or secret: the mask posted back unchanged means "keep the saved value". A new value is
	 * kept as typed, as WooCommerce keeps a password field (it only trims it): a real password may hold any
	 * printable character, "<" and "%" too. Only what no password has is taken out: control characters and
	 * text that is not valid UTF-8. The value goes to the courier or service it belongs to and is shown masked.
	 *
	 * @param mixed $value     Value.
	 * @param array $option    Setting definition.
	 * @param mixed $raw_value Raw value.
	 * @return mixed
	 */
	public static function keep_secret( $value, $option, $raw_value ) {
		$place = Catalog::place( $option['id'] ?? '' );
		if ( null === $place || ! Catalog::is_secret( $place[0], $place[1], (string) ( $option['type'] ?? '' ) ) ) {
			return $value;
		}

		if ( self::SECRET_MASK === $raw_value ) {
			return \Nashenski\Core\Settings::by_id( $option['id'], '' );
		}

		return is_string( $value ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', wp_check_invalid_utf8( $value ) ) ) : $value;
	}

	/**
	 * Server-side check of what a text field declares: "required", "email" and "digits" in its rules, and a number field is never negative.
	 * A value that fails keeps the earlier one and tells the user, because the browser check alone is no check.
	 *
	 * @param mixed $value     Value.
	 * @param array $option    Setting definition.
	 * @param mixed $raw_value Raw value.
	 * @return mixed
	 */
	public static function sanitize_rules_field( $value, $option, $raw_value ) {
		unset( $raw_value ); // The sanitizers share one signature.

		if ( Catalog::valid( $value, (array) $option ) ) {
			return $value;
		}

		/* translators: %s: name of the setting */
		self::add_error( sprintf( __( '"%s" was not saved: the value is not valid, so the earlier one stays.', 'nashenski-commerce' ), $option['title'] ?? $option['id'] ) );

		return \Nashenski\Core\Settings::by_id( $option['id'], '' );
	}

	/**
	 * Runs the sanitizers (SANITIZERS), the same ones the WooCommerce settings screen runs on save.
	 * Fields and the command line call this instead of the WooCommerce filter. Each sanitizer ignores the
	 * types it does not handle.
	 *
	 * @param mixed $value  Value to clean.
	 * @param array $option Setting definition.
	 * @param mixed ...$raw The posted value; without it (the command line) each sanitizer reads the value so far.
	 * @return mixed
	 */
	public static function sanitize_value( $value, $option, ...$raw ) {
		foreach ( self::SANITIZERS as $sanitizer ) {
			$value = call_user_func( $sanitizer[1], $value, $option, $raw ? $raw[0] : $value );
		}

		return $value;
	}

	/**
	 * Sanitize price list field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_price_list_field( $value, $option, $raw_value ) {
		if ( 'nashenski_price_list' !== ( $option['type'] ?? '' ) ) {
			return $value;
		}

		// The prices were reviewed and saved: this courier leaves the "new published prices" notice.
		\Nashenski\Pricing\Updater::forget( $option['courier'] );

		return wp_json_encode( \Nashenski\Pricing\Price_Lists::normalize( (array) $raw_value, $option['courier'] ) );
	}

	/**
	 * Price table field: rows of "from / to / price" (and "from price / to price").
	 * Stored as JSON, exactly like before.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_rows( $value ) {
		$labels   = (array) ( $value['labels'] ?? array() );
		$two      = ! empty( $value['two'] );
		$rows     = json_decode( (string) \Nashenski\Core\Settings::by_id( $value['id'], '' ), true );
		$rows     = is_array( $rows ) && $rows ? array_values( $rows ) : array( array() );
		$columns  = $two ? array( 'from', 'to', 'from_price', 'to_price', 'price' ) : array( 'from', 'to', 'price' );
		$headers  = $two
			? array( $labels['type'] ?? '', $labels['type'] ?? '', $labels['type2'] ?? '', $labels['type2'] ?? '', $labels['price_text'] ?? '' )
			: array( $labels['type'] ?? '', $labels['type'] ?? '', $labels['price_text'] ?? '' );
		$prefixes = $two
			? array( __( 'From', 'nashenski-commerce' ), __( 'Under', 'nashenski-commerce' ), __( 'From', 'nashenski-commerce' ), __( 'Under', 'nashenski-commerce' ), '' )
			: array( __( 'From', 'nashenski-commerce' ), __( 'Under', 'nashenski-commerce' ), '' );
		$name     = $value['id'];
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label><?php echo esc_html( $value['title'] ); ?></label>
			</th>
			<td class="forminp">
				<fieldset <?php disabled( ! empty( $value['custom_attributes']['disabled'] ) ); ?>>
				<table class="widefat striped nashenski-rows" data-name="<?php echo esc_attr( $name ); ?>" data-columns="<?php echo esc_attr( implode( ',', $columns ) ); ?>">
					<thead>
						<tr>
							<?php foreach ( $columns as $i => $column ) : ?>
								<th><?php echo esc_html( trim( $prefixes[ $i ] . ' ' . $headers[ $i ] ) ); ?></th>
							<?php endforeach; ?>
							<th class="nashenski-rows__remove"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'nashenski-commerce' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $r => $row ) : ?>
							<tr>
								<?php foreach ( $columns as $column ) : ?>
									<td><input type="number" min="0" step="0.001" name="<?php echo esc_attr( $name . '[' . $r . '][' . $column . ']' ); ?>" value="<?php echo esc_attr( $row[ $column ] ?? '' ); ?>"></td>
								<?php endforeach; ?>
								<td class="nashenski-rows__remove"><button type="button" class="button-link nashenski-rows__delete" aria-label="<?php esc_attr_e( 'Remove row', 'nashenski-commerce' ); ?>">&times;</button></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button nashenski-rows__add"><?php esc_html_e( 'Add row', 'nashenski-commerce' ); ?></button></p>
				</fieldset>
				<?php if ( ! empty( $value['desc'] ) ) : ?>
					<p class="description"><?php echo wp_kses_post( $value['desc'] ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Sanitize rows field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_rows_field( $value, $option, $raw_value ) {
		if ( 'nashenski_rows' !== ( $option['type'] ?? '' ) ) {
			return $value;
		}

		$columns = ! empty( $option['two'] ) ? array( 'from', 'to', 'from_price', 'to_price', 'price' ) : array( 'from', 'to', 'price' );
		$rows    = array();
		$refused = false;

		foreach ( (array) $raw_value as $row ) {
			$clean = array();

			foreach ( $columns as $column ) {
				// Without WooCommerce a decimal comma is read as a point, as the price lists do.
				$number           = isset( $row[ $column ] ) && function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $row[ $column ] ) : str_replace( ',', '.', trim( (string) ( $row[ $column ] ?? '' ) ) );
				$clean[ $column ] = isset( $row[ $column ] ) && '' !== $row[ $column ] ? \Nashenski\Pricing\Price_Lists::non_negative( $number ) : '';
				// A value that was typed but is not a number from zero up must not become an empty cell (the row is refused below).
				$refused = $refused || ( isset( $row[ $column ] ) && '' !== $row[ $column ] && '' === $clean[ $column ] );
			}

			// A row with a range but no price gives no rate: refuse it.
			$refused = $refused || ( '' === $clean['price'] && '' !== implode( '', $clean ) );

			if ( implode( '', $clean ) !== '' ) {
				$rows[] = $clean;
			}
		}

		if ( $refused ) {
			/* translators: %s: name of the setting */
			self::add_error( sprintf( __( '"%s" was not saved: a weight or price must be a number from zero up, and every band needs a price, so the earlier list stays.', 'nashenski-commerce' ), $option['title'] ?? $option['id'] ) );

			return \Nashenski\Core\Settings::by_id( $option['id'], '' );
		}

		return wp_json_encode( $rows );
	}

	/**
	 * Choices with a checkbox each. Saved as a JSON list of the checked keys.
	 *
	 * @param mixed $value Value.
	 */
	public static function output_methods( $value ) {
		$saved   = json_decode( (string) \Nashenski\Core\Settings::by_id( $value['id'], '' ), true );
		$saved   = is_array( $saved ) ? $saved : array();
		$choices = (array) ( $value['choices'] ?? array() );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label><?php echo esc_html( $value['title'] ); ?></label>
			</th>
			<td class="forminp nashenski-methods-field">
				<fieldset>
					<?php if ( $choices ) : ?>
						<?php foreach ( $choices as $key => $label ) : ?>
							<label class="nashenski-methods-field__item"><input type="checkbox" name="<?php echo esc_attr( $value['id'] ); ?>[]" value="<?php echo esc_attr( $key ); ?>"<?php checked( in_array( $key, $saved, true ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
						<?php endforeach; ?>
					<?php else : ?>
						<p class="description"><?php echo esc_html( $value['nashenski_empty'] ?? __( 'No payment method is turned on in WooCommerce yet.', 'nashenski-commerce' ) ); ?></p>
					<?php endif; ?>
				</fieldset>
				<?php if ( ! empty( $value['desc'] ) ) : ?>
					<p class="description"><?php echo wp_kses_post( $value['desc'] ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Sanitize methods field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_methods_field( $value, $option, $raw_value ) {
		if ( 'nashenski_methods' !== ( $option['type'] ?? '' ) ) {
			return $value;
		}

		// Only the methods that are listed can be saved.
		$checked = array_map( 'sanitize_text_field', (array) $raw_value );

		return wp_json_encode( array_values( array_intersect( array_keys( (array) ( $option['choices'] ?? array() ) ), $checked ) ) );
	}
	/**
	 * Image from the media library (stores the attachment ID).
	 *
	 * @param mixed $value Value.
	 */
	public static function output_image( $value ) {
		$id  = absint( \Nashenski\Core\Settings::by_id( $value['id'], 0 ) );
		$src = $id ? wp_get_attachment_image_url( $id, 'medium' ) : '';
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $value['id'] ); ?>"><?php echo esc_html( $value['title'] ); ?></label>
			</th>
			<td class="forminp nashenski-image-field">
				<input type="hidden" id="<?php echo esc_attr( $value['id'] ); ?>" name="<?php echo esc_attr( $value['id'] ); ?>" value="<?php echo esc_attr( $id ? $id : '' ); ?>">
				<div class="nashenski-image-field__preview"<?php echo $src ? '' : ' hidden'; ?>>
					<img src="<?php echo esc_url( $src ); ?>" alt="">
				</div>
				<p>
					<button type="button" class="button nashenski-image-field__choose" data-title="<?php echo esc_attr( $value['title'] ); ?>"><?php esc_html_e( 'Choose image', 'nashenski-commerce' ); ?></button>
					<button type="button" class="button-link button-link-delete nashenski-image-field__remove"<?php echo $id ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove', 'nashenski-commerce' ); ?></button>
				</p>
				<?php if ( ! empty( $value['desc'] ) ) : ?>
					<p class="description"><?php echo wp_kses_post( $value['desc'] ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Sanitize image field.
	 *
	 * @param mixed $value Value.
	 * @param mixed $option Option.
	 * @param mixed $raw_value Raw value.
	 * @return mixed Result.
	 */
	public static function sanitize_image_field( $value, $option, $raw_value ) {
		if ( 'nashenski_image' !== ( $option['type'] ?? '' ) ) {
			return $value;
		}

		$id = absint( $raw_value );

		return $id && wp_attachment_is_image( $id ) ? $id : '';
	}

	/**
	 * Output export.
	 */
	private static function output_export() {
		$month   = gmdate( 'Y-m', strtotime( 'first day of last month' ) );
		$nonce   = wp_create_nonce( 'nashenski_export_run' );
		$exports = array();

		if ( 'yes' === \Nashenski\Core\Settings::get( 'nra', 'audit_file' ) ) {
			$exports[] = array(
				'action'         => 'nashenski_export_run_nra',
				'title'          => __( 'Standardised audit file (Annex 38)', 'nashenski-commerce' ),
				'desc'           => __( 'The monthly XML file for the NRA under Ordinance N-18. There is no limit on the number of orders.', 'nashenski-commerce' ),
				'button'         => __( 'Create XML file', 'nashenski-commerce' ),
				'generate_files' => true,
			);
		}

		$exports[] = array(
			'action' => 'nashenski_export_run_archive',
			'title'  => __( 'Invoice archive', 'nashenski-commerce' ),
			'desc'   => __( 'A ZIP file with all invoices and credit notes of the month.', 'nashenski-commerce' ),
			'button' => __( 'Download archive', 'nashenski-commerce' ),
		);

		$exports[] = array(
			'action' => 'nashenski_export_run_microinvest',
			'title'  => __( 'Microinvest Delta', 'nashenski-commerce' ),
			'desc'   => __( 'The documents of the month in the import format of Microinvest Delta.', 'nashenski-commerce' ),
			'button' => __( 'Create file', 'nashenski-commerce' ),
		);

		?>
		<h2 class="nashenski-ready-title"><?php esc_html_e( 'Ready-made files', 'nashenski-commerce' ); ?></h2>
		<div class="nashenski-tiles nashenski-ready">
			<?php foreach ( $exports as $export ) : ?>
				<?php $id = 'nashenski-export-' . sanitize_html_class( $export['action'] ); ?>
				<div class="nashenski-tile nashenski-export-box" data-action="<?php echo esc_attr( $export['action'] ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>">
					<h3 class="nashenski-export-box__title"><?php echo esc_html( $export['title'] ); ?></h3>
					<p class="nashenski-tile__note"><?php echo esc_html( $export['desc'] ); ?></p>
					<p class="nashenski-export-box__run">
						<label for="<?php echo esc_attr( $id ); ?>-month"><?php esc_html_e( 'Month', 'nashenski-commerce' ); ?></label>
						<input type="month" id="<?php echo esc_attr( $id ); ?>-month" data-field="year" value="<?php echo esc_attr( $month ); ?>" max="<?php echo esc_attr( gmdate( 'Y-m' ) ); ?>" required>
						<button type="button" class="button button-primary nashenski-export-box__submit"><?php echo esc_html( $export['button'] ); ?></button>
						<span class="spinner"></span>
					</p>
					<?php if ( ! empty( $export['generate_files'] ) ) : ?>
						<label class="nashenski-export-box__older"><input type="checkbox" data-field="generate_files" value="true"> <?php esc_html_e( 'Create missing documents for orders placed before the plugin was installed', 'nashenski-commerce' ); ?></label>
					<?php endif; ?>
					<div class="nashenski-export-box__result" aria-live="polite"></div>
				</div>
			<?php endforeach; ?>
			<?php \Nashenski\Documents\Fluent_Rebuild::box(); ?>
		</div>
		<?php
	}
}
