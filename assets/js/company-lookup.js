/**
 * Nashenski Commerce: company details from the register at checkout (Checkout\Company_Lookup).
 *
 * When the EIK field holds 9 or 13 digits (BG in front is fine), the route nashenski/v1/company is asked
 * and each company field is filled when it is empty or still holds what the last lookup put there, so a
 * customer's own text stays. One quiet line under the EIK field says what happened; nothing here ever
 * stops the order. Classic WooCommerce and FluentCart fields are read and written in the page; the block
 * checkout's fields live in its checkout store (wc/store/checkout additional fields, WooCommerce 8.9+).
 */
( function () {
	'use strict';

	var C = window.nashenskiCompanyLookup;

	if ( ! C || ! window.fetch ) {
		return;
	}

	// Which field takes each part of the reply, per checkout; on FluentCart the company fields of Checkout\Fluent_Company.
	var FIELDS = {
		classic: { eik: 'billing_nashenski_company_id', name: 'billing_company', mol: 'billing_nashenski_manager', city: 'billing_nashenski_company_town', address: 'billing_nashenski_company_address', vat: 'billing_vat_number' },
		block: { eik: 'nashenski/company-eik', name: 'nashenski/company-name', mol: 'nashenski/company-mol', city: 'nashenski/company-settlement', address: 'nashenski/company-address', vat: 'nashenski/company-vat' },
		fluent: { eik: 'billing_legal_registration_id', name: 'billing_company_name', mol: 'nashenski_manager', city: 'nashenski_company_town', address: 'nashenski_company_address', vat: 'fct_billing_tax_id' },
	}[ C.mode ];
	var STORE = 'wc/store/checkout';
	var filled = {};
	var asked = '';
	var timer = null;

	if ( ! FIELDS || ( 'block' === C.mode && ! ( window.wp && wp.data && wp.data.select( STORE ) ) ) ) {
		return;
	}

	function isEik( node ) {
		return 'block' === C.mode ? /nashenski[\/-]company-eik$/.test( node.id || '' ) : node.name === FIELDS.eik;
	}

	function read( name ) {
		if ( 'block' === C.mode ) {
			return String( ( wp.data.select( STORE ).getAdditionalFields() || {} )[ name ] || '' );
		}

		var node = document.querySelector( '[name="' + name + '"]' );

		return node ? String( node.value || '' ).trim() : null;
	}

	function write( name, value ) {
		if ( 'block' === C.mode ) {
			var change = {};

			change[ name ] = value;
			wp.data.dispatch( STORE ).setAdditionalFields( change );

			return;
		}

		var node = document.querySelector( '[name="' + name + '"]' );

		node.value = value;
		// WooCommerce and FluentCart save and re-check fields on these.
		node.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		node.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	function fill( company ) {
		Object.keys( FIELDS ).forEach( function ( part ) {
			var now = 'eik' === part || ! company[ part ] ? null : read( FIELDS[ part ] );

			if ( null === now ) {
				return;
			}

			if ( '' === now || now === filled[ part ] ) {
				write( FIELDS[ part ], company[ part ] );
				filled[ part ] = company[ part ];
			}
		} );
	}

	function say( input, text ) {
		var holder = input.closest( '.form-row, .wc-block-components-text-input, [data-fct-field]' ) || input.parentNode;
		var line = holder.querySelector( '.nashenski-company-lookup' );

		if ( ! line ) {
			// Inside the field's own box, so it goes when the field is hidden or drawn again.
			line = document.createElement( 'span' );
			line.className = 'nashenski-company-lookup';
			line.setAttribute( 'role', 'status' );
			holder.appendChild( line );
		}

		line.textContent = text;
	}

	function ask( input ) {
		var id = String( input.value || '' ).replace( /\s+/g, '' ).toUpperCase().replace( /^BG/, '' );

		if ( ! /^(\d{9}|\d{13})$/.test( id ) || id === asked ) {
			return;
		}

		asked = id;
		say( input, '' );

		fetch( C.url + ( C.url.indexOf( '?' ) < 0 ? '?' : '&' ) + 'id=' + encodeURIComponent( id ) + '&_wpnonce=' + encodeURIComponent( C.nonce ), {
			credentials: 'same-origin',
		} )
			.then( function ( response ) {
				return response.json().then( function ( body ) {
					return { ok: response.ok, body: body || {} };
				} );
			} )
			.then( function ( result ) {
				// The customer typed another EIK meanwhile.
				if ( id !== asked ) {
					return;
				}

				if ( result.ok && result.body.company ) {
					fill( result.body.company );
				}

				say( input, result.body.message || C.unavailable );
			} )
			.catch( function () {
				if ( id === asked ) {
					say( input, C.unavailable );
				}
			} );
	}

	function onType( event ) {
		var input = event.target;

		if ( ! input || 'INPUT' !== input.tagName || ! isEik( input ) ) {
			return;
		}

		clearTimeout( timer );

		if ( 'focusout' === event.type ) {
			ask( input );
		} else {
			timer = setTimeout( function () {
				ask( input );
			}, 700 );
		}
	}

	document.addEventListener( 'input', onType );
	document.addEventListener( 'focusout', onType );
} )();
