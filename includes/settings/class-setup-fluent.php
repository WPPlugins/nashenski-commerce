<?php
/**
 * The setup wizard's FluentCart side.
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Settings;

defined( 'ABSPATH' ) || exit;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\TaxClass;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Services\Tax\TaxManager;

/**
 * What Setup_Wizard reads and writes on a FluentCart-only shop, through FluentCart's own classes: the
 * store details, VAT and the checkout phone field. The courier carriers are set in Setup_Wizard::fluent_shipping().
 */
class Setup_Fluent {
	/**
	 * FluentCart's tax settings. Only its REST controllers save them, with update_option(), so the
	 * wizard does the same, as FluentCart's onboarding does (OnboardingController::saveTaxSettings()).
	 */
	const TAX_OPTION = 'fluent_cart_tax_configuration_settings';

	/** Our store key => FluentCart store setting ('address' also clears the second address line). */
	const STORE = array(
		'company_name' => 'company_name',
		'company_id'   => 'legal_registration_id',
		'vat_number'   => 'seller_vat_id',
		'town'         => 'store_city',
		'address'      => 'store_address1',
	);

	/** FluentCart tax class slug => Bulgarian VAT percent. FluentCart reads a VAT registration's rates by class slug. */
	const RATES = array(
		'standard' => 20,
		'reduced'  => 9,
	);

	/**
	 * The store details FluentCart has, by our store keys: the defaults of empty wizard fields.
	 *
	 * @return array
	 */
	public static function store_defaults() {
		$store  = new StoreSettings();
		$values = array();

		foreach ( self::STORE as $key => $name ) {
			$values[ $key ] = (string) $store->get( $name, '' );
		}

		$values['address'] = trim( $values['address'] . ' ' . $store->get( 'store_address2', '' ) );

		return $values;
	}

	/**
	 * Copies the store details the owner filled in to FluentCart's store settings. Returns how many changed.
	 *
	 * @param array $values Our store key => checked value.
	 * @return int
	 */
	public static function save_store( $values ) {
		$store   = new StoreSettings();
		$was     = self::store_defaults();
		$changes = array();

		foreach ( self::STORE as $key => $name ) {
			if ( isset( $values[ $key ] ) && '' !== $values[ $key ] && $was[ $key ] !== $values[ $key ] ) {
				$changes[ $name ] = $values[ $key ];
			}
		}

		// The field holds the whole address, so the second line would repeat a part of it.
		if ( isset( $changes['store_address1'] ) && '' !== (string) $store->get( 'store_address2', '' ) ) {
			$changes['store_address2'] = '';
		}

		if ( $changes && '' === (string) $store->get( 'store_country', '' ) ) {
			$changes['store_country'] = 'BG';
		}

		if ( $changes ) {
			$store->save( $changes );
		}

		return count( $changes );
	}

	/**
	 * FluentCart's tax state for the form.
	 *
	 * @return array on (taxes on), included (prices entered with VAT), reduced (Bulgaria has a 9% rate).
	 */
	public static function tax() {
		$settings = ( new TaxModule() )->getSettings();
		$rates    = self::bg_rates();

		return array(
			'on'       => 'yes' === ( $settings['enable_tax'] ?? 'no' ),
			'included' => 'excluded' !== ( $settings['tax_inclusion'] ?? '' ),
			'reduced'  => (float) ( $rates['reduced']['rate'] ?? 0 ) > 0,
		);
	}

