<?php
/**
 * The 0.21 global functions, deprecated for the compat series: each says what replaces it and hands over.
 * Generated from docs/rewrite/16a-map.json (functions with compat: true); the next minor release deletes
 * includes/compat/. Not nashenski_init(): Nashenski Pro 0.9.5 must not boot against the renamed classes.
 *
 * @package Nashenski
 */

defined( 'ABSPATH' ) || exit;

/**
 * A plugin setting as stored (the option nashenski_settings_{group}_{name}), false when unsaved.
 *
 * @param string $group Settings group.
 * @param string $name  Setting name.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Settings::get() instead.
 */
function nashenski_get_option( $group, $name ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Settings::get()' );
	return \Nashenski\Compat\Old_Settings::get( $group, $name );
}

/**
 * Saves a plugin setting.
 *
 * @param string $group Settings group.
 * @param string $name  Setting name.
 * @param mixed  $value Value.
 * @return bool
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Settings::set() instead.
 */
function nashenski_set_option( $group, $name, $value ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Settings::set()' );
	return \Nashenski\Compat\Old_Settings::set( $group, $name, $value );
}

/**
 * The saved choice of a setting when it is one of $choices, else the first choice.
 *
 * @param string $group   Settings group.
 * @param string $name    Setting name.
 * @param array  $choices Key => label.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Settings::choice() instead.
 */
function nashenski_get_choice( $group, $name, $choices ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Settings::choice()' );
	return \Nashenski\Compat\Old_Settings::choice( $group, $name, $choices );
}

/**
 * Whether any courier is turned on.
 *
 * @return bool
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Settings::any_courier() instead.
 */
function nashenski_is_shipping_enabled() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Settings::any_courier()' );
	return \Nashenski\Core\Settings::any_courier();
}

/**
 * VAT groups of the shop setting: letter => rate.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::vat_groups() instead.
 */
function nashenski_get_vat_groups() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::vat_groups()' );
	return \Nashenski\Core\Lists::vat_groups();
}

/**
 * How a refund was paid back.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::refund_ways() instead.
 */
function nashenski_get_return_methods() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::refund_ways()' );
	return \Nashenski\Core\Lists::refund_ways();
}

/**
 * Payment types of the NRA audit file.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::payment_kinds() instead.
 */
function nashenski_get_payment_types() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::payment_kinds()' );
	return \Nashenski\Core\Lists::payment_kinds();
}

/**
 * Payment type names of the NRA audit file, by id.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::payment_kind_names() instead.
 */
function nashenski_get_payment_types_for_meta() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::payment_kind_names()' );
	return \Nashenski\Core\Lists::payment_kind_names();
}

/**
 * WooCommerce tax classes, the standard one first.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::tax_classes() instead.
 */
function nashenski_get_tax_classes() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::tax_classes()' );
	return \Nashenski\Core\Lists::tax_classes();
}

/**
 * Key => label pairs as select rows (id, orig_key, label and any extra keys).
 *
 * @param array|null $items                 Key => label.
 * @param bool       $user_value_for_id     Use the label as the id.
 * @param array      $additional_attributes Keys added to every row.
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::select_rows() instead.
 */
function nashenski_return_array_for_select( $items, $user_value_for_id = false, $additional_attributes = array() ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::select_rows()' );
	return \Nashenski\Core\Lists::select_rows( $items, $user_value_for_id, $additional_attributes );
}

/**
 * Bulgarian provinces by WooCommerce state code.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::provinces() instead.
 */
function nashenski_return_bg_states() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::provinces()' );
	return \Nashenski\Core\Lists::provinces();
}

/**
 * Choices of the "open or test before payment" courier setting.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::parcel_checks() instead.
 */
function nashenski_get_shipping_tests_options() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::parcel_checks()' );
	return \Nashenski\Core\Lists::parcel_checks();
}

/**
 * Courier names by slug.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::couriers() instead.
 */
function nashenski_couriers() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::couriers()' );
	return \Nashenski\Core\Lists::couriers();
}

/**
 * The rows of a CSV file with a header line.
 *
 * @param string $path File.
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Lists::csv_rows() instead.
 */
function nashenski_read_csv( $path ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Lists::csv_rows()' );
	return \Nashenski\Core\Lists::csv_rows( $path );
}

/**
 * The buyer's VAT number saved on an order.
 *
 * @param mixed $order Order.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::order_vat_number() instead.
 */
function nashenski_get_vat_from_order( $order ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::order_vat_number()' );
	return \Nashenski\Core\Vat::order_vat_number( $order );
}

