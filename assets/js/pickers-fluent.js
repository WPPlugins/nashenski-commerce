/**
 * Nashenski Commerce: the office and locker picker at the FluentCart checkout.
 *
 * FluentCart prices our office and locker rates by weight (its quote cannot carry an office), so the
 * place is chosen after the rate: the shared Picker (pickers.js) opens under the chosen rate and writes
 * the courier cookie, which Place Order checks (Checkout\Fluent_Pickers). FluentCart renders the rate
 * list again after every address change, so the picker is mounted again each time; the choice is kept
 * in the browser, so nothing is lost. Address delivery uses FluentCart's own address fields; when the
 * shop turned the street field off, the street picker opens under the address rate instead, and when
 * the town or region field is off the picker asks for the town first (as on WooCommerce). What the
 * pickers choose goes into the form as hidden fields, so the order address carries it. The courier's logo
 * goes first in the label of each of our rates (nashenskiPickers.logos, as pickers.js does on WooCommerce);
 * a redrawn list gets them at once.
 */
( function () {
	'use strict';

	var P = window.nashenskiPickers;

	if ( ! P || ! P.Picker || ! window.wp || ! wp.element ) {
		return;
	}

	var h = wp.element.createElement;
	var RATE = /^nashenski_([a-z]+):(office|locker|address)$/;
	// FluentCart's type keys (Pricing\Delivery_Price::TYPES) as the picker names them.
	var LOCKER = { econt: 'automat', speedy: 'automat', pigeon: 'locker', boxnow: 'apm' };
	var ADDED = 'data-nashenski-added';
	var mounted = null;
	var lastRate = '';

	/* A field of the shop's own form (not one of our hidden fields). */
	function own( name ) {
		return document.querySelector( '[name="' + name + '"]:not([' + ADDED + '])' );
	}

	function field( name ) {
		var node = own( name );

		return node ? String( node.value || '' ) : '';
	}

	/* A hidden field of ours in the checkout form, for a field the shop turned off; '' takes it away. */
	function hidden( name, value ) {
		var node = document.querySelector( '[name="' + name + '"][' + ADDED + ']' );
		var rate = document.querySelector( 'input[name="fc_shipping_method"]' );
		var form = rate && rate.closest( 'form' );

		if ( ! value ) {
			if ( node ) {
				node.remove();
			}
			return;
		}

		if ( ! node && form ) {
			node = document.createElement( 'input' );
			node.type = 'hidden';
			node.name = name;
			node.setAttribute( ADDED, '' );
			form.appendChild( node );
		}

		if ( node ) {
			node.value = value;
		}
	}

	/* What the cookie needs, from the FluentCart form. */
	function readData() {
		var other = document.getElementById( 'ship_to_different' );
		var prefix = other && other.checked ? 'shipping_' : 'billing_';
		var payment = document.querySelector( 'input[name="_fct_pay_method"]:checked' );
		var saved = P.addresses || {};
		// A signed-in customer's saved address shows as a card: the form carries only its id.
		var card = saved[ field( prefix + 'address_id' ) ] || saved[ field( 'billing_address_id' ) ];
		var keys = { full_name: 'name' };

		function address( name ) {
			return card ? String( card[ keys[ name ] || name ] || '' ) : field( prefix + name ) || field( 'billing_' + name );
		}

		return {
			address: {
				// FluentCart asks one full name; the cookie joins the two parts anyway.
				first_name: address( 'full_name' ),
				last_name: '',
				phone: field( 'billing_phone' ) || field( 'shipping_phone' ) || address( 'phone' ),
				state: address( 'state' ),
				city: address( 'city' ),
				postcode: address( 'postcode' ),
				country: address( 'country' ) || 'BG',
				address_2: address( 'address_2' ),
			},
			payment: payment ? payment.value : '',
			company: {
				to_company: !! document.querySelector( 'input[name="is_business"]:checked' ),
				company: field( 'billing_company_name' ),
				mol: '',
				vat: field( 'fct_billing_tax_id' ),
			},
		};
	}

	/* The chosen rate and the picker it needs, or null. */
	function chosen() {
		var input = document.querySelector( 'input[name="fc_shipping_method"]:checked' );
		var match = input ? RATE.exec( input.value ) : null;

		// An address rate needs the picker only when the checkout has no street field.
		if ( ! match || ( 'address' === match[ 2 ] && ( own( 'billing_address_1' ) || own( 'shipping_address_1' ) ) ) ) {
			return null;
		}

		return {
			input: input,
			courier: match[ 1 ],
			type: 'address' === match[ 2 ] ? 'address' : ( 'office' === match[ 2 ] && 'boxnow' !== match[ 1 ] ? 'office' : LOCKER[ match[ 1 ] ] ),
		};
	}

	/* An empty street field gets the office, locker or street, so the order address says where it goes. */
	function fillAddress( text ) {
		[ 'billing_address_1', 'shipping_address_1' ].forEach( function ( name ) {
			var input = own( name );

			if ( ! input ) {
				hidden( name, text );
				return;
			}

			if ( ! text || ! input.offsetParent ) {
				return;
			}

			if ( '' === input.value || input.getAttribute( 'data-nashenski-filled' ) === input.value ) {
				input.value = text;
				input.setAttribute( 'data-nashenski-filled', text );
				// FluentCart saves its fields on change.
				input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} );
	}

	function unmount() {
		if ( mounted ) {
			mounted.root.unmount();
			mounted.node.remove();
			mounted = null;
		}
	}

	/* The courier's logo first in the label of each of our rates (prices abroad have the same ids), once. Found by the rate id, never by the text. */
	function logos() {
		var all = P.logos || {};

		Array.prototype.forEach.call( document.querySelectorAll( 'input[name="fc_shipping_method"]' ), function ( input ) {
			var match = RATE.exec( input.value );
			var label = match && all[ match[ 1 ] ] && input.labels && input.labels[ 0 ];

			// The logo is a change of the list too: the next run finds it and does nothing.
			if ( label && ! label.querySelector( '.nashenski-courier-logo' ) ) {
				var img = document.createElement( 'img' );

				img.className = 'nashenski-courier-logo nashenski-courier-logo--' + match[ 1 ];
				img.src = all[ match[ 1 ] ];
				img.alt = '';
				img.setAttribute( 'aria-hidden', 'true' );
				img.decoding = 'async';
				label.insertBefore( img, label.firstChild );
			}
		} );
	}

	function mount() {
		logos();

		var rate = chosen();

		if ( ! rate ) {
			unmount();
			// Another rate: no place of ours goes on the order.
			hidden( 'billing_address_1', '' );
			hidden( 'shipping_address_1', '' );
			lastRate = '';
			return;
		}

		var item = rate.input.closest( '.fct_shipping_methods_item' ) || rate.input.parentElement;

		// Another rate: the place chosen for the last one does not go on the order.
		if ( lastRate !== rate.input.value ) {
			hidden( 'billing_address_1', '' );
			hidden( 'shipping_address_1', '' );
			lastRate = rate.input.value;
		}

		// A new list, or another rate: a new holder under the chosen rate.
		if ( mounted && ( mounted.rate !== rate.input.value || ! document.body.contains( mounted.node ) || mounted.node.previousElementSibling !== item ) ) {
			unmount();
		}

		if ( ! mounted ) {
			var node = document.createElement( 'div' );

			node.className = 'nashenski-company__fields nashenski-fluent-picker';
			item.after( node );
			mounted = { node: node, rate: rate.input.value, root: wp.element.createRoot( node, { identifierPrefix: 'nashenski-fc-' } ) };
		}

		var data = readData();

		mounted.root.render( h( P.Picker, {
			courier: rate.courier,
			type: rate.type,
			data: data,
			// Without a town or region field the picker asks for the town (P.townPicker, Fluent_Pickers::town_picker()).
			hasTown: !! ( data.address.city && data.address.state ),
			// The price does not depend on the place: nothing to quote again.
			refresh: function () {},
			onChoice: fillAddress,
			onTown: function ( town ) {
				[ 'billing_state', 'shipping_state' ].forEach( function ( name ) {
					if ( ! own( name ) ) {
						hidden( name, town.state || '' );
					}
				} );
			},
		} ) );
	}

	var timer = null;

	function schedule() {
		window.clearTimeout( timer );
		timer = window.setTimeout( mount, 50 );
	}

	function start() {
		schedule();

		document.addEventListener( 'change', function ( e ) {
			if ( e.target.closest && ! e.target.closest( '.nashenski-fluent-picker' ) ) {
				schedule();
			}
		} );

		new MutationObserver( function ( records ) {
			for ( var i = 0; i < records.length; i++ ) {
				var target = records[ i ].target;

				// Changes inside our own picker do not need a new mount.
				if ( ! ( target.closest && target.closest( '.nashenski-fluent-picker' ) ) ) {
					// A redrawn list gets its logos at once, not 50 ms later.
					logos();
					schedule();
					return;
				}
			}
		} ).observe( document.querySelector( '.fct_checkout_shipping_methods' ) || document.body, { childList: true, subtree: true } );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
