/**
 * Nashenski Commerce admin screens: the order list label link, ask-before-acting buttons, and the
 * impossible VAT price notices (product screen) and scan page. Needs jQuery; no build step.
 */
( function ( $ ) {
	'use strict';

	function ajaxAddress() {
		if ( window.woocommerce_admin && window.woocommerce_admin.ajax_url ) {
			return window.woocommerce_admin.ajax_url;
		}
		return window.ajaxurl || '';
	}

	// Order list: "New waybill" asks for a waybill and puts the server's cell in place of the old one;
	// a refusal shows as text in the cell.
	document.addEventListener( 'click', function ( event ) {
		var link = event.target && event.target.closest ? event.target.closest( '.nashenski-waybill__create' ) : null;

		if ( ! link ) {
			return;
		}

		event.preventDefault();

		if ( link.classList.contains( 'nashenski-busy' ) ) {
			return;
		}

		var cell = link.closest( '.nashenski-waybill__cell' );
		var box = cell || link.parentNode;
		var note = box.querySelector( '.nashenski-waybill__error' );

		var say = function ( text ) {
			link.classList.remove( 'nashenski-busy' );

			if ( ! note ) {
				note = document.createElement( 'span' );
				note.className = 'nashenski-waybill__error';
				note.setAttribute( 'role', 'alert' );
				box.appendChild( note );
			}

			note.textContent = text || link.dataset.error || '';
		};

		if ( note ) {
			note.textContent = '';
		}

		link.classList.add( 'nashenski-busy' );

		var form = new FormData();
		form.append( 'action', 'nashenski_orders_create_waybill' );
		form.append( 'waybill_order', link.dataset.order );
		form.append( 'method', link.dataset.method );
		form.append( 'nonce', link.dataset.nonce );

		fetch( ajaxAddress(), { method: 'POST', credentials: 'same-origin', body: form } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( reply ) {
				if ( reply && 'string' === typeof reply.html ) {
					$( cell || link ).replaceWith( reply.html );
					return;
				}

				say( reply && reply.data && reply.data.message );
			}, function () {
				say( '' );
			} );
	} );

	// Buttons with data-nashenski-confirm ask first; "Cancel" stops the click.
	document.addEventListener( 'click', function ( event ) {
		var asking = event.target && event.target.closest ? event.target.closest( '[data-nashenski-confirm]' ) : null;

		if ( asking && ! window.confirm( asking.getAttribute( 'data-nashenski-confirm' ) ) ) {
			event.preventDefault();
		}
	} );

	var prices = window.nashenskiPriceFix;

	if ( ! prices || ! document.body.classList.contains( 'woocommerce_nashenski-price-fix' ) ) {
		return;
	}

	var texts = prices.text || {};

	// A text from PHP, or its English fallback.
	function say( key, fallback ) {
		return texts[ key ] || fallback || '';
	}

	// Fills %1$s and %2$s (first of each).
	function fill( text, first, second ) {
		return String( text ).replace( '%1$s', first ).replace( '%2$s', second );
	}

	$( function () {
		watchPriceFields();
		runScanPage();
	} );

	/* Product screen: a price with VAT that no net price gives gets a notice with the nearest one. */

	function watchPriceFields() {
		var decimals = parseInt( prices.decimals, 10 ) || 2;
		var point = prices.decimalMark || '.';
		var grouping = prices.groupMark || ',';
		var simpleFields = '#_regular_price, #_sale_price';
		var variationFields = 'input[name^="variable_regular_price"], input[name^="variable_sale_price"]';
		var watched = 'nashenskiPriceWatched';
		var applying = 'nashenskiApplyingPrice';
		var waiting = {};

		function keyOf( input ) {
			return input.name ? 'name:' + input.name : 'id:' + input.id;
		}

		function asNumber( raw ) {
			var text = String( null === raw || undefined === raw ? '' : raw ).trim().split( grouping ).join( '' );

			if ( '.' !== point ) {
				text = text.replace( point, '.' );
			}
			text = text.replace( ',', '.' );

			if ( ! /^\d+(\.\d+)?$/.test( text ) ) {
				return null;
			}

			var value = parseFloat( text );
			return isFinite( value ) ? value : null;
		}

		function rateOf( $input ) {
			var fallback = parseFloat( prices.defaultRate );
			fallback = isFinite( fallback ) && fallback > 0 ? fallback : 0.2;

			if ( ! prices.taxOn || ! prices.grossPrices ) {
				return fallback;
			}

			var parent = parseFloat( prices.parentRate );
			parent = isFinite( parent ) && parent >= 0 ? parent : 0;

			var table = prices.rates || {};
			var listed = function ( taxClass ) {
				if ( ! Object.prototype.hasOwnProperty.call( table, taxClass ) ) {
					return null;
				}
				var rate = parseFloat( table[ taxClass ] );
				return isFinite( rate ) && rate >= 0 ? rate : null;
			};

			var $variation = $input.closest( '.woocommerce_variation' );

			if ( $variation.length ) {
				var own = $variation.find( 'select[name^="variable_tax_class"]' ).val() || '';

				if ( '' === own || 'parent' === own ) {
					return parent > 0 ? parent : fallback;
				}
				return null === listed( own ) ? fallback : listed( own );
			}

			var taxClass = $( '#_tax_class' ).val() || '';

			if ( null !== listed( taxClass ) ) {
				return listed( taxClass );
			}
			return '' === taxClass && parent > 0 ? parent : fallback;
		}

		// The possible gross price closest to the typed one: nets a few cents around it, with VAT, rounded.
		function nearestPossible( gross, rate ) {
			if ( ! ( gross > 0 ) || ! ( rate > 0 ) ) {
				return null;
			}

			var scale = Math.pow( 10, decimals );
			var factor = 1 + rate;
			var middle = Math.floor( gross / factor * scale );
			var best = null;

			for ( var offset = -3; offset <= 3; offset++ ) {
				var net = middle + offset;

				if ( net < 0 ) {
					continue;
				}

				var exact = net / scale * factor;
				var shown = ( Math.round( exact * scale ) / scale ).toFixed( decimals );
				var candidate = { miss: Math.abs( exact - gross ), gap: Math.abs( shown - gross ), price: parseFloat( shown ) };

				if ( ! best || closer( candidate, best ) ) {
					best = candidate;
				}
			}

			return best ? best.price : null;
		}

		function closer( a, b ) {
			if ( a.miss !== b.miss ) {
				return a.miss < b.miss;
			}
			if ( a.gap !== b.gap ) {
				return a.gap < b.gap;
			}
			return prices.roundUpOnTie ? a.price > b.price : a.price < b.price;
		}

		// The row a field's notice goes after: its own row, or in a variation the sale price row.
		function rowOf( $input ) {
			var $variation = $input.closest( '.woocommerce_variation' );
			var $at = $variation.length ? $variation.find( 'input[name^="variable_sale_price"]' ).first() : $input;

			if ( ! $at.length ) {
				$at = $input;
			}

			var $row = $at.closest( '.form-field, p.form-row' );
			return $row.length ? $row : $at.parent();
		}

		// The paragraph that holds a field's notice: the one right after the row, else a new one there.
		function areaOf( $input ) {
			var key = keyOf( $input[ 0 ] );
			var $row = rowOf( $input );
			var $next = $row.next( 'p.form-field.nashenski-pricefix__anchor' );

			if ( $next.length && $next.attr( 'data-price-slot' ) === key ) {
				return $next;
			}

			var $area = $( '<p class="form-field nashenski-pricefix__anchor"></p>' ).attr( 'data-price-slot', key );
			$row.after( $area );
			return $area;
		}

		function showNotice( $area, key, price ) {
			var $apply = $( '<button type="button" class="button button-primary nashenski-pricefix__apply"></button>' )
				.attr( { 'data-value': price, 'data-price-slot': key } )
				.text( say( 'apply' ) );
			var $message = $( '<div class="nashenski-pricefix__notice-text"></div>' ).append(
				$( '<strong></strong>' ).text( say( 'cannotSplit' ) ),
				'<br>',
				document.createTextNode( say( 'closest' ) + ' ' ),
				$( '<strong></strong>' ).text( price )
			);

			$area.empty().append(
				$( '<div class="nashenski-pricefix__notice"></div>' )
					.attr( 'data-price-slot', key )
					.append( $message, $( '<div class="nashenski-pricefix__notice-actions"></div>' ).append( $apply ) )
			);
		}

		function check( $input ) {
			var $area = areaOf( $input ).empty();

			if ( $input.data( applying ) ) {
				return;
			}

			var typed = asNumber( $input.val() );
			var rate = rateOf( $input );

			if ( null === typed || ! ( rate > 0 ) ) {
				return;
			}

			var nearest = nearestPossible( typed, rate );

			if ( null === nearest || nearest.toFixed( decimals ) === typed.toFixed( decimals ) ) {
				return;
			}

			showNotice( $area, keyOf( $input[ 0 ] ), nearest.toFixed( decimals ).replace( '.', point ) );
		}

		// Starts watching fields; a field already watched is left as it is.
		function watch( $inputs ) {
			$inputs.each( function () {
				var $input = $( this );
				var key = keyOf( this );

				if ( $input.data( watched ) ) {
					return;
				}

				$input.data( watched, true );
				$input.on( 'input', function () {
					areaOf( $input ).empty();
					window.clearTimeout( waiting[ key ] );
					waiting[ key ] = window.setTimeout( function () {
						check( $input );
					}, 200 );
				} );
				$input.on( 'blur change', function () {
					if ( ! $input.data( applying ) ) {
						check( $input );
					}
				} );

				check( $input );
			} );
		}

		function watchAll() {
			watch( $( simpleFields ) );
			watch( $( 'input[name^="variable_regular_price"]' ) );
			watch( $( 'input[name^="variable_sale_price"]' ) );
		}

		watchAll();

		$( document ).on( 'change', '#_tax_class', watchAll );
		$( document ).on( 'change', 'select[name^="variable_tax_class"]', function () {
			var $variation = $( this ).closest( '.woocommerce_variation' );
			watch( $variation.find( 'input[name^="variable_regular_price"]' ) );
			watch( $variation.find( 'input[name^="variable_sale_price"]' ) );
		} );
		$( document ).on( 'woocommerce_variations_loaded', watchAll );
		$( document ).ajaxComplete( function ( event, xhr, request ) {
			if ( request && 'string' === typeof request.data && -1 !== request.data.indexOf( 'load_variations' ) ) {
				watchAll();
			}
		} );

		// "Correct" puts the suggested price in the field; the product still has to be saved.
		$( document ).on( 'mousedown', '.nashenski-pricefix__apply', function ( event ) {
			event.preventDefault();
		} );
		$( document ).on( 'click', '.nashenski-pricefix__apply', function ( event ) {
			event.preventDefault();

			var $apply = $( this );
			var key = $apply.attr( 'data-price-slot' );
			var $variation = $apply.closest( '.woocommerce_variation' );
			var $pool = $variation.length ? $variation.find( variationFields ) : $( simpleFields + ', ' + variationFields );
			var $input = $pool.filter( function () {
				return keyOf( this ) === key;
			} ).first();

			if ( ! $input.length ) {
				return;
			}

			$input.data( applying, true ).val( $apply.attr( 'data-value' ) );
			$apply.closest( '.nashenski-pricefix__anchor' ).empty().append(
				$( '<div class="nashenski-pricefix__done"></div>' ).attr( 'data-price-slot', key ).text( say( 'success' ) )
			);
			window.setTimeout( function () {
				$input.removeData( applying );
			}, 300 );
		} );
	}

	/* Scan page: lists every impossible price, page by page, and fixes one or all. */

	function runScanPage() {
		var $start = $( '#nashenski-pricefix-start' );

		if ( ! $start.length ) {
			return;
		}

		var $fixAll = $( '#nashenski-pricefix-all' );
		var $status = $( '#nashenski-pricefix-state' );
		var $bar = $( '#nashenski-pricefix-bar' );
		var $percent = $( '#nashenski-pricefix-percent' );
		var $body = $( '#nashenski-pricefix-list tbody' );
		var $wrap = $( '#nashenski-pricefix-found' );
		var $found = $( '#nashenski-pricefix-count' );
		var $fixed = $( '#nashenski-pricefix-summary' );
		var run = { checking: false, changing: false, page: 1, pages: 1, checked: 0, problems: 0 };

		function progress( value ) {
			$bar.css( 'width', value + '%' );
			$percent.text( value + '%' );
		}

		function showCounts() {
			$found.text( fill( say( 'checkedCount', 'Checked: %1$s | Problematic: %2$s' ), run.checked, run.problems ) );
		}

		function failureText( xhr, fallback ) {
			var reply = xhr && xhr.responseJSON;

			if ( ! reply && xhr && xhr.responseText ) {
				try {
					reply = JSON.parse( xhr.responseText );
				} catch ( error ) {
					reply = null;
				}
			}

			return ( reply && reply.data && reply.data.message ) || fallback;
		}

		function plain( value ) {
			return null === value || undefined === value ? '' : String( value );
		}

		function messageRow( text ) {
			return $( '<tr></tr>' ).append( $( '<td colspan="12"></td>' ).text( text ) );
		}

		function resultRow( row, statusText ) {
			var $row = $( '<tr></tr>' ).attr( {
				'data-line': row.product_id + '||' + row.price_key,
				'data-product': plain( row.product_id ),
				'data-price-field': plain( row.price_key ),
				'data-target': plain( row.best_raw ),
			} );
			var cells = [
				row.shown_id || row.product_id,
				row.name,
				row.type,
				row.sku,
				row.which_price,
				row.price_now_text,
				plain( row.rate_text ) + say( 'percentSign', '%' ),
				row.best_text,
				row.lower_text,
				row.higher_text,
			];

			cells.forEach( function ( value ) {
				$row.append( $( '<td></td>' ).text( plain( value ) ) );
			} );
			$row.append( $( '<td class="nashenski-pricefix__status"></td>' ).text( statusText ) );
			$row.append(
				$( '<td></td>' ).append(
					$( '<a class="button button-secondary"></a>' ).attr( 'href', row.product_link || '' ).text( say( 'edit', 'Edit' ) ),
					' ',
					$( '<button type="button" class="button button-primary nashenski-pricefix__fix"></button>' ).text( say( 'fix', 'Fix' ) )
				)
			);

			return $row;
		}

		function priceRows() {
			return $body.children( 'tr' ).filter( function () {
				return $( this ).children( 'td' ).length > 1;
			} );
		}

		function recount() {
			run.problems = priceRows().length;
			showCounts();

			if ( ! run.problems ) {
				$body.empty().append( messageRow( say( 'noneLeft', 'No problematic prices remain.' ) ) );
				$fixAll.prop( 'disabled', true );
			}
		}

		function endScan( text ) {
			run.checking = false;
			$start.prop( 'disabled', false ).text( say( 'startScan', 'Scan products' ) );
			$status.text( text );
		}

		function scanNext() {
			$.ajax( {
				url: prices.endpoint,
				type: 'POST',
				dataType: 'json',
				data: {
					action: prices.scanAction || 'nashenski_pricefix_scan',
					nonce: prices.nonce,
					page: run.page,
					per_page: 100,
				},
			} ).done( function ( reply ) {
				if ( ! reply || ! reply.success || ! reply.data ) {
					endScan( say( 'scanStopped', 'An error occurred during scanning.' ) );
					return;
				}

				var batch = reply.data;
				var rows = batch.rows || [];

				run.pages = parseInt( batch.page_total, 10 ) || 1;
				run.checked += parseInt( batch.batch_checked, 10 ) || 0;

				rows.forEach( function ( row ) {
					$body.append( resultRow( row, say( 'needsFix', 'Problematic' ) ) );
					$wrap.show();
				} );
				run.problems += rows.length;
				progress( Math.min( 100, Math.round( ( run.page - 1 ) / run.pages * 100 ) ) );
				showCounts();

				if ( ! batch.done ) {
					run.page++;
					$status.text( fill( say( 'pageCount', 'Scanning... page %1$s of %2$s' ), run.page - 1, run.pages ) );
					scanNext();
					return;
				}

				endScan( say( 'scanDone', 'Scanning finished.' ) );
				progress( 100 );

				if ( run.problems ) {
					$fixAll.prop( 'disabled', false );
				} else {
					$wrap.show();
					$body.append( messageRow( say( 'allSplit', 'No problematic prices found.' ) ) );
				}
			} ).fail( function ( xhr ) {
				endScan( failureText( xhr, say( 'scanOffline', 'AJAX error during scanning.' ) ) );
			} );
		}

		// Fixes one row; done( true ) when the server fixed it.
		function fixRow( $row, done ) {
			var $button = $row.find( '.nashenski-pricefix__fix' );
			var $state = $row.find( '.nashenski-pricefix__status' );
			var target = plain( $row.attr( 'data-target' ) );
			var finish = done || function () {};

			if ( '' === target ) {
				$state.text( say( 'noTarget', 'Missing target price' ) );
				finish( false );
				return;
			}

			var giveBack = function ( text ) {
				$state.text( text );
				$button.prop( 'disabled', false ).text( say( 'fix', 'Fix' ) );
				finish( false );
			};

			$button.prop( 'disabled', true ).text( say( 'changing', 'Fixing...' ) );
			$state.text( say( 'rowChanging', 'Fixing...' ) );

			$.ajax( {
				url: prices.endpoint,
				type: 'POST',
				dataType: 'json',
				data: {
					action: prices.fixAction || 'nashenski_pricefix_apply',
					nonce: prices.nonce,
					product_id: $row.attr( 'data-product' ),
					price_key: $row.attr( 'data-price-field' ),
					wanted_price: target,
				},
			} ).done( function ( reply ) {
				if ( ! reply || ! reply.success ) {
					giveBack( ( reply && reply.data && reply.data.message ) || say( 'wentWrong', 'Error' ) );
					return;
				}

				var data = reply.data || {};
				var note = data.change_note || say( 'fixed', 'Fixed' );

				if ( Array.isArray( data.rows_now ) ) {
					// The product's rows as they are now, with the result as their status.
					$body.children( 'tr' ).filter( function () {
						return String( $( this ).attr( 'data-product' ) ) === String( data.product_id ) || $( this ).children( 'td' ).length < 2;
					} ).remove();
					data.rows_now.forEach( function ( fresh ) {
						$body.append( resultRow( fresh, note ) );
					} );
					recount();
				} else {
					$state.text( note );
					$row.addClass( 'nashenski-pricefix__row--fixed' );
					$button.remove();
				}

				finish( true );
			} ).fail( function ( xhr ) {
				giveBack( failureText( xhr, say( 'ajaxError', 'AJAX error' ) ) );
			} );
		}

		$start.on( 'click', function ( event ) {
			event.preventDefault();

			if ( run.checking || run.changing ) {
				return;
			}

			run.checking = true;
			run.page = 1;
			run.pages = 1;
			run.checked = 0;
			run.problems = 0;

			$body.empty();
			$wrap.hide();
			$found.text( '' );
			$fixed.text( '' );
			$status.text( say( 'gettingReady', 'Preparing...' ) );
			progress( 0 );
			$fixAll.prop( 'disabled', true );
			$start.prop( 'disabled', true ).text( say( 'checking', 'Scanning...' ) );

			scanNext();
		} );

		$body.on( 'click', '.nashenski-pricefix__fix', function ( event ) {
			event.preventDefault();

			if ( ! run.checking && ! run.changing ) {
				fixRow( $( this ).closest( 'tr' ) );
			}
		} );

		$fixAll.on( 'click', function ( event ) {
			event.preventDefault();

			if ( run.checking || run.changing ) {
				return;
			}

			var open = function () {
				return $body.children( 'tr' ).has( '.nashenski-pricefix__fix' );
			};

			if ( ! open().length ) {
				$fixed.text( say( 'nothingToChange', 'There are no rows to fix.' ) );
				return;
			}

			var tally = { yes: 0, no: 0 };
			var step = 0;
			var tried = {};
			var key = function ( $row ) {
				return $row.attr( 'data-product' ) + '|' + $row.attr( 'data-price-field' );
			};

			run.changing = true;
			$fixAll.prop( 'disabled', true ).text( say( 'changing', 'Fixing...' ) );

			// One row after another; the rows are read again before each one, because a fixed row leaves the table.
			( function next() {
				var $rows = open().filter( function () {
					return ! tried[ key( $( this ) ) ];
				} );

				if ( ! $rows.length ) {
					run.changing = false;
					$fixAll.prop( 'disabled', false ).text( say( 'changeAll', 'Fix all' ) );
					$fixed.text( fill( say( 'changeAllDone', 'Fixed: %1$s | Not fixed: %2$s' ), tally.yes, tally.no ) );
					recount();
					return;
				}

				$fixed.text( fill( say( 'changeAllCount', 'Fixing all... %1$s / %2$s' ), step + 1, step + $rows.length ) );
				tried[ key( $rows.first() ) ] = true;
				fixRow( $rows.first(), function ( worked ) {
					tally[ worked ? 'yes' : 'no' ]++;
					step++;
					next();
				} );
			} )();
		} );
	}
}( jQuery ) );
