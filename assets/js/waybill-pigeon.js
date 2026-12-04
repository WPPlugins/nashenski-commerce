/**
 * Pigeon Express waybill box of the order screen. PHP prints the mount point and
 * window.nashenskiWaybillPigeon (Courier\Pigeon\Waybill::print_box); the shared pieces are in
 * waybill-box.js.
 *
 * "draft" is the waybill Pigeon gets, "state" is what the staff choose and what came back. The box
 * draws itself again after every choice and every reply; typing in a field only writes the value.
 * Before the waybill the box is the form; after it, the summary.
 * The price and the payer always start from what the server sent, never from the checkout cookie.
 */
window.nashenskiWaybillMount = window.nashenskiWaybillMount || {};
window.nashenskiWaybillMount.pigeon = function () {
	'use strict';

	var L = window.nashenskiWaybillBox;
	var page = window.nashenskiWaybillPigeon;
	var mountPoint = document.getElementById( 'nashenski-waybill-pigeon' );
	var text, pickup, shop, draft, options, state, box, streetSlot, wanted, timer;

	if ( ! mountPoint || ! page ) {
		return;
	}

	text = page.text || {};
	pickup = L.copy( page.pickup ) || {};
	shop = page.sender || {};
	draft = L.copy( page.waybill );

	// PHP sends an empty waybill as an empty list.
	if ( ! draft || Array.isArray( draft ) ) {
		draft = {};
	}

	options = {
		places: [
			{ id: 'office', label: text.office },
			{ id: 'address', label: text.address },
			{ id: 'locker', label: text.locker },
		],
		payers: [
			{ id: 'receiver', label: text.receiver },
			{ id: 'sender', label: text.sender },
			// A FluentCart order keeps its checkout total: no price of the shop there.
			page.noShopPrice ? null : { id: 'fixed', label: text.shopPrice },
		].filter( Boolean ),
		// "yes" is the test before paying: the value older versions saved.
		checks: [
			{ id: 'no', label: text.no },
			{ id: 'review', label: text.reviewBeforePayment },
			{ id: 'yes', label: text.testBeforePayment },
		],
		offices: Object.values( page.offices || {} ),
		lockers: Object.values( page.lockers || {} ),
		shopOffices: Object.values( shop.offices || {} ),
	};
	options.handovers = options.places.slice( 0, 2 );

	state = {
		place: withId( options.places, pickup.type ) || {},
		handover: withId( options.handovers, shop.type ) || '',
		shopOffice: withId( options.shopOffices, shop.chosenOffice ) || '',
		shopAddress: shop.chosenAddress || '',
		office: ( pickup.type === 'office' && withId( options.offices, 'officeID-' + pickup.selectedOffice ) ) || '',
		locker: ( pickup.type === 'locker' && withId( options.lockers, 'lockerID-' + pickup.selectedLocker ) ) || '',
		streets: Object.values( page.streets || {} ),
		road: '',
		other: '',
		payer: withId( options.payers, page.flatPriceOn ? 'fixed' : draft.who_pays ) || options.payers[ 0 ],
		ownPrice: page.flatPrice === undefined ? '' : page.flatPrice,
		codTyped: false,
		// Posted as it is; the server does nothing with it yet.
		paysReturn: draft.return_at_my_expense === undefined ? '' : draft.return_at_my_expense,
		check: withId( options.checks, page.parcelCheck ) || options.checks[ 0 ],
		insured: ( draft.service_codes && draft.service_codes.declared_value ) || '',
		made: page.tracking || '',
		log: page.trackingLog || [],
		paper: '',
		frame: '',
		notice: '',
		// The summary's print frame and history; the waybill was cancelled here.
		view: {},
		cancelled: false,
	};

	if ( pickup.type === 'address' ) {
		state.road = state.streets.filter( function ( one ) {
			return pickup.selectedAddress && one.orig_key === pickup.selectedAddress.orig_key;
		} )[ 0 ] || '';
		state.other = firstSet( [ draft.delivery_address && draft.delivery_address.additional_info, pickup.streetNumber || undefined, pickup.other ] );
	}

	if ( state.made ) {
		state.frame = frameUrl();
	}

	// The record with this id; office ids differ only in case between settings and lists.
	function withId( rows, id ) {
		return rows.filter( function ( row ) {
			return String( row.id ).toLowerCase() === String( id ).toLowerCase();
		} )[ 0 ];
	}

	function firstSet( values ) {
		var set = values.filter( function ( value ) {
			return value !== undefined;
		} );

		return set.length ? set[ 0 ] : '';
	}

	function failed() {
		return ( window.nashenskiWaybillBoxText && window.nashenskiWaybillBoxText.error ) || 'Error';
	}

	function frameUrl() {
		return L.printUrl( 'nashenski_waybill_print_pigeon', page.nonce, { waybill_order: page.order, size: state.paper } );
	}

	function settle() {
		box.loading( false );
		box.redraw();
	}

	// Sends a request; the box is veiled until the answer is handled.
	function send( action, fields, done ) {
		if ( box.busy ) {
			return;
		}

		box.loading( true );
		state.notice = '';

		L.post( action, fields, page.nonce ).then( function ( reply ) {
			done( reply || {} );
			settle();
		} ).catch( function () {
			state.notice = failed();
			settle();
		} );
	}

	function create() {
		send( 'nashenski_waybill_create_pigeon', {
			type: state.place,
			sender_kind: state.handover.id,
			sender_place: state.shopOffice.id,
			sender_address: state.shopAddress,
			waybill: draft,
			office: state.office,
			locker: state.locker,
			door_street: state.road,
			other: state.other,
			fee_payer: state.payer,
			flat_price: state.ownPrice,
			paymentVersion: 1,
			// Only an amount the staff typed is final; otherwise the server counts it from the order.
			codOverride: state.codTyped ? draft.service_codes.cod_amount : undefined,
			parcel_check: state.check.id,
			returnAtMyExpense: state.paysReturn,
			pickup: pickup,
			waybill_order: page.order,
			declaredValue: state.insured,
		}, function ( reply ) {
			var got = reply.data || {};

			L.reloadItems();

			if ( got.message ) {
				state.notice = got.message;

				return;
			}

			state.made = L.copy( got.shipmentStatus ) || '';
			state.codTyped = false;
			draft = L.copy( got.label ) || draft;
			state.frame = state.made ? frameUrl() : '';
		} );
	}

	function madeFields() {
		return { waybill_order: page.order, shipmentStatus: state.made };
	}

	function track() {
		send( 'nashenski_tracking_refresh_pigeon', madeFields(), function ( reply ) {
			var got = reply.data || {};

			// The rows on screen stay unless new rows came.
			if ( Array.isArray( got.trackingLog ) ) {
				state.log = got.trackingLog;
			} else {
				state.notice = got.message || failed();
			}
		} );
	}

	function cancel() {
		send( 'nashenski_waybill_cancel_pigeon', madeFields(), function ( reply ) {
			var said = reply.data && reply.data.message;

			// The waybill stays unless the server says it is gone.
			if ( reply.success === false || said ) {
				state.notice = said || failed();

				return;
			}

			state.made = '';
			state.log = [];
			state.frame = '';
			state.cancelled = true;
			state.view = {};
		} );
	}

	function anotherParcel() {
		var all = draft.packages = draft.packages || [];
		var one = L.copy( all[ 0 ] ) || { seqNo: 1, weight: 1, length: '', width: '', height: '' };

		delete one.id;
		all.push( one );
		box.redraw();
	}

	function dropParcel( at ) {
		draft.packages.splice( at, 1 );
		draft.packages.forEach( function ( one, position ) {
			one.seqNo = position + 1;
		} );
		box.redraw();
	}

	// A number field with a step; typing writes into holder[ key ].
	function numberInput( holder, key, step, title ) {
		return L.named( L.el( 'input', {
			type: 'number',
			step: step,
			value: holder[ key ],
			on: {
				input: function ( event ) {
					holder[ key ] = event.target.value;
				},
			},
		} ), title );
	}

	// A select that writes the chosen record into state[ key ]; its title is its name for screen readers.
	function pick( title, rows, key, placeholder ) {
		return L.named( L.select( rows, state[ key ], function ( chosen ) {
			state[ key ] = chosen;
			box.redraw();
		}, placeholder === false ? {} : { placeholder: text.choose } ), title );
	}

	// Parcels may come without a weight; the column is there when one of them has it.
	function weighed() {
		return ( draft.packages || [] ).some( function ( one ) {
			return one.weight !== undefined;
		} );
	}

	function parcelRow( one, at, all ) {
		var last = all.length < 2;

		return [
			String( at + 1 ),
			numberInput( one, 'length', '0.1', text.length + ' (cm)' ),
			numberInput( one, 'width', '0.1', text.width + ' (cm)' ),
			numberInput( one, 'height', '0.1', text.height + ' (cm)' ),
			weighed() && ( one.weight === undefined ? '' : numberInput( one, 'weight', '0.001', text.weight ) ),
			L.el( 'button', {
				type: 'button',
				class: 'button-link',
				text: text.dropParcel,
				'aria-label': text.dropParcel + ': ' + text.parcelTitle + ' ' + ( at + 1 ),
				disabled: last,
				on: {
					click: function ( event ) {
						event.preventDefault();

						if ( ! last ) {
							dropParcel( at );
						}
					},
				},
			} ),
		].filter( function ( content ) {
			return content !== false;
		} );
	}

	// The streets found, with the chosen street always in the list.
	function streetList() {
		var listed = state.road && state.streets.some( function ( one ) {
			return one.id === state.road.id;
		} );

		return L.named( L.select( state.road && ! listed ? [ state.road ].concat( state.streets ) : state.streets, state.road, function ( one ) {
			state.road = one;
			box.redraw();
		}, { placeholder: text.choose } ), text.streetOrQuarter );
	}

	/**
	 * Asks for the streets that match, 300 ms after the last key. Only the answer to the latest
	 * query counts, and only streets: for a town Pigeon does not know the server answers with
	 * towns, which are no streets. The list is swapped in place, so the typing is not disturbed.
	 */
	function search( query ) {
		clearTimeout( timer );
		wanted = query;

		if ( ! query ) {
			return;
		}

		timer = setTimeout( function () {
			L.post( 'nashenski_places_search_pigeon', { query: query, state: pickup.state, city: pickup.city }, page.nonce ).then( function ( reply ) {
				var found = reply && reply.data && reply.data.streets;
				var list;

				if ( query !== wanted || ! found || typeof found !== 'object' || ! streetSlot || ! mountPoint.contains( streetSlot ) ) {
					return;
				}

				state.streets = Object.values( found );
				list = streetList();

				while ( streetSlot.firstChild ) {
					streetSlot.removeChild( streetSlot.firstChild );
				}

				streetSlot.appendChild( list );
				list.nashenskiEnhance();
			} ).catch( function () {} );
		}, 300 );
	}

	// To a door: the street search and list, and the number, block and entrance under them.
	function addressFields() {
		streetSlot = L.el( 'span', null, [ streetList() ] );

		return {
			control: L.el( 'div', { class: 'nashenski-waybill__search' }, [
				L.input( {}, 'query', {
					class: 'nashenski-street-search',
					placeholder: text.streetOrQuarter,
					onInput: function ( value ) {
						search( value.trim() );
					},
				} ),
				streetSlot,
			] ),
			details: [ text.other, L.named( L.input( state, 'other', { class: 'nashenski-waybill__address-extra', placeholder: text.other } ), text.other ) ],
		};
	}

	function copyLink() {
		return L.copyButton( text.copyJson, function () {
			return JSON.stringify( draft );
		}, text.copiedJson );
	}

	function paperChoice( id, value, title ) {
		return L.el( 'span', null, [
			L.el( 'input', { type: 'radio', name: 'waybill_paper', id: id, value: value, checked: state.paper === value } ),
			L.el( 'label', { for: id, text: title } ),
		] );
	}

	// The paper sizes and the PDF, shown after "Print label".
	function sheet() {
		return L.el( 'div', null, [
			L.el( 'div', null, [
				paperChoice( 'pigeon_waybill_paper_usual', '', text.default ),
				paperChoice( 'pigeon_waybill_paper_a4', 'a4', 'A4' ),
			] ),
			L.labelFrame( 'nashenski-waybill-pigeon-label-print', state.frame ),
		] );
	}

	function steps() {
		return ( Array.isArray( state.log ) ? state.log : [] ).slice().reverse().map( function ( step ) {
			return { time: new Date( step.created_at ).toLocaleString(), details: step.status };
		} );
	}

	function form() {
		var codes = draft.service_codes || {};
		var all = draft.packages || [];
		var insured = L.named( L.input( state, 'insured', { type: 'number' } ), text.declaredValue );
		var where = {
			office: function () {
				return { control: pick( text.office, options.offices, 'office' ) };
			},
			locker: function () {
				return { control: pick( text.locker, options.lockers, 'locker' ) };
			},
			address: addressFields,
		};
		var receiver = where[ state.place.id ] ? where[ state.place.id ]() : {};
		var shopPlace = {
			office: function () {
				return pick( text.office, options.shopOffices, 'shopOffice' );
			},
			address: function () {
				return L.named( L.input( state, 'shopAddress' ), text.address );
			},
		};
		var cod = codes.cod_amount === undefined || page.payer !== 'cod' ? null : L.named( L.input( codes, 'cod_amount', {
			type: 'number',
			onInput: function () {
				state.codTyped = true;
			},
		} ), text.cd );

		return L.form( {
			courier: 'pigeon',
			body: [
				L.grid( [
					[ text.collectFrom, pick( text.collectFrom, options.handovers, 'handover' ), shopPlace[ state.handover.id ] ? shopPlace[ state.handover.id ]() : null ],
					[ text.deliverTo, pick( text.deliverTo, options.places, 'place' ), receiver.control ],
					receiver.details,
					[ text.feePayer, pick( text.feePayer, options.payers, 'payer' ), state.payer.id === 'fixed' ? L.named( L.input( state, 'ownPrice', { type: 'number' } ), text.shopPrice ) : null ],
					page.feeNotice && state.payer.id === 'receiver' ? L.errorNotice( page.feeNotice ) : null,
				] ),
				L.parcels(
					[ text.parcelTitle, text.length + ' (cm)', text.width + ' (cm)', text.height + ' (cm)' ].concat( weighed() ? [ text.weight + ' (kg)' ] : [] ),
					all.map( parcelRow ),
					L.button( text.anotherParcel, 'button-link nashenski-waybill__add', anotherParcel )
				),
				L.grid( [
					cod ? [ text.cd, cod, L.inline( text.declaredValue, insured ) ] : [ text.declaredValue, insured ],
					[ text.note, L.named( L.input( draft, 'note' ), text.note ) ],
					[ text.reviewOrTest, pick( text.reviewOrTest, options.checks, 'check', false ), L.inline( text.returnAtMyExpense, L.el( 'input', {
						type: 'checkbox',
						class: 'checkbox',
						checked: !! state.paysReturn,
						on: {
							change: function ( event ) {
								state.paysReturn = event.target.checked;
							},
						},
					} ) ) ],
				] ),
				L.errorNotice( state.notice ),
			],
			main: L.button( text.makeWaybill, 'button button-primary', create ),
			copy: copyLink(),
			pill: state.cancelled && [ 'idle', L.text( 'cancelled' ) ],
		} );
	}

	function summary() {
		var sent = state.made.data || {};
		var codes = draft.service_codes || {};
		var packages = sent.packages || [];

		return L.summary( {
			courier: 'pigeon',
			rows: [ { number: String( sent.reference_number || '' ), sheet: sheet } ],
			// Pigeon gives the waybill and each parcel a number of its own.
			note: packages.length ? text.parcelNumbers + ': ' + packages.map( function ( one ) {
				return one.tracking_number;
			} ).join( ', ' ) : '',
			place: state.place.id === 'office' || state.place.id === 'locker' ? state.place.id : '',
			facts: {
				parcels: packages.length || ( draft.packages || [] ).length,
				weight: L.kilos( ( packages.length ? packages : draft.packages || [] ).map( function ( one ) {
					return one.weight;
				} ) ),
				cod: page.payer === 'cod' ? codes.cod_amount : '',
			},
			view: state.view,
			redraw: function () {
				box.redraw();
			},
			history: L.statusTable( text, steps() ),
			refresh: L.button( text.refreshTracking, 'button', track ),
			cancel: cancel,
			cancelText: text.cancelWaybill,
			copy: copyLink(),
			message: state.notice,
		} );
	}

	function view() {
		return state.made ? summary() : form();
	}

	// The paper radios are drawn again with the box, so one listener on the page hears them all.
	document.addEventListener( 'change', function ( event ) {
		if ( event.target && event.target.name === 'waybill_paper' ) {
			state.paper = event.target.value;
			state.frame = state.made ? frameUrl() : '';
			box.redraw();
		}
	} );

	box = L.mount( mountPoint, 'pigeon', view );
};

// WooCommerce prints the box with the page, so it mounts at once; FluentCart draws it later (waybill-fluent.js).
window.nashenskiWaybillMount.pigeon();