/**
 * The VAT rate of an order's delivery.
 *
 * @param mixed $order      Order.
 * @param bool  $show_group Prefix the group letter.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::delivery_rate() instead.
 */
function nashenski_get_order_shipping_vat( $order, $show_group = false ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::delivery_rate()' );
	return \Nashenski\Core\Vat::delivery_rate( $order, $show_group );
}

/**
 * Whether a delivery line prints without VAT.
 *
 * @param mixed $item  Delivery line.
 * @param mixed $order Order or refund.
 * @return bool
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::delivery_untaxed() instead.
 */
function nashenski_shipping_has_no_vat( $item, $order ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::delivery_untaxed()' );
	return \Nashenski\Core\Vat::delivery_untaxed( $item, $order );
}

/**
 * The VAT rate of an order line.
 *
 * @param mixed $item         Line.
 * @param mixed $order        Order or refund.
 * @param bool  $show_group   Prefix the group letter.
 * @param mixed $default_rate Rate with taxes off (false: the shop's group).
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::line_rate() instead.
 */
function nashenski_get_order_item_vat_rate( $item, $order, $show_group = false, $default_rate = false ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::line_rate()' );
	return \Nashenski\Core\Vat::line_rate( $item, $order, $show_group, $default_rate );
}

/**
 * A rate with its VAT group letter, when it has one.
 *
 * @param mixed $rate Rate.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::with_group() instead.
 */
function nashenski_maybe_add_rate_group( $rate ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::with_group()' );
	return \Nashenski\Core\Vat::with_group( $rate );
}

/**
 * The VAT group letter of a rate.
 *
 * @param mixed $rate Rate.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::group_letter() instead.
 */
function nashenski_get_vat_group_from_rate( $rate ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::group_letter()' );
	return \Nashenski\Core\Vat::group_letter( $rate );
}

/**
 * A price without VAT, two decimals.
 *
 * @param mixed $price Price with VAT.
 * @param mixed $rate  Rate in percent.
 * @param bool  $force Also with taxes off.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::net_price() instead.
 */
function nashenski_tax_based_price( $price, $rate = 20, $force = false ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::net_price()' );
	return \Nashenski\Core\Vat::net_price( $price, $rate, $force );
}

/**
 * A line's total with its tax, two decimals.
 *
 * @param mixed $item Line.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::line_gross() instead.
 */
function nashenski_line_price_with_tax( $item ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::line_gross()' );
	return \Nashenski\Core\Vat::line_gross( $item );
}

/**
 * The VAT inside a price, two decimals.
 *
 * @param mixed $price Price with VAT.
 * @param mixed $rate  Rate in percent.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::vat_in() instead.
 */
function nashenski_calculate_vat_from_price( $price, $rate = 20 ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::vat_in()' );
	return \Nashenski\Core\Vat::vat_in( $price, $rate );
}

/**
 * The taxes of a delivery price, rate id => amount.
 *
 * @param mixed  $price   Price.
 * @param string $country Country code.
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::delivery_taxes() instead.
 */
function nashenski_get_shipping_rate_taxes( $price, $country = 'BG' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::delivery_taxes()' );
	return \Nashenski\Core\Vat::delivery_taxes( $price, $country );
}

/**
 * The rate of a tax class as a fraction.
 *
 * @param string $tax_class Class slug.
 * @return float|int
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::class_rate() instead.
 */
function nashenski_tax_class_rate( $tax_class ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::class_rate()' );
	return \Nashenski\Core\Vat::class_rate( $tax_class );
}

/**
 * Every tax class with its rate fraction.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::class_rates() instead.
 */
function nashenski_impossible_prices_get_tax_classes_data() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::class_rates()' );
	return \Nashenski\Core\Vat::class_rates();
}

/**
 * The tax rate fraction of the product being edited.
 *
 * @return float|int
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Vat::edited_product_rate() instead.
 */
function nashenski_impossible_prices_get_product_tax_rate() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Vat::edited_product_rate()' );
	return \Nashenski\Core\Vat::edited_product_rate();
}

/**
 * Whether a valid coupon in the cart gives free shipping.
 *
 * @return bool
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Cart::free_shipping_coupon() instead.
 */
function nashenski_has_free_shipping_coupon_in_cart() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Cart::free_shipping_coupon()' );
	return \Nashenski\Core\Cart::free_shipping_coupon();
}

/**
 * Works out the cart fees and their taxes before the cart totals.
 *
 * @param WC_Cart $cart Cart.
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Cart::settle_fees() instead.
 */
function nashenski_prime_cart_fee_totals( WC_Cart $cart ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Cart::settle_fees()' );
	\Nashenski\Core\Cart::settle_fees( $cart );
}