	/**
	 * VAT in FluentCart, as on WooCommerce: registered turns taxes on, sets whether prices are entered
	 * with VAT and makes sure Bulgaria has a 20% rate (with 9%, also one in the reduced class); not
	 * registered turns taxes off and keeps the rates. Never a second rate on a re-run.
	 *
	 * @param string $vat        vat20, vat9, none, or '' to leave VAT alone.
	 * @param bool   $included   Prices are entered with VAT.
	 * @param string $vat_number The shop's VAT number, '' for none.
	 * @return array report (lines), changed (number of settings), reduced (products need the class).
	 */
	public static function vat( $vat, $included, $vat_number ) {
		$out = array(
			'report'  => array(),
			'changed' => 0,
			'reduced' => false,
		);

		if ( '' === $vat ) {
			return $out;
		}

		$settings = ( new TaxModule() )->getSettings();
		$was      = $settings;
		$eu       = (array) ( $settings['eu_vat_settings'] ?? array() );

		// Read from the registrations on every load, so not stored here (TaxModule::getSettings()).
		unset( $eu['country_registrations'] );

		$settings['enable_tax'] = 'none' === $vat ? 'no' : 'yes';

		if ( 'none' !== $vat ) {
			$settings['tax_inclusion'] = $included ? 'included' : 'excluded';

			// Without a way to collect EU VAT, FluentCart charges none in the EU: Bulgarian VAT for every EU
			// buyer, as for a shop outside the OSS scheme (TaxCalculator::getEuTaxRates()). A chosen way stays.
			if ( empty( $eu['method'] ) ) {
				$eu['method']       = 'home';
				$eu['home_country'] = 'BG';
				$eu['home_vat']     = $vat_number;
				$out['report'][]    = __( 'FluentCart now charges Bulgarian VAT to buyers in the EU. If you use the EU OSS scheme, change this in the FluentCart tax settings.', 'nashenski-commerce' );
			}
		}

		$settings['eu_vat_settings'] = $eu;

		foreach ( array( 'enable_tax', 'tax_inclusion' ) as $key ) {
			$out['changed'] += (int) ( ( $was[ $key ] ?? '' ) !== ( $settings[ $key ] ?? '' ) );
		}

		if ( $out['changed'] || $out['report'] ) {
			update_option( self::TAX_OPTION, $settings, true );
		}

		if ( 'none' === $vat ) {
			return $out;
		}

		$manager = TaxManager::getInstance();

		// Taxes for Bulgaria (with the EU) can be switched off on FluentCart's tax screen.
		if ( ! $manager->isTaxEnabledForCountry( 'BG' ) ) {
			$manager->setTaxEnabledForCountry( 'BG', true );
			++$out['changed'];
		}

		$registration = (array) $manager->getEuVatRegistration( 'BG' );
		$rates        = self::bg_rates();
		$wanted       = 'vat9' === $vat ? self::RATES : array_slice( self::RATES, 0, 1 );

		foreach ( $wanted as $slug => $rate ) {
			if ( 'reduced' === $slug && ! TaxClass::query()->where( 'slug', $slug )->exists() ) {
				$title = __( 'Reduced rate', 'nashenski-commerce' );

				TaxClass::query()->create(
					array(
						'title' => $title,
						'slug'  => $slug,
						'meta'  => array(
							'priority'   => 5,
							'categories' => array(),
						),
					)
				);
				/* translators: %s: tax class name */
				$out['report'][] = sprintf( __( 'Tax class added: %s', 'nashenski-commerce' ), $title );
			}

			if ( (float) ( $rates[ $slug ]['rate'] ?? 0 ) > 0 ) {
				/* translators: %s: VAT percent */
				$out['report'][] = sprintf( __( 'A tax rate for Bulgaria was there already, so no %s%% rate was added.', 'nashenski-commerce' ), $rate );
				continue;
			}

			$rates[ $slug ] = array(
				'rate'  => (float) $rate,
				'label' => __( 'VAT', 'nashenski-commerce' ),
			);
			/* translators: %s: VAT percent */
			$out['report'][] = sprintf( __( 'Tax rate added: %s%% VAT for Bulgaria', 'nashenski-commerce' ), $rate );
		}

		if ( self::bg_rates() !== $rates ) {
			// The shape FluentCart's own registration form saves (TaxEUController::saveCountryRegistration()).
			$manager->saveEuVatRegistration(
				'BG',
				array(
					'country'   => 'BG',
					'vat'       => (string) ( $registration['vat'] ?? '' ) !== '' ? $registration['vat'] : $vat_number,
					'rate'      => (float) ( $rates['standard']['rate'] ?? 0 ),
					'rates'     => $rates,
					'tax_label' => (string) ( $rates['standard']['label'] ?? '' ),
				)
			);
		}

		$out['reduced'] = 'vat9' === $vat && (float) ( $rates['reduced']['rate'] ?? 0 ) > 0;

		return $out;
	}

	/**
	 * Turns the checkout phone on and makes it required, for the billing and the shipping address: the
	 * couriers need it. Every other field keeps its setting. Returns whether it changed.
	 *
	 * @return bool
	 */
	public static function phone() {
		$fields = CheckoutFieldsSchema::getFieldsSettings();
		$was    = $fields;

		foreach ( array( 'billing_address', 'shipping_address' ) as $group ) {
			$fields[ $group ]['phone'] = array_merge(
				(array) ( $fields[ $group ]['phone'] ?? array() ),
				array(
					'required' => 'yes',
					'enabled'  => 'yes',
				)
			);
		}

		if ( $fields === $was || ! function_exists( 'fluent_cart_update_option' ) ) {
			return false;
		}

		// As FluentCart's checkout fields screen saves them (CheckoutFieldsController::saveFields()).
		fluent_cart_update_option( '_fc_checkout_fields', $fields );
		CheckoutFieldsSchema::resetFieldsCache();

		return true;
	}

	/**
	 * An amount in the shop's currency, as FluentCart prints it.
	 *
	 * @param string $amount Amount.
	 * @return string
	 */
	public static function price( $amount ) {
		return html_entity_decode( wp_strip_all_tags( (string) Helper::toDecimal( Helper::toCent( $amount ) ) ) );
	}

	/**
	 * The rates of the shop's Bulgarian VAT registration in FluentCart: class slug => rate, label.
	 *
	 * @return array
	 */
	private static function bg_rates() {
		return (array) ( ( (array) TaxManager::getInstance()->getEuVatRegistration( 'BG' ) )['rates'] ?? array() );
	}
}
