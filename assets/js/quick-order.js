/**
 * Quick order: the form is fetched on each click and shown as chosen, with a light phone mask
 * that follows the configured Bulgarian format. The settings come from window.nashenskiQuickOrder
 * (Front_End\Quick_Order); the look is in assets/css/quick-order.css.
 */
( function () {
	'use strict';

	var cfg = window.nashenskiQuickOrder;
	var box = null;

	function close() {
		if ( ! box ) {
			return;
		}

		if ( 'function' === typeof box.close && 'DIALOG' === box.tagName ) {
			box.close();
		}

		box.remove();
		box = null;
	}

	/*
	 * The form is our own escaped fragment from the server. It is parsed in a separate document, script
	 * elements and inline event handlers are dropped, and the nodes are moved into the box. A message
	 * (a text node in a paragraph) is added as an element.
	 */
	function fill( content ) {
		box.textContent = '';

		if ( 'string' !== typeof content ) {
			box.appendChild( content );
			return;
		}

		var parsed = new DOMParser().parseFromString( content, 'text/html' );

		Array.prototype.forEach.call( parsed.body.querySelectorAll( '*' ), function ( node ) {
			if ( 'SCRIPT' === node.tagName ) {
				node.remove();
				return;
			}

			Array.prototype.slice.call( node.attributes ).forEach( function ( attr ) {
				if ( 0 === attr.name.toLowerCase().indexOf( 'on' ) ) {
					node.removeAttribute( attr.name );
				}
			} );
		} );

		while ( parsed.body.firstChild ) {
			box.appendChild( parsed.body.firstChild );
		}
	}

	function para( text ) {
		var p = document.createElement( 'p' );

		p.textContent = text;

		return p;
	}

	function closeButton() {
		var button = document.createElement( 'button' );

		button.type = 'button';
		button.className = 'button nashenski-quick-order-close';
		button.textContent = cfg.closeText;

		return button;
	}

	function post( data ) {
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams( data ) } );
	}

	function show( html, trigger ) {
		close();

		// The side panel is a dialog too: it takes the focus, keeps it inside and closes on Escape.
		if ( 'modal' === cfg.appearance || 'side' === cfg.appearance ) {
			box = document.createElement( 'dialog' );
			box.className = 'nashenski-quick-order';
			if ( 'side' === cfg.appearance ) {
				box.classList.add( 'nashenski-quick-order--side' );
			}
			// Only a click on the backdrop closes it: the empty part of the panel is the dialog too.
			box.addEventListener( 'click', function ( e ) {
				var rect = box.getBoundingClientRect();

				if ( e.target === box && ( e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom ) ) {
					close();
				}
			} );
			document.body.appendChild( box );
			fill( html );

			// A browser without modal dialogs shows it open in the page.
			if ( 'function' === typeof box.showModal ) {
				box.showModal();
			} else {
				box.setAttribute( 'open', '' );
			}
		} else {
			box = document.createElement( 'div' );
			box.className = 'nashenski-quick-order nashenski-quick-order--inline';
			fill( html );

			if ( trigger && trigger.parentNode ) {
				trigger.parentNode.insertBefore( box, trigger.nextSibling );
			} else {
				document.body.appendChild( box );
			}
		}

		var actions = box.querySelector( '.nashenski-quick-order-actions' );

		if ( ! actions ) {
			actions = document.createElement( 'p' );
			actions.className = 'nashenski-quick-order-actions';
			box.appendChild( actions );
		}

		actions.appendChild( closeButton() );

		var phone = box.querySelector( '[data-nashenski-phone]' );

		if ( phone ) {
			mask( phone );
			phone.addEventListener( 'input', function () {
				mask( phone );
			} );
		}
	}

	function mask( input ) {
		var digits = input.value.replace( /[^0-9]/g, '' );
		var dial = cfg.phoneDial || '';
		var out = '';
		var parts;

		if ( 'international' === cfg.phoneFormat ) {
			digits = digits.replace( /^00/, '' );

			var national = dial && 0 === digits.indexOf( dial ) ? digits.slice( dial.length ) : digits;

			// After the code shown first, a 0 is the national prefix, and 359 again is the code typed twice
			// (a Bulgarian number never starts with 359).
			national = national.replace( /^0+/, '' );

			if ( '359' === dial && national.length > dial.length && 0 === national.indexOf( dial ) ) {
				national = national.slice( dial.length ).replace( /^0+/, '' );
			}

			parts = national.slice( 0, 17 - dial.length ).match( /\d{1,4}/g ) || [];
			out = '+' + dial + ( parts.length ? ' ' + parts.join( ' ' ) : '' );
		} else {
			// Typed with the country code ((+359), +359 or 00359): left as typed until the code is complete, then
			// shown as the national number. A bracket before a 0, as in (0888), is a national number.
			if ( /^\s*[(+]|^\s*00/.test( input.value ) ) {
				var plus = /\+|^\s*00/.test( input.value );

				digits = digits.replace( /^00/, '' );

				if ( dial && digits.length > dial.length && 0 === digits.indexOf( dial ) ) {
					digits = digits.slice( dial.length );
				} else if ( plus || '0' !== digits.charAt( 0 ) ) {
					return;
				}
			}

			// An empty field stays empty: a 0 put there first would make the 0 the buyer types a second one.
			if ( '' !== digits ) {
				if ( '0' !== digits.charAt( 0 ) ) {
					digits = '0' + digits;
				}

				// 0888 123 456: the first four digits, then threes.
				parts = [ digits.slice( 0, 4 ) ].concat( digits.slice( 4, 14 ).match( /\d{1,3}/g ) || [] );
				out = parts.join( ' ' );
			}
		}

		if ( input.value !== out ) {
			input.value = out;
		}
	}

	document.addEventListener( 'click', function ( e ) {
		var button = e.target.closest( '.nashenski-quick-order-open' );

		if ( ! button ) {
			if ( e.target.closest( '.nashenski-quick-order-close' ) ) {
				close();
			}

			return;
		}

		e.preventDefault();

		var qty = document.querySelector( 'form.cart input.qty' );
		var data = {
			context: button.getAttribute( 'data-context' ) || 'product',
			product_id: button.getAttribute( 'data-product-id' ) || '0',
			quantity: qty ? qty.value : '1',
		};

		// The form is read now, with its own nonce in it: one printed in a cached page would be stale.
		fetch( cfg.formUrl + ( cfg.formUrl.indexOf( '?' ) < 0 ? '?' : '&' ) + new URLSearchParams( data ), {
			credentials: 'same-origin',
			headers: cfg.restNonce ? { 'X-WP-Nonce': cfg.restNonce } : {},
		} ).then( function ( reply ) {
			return reply.json();
		} ).then( function ( result ) {
			show( result && result.html ? result.html : para( result && result.message ? result.message : cfg.errorText ), button );
		} ).catch( function () {
			show( para( cfg.errorText ), button );
		} );
	} );

	// A field the browser refuses (empty, phone or email format) says why under the form, as the server's answers do.
	document.addEventListener( 'invalid', function ( e ) {
		var form = e.target.form;
		var note = form && form.closest( '.nashenski-quick-order' ) ? form.querySelector( '.nashenski-quick-order-error' ) : null;

		if ( note && ! note.dataset.field ) {
			note.textContent = e.target.validity.valueMissing || ! e.target.title ? e.target.validationMessage : e.target.title;
			note.dataset.field = e.target.name;
			window.setTimeout( function () {
				delete note.dataset.field;
			}, 0 );
		}
	}, true );

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;

		if ( ! form.closest || ! form.closest( '.nashenski-quick-order' ) ) {
			return;
		}

		e.preventDefault();

		var button = form.querySelector( 'button[type=submit]' );
		var said = form.querySelector( '.nashenski-quick-order-error' );

		if ( button ) {
			button.disabled = true;
		}

		// The answer of an earlier try does not stay while this one is sent.
		if ( said ) {
			said.textContent = '';
		}

		// The order was not placed: the button works again and the form says why.
		function fail( message ) {
			var note = form.querySelector( '.nashenski-quick-order-error' );

			if ( button ) {
				button.disabled = false;
			}

			if ( note ) {
				note.textContent = message;
			}
		}

		post( new FormData( form ) ).then( function ( reply ) {
			return reply.json();
		} ).then( function ( result ) {
			var message = result && result.data && result.data.message ? result.data.message : cfg.errorText;

			if ( result && result.success ) {
				if ( box ) {
					var actions = document.createElement( 'p' );

					fill( para( message ) );
					actions.appendChild( closeButton() );
					box.appendChild( actions );
				}

				return;
			}

			fail( message );
		} ).catch( function () {
			fail( cfg.errorText );
		} );
	} );
} )();
