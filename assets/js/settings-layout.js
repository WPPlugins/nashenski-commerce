/**
 * Nashenski Commerce: the layout of WooCommerce > Settings > Nashenski (and of the same screen under
 * FluentCart on shops without WooCommerce). Cards in two balanced
 * columns, a menu of the card titles and the save bar at the bottom of the screen. No build step.
 * Without this script the screen is as before: cards in paired rows, the save button at the end.
 */
( function () {
	'use strict';

	var strings = window.nashenskiLayout || {};

	/* Placement maths (tests/settings-layout.js runs these) ------------------ */

	// How many cards of a run go in the left column so the taller column is as short as it can be.
	// The order stays: down the left column, then down the right one.
	function split( heights, gap ) {
		var total = heights.reduce( function ( sum, height ) {
			return sum + height + gap;
		}, -gap );
		var best = heights.length;
		var tallest = total;
		var left = -gap;

		for ( var k = 1; k < heights.length; k++ ) {
			left += heights[ k - 1 ] + gap;

			if ( Math.max( left, total - left - gap ) < tallest ) {
				tallest = Math.max( left, total - left - gap );
				best = k;
			}
		}

		return best;
	}

	// Where each card sits in a grid of two columns and rows of `unit` pixels. A full-width card
	// starts below both columns; the cards between full-width ones are split into the two columns.
	// keep: the column each card had (1 or 2), so a card does not jump when it opens or closes.
	function place( cards, gap, keep ) {
		var total = cards.reduce( function ( sum, card ) {
			return sum + card.height + gap;
		}, 0 );
		// Firefox allows 10,000 grid lines: very long screens get coarser rows.
		var unit = Math.max( 1, Math.ceil( total / 9000 ) );
		var reuse = !! keep && cards.every( function ( card, i ) {
			return card.full || 1 === keep[ i ] || 2 === keep[ i ];
		} );
		var out = [];
		var top = 1;
		var run = [];

		function span( i ) {
			return Math.ceil( ( cards[ i ].height + gap ) / unit );
		}

		function flush() {
			var left = reuse ? 0 : split( run.map( function ( i ) {
				return cards[ i ].height;
			} ), gap );
			var line = [ top, top ];

			run.forEach( function ( i, n ) {
				var col = reuse ? keep[ i ] : ( n < left ? 1 : 2 );

				out[ i ] = { col: col, row: line[ col - 1 ], span: span( i ) };
				line[ col - 1 ] += out[ i ].span;
			} );
			top = Math.max( line[ 0 ], line[ 1 ] );
			run = [];
		}

		cards.forEach( function ( card, i ) {
			if ( ! card.full ) {
				run.push( i );
				return;
			}

			flush();
			out[ i ] = { col: 0, row: top, span: span( i ) };
			top += out[ i ].span;
		} );
		flush();

		return { unit: unit, cards: out };
	}

	// The card being read: the last one whose top has passed the line under the menu, else the first.
	function current( tops, line ) {
		var found = 0;
		var best = -Infinity;

		tops.forEach( function ( top, i ) {
			if ( top <= line && top > best ) {
				best = top;
				found = i;
			}
		} );

		return found;
	}

	// WooCommerce keeps its Save button off until the first change: the bar follows it.
	function markSaved( bar, state, button ) {
		var text = button.disabled ? '' : strings.unsaved || '';

		bar.classList.toggle( 'is-dirty', ! button.disabled );

		if ( state.textContent !== text ) {
			state.textContent = text;
		}
	}

	/* The page ---------------------------------------------------------------- */

	var form = document.getElementById( 'mainform' );

	if ( ! form || ! window.ResizeObserver ) {
		return;
	}

	var each = function ( list, callback ) {
		Array.prototype.forEach.call( list, callback );
	};

	function setStyle( el, prop, value ) {
		if ( el.style[ prop ] !== value ) {
			el.style[ prop ] = value;
		}
	}

	// Balanced columns: grid rows from the measured heights; the cards stay where they are in the page.
	function balance( box, fresh ) {
		var items = Array.prototype.filter.call( box.children, function ( el ) {
			return el.getClientRects().length > 0;
		} );
		var style = window.getComputedStyle( box );

		// One column (under 1280px, Checkout) or nothing to balance: the stylesheet's layout. The column
		// count comes from admin.css, as the grid's own counts the column a card was put in.
		if ( '2' !== style.getPropertyValue( '--nashenski-cols' ).trim() || items.length < 2 ) {
			if ( box.classList.contains( 'is-balanced' ) ) {
				box.classList.remove( 'is-balanced' );
				box.style.gridAutoRows = '';
				each( box.children, function ( el ) {
					el.style.gridColumnStart = '';
					el.style.gridRow = '';
				} );
			}
			return;
		}

		var plan = place( items.map( function ( el ) {
			return {
				height: Math.ceil( el.getBoundingClientRect().height ),
				full: '-1' === window.getComputedStyle( el ).gridColumnEnd,
			};
		} ), parseFloat( style.columnGap ) || 0, fresh ? null : items.map( function ( el ) {
			return parseInt( el.style.gridColumnStart, 10 ) || 0;
		} ) );

		box.classList.add( 'is-balanced' );
		setStyle( box, 'gridAutoRows', plan.unit + 'px' );
		items.forEach( function ( el, i ) {
			var at = plan.cards[ i ];

			setStyle( el, 'gridColumnStart', at.col ? String( at.col ) : '' );
			setStyle( el, 'gridRow', at.row + ' / span ' + at.span );
		} );
	}

	each( form.querySelectorAll( '.nashenski-boxes' ), function ( box ) {
		var width = 0;
		// Only the cards are watched: their size changes when a part opens, fields show or the screen
		// gets wider; placing them never changes it, so this does not loop.
		var watch = new window.ResizeObserver( function () {
			var fresh = box.clientWidth !== width;

			width = box.clientWidth;
			balance( box, fresh );
		} );

		each( box.children, function ( el ) {
			watch.observe( el );
		} );
		// Fonts and the select boxes are ready now: split the columns once more from the final heights.
		window.addEventListener( 'load', function () {
			balance( box, true );
		} );
	} );

	// Menu of the card titles for a section with three cards or more (shown from 1280px, admin.css).
	var heads = Array.prototype.slice.call( form.querySelectorAll( '.nashenski-boxes .nashenski-card__head, .nashenski-boxes .nashenski-box > h2' ) );
	var nav = null;

	// A card title without its status pill or Pro badge.
	function title( head ) {
		var text = Array.prototype.map.call( head.childNodes, function ( node ) {
			return 3 === node.nodeType ? node.nodeValue : '';
		} ).join( '' ).trim();

		return text || head.textContent.trim();
	}

	if ( heads.length >= 3 ) {
		var list = document.createElement( 'ul' );
		var cards = heads.map( function ( head, i ) {
			var card = head.closest( '.nashenski-card, .nashenski-box' );
			var item = document.createElement( 'li' );
			var link = document.createElement( 'a' );

			card.id = card.id || 'nashenski-card-' + ( i + 1 );
			head.setAttribute( 'tabindex', '-1' );
			link.href = '#' + card.id;
			link.textContent = title( head );
			item.appendChild( link );
			list.appendChild( item );

			return card;
		} );
		var links = list.querySelectorAll( 'a' );
		var tabs = form.querySelector( '.nashenski-tabs' );
		var reduceMotion = window.matchMedia( '(prefers-reduced-motion: reduce)' );
		var pinned = -1;
		var settle = 0;
		var queued = false;

		nav = document.createElement( 'nav' );
		nav.className = 'nashenski-jump';
		nav.setAttribute( 'aria-label', strings.jump || '' );
		nav.appendChild( list );

		if ( tabs ) {
			tabs.after( nav );
		} else {
			form.querySelector( '.nashenski-boxes' ).before( nav );
		}

		var mark = function ( index ) {
			each( links, function ( link, i ) {
				if ( i === index ) {
					link.setAttribute( 'aria-current', 'true' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );
		};

		var follow = function () {
			queued = false;

			// After a jump the chosen card stays marked until the scroll stops.
			if ( pinned >= 0 ) {
				window.clearTimeout( settle );
				settle = window.setTimeout( function () {
					pinned = -1;
				}, 200 );
				return;
			}

			mark( current( cards.map( function ( card ) {
				return card.getBoundingClientRect().top;
			} ), nav.getBoundingClientRect().bottom + 8 ) );
		};

		window.addEventListener( 'scroll', function () {
			if ( ! queued ) {
				queued = true;
				window.requestAnimationFrame( follow );
			}
		}, { passive: true } );

		nav.addEventListener( 'click', function ( event ) {
			var index = Array.prototype.indexOf.call( links, event.target.closest( 'a' ) );

			if ( index < 0 ) {
				return;
			}

			event.preventDefault();
			pinned = index;
			mark( index );
			cards[ index ].scrollIntoView( { behavior: reduceMotion.matches ? 'auto' : 'smooth', block: 'start' } );
			// Keyboard users go on from the card they chose.
			heads[ index ].focus( { preventScroll: true } );
		} );

		follow();
	}

	// Save bar: WooCommerce's Save button held at the bottom of the screen, marked after a change.
	var button = form.querySelector( 'p.submit .woocommerce-save-button' );
	var bar = button ? button.parentNode : null;

	if ( bar ) {
		var state = document.createElement( 'span' );

		state.className = 'nashenski-savebar__state';
		state.setAttribute( 'role', 'status' );
		bar.appendChild( state );
		bar.classList.add( 'nashenski-savebar' );

		// The FluentCart page has no WooCommerce script: here the button is off until the first change,
		// as WooCommerce does it (a typed value, or a table row added or removed).
		if ( form.hasAttribute( 'data-nashenski-own-save' ) ) {
			var enable = function () {
				button.disabled = false;
			};
			var hasField = function ( node ) {
				// The colour picker builds its own buttons around a field when it starts: no change.
				if ( ! node.querySelector || node.closest( '.wp-picker-container' ) ) {
					return false;
				}
				return node.matches( 'input, select, textarea' ) || !! node.querySelector( 'input, select, textarea' );
			};

			button.disabled = true;
			form.addEventListener( 'input', enable );
			form.addEventListener( 'change', enable );
			new window.MutationObserver( function ( records ) {
				records.forEach( function ( record ) {
					if ( Array.prototype.some.call( record.addedNodes, hasField ) || Array.prototype.some.call( record.removedNodes, hasField ) ) {
						enable();
					}
				} );
			} ).observe( form, { childList: true, subtree: true } );
		}

		if ( button.disabled ) {
			new window.MutationObserver( function () {
				markSaved( bar, state, button );
			} ).observe( button, { attributes: true, attributeFilter: [ 'disabled' ] } );
		}
	}

	// A jumped-to card or a focused field is never hidden under the menu or the save bar.
	function pad() {
		var root = document.documentElement.style;
		var top = nav && nav.offsetHeight ? nav.offsetHeight + parseFloat( window.getComputedStyle( nav ).top ) + 8 : 0;

		root.scrollPaddingTop = top ? top + 'px' : '';
		root.scrollPaddingBottom = bar ? bar.offsetHeight + 8 + 'px' : '';
	}

	pad();
	window.addEventListener( 'resize', pad );
}() );
