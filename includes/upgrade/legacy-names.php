<?php
/**
 * 0.21 option, meta, cron, session and cache names and their 16A names (generated from
 * docs/rewrite/16a-map.json by tests/upgrade/legacy-names-build.php; docs/rewrite/16a-scheme.md, "Legacy
 * name file"). Kept names are left out. The upgrade engine, the Bulgarisation import and WP-CLI read it.
 * Do not edit by hand.
 *
 * @package Nashenski_Commerce
 */

defined( 'ABSPATH' ) || exit;

return array(
	'settings' => array(
		'*/hide_payments'                          => array(
			'old'     => 'nashenski_settings_*_hide_payments',
			'area'    => 'checks',
			'key'     => '*_block_gateways',
			'pattern' => true,
		),
		'*/identifier'                             => array(
			'old'     => 'nashenski_settings_*_identifier',
			'area'    => 'nra',
			'key'     => 'provider_*',
			'pattern' => true,
		),
		'*/is_valid_profile'                       => array(
			'old'      => 'nashenski_settings_*_is_valid_profile',
			'option'   => 'nashenski_state_login_*',
			'autoload' => 'yes',
			'pattern'  => true,
		),
		'*/label_after_checkout'                   => array(
			'old'     => 'nashenski_settings_*_label_after_checkout',
			'area'    => 'courier_*',
			'key'     => 'auto_waybill',
			'pattern' => true,
		),
		'*/payment_type'                           => array(
			'old'     => 'nashenski_settings_*_payment_type',
			'area'    => 'nra',
			'key'     => 'payment_*',
			'pattern' => true,
		),
		'*/profile_data'                           => array(
			'old'      => 'nashenski_settings_*_profile_data',
			'option'   => 'nashenski_state_account_*',
			'autoload' => 'no',
			'pattern'  => true,
		),
		'*/profile_key'                            => array(
			'old'     => 'nashenski_settings_*_profile_key',
			'area'    => 'courier_*',
			'key'     => 'sender_profile',
			'pattern' => true,
		),
		'*/virtual_pos_number'                     => array(
			'old'     => 'nashenski_settings_*_virtual_pos_number',
			'area'    => 'nra',
			'key'     => 'pos_*',
			'pattern' => true,
		),
		'abandoned_carts/auto_coupon'              => array(
			'old'  => 'nashenski_settings_abandoned_carts_auto_coupon',
			'area' => 'carts',
			'key'  => 'coupon_auto',
		),
		'abandoned_carts/coupon'                   => array(
			'old'  => 'nashenski_settings_abandoned_carts_coupon',
			'area' => 'carts',
			'key'  => 'coupon_code',
		),
		'abandoned_carts/coupon_amount'            => array(
			'old'  => 'nashenski_settings_abandoned_carts_coupon_amount',
			'area' => 'carts',
			'key'  => 'coupon_amount',
		),
		'abandoned_carts/coupon_days'              => array(
			'old'  => 'nashenski_settings_abandoned_carts_coupon_days',
			'area' => 'carts',
			'key'  => 'coupon_valid_days',
		),
		'abandoned_carts/coupon_type'              => array(
			'old'  => 'nashenski_settings_abandoned_carts_coupon_type',
			'area' => 'carts',
			'key'  => 'coupon_type',
		),
		'abandoned_carts/hours'                    => array(
			'old'  => 'nashenski_settings_abandoned_carts_hours',
			'area' => 'carts',
			'key'  => 'remind_after_hours',
		),
		'abandoned_carts/retention_days'           => array(
			'old'  => 'nashenski_settings_abandoned_carts_retention_days',
			'area' => 'carts',
			'key'  => 'keep_days',
		),
		'apis/enable_*'                            => array(
			'old'     => 'nashenski_settings_apis_enable_*',
			'area'    => 'modules',
			'key'     => '*',
			'pattern' => true,
		),
		'apis/enable_abandoned_carts'              => array(
			'old'  => 'nashenski_settings_apis_enable_abandoned_carts',
			'area' => 'modules',
			'key'  => 'carts',
		),
		'apis/enable_boxnow'                       => array(
			'old'  => 'nashenski_settings_apis_enable_boxnow',
			'area' => 'modules',
			'key'  => 'boxnow',
		),
		'apis/enable_documents'                    => array(
			'old'  => 'nashenski_settings_apis_enable_documents',
			'area' => 'modules',
			'key'  => 'documents',
		),
		'apis/enable_econt'                        => array(
			'old'  => 'nashenski_settings_apis_enable_econt',
			'area' => 'modules',
			'key'  => 'econt',
		),
		'apis/enable_pigeon'                       => array(
			'old'  => 'nashenski_settings_apis_enable_pigeon',
			'area' => 'modules',
			'key'  => 'pigeon',
		),
		'apis/enable_quick_order'                  => array(
			'old'  => 'nashenski_settings_apis_enable_quick_order',
			'area' => 'modules',
			'key'  => 'quick_order',
		),
		'apis/enable_speedy'                       => array(
			'old'  => 'nashenski_settings_apis_enable_speedy',
			'area' => 'modules',
			'key'  => 'speedy',
		),
		'appearance/*'                             => array(
			'old'     => 'nashenski_settings_appearance_*',
			'area'    => 'checkout',
			'key'     => 'look_*',
			'pattern' => true,
		),
		'appearance/free_over_label'               => array(
			'old'  => 'nashenski_settings_appearance_free_over_label',
			'area' => 'checkout',
			'key'  => 'look_free_label',
		),
		'appearance/free_progress'                 => array(
			'old'  => 'nashenski_settings_appearance_free_progress',
			'area' => 'checkout',
			'key'  => 'look_free_bar',
		),
		'appearance/layout'                        => array(
			'old'  => 'nashenski_settings_appearance_layout',
			'area' => 'checkout',
			'key'  => 'look_layout',
		),
		'appearance/show_type'                     => array(
			'old'  => 'nashenski_settings_appearance_show_type',
			'area' => 'checkout',
			'key'  => 'look_delivery_kind',
		),
		'automation/*'                             => array(
			'old'     => 'nashenski_settings_automation_*',
			'area'    => 'shipping',
			'key'     => 'status_*',
			'pattern' => true,
		),
		'automation/delivered'                     => array(
			'old'  => 'nashenski_settings_automation_delivered',
			'area' => 'shipping',
			'key'  => 'status_delivered',
		),
		'automation/order_number'                  => array(
			'old'  => 'nashenski_settings_automation_order_number',
			'area' => 'shipping',
			'key'  => 'reference',
		),
		'automation/returned'                      => array(
			'old'  => 'nashenski_settings_automation_returned',
			'area' => 'shipping',
			'key'  => 'status_returned',
		),
		'boxnow/client_id'                         => array(
			'old'  => 'nashenski_settings_boxnow_client_id',
			'area' => 'courier_boxnow',
			'key'  => 'account_id',
		),
		'boxnow/client_secret'                     => array(
			'old'  => 'nashenski_settings_boxnow_client_secret',
			'area' => 'courier_boxnow',
			'key'  => 'account_secret',
		),
		'boxnow/env'                               => array(
			'old'  => 'nashenski_settings_boxnow_env',
			'area' => 'courier_boxnow',
			'key'  => 'mode',
		),
		'boxnow_price/box_size'                    => array(
			'old'  => 'nashenski_settings_boxnow_price_box_size',
			'area' => 'courier_boxnow',
			'key'  => 'default_box',
		),
		'boxnow_price/free_shipping_over'          => array(
			'old'  => 'nashenski_settings_boxnow_price_free_shipping_over',
			'area' => 'courier_boxnow',
			'key'  => 'free_over',
		),
		'boxnow_price/from_to_kg'                  => array(
			'old'  => 'nashenski_settings_boxnow_price_from_to_kg',
			'area' => 'courier_boxnow',
			'key'  => 'prices_by_kg',
		),
		'boxnow_price/from_to_kg_and_order_total'  => array(
			'old'  => 'nashenski_settings_boxnow_price_from_to_kg_and_order_total',
			'area' => 'courier_boxnow',
			'key'  => 'prices_by_kg_and_total',
		),
		'boxnow_price/from_to_order_total'         => array(
			'old'  => 'nashenski_settings_boxnow_price_from_to_order_total',
			'area' => 'courier_boxnow',
			'key'  => 'prices_by_total',
		),
		'boxnow_price/hide_over'                   => array(
			'old'  => 'nashenski_settings_boxnow_price_hide_over',
			'area' => 'courier_boxnow',
			'key'  => 'hide_over_total',
		),
		'boxnow_price/price_type'                  => array(
			'old'  => 'nashenski_settings_boxnow_price_price_type',
			'area' => 'courier_boxnow',
			'key'  => 'pricing',
		),
		'boxnow_send_from/allow_return'            => array(
			'old'  => 'nashenski_settings_boxnow_send_from_allow_return',
			'area' => 'courier_boxnow',
			'key'  => 'returns',
		),
		'boxnow_send_from/email'                   => array(
			'old'  => 'nashenski_settings_boxnow_send_from_email',
			'area' => 'courier_boxnow',
			'key'  => 'sender_email',
		),
		'boxnow_send_from/label_after_checkout'    => array(
			'old'  => 'nashenski_settings_boxnow_send_from_label_after_checkout',
			'area' => 'courier_boxnow',
			'key'  => 'auto_waybill',
		),
		'boxnow_send_from/location'                => array(
			'old'  => 'nashenski_settings_boxnow_send_from_location',
			'area' => 'courier_boxnow',
			'key'  => 'sender_locker',
		),
		'boxnow_send_from/name'                    => array(
			'old'  => 'nashenski_settings_boxnow_send_from_name',
			'area' => 'courier_boxnow',
			'key'  => 'sender_name',
		),
		'boxnow_send_from/phone'                   => array(
			'old'  => 'nashenski_settings_boxnow_send_from_phone',
			'area' => 'courier_boxnow',
			'key'  => 'sender_phone',
		),
		'checkout/countries'                       => array(
			'old'  => 'nashenski_settings_checkout_countries',
			'area' => 'checkout',
			'key'  => 'countries',
		),
		'checkout/courier_logos'                   => array(
			'old'  => 'nashenski_settings_checkout_courier_logos',
			'area' => 'checkout',
			'key'  => 'courier_logos',
		),
		'checkout/transliterate_names'             => array(
			'old'  => 'nashenski_settings_checkout_transliterate_names',
			'area' => 'checkout',
			'key'  => 'latin_names',
		),
		'checkout/transliteration'                 => array(
			'old'  => 'nashenski_settings_checkout_transliteration',
			'area' => 'checkout',
			'key'  => 'latin_addresses',
		),
		'company/fields'                           => array(
			'old'  => 'nashenski_settings_company_fields',
			'area' => 'checkout',
			'key'  => 'company_fields',
		),
		'company/invoice_numbering'                => array(
			'old'  => 'nashenski_settings_company_invoice_numbering',
			'area' => 'documents',
			'key'  => 'company_numbering',
		),
		'connectix/enable_tracking'                => array(
			'old'  => 'nashenski_settings_connectix_enable_tracking',
			'area' => 'checks',
			'key'  => 'connectix_share_waybills',
		),
		'connectix/env'                            => array(
			'old'  => 'nashenski_settings_connectix_env',
			'area' => 'checks',
			'key'  => 'connectix_mode',
		),
		'connectix/level_of_warning'               => array(
			'old'  => 'nashenski_settings_connectix_level_of_warning',
			'area' => 'checks',
			'key'  => 'connectix_warn_level',
		),
		'connectix/secret'                         => array(
			'old'  => 'nashenski_settings_connectix_secret',
			'area' => 'checks',
			'key'  => 'connectix_secret',
		),
		'connectix/token'                          => array(
			'old'  => 'nashenski_settings_connectix_token',
			'area' => 'checks',
			'key'  => 'connectix_token',
		),
		'econt/auto_size'                          => array(
			'old'  => 'nashenski_settings_econt_auto_size',
			'area' => 'courier_econt',
			'key'  => 'locker_size',
		),
		'econt/declared_value'                     => array(
			'old'  => 'nashenski_settings_econt_declared_value',
			'area' => 'courier_econt',
			'key'  => 'insure',
		),
		'econt/env'                                => array(
			'old'  => 'nashenski_settings_econt_env',
			'area' => 'courier_econt',
			'key'  => 'mode',
		),
		'econt/force_variations_in_desc'           => array(
			'old'  => 'nashenski_settings_econt_force_variations_in_desc',
			'area' => 'courier_econt',
			'key'  => 'variations_in_contents',
		),
		'econt/invoice_or_packing_list'            => array(
			'old'  => 'nashenski_settings_econt_invoice_or_packing_list',
			'area' => 'courier_econt',
			'key'  => 'paper_document',
		),
		'econt/is_valid_profile'                   => array(
			'old'      => 'nashenski_settings_econt_is_valid_profile',
			'option'   => 'nashenski_state_login_econt',
			'autoload' => 'yes',
		),
		'econt/label_after_checkout'               => array(
			'old'  => 'nashenski_settings_econt_label_after_checkout',
			'area' => 'courier_econt',
			'key'  => 'auto_waybill',
		),
		'econt/name'                               => array(
			'old'  => 'nashenski_settings_econt_name',
			'area' => 'courier_econt',
			'key'  => 'sender_name',
		),
		'econt/password'                           => array(
			'old'  => 'nashenski_settings_econt_password',
			'area' => 'courier_econt',
			'key'  => 'account_password',
		),
		'econt/pay_options'                        => array(
			'old'  => 'nashenski_settings_econt_pay_options',
			'area' => 'courier_econt',
			'key'  => 'cod_agreement',
		),
		'econt/phone'                              => array(
			'old'  => 'nashenski_settings_econt_phone',
			'area' => 'courier_econt',
			'key'  => 'sender_phone',
		),
		'econt/profile_data'                       => array(
			'old'      => 'nashenski_settings_econt_profile_data',
			'option'   => 'nashenski_state_account_econt',
			'autoload' => 'no',
		),
		'econt/profile_key'                        => array(
			'old'  => 'nashenski_settings_econt_profile_key',
			'area' => 'courier_econt',
			'key'  => 'sender_profile',
		),
		'econt/send_from'                          => array(
			'old'  => 'nashenski_settings_econt_send_from',
			'area' => 'courier_econt',
			'key'  => 'sender_kind',
		),
		'econt/sender_payment_type'                => array(
			'old'  => 'nashenski_settings_econt_sender_payment_type',
			'area' => 'courier_econt',
			'key'  => 'sender_pay_method',
		),
		'econt/user'                               => array(
			'old'  => 'nashenski_settings_econt_user',
			'area' => 'courier_econt',
			'key'  => 'account_user',
		),
		'econt_send_from/address'                  => array(
			'old'  => 'nashenski_settings_econt_send_from_address',
			'area' => 'courier_econt',
			'key'  => 'sender_address',
		),
		'econt_send_from/office'                   => array(
			'old'  => 'nashenski_settings_econt_send_from_office',
			'area' => 'courier_econt',
			'key'  => 'sender_office',
		),
		'econt_send_from/office_city'              => array(
			'old'  => 'nashenski_settings_econt_send_from_office_city',
			'area' => 'courier_econt',
			'key'  => 'sender_office_town',
		),
		'fields/*'                                 => array(
			'old'     => 'nashenski_settings_fields_*',
			'area'    => 'checkout',
			'key'     => 'field_*',
			'pattern' => true,
		),
		'fields/layout'                            => array(
			'old'  => 'nashenski_settings_fields_layout',
			'area' => 'checkout',
			'key'  => 'field_rows',
		),
		'fields_classic/*'                         => array(
			'old'     => 'nashenski_settings_fields_classic_*',
			'area'    => 'checkout',
			'key'     => 'classic_*',
			'pattern' => true,
		),
		'fields_classic/order_comments'            => array(
			'old'  => 'nashenski_settings_fields_classic_order_comments',
			'area' => 'checkout',
			'key'  => 'classic_order_comments',
		),
		'invoice/accountant_email'                 => array(
			'old'  => 'nashenski_settings_invoice_accountant_email',
			'area' => 'documents',
			'key'  => 'accountant_email',
		),
		'invoice/add_shipping'                     => array(
			'old'  => 'nashenski_settings_invoice_add_shipping',
			'area' => 'documents',
			'key'  => 'delivery_line',
		),
		'invoice/color'                            => array(
			'old'  => 'nashenski_settings_invoice_color',
			'area' => 'documents',
			'key'  => 'accent_legacy',
		),
		'invoice/delete_receipts_days'             => array(
			'old'  => 'nashenski_settings_invoice_delete_receipts_days',
			'area' => 'documents',
			'key'  => 'receipts_keep_days',
		),
		'invoice/digital_tax_classes'              => array(
			'old'  => 'nashenski_settings_invoice_digital_tax_classes',
			'area' => 'documents',
			'key'  => 'digital_tax_classes',
		),
		'invoice/due_days'                         => array(
			'old'  => 'nashenski_settings_invoice_due_days',
			'area' => 'documents',
			'key'  => 'due_days',
		),
		'invoice/enable_vies'                      => array(
			'old'  => 'nashenski_settings_invoice_enable_vies',
			'area' => 'documents',
			'key'  => 'vies_check',
		),
		'invoice/enabled'                          => array(
			'old'  => 'nashenski_settings_invoice_enabled',
			'area' => 'documents',
			'key'  => 'invoices',
		),
		'invoice/footer_text'                      => array(
			'old'  => 'nashenski_settings_invoice_footer_text',
			'area' => 'documents',
			'key'  => 'footer',
		),
		'invoice/identification_code'              => array(
			'old'  => 'nashenski_settings_invoice_identification_code',
			'area' => 'documents',
			'key'  => 'author_code',
		),
		'invoice/invoices'                         => array(
			'old'  => 'nashenski_settings_invoice_invoices',
			'area' => 'documents',
			'key'  => 'invoices_legacy',
		),
		'invoice/mode'                             => array(
			'old'  => 'nashenski_settings_invoice_mode',
			'area' => 'documents',
			'key'  => 'invoice_mode',
		),
		'invoice/monthly_nra_email'                => array(
			'old'  => 'nashenski_settings_invoice_monthly_nra_email',
			'area' => 'nra',
			'key'  => 'monthly_email',
		),
		'invoice/next_invoice_number'              => array(
			'old'      => 'nashenski_settings_invoice_next_invoice_number',
			'option'   => 'nashenski_counter_invoice',
			'autoload' => 'no',
		),
		'invoice/next_invoice_separate_number'     => array(
			'old'      => 'nashenski_settings_invoice_next_invoice_separate_number',
			'option'   => 'nashenski_counter_receipt',
			'autoload' => 'no',
		),
		'invoice/nra_n18'                          => array(
			'old'  => 'nashenski_settings_invoice_nra_n18',
			'area' => 'nra',
			'key'  => 'audit_file',
		),
		'invoice/prepared_by'                      => array(
			'old'  => 'nashenski_settings_invoice_prepared_by',
			'area' => 'documents',
			'key'  => 'author',
		),
		'invoice/remove_shipping'                  => array(
			'old'  => 'nashenski_settings_invoice_remove_shipping',
			'area' => 'documents',
			'key'  => 'delivery_line_removed',
		),
		'invoice/separate_copy_documents'          => array(
			'old'  => 'nashenski_settings_invoice_separate_copy_documents',
			'area' => 'documents',
			'key'  => 'copies',
		),
		'invoice/total_text'                       => array(
			'old'  => 'nashenski_settings_invoice_total_text',
			'area' => 'documents',
			'key'  => 'amount_words',
		),
		'invoice/trigger'                          => array(
			'old'  => 'nashenski_settings_invoice_trigger',
			'area' => 'documents',
			'key'  => 'issue_on',
		),
		'nap/address'                              => array(
			'old'  => 'nashenski_settings_nap_address',
			'area' => 'store',
			'key'  => 'address',
		),
		'nap/city'                                 => array(
			'old'  => 'nashenski_settings_nap_city',
			'area' => 'store',
			'key'  => 'town',
		),
		'nap/company_name'                         => array(
			'old'  => 'nashenski_settings_nap_company_name',
			'area' => 'store',
			'key'  => 'company_name',
		),
		'nap/dds_number'                           => array(
			'old'  => 'nashenski_settings_nap_dds_number',
			'area' => 'store',
			'key'  => 'vat_number',
		),
		'nap/dds_number_required'                  => array(
			'old'  => 'nashenski_settings_nap_dds_number_required',
			'area' => 'store',
			'key'  => 'vat_number_required',
		),
		'nap/domain'                               => array(
			'old'  => 'nashenski_settings_nap_domain',
			'area' => 'store',
			'key'  => 'domain',
		),
		'nap/eik'                                  => array(
			'old'  => 'nashenski_settings_nap_eik',
			'area' => 'store',
			'key'  => 'company_id',
		),
		'nap/email'                                => array(
			'old'  => 'nashenski_settings_nap_email',
			'area' => 'store',
			'key'  => 'email',
		),
		'nap/mol'                                  => array(
			'old'  => 'nashenski_settings_nap_mol',
			'area' => 'store',
			'key'  => 'manager',
		),
		'nap/nap_number'                           => array(
			'old'  => 'nashenski_settings_nap_nap_number',
			'area' => 'store',
			'key'  => 'nra_shop_number',
		),
		'nap/phone_number'                         => array(
			'old'  => 'nashenski_settings_nap_phone_number',
			'area' => 'store',
			'key'  => 'phone',
		),
		'nap/vat_113_9'                            => array(
			'old'  => 'nashenski_settings_nap_vat_113_9',
			'area' => 'store',
			'key'  => 'vat_exempt_113_9',
		),
		'nekorekten/api_key'                       => array(
			'old'  => 'nashenski_settings_nekorekten_api_key',
			'area' => 'checks',
			'key'  => 'nekorekten_key',
		),
		'nekorekten/hide_payments'                 => array(
			'old'  => 'nashenski_settings_nekorekten_hide_payments',
			'area' => 'checks',
			'key'  => 'nekorekten_block_gateways',
		),
		'nekorekten/level_of_warning'              => array(
			'old'  => 'nashenski_settings_nekorekten_level_of_warning',
			'area' => 'checks',
			'key'  => 'nekorekten_warn_level',
		),
		'nepostop/api_key'                         => array(
			'old'  => 'nashenski_settings_nepostop_api_key',
			'area' => 'checks',
			'key'  => 'nepostop_key',
		),
		'nepostop/hide_payments'                   => array(
			'old'  => 'nashenski_settings_nepostop_hide_payments',
			'area' => 'checks',
			'key'  => 'nepostop_block_gateways',
		),
		'nepostop/level_of_warning'                => array(
			'old'  => 'nashenski_settings_nepostop_level_of_warning',
			'area' => 'checks',
			'key'  => 'nepostop_warn_level',
		),
		'nepostop/upload_labels'                   => array(
			'old'  => 'nashenski_settings_nepostop_upload_labels',
			'area' => 'checks',
			'key'  => 'nepostop_share_waybills',
		),
		'pdf/*'                                    => array(
			'old'     => 'nashenski_settings_pdf_*',
			'area'    => 'documents',
			'key'     => 'pdf_*',
			'pattern' => true,
		),
		'pdf/accent_color'                         => array(
			'old'  => 'nashenski_settings_pdf_accent_color',
			'area' => 'documents',
			'key'  => 'pdf_accent_color',
		),
		'pdf/date_format'                          => array(
			'old'  => 'nashenski_settings_pdf_date_format',
			'area' => 'documents',
			'key'  => 'pdf_date_format',
		),
		'pdf/density'                              => array(
			'old'  => 'nashenski_settings_pdf_density',
			'area' => 'documents',
			'key'  => 'pdf_density',
		),
		'pdf/follow_tokenforge'                    => array(
			'old'  => 'nashenski_settings_pdf_follow_tokenforge',
			'area' => 'documents',
			'key'  => 'pdf_follow_tokenforge',
		),
		'pdf/font'                                 => array(
			'old'  => 'nashenski_settings_pdf_font',
			'area' => 'documents',
			'key'  => 'pdf_font',
		),
		'pdf/font_size'                            => array(
			'old'  => 'nashenski_settings_pdf_font_size',
			'area' => 'documents',
			'key'  => 'pdf_font_size',
		),
		'pdf/logo'                                 => array(
			'old'  => 'nashenski_settings_pdf_logo',
			'area' => 'documents',
			'key'  => 'pdf_logo',
		),
		'pdf/logo_size'                            => array(
			'old'  => 'nashenski_settings_pdf_logo_size',
			'area' => 'documents',
			'key'  => 'pdf_logo_size',
		),
		'pdf/paper'                                => array(
			'old'  => 'nashenski_settings_pdf_paper',
			'area' => 'documents',
			'key'  => 'pdf_paper',
		),
		'pdf/show_contacts'                        => array(
			'old'  => 'nashenski_settings_pdf_show_contacts',
			'area' => 'documents',
			'key'  => 'pdf_contacts',
		),
		'pdf/show_received'                        => array(
			'old'  => 'nashenski_settings_pdf_show_received',
			'area' => 'documents',
			'key'  => 'pdf_received_by',
		),
		'pdf/show_site_details'                    => array(
			'old'  => 'nashenski_settings_pdf_show_site_details',
			'area' => 'documents',
			'key'  => 'pdf_site_details',
		),
		'pdf/table_color'                          => array(
			'old'  => 'nashenski_settings_pdf_table_color',
			'area' => 'documents',
			'key'  => 'pdf_table_color',
		),
		'pdf/text_color'                           => array(
			'old'  => 'nashenski_settings_pdf_text_color',
			'area' => 'documents',
			'key'  => 'pdf_text_color',
		),
		'pdf/title_color'                          => array(
			'old'  => 'nashenski_settings_pdf_title_color',
			'area' => 'documents',
			'key'  => 'pdf_title_color',
		),
		'pigeon/api_key'                           => array(
			'old'  => 'nashenski_settings_pigeon_api_key',
			'area' => 'courier_pigeon',
			'key'  => 'account_key',
		),
		'pigeon/api_secret'                        => array(
			'old'  => 'nashenski_settings_pigeon_api_secret',
			'area' => 'courier_pigeon',
			'key'  => 'account_secret',
		),
		'pigeon/auto_size'                         => array(
			'old'  => 'nashenski_settings_pigeon_auto_size',
			'area' => 'courier_pigeon',
			'key'  => 'locker_size',
		),
		'pigeon/env'                               => array(
			'old'  => 'nashenski_settings_pigeon_env',
			'area' => 'courier_pigeon',
			'key'  => 'mode',
		),
		'pigeon/force_variations_in_desc'          => array(
			'old'  => 'nashenski_settings_pigeon_force_variations_in_desc',
			'area' => 'courier_pigeon',
			'key'  => 'variations_in_contents',
		),
		'pigeon/is_valid_access'                   => array(
			'old'      => 'nashenski_settings_pigeon_is_valid_access',
			'option'   => 'nashenski_state_login_pigeon',
			'autoload' => 'yes',
		),
		'pigeon/label_after_checkout'              => array(
			'old'  => 'nashenski_settings_pigeon_label_after_checkout',
			'area' => 'courier_pigeon',
			'key'  => 'auto_waybill',
		),
		'pigeon/send_from'                         => array(
			'old'  => 'nashenski_settings_pigeon_send_from',
			'area' => 'courier_pigeon',
			'key'  => 'sender_kind',
		),
		'pigeon_send_from/address'                 => array(
			'old'  => 'nashenski_settings_pigeon_send_from_address',
			'area' => 'courier_pigeon',
			'key'  => 'sender_address',
		),
		'pigeon_send_from/city'                    => array(
			'old'  => 'nashenski_settings_pigeon_send_from_city',
			'area' => 'courier_pigeon',
			'key'  => 'sender_town',
		),
		'pigeon_send_from/office'                  => array(
			'old'  => 'nashenski_settings_pigeon_send_from_office',
			'area' => 'courier_pigeon',
			'key'  => 'sender_office',
		),
		'pigeon_services/*'                        => array(
			'old'     => 'nashenski_settings_pigeon_services_*',
			'area'    => 'courier_pigeon',
			'key'     => 'service_*',
			'pattern' => true,
		),
		'pigeon_services/cod_card_fee'             => array(
			'old'  => 'nashenski_settings_pigeon_services_cod_card_fee',
			'area' => 'courier_pigeon',
			'key'  => 'service_cod_card_fee',
		),
		'pigeon_services/declared_value'           => array(
			'old'  => 'nashenski_settings_pigeon_services_declared_value',
			'area' => 'courier_pigeon',
			'key'  => 'service_insure',
		),
		'pigeon_services/id_verification_and_document_signature' => array(
			'old'  => 'nashenski_settings_pigeon_services_id_verification_and_document_signature',
			'area' => 'courier_pigeon',
			'key'  => 'service_id_check',
		),
		'pigeon_services/paper_return_receipt'     => array(
			'old'  => 'nashenski_settings_pigeon_services_paper_return_receipt',
			'area' => 'courier_pigeon',
			'key'  => 'service_paper_receipt',
		),
		'pigeon_services/pay_with_pos'             => array(
			'old'  => 'nashenski_settings_pigeon_services_pay_with_pos',
			'area' => 'courier_pigeon',
			'key'  => 'service_pos_payment',
		),
		'pigeon_services/return_receipt'           => array(
			'old'  => 'nashenski_settings_pigeon_services_return_receipt',
			'area' => 'courier_pigeon',
			'key'  => 'service_receipt',
		),
		'pigeon_services/service_return_documents' => array(
			'old'  => 'nashenski_settings_pigeon_services_service_return_documents',
			'area' => 'courier_pigeon',
			'key'  => 'service_return_papers',
		),
		'prices/*'                                 => array(
			'old'      => 'nashenski_settings_prices_*',
			'option'   => 'nashenski_price_list_*',
			'autoload' => 'no',
			'pattern'  => true,
		),
		'quick_order/appearance'                   => array(
			'old'  => 'nashenski_settings_quick_order_appearance',
			'area' => 'quick_order',
			'key'  => 'look',
		),
		'quick_order/confirm_to_shopper'           => array(
			'old'  => 'nashenski_settings_quick_order_confirm_to_shopper',
			'area' => 'quick_order',
			'key'  => 'confirm_email',
		),
		'quick_order/field_*'                      => array(
			'old'     => 'nashenski_settings_quick_order_field_*',
			'area'    => 'quick_order',
			'key'     => 'field_*',
			'pattern' => true,
		),
		'quick_order/field_address'                => array(
			'old'  => 'nashenski_settings_quick_order_field_address',
			'area' => 'quick_order',
			'key'  => 'field_address',
		),
		'quick_order/field_message'                => array(
			'old'  => 'nashenski_settings_quick_order_field_message',
			'area' => 'quick_order',
			'key'  => 'field_message',
		),
		'quick_order/field_town'                   => array(
			'old'  => 'nashenski_settings_quick_order_field_town',
			'area' => 'quick_order',
			'key'  => 'field_town',
		),
		'quick_order/phone_country'                => array(
			'old'  => 'nashenski_settings_quick_order_phone_country',
			'area' => 'quick_order',
			'key'  => 'phone_country',
		),
		'quick_order/phone_format'                 => array(
			'old'  => 'nashenski_settings_quick_order_phone_format',
			'area' => 'quick_order',
			'key'  => 'phone_format',
		),
		'quick_order/placement'                    => array(
			'old'  => 'nashenski_settings_quick_order_placement',
			'area' => 'quick_order',
			'key'  => 'place',
		),
		'quick_order/template'                     => array(
			'old'  => 'nashenski_settings_quick_order_template',
			'area' => 'quick_order',
			'key'  => 'form_template',
		),
		'reports/check_on_checkout'                => array(
			'old'  => 'nashenski_settings_reports_check_on_checkout',
			'area' => 'checks',
			'key'  => 'at_checkout',
		),
		'reports/column'                           => array(
			'old'  => 'nashenski_settings_reports_column',
			'area' => 'checks',
			'key'  => 'orders_column',
		),
		'reports/enable_*'                         => array(
			'old'     => 'nashenski_settings_reports_enable_*',
			'area'    => 'checks',
			'key'     => '*',
			'pattern' => true,
		),
		'reports/enable_connectix'                 => array(
			'old'  => 'nashenski_settings_reports_enable_connectix',
			'area' => 'checks',
			'key'  => 'connectix',
		),
		'reports/enable_nekorekten'                => array(
			'old'  => 'nashenski_settings_reports_enable_nekorekten',
			'area' => 'checks',
			'key'  => 'nekorekten',
		),
		'reports/enable_nepostop'                  => array(
			'old'  => 'nashenski_settings_reports_enable_nepostop',
			'area' => 'checks',
			'key'  => 'nepostop',
		),
		'shippings/*_is_courier'                   => array(
			'old'     => 'nashenski_settings_shippings_*_is_courier',
			'area'    => 'shipping',
			'key'     => 'courier_service_*',
			'pattern' => true,
		),
		'shop/return_method'                       => array(
			'old'  => 'nashenski_settings_shop_return_method',
			'area' => 'nra',
			'key'  => 'refund_method',
		),
		'shop/vat_group'                           => array(
			'old'  => 'nashenski_settings_shop_vat_group',
			'area' => 'nra',
			'key'  => 'vat_group',
		),
		'speedy/administrative_fee'                => array(
			'old'  => 'nashenski_settings_speedy_administrative_fee',
			'area' => 'courier_speedy',
			'key'  => 'admin_fee',
		),
		'speedy/auto_size'                         => array(
			'old'  => 'nashenski_settings_speedy_auto_size',
			'area' => 'courier_speedy',
			'key'  => 'locker_size',
		),
		'speedy/clients'                           => array(
			'old'      => 'nashenski_settings_speedy_clients',
			'option'   => 'nashenski_state_senders_speedy',
			'autoload' => 'no',
		),
		'speedy/declared_value'                    => array(
			'old'  => 'nashenski_settings_speedy_declared_value',
			'area' => 'courier_speedy',
			'key'  => 'insure',
		),
		'speedy/force_variations_in_desc'          => array(
			'old'  => 'nashenski_settings_speedy_force_variations_in_desc',
			'area' => 'courier_speedy',
			'key'  => 'variations_in_contents',
		),
		'speedy/is_valid_profile'                  => array(
			'old'      => 'nashenski_settings_speedy_is_valid_profile',
			'option'   => 'nashenski_state_login_speedy',
			'autoload' => 'yes',
		),
		'speedy/kb'                                => array(
			'old'  => 'nashenski_settings_speedy_kb',
			'area' => 'courier_speedy',
			'key'  => 'cod_cash_receipt',
		),
		'speedy/label_after_checkout'              => array(
			'old'  => 'nashenski_settings_speedy_label_after_checkout',
			'area' => 'courier_speedy',
			'key'  => 'auto_waybill',
		),
		'speedy/name'                              => array(
			'old'  => 'nashenski_settings_speedy_name',
			'area' => 'courier_speedy',
			'key'  => 'sender_name',
		),
		'speedy/password'                          => array(
			'old'  => 'nashenski_settings_speedy_password',
			'area' => 'courier_speedy',
			'key'  => 'account_password',
		),
		'speedy/phone'                             => array(
			'old'  => 'nashenski_settings_speedy_phone',
			'area' => 'courier_speedy',
			'key'  => 'sender_phone',
		),
		'speedy/ppp'                               => array(
			'old'  => 'nashenski_settings_speedy_ppp',
			'area' => 'courier_speedy',
			'key'  => 'cod_postal_transfer',
		),
		'speedy/profile_data'                      => array(
			'old'      => 'nashenski_settings_speedy_profile_data',
			'option'   => 'nashenski_state_account_speedy',
			'autoload' => 'no',
		),
		'speedy/profile_key'                       => array(
			'old'  => 'nashenski_settings_speedy_profile_key',
			'area' => 'courier_speedy',
			'key'  => 'sender_profile',
		),
		'speedy/send_from'                         => array(
			'old'  => 'nashenski_settings_speedy_send_from',
			'area' => 'courier_speedy',
			'key'  => 'sender_kind',
		),
		'speedy/user'                              => array(
			'old'  => 'nashenski_settings_speedy_user',
			'area' => 'courier_speedy',
			'key'  => 'account_user',
		),
		'speedy_send_from/city'                    => array(
			'old'  => 'nashenski_settings_speedy_send_from_city',
			'area' => 'courier_speedy',
			'key'  => 'sender_town',
		),
		'speedy_send_from/office'                  => array(
			'old'  => 'nashenski_settings_speedy_send_from_office',
			'area' => 'courier_speedy',
			'key'  => 'sender_office',
		),
		'withdrawal/days'                          => array(
			'old'  => 'nashenski_settings_withdrawal_days',
			'area' => 'checkout',
			'key'  => 'withdrawal_days',
		),
		'withdrawal/placement'                     => array(
			'old'  => 'nashenski_settings_withdrawal_placement',
			'area' => 'checkout',
			'key'  => 'withdrawal_place',
		),
	),
	'options'  => array(
		'nashenski_boxnow_message_dismiss'         => array(
			'new'      => 'nashenski_state_notice_boxnow',
			'autoload' => 'yes',
		),
		'nashenski_pigeon_express_message_dismiss' => array(
			'new'      => 'nashenski_state_notice_pigeon',
			'autoload' => 'yes',
		),
		'woocommerce_nashenski_accountant_documents_settings' => array(
			'new'      => 'woocommerce_nashenski_documents_for_accountant_settings',
			'autoload' => 'yes',
		),
		'woocommerce_nashenski_econt_*_settings'   => array(
			'inner' => array(
				'delivery_type'      => 'delivery',
				'test'               => 'parcel_check',
				'sms'                => 'sms_notice',
				'free_shipping_over' => 'free_over',
				'fixed_price'        => 'flat_price',
			),
		),
		'woocommerce_nashenski_speedy_*_settings'  => array(
			'inner' => array(
				'delivery_type'      => 'delivery',
				'test'               => 'parcel_check',
				'sms'                => 'sms_notice',
				'free_shipping_over' => 'free_over',
				'fixed_price'        => 'flat_price',
			),
		),
		'woocommerce_nashenski_boxnow_*_settings'  => array(
			'inner' => array(
				'delivery_type'      => 'delivery',
				'test'               => 'parcel_check',
				'sms'                => 'sms_notice',
				'free_shipping_over' => 'free_over',
				'fixed_price'        => 'flat_price',
			),
		),
		'woocommerce_nashenski_pigeon_*_settings'  => array(
			'inner' => array(
				'delivery_type'      => 'delivery',
				'test'               => 'parcel_check',
				'sms'                => 'sms_notice',
				'free_shipping_over' => 'free_over',
				'fixed_price'        => 'flat_price',
			),
		),
	),
	'meta'     => array(
		'nashenski_order_number'                      => array(
			'new'   => '_nashenski_receipt_number',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 1,
		),
		'nashenski_order_invoice_number'              => array(
			'new'   => '_nashenski_invoice_number',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 1,
		),
		'nashenski_refunded_order_number'             => array(
			'new'   => '_nashenski_refund_number',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 1,
		),
		'nashenski_order_document'                    => array(
			'new'   => '_nashenski_receipt_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_order_document_en'                 => array(
			'new'   => '_nashenski_receipt_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_invoice_document'                  => array(
			'new'   => '_nashenski_invoice_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_proform_document'                  => array(
			'new'   => '_nashenski_proforma_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_refunded_order_document'           => array(
			'new'   => '_nashenski_refund_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_refunded_invoice_document'         => array(
			'new'   => '_nashenski_credit_note_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_invoice_document_date'             => array(
			'new'   => '_nashenski_invoice_date',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_credit_notice_document_date'       => array(
			'new'   => '_nashenski_credit_note_date',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_invoice_copy_document'             => array(
			'new'   => '_nashenski_invoice_copy_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_refunded_invoice_copy_document'    => array(
			'new'   => '_nashenski_credit_note_copy_file',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_boxnow_other_labels'               => array(
			'new'   => '_nashenski_extra_waybills_boxnow',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski--box-now-items'                    => array(
			'new'   => '_nashenski_parcels_boxnow',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_payment_method'                    => array(
			'new'   => '_nashenski_nra_payment',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_econt_label'                       => array(
			'new'   => '_nashenski_waybill_econt',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_econt_cookie_data'                 => array(
			'new'   => '_nashenski_pickup_econt',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_econt_shipment_status'             => array(
			'new'   => '_nashenski_tracking_econt',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_speedy_label'                      => array(
			'new'   => '_nashenski_waybill_speedy',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_speedy_cookie_data'                => array(
			'new'   => '_nashenski_pickup_speedy',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_speedy_shipment_status'            => array(
			'new'   => '_nashenski_tracking_speedy',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_speedy_operations'                 => array(
			'new'   => '_nashenski_tracking_log_speedy',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_boxnow_label'                      => array(
			'new'   => '_nashenski_waybill_boxnow',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_boxnow_cookie_data'                => array(
			'new'   => '_nashenski_pickup_boxnow',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_boxnow_shipment_status'            => array(
			'new'   => '_nashenski_tracking_boxnow',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_boxnow_operations'                 => array(
			'new'   => '_nashenski_tracking_log_boxnow',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_pigeon_label'                      => array(
			'new'   => '_nashenski_waybill_pigeon',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_pigeon_cookie_data'                => array(
			'new'   => '_nashenski_pickup_pigeon',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_pigeon_shipment_status'            => array(
			'new'   => '_nashenski_tracking_pigeon',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_pigeon_operations'                 => array(
			'new'   => '_nashenski_tracking_log_pigeon',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order' ),
			'order' => 3,
		),
		'nashenski_*_label'                           => array(
			'new'     => '_nashenski_waybill_*',
			'scope'   => array( 'order' ),
			'order'   => 3,
			'pattern' => true,
		),
		'nashenski_*_cookie_data'                     => array(
			'new'     => '_nashenski_pickup_*',
			'scope'   => array( 'order' ),
			'order'   => 3,
			'pattern' => true,
		),
		'cookie_data'                                 => array(
			'new'          => '_nashenski_pickup',
			'scope'        => array( 'item' ),
			'item_type'    => 'shipping',
			'order'        => 3,
			'only_methods' => array( 'nashenski_econt', 'nashenski_speedy', 'nashenski_boxnow', 'nashenski_pigeon' ),
		),
		'delivery_type'                               => array(
			'new'          => '_nashenski_delivery',
			'scope'        => array( 'item' ),
			'item_type'    => 'shipping',
			'order'        => 3,
			'only_methods' => array( 'nashenski_econt', 'nashenski_speedy', 'nashenski_boxnow', 'nashenski_pigeon' ),
		),
		'_billing_to_company'                         => array(
			'new'      => '_billing_nashenski_is_company',
			'scope'    => array( 'order', 'user' ),
			'types'    => array( 'shop_order' ),
			'order'    => 3,
			'user_old' => 'billing_to_company',
			'user_new' => 'billing_nashenski_is_company',
		),
		'_billing_company_eik'                        => array(
			'new'      => '_billing_nashenski_company_id',
			'scope'    => array( 'order', 'user' ),
			'types'    => array( 'shop_order' ),
			'order'    => 3,
			'user_old' => 'billing_company_eik',
			'user_new' => 'billing_nashenski_company_id',
		),
		'_billing_company_mol'                        => array(
			'new'      => '_billing_nashenski_manager',
			'scope'    => array( 'order', 'user' ),
			'types'    => array( 'shop_order' ),
			'order'    => 3,
			'user_old' => 'billing_company_mol',
			'user_new' => 'billing_nashenski_manager',
		),
		'_billing_company_address'                    => array(
			'new'      => '_billing_nashenski_company_address',
			'scope'    => array( 'order', 'user' ),
			'types'    => array( 'shop_order' ),
			'order'    => 3,
			'user_old' => 'billing_company_address',
			'user_new' => 'billing_nashenski_company_address',
		),
		'_billing_company_settlement'                 => array(
			'new'      => '_billing_nashenski_company_town',
			'scope'    => array( 'order', 'user' ),
			'types'    => array( 'shop_order' ),
			'order'    => 3,
			'user_old' => 'billing_company_settlement',
			'user_new' => 'billing_nashenski_company_town',
		),
		'nashenski_reports-connectix_phone_*'         => array(
			'new'     => '_nashenski_check_connectix_*',
			'scope'   => array( 'order' ),
			'order'   => 4,
			'pattern' => true,
		),
		'nashenski_reports-nekorekten_phone_*'        => array(
			'new'     => '_nashenski_check_nekorekten_*',
			'scope'   => array( 'order' ),
			'order'   => 4,
			'pattern' => true,
		),
		'nashenski_reports-nepostop_phone_*'          => array(
			'new'     => '_nashenski_check_nepostop_*',
			'scope'   => array( 'order' ),
			'order'   => 4,
			'pattern' => true,
		),
		'nashenski_invoice_document_en'               => array(
			'new'   => '_nashenski_invoice_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_invoice_copy_document_en'          => array(
			'new'   => '_nashenski_invoice_copy_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_proform_document_en'               => array(
			'new'   => '_nashenski_proforma_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_refunded_order_document_en'        => array(
			'new'   => '_nashenski_refund_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_refunded_invoice_document_en'      => array(
			'new'   => '_nashenski_credit_note_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
		'nashenski_refunded_invoice_copy_document_en' => array(
			'new'   => '_nashenski_credit_note_copy_file_en',
			'scope' => array( 'order' ),
			'types' => array( 'shop_order', 'shop_order_refund' ),
			'order' => 2,
		),
	),
	'cron'     => array(
		'nashenski/econt/clear_cache_folder'  => array(
			'new'        => 'nashenski_job_places_cache',
			'args'       => array( 'econt' ),
			'recurrence' => 'weekly',
			'runner'     => 'wp-cron',
		),
		'nashenski/speedy/clear_cache_folder' => array(
			'new'        => 'nashenski_job_places_cache',
			'args'       => array( 'speedy' ),
			'recurrence' => 'weekly',
			'runner'     => 'wp-cron',
		),
		'nashenski/boxnow/clear_cache_folder' => array(
			'new'        => 'nashenski_job_places_cache',
			'args'       => array( 'boxnow' ),
			'recurrence' => 'weekly',
			'runner'     => 'wp-cron',
		),
		'nashenski/pigeon/clear_cache_folder' => array(
			'new'        => 'nashenski_job_places_cache',
			'args'       => array( 'pigeon' ),
			'recurrence' => 'weekly',
			'runner'     => 'wp-cron',
		),
		'nashenski/cvc/clear_cache_folder'    => array(
			'new' => null,
		),
		'nashenski/prices/check'              => array(
			'new'        => 'nashenski_job_prices_check',
			'args'       => array(),
			'recurrence' => 'weekly',
			'runner'     => 'wp-cron',
		),
		'nashenski/upgrade/remove_shipping'   => array(
			'new'        => 'nashenski_job_delivery_line_removal',
			'args'       => array(),
			'recurrence' => 'once',
			'runner'     => 'wp-cron',
		),
		'nashenski/abandoned_carts/send'      => array(
			'new'        => 'nashenski_job_carts_remind',
			'args'       => array(),
			'recurrence' => '15 minutes',
			'runner'     => 'action-scheduler',
			'group'      => 'nashenski',
		),
		'nashenski/abandoned_carts/clean'     => array(
			'new'        => 'nashenski_job_carts_clean',
			'args'       => array(),
			'recurrence' => 'daily',
			'runner'     => 'action-scheduler',
			'group'      => 'nashenski',
		),
		'nashenski/shipments/check'           => array(
			'new'        => 'nashenski_job_tracking_check',
			'args'       => array(),
			'recurrence' => 'hourly',
			'runner'     => 'action-scheduler',
			'group'      => 'nashenski',
		),
		'nashenski/documents/migrate'         => array(
			'new'        => 'nashenski_job_documents_move',
			'args'       => array(),
			'recurrence' => 'async',
			'runner'     => 'action-scheduler',
			'group'      => 'nashenski',
		),
		'nashenski/nra/monthly'               => array(
			'new'        => 'nashenski_job_nra_monthly',
			'args'       => array(),
			'recurrence' => 'monthly',
			'runner'     => 'action-scheduler',
			'group'      => 'nashenski',
		),
	),
	'session'  => array(
		'nashenski-econt-label'     => array(
			'new' => 'nashenski_waybill_draft_econt',
		),
		'nashenski-speedy-label'    => array(
			'new' => 'nashenski_waybill_draft_speedy',
		),
		'nashenski-boxnow-label'    => array(
			'new' => 'nashenski_waybill_draft_boxnow',
		),
		'nashenski-pigeon-label'    => array(
			'new' => 'nashenski_waybill_draft_pigeon',
		),
		'nashenski_reports_found'   => array(
			'new' => 'nashenski_checks_result',
		),
		'nashenski--econt-address'  => array(
			'new'   => 'nashenski_pickup_econt',
			'store' => 'cookie',
		),
		'nashenski--speedy-address' => array(
			'new'   => 'nashenski_pickup_speedy',
			'store' => 'cookie',
		),
		'nashenski--boxnow-apm'     => array(
			'new'   => 'nashenski_pickup_boxnow',
			'store' => 'cookie',
		),
		'nashenski--pigeon-address' => array(
			'new'   => 'nashenski_pickup_pigeon',
			'store' => 'cookie',
		),
	),
	'cache'    => array(
		'uploads/nashenski-cache' => array(
			'new' => 'uploads/nashenski-data',
		),
		'boxnow-origins.json'     => array(
			'new' => 'origin-list.json',
		),
		'cities-*-region-*.json'  => array(
			'new' => 'towns-*-region-*.json',
		),
		'cities-*.csv*'           => array(
			'new' => 'towns-*.csv*',
		),
		'cities-*.json'           => array(
			'new' => 'towns-*.json',
		),
		'cities-100.csv'          => array(
			'new' => 'towns-100.csv',
		),
		'cities-300.csv'          => array(
			'new' => 'towns-300.csv',
		),
		'cities-642.csv'          => array(
			'new' => 'towns-642.csv',
		),
		'cities-BG.json'          => array(
			'new' => 'towns-BG.json',
		),
		'countries.csv'           => array(
			'new' => 'country-list.csv',
		),
		'countries.json'          => array(
			'new' => 'country-list.json',
		),
		'destinations-*-*.json'   => array(
			'new' => 'lockers-*-*.json',
		),
		'offices-*.json'          => array(
			'new' => 'office-list-*.json',
		),
		'quarters-*-*.json'       => array(
			'new' => 'quarter-list-*-*.json',
		),
		'quarters-*.json'         => array(
			'new' => 'quarter-list-*.json',
		),
		'streets-*-*.json'        => array(
			'new' => 'street-list-*-*.json',
		),
		'streets-*.json'          => array(
			'new' => 'street-list-*.json',
		),
		'boxnow/'                 => array(
			'new' => 'places-boxnow/',
		),
		'econt/'                  => array(
			'new' => 'places-econt/',
		),
		'fonts/'                  => array(
			'new' => 'pdf-fonts/',
		),
		'logo/'                   => array(
			'new' => 'pdf-logo/',
		),
		'pigeon/'                 => array(
			'new' => 'places-pigeon/',
		),
		'speedy/'                 => array(
			'new' => 'places-speedy/',
		),
	),
);
