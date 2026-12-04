/**
 * Nashenski Commerce: the look of our rates at the FluentCart checkout (Checkout\Fluent_Look).
 *
 * The layout class (cards or side by side) goes on FluentCart's shipping options box; a free rate of ours says
 * "Free delivery" and a rate with a price to agree says so, where FluentCart prints 0.00; the free shipping bar
 * goes above the rate list, as on WooCommerce. Our rates are found by the rate id, never by the text. What each
 * rate is comes from the JSON in #nashenski-fluent-rates, which FluentCart's fragments renew with every list they
 * draw. FluentCart draws the list again only after an address change, so after a coupon or cart change
 * (its fluentCartCheckoutDataChanged event) this script asks for the list through FluentCart's checkout route
 * and lets FluentCart's own fragment handler put it in.
 */
( function () {
	'use strict';

	var P = window.nashenskiPickers;

	if ( ! P || ! P.lowestOffer ) {
		return;
	}

	var t = P.i18n || {};
	var RATE = /^nashenski_[a-z]+:/;
	var data = { rates: {} };
	var progress = null;

	/* Text of an element, set only when it changed: the observer below sees our own changes too. */
	function setText( node, text ) {
		if ( node.textContent !== text ) {
			node.textContent = text;
		}
	}

	/* The last JSON FluentCart put in our element; a broken one keeps the one before. */
	function read() {
		var node = document.getElementById( 'nashenski-fluent-rates' );

		try {
			data = JSON.parse( node ? node.textContent : '' ) || data;
		} catch ( e ) {}
	}

	/* "Add 23,40 € more for free shipping." with a bar, above FluentCart's rate list. */
	function showProgress( list, offer ) {
		if ( ! list || ! offer ) {
			if ( progress && progress.parentNode ) {
				progress.remove();
			}

			return;
		}

		if ( ! progress ) {
			progress = document.createElement( 'div' );
			progress.className = 'nashenski-free-progress';
			progress.appendChild( document.createElement( 'p' ) ).id = 'nashenski-free-progress-text';
			progress.appendChild( document.createElement( 'progress' ) ).setAttribute( 'aria-labelledby', 'nashenski-free-progress-text' );
		}

		var bar = progress.lastChild;

		setText( progress.firstChild, offer.left > 0 ? String( t.freeLeft || '' ).replace( '%s', offer.more ) : String( t.freeDone || '' ) );
		bar.max = offer.over;
		bar.value = Math.max( 0, offer.over - offer.left );

		if ( list.previousElementSibling !== progress ) {
			list.before( progress );
		}
	}

	function apply() {
		var shown = [];
		var list = null;

		read();

		Array.prototype.forEach.call( document.querySelectorAll( '.fct_checkout_shipping_methods' ), function ( box ) {
			if ( data.layout && ! box.classList.contains( 'nashenski-shipping--' + data.layout ) ) {
				box.classList.add( 'nashenski-shipping--' + data.layout );
			}
		} );

		Array.prototype.forEach.call( document.querySelectorAll( 'input[name="fc_shipping_method"]' ), function ( input ) {
			var rate = RATE.test( input.value ) ? data.rates[ input.value ] : null;
			var price = rate && input.labels && input.labels[ 0 ] && input.labels[ 0 ].querySelector( '.shipping-method-amount' );
			var text = rate && ( rate.asked ? ( ( P.onRequest || {} )[ rate.asked ] || {} ).short : ( rate.free ? data.free : '' ) );

			if ( price && text ) {
				setText( price, text );
				// FluentCart's "Shipping cost: 0.00" would be read instead of the text.
				price.removeAttribute( 'aria-label' );
			}

			if ( rate && rate.over > 0 ) {
				shown.push( rate );
				list = list || input.closest( '.fct_shipping_methods_list' );
			}
		} );

		showProgress( list, P.lowestOffer( shown ) );
	}

	var asked = 0;

	/* After a coupon or cart change: FluentCart's list drawn again for the cart as it is now (Fluent_Look::refresh()). */
	function refresh() {
		var helper = window.CheckoutHelper;
		var vars = window.fluentcart_checkout_vars || {};
		var nonce = ( ( window.fluentCartRestVars || {} ).rest || {} ).nonce;

		if ( ! helper || ! helper.handleFragments || ! vars.ajaxurl || ! document.querySelector( '[data-fluent-cart-checkout-page-shipping-methods-wrapper]' ) ) {
			return;
		}

		var url = vars.ajaxurl + '?action=fluent_cart_checkout_routes&fc_checkout_action=nashenski_shipping';
		// Two quick changes: only the answer to the last call goes in, an older one would bring an older list.
		var call = ++asked;

		// FluentCart's own URL builder adds what finds the cart (an instant checkout's cart hash).
		window.fetch( helper.buildUrl ? helper.buildUrl( url ).toString() : url, { headers: { 'X-WP-Nonce': nonce }, credentials: 'include' } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( call === asked && answer && answer.fragments && answer.fragments.length ) {
					helper.handleFragments( answer.fragments );
				}
			} )
			.catch( function () {} );
	}

	function start() {
		apply();
		window.addEventListener( 'fluentCartCheckoutDataChanged', refresh );
		// The list and our JSON are redrawn by FluentCart's fragments.
		new MutationObserver( apply ).observe( document.body, { childList: true, subtree: true } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
