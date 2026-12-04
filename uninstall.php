<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes scheduled jobs, the abandoned carts table (customer emails and phones), transients, the courier cache,
 * the courier account data the plugin downloads again after a login, and the options that only remember the
 * state of a screen, on every site of a network.
 *
 * What stays, because invoices and store data are legal records:
 * - the settings: one option per area (nashenski_store, nashenski_documents, nashenski_nra, nashenski_checkout,
 *   nashenski_checks, nashenski_carts, nashenski_coupons, nashenski_modules, nashenski_quick_order,
 *   nashenski_shipping, nashenski_courier_econt, nashenski_courier_speedy, nashenski_courier_boxnow,
 *   nashenski_courier_pigeon), the shop's own price lists nashenski_price_list_*, the 0.21 names
 *   nashenski_settings_*, the shipping method settings WooCommerce keeps and nashenski_export_templates.
 *   Their secrets go: courier logins and passwords, API keys and tokens, the CompanyBook key;
 * - order data and the document files, with nashenski_documents_dir, the name of their folder;
 * - document numbering: nashenski_counter_invoice, nashenski_counter_receipt, nashenski_n18_state and
 *   nashenski_bulcom_state, so no number repeats;
 * - nashenski_version and the flags of what was already migrated or imported from another plugin
 *   (nashenski_documents_migration*, nashenski_migrated_from_woo_bg, nashenski_imported_sources,
 *   nashenski_imported_checkout_fields), so a reinstall does not migrate or import twice;
 * - nashenski_schema, so a reinstall knows the data has its 16A names.
 *
 * The 0.21 names of the data go where their 16A copy exists (one whose copy is missing is still the only
 * one, so it stays), with the old jobs and the state of the data update. Bulgarisation's rows stay.
 *
 * This file uses only WordPress and $wpdb: the plugin's code may not load when it is deleted.
 *
 * @package Nashenski_Commerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// A second copy of the plugin is still active (the "installed twice" notice): it keeps using all of this.
// On a network every site's own list counts: a copy active on one subsite only still uses its data.
$nashenski_lists = array( (array) get_option( 'active_plugins', array() ) );
if ( is_multisite() ) {
	$nashenski_lists[] = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $nashenski_site_id ) {
		$nashenski_lists[] = (array) get_blog_option( $nashenski_site_id, 'active_plugins', array() );
	}
}
foreach ( array_merge( ...$nashenski_lists ) as $nashenski_active ) {
	if ( 'nashenski-commerce.php' === basename( (string) $nashenski_active ) ) {
		return;
	}
}

global $wpdb;

