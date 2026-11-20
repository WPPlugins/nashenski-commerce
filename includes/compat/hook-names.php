<?php
/**
 * Old hook names per new hook, for the compat series (Compat\Hook_Bridge). Generated from
 * docs/rewrite/16a-map.json: hooks_fired entries whose name changed beyond the slash alias. A merged family's
 * old name fires only when the bound arguments match (when); args names the old arguments in order.
 * Do not edit by hand; the next minor release deletes includes/compat/.
 *
 * @package Nashenski
 */

defined( 'ABSPATH' ) || exit;

return array(
	'nashenski_checkout_destination_country' => array(
		'kind' => 'filter',
		'args' => array( 'country', 'method', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_country_for_validation' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'country', 'method' ),
			),
			'nashenski_econt_country_for_validation'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'country', 'method' ),
			),
			'nashenski_pigeon_country_for_validation' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'country', 'method' ),
			),
			'nashenski_speedy_country_for_validation' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'country', 'method' ),
			),
		),
	),
	'nashenski_checks_services'              => array(
		'kind' => 'filter',
		'args' => array( 'services' ),
		'old'  => array(
			'nashenski_reports_providers' => array(),
		),
	),
	'nashenski_document_buyer_company'       => array(
		'kind' => 'filter',
		'args' => array( 'lines', 'customer' ),
		'old'  => array(
			'nashenski_invoice_set_to_company' => array(),
		),
	),
	'nashenski_document_buyer_lines'         => array(
		'kind' => 'filter',
		'args' => array( 'lines', 'document' ),
		'old'  => array(
			'nashenski_invoice_to_items' => array(),
		),
	),
	'nashenski_document_buyer_person'        => array(
		'kind' => 'filter',
		'args' => array( 'lines', 'customer' ),
		'old'  => array(
			'nashenski_invoice_set_to_person' => array(),
		),
	),
	'nashenski_document_can_download'        => array(
		'kind' => 'filter',
		'args' => array( '(unchanged)' ),
		'old'  => array(
			'nashenski_documents_can_download' => array(),
		),
	),
	'nashenski_document_columns'             => array(
		'kind' => 'filter',
		'args' => array( 'columns', 'document' ),
		'old'  => array(
			'nashenski_invoice_cart_headers' => array(),
		),
	),
	'nashenski_document_extra_labels'        => array(
		'kind' => 'filter',
		'args' => array( 'labels', 'document' ),
		'old'  => array(
			'nashenski_invoice_additional_items_labels' => array(),
		),
	),
	'nashenski_document_extra_values'        => array(
		'kind' => 'filter',
		'args' => array( 'values', 'document' ),
		'old'  => array(
			'nashenski_invoice_additional_items' => array(),
		),
	),
	'nashenski_document_file_name'           => array(
		'kind' => 'filter',
		'args' => array( 'name', 'document' ),
		'old'  => array(
			'nashenski_admin_invoice_file_name' => array(),
		),
	),
	'nashenski_document_files'               => array(
		'kind' => 'filter',
		'args' => array( 'files', 'order' ),
		'old'  => array(
			'nashenski_admin_order_documents' => array(),
		),
	),
	'nashenski_document_guest_link_lifetime' => array(
		'kind' => 'filter',
		'args' => array( '(unchanged)' ),
		'old'  => array(
			'nashenski_documents_guest_link_lifetime' => array(),
		),
	),
	'nashenski_document_header_rows'         => array(
		'kind' => 'filter',
		'args' => array( 'rows', 'document' ),
		'old'  => array(
			'nashenski_invoice_head_items' => array(),
		),
	),
	'nashenski_document_line'                => array(
		'kind' => 'filter',
		'args' => array( 'row', 'item', 'lines' ),
		'old'  => array(
			'nashenski_invoice_order_item' => array(),
		),
	),
	'nashenski_document_line_name'           => array(
		'kind' => 'filter',
		'args' => array( 'name', 'item' ),
		'old'  => array(
			'nashenski_invoice_order_item_name' => array(),
		),
	),
	'nashenski_document_lines'               => array(
		'kind' => 'filter',
		'args' => array( 'rows', 'lines' ),
		'old'  => array(
			'nashenski_invoice_order_items' => array(),
		),
	),
	'nashenski_document_logo'                => array(
		'kind' => 'filter',
		'args' => array( 'attachment_id' ),
		'old'  => array(
			'nashenski_invoice_logo_id' => array(),
		),
	),
	'nashenski_document_name_wrap'           => array(
		'kind' => 'filter',
		'args' => array( 'chars', 'pdf' ),
		'old'  => array(
			'nashenski_invoice_pdf_default_template_product_name_word_wrap_length' => array(),
		),
	),
	'nashenski_document_qr'                  => array(
		'kind' => 'filter',
		'args' => array( 'qr', 'document' ),
		'old'  => array(
			'nashenski_invoice_pdf_default_template_qr' => array(),
		),
	),
	'nashenski_document_renderer_ready'      => array(
		'kind' => 'action',
		'args' => array( 'dompdf', 'options' ),
		'old'  => array(
			'nashenski_invoice_pdf_dompdf' => array(),
		),
	),
	'nashenski_document_seller_lines'        => array(
		'kind' => 'filter',
		'args' => array( 'lines', 'document' ),
		'old'  => array(
			'nashenski_invoice_from_items' => array(),
		),
	),
	'nashenski_document_site_details'        => array(
		'kind' => 'filter',
		'args' => array( 'details', 'document' ),
		'old'  => array(
			'nashenski_invoice_site_details' => array(),
		),
	),
	'nashenski_document_style'               => array(
		'kind' => 'filter',
		'args' => array( 'style' ),
		'old'  => array(
			'nashenski_invoice_pdf_style' => array(),
		),
	),
	'nashenski_document_styles_printed'      => array(
		'kind' => 'action',
		'args' => array( 'pdf' ),
		'old'  => array(
			'nashenski_invoice_pdf_default_template_additional_css' => array(),
		),
	),
	'nashenski_document_table_printed'       => array(
		'kind' => 'action',
		'args' => array( 'order', 'pdf' ),
		'old'  => array(
			'nashenski_invoice_pdf_default_template_after_table' => array(),
		),
	),
	'nashenski_document_title'               => array(
		'kind' => 'filter',
		'args' => array( 'title', 'copy', 'kind' ),
		'old'  => array(
			'nashenski_admin_invoice_credit_notice_title'  => array(
				'when' => array(
					'kind' => 'credit_note',
					'copy' => false,
				),
				'args' => array( 'title' ),
			),
			'nashenski_admin_invoice_credit_notice_title_copy' => array(
				'when' => array(
					'kind' => 'credit_note',
					'copy' => true,
				),
				'args' => array( 'title' ),
			),
			'nashenski_admin_invoice_invoice_title'        => array(
				'when' => array(
					'kind' => 'invoice',
					'copy' => false,
				),
				'args' => array( 'title' ),
			),
			'nashenski_admin_invoice_invoice_title_copy'   => array(
				'when' => array(
					'kind' => 'invoice',
					'copy' => true,
				),
				'args' => array( 'title' ),
			),
			'nashenski_admin_invoice_order_document_title' => array(
				'when' => array(
					'kind' => array( 'receipt', 'proforma' ),
					'copy' => false,
				),
				'args' => array( 'title' ),
			),
			'nashenski_admin_invoice_order_document_title_refunded' => array(
				'when' => array(
					'kind' => 'refund_receipt',
					'copy' => false,
				),
				'args' => array( 'title' ),
			),
		),
	),
	'nashenski_document_totals'              => array(
		'kind' => 'filter',
		'args' => array( 'rows', 'lines' ),
		'old'  => array(
			'nashenski_invoice_order_total_items' => array(),
		),
	),
	'nashenski_document_vat_exempt_note'     => array(
		'kind' => 'filter',
		'args' => array( 'text' ),
		'old'  => array(
			'nashenski_invoice_vat_113_9_additional_text' => array(),
		),
	),
	'nashenski_document_view'                => array(
		'kind' => 'filter',
		'args' => array( 'file', 'pdf' ),
		'old'  => array(
			'nashenski_invoice_pdf_default_template' => array(),
		),
	),
	'nashenski_document_wants_invoice'       => array(
		'kind' => 'filter',
		'args' => array( 'wanted', 'order' ),
		'old'  => array(
			'nashenski_admin_order_maybe_generate_invoice' => array(),
		),
	),
	'nashenski_document_wants_proforma'      => array(
		'kind' => 'filter',
		'args' => array( 'wanted', 'order' ),
		'old'  => array(
			'nashenski_admin_order_maybe_generate_proforma' => array(),
		),
	),
	'nashenski_export_delta_documents'       => array(
		'kind' => 'filter',
		'args' => array( 'documents', 'orders' ),
		'old'  => array(
			'nashenski_admin_delta_export_documents' => array(),
		),
	),
	'nashenski_export_microinvest_row'       => array(
		'kind' => 'filter',
		'args' => array( 'row', 'document', 'buyer' ),
		'old'  => array(
			'nashenski_admin_export_microinvest_order' => array(),
		),
	),
	'nashenski_export_nra_batch'             => array(
		'kind' => 'filter',
		'args' => array( 'size', 'audit_file' ),
		'old'  => array(
			'nashenski_admin_export_query_batch_size' => array(),
		),
	),
	'nashenski_export_nra_discount'          => array(
		'kind' => 'filter',
		'args' => array( 'discount', 'order' ),
		'old'  => array(
			'nashenski_admin_nra_export_order_total_discount' => array(),
		),
	),
	'nashenski_export_nra_line_price'        => array(
		'kind' => 'filter',
		'args' => array( 'price', 'item', 'order' ),
		'old'  => array(
			'nashenski_admin_export_item_price' => array(),
		),
	),
	'nashenski_export_nra_line_vat'          => array(
		'kind' => 'filter',
		'args' => array( 'rate', 'item', 'order' ),
		'old'  => array(
			'nashenski_admin_export_item_vat' => array(),
		),
	),
	'nashenski_export_nra_lines'             => array(
		'kind' => 'filter',
		'args' => array( 'lines', 'order' ),
		'old'  => array(
			'nashenski_admin_nra_export_items' => array(),
		),
	),
	'nashenski_export_nra_notes'             => array(
		'kind' => 'filter',
		'args' => array( 'notes', 'audit_file' ),
		'old'  => array(
			'nashenski_admin_export_nra_additional_message' => array(),
		),
	),
	'nashenski_export_nra_order_number'      => array(
		'kind' => 'filter',
		'args' => array( 'number', 'order' ),
		'old'  => array(
			'nashenski_admin_export_order_id' => array(),
		),
	),
	'nashenski_export_nra_orders'            => array(
		'kind' => 'filter',
		'args' => array( 'orders', 'audit_file' ),
		'old'  => array(
			'nashenski_admin_export_orders' => array(),
		),
	),
	'nashenski_export_nra_refund_number'     => array(
		'kind' => 'filter',
		'args' => array( 'number', 'order' ),
		'old'  => array(
			'nashenski_admin_export_refunded_order_id' => array(),
		),
	),
	'nashenski_export_nra_refund_statuses'   => array(
		'kind' => 'filter',
		'args' => array( 'statuses' ),
		'old'  => array(
			'nashenski_admin_export_refunded_orders_statuses' => array(),
		),
	),
	'nashenski_export_nra_refund_total'      => array(
		'kind' => 'filter',
		'args' => array( 'amount', 'refund' ),
		'old'  => array(
			'nashenski_admin_export_refunded_total' => array(),
		),
	),
	'nashenski_export_nra_refunds'           => array(
		'kind' => 'filter',
		'args' => array( 'orders', 'audit_file' ),
		'old'  => array(
			'nashenski_admin_export_refunded_orders' => array(),
		),
	),
	'nashenski_export_nra_statuses'          => array(
		'kind' => 'filter',
		'args' => array( 'statuses' ),
		'old'  => array(
			'nashenski_admin_export_orders_statuses' => array(),
		),
	),
	'nashenski_loaded'                       => array(
		'kind' => 'action',
		'args' => array( 'commerce', 'registry' ),
		'old'  => array(
			'nashenski_init' => array(),
		),
	),
	'nashenski_modules_started'              => array(
		'kind' => 'action',
		'args' => array(),
		'old'  => array(
			'nashenski_init_classes' => array(),
		),
	),
	'nashenski_places_list'                  => array(
		'kind' => 'filter',
		'args' => array( 'places', 'kind', 'courier' ),
		'old'  => array(
			'nashenski_shipping_method_boxnow_apms'    => array(
				'when' => array(
					'courier' => 'boxnow',
					'kind'    => 'locker',
				),
				'args' => array( 'places' ),
			),
			'nashenski_shipping_method_econt_offices'  => array(
				'when' => array(
					'courier' => 'econt',
					'kind'    => 'office',
				),
				'args' => array( 'places' ),
			),
			'nashenski_shipping_method_pigeon_lockers' => array(
				'when' => array(
					'courier' => 'pigeon',
					'kind'    => 'locker',
				),
				'args' => array( 'places' ),
			),
			'nashenski_shipping_method_pigeon_offices' => array(
				'when' => array(
					'courier' => 'pigeon',
					'kind'    => 'office',
				),
				'args' => array( 'places' ),
			),
			'nashenski_shipping_method_speedy_offices' => array(
				'when' => array(
					'courier' => 'speedy',
					'kind'    => 'office',
				),
				'args' => array( 'places' ),
			),
		),
	),
	'nashenski_places_query'                 => array(
		'kind' => 'filter',
		'args' => array( 'query', 'town_id', 'country', 'kind', 'courier' ),
		'old'  => array(
			'nashenski_econt_offices_api_call_args'  => array(
				'when' => array(
					'courier' => 'econt',
					'kind'    => 'office',
				),
				'args' => array( 'query', 'town_id', 'country' ),
			),
			'nashenski_pigeon_lockers_api_call_args' => array(
				'when' => array(
					'courier' => 'pigeon',
					'kind'    => 'locker',
				),
				'args' => array( 'query', 'town_id', 'country' ),
			),
			'nashenski_pigeon_offices_api_call_args' => array(
				'when' => array(
					'courier' => 'pigeon',
					'kind'    => 'office',
				),
				'args' => array( 'query', 'town_id', 'country' ),
			),
		),
	),
	'nashenski_places_regions'               => array(
		'kind' => 'filter',
		'args' => array( 'regions', 'courier' ),
		'old'  => array(
			'nashenski_econt_cities_regions'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'regions' ),
			),
			'nashenski_speedy_cities_regions' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'regions' ),
			),
		),
	),
	'nashenski_rate_basket_total'            => array(
		'kind' => 'filter',
		'args' => array( 'total' ),
		'old'  => array(
			'nashenski_shipping_package_total' => array(),
		),
	),
	'nashenski_rate_basket_with_fees'        => array(
		'kind' => 'filter',
		'args' => array( 'with_fees' ),
		'old'  => array(
			'nashenski_shipping_package_total_includes_fees' => array(),
		),
	),
	'nashenski_rate_countries'               => array(
		'kind' => 'filter',
		'args' => array( 'countries', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_available_countries' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'countries' ),
			),
			'nashenski_econt_available_countries'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'countries' ),
			),
			'nashenski_pigeon_available_countries' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'countries' ),
			),
			'nashenski_speedy_available_countries' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'countries' ),
			),
		),
	),
	'nashenski_rate_default_size'            => array(
		'kind' => 'filter',
		'args' => array( 'size', 'package', 'method', 'courier' ),
		'old'  => array(
			'nashenski_speedy_label_sizes' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'size', 'package', 'method' ),
			),
		),
	),
	'nashenski_rate_default_weight'          => array(
		'kind' => 'filter',
		'args' => array( 'kg', 'package', 'method', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_method_weight' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'kg', 'package', 'method' ),
			),
			'nashenski_econt_label_weight'   => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'kg', 'package', 'method' ),
			),
			'nashenski_pigeon_label_weight'  => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'kg', 'package', 'method' ),
			),
			'nashenski_speedy_label_weight'  => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'kg', 'package', 'method' ),
			),
		),
	),
	'nashenski_rate_flat_vat'                => array(
		'kind' => 'filter',
		'args' => array( 'percent', 'country', 'courier' ),
		'old'  => array(
			'nashenski_econt_fixed_price_tax_rate'    => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'percent', 'country' ),
			),
			'nashenski_shipping_fixed_price_tax_rate' => array(
				'when' => array(
					'courier' => '*',
				),
				'args' => array( 'percent', 'country' ),
			),
			'nashenski_speedy_fixed_price_tax_rate'   => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'percent', 'country' ),
			),
		),
	),
	'nashenski_rate_locker_unavailable'      => array(
		'kind' => 'filter',
		'args' => array( 'unavailable', 'method', 'courier' ),
		'old'  => array(
			'nashenski_econt_rate_disable_aps'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'unavailable', 'method' ),
			),
			'nashenski_pigeon_rate_disable_aps' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'unavailable', 'method' ),
			),
			'nashenski_speedy_rate_disable_aps' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'unavailable', 'method' ),
			),
		),
	),
	'nashenski_rate_max_parcel_weight'       => array(
		'kind' => 'filter',
		'args' => array( 'kg', 'delivery', 'sender', 'courier' ),
		'old'  => array(
			'nashenski_speedy_max_parcel_weight' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'kg', 'delivery', 'sender' ),
			),
		),
	),
	'nashenski_rate_max_parcels'             => array(
		'kind' => 'filter',
		'args' => array( 'count', 'package', 'method', 'courier' ),
		'old'  => array(
			'nashenski_speedy_max_parcels' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'count', 'package', 'method' ),
			),
		),
	),
	'nashenski_rate_parcel_unavailable'      => array(
		'kind' => 'filter',
		'args' => array( 'unavailable', 'method', 'courier' ),
		'old'  => array(
			'nashenski_pigeon_rate_disable_packages' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'unavailable', 'method' ),
			),
		),
	),
	'nashenski_rate_request'                 => array(
		'kind' => 'filter',
		'args' => array( 'request', 'method', 'courier' ),
		'old'  => array(
			'nashenski_econt_calculate_label'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'request', 'method' ),
			),
			'nashenski_pigeon_calculate_label' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'request', 'method' ),
			),
			'nashenski_speedy_calculate_label' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'request', 'method' ),
			),
		),
	),
	'nashenski_rate_result'                  => array(
		'kind' => 'filter',
		'args' => array( 'rate', 'method', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_rate' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'rate', 'method' ),
			),
			'nashenski_econt_rate'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'rate', 'method' ),
			),
			'nashenski_pigeon_rate' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'rate', 'method' ),
			),
			'nashenski_speedy_rate' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'rate', 'method' ),
			),
		),
	),
	'nashenski_rate_started'                 => array(
		'kind' => 'action',
		'args' => array( 'method', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_rate_before_calculate' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'method' ),
			),
			'nashenski_econt_rate_before_calculate'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'method' ),
			),
			'nashenski_pigeon_rate_before_calculate' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'method' ),
			),
			'nashenski_speedy_rate_before_calculate' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'method' ),
			),
		),
	),
	'nashenski_services_ready'               => array(
		'kind' => 'action',
		'args' => array( 'commerce', 'registry' ),
		'old'  => array(
			'nashenski_before_init_classes' => array(),
		),
	),
	'nashenski_settings_areas'               => array(
		'kind' => 'filter',
		'args' => array( 'areas' ),
		'old'  => array(
			'nashenski_admin_get_tabs_items' => array(),
		),
	),
	'nashenski_settings_saved'               => array(
		'kind' => 'action',
		'args' => array( 'area' ),
		'old'  => array(
			'nashenski_admin_settings_after_save_fields' => array(),
		),
	),
	'nashenski_settings_schema'              => array(
		'kind' => 'filter',
		'args' => array( 'fields', 'area' ),
		'old'  => array(
			'nashenski_admin_nra_fields'                  => array(
				'when' => array(
					'area' => 'documents',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_abandoned_carts_fields' => array(
				'when' => array(
					'area' => 'carts',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_boxnow_fields'      => array(
				'when' => array(
					'area' => 'boxnow',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_connectix_fields'   => array(
				'when' => array(
					'area' => 'checks',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_econt_fields'       => array(
				'when' => array(
					'area' => 'econt',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_fields'             => array(
				'when' => array(
					'area' => 'modules',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_fields_fields'      => array(
				'when' => array(
					'area' => 'checkout',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_nekorekten_fields'  => array(
				'when' => array(
					'area' => 'checks',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_nepostop_fields'    => array(
				'when' => array(
					'area' => 'checks',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_pigeon_fields'      => array(
				'when' => array(
					'area' => 'pigeon',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_quick_order_fields' => array(
				'when' => array(
					'area' => 'quick_order',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_settings_speedy_fields'      => array(
				'when' => array(
					'area' => 'speedy',
				),
				'args' => array( 'fields' ),
			),
			'nashenski_admin_shipping_fields'             => array(
				'when' => array(
					'area' => 'shipping',
				),
				'args' => array( 'fields' ),
			),
		),
	),
	'nashenski_settings_sections'            => array(
		'kind' => 'filter',
		'args' => array( 'sections', 'area' ),
		'old'  => array(
			'nashenski_admin_nra_groups_titles'            => array(
				'when' => array(
					'area' => 'documents',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_boxnow_groups_titles' => array(
				'when' => array(
					'area' => 'boxnow',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_connectix_groups_titles' => array(
				'when' => array(
					'area' => 'checks',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_econt_groups_titles' => array(
				'when' => array(
					'area' => 'econt',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_groups_titles'       => array(
				'when' => array(
					'area' => 'modules',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_nepostop_groups_titles' => array(
				'when' => array(
					'area' => 'checks',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_pigeon_groups_titles' => array(
				'when' => array(
					'area' => 'pigeon',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_settings_speedy_groups_titles' => array(
				'when' => array(
					'area' => 'speedy',
				),
				'args' => array( 'sections' ),
			),
			'nashenski_admin_shipping_groups_titles'       => array(
				'when' => array(
					'area' => 'shipping',
				),
				'args' => array( 'sections' ),
			),
		),
	),
	'nashenski_tracking_check_limit'         => array(
		'kind' => 'filter',
		'args' => array( 'orders_per_run' ),
		'old'  => array(
			'nashenski_shipments_check_limit' => array(),
		),
	),
	'nashenski_tracking_check_seconds'       => array(
		'kind' => 'filter',
		'args' => array( 'seconds' ),
		'old'  => array(
			'nashenski_shipments_check_seconds' => array(),
		),
	),
	'nashenski_tracking_column'              => array(
		'kind' => 'filter',
		'args' => array( 'data', 'order' ),
		'old'  => array(
			'nashenski_column_order_shipment_status_data' => array(),
		),
	),
	'nashenski_tracking_email_ids'           => array(
		'kind' => 'filter',
		'args' => array( 'email_ids', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_emails_to_send_label_number' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'email_ids' ),
			),
			'nashenski_econt_emails_to_send_label_number'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'email_ids' ),
			),
			'nashenski_pigeon_emails_to_send_label_number' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'email_ids' ),
			),
			'nashenski_speedy_emails_to_send_label_number' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'email_ids' ),
			),
		),
	),
	'nashenski_tracking_email_text'          => array(
		'kind' => 'filter',
		'args' => array( 'text', 'order', 'link', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_track_number_text_in_email' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'text', 'order' ),
			),
			'nashenski_econt_track_number_text_in_email'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'text', 'link', 'order' ),
			),
			'nashenski_pigeon_track_number_text_in_email' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'text', 'link', 'order' ),
			),
			'nashenski_speedy_track_number_text_in_email' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'text', 'link', 'order' ),
			),
		),
	),
	'nashenski_transliteration_words'        => array(
		'kind' => 'filter',
		'args' => array( 'words' ),
		'old'  => array(
			'nashenski_transliteration_strange_words' => array(),
		),
	),
	'nashenski_vat_basket_is_digital'        => array(
		'kind' => 'filter',
		'args' => array( 'digital' ),
		'old'  => array(
			'nashenski_eu_vat_cart_has_digital_goods' => array(),
		),
	),
	'nashenski_vat_delivery_rate'            => array(
		'kind' => 'filter',
		'args' => array( 'rate', 'order' ),
		'old'  => array(
			'nashenski_order_item_shipping_vat_rate' => array(),
		),
	),
	'nashenski_vat_eu_countries'             => array(
		'kind' => 'filter',
		'args' => array( 'codes' ),
		'old'  => array(
			'nashenski_eu_vat_number_country_codes' => array(),
		),
	),
	'nashenski_vat_exempt'                   => array(
		'kind' => 'filter',
		'args' => array( 'exempt', 'valid', 'billing_country', 'shipping_country' ),
		'old'  => array(
			'nashenski_vat_number_set_is_vat_exempt' => array(),
		),
	),
	'nashenski_vat_line_rate'                => array(
		'kind' => 'filter',
		'args' => array( 'rate', 'item', 'order' ),
		'old'  => array(
			'nashenski_order_item_vat_rate' => array(),
		),
	),
	'nashenski_waybill_created'              => array(
		'kind' => 'action',
		'args' => array( 'reply', 'order', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_after_send_label' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'reply', 'order' ),
			),
			'nashenski_econt_after_send_label'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'reply', 'order' ),
			),
			'nashenski_pigeon_after_send_label' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'reply', 'order' ),
			),
			'nashenski_speedy_after_send_label' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'reply', 'order' ),
			),
		),
	),
	'nashenski_waybill_default_weight'       => array(
		'kind' => 'filter',
		'args' => array( 'kg', 'courier' ),
		'old'  => array(
			'nashenski_econt_default_weight' => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'kg' ),
			),
		),
	),
	'nashenski_waybill_draft'                => array(
		'kind' => 'filter',
		'args' => array( 'draft', 'order', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_label_before_save' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'draft', 'order' ),
			),
			'nashenski_econt_label_before_save'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'draft', 'order' ),
			),
			'nashenski_pigeon_label_before_save' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'draft', 'order' ),
			),
			'nashenski_speedy_label_before_save' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'draft', 'order' ),
			),
		),
	),
	'nashenski_waybill_min_weight'           => array(
		'kind' => 'filter',
		'args' => array( 'kg', 'courier' ),
		'old'  => array(
			'nashenski_econt_min_pack_weight'     => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'kg' ),
			),
			'nashenski_pigeon_min_package_weight' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'kg' ),
			),
			'nashenski_speedy_min_parcel_weight'  => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'kg' ),
			),
		),
	),
	'nashenski_waybill_order_price'          => array(
		'kind' => 'filter',
		'args' => array( 'price', 'order', 'payer', 'reply', 'request', 'courier' ),
		'old'  => array(
			'nashenski_admin_econt_price_for_update' => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'price', 'order', 'payer', 'reply', 'request' ),
			),
		),
	),
	'nashenski_waybill_pickup_until'         => array(
		'kind' => 'filter',
		'args' => array( 'time', 'courier' ),
		'old'  => array(
			'nashenski_speedy_pickup_until' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'time' ),
			),
		),
	),
	'nashenski_waybill_request'              => array(
		'kind' => 'filter',
		'args' => array( 'request', 'order', 'courier' ),
		'old'  => array(
			'nashenski_boxnow_create_label' => array(
				'when' => array(
					'courier' => 'boxnow',
				),
				'args' => array( 'request', 'order' ),
			),
			'nashenski_econt_create_label'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'request', 'order' ),
			),
			'nashenski_pigeon_create_label' => array(
				'when' => array(
					'courier' => 'pigeon',
				),
				'args' => array( 'request', 'order' ),
			),
			'nashenski_speedy_create_label' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'request', 'order' ),
			),
		),
	),
	'nashenski_waybill_update_request'       => array(
		'kind' => 'filter',
		'args' => array( 'request', 'order', 'courier' ),
		'old'  => array(
			'nashenski_econt_update_label'  => array(
				'when' => array(
					'courier' => 'econt',
				),
				'args' => array( 'request', 'order' ),
			),
			'nashenski_speedy_update_label' => array(
				'when' => array(
					'courier' => 'speedy',
				),
				'args' => array( 'request', 'order' ),
			),
		),
	),
);
