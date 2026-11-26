/**
 * Shared pieces of the courier waybill boxes on the order screen: the request to admin-ajax.php,
 * small builders (input, select, button, notice, history table, label frame), the two views of a
 * box and the mount that redraws it.
 *
 * Before the waybill a box is a compact form: a three column grid, the parcels as a table and a
 * footer with the main button. After it, a summary: the number, print and track, the steps and the
 * shipment history. The texts and the steps of each box come from window.nashenskiWaybillBoxData
 * (Courier\Tracking_Steps::localize_boxes).
 *
 * Every text is written as text, never as markup.
 */
window.nashenskiWaybillBox = ( function ( $ ) {
	'use strict';

	// Read once: WordPress prints the address of admin-ajax.php on every admin page.
	var ajaxUrl = window.ajaxurl || '';
	var shared = window.nashenskiWaybillBoxData || {};

	function text( key ) {
		return ( shared.text || {} )[ key ] || '';
	}

	// A text with its %s filled in, or '' when the text or the value is missing.
	function fill( key, value ) {
		return text( key ) && value ? text( key ).replace( '%s', value ) : '';
	}

	// What the server knows about a courier's box: logo, steps, tracking page, price, currency.
	function data( courier ) {
		return ( shared.boxes || {} )[ courier ] || {};
	}

	/**
	 * A nested value as form fields PHP reads back as arrays: a[b]=1, c[0]=x.
	 * Undefined values are left out, null is an empty value, an empty object sends nothing.
	 */
	function encode( value, params, prefix ) {
		var fields = params || new URLSearchParams();

		Object.keys( value ).forEach( function ( key ) {
			var item = value[ key ];
			var name = prefix ? prefix + '[' + key + ']' : key;

			if ( item === undefined ) {
				return;
			}

			if ( item !== null && typeof item === 'object' ) {
				encode( item, fields, name );
			} else {
				fields.append( name, item === null ? '' : String( item ) );
			}
		} );

		return fields;
	}

	/**
	 * Posts an action and resolves with the decoded JSON reply. An HTTP error or a reply that is
	 * not JSON rejects.
	 */
	function post( action, fields, nonce ) {
		var body = encode( Object.assign( {}, fields, { action: action, nonce: nonce } ) );

		return fetch( ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( response.status + ' ' + response.statusText );
			}

			return response.json().then( function ( reply ) {
				var courier = action.replace( /^nashenski_tracking_refresh_/, '' );

				// "Refresh the status" also answers with the new steps: the steps bar and the header pill follow at once.
				if ( courier !== action && reply && reply.success && reply.data && reply.data.shipment ) {
					shared.boxes = shared.boxes || {};
					shared.boxes[ courier ] = Object.assign( {}, shared.boxes[ courier ], { shipment: reply.data.shipment } );
				}

				return reply;
			} );
		} );
	}

	/**
	 * An element. In attrs: class, text, value and on (event: handler) are set on the node, every
	 * other key is an attribute; null, undefined and false skip a key. Children may hold one level
	 * of lists; texts become text nodes, empty entries are skipped.
	 */
	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		var setters = {
			class: function ( value ) {
				node.className = value;
			},
			text: function ( value ) {
				node.textContent = value;
			},
			value: function ( value ) {
				node.value = value;
			},
			on: function ( handlers ) {
				Object.keys( handlers ).forEach( function ( type ) {
					node.addEventListener( type, handlers[ type ] );
				} );
			},
		};

		Object.keys( attrs || {} ).forEach( function ( key ) {
			var value = attrs[ key ];

			if ( value === null || value === undefined || value === false ) {
				return;
			}

			if ( setters.hasOwnProperty( key ) ) {
				setters[ key ]( value );
			} else {
				node.setAttribute( key, value === true ? '' : value );
			}
		} );

		[].concat.apply( [], children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( typeof child === 'object' ? child : document.createTextNode( child ) );
			}
		} );

		return node;
	}

	// Gives a control its name for screen readers (the grid shows the name beside it) and returns it.
	function named( control, name ) {
		if ( control && name ) {
			control.setAttribute( 'aria-label', name );
		}

		return control;
	}

	/**
	 * A text field that keeps obj[ key ] equal to what is typed. Typing does not redraw the box.
	 */
	function input( obj, key, opts ) {
		var options = opts || {};
		var start = obj[ key ];

		return el( 'input', {
			type: options.type || 'text',
			class: options.class,
			placeholder: options.placeholder,
			value: start === null || start === undefined ? '' : start,
			on: {
				input: function ( event ) {
					obj[ key ] = event.target.value;

					if ( options.onInput ) {
						options.onInput( obj[ key ] );
					}
				},
			},
		} );
	}

	/**
	 * A select over records. The option values are positions in the list; onChange gets the record.
	 * The empty first option can not be chosen back. node.nashenskiEnhance() makes a long list
	 * searchable with selectWoo.
	 */
	function select( options, selected, onChange, opts ) {
		var settings = opts || {};
		var shown = settings.label || 'label';
		var id = settings.trackBy || 'id';
		var records = Object.values( options || {} );
		var chosen = selected ? String( selected[ id ] ) : null;
		var node = el( 'select', { class: 'nashenski-label-select' }, [
			el( 'option', { value: '', text: settings.placeholder || '' } ),
			records.map( function ( record, at ) {
				return el( 'option', { value: String( at ), text: String( record[ shown ] ), selected: chosen !== null && String( record[ id ] ) === chosen } );
			} ),
		] );

		function pick() {
			if ( node.value !== '' ) {
				onChange( records[ node.value ] );
			}
		}

		node.addEventListener( 'change', pick );
		node.nashenskiEnhance = function () {
			if ( $.fn && $.fn.selectWoo && records.length > 8 ) {
				$( node ).selectWoo( { width: '100%', placeholder: settings.placeholder || '' } ).on( 'select2:select', pick );
			}
		};

		return node;
	}

	function button( label, cls, onClick ) {
		return el( 'button', {
			type: 'button',
			class: cls,
			text: label,
			on: {
				click: function ( event ) {
					event.preventDefault();
					onClick( event );
				},
			},
		} );
	}

	/**
	 * A button that asks first. orders-tools.js asks every [data-nashenski-confirm] on the document
	 * and stops the click on "Cancel"; the listener below comes after it and runs onClick otherwise.
	 */
	function confirmButton( label, cls, question, onClick ) {
		var node = el( 'button', { type: 'button', class: cls, text: label, 'data-nashenski-confirm': question || null } );

		node.nashenskiConfirmed = onClick;

		return node;
	}

	document.addEventListener( 'click', function ( event ) {
		var node = event.target && event.target.closest ? event.target.closest( 'button' ) : null;

		if ( node && node.nashenskiConfirmed && ! event.defaultPrevented ) {
			node.nashenskiConfirmed();
		}
	} );

	// The button under a label request with no clear answer (Waybills::print_notes): labels again, then the page reloads.
	document.addEventListener( 'click', function ( event ) {
		var node = event.target && event.target.closest ? event.target.closest( 'button[data-nashenski-checked]' ) : null;

		if ( ! node || node.disabled ) {
			return;
		}

		event.preventDefault();
		node.disabled = true;
		post( 'nashenski_waybill_checked', { waybill_order: node.getAttribute( 'data-nashenski-checked' ) }, node.getAttribute( 'data-nonce' ) ).then( function ( reply ) {
			var message = reply && reply.data && reply.data.message;

			if ( reply && reply.success ) {
				window.location.reload();
				return;
			}

			node.disabled = false;
			if ( message ) {
				node.parentNode.appendChild( errorNotice( message ) );
			}
		}, function () {
			node.disabled = false;
		} );
	} );

	/**
	 * A quiet link that copies getJSON() and then says so beside it: with the clipboard of a secure
	 * page, else through a text area that is on the page only for the copy.
	 */
	function copyButton( label, getJSON, message ) {
		var done = el( 'span', { class: 'nashenski-waybill__copied', role: 'status' } );

		function copyNow( event ) {
			var holder;

			event.preventDefault();

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( getJSON() ).then( function () {
					done.textContent = message;
				} );

				return;
			}

			holder = el( 'textarea', { value: getJSON() } );
			document.body.appendChild( holder );
			holder.select();
			document.execCommand( 'copy' );
			holder.remove();
			done.textContent = message;
		}

		return el( 'span', null, [ el( 'a', { href: '#', class: 'nashenski-waybill__copy', text: label, on: { click: copyNow } } ), ' ', done ] );
	}

	function errorNotice( message ) {
		return message ? el( 'div', { class: 'notice notice-error notice-alt inline', role: 'alert' }, [ el( 'p', { text: message } ) ] ) : null;
	}

	// The rows of the shipment history (time, details), or null when there are none.
	function statusTable( i18n, rows ) {
		function cells( tag, values ) {
			return el( 'tr', null, values.map( function ( value ) {
				return el( tag, { text: value } );
			} ) );
		}

		if ( ! rows || ! rows.length ) {
			return null;
		}

		return el( 'table', { class: 'nashenski-waybill__log' }, [
			el( 'thead', null, [ cells( 'th', [ i18n.time, i18n.details ] ) ] ),
			el( 'tbody', null, rows.map( function ( row ) {
				return cells( 'td', [ String( row.time || '' ), String( row.details || '' ) ] );
			} ) ),
		] );
	}

	// The frame follows the scheme of the page.
	function labelFrame( id, url ) {
		return el( 'iframe', { id: id, class: 'nashenski-waybill__frame', title: text( 'printLabel' ) || null, src: url.replace( /^https?:/, '' ) } );
	}

	// A grid cell around a control, so a searchable select (selectWoo adds a node beside it) stays one cell.
	function cell( control, wide ) {
		return el( 'div', { class: 'nashenski-waybill__cell' + ( wide ? ' nashenski-waybill__cell--wide' : '' ) }, [ control ] );
	}

	/**
	 * The form grid: a row is [ title, control, second control ]. Without a second control the
	 * first takes both columns; a row that is a node takes the whole width. Empty rows are skipped.
	 */
	function grid( rows ) {
		return el( 'div', { class: 'nashenski-waybill__grid' }, rows.filter( Boolean ).map( function ( row ) {
			if ( ! Array.isArray( row ) ) {
				return el( 'div', { class: 'nashenski-waybill__full' }, [ row ] );
			}

			return [ el( 'span', { class: 'nashenski-waybill__label', text: row[ 0 ] || '' } ), cell( row[ 1 ], ! row[ 2 ] ), row[ 2 ] ? cell( row[ 2 ] ) : null ];
		} ) );
	}

	// A label around its text and control: a checkbox, or a field that shares a grid cell.
	function inline( label, control ) {
		var check = control && control.type === 'checkbox';

		return el( 'label', { class: 'nashenski-waybill__inline' }, check ? [ control, ' ', label ] : [ label, ' ', control ] );
	}

	/**
	 * The parcels: one table row each (rows are lists of cells, the remove button last), the
	 * column titles above and the "Add a parcel" button below.
	 */
	function parcels( titles, rows, add ) {
		return el( 'div', { class: 'nashenski-waybill__section' }, [
			el( 'div', { class: 'nashenski-waybill__scroll' }, [
				el( 'table', { class: 'nashenski-waybill__parcels' }, [
					el( 'thead', null, [ el( 'tr', null, titles.map( function ( title ) {
						return el( 'th', { scope: 'col', text: title } );
					} ).concat( [ el( 'td' ) ] ) ) ] ),
					el( 'tbody', null, rows.map( function ( row ) {
						return el( 'tr', null, row.map( function ( content ) {
							return el( 'td', null, [ content ] );
						} ) );
					} ) ),
				] ),
			] ),
			add,
		] );
	}

	// The bar under a box: buttons on the left, one item on the right.
	function foot( start, end ) {
		return el( 'div', { class: 'nashenski-waybill__foot' }, [ start, end ? el( 'span', { class: 'nashenski-waybill__end' }, [ end ] ) : null ] );
	}

	/**
	 * Before the waybill. o.courier, o.body (nodes), o.main (the main button), o.back (a button
	 * beside it), o.copy (the copy link), o.pill ([ kind, text ]; "Not created" when left out).
	 */
	function form( o ) {
		var pill = o.pill || [ 'needs', text( 'notCreated' ) ];
		var price = fill( 'price', data( o.courier ).price );

		return el( 'div', { class: 'nashenski-waybill__form', 'data-pill': pill[ 0 ], 'data-pill-text': pill[ 1 ] }, [
			el( 'form', {
				class: 'nashenski-waybill__body',
				on: {
					submit: function ( event ) {
						event.preventDefault();
					},
				},
			}, o.body ),
			foot( [ o.main, o.back, price && ! o.back ? el( 'span', { class: 'nashenski-waybill__muted', text: price } ) : null ], o.copy ),
		] );
	}

	/**
	 * The steps of a waybill: those the server sent with the page when it is the same waybill, else
	 * the steps of a waybill just made (place: office, locker or '').
	 */
	function tracking( courier, number, place ) {
		var saved = data( courier ).shipment;
		var names = text( 'steps' ) || {};
		// As Tracking_Steps::unknown_steps(): no guessed steps for Speedy to an office or locker.
		var unknown = 'speedy' === courier && place;
		var keys = unknown ? [] : [ 'created', 'picked_up', 'on_the_way' ].concat( place ? [ 'at_' + place ] : [], [ 'delivered' ] );

		if ( saved && saved.number === String( number ) ) {
			return saved;
		}

		return {
			created: '',
			current: 0,
			back: false,
			steps: keys.map( function ( key ) {
				return { key: key, label: names[ key ] || key };
			} ),
		};
	}

	// The header pill of a waybill: going back, delivered, or the step it is at.
	function pillOf( trail ) {
		var step = trail.steps[ trail.current ] || {};

		// A saved waybill: the server's pill, the same state as the orders list.
		if ( trail.pill ) {
			return trail.pill;
		}

		if ( trail.back ) {
			return [ 'bad', text( 'goingBack' ) ];
		}

		return [ trail.current === trail.steps.length - 1 ? 'done' : 'busy', step.label || '' ];
	}

	// A sum of weights in kilograms, up to grams, or '' when there is none.
	function kilos( values ) {
		var sum = values.reduce( function ( total, value ) {
			var number = parseFloat( value );

			return total + ( isNaN( number ) ? 0 : number );
		}, 0 );

		return sum > 0 ? String( Math.round( sum * 1000 ) / 1000 ) : '';
	}

	// The muted line: created, parcels, weight, cash on delivery.
	function facts( courier, trail, known ) {
		var cash = parseFloat( known.cod ) > 0 ? known.cod + ( data( courier ).currency ? ' ' + data( courier ).currency : '' ) : '';

		return [ fill( 'created', trail.created ), fill( 'parcels', known.parcels ), fill( 'weight', known.weight ), fill( 'cod', cash ) ].filter( Boolean ).join( ' · ' );
	}

	// WooCommerce's own order action: chosen in the Order actions box, then the order is saved. Null when the box does not offer it.
	function orderAction( id ) {
		var list = document.querySelector( 'select[name="wc_order_action"]' );
		var save = list && list.form ? list.form.querySelector( 'button.save_order' ) : null;
		var offered = list && [].some.call( list.options, function ( option ) {
			return option.value === id;
		} );

		return offered && save ? function () {
			list.value = id;
			save.click();
		} : null;
	}

	/**
	 * After the waybill. o.courier; o.rows: one per waybill or parcel number, { number, sheet }
	 * where sheet() builds the paper sizes and the label frame; o.place; o.facts { parcels, weight,
	 * cod }; o.note (a muted line under the rows); o.view (kept by the courier: printing,
	 * historyOpen); o.redraw; o.history (table or null); o.refresh (button or null); o.edit
	 * (function or null); o.cancel and o.cancelText; o.copy; o.message.
	 */
	function summary( o ) {
		var trail = tracking( o.courier, o.rows[ 0 ].number, o.place );
		var pill = pillOf( trail );
		var request = data( o.courier ).pickup ? orderAction( 'nashenski_request_courier' ) : null;
		var history = o.history || o.refresh ? el( 'details', {
			class: 'nashenski-waybill__history',
			open: !! o.view.historyOpen,
			on: {
				toggle: function ( event ) {
					o.view.historyOpen = event.target.open;
				},
			},
		}, [ el( 'summary', { text: text( 'history' ) } ), o.refresh, o.history ] ) : null;

		return el( 'div', { class: 'nashenski-waybill__summary', 'data-pill': pill[ 0 ], 'data-pill-text': pill[ 1 ] }, [
			el( 'div', { class: 'nashenski-waybill__body' }, [
				o.rows.map( function ( row, at ) {
					var printing = o.view.printing === row.number;
					var track = data( o.courier ).track ? data( o.courier ).track + encodeURIComponent( row.number ) : '';

					return el( 'div', { class: 'nashenski-waybill__done' }, [
						el( 'span', { class: 'nashenski-waybill__number', text: row.number } ),
						el( 'span', { class: 'nashenski-waybill__muted', text: at ? '' : facts( o.courier, trail, o.facts ) } ),
						el( 'span', { class: 'nashenski-waybill__actions' }, [
							el( 'button', {
								type: 'button',
								class: 'button button-primary',
								'aria-expanded': printing ? 'true' : 'false',
								text: text( 'printLabel' ),
								on: {
									click: function ( event ) {
										event.preventDefault();
										o.view.printing = printing ? '' : row.number;
										o.redraw();
									},
								},
							} ),
							track && el( 'a', { class: 'button', href: track, target: '_blank', rel: 'noopener' }, [ text( 'track' ), el( 'span', { class: 'screen-reader-text', text: ' ' + text( 'newTab' ) } ) ] ),
						] ),
						printing && el( 'div', { class: 'nashenski-waybill__sheet' }, [ row.sheet() ] ),
					] );
				} ),
				o.note && el( 'p', { class: 'nashenski-waybill__muted', text: o.note } ),
				trail.steps.length > 0 && el( 'ol', { class: 'nashenski-steps' }, trail.steps.map( function ( step, at ) {
					return el( 'li', { class: at > trail.current ? null : ( trail.back ? 'is-back' : 'is-done' ), 'aria-current': at === trail.current ? 'step' : null, text: step.label } );
				} ) ),
				errorNotice( o.message ),
				history,
			] ),
			foot( [
				request && button( text( 'requestCourier' ), 'button-link', request ),
				o.edit && button( text( 'edit' ), 'button-link', o.edit ),
				o.copy,
			], confirmButton( o.cancelText, 'button-link button-link-delete', text( 'confirmCancel' ), o.cancel ) ),
		] );
	}

	// The order box header shows the courier's logo and the state pill the view put on its root.
	function title( node, courier, view ) {
		var box = node.closest ? node.closest( '.postbox' ) : null;
		var head = box ? box.querySelector( '.hndle' ) : null;
		var pill = head ? head.querySelector( '.nashenski-pill' ) : null;
		var logo = data( courier ).logo;

		if ( ! head ) {
			return;
		}

		if ( ! pill ) {
			head.classList.add( 'nashenski-waybill__title' );
			if ( logo ) {
				head.insertBefore( el( 'img', { class: 'nashenski-waybill__logo', src: logo, alt: '' } ), head.firstChild );
			}
			pill = head.appendChild( el( 'span' ) );
		}

		pill.className = 'nashenski-pill nashenski-pill--' + ( view.getAttribute( 'data-pill' ) || 'idle' );
		pill.textContent = view.getAttribute( 'data-pill-text' ) || '';
		pill.hidden = ! pill.textContent;
	}

	var CONTROLS = 'a[href], button, input, select, textarea, summary';

	// A control's name that its new copy keeps after a redraw: its kind and its label, field name or text.
	function controlName( node ) {
		return node.tagName + '|' + ( node.getAttribute( 'aria-label' ) || node.getAttribute( 'name' ) || node.textContent );
	}

	function namesakes( wrap, name ) {
		return [].filter.call( wrap.querySelectorAll( CONTROLS ), function ( node ) {
			return controlName( node ) === name;
		} );
	}

	// The focused control of the box as [ name, place among its namesakes ], or null.
	function focusOf( wrap ) {
		var node = document.activeElement;
		var combo = node && node.closest ? node.closest( '.select2-container' ) : null;

		// selectWoo's box stands for the select before it.
		node = combo ? combo.previousElementSibling : node;

		if ( ! node || node === wrap || ! wrap.contains( node ) ) {
			return null;
		}

		return [ controlName( node ), namesakes( wrap, controlName( node ) ).indexOf( node ) ];
	}

	// Focuses the new copy of that control, else the first control of the box (the old one is gone).
	function refocus( wrap, focus ) {
		var same = namesakes( wrap, focus[ 0 ] );
		var node = same[ Math.max( 0, Math.min( focus[ 1 ], same.length - 1 ) ) ] || wrap.querySelector( CONTROLS );
		var combo = node && node.nextElementSibling;

		if ( combo && combo.classList.contains( 'select2' ) && combo.querySelector( '.select2-selection' ) ) {
			node = combo.querySelector( '.select2-selection' );
		}

		if ( node ) {
			node.focus();
		}
	}

	/**
	 * Puts a box into node and draws view() in it. redraw() builds the view again, so a view keeps
	 * its state outside the page, and the focus stays on the same control; loading( on ) switches
	 * the veil of the box, and box.busy says a request runs.
	 */
	function mount( node, courier, view ) {
		var wrap = el( 'div', { class: 'nashenski-waybill nashenski-waybill--' + courier + ' ajax-container' } );
		var box = {
			redraw: function () {
				var focus = focusOf( wrap );
				var drawn = view();

				while ( wrap.firstChild ) {
					wrap.removeChild( wrap.firstChild );
				}

				wrap.appendChild( drawn );
				title( node, courier, drawn );
				[].forEach.call( wrap.querySelectorAll( 'select.nashenski-label-select' ), function ( list ) {
					if ( list.nashenskiEnhance ) {
						list.nashenskiEnhance();
					}
				} );

				if ( focus ) {
					refocus( wrap, focus );
				}
			},
			loading: function ( on ) {
				// The veil stops the mouse only: the couriers check busy so Enter pressed twice posts once.
				box.busy = on;
				wrap.setAttribute( 'data-loading', on ? 'true' : 'false' );
			},
		};

		node.appendChild( wrap );
		box.redraw();

		return box;
	}

	/**
	 * The address a print frame loads: the action with the nonce and the arguments that are not
	 * empty, and a random number so the browser never shows an older PDF.
	 */
	function printUrl( action, nonce, args ) {
		var address = ajaxUrl + '?fresh=' + Math.random() + '&action=' + action + '&nonce=' + encodeURIComponent( nonce );

		Object.keys( args || {} ).forEach( function ( key ) {
			if ( args[ key ] !== '' ) {
				address += '&' + key + '=' + encodeURIComponent( args[ key ] );
			}
		} );

		return address;
	}

	// WooCommerce draws the order items, the delivery price and the totals again.
	function reloadItems() {
		$( '#woocommerce-order-items' ).trigger( 'wc_order_items_reload' );
	}

	function copy( value ) {
		return value === undefined ? value : JSON.parse( JSON.stringify( value ) );
	}

	return {
		encode: encode,
		post: post,
		el: el,
		named: named,
		input: input,
		select: select,
		button: button,
		copyButton: copyButton,
		errorNotice: errorNotice,
		statusTable: statusTable,
		labelFrame: labelFrame,
		printUrl: printUrl,
		mount: mount,
		reloadItems: reloadItems,
		copy: copy,
		text: text,
		grid: grid,
		inline: inline,
		parcels: parcels,
		form: form,
		summary: summary,
		tracking: tracking,
		pillOf: pillOf,
		kilos: kilos,
	};
}( jQuery ) );
