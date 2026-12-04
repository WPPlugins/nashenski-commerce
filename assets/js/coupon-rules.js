/**
 * Classic checkout: the totals are worked out again when the payment method changes, so a coupon that does not
 * work with the new method is dropped before the customer pays. The first selection (the page opening) does not
 * refresh. Loaded after WooCommerce's checkout script by Nashenski\Coupons\Woo_Rules::refresh_on_payment().
 */
jQuery( function ( $ ) {
	var last = null;

	$( document.body ).on( 'payment_method_selected', function () {
		var now = $( 'input[name="payment_method"]:checked' ).val();

		if ( null !== last && now !== last ) {
			$( document.body ).trigger( 'update_checkout' );
		}

		last = now;
	} );
} );
