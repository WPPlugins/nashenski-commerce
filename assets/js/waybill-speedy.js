/**
 * The Speedy label box on the order screen. PHP prints the mount point and window.nashenskiWaybillSpeedy
 * (Courier\Speedy\Waybill::meta_box); the shared pieces come from window.nashenskiWaybillBox (waybill-box.js).
 * Staff choose the sender, where the parcel goes and who pays, edit the parcels and make the label;
 * then the box shows its summary, from where they print, track, refresh, change or cancel it. The
 * label PDF of all parcels is shown in a frame after "Print label", in the paper size chosen above it.
 *
 * Everything the box knows lives in "state", "label" and "choice"; every redraw builds the markup again.
 */
window.nashenskiWaybillMount = window.nashenskiWaybillMount || {};
window.nashenskiWaybillMount.speedy = function () {
	'use strict';

	var mountPoint = document.getElementById( 'nashenski-waybill-speedy' );
	var page = window.nashenskiWaybillSpeedy;

	if ( ! mountPoint || ! page ) {
		return;
	}

	var L = window.nashenskiWaybillBox;
	var words = page.text;
	var failedText = ( window.nashenskiWaybillBoxText && window.nashenskiWaybillBoxText.error ) || 'Error';
	var ajaxUrl = ( window.woocommerce_admin && window.woocommerce_admin.ajax_url ) || window.ajaxurl || '';
	var SIDES = [ 'depth', 'width', 'height' ];
	// The detail fields of an address: the state key, the end of the field id, the text.
	var DETAILS = [
		[ 'streetNumber', 'street-number', words.streetNumber ],
		[ 'blockNumber', 'block-number', words.blockNumber ],
		[ 'entranceNumber', 'entrance-number', words.entranceNumber ],
		[ 'floorNumber', 'floor-number', words.floorNumber ],
		[ 'apartmentNumber', 'apartment-number', words.apartmentNumber ]
	];
	// Speedy's paper sizes; the last two ask for a sender copy with the same request field.
	var SIZES = [
		[ 'waybill_paper_usual', 'A6', 'A6' ],
		[ 'waybill_paper_4xa6', 'A4_4xA6', 'A4_4xA6' ],
		[ 'waybill_paper_a4', 'A4', 'A4' ],
		[ 'waybill_paper_a4_same_page', 'A4&awbsc=ON_SAME_PAGE', words.copySamePage ],
		[ 'waybill_paper_a4_own_page', 'A4&awbsc=ON_SINGLE_PAGE', words.copyOwnPage ]
	];
	var box;
	var waiting;
	var wanted;
	var streetHolder;

	function listOf( value ) {
		return value ? Object.values( value ) : [];
	}

	function named( id, text ) {
		return { id: id, label: text };
	}

	// The first entry a test accepts, or '' (what a select takes for "nothing chosen").
	function firstOf( entries, accepts ) {
		var found = entries.filter( accepts );

		return found.length ? found[ 0 ] : '';
	}

	function shown( value ) {
		return value === undefined || value === null ? '' : value;
	}

	function blank( value ) {
		return String( shown( value ) ).trim() === '';
	}

	var senderTypes = [ named( 'office', words.office ), named( 'address', words.address ) ];
	var deliveryTypes = [ named( 'office', words.office ), named( 'automat', words.automat ), named( 'address', words.address ) ];
	var payers = [ named( 'RECIPIENT', words.receiver ), named( 'SENDER', words.sender ), named( 'fixed', words.shopPrice ) ];
	var testChoices = listOf( page.parcelChecks );
	var senderOffices = listOf( page.sender.offices );
	var senderAddresses = listOf( page.sender.ownAddresses );
	var offices = listOf( page.offices );
	var parcelLimit = parseInt( page.parcelLimit, 10 ) || 10;
	var label = L.copy( page.waybill ) || {};
	var choice = L.copy( page.pickup ) || {};
	var toOffice = choice.type === 'office' || choice.type === 'automat';
	var saved = ( label.service && label.service.additionalServices ) || {};
	var state = {
		// PHP sends numbers as text in some places and as numbers in others, so ids are compared loosely.
		fromKind: firstOf( senderTypes, function ( entry ) {
			return entry.id == page.sender.type; // eslint-disable-line eqeqeq
		} ),
		type: firstOf( deliveryTypes, function ( entry ) {
			return entry.id == choice.type; // eslint-disable-line eqeqeq
		} ),
		office: toOffice ? firstOf( offices, function ( entry ) {
			return entry.id == choice.selectedOffice; // eslint-disable-line eqeqeq
		} ) : '',
		places: listOf( page.streets ),
		place: '',
		other: toOffice ? '' : shown( choice.other ),
		feePayer: payers[ choice.fixed_price ? 2 : ( label.payment && label.payment.courierServicePayer === 'SENDER' ? 1 : 0 ) ],
		parcelCheck: firstOf( testChoices, function ( entry ) {
			return entry.id === String( page.parcelCheck );
		} ),
		insured: saved.declaredValue && saved.declaredValue.amount !== undefined ? saved.declaredValue.amount : '',
		tracking: page.tracking || '',
		trackingLog: page.trackingLog || [],
		paper: 'A6',
		message: '',
		// The summary's print frame and history; the form is open to change the label; the label was cancelled here.
		view: {},
		editing: false,
		cancelled: false
	};

	state.fromPlace = state.fromKind && state.fromKind.id === 'office' ?
		firstOf( senderOffices, function ( entry ) {
			return String( entry.id ).toLowerCase() === String( page.sender.chosenOffice ).toLowerCase();
		} ) :
		firstOf( senderAddresses, function ( entry ) {
			// The first address of the profile has the key 0, saved as an empty setting.
			return entry.id == page.sender.chosenAddress; // eslint-disable-line eqeqeq
		} );

	if ( ! toOffice && choice.selectedAddress ) {
		state.place = firstOf( state.places, function ( entry ) {
			return entry.orig_key == choice.selectedAddress.orig_key; // eslint-disable-line eqeqeq
		} );
	}

	DETAILS.forEach( function ( detail ) {
		state[ detail[ 0 ] ] = toOffice ? '' : shown( choice[ detail[ 0 ] ] );
	} );

	// The parcels of the label; each has its three sides, empty when the label has none.
	function parcels() {
		return label.content && Array.isArray( label.content.parcels ) ? label.content.parcels : [];
	}

	function settleLabel() {
		label.content = label.content || {};
		parcels().forEach( function ( parcel ) {
			parcel.size = parcel.size || {};
			SIDES.forEach( function ( side ) {
				parcel.size[ side ] = shown( parcel.size[ side ] );
			} );
		} );
	}

	settleLabel();

	function redraw() {
		box.redraw();
	}

	// A select that keeps the chosen record in the state; its title is its name for screen readers.
	function chooser( title, entries, key, options, onOther ) {
		return L.named( L.select( entries, state[ key ], function ( entry ) {
			if ( onOther && entry.id !== state[ key ].id ) {
				onOther();
			}

			state[ key ] = entry;
			redraw();
		}, Object.assign( { placeholder: words.choose }, options ) ), title );
	}

	function senderRow() {
		var kind = state.fromKind.id;

		return [
			words.collectFrom,
			chooser( words.collectFrom, senderTypes, 'fromKind', null, function () {
				// An office is no address: the sender is chosen again for the new type.
				state.fromPlace = '';
			} ),
			( kind === 'office' && chooser( words.office, senderOffices, 'fromPlace' ) ) || ( kind === 'address' && chooser( words.address, senderAddresses, 'fromPlace' ) )
		];
	}

	function streetSelect() {
		return L.named( L.select( state.places, state.place, function ( entry ) {
			state.place = entry;
			redraw();
		}, { trackBy: 'orig_key', placeholder: words.choose } ), words.streetOrQuarter );
	}

	// Only the street list is drawn again after a search, so the search box keeps its text and focus.
	function showStreets() {
		var known = state.places.some( function ( entry ) {
			return state.place && entry.orig_key === state.place.orig_key;
		} );
		var list;

		if ( state.place && ! known ) {
			state.places = [ state.place ].concat( state.places );
		}

		list = streetSelect();
		streetHolder.textContent = '';
		streetHolder.appendChild( list );
		list.nashenskiEnhance();
	}

	function searchStreets( event ) {
		var typed = event.target.value;

		clearTimeout( waiting );
		wanted = typed;

		if ( typed === '' ) {
			return;
		}

		waiting = setTimeout( function () {
			L.post( 'nashenski_places_search_speedy', { query: typed, country: choice.country, state: choice.state, city: choice.city, postcode: choice.postcode }, page.nonce ).then( function ( reply ) {
				var found = ( reply && reply.data ) || {};

				// Only the latest search counts. Towns are the answer for a town Speedy does not know: they are no streets, and the town of an order is not changed here.
				if ( typed === wanted && ! found.cities && found.streets ) {
					state.places = listOf( found.streets );
					showStreets();
				}
			} )[ 'catch' ]( function () {} );
		}, 300 );
	}

	function detailField( detail ) {
		var input = L.input( state, detail[ 0 ], { 'class': 'input-text', placeholder: detail[ 2 ] } );

		input.id = 'nashenski-waybill-speedy-' + detail[ 1 ];

		return L.el( 'div', { 'class': 'nashenski-waybill__detail' }, [ L.el( 'label', { 'for': input.id, text: detail[ 2 ] } ), input ] );
	}

	// Where the parcel goes: the office select, or the street search and list with the door details under them.
	function receiverFields() {
		var kind = state.type.id;
		var line;

		if ( kind === 'office' || kind === 'automat' ) {
			return { control: chooser( kind === 'automat' ? words.automat : words.office, offices.filter( function ( entry ) {
				return ( entry.type === 'APT' ) === ( kind === 'automat' );
			} ), 'office', { label: 'name' } ) };
		}

		if ( kind !== 'address' ) {
			return {};
		}

		streetHolder = L.el( 'span', null, [ streetSelect() ] );
		line = L.named( L.input( choice, 'mysticQuarter', { 'class': 'input-text', placeholder: words.addressLine } ), words.addressLine );
		line.id = 'nashenski-waybill-speedy-address-line';

		return {
			control: L.el( 'div', { 'class': 'nashenski-waybill__search' }, [
				L.el( 'input', { type: 'text', placeholder: words.streetOrQuarter, on: { input: searchStreets } } ),
				streetHolder
			] ),
			// A town without a street list takes the street or quarter as a typed text.
			details: state.places.length ? L.el( 'div', { 'class': 'nashenski-waybill__address' }, DETAILS.map( detailField ) ) : [ words.addressLine, line ]
		};
	}

	function kilograms( value ) {
		var number = parseFloat( value );

		return isNaN( number ) ? '' : number.toFixed( 3 );
	}

	// Speedy charges the weight by size (cm3 / 5000) when the parcel has all three sides, else the scale weight.
	function weights( parcel ) {
		var sides = SIDES.map( function ( side ) {
			return parseFloat( parcel.size[ side ] );
		} );
		var bySize = sides.every( function ( side ) {
			return side > 0;
		} ) ? kilograms( sides[ 0 ] * sides[ 1 ] * sides[ 2 ] / 5000 ) : '';

		return [ bySize, bySize === '' ? kilograms( parcel.weight ) : bySize ];
	}

	// Parcels may come without a scale weight; the column is there when one of them has it.
	function weighed() {
		return parcels().some( function ( parcel ) {
			return parcel.weight !== undefined;
		} );
	}

	function parcelRow( parcel, position ) {
		var start = weights( parcel );
		var bySize = L.named( L.el( 'input', { type: 'number', step: '0.001', disabled: true, value: start[ 0 ] } ), words.weightBySize );
		var charged = L.named( L.el( 'input', { type: 'number', step: '0.001', disabled: true, value: start[ 1 ], 'class': 'nashenski-waybill__charged' } ), words.chargedWeight );
		var remove = L.button( words.dropParcel, 'button-link', function () {
			if ( parcels().length > 1 ) {
				parcels().splice( position, 1 );
				parcels().forEach( function ( left, at ) {
					left.seqNo = at + 1;
				} );
				redraw();
			}
		} );

		// Typing shows the new weights at once, with no redraw, so the field keeps its focus.
		function typed( holder, key, step, title ) {
			var input = L.input( holder, key, { type: 'number', onInput: function () {
				var now = weights( parcel );

				bySize.value = now[ 0 ];
				charged.value = now[ 1 ];
			} } );

			input.setAttribute( 'step', step );

			return L.named( input, title );
		}

		remove.disabled = parcels().length < 2;
		remove.setAttribute( 'aria-label', words.dropParcel + ': ' + words.parcel + ' ' + ( position + 1 ) );

		return [
			String( position + 1 ),
			typed( parcel.size, 'depth', '0.1', words.length ),
			typed( parcel.size, 'width', '0.1', words.width ),
			typed( parcel.size, 'height', '0.1', words.height ),
			weighed() && ( parcel.weight === undefined ? '' : typed( parcel, 'weight', '0.001', words.weight ) ),
			bySize,
			charged,
			remove
		].filter( function ( content ) {
			return content !== false;
		} );
	}

	function anotherParcel() {
		var first = parcels()[ 0 ];
		var added = first ? L.copy( first ) : { seqNo: 1, weight: 1 };

		if ( parcels().length >= parcelLimit ) {
			return;
		}

		delete added.id;
		label.content.parcels = parcels().concat( [ added ] );
		added.seqNo = parcels().length;
		settleLabel();
		redraw();
	}

	function reference( title, key ) {
		return L.named( L.input( label, key, { 'class': 'input-text' } ), title );
	}

	function codOf() {
		return label.service && label.service.additionalServices && label.service.additionalServices.cod;
	}

	function formBody( made ) {
		var cash = codOf();
		var receiver = receiverFields();
		var insured = L.named( L.input( state, 'insured', { type: 'number' } ), words.insuredValue );
		var add = L.button( words.anotherParcel, 'button-link nashenski-waybill__add', anotherParcel );

		add.disabled = parcels().length >= parcelLimit;

		return [
			L.grid( [
				made ? null : senderRow(),
				made ? receiver.control && [ words.deliverTo, receiver.control ] : [ words.deliverTo, chooser( words.deliverTo, deliveryTypes, 'type' ), receiver.control ],
				receiver.details,
				[ words.whoPays, chooser( words.whoPays, payers, 'feePayer' ), state.feePayer.id === 'fixed' ? L.named( L.input( choice, 'fixed_price', { type: 'number' } ), words.shopPrice ) : null ],
				page.feeNotice && state.feePayer.id === 'RECIPIENT' ? L.errorNotice( page.feeNotice ) : null
			] ),
			L.parcels(
				[ words.parcel, words.length + ' (cm)', words.width + ' (cm)', words.height + ' (cm)' ].concat( weighed() ? [ words.weight + ' (kg)' ] : [], [ words.weightBySize, words.chargedWeight ] ),
				parcels().map( parcelRow ),
				add
			),
			L.grid( [
				cash && page.payer === 'cod' ? [ words.cd, L.named( L.input( cash, 'amount', { type: 'number' } ), words.cd ), L.inline( words.insuredValue, insured ) ] : [ words.insuredValue, insured ],
				[ words.description, L.named( L.input( label.content, 'contents', { 'class': 'input-text' } ), words.description ) ],
				[ 'ref 1', reference( 'ref 1', 'ref1' ), L.inline( 'ref 2', reference( 'ref 2', 'ref2' ) ) ],
				[ words.checkBeforePaying, chooser( words.checkBeforePaying, testChoices, 'parcelCheck' ) ]
			] ),
			L.errorNotice( state.message )
		];
	}

	function copyLink() {
		return L.copyButton( words.copyJson, function () {
			return JSON.stringify( label );
		}, words.copiedJson );
	}

	// One PDF with the labels of all parcels, in the chosen size.
	function printUrl() {
		var made = state.tracking.parcels;

		if ( ! made || ! made.length ) {
			return '';
		}

		return ajaxUrl + '?fresh=' + Math.random() + '&action=nashenski_waybill_print_speedy&nonce=' + encodeURIComponent( page.nonce ) + '&parcels=' + made.map( function ( parcel ) {
			return encodeURIComponent( parcel.id );
		} ).join( '|' ) + '&size=' + state.paper;
	}

	function sizeChoice( size ) {
		return L.el( 'span', null, [
			L.el( 'input', { type: 'radio', id: size[ 0 ], name: 'waybill_paper', value: size[ 1 ], checked: size[ 1 ] === state.paper, on: { change: function () {
				var frame = document.getElementById( 'nashenski-waybill-speedy-print' );

				state.paper = size[ 1 ];

				if ( frame ) {
					frame.src = printUrl();
				}
			} } } ),
			L.el( 'label', { 'for': size[ 0 ], text: size[ 2 ] } )
		] );
	}

	// The paper sizes and the PDF, shown after "Print label".
	function sheet() {
		return L.el( 'div', null, [
			L.el( 'div', null, SIZES.map( sizeChoice ) ),
			L.labelFrame( 'nashenski-waybill-speedy-print', printUrl() )
		] );
	}

	// Speedy lists what happened oldest first; the box shows the newest on top.
	function timeline() {
		var steps = Array.isArray( state.trackingLog ) ? state.trackingLog.slice().reverse() : [];

		return L.statusTable( words, steps.map( function ( step ) {
			return {
				time: new Date( step.dateTime ).toLocaleString(),
				details: step.description + ( step.comment === undefined ? '' : ' - ' + step.comment )
			};
		} ) );
	}

	function number() {
		return String( shown( state.tracking.id ) );
	}

	// Office, locker or '' (a door), for the steps of a label made on this page.
	function place() {
		return state.type.id === 'automat' ? 'locker' : ( state.type.id === 'office' ? 'office' : '' );
	}

	function summary() {
		var cash = codOf();

		return L.summary( {
			courier: 'speedy',
			rows: [ { number: number(), sheet: sheet } ],
			place: place(),
			facts: {
				parcels: parcels().length,
				weight: L.kilos( parcels().map( function ( parcel ) {
					return weights( parcel )[ 1 ];
				} ) ),
				cod: cash && page.payer === 'cod' ? cash.amount : ''
			},
			view: state.view,
			redraw: redraw,
			history: timeline(),
			refresh: L.button( words.refreshTracking, 'button', refreshStatus ),
			edit: function () {
				state.editing = true;
				redraw();
			},
			cancel: cancelLabel,
			cancelText: words.cancelWaybill,
			copy: copyLink(),
			message: state.message
		} );
	}

	// The summary once the label exists; the form before it, and to change it.
	function view() {
		var made = !! state.tracking;

		if ( made && ! state.editing ) {
			return summary();
		}

		return L.form( {
			courier: 'speedy',
			body: formBody( made ),
			main: L.button( made ? words.changeWaybill : words.makeWaybill, 'button button-primary', sendLabel ),
			back: made && L.button( L.text( 'back' ), 'button-link', function () {
				state.editing = false;
				redraw();
			} ),
			copy: copyLink(),
			pill: made ? L.pillOf( L.tracking( 'speedy', number(), place() ) ) : ( state.cancelled && [ 'idle', L.text( 'cancelled' ) ] )
		} );
	}

	// What the server said, when it said something readable.
	function said( reply ) {
		var data = ( reply && reply.data ) || {};

		return typeof data.message === 'string' && ! blank( data.message ) ? data.message : '';
	}

	// Posts an action with the spinner on; a request that fails shows the general text.
	function ask( action, fields, onReply ) {
		if ( box.busy ) {
			return;
		}

		box.loading( true );
		state.message = '';

		L.post( action, fields, page.nonce ).then( onReply )[ 'catch' ]( function () {
			state.message = failedText;
		} ).then( function () {
			box.loading( false );
			redraw();
		} );
	}

	function sendLabel() {
		var toAddress = state.type.id === 'address' && state.places.length > 0;
		var fields = {
			type: state.type,
			sender_kind: state.fromKind ? state.fromKind.id : undefined,
			sender_place: state.fromPlace ? state.fromPlace.id : undefined,
			waybill: label,
			office: state.office,
			door_street: state.place
		};
		var filled = DETAILS.filter( function ( detail ) {
			fields[ detail[ 0 ] ] = state[ detail[ 0 ] ];

			return ! blank( state[ detail[ 0 ] ] );
		} ).length;

		if ( toAddress && ! filled ) {
			state.message = words.needAddressDetail;
			redraw();

			return;
		}

		// The one-line details of old orders have no field: once a detail field is filled, they are not sent back.
		fields.other = toAddress && filled ? '' : state.other;
		fields.fee_payer = state.feePayer;
		fields.parcel_check = state.parcelCheck;
		fields.pickup = choice;
		fields.waybill_order = page.order;
		fields.declaredValue = state.insured;

		ask( 'nashenski_waybill_create_speedy', fields, function ( reply ) {
			var data = ( reply && reply.data ) || {};

			// The label may have changed the delivery price of the order.
			L.reloadItems();

			if ( said( reply ) ) {
				state.message = said( reply );
			} else if ( data.shipmentStatus ) {
				state.tracking = L.copy( data.shipmentStatus );
				state.editing = false;
				label = L.copy( data.label ) || label;
				settleLabel();
			} else {
				state.message = failedText;
			}
		} );
	}

	function shipment() {
		return { waybill_order: page.order, shipmentStatus: state.tracking };
	}

	function refreshStatus() {
		ask( 'nashenski_tracking_refresh_speedy', shipment(), function ( reply ) {
			var rows = reply && reply.data && reply.data.trackingLog;

			if ( ! said( reply ) && Array.isArray( rows ) ) {
				state.trackingLog = rows;
			} else {
				// The rows on screen stay: no answer is no news.
				state.message = said( reply ) || failedText;
			}
		} );
	}

	function cancelLabel() {
		ask( 'nashenski_waybill_cancel_speedy', shipment(), function ( reply ) {
			if ( reply && reply.success === true && ! said( reply ) ) {
				state.tracking = '';
				state.trackingLog = [];
				state.cancelled = true;
				state.view = {};
			} else {
				// Speedy still has the shipment, so the box keeps its label.
				state.message = said( reply ) || failedText;
			}
		} );
	}

	box = L.mount( mountPoint, 'speedy', view );
};

// WooCommerce prints the box with the page, so it mounts at once; FluentCart draws it later (waybill-fluent.js).
window.nashenskiWaybillMount.speedy();