/**
 * The cart total the delivery prices see.
 *
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Cart::package_total() instead.
 */
function nashenski_get_package_total() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Cart::package_total()' );
	return \Nashenski\Core\Cart::package_total();
}

/**
 * The chosen rate of a package.
 *
 * @param mixed  $key     Package key.
 * @param string $rate_id Rate id.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Cart::chosen_rate() instead.
 */
function nashenski_chosen_rate( $key, $rate_id ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Cart::chosen_rate()' );
	return \Nashenski\Core\Cart::chosen_rate( $key, $rate_id );
}

/**
 * The choice a checkout picker saved in its cookie.
 *
 * @param string $name Cookie name.
 * @return array|string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Cart::picker_cookie() instead.
 */
function nashenski_courier_cookie( $name ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Cart::picker_cookie()' );
	return \Nashenski\Core\Cart::picker_cookie( $name );
}

/**
 * Saves the checkout's courier label and picker choice on the order.
 *
 * @param int    $order_id Order id.
 * @param string $courier  Courier slug.
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Cart::keep_checkout_label() instead.
 */
function nashenski_save_checkout_label( $order_id, $courier ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Cart::keep_checkout_label()' );
	\Nashenski\Core\Cart::keep_checkout_label( $order_id, $courier );
}

/**
 * A value of a courier label request.
 *
 * @param string|null $key      Request key.
 * @param mixed       $fallback Fallback.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::label() instead.
 */
function nashenski_label_request( $key = null, $fallback = '' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::label()' );
	return \Nashenski\Core\Request::label( $key, $fallback );
}

/**
 * Ends an incomplete label request (HTTP 400).
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::incomplete() instead.
 */
function nashenski_label_incomplete() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::incomplete()' );
	\Nashenski\Core\Request::incomplete();
}

/**
 * The order of a label request.
 *
 * @return WC_Order
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::label_order() instead.
 */
function nashenski_label_order() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::label_order()' );
	return \Nashenski\Core\Request::label_order();
}

/**
 * A text value of a checkout picker request.
 *
 * @param string $key      Request key.
 * @param mixed  $fallback Fallback.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::picker() instead.
 */
function nashenski_picker_request( $key, $fallback = '' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::picker()' );
	return \Nashenski\Core\Request::picker( $key, $fallback );
}

/**
 * An address with the notice nonce added.
 *
 * @param string $url Address.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::notice_url() instead.
 */
function nashenski_notice_url( $url ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::notice_url()' );
	return \Nashenski\Core\Request::notice_url( $url );
}

/**
 * A notice value from the address bar.
 *
 * @param string $key      Query key.
 * @param mixed  $fallback Fallback.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::notice_arg() instead.
 */
function nashenski_query_arg( $key, $fallback = '' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::notice_arg()' );
	return \Nashenski\Core\Request::notice_arg( $key, $fallback );
}

/**
 * A text value of the classic checkout form.
 *
 * @param string $key      Request key.
 * @param mixed  $fallback Fallback.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::checkout() instead.
 */
function nashenski_checkout_posted( $key, $fallback = '' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::checkout()' );
	return \Nashenski\Core\Request::checkout( $key, $fallback );
}

/**
 * The named fields of the "update order review" checkout form.
 *
 * @param array       $keys Field names.
 * @param string|null $form Form text to keep.
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::review_form() instead.
 */
function nashenski_order_review_data( array $keys, $form = null ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::review_form()' );
	return \Nashenski\Core\Request::review_form( $keys, $form );
}

/**
 * Keeps the form WooCommerce hands to "update order review".
 *
 * @param mixed $form Form text.
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Request::review_form() instead.
 */
function nashenski_keep_order_review_form( $form ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Request::review_form()' );
	\Nashenski\Core\Request::review_form( array(), is_string( $form ) ? $form : '' );
}

/**
 * Adds the courier's label box to the order screen.
 *
 * @param string   $slug     Courier slug.
 * @param string   $title    Title.
 * @param callable $callback Prints the box.
 *
 * @deprecated 0.23.0 Use Nashenski\Courier\Waybills::add_box() instead.
 */
function nashenski_add_courier_meta_box( $slug, $title, $callback ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Courier\Waybills::add_box()' );
	\Nashenski\Courier\Waybills::add_box( $slug, $title, $callback );
}

/**
 * Adds a private order note about a label.
 *
 * @param mixed           $order        Order.
 * @param string          $courier      Courier name.
 * @param string          $action       created, updated or deleted.
 * @param string|string[] $label_number Number or numbers.
 *
 * @deprecated 0.23.0 Use Nashenski\Courier\Waybills::add_note() instead.
 */