// The 0.21 names (generated from docs/rewrite/16a-map.json by tests/upgrade/legacy-names-build.php; do not edit by hand).
$nashenski_old_names = array(
	'settings' => array(
		'nashenski_settings_abandoned_carts_auto_coupon'   => 'nashenski_carts[coupon_auto]',
		'nashenski_settings_abandoned_carts_coupon'        => 'nashenski_carts[coupon_code]',
		'nashenski_settings_abandoned_carts_coupon_amount' => 'nashenski_carts[coupon_amount]',
		'nashenski_settings_abandoned_carts_coupon_days'   => 'nashenski_carts[coupon_valid_days]',
		'nashenski_settings_abandoned_carts_coupon_type'   => 'nashenski_carts[coupon_type]',
		'nashenski_settings_abandoned_carts_hours'         => 'nashenski_carts[remind_after_hours]',
		'nashenski_settings_abandoned_carts_retention_days' => 'nashenski_carts[keep_days]',
		'nashenski_settings_apis_enable_abandoned_carts'   => 'nashenski_modules[carts]',
		'nashenski_settings_apis_enable_boxnow'            => 'nashenski_modules[boxnow]',
		'nashenski_settings_apis_enable_documents'         => 'nashenski_modules[documents]',
		'nashenski_settings_apis_enable_econt'             => 'nashenski_modules[econt]',
		'nashenski_settings_apis_enable_pigeon'            => 'nashenski_modules[pigeon]',
		'nashenski_settings_apis_enable_quick_order'       => 'nashenski_modules[quick_order]',
		'nashenski_settings_apis_enable_speedy'            => 'nashenski_modules[speedy]',
		'nashenski_settings_appearance_free_over_label'    => 'nashenski_checkout[look_free_label]',
		'nashenski_settings_appearance_free_progress'      => 'nashenski_checkout[look_free_bar]',
		'nashenski_settings_appearance_layout'             => 'nashenski_checkout[look_layout]',
		'nashenski_settings_appearance_show_type'          => 'nashenski_checkout[look_delivery_kind]',
		'nashenski_settings_automation_delivered'          => 'nashenski_shipping[status_delivered]',
		'nashenski_settings_automation_order_number'       => 'nashenski_shipping[reference]',
		'nashenski_settings_automation_returned'           => 'nashenski_shipping[status_returned]',
		'nashenski_settings_boxnow_client_id'              => 'nashenski_courier_boxnow[account_id]',
		'nashenski_settings_boxnow_client_secret'          => 'nashenski_courier_boxnow[account_secret]',
		'nashenski_settings_boxnow_env'                    => 'nashenski_courier_boxnow[mode]',
		'nashenski_settings_boxnow_price_box_size'         => 'nashenski_courier_boxnow[default_box]',
		'nashenski_settings_boxnow_price_free_shipping_over' => 'nashenski_courier_boxnow[free_over]',
		'nashenski_settings_boxnow_price_from_to_kg'       => 'nashenski_courier_boxnow[prices_by_kg]',
		'nashenski_settings_boxnow_price_from_to_kg_and_order_total' => 'nashenski_courier_boxnow[prices_by_kg_and_total]',
		'nashenski_settings_boxnow_price_from_to_order_total' => 'nashenski_courier_boxnow[prices_by_total]',
		'nashenski_settings_boxnow_price_hide_over'        => 'nashenski_courier_boxnow[hide_over_total]',
		'nashenski_settings_boxnow_price_price_type'       => 'nashenski_courier_boxnow[pricing]',
		'nashenski_settings_boxnow_send_from_allow_return' => 'nashenski_courier_boxnow[returns]',
		'nashenski_settings_boxnow_send_from_email'        => 'nashenski_courier_boxnow[sender_email]',
		'nashenski_settings_boxnow_send_from_label_after_checkout' => 'nashenski_courier_boxnow[auto_waybill]',
		'nashenski_settings_boxnow_send_from_location'     => 'nashenski_courier_boxnow[sender_locker]',
		'nashenski_settings_boxnow_send_from_name'         => 'nashenski_courier_boxnow[sender_name]',
		'nashenski_settings_boxnow_send_from_phone'        => 'nashenski_courier_boxnow[sender_phone]',
		'nashenski_settings_checkout_countries'            => 'nashenski_checkout[countries]',
		'nashenski_settings_checkout_courier_logos'        => 'nashenski_checkout[courier_logos]',
		'nashenski_settings_checkout_transliterate_names'  => 'nashenski_checkout[latin_names]',
		'nashenski_settings_checkout_transliteration'      => 'nashenski_checkout[latin_addresses]',
		'nashenski_settings_company_fields'                => 'nashenski_checkout[company_fields]',
		'nashenski_settings_company_invoice_numbering'     => 'nashenski_documents[company_numbering]',
		'nashenski_settings_connectix_enable_tracking'     => 'nashenski_checks[connectix_share_waybills]',
		'nashenski_settings_connectix_env'                 => 'nashenski_checks[connectix_mode]',
		'nashenski_settings_connectix_level_of_warning'    => 'nashenski_checks[connectix_warn_level]',
		'nashenski_settings_connectix_secret'              => 'nashenski_checks[connectix_secret]',
		'nashenski_settings_connectix_token'               => 'nashenski_checks[connectix_token]',
		'nashenski_settings_econt_auto_size'               => 'nashenski_courier_econt[locker_size]',
		'nashenski_settings_econt_declared_value'          => 'nashenski_courier_econt[insure]',
		'nashenski_settings_econt_env'                     => 'nashenski_courier_econt[mode]',
		'nashenski_settings_econt_force_variations_in_desc' => 'nashenski_courier_econt[variations_in_contents]',
		'nashenski_settings_econt_invoice_or_packing_list' => 'nashenski_courier_econt[paper_document]',
		'nashenski_settings_econt_is_valid_profile'        => 'nashenski_state_login_econt',
		'nashenski_settings_econt_label_after_checkout'    => 'nashenski_courier_econt[auto_waybill]',
		'nashenski_settings_econt_name'                    => 'nashenski_courier_econt[sender_name]',
		'nashenski_settings_econt_password'                => 'nashenski_courier_econt[account_password]',
		'nashenski_settings_econt_pay_options'             => 'nashenski_courier_econt[cod_agreement]',
		'nashenski_settings_econt_phone'                   => 'nashenski_courier_econt[sender_phone]',
		'nashenski_settings_econt_profile_data'            => 'nashenski_state_account_econt',
		'nashenski_settings_econt_profile_key'             => 'nashenski_courier_econt[sender_profile]',
		'nashenski_settings_econt_send_from'               => 'nashenski_courier_econt[sender_kind]',
		'nashenski_settings_econt_sender_payment_type'     => 'nashenski_courier_econt[sender_pay_method]',
		'nashenski_settings_econt_user'                    => 'nashenski_courier_econt[account_user]',
		'nashenski_settings_econt_send_from_address'       => 'nashenski_courier_econt[sender_address]',
		'nashenski_settings_econt_send_from_office'        => 'nashenski_courier_econt[sender_office]',
		'nashenski_settings_econt_send_from_office_city'   => 'nashenski_courier_econt[sender_office_town]',
		'nashenski_settings_fields_layout'                 => 'nashenski_checkout[field_rows]',
		'nashenski_settings_fields_classic_order_comments' => 'nashenski_checkout[classic_order_comments]',
		'nashenski_settings_invoice_accountant_email'      => 'nashenski_documents[accountant_email]',
		'nashenski_settings_invoice_add_shipping'          => 'nashenski_documents[delivery_line]',
		'nashenski_settings_invoice_color'                 => 'nashenski_documents[accent_legacy]',
		'nashenski_settings_invoice_delete_receipts_days'  => 'nashenski_documents[receipts_keep_days]',
		'nashenski_settings_invoice_digital_tax_classes'   => 'nashenski_documents[digital_tax_classes]',
		'nashenski_settings_invoice_due_days'              => 'nashenski_documents[due_days]',
		'nashenski_settings_invoice_enable_vies'           => 'nashenski_documents[vies_check]',
		'nashenski_settings_invoice_enabled'               => 'nashenski_documents[invoices]',
		'nashenski_settings_invoice_footer_text'           => 'nashenski_documents[footer]',
		'nashenski_settings_invoice_identification_code'   => 'nashenski_documents[author_code]',
		'nashenski_settings_invoice_invoices'              => 'nashenski_documents[invoices_legacy]',
		'nashenski_settings_invoice_mode'                  => 'nashenski_documents[invoice_mode]',
		'nashenski_settings_invoice_monthly_nra_email'     => 'nashenski_nra[monthly_email]',
		'nashenski_settings_invoice_next_invoice_number'   => 'nashenski_counter_invoice',
		'nashenski_settings_invoice_next_invoice_separate_number' => 'nashenski_counter_receipt',
		'nashenski_settings_invoice_nra_n18'               => 'nashenski_nra[audit_file]',
		'nashenski_settings_invoice_prepared_by'           => 'nashenski_documents[author]',
		'nashenski_settings_invoice_remove_shipping'       => 'nashenski_documents[delivery_line_removed]',
		'nashenski_settings_invoice_separate_copy_documents' => 'nashenski_documents[copies]',
		'nashenski_settings_invoice_total_text'            => 'nashenski_documents[amount_words]',
		'nashenski_settings_invoice_trigger'               => 'nashenski_documents[issue_on]',
		'nashenski_settings_nap_address'                   => 'nashenski_store[address]',
		'nashenski_settings_nap_city'                      => 'nashenski_store[town]',
		'nashenski_settings_nap_company_name'              => 'nashenski_store[company_name]',
		'nashenski_settings_nap_dds_number'                => 'nashenski_store[vat_number]',
		'nashenski_settings_nap_dds_number_required'       => 'nashenski_store[vat_number_required]',
		'nashenski_settings_nap_domain'                    => 'nashenski_store[domain]',
		'nashenski_settings_nap_eik'                       => 'nashenski_store[company_id]',
		'nashenski_settings_nap_email'                     => 'nashenski_store[email]',
		'nashenski_settings_nap_mol'                       => 'nashenski_store[manager]',
		'nashenski_settings_nap_nap_number'                => 'nashenski_store[nra_shop_number]',
		'nashenski_settings_nap_phone_number'              => 'nashenski_store[phone]',
		'nashenski_settings_nap_vat_113_9'                 => 'nashenski_store[vat_exempt_113_9]',
		'nashenski_settings_nekorekten_api_key'            => 'nashenski_checks[nekorekten_key]',
		'nashenski_settings_nekorekten_hide_payments'      => 'nashenski_checks[nekorekten_block_gateways]',
		'nashenski_settings_nekorekten_level_of_warning'   => 'nashenski_checks[nekorekten_warn_level]',
		'nashenski_settings_nepostop_api_key'              => 'nashenski_checks[nepostop_key]',
		'nashenski_settings_nepostop_hide_payments'        => 'nashenski_checks[nepostop_block_gateways]',
		'nashenski_settings_nepostop_level_of_warning'     => 'nashenski_checks[nepostop_warn_level]',
		'nashenski_settings_nepostop_upload_labels'        => 'nashenski_checks[nepostop_share_waybills]',
		'nashenski_settings_pdf_accent_color'              => 'nashenski_documents[pdf_accent_color]',
		'nashenski_settings_pdf_date_format'               => 'nashenski_documents[pdf_date_format]',
		'nashenski_settings_pdf_density'                   => 'nashenski_documents[pdf_density]',
		'nashenski_settings_pdf_follow_tokenforge'         => 'nashenski_documents[pdf_follow_tokenforge]',
		'nashenski_settings_pdf_font'                      => 'nashenski_documents[pdf_font]',
		'nashenski_settings_pdf_font_size'                 => 'nashenski_documents[pdf_font_size]',
		'nashenski_settings_pdf_logo'                      => 'nashenski_documents[pdf_logo]',
		'nashenski_settings_pdf_logo_size'                 => 'nashenski_documents[pdf_logo_size]',
		'nashenski_settings_pdf_paper'                     => 'nashenski_documents[pdf_paper]',
		'nashenski_settings_pdf_show_contacts'             => 'nashenski_documents[pdf_contacts]',
		'nashenski_settings_pdf_show_received'             => 'nashenski_documents[pdf_received_by]',
		'nashenski_settings_pdf_show_site_details'         => 'nashenski_documents[pdf_site_details]',
		'nashenski_settings_pdf_table_color'               => 'nashenski_documents[pdf_table_color]',
		'nashenski_settings_pdf_text_color'                => 'nashenski_documents[pdf_text_color]',
		'nashenski_settings_pdf_title_color'               => 'nashenski_documents[pdf_title_color]',
		'nashenski_settings_pigeon_api_key'                => 'nashenski_courier_pigeon[account_key]',
		'nashenski_settings_pigeon_api_secret'             => 'nashenski_courier_pigeon[account_secret]',
		'nashenski_settings_pigeon_auto_size'              => 'nashenski_courier_pigeon[locker_size]',
		'nashenski_settings_pigeon_env'                    => 'nashenski_courier_pigeon[mode]',
		'nashenski_settings_pigeon_force_variations_in_desc' => 'nashenski_courier_pigeon[variations_in_contents]',
		'nashenski_settings_pigeon_is_valid_access'        => 'nashenski_state_login_pigeon',
		'nashenski_settings_pigeon_label_after_checkout'   => 'nashenski_courier_pigeon[auto_waybill]',
		'nashenski_settings_pigeon_send_from'              => 'nashenski_courier_pigeon[sender_kind]',
		'nashenski_settings_pigeon_send_from_address'      => 'nashenski_courier_pigeon[sender_address]',
		'nashenski_settings_pigeon_send_from_city'         => 'nashenski_courier_pigeon[sender_town]',
		'nashenski_settings_pigeon_send_from_office'       => 'nashenski_courier_pigeon[sender_office]',
		'nashenski_settings_pigeon_services_cod_card_fee'  => 'nashenski_courier_pigeon[service_cod_card_fee]',
		'nashenski_settings_pigeon_services_declared_value' => 'nashenski_courier_pigeon[service_insure]',
		'nashenski_settings_pigeon_services_id_verification_and_document_signature' => 'nashenski_courier_pigeon[service_id_check]',
		'nashenski_settings_pigeon_services_paper_return_receipt' => 'nashenski_courier_pigeon[service_paper_receipt]',
		'nashenski_settings_pigeon_services_pay_with_pos'  => 'nashenski_courier_pigeon[service_pos_payment]',
		'nashenski_settings_pigeon_services_return_receipt' => 'nashenski_courier_pigeon[service_receipt]',
		'nashenski_settings_pigeon_services_service_return_documents' => 'nashenski_courier_pigeon[service_return_papers]',
		'nashenski_settings_quick_order_appearance'        => 'nashenski_quick_order[look]',
		'nashenski_settings_quick_order_confirm_to_shopper' => 'nashenski_quick_order[confirm_email]',
		'nashenski_settings_quick_order_field_address'     => 'nashenski_quick_order[field_address]',
		'nashenski_settings_quick_order_field_message'     => 'nashenski_quick_order[field_message]',
		'nashenski_settings_quick_order_field_town'        => 'nashenski_quick_order[field_town]',
		'nashenski_settings_quick_order_phone_country'     => 'nashenski_quick_order[phone_country]',
		'nashenski_settings_quick_order_phone_format'      => 'nashenski_quick_order[phone_format]',
		'nashenski_settings_quick_order_placement'         => 'nashenski_quick_order[place]',
		'nashenski_settings_quick_order_template'          => 'nashenski_quick_order[form_template]',
		'nashenski_settings_reports_check_on_checkout'     => 'nashenski_checks[at_checkout]',
		'nashenski_settings_reports_column'                => 'nashenski_checks[orders_column]',
		'nashenski_settings_reports_enable_connectix'      => 'nashenski_checks[connectix]',
		'nashenski_settings_reports_enable_nekorekten'     => 'nashenski_checks[nekorekten]',
		'nashenski_settings_reports_enable_nepostop'       => 'nashenski_checks[nepostop]',
		'nashenski_settings_shop_return_method'            => 'nashenski_nra[refund_method]',
		'nashenski_settings_shop_vat_group'                => 'nashenski_nra[vat_group]',
		'nashenski_settings_speedy_administrative_fee'     => 'nashenski_courier_speedy[admin_fee]',
		'nashenski_settings_speedy_auto_size'              => 'nashenski_courier_speedy[locker_size]',
		'nashenski_settings_speedy_clients'                => 'nashenski_state_senders_speedy',
		'nashenski_settings_speedy_declared_value'         => 'nashenski_courier_speedy[insure]',
		'nashenski_settings_speedy_force_variations_in_desc' => 'nashenski_courier_speedy[variations_in_contents]',
		'nashenski_settings_speedy_is_valid_profile'       => 'nashenski_state_login_speedy',
		'nashenski_settings_speedy_kb'                     => 'nashenski_courier_speedy[cod_cash_receipt]',
		'nashenski_settings_speedy_label_after_checkout'   => 'nashenski_courier_speedy[auto_waybill]',
		'nashenski_settings_speedy_name'                   => 'nashenski_courier_speedy[sender_name]',
		'nashenski_settings_speedy_password'               => 'nashenski_courier_speedy[account_password]',
		'nashenski_settings_speedy_phone'                  => 'nashenski_courier_speedy[sender_phone]',
		'nashenski_settings_speedy_ppp'                    => 'nashenski_courier_speedy[cod_postal_transfer]',
		'nashenski_settings_speedy_profile_data'           => 'nashenski_state_account_speedy',
		'nashenski_settings_speedy_profile_key'            => 'nashenski_courier_speedy[sender_profile]',
		'nashenski_settings_speedy_send_from'              => 'nashenski_courier_speedy[sender_kind]',
		'nashenski_settings_speedy_user'                   => 'nashenski_courier_speedy[account_user]',
		'nashenski_settings_speedy_send_from_city'         => 'nashenski_courier_speedy[sender_town]',
		'nashenski_settings_speedy_send_from_office'       => 'nashenski_courier_speedy[sender_office]',
		'nashenski_settings_withdrawal_days'               => 'nashenski_checkout[withdrawal_days]',
		'nashenski_settings_withdrawal_placement'          => 'nashenski_checkout[withdrawal_place]',
		'nashenski_settings_*_label_after_checkout'        => 'nashenski_courier_*[auto_waybill]',
		'nashenski_settings_shippings_*_is_courier'        => 'nashenski_shipping[courier_service_*]',
		'nashenski_settings_*_virtual_pos_number'          => 'nashenski_nra[pos_*]',
		'nashenski_settings_quick_order_field_*'           => 'nashenski_quick_order[field_*]',
		'nashenski_settings_*_is_valid_profile'            => 'nashenski_state_login_*',
		'nashenski_settings_pigeon_services_*'             => 'nashenski_courier_pigeon[service_*]',
		'nashenski_settings_fields_classic_*'              => 'nashenski_checkout[classic_*]',
		'nashenski_settings_reports_enable_*'              => 'nashenski_checks[*]',
		'nashenski_settings_*_hide_payments'               => 'nashenski_checks[*_block_gateways]',
		'nashenski_settings_*_payment_type'                => 'nashenski_nra[payment_*]',
		'nashenski_settings_*_profile_data'                => 'nashenski_state_account_*',
		'nashenski_settings_*_profile_key'                 => 'nashenski_courier_*[sender_profile]',
		'nashenski_settings_apis_enable_*'                 => 'nashenski_modules[*]',
		'nashenski_settings_*_identifier'                  => 'nashenski_nra[provider_*]',
		'nashenski_settings_appearance_*'                  => 'nashenski_checkout[look_*]',
		'nashenski_settings_automation_*'                  => 'nashenski_shipping[status_*]',
		'nashenski_settings_fields_*'                      => 'nashenski_checkout[field_*]',
		'nashenski_settings_prices_*'                      => 'nashenski_price_list_*',
		'nashenski_settings_pdf_*'                         => 'nashenski_documents[pdf_*]',
	),
	'meta'     => array(
		'order' => array(
			'nashenski_order_number'                      => '_nashenski_receipt_number',
			'nashenski_order_invoice_number'              => '_nashenski_invoice_number',
			'nashenski_refunded_order_number'             => '_nashenski_refund_number',
			'nashenski_order_document'                    => '_nashenski_receipt_file',
			'nashenski_order_document_en'                 => '_nashenski_receipt_file_en',
			'nashenski_invoice_document'                  => '_nashenski_invoice_file',
			'nashenski_proform_document'                  => '_nashenski_proforma_file',
			'nashenski_refunded_order_document'           => '_nashenski_refund_file',
			'nashenski_refunded_invoice_document'         => '_nashenski_credit_note_file',
			'nashenski_invoice_document_date'             => '_nashenski_invoice_date',
			'nashenski_credit_notice_document_date'       => '_nashenski_credit_note_date',
			'nashenski_invoice_copy_document'             => '_nashenski_invoice_copy_file',
			'nashenski_refunded_invoice_copy_document'    => '_nashenski_credit_note_copy_file',
			'nashenski_boxnow_other_labels'               => '_nashenski_extra_waybills_boxnow',
			'nashenski--box-now-items'                    => '_nashenski_parcels_boxnow',
			'nashenski_payment_method'                    => '_nashenski_nra_payment',
			'nashenski_econt_label'                       => '_nashenski_waybill_econt',
			'nashenski_econt_cookie_data'                 => '_nashenski_pickup_econt',
			'nashenski_econt_shipment_status'             => '_nashenski_tracking_econt',
			'nashenski_speedy_label'                      => '_nashenski_waybill_speedy',
			'nashenski_speedy_cookie_data'                => '_nashenski_pickup_speedy',
			'nashenski_speedy_shipment_status'            => '_nashenski_tracking_speedy',
			'nashenski_speedy_operations'                 => '_nashenski_tracking_log_speedy',
			'nashenski_boxnow_label'                      => '_nashenski_waybill_boxnow',
			'nashenski_boxnow_cookie_data'                => '_nashenski_pickup_boxnow',
			'nashenski_boxnow_shipment_status'            => '_nashenski_tracking_boxnow',
			'nashenski_boxnow_operations'                 => '_nashenski_tracking_log_boxnow',
			'nashenski_pigeon_label'                      => '_nashenski_waybill_pigeon',
			'nashenski_pigeon_cookie_data'                => '_nashenski_pickup_pigeon',
			'nashenski_pigeon_shipment_status'            => '_nashenski_tracking_pigeon',
			'nashenski_pigeon_operations'                 => '_nashenski_tracking_log_pigeon',
			'_billing_to_company'                         => '_billing_nashenski_is_company',
			'_billing_company_eik'                        => '_billing_nashenski_company_id',
			'_billing_company_mol'                        => '_billing_nashenski_manager',
			'_billing_company_address'                    => '_billing_nashenski_company_address',
			'_billing_company_settlement'                 => '_billing_nashenski_company_town',
			'nashenski_reports-connectix_phone_*'         => '_nashenski_check_connectix_*',
			'nashenski_reports-nekorekten_phone_*'        => '_nashenski_check_nekorekten_*',
			'nashenski_reports-nepostop_phone_*'          => '_nashenski_check_nepostop_*',
			'nashenski_invoice_document_en'               => '_nashenski_invoice_file_en',
			'nashenski_invoice_copy_document_en'          => '_nashenski_invoice_copy_file_en',
			'nashenski_proform_document_en'               => '_nashenski_proforma_file_en',
			'nashenski_refunded_order_document_en'        => '_nashenski_refund_file_en',
			'nashenski_refunded_invoice_document_en'      => '_nashenski_credit_note_file_en',
			'nashenski_refunded_invoice_copy_document_en' => '_nashenski_credit_note_copy_file_en',
		),
		'item'  => array(
			'cookie_data'   => '_nashenski_pickup',
			'delivery_type' => '_nashenski_delivery',
		),
		'user'  => array(
			'billing_to_company'         => 'billing_nashenski_is_company',
			'billing_company_eik'        => 'billing_nashenski_company_id',
			'billing_company_mol'        => 'billing_nashenski_manager',
			'billing_company_address'    => 'billing_nashenski_company_address',
			'billing_company_settlement' => 'billing_nashenski_company_town',
		),
	),
	'options'  => array(
		'nashenski_boxnow_message_dismiss'         => 'nashenski_state_notice_boxnow',
		'nashenski_pigeon_express_message_dismiss' => 'nashenski_state_notice_pigeon',
		'woocommerce_nashenski_accountant_documents_settings' => 'woocommerce_nashenski_documents_for_accountant_settings',
	),
	'inner'    => array(
		'woocommerce_nashenski_econt_*_settings'  => array(
			'delivery_type'      => 'delivery',
			'test'               => 'parcel_check',
			'sms'                => 'sms_notice',
			'free_shipping_over' => 'free_over',
			'fixed_price'        => 'flat_price',
		),
		'woocommerce_nashenski_speedy_*_settings' => array(
			'delivery_type'      => 'delivery',
			'test'               => 'parcel_check',
			'sms'                => 'sms_notice',
			'free_shipping_over' => 'free_over',
			'fixed_price'        => 'flat_price',
		),
		'woocommerce_nashenski_boxnow_*_settings' => array(
			'delivery_type'      => 'delivery',
			'test'               => 'parcel_check',
			'sms'                => 'sms_notice',
			'free_shipping_over' => 'free_over',
			'fixed_price'        => 'flat_price',
		),
		'woocommerce_nashenski_pigeon_*_settings' => array(
			'delivery_type'      => 'delivery',
			'test'               => 'parcel_check',
			'sms'                => 'sms_notice',
			'free_shipping_over' => 'free_over',
			'fixed_price'        => 'flat_price',
		),
	),
	'cron'     => array( 'nashenski/econt/clear_cache_folder', 'nashenski/speedy/clear_cache_folder', 'nashenski/boxnow/clear_cache_folder', 'nashenski/pigeon/clear_cache_folder', 'nashenski/cvc/clear_cache_folder', 'nashenski/prices/check', 'nashenski/upgrade/remove_shipping', 'nashenski/abandoned_carts/send', 'nashenski/abandoned_carts/clean', 'nashenski/shipments/check', 'nashenski/documents/migrate', 'nashenski/nra/monthly' ),
);
// End of the 0.21 names.

