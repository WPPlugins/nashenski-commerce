/**
 * Coupon edit screen: the "Customer email" field shows only while the store credit box is ticked. The ids are
 * Nashenski\Coupons\Woo_Credit::FLAG and Woo_Credit::EMAIL_FIELD ("_field" is WooCommerce's row class). Loaded by
 * Nashenski\Coupons\Woo_Credit::load_script().
 */
jQuery( function ( $ ) {
	var box = $( '#_nashenski_credit' ),
		row = $( '.nashenski_credit_email_field' );

	function toggle() {
		row.toggle( box.is( ':checked' ) );
	}

	box.on( 'change', toggle );
	toggle();
} );