function nashenski_add_label_order_note( $order, $courier, $action, $label_number = '' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Courier\Waybills::add_note()' );
	\Nashenski\Courier\Waybills::add_note( $order, $courier, $action, $label_number );
}

/**
 * The waybill data of an order.
 *
 * @param int $order_id Order id.
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Courier\Waybills::waybill() instead.
 */
function nashenski_get_order_label( $order_id ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Courier\Waybills::waybill()' );
	return \Nashenski\Courier\Waybills::waybill( $order_id );
}

/**
 * The saved label of a delivery line's courier method.
 *
 * @param mixed $shipping Delivery line.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Courier\Waybills::saved_label() instead.
 */
function nashenski_get_label_data_for_shipping_method( $shipping ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Courier\Waybills::saved_label()' );
	return \Nashenski\Courier\Waybills::saved_label( $shipping );
}

/**
 * Whether the delivery address differs from the billing one.
 *
 * @param mixed $order Order.
 * @return bool
 *
 * @deprecated 0.23.0 Use Nashenski\Courier\Waybills::ships_elsewhere() instead.
 */
function nashenski_is_different_shipping_address( $order ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Courier\Waybills::ships_elsewhere()' );
	return \Nashenski\Courier\Waybills::ships_elsewhere( $order );
}

/**
 * Sends a file and ends the request: every file the plugin sends goes through here.
 *
 * @param string      $path     Temporary file.
 * @param string      $name     File name.
 * @param string      $type     Content type.
 * @param bool        $inline   Show in the browser.
 * @param string|null $contents The bytes.
 *
 * @deprecated 0.23.0 Use Nashenski\Courier\Waybills::download_send() instead.
 */
function nashenski_send_download( $path, $name, $type, $inline = false, $contents = null ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Courier\Waybills::download_send()' );
	\Nashenski\Courier\Waybills::download_send( $path, $name, $type, $inline, $contents );
}

/**
 * A Bulgarian phone number in the ten-digit form.
 *
 * @param mixed  $phone   Phone.
 * @param string $country Country code.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::phone() instead.
 */
function nashenski_format_phone( $phone, $country = 'BG' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::phone()' );
	return \Nashenski\Core\Text::phone( $phone, $country );
}

/**
 * Text a courier label takes.
 *
 * @param mixed $text       Text.
 * @param int   $max_length Most characters.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::for_label() instead.
 */
function nashenski_normalize_text_for_label( $text, $max_length = 200 ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::for_label()' );
	return \Nashenski\Core\Text::for_label( $text, $max_length );
}

/**
 * A shopper's text without web addresses.
 *
 * @param mixed $text Text.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::without_links() instead.
 */
function nashenski_strip_urls( $text ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::without_links()' );
	return \Nashenski\Core\Text::without_links( $text );
}

/**
 * A short HTML text as plain e-mail text.
 *
 * @param mixed $html HTML.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::plain() instead.
 */
function nashenski_plain_email_text( $html ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::plain()' );
	return \Nashenski\Core\Text::plain( $html );
}

/**
 * A street without its prefix.
 *
 * @param mixed $street Street.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::bare_street() instead.
 */
function nashenski_strip_street_prefix( $street ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::bare_street()' );
	return \Nashenski\Core\Text::bare_street( $street );
}

/**
 * A town without its prefix.
 *
 * @param mixed $city Town.
 * @return string|null
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::bare_town() instead.
 */
function nashenski_remove_city_prefix( $city ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::bare_town()' );
	return \Nashenski\Core\Text::bare_town( $city );
}

/**
 * A name in title case.
 *
 * @param string $text     Text.
 * @param string $encoding Encoding.
 * @return string
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::title() instead.
 */
function nashenski_title_case_bg( string $text, string $encoding = 'UTF-8' ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::title()' );
	return \Nashenski\Core\Text::title( $text, $encoding );
}

/**
 * The HTML the plugin's screens and forms may print.
 *
 * @return array
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::allowed_html() instead.
 */
function nashenski_allowed_html() {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::allowed_html()' );
	return \Nashenski\Core\Text::allowed_html();
}

/**
 * Runs a callback with the plugin's texts in a language.
 *
 * @param string   $locale   Locale.
 * @param callable $callback Callback.
 * @return mixed
 *
 * @deprecated 0.23.0 Use Nashenski\Core\Text::in_locale() instead.
 */
function nashenski_in_locale( $locale, $callback ) {
	_deprecated_function( __FUNCTION__, '0.23.0', 'Nashenski\Core\Text::in_locale()' );
	return \Nashenski\Core\Text::in_locale( $locale, $callback );
}