// The text each * of a name pattern stands for, or null when the name does not fit.
$nashenski_match = function ( $pattern, $name ) {
	return preg_match( '/^' . str_replace( '\*', '(.+?)', preg_quote( $pattern, '/' ) ) . '$/s', $name, $parts ) ? array_slice( $parts, 1 ) : null;
};

$nashenski_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( 0 );

// Jobs and data first, on every site: a timeout in the file removal below cannot leave customer data behind.
foreach ( $nashenski_sites as $nashenski_site ) {
	if ( $nashenski_site ) {
		switch_to_blog( $nashenski_site );
	}

	// The places cache job is scheduled once per courier, with the courier as its argument.
	foreach ( array( 'boxnow', 'econt', 'pigeon', 'speedy' ) as $nashenski_courier ) {
		wp_clear_scheduled_hook( 'nashenski_job_places_cache', array( $nashenski_courier ) );
	}
	foreach ( array(
		'nashenski_job_prices_check',
		'nashenski_delete_export_files',
		'nashenski_job_delivery_line_removal',
	) as $nashenski_hook ) {
		wp_clear_scheduled_hook( $nashenski_hook );
	}

	// Every Action Scheduler action of the plugin (carts, documents, NRA export, automation, data update) is in this group.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( '', array(), 'nashenski' );
	}

	// 0.21 meta goes per object only where the same object has the 16A key. After a Bulgarisation import the
	// shared names (cookie_data, delivery_type, the company fields) stay: they are Bulgarisation's rows too.
	// User meta is shared by a network: the main site cleans it. A database error leaves the old names in place.
	$nashenski_update = get_option( 'nashenski_state_upgrade' );
	$nashenski_own    = ( ! is_array( $nashenski_update ) || 'woo_bg' !== ( $nashenski_update['source'] ?? 'nashenski' ) ) && ! get_option( 'nashenski_migrated_from_woo_bg' ); // Also after a Bulgarisation import 0.21 made.
	// Table name after the site's prefix => scope, object column.
	$nashenski_tables = array(
		'postmeta'                   => array( 'order', 'post_id' ),
		'wc_orders_meta'             => array( 'order', 'order_id' ),
		'woocommerce_order_itemmeta' => array( 'item', 'order_item_id' ),
	);
	// shortcut: customer meta in a CUSTOM_USER_META_TABLE is left alone; its 0.21 keys stay, nothing is lost.
	if ( is_main_site() && $wpdb->prefix . 'usermeta' === $wpdb->usermeta ) {
		$nashenski_tables['usermeta'] = array( 'user', 'user_id' );
	}
	foreach ( $nashenski_tables as $nashenski_suffix => list( $nashenski_scope, $nashenski_col ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall checks that a meta table exists before it deletes 0.21 keys from it; no WordPress API for that.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $nashenski_suffix ) ) ) !== $wpdb->prefix . $nashenski_suffix ) {
			continue;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall reads the highest object id to delete 0.21 keys in chunks; no WordPress API for that.
		$nashenski_top = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX( %i ) FROM %i', $nashenski_col, $wpdb->prefix . $nashenski_suffix ) );
		foreach ( $nashenski_old_names['meta'][ $nashenski_scope ] as $nashenski_old => $nashenski_new ) {
			if ( ! $nashenski_own && ! preg_match( '/^_?nashenski[_-]/', $nashenski_old ) ) {
				continue;
			}
			// The new key of a row: CONCAT( start, SUBSTRING( key, at, CHAR_LENGTH( key ) - cut ), end ); a literal key has an empty middle part.
			$nashenski_star                             = str_contains( $nashenski_old, '*' );
			list( $nashenski_before, $nashenski_after ) = $nashenski_star ? explode( '*', $nashenski_old, 2 ) : array( $nashenski_old, '' );
			list( $nashenski_start, $nashenski_end )    = $nashenski_star ? explode( '*', $nashenski_new, 2 ) : array( $nashenski_new, '' );
			$nashenski_like                             = $wpdb->esc_like( $nashenski_before ) . ( $nashenski_star ? '%' . $wpdb->esc_like( $nashenski_after ) : '' );
			for ( $nashenski_from = 0; $nashenski_from < $nashenski_top; $nashenski_from += 5000 ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall deletes 0.21 meta keys whose 16A copy exists on the same object; no WordPress API deletes meta by key in sets; the SQL is a literal passed to $wpdb->prepare().
					$wpdb->prepare(
						'DELETE o FROM %i o JOIN %i n ON n.%i = o.%i AND n.meta_key = CONCAT( %s, SUBSTRING( o.meta_key, %d, CHAR_LENGTH( o.meta_key ) - %d ), %s )'
						. ' WHERE o.%i > %d AND o.%i <= %d AND o.meta_key LIKE %s',
						$wpdb->prefix . $nashenski_suffix,
						$wpdb->prefix . $nashenski_suffix,
						$nashenski_col,
						$nashenski_col,
						$nashenski_start,
						strlen( $nashenski_before ) + 1,
						strlen( $nashenski_before ) + strlen( $nashenski_after ),
						$nashenski_end,
						$nashenski_col,
						$nashenski_from,
						$nashenski_col,
						$nashenski_from + 5000,
						$nashenski_like
					)
				);
			}
		}
	}
	// Direct SQL bypasses the object cache.
	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
		foreach ( array( 'orders', 'post_meta', 'order_item_meta', 'user_meta' ) as $nashenski_group ) {
			wp_cache_flush_group( $nashenski_group );
		}
	}

	// 0.21 settings go where their 16A place (an area array key or a single option) holds a value.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall lists the plugin's 0.21 settings by prefix; no WordPress API lists options by name.
	$nashenski_names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'nashenski_settings_' ) . '%' ) );
	foreach ( $nashenski_names as $nashenski_name ) {
		foreach ( $nashenski_old_names['settings'] as $nashenski_old => $nashenski_place ) {
			$nashenski_parts = $nashenski_match( $nashenski_old, $nashenski_name );
			if ( null === $nashenski_parts ) {
				continue;
			}
			foreach ( $nashenski_parts as $nashenski_part ) {
				$nashenski_place = substr_replace( $nashenski_place, $nashenski_part, (int) strpos( $nashenski_place, '*' ), 1 );
			}
			if ( preg_match( '/^(nashenski_[a-z0-9_]+)\[(.+)\]$/', $nashenski_place, $nashenski_key ) ) {
				$nashenski_now = get_option( $nashenski_key[1] );
				$nashenski_has = is_array( $nashenski_now ) && array_key_exists( $nashenski_key[2], $nashenski_now );
			} else {
				$nashenski_has = false !== get_option( $nashenski_place );
			}
			if ( $nashenski_has ) {
				delete_option( $nashenski_name );
			}
			break;
		}
	}
	// Renamed options go where the new one exists; method options lose the inner keys that have their new key.
	foreach ( $nashenski_old_names['options'] as $nashenski_old => $nashenski_new ) {
		if ( false !== get_option( $nashenski_new ) ) {
			delete_option( $nashenski_old );
		}
	}
	foreach ( $nashenski_old_names['inner'] as $nashenski_pattern => $nashenski_keys ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall lists the shipping method options of the plugin by name pattern; no WordPress API lists options by name.
		$nashenski_names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, implode( '%', array_map( array( $wpdb, 'esc_like' ), explode( '*', $nashenski_pattern ) ) ) ) );
		foreach ( $nashenski_names as $nashenski_name ) {
			$nashenski_value = get_option( $nashenski_name );
			if ( ! is_array( $nashenski_value ) || null === $nashenski_match( $nashenski_pattern, $nashenski_name ) ) {
				continue;
			}
			$nashenski_kept = array_diff_key( $nashenski_value, array_filter( $nashenski_keys, fn( $nashenski_key ) => array_key_exists( $nashenski_key, $nashenski_value ) ) );
			if ( $nashenski_kept !== $nashenski_value ) {
				update_option( $nashenski_name, $nashenski_kept );
			}
		}
	}
	// Logins, passwords, keys and tokens go (the keys the settings screen masks); the rest of each area stays.
	// After the 0.21 names above, which go only where this 16A key still held a value.
	$nashenski_secret_keys = array(
		'nashenski_courier_econt'  => array( 'account_user', 'account_password' ),
		'nashenski_courier_speedy' => array( 'account_user', 'account_password' ),
		'nashenski_courier_boxnow' => array( 'account_id', 'account_secret' ),
		'nashenski_courier_pigeon' => array( 'account_key', 'account_secret' ),
		'nashenski_checkout'       => array( 'companybook_key' ),
		'nashenski_checks'         => array( 'nekorekten_key', 'nepostop_key', 'connectix_token', 'connectix_secret' ),
	);
	foreach ( $nashenski_secret_keys as $nashenski_option => $nashenski_secrets ) {
		$nashenski_value = get_option( $nashenski_option );
		if ( is_array( $nashenski_value ) && array_intersect_key( $nashenski_value, array_flip( $nashenski_secrets ) ) ) {
			update_option( $nashenski_option, array_diff_key( $nashenski_value, array_flip( $nashenski_secrets ) ) );
		}
	}
	// The same secrets under their 0.21 names, on a site the data update never reached.
	foreach ( $nashenski_old_names['settings'] as $nashenski_old => $nashenski_place ) {
		if ( preg_match( '/^(nashenski_[a-z0-9_]+)\[(\w+)\]$/', $nashenski_place, $nashenski_key ) && in_array( $nashenski_key[2], $nashenski_secret_keys[ $nashenski_key[1] ] ?? array(), true ) ) {
			delete_option( $nashenski_old );
		}
	}
	foreach ( $nashenski_old_names['cron'] as $nashenski_hook ) {
		wp_clear_scheduled_hook( $nashenski_hook );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $nashenski_hook );
		}
	}

	// The state of screens and notices, and the flag of the dropped table. No record depends on them.
	foreach ( array(
		'nashenski_shipments_cursor',
		'nashenski_shipments_cursor_completed',
		'nashenski_carts_db_version',
		'nashenski_price_updates',
		'nashenski_price_updates_seen',
		'nashenski_price_updates_published',
		// When the checkout last fell back to each courier's public prices (courier page).
		'nashenski_public_price_used_econt',
		'nashenski_public_price_used_speedy',
		'nashenski_public_price_used_pigeon',
		// The couriers' last price errors (label box, courier page).
		'nashenski_quote_errors',
		'nashenski_setup_done',
		'nashenski_setup_dismissed',
		'nashenski_state_notice_pro',
		// Orders whose VAT is to be refunded since VIES confirmed the number later (admin notice).
		'nashenski_state_vies_refunds',
		'nashenski_import_notice_dismissed',
		'nashenski_state_notice_boxnow',
		'nashenski_state_notice_pigeon',
		'nashenski_state_upgrade',
		// Hashes of unsubscribed reminder emails: they belong to the dropped carts table.
		'nashenski_carts_unsubscribed',
	) as $nashenski_option ) {
		delete_option( $nashenski_option );
	}
	// The courier account data (profiles, contract clients) and whether the login works: they belong to the logins
	// removed above, and the plugin asks the courier again after a login. Their 0.21 copies go too, so a reinstall
	// does not bring them back.
	$nashenski_account = array( 'nashenski_state_account_econt', 'nashenski_state_account_speedy', 'nashenski_state_senders_speedy', 'nashenski_state_login_econt', 'nashenski_state_login_speedy', 'nashenski_state_login_pigeon' );
	foreach ( $nashenski_account as $nashenski_option ) {
		delete_option( $nashenski_option );
	}
	foreach ( array_keys( array_intersect( $nashenski_old_names['settings'], $nashenski_account ) ) as $nashenski_option ) {
		delete_option( $nashenski_option );
	}
	// The 0.21 names of the two notice flags, also on a site the update never reached (the plugin updated while inactive).
	foreach ( array_keys( array_intersect( $nashenski_old_names['options'], array( 'nashenski_state_notice_boxnow', 'nashenski_state_notice_pigeon' ) ) ) as $nashenski_option ) {
		delete_option( $nashenski_option );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drops the plugin's own table; WordPress has no API for that.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'nashenski_carts' ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall deletes the plugin's transients and waiting document steps by prefix; the delete functions need each name.
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( '_transient_nashenski' ) . '%',
			$wpdb->esc_like( '_transient_timeout_nashenski' ) . '%',
			$wpdb->esc_like( 'nashenski_state_documents_wait_' ) . '%'
		)
	);

	if ( $nashenski_site ) {
		restore_current_blog();
	}
}

// The courier cache: its folder in the uploads of every site, and the shared folder used before 0.21.7. Direct
// access: these are local files, and WP_Filesystem() can fail on hosts set to FTP.
if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
}
$nashenski_filesystem = new WP_Filesystem_Direct( null );

foreach ( $nashenski_sites as $nashenski_site ) {
	if ( $nashenski_site ) {
		switch_to_blog( $nashenski_site );
	}
	$nashenski_filesystem->rmdir( trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'nashenski-data', true );
	$nashenski_filesystem->rmdir( trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'nashenski-cache', true ); // 0.21's folder, on a site the update never reached.
	if ( $nashenski_site ) {
		restore_current_blog();
	}
}
$nashenski_filesystem->rmdir( $nashenski_filesystem->wp_content_dir() . 'cache/nashenski', true );
