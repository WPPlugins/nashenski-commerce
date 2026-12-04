/**
 * The Econt label box on the order screen. PHP prints the mount point and window.nashenskiWaybillEcont
 * (Courier\Econt\Waybill::meta_box); the shared pieces come from window.nashenskiWaybillBox (waybill-box.js).
 * Staff choose the sender, the delivery and the services, edit the packs, and make the label; then
 * the box shows its summary, from where they print, track, refresh, change or cancel it. Econt's
 * PDF is shown in a frame after "Print label"; its address goes through
 * window.nashenskiCourierPdf (courier-pdf.js) first.
 *
 * Everything the box knows lives in "state" and "label"; every redraw builds the markup again.
 */
window.nashenskiWaybillMount = window.nashenskiWaybillMount || {};
window.nashenskiWaybillMount.econt = function () {
	'use strict';

	var mountPoint = document.getElementById( 'nashenski-waybill-econt' );
	var page = window.nashenskiWaybillEcont;

	if ( ! mountPoint || ! page ) {
		return;
	}

	var L = window.nashenskiWaybillBox;
	var words = page.text;
	var failedText = ( window.nashenskiWaybillBoxText && window.nashenskiWaybillBoxText.error ) || 'Error';
	var DETAILS = [ 'blockNumber', 'entranceNumber', 'floorNumber', 'apartmentNumber' ];
	// Econt event type => the end of its icon's name on ee.econt.com (trace_ and this).
	var ICONS = {
		office: 'office',
		prepared: 'office',
		courier_direction: 'line',
		courier: 'courier',
		client: 'ok',
		'return': 'return'
	};
	var box;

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

	function lower( value ) {
		return String( value === undefined || value === null ? '' : value ).toLowerCase();
	}

	function blank( value ) {
		return String( value === undefined || value === null ? '' : value ).trim() === '';
	}

	function hasDetails( source ) {
		return DETAILS.some( function ( key ) {
			return ! blank( source[ key ] );
		} );
	}

	var saved = page.pickup ? L.copy( page.pickup ) : {};
	var label = page.waybill && ! Array.isArray( page.waybill ) ? L.copy( page.waybill ) : {};
	var sender = page.sender || {};
	var deliveryTypes = [ named( 'office', words.office ), named( 'automat', words.automat ), named( 'address', words.address ) ];
	var senderTypes = [ named( 'office', words.office ), named( 'address', words.address ) ];
	var payers = [ named( 'buyer', words.receiver ), named( 'sender', words.sender ), named( 'fixed', words.shopPrice ) ];
	var parcelKinds = listOf( page.parcelKinds );
	var testChoices = listOf( page.parcelChecks );
	var senderOffices = listOf( sender.offices );
	var senderAddresses = listOf( sender.ownAddresses );
	var receiverOffices = listOf( page.offices );
	var streets = listOf( page.streets );
	// The label already names the receiver office and the sender: they fill what the saved choice
	// or the sender setting leave empty (an order with no saved choice, a sender setting no select knows).
	var officeCode = blank( saved.selectedOffice ) ? label.receiverOfficeCode : saved.selectedOffice;
	var labelOffice = firstOf( receiverOffices, function ( entry ) {
		return ! blank( officeCode ) && String( entry.code ) === String( officeCode );
	} );
	var labelKind = label.receiverDeliveryType === 'door' ? 'address' : ( labelOffice ? ( labelOffice.isAPS ? 'automat' : 'office' ) : '' );
	var kind = saved.type || labelKind;
	var toOffice = kind === 'office' || kind === 'automat';
	var senderKind = sender.type === 'office' || sender.type === 'address' ? sender.type :
		( ! blank( label.senderOfficeCode ) ? 'office' : ( label.senderAddress ? 'address' : '' ) );
	var senderOffice = blank( label.senderOfficeCode ) ? sender.chosenOffice : 'officeID-' + label.senderOfficeCode;

	// PHP sends an empty services list as [], which cannot hold named values.
	if ( ! label.services || Array.isArray( label.services ) ) {
		label.services = {};
	}

	var state = {
		fromKind: firstOf( senderTypes, function ( entry ) {
			return entry.id === senderKind;
		} ),
		type: firstOf( deliveryTypes, function ( entry ) {
			return entry.id === kind;
		} ),
		office: toOffice ? labelOffice : '',
		place: toOffice ? '' : firstOf( streets, function ( entry ) {
			return !! saved.selectedAddress && entry.id === saved.selectedAddress.id;
		} ),
		streetNumber: toOffice ? '' : saved.streetNumber || '',
		other: toOffice ? '' : saved.other || '',
		parcelKind: firstOf( parcelKinds, function ( entry ) {
			return lower( entry.id ) === lower( label.shipmentType );
		} ),
		feePayer: payers[ label.paymentReceiverAmount ? 2 : ( label.paymentReceiverMethod ? 0 : 1 ) ],
		parcelCheck: firstOf( testChoices, function ( entry ) {
			return entry.id === page.parcelCheck;
		} ),
		insured: label.services.declaredValueAmount || '',
		// A label made with partial delivery keeps it when it is changed.
		allowPartial: label.partialDelivery === true || label.partialDelivery === 'true',
		invoiceRef: !! page.invoiceAsReference,
		paper: '10x9',
		tracking: page.tracking || '',
		message: '',
		// The summary's print frame and history; the form is open to change the label; the label was cancelled here.
		view: {},
		editing: false,
		cancelled: false
	};

	state.fromPlace = state.fromKind && state.fromKind.id === 'office' ?
		firstOf( senderOffices, function ( entry ) {
			return lower( entry.id ) === lower( senderOffice );
		} ) :
		firstOf( senderAddresses, function ( entry ) {
			// The address ids are numbers, the saved setting a string.
			return ! blank( sender.chosenAddress ) && String( entry.id ) === String( sender.chosenAddress );
		} );

	DETAILS.forEach( function ( key ) {
		state[ key ] = toOffice ? '' : saved[ key ] || '';
	} );

	if ( state.invoiceRef && ! label.services.invoiceNum ) {
		label.services.invoiceNum = page.invoiceReference;
	}

	// A label from before packs existed, or an imported waybill, gets one pack from its old size keys.
	function settlePacks() {
		if ( ! Array.isArray( label.packs ) || ! label.packs.length ) {
			label.packs = [ {
				width: label.shipmentDimensionsW || '20',
				height: label.shipmentDimensionsH || '20',
				length: label.shipmentDimensionsL || '20',
				weight: label.weight || 1
			} ];
		}

		label.packCount = label.packs.length;
	}

	settlePacks();

	function printLink() {
		var held = state.tracking && state.tracking.label;

		return window.nashenskiCourierPdf ? window.nashenskiCourierPdf.url( held ? held.pdfURL : '', state.paper ) : '';
	}

	function redraw() {
		box.redraw();
	}

	// A select that keeps the chosen record in the state; its title is its name for screen readers.
	function chooser( title, entries, key, options, beforeChange ) {
		var settings = Object.assign( { placeholder: words.choose }, options );

		return L.named( L.select( entries, state[ key ], function ( entry ) {
			if ( beforeChange ) {
				beforeChange( entry );
			}

			state[ key ] = entry;
			redraw();
		}, settings ), title );
	}

	function numberInput( holder, key, step, title ) {
		var input = L.named( L.input( holder, key, { type: 'number' } ), title );

		if ( step ) {
			input.setAttribute( 'step', step );
		}

		return input;
	}

	function senderRow() {
		var ofOffice = state.fromKind && state.fromKind.id === 'office';
		var ofAddress = state.fromKind && state.fromKind.id === 'address';

		return [
			words.collectFrom,
			chooser( words.collectFrom, senderTypes, 'fromKind', null, function ( entry ) {
				// The chosen office or address belongs to the old type.
				if ( entry.id !== state.fromKind.id ) {
					state.fromPlace = '';
				}
			} ),
			( ofOffice && chooser( words.office, senderOffices, 'fromPlace' ) ) || ( ofAddress && chooser( words.address, senderAddresses, 'fromPlace' ) ),
		];
	}

	function detailField( key, idPart ) {
		var id = 'nashenski-waybill-econt-' + idPart;
		var input = L.input( state, key, { 'class': 'input-text', placeholder: words[ key ] } );

		input.setAttribute( 'id', id );

		return L.el( 'div', { 'class': 'nashenski-waybill__detail' }, [
			L.el( 'label', { 'for': id, text: words[ key ] } ),
			input
		] );
	}

	// Where the parcel goes: the office or street select, and the door details under it.
	function receiverFields() {
		var kind = state.type ? state.type.id : '';
		var ofStreet = state.place && state.place.type === 'streets';

		if ( kind === 'office' || kind === 'automat' ) {
			return { control: chooser( kind === 'automat' ? words.automat : words.office, receiverOffices.filter( function ( entry ) {
				return entry.isAPS === ( kind === 'automat' );
			} ), 'office', { label: 'name' } ) };
		}

		if ( kind !== 'address' ) {
			return {};
		}

		return {
			control: chooser( words.streetOrQuarter, streets, 'place', null, function ( entry ) {
				// The number and the details belong to the street that was chosen before.
				if ( state.place && entry.id !== state.place.id ) {
					state.streetNumber = '';
					state.other = '';
					DETAILS.forEach( function ( key ) {
						state[ key ] = '';
					} );
				}
			} ),
			details: state.place && state.place.type && L.el( 'div', {
				'class': 'nashenski-waybill__address' + ( ofStreet ? '' : ' nashenski-waybill__address--four' )
			}, [
				ofStreet && detailField( 'streetNumber', 'street-number' ),
				detailField( 'blockNumber', 'block-number' ),
				detailField( 'entranceNumber', 'entrance-number' ),
				detailField( 'floorNumber', 'floor-number' ),
				detailField( 'apartmentNumber', 'apartment-number' )
			] )
		};
	}

	function parcelRow( parcel, position ) {
		var remove = L.button( words.dropParcel, 'button-link', function () {
			if ( label.packs.length > 1 ) {
				label.packs.splice( position, 1 );
				label.packCount = label.packs.length;
				redraw();
			}
		} );

		remove.setAttribute( 'aria-label', words.dropParcel + ': ' + words.parcel + ' ' + ( position + 1 ) );

		if ( label.packs.length < 2 ) {
			remove.setAttribute( 'disabled', '' );
		}

		return [
			String( position + 1 ),
			numberInput( parcel, 'length', '0.1', words.length + ' (cm)' ),
			numberInput( parcel, 'width', '0.1', words.width + ' (cm)' ),
			numberInput( parcel, 'height', '0.1', words.height + ' (cm)' ),
			numberInput( parcel, 'weight', '0.001', words.weight ),
			remove
		];
	}

	function anotherParcel() {
		label.packs.push( label.packs.length ? L.copy( label.packs[ 0 ] ) : { width: '20', height: '20', length: '20', weight: 1 } );
		label.packCount = label.packs.length;
		redraw();
	}

	function partialField() {
		return L.inline( words.allowPartial, L.el( 'input', {
			type: 'checkbox',
			'class': 'checkbox',
			checked: state.allowPartial,
			on: {
				change: function ( event ) {
					state.allowPartial = !! event.target.checked;
				}
			}
		} ) );
	}

	function formBody( made ) {
		var payer = state.feePayer ? state.feePayer.id : '';
		var receiver = receiverFields();
		var insured = numberInput( state, 'insured', '', words.insuredValue );

		return [
			L.grid( [
				! made && senderRow(),
				made ? receiver.control && [ words.deliverTo, receiver.control ] : [ words.deliverTo, chooser( words.deliverTo, deliveryTypes, 'type' ), receiver.control ],
				receiver.details,
				[ L.text( 'service' ), chooser( words.parcelKind, parcelKinds, 'parcelKind' ), chooser( words.whoPays, payers, 'feePayer' ) ],
				page.feeNotice && payer === 'buyer' && L.errorNotice( page.feeNotice ),
				payer === 'fixed' && [ words.shopPrice, numberInput( label, 'paymentReceiverAmount', '', words.shopPrice ) ]
			] ),
			L.parcels(
				[ words.parcel, words.length + ' (cm)', words.width + ' (cm)', words.height + ' (cm)', words.weight + ' (kg)' ],
				label.packs.map( parcelRow ),
				L.button( words.anotherParcel, 'button-link nashenski-waybill__add', anotherParcel )
			),
			L.grid( [
				page.payer === 'cod' ? [ words.cd, numberInput( label.services, 'cdAmount', '', words.cd ), L.inline( words.insuredValue, insured ) ] : [ words.insuredValue, insured ],
				[ words.description, L.named( L.input( label, 'shipmentDescription', {} ), words.description ) ],
				state.invoiceRef && [ words.invoiceAsRef, L.named( L.input( label.services, 'invoiceNum', {} ), words.invoiceAsRef ) ],
				// The server takes partial delivery only with "review and test", and never with an invoice number.
				[ words.checkBeforePaying, chooser( words.checkBeforePaying, testChoices, 'parcelCheck' ), ! state.invoiceRef && state.parcelCheck && state.parcelCheck.id === 'test' && partialField() ]
			] ),
			L.errorNotice( state.message )
		];
	}

	function copyLink() {
		return L.copyButton( words.copyJson, function () {
			return JSON.stringify( label );
		}, words.copiedJson );
	}

	function sizeChoice( id, value, text ) {
		return L.el( 'span', null, [
			L.el( 'input', { id: id, type: 'radio', name: 'waybill_paper', value: value, checked: value === state.paper } ),
			L.el( 'label', { 'for': id, text: text } )
		] );
	}

	// The paper sizes and Econt's PDF, shown after "Print label".
	function sheet() {
		return L.el( 'div', null, [
			L.el( 'div', null, [
				sizeChoice( 'waybill_paper_usual', '', words[ 'default' ] ),
				sizeChoice( 'waybill_paper_10x9', '10x9', '10x9' ),
				sizeChoice( 'waybill_paper_10x15', '10x15', '10x15' )
			] ),
			L.labelFrame( 'nashenski-waybill-econt-label-print', printLink() )
		] );
	}

	// Day/month/year hours:minutes:seconds in the browser's time zone, as Econt's own tracking page writes it.
	function clock( milliseconds ) {
		var moment = new Date( Number( milliseconds ) );
		var two = function ( part ) {
			return ( part < 10 ? '0' : '' ) + part;
		};

		if ( isNaN( moment.getTime() ) ) {
			return '';
		}

		return moment.getDate() + '/' + ( moment.getMonth() + 1 ) + '/' + moment.getFullYear() + ' ' +
			moment.getHours() + ':' + two( moment.getMinutes() ) + ':' + two( moment.getSeconds() );
	}

	// Econt lists the oldest event first; the newest goes on top. The middle column is an icon, so
	// this is not the shared status table.
	function timeline() {
		var held = state.tracking && state.tracking.label;
		var events = held && Array.isArray( held.trackingEvents ) ? held.trackingEvents.slice().reverse() : [];

		if ( ! events.length ) {
			return null;
		}

		return L.el( 'table', { 'class': 'nashenski-waybill__log' }, [
			L.el( 'thead', null, [ L.el( 'tr', null, [ words.time, words.event, words.details ].map( function ( text ) {
				return L.el( 'th', { text: text } );
			} ) ) ] ),
			L.el( 'tbody', null, events.map( function ( step ) {
				var icon = ICONS.hasOwnProperty( step.destinationType ) ? ICONS[ step.destinationType ] : '';

				return L.el( 'tr', null, [
					L.el( 'td', { text: clock( step.time ) } ),
					L.el( 'td', null, [ icon && L.el( 'img', { src: '//ee.econt.com/images/icons/trace_' + icon + '.png', alt: '' } ) ] ),
					L.el( 'td', { text: step.destinationDetails || '' } )
				] );
			} ) )
		] );
	}

	function number() {
		var held = state.tracking.label || {};

		return held.shipmentNumber === undefined ? '' : String( held.shipmentNumber );
	}

	// Office, locker or '' (a door), for the steps of a label made on this page.
	function place() {
		var chosen = state.type ? state.type.id : '';

		return chosen === 'automat' ? 'locker' : ( chosen === 'office' ? 'office' : '' );
	}

	function summary() {
		var services = label.services || {};

		return L.summary( {
			courier: 'econt',
			rows: [ { number: number(), sheet: sheet } ],
			place: place(),
			facts: {
				parcels: label.packs.length,
				weight: L.kilos( label.packs.map( function ( one ) {
					return one.weight;
				} ) ),
				cod: page.payer === 'cod' ? services.cdAmount : ''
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
			courier: 'econt',
			body: formBody( made ),
			main: L.button( made ? words.changeWaybill : words.makeWaybill, 'button button-primary', sendLabel ),
			back: made && L.button( L.text( 'back' ), 'button-link', function () {
				state.editing = false;
				redraw();
			} ),
			copy: copyLink(),
			pill: made ? L.pillOf( L.tracking( 'econt', number(), place() ) ) : ( state.cancelled && [ 'idle', L.text( 'cancelled' ) ] )
		} );
	}

	// A text the server sent that is worth showing (Econt sometimes sends a single space).
	function said( reply ) {
		var text = reply && reply.data && reply.data.message;

		return typeof text === 'string' && ! blank( text ) ? text : '';
	}

	// One request: the spinner, the reply or the general text when it failed, then a redraw.
	function ask( action, fields, onReply ) {
		if ( box.busy ) {
			return;
		}

		state.message = '';
		box.loading( true );

		L.post( action, fields, page.nonce ).then( onReply )[ 'catch' ]( function () {
			state.message = failedText;
		} ).then( function () {
			box.loading( false );
			redraw();
		} );
	}

	// What stops a door label before it is sent, or ''.
	function missing() {
		var onlyOldLine = ! ( 'blockNumber' in saved ) && ! blank( state.other );

		if ( ! state.type || state.type.id !== 'address' || ! state.place ) {
			return '';
		}
		if ( state.place.type === 'streets' && blank( state.streetNumber ) ) {
			return words.needStreetNumber;
		}
		if ( state.place.type === 'quarters' && ! hasDetails( state ) && ! onlyOldLine ) {
			return words.needQuarterDetail;
		}

		return '';
	}

	// "Make the label" and "Change the label": the server knows which of the two it is.
	function sendLabel() {
		var problem = missing();
		var fields;

		if ( problem ) {
			state.message = problem;
			redraw();
			return;
		}

		settlePacks();
		// The server works the weight out from the packs.
		[ 'shipmentDimensionsW', 'shipmentDimensionsL', 'shipmentDimensionsH', 'weight' ].forEach( function ( key ) {
			delete label[ key ];
		} );

		if ( state.parcelKind ) {
			label.shipmentType = state.parcelKind.id;
		}

		fields = {
			type: state.type,
			sender_kind: state.fromKind ? state.fromKind.id : undefined,
			sender_place: state.fromPlace ? state.fromPlace.id : undefined,
			waybill: label,
			shipmentType: state.parcelKind,
			office: state.office,
			door_street: state.place,
			streetNumber: state.streetNumber
		};
		DETAILS.forEach( function ( key ) {
			fields[ key ] = state[ key ];
		} );
		// The old one-line details count only for a saved choice that has no detail field filled.
		fields.other = hasDetails( saved ) ? '' : state.other;
		fields.fee_payer = state.feePayer;
		fields.parcel_check = state.parcelCheck;
		fields.partialDelivery = state.allowPartial;
		fields.pickup = saved;
		fields.waybill_order = page.order;
		fields.declaredValue = state.insured;

		ask( 'nashenski_waybill_create_econt', fields, function ( reply ) {
			var result = ( reply && reply.data ) || {};

			// The order items show the delivery price, which a label can change.
			L.reloadItems();

			if ( said( reply ) ) {
				state.message = said( reply );
			} else if ( result.shipmentStatus ) {
				state.tracking = L.copy( result.shipmentStatus );
				state.editing = false;
				label = result.label ? L.copy( result.label ) : label;
				label.services = label.services || {};
				settlePacks();
			} else {
				state.message = failedText;
			}
		} );
	}

	function statusFields() {
		return { waybill_order: page.order, shipmentStatus: state.tracking };
	}

	function refreshStatus() {
		ask( 'nashenski_tracking_refresh_econt', statusFields(), function ( reply ) {
			var fresh = reply && reply.data && reply.data.shipmentStatus;

			if ( ! said( reply ) && fresh ) {
				state.tracking.label = L.copy( fresh );
			} else {
				state.message = said( reply ) || failedText;
			}
		} );
	}

	// The label leaves the box only when the server says Econt deleted it.
	function cancelLabel() {
		ask( 'nashenski_waybill_cancel_econt', statusFields(), function ( reply ) {
			if ( reply && reply.success === true ) {
				state.tracking = '';
				state.cancelled = true;
				state.view = {};
			} else {
				state.message = said( reply ) || failedText;
			}
		} );
	}

	document.addEventListener( 'change', function ( event ) {
		if ( event.target && event.target.name === 'waybill_paper' ) {
			state.paper = event.target.value;
			redraw();
		}
	} );

	box = L.mount( mountPoint, 'econt', view );
};

// WooCommerce prints the box with the page, so it mounts at once; FluentCart draws it later (waybill-fluent.js).
window.nashenskiWaybillMount.econt();
