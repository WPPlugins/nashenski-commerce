/**
 * Nashenski Commerce: the MOL, registered town and registered address in FluentCart's "Business Information"
 * block of the order screen (Checkout\Fluent_Company::widget()).
 *
 * FluentCart draws that block from a fixed list, so our widget brings the rows in the block's own markup with
 * the order's company name, EIK and VAT number. The block is found by those values (so any admin language
 * works), the rows are copied into it and our card is hidden. Without the block the card stays. FluentCart
 * draws its screens again on every change, so this runs after each redraw.
 */
( function () {
	'use strict';

	// The block's last row that shows the company name, EIK or VAT number; ours go right after it.
	function lastMatch( anchors ) {
		var found = null;

		Array.prototype.forEach.call( document.querySelectorAll( '.fct-single-order strong + span' ), function ( value ) {
			if ( -1 !== anchors.indexOf( value.textContent.trim() ) && ! value.closest( '.nashenski-fluent-company' ) ) {
				found = value.parentElement;
			}
		} );

		return found;
	}

	function place() {
		Array.prototype.forEach.call( document.querySelectorAll( '.nashenski-fluent-company' ), function ( holder ) {
			var anchors;

			try {
				anchors = JSON.parse( holder.getAttribute( 'data-anchors' ) || '[]' );
			} catch ( e ) {
				return;
			}

			var after = lastMatch( anchors );
			var card = holder.closest( '.fct-card' );

			if ( ! after ) {
				return;
			}

			if ( ! after.parentElement.querySelector( '.nashenski-company-row' ) ) {
				var next = after.nextSibling;

				Array.prototype.forEach.call( holder.querySelectorAll( '.nashenski-company-row' ), function ( row ) {
					after.parentElement.insertBefore( row.cloneNode( true ), next );
				} );
			}

			if ( card ) {
				card.style.display = 'none';
			}
		} );
	}

	new MutationObserver( place ).observe( document.body, { childList: true, subtree: true } );
	place();
} )();
