/**
 * BOX NOW waybill box of the order screen. PHP prints the mount point and
 * window.nashenskiWaybillBoxnow (Courier\Boxnow\Waybill::print_box); the shared pieces are in
 * waybill-box.js.
 *
 * "draft" is the waybill BOX NOW gets, "state" is what the staff choose and what came back. The
 * box draws itself again after every choice and every reply; typing in a field only writes the
 * value. Before the waybill the box is the form; after it, the summary with one row per parcel
 * number (the other boxes of the order are waybills of their own).
 */
window.nashenskiWaybillMount = window.nashenskiWaybillMount || {};
window.nashenskiWaybillMount.boxnow = function () {
	'use strict';

	var L = window.nashenskiWaybillBox;
	var page = window.nashenskiWaybillBoxnow;
	var mountPoint = document.getElementById( 'nashenski-waybill-boxnow' );
	var text, draft, state, box;

	if ( ! mountPoint || ! page ) {
		return;
	}

	text = page.text || {};
	draft = withItems( L.copy( page.waybill ) || {} );
	state = {
		depots: Object.values( page.originList || {} ),
		lockers: Object.values( page.lockerList || {} ),
		toCollect: draft.amountToBeCollected === undefined ? '' : draft.amountToBeCollected,
		mayReturn: !! page.returns,
		made: L.copy( page.tracking ) || '',
		extra: L.copy( page.extraWaybills ) || [],
		log: page.trackingLog || [],
		notice: '',
		// The summary's print frame and history; the waybill was cancelled here.
		view: {},
		cancelled: false,
	};
	state.depot = find( state.depots, page.senderLocker );
	state.locker = find( state.lockers, ( page.pickup || {} ).selectedApm );

	function withItems( waybill ) {
		waybill.items = waybill.items || [];

		return waybill;
	}

	function find( rows, id ) {
		return rows.filter( function ( row ) {
			return String( row.id ) === String( id );
		} )[ 0 ] || '';
	}

	function failed() {
		return ( window.nashenskiWaybillBoxText && window.nashenskiWaybillBoxText.error ) || 'Error';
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

	// A select that writes the chosen record into state[ key ].
	function pick( title, rows, key ) {
		return L.named( L.select( rows, state[ key ], function ( chosen ) {
			state[ key ] = chosen;
			box.redraw();
		}, { label: 'name', placeholder: text.choose } ), title );
	}

	// Boxes may come without a name or a weight; their column is there when one box has it.
	function has( key ) {
		return draft.items.some( function ( item ) {
			return item[ key ] !== undefined;
		} );
	}

	function itemRow( item, at ) {
		var last = draft.items.length < 2;
		var sizes = [ text.sizeSmall, text.sizeMedium, text.sizeLarge ].map( function ( title, index ) {
			return { id: String( index + 1 ), label: title };
		} );

		return [
			String( at + 1 ),
			L.named( L.select( sizes, { id: item.compartmentSize }, function ( size ) {
				item.compartmentSize = size.id;
				box.redraw();
			}, { placeholder: text.choose } ), text.lockerBox ),
			has( 'name' ) && ( item.name === undefined ? '' : L.named( L.input( item, 'name', { type: 'text' } ), text.name ) ),
			has( 'weight' ) && ( item.weight === undefined ? '' : numberInput( item, 'weight', '0.001', text.weight ) ),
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
							draft.items.splice( at, 1 );
							box.redraw();
						}
					},
				},
			} ),
		].filter( function ( content ) {
			return content !== false;
		} );
	}

	function anotherItem() {
		var item = L.copy( draft.items[ 0 ] ) || { name: '', value: 1, weight: 1, compartmentSize: '2' };

		delete item.id;
		draft.items.push( item );
		box.redraw();
	}

	// Sends a request; the box is veiled until the answer is handled.
	function send( action, fields, done ) {
		if ( box.busy ) {
			return;
		}

		box.loading( true );
		state.notice = '';

		L.post( action, fields, page.nonce ).then( done ).catch( function () {
			state.notice = failed();
		} ).then( function () {
			box.loading( false );
			box.redraw();
		} );
	}

	function create() {
		send( 'nashenski_waybill_create_boxnow', {
			waybill_order: page.order,
			origin: state.depot,
			destination: state.locker,
			collect_amount: state.toCollect,
			items: draft.items,
			may_return: state.mayReturn,
		}, function ( reply ) {
			var got = ( reply && reply.data ) || {};

			L.reloadItems();

			if ( got.message ) {
				state.notice = got.message;

				return;
			}

			state.made = L.copy( got.shipmentStatus ) || '';
			// Some parcels may be made while BOX NOW refuses another one.
			state.notice = got.warning || '';

			if ( got.label ) {
				draft = withItems( L.copy( got.label ) );
			}

			if ( 'otherLabels' in got ) {
				state.extra = L.copy( got.otherLabels );
			}
		} );
	}

	function cancel() {
		send( 'nashenski_waybill_cancel_boxnow', { waybill_order: page.order, shipmentStatus: state.made }, function ( reply ) {
			var got = reply || {};
			var said = got.data && got.data.message;

			// The waybill stays unless the server says it is gone.
			if ( got.success === false || said ) {
				state.notice = said || failed();

				return;
			}

			state.made = '';
			state.extra = [];
			state.log = [];
			state.cancelled = true;
			state.view = {};
		} );
	}

	// Parcel numbers of the waybill and of the waybills of the other boxes.
	function numbers() {
		var own = ( state.made.parcels || [] ).map( function ( one ) {
			return one.id;
		} );
		var others = ( Array.isArray( state.extra ) ? state.extra : [] ).map( function ( other ) {
			var first = other && other.shipmentStatus && other.shipmentStatus.parcels && other.shipmentStatus.parcels[ 0 ];

			return first ? first.id : undefined;
		} );

		return own.concat( others ).filter( function ( id ) {
			return id !== undefined;
		} );
	}

	function steps() {
		return state.log.slice().reverse().map( function ( step ) {
			return {
				time: new Date( step.dateTime ).toLocaleString(),
				details: step.description + ( step.comment === undefined ? '' : ' - ' + step.comment ),
			};
		} );
	}

	function form() {
		var tick = L.el( 'input', {
			type: 'checkbox',
			checked: state.mayReturn,
			on: {
				change: function ( event ) {
					state.mayReturn = event.target.checked;
				},
			},
		} );

		return L.form( {
			courier: 'boxnow',
			body: [
				L.grid( [
					[ text.collectFrom, pick( text.senderPlace, state.depots, 'depot' ) ],
					[ text.deliverTitle, pick( text.apm, state.lockers, 'locker' ) ],
				] ),
				L.parcels(
					[ text.parcelTitle, text.lockerBox ].concat( has( 'name' ) ? [ text.name ] : [], has( 'weight' ) ? [ text.weight + ' (kg)' ] : [] ),
					draft.items.map( itemRow ),
					L.button( text.anotherParcel, 'button-link nashenski-waybill__add', anotherItem )
				),
				L.grid( [ [ text.total, numberInput( state, 'toCollect', '0.01', text.total ), L.inline( text.mayReturn, tick ) ] ] ),
				L.errorNotice( state.notice ),
			],
			main: L.button( text.makeWaybill, 'button button-primary', create ),
			pill: state.cancelled && [ 'idle', L.text( 'cancelled' ) ],
		} );
	}

	function summary() {
		// A waybill BOX NOW sent without parcels keeps one row, for its id and Cancel.
		var made = numbers().length ? numbers() : [ state.made.id || '' ];

		return L.summary( {
			courier: 'boxnow',
			rows: made.map( function ( number ) {
				return {
					number: String( number ),
					sheet: function () {
						return L.labelFrame( 'nashenski-waybill-boxnow-label-print', L.printUrl( 'nashenski_waybill_print_boxnow', page.nonce, { parcel_id: number } ) );
					},
				};
			} ),
			place: 'locker',
			facts: {
				parcels: made.length,
				weight: L.kilos( draft.items.map( function ( item ) {
					return item.weight;
				} ) ),
				cod: state.toCollect,
			},
			view: state.view,
			redraw: function () {
				box.redraw();
			},
			history: L.statusTable( text, steps() ),
			cancel: cancel,
			cancelText: text.cancelWaybill,
			message: state.notice,
		} );
	}

	function view() {
		return state.made ? summary() : form();
	}

	box = L.mount( mountPoint, 'boxnow', view );
};

// WooCommerce prints the box with the page, so it mounts at once; FluentCart draws it later (waybill-fluent.js).
window.nashenskiWaybillMount.boxnow();
