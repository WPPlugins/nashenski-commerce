/**
 * The courier label boxes in FluentCart's order screen. FluentCart draws its order widgets with innerHTML
 * (Courier\Fluent_Waybills::widget), so no script in them runs: this watches the page for each new box,
 * gives it what WooCommerce's order screen prints (window.nashenskiWaybill{Courier} and the courier's
 * entry of window.nashenskiWaybillBoxData), moves the courier's mount id onto it and calls the courier's
 * mount function (window.nashenskiWaybillMount, set by the courier's box script, which loads with the
 * page), so the box mounts there. FluentCart draws the widget again for every order it opens; each
 * drawing gets a fresh run of the mount function. waybill-box.js loads once with the page.
 */
( function () {
	'use strict';

	var mounts = window.nashenskiWaybillMount || {};
	var shared = window.nashenskiWaybillBoxData;

	function mount( node ) {
		var courier = node.getAttribute( 'data-courier' ) || '';
		var id = 'nashenski-waybill-' + courier;
		var before = document.getElementById( id );

		node.setAttribute( 'data-nashenski-mounted', 'true' );

		if ( ! mounts[ courier ] || ! shared ) {
			return;
		}

		try {
			window[ 'nashenskiWaybill' + courier.charAt( 0 ).toUpperCase() + courier.slice( 1 ) ] = JSON.parse( node.getAttribute( 'data-box' ) );
			// PHP sends an empty list for "no boxes yet"; the courier entries are keyed by courier.
			shared.boxes = Array.isArray( shared.boxes ) || ! shared.boxes ? {} : shared.boxes;
			shared.boxes[ courier ] = JSON.parse( node.getAttribute( 'data-boxes' ) );
		} catch ( error ) {
			return;
		}

		if ( before ) {
			before.removeAttribute( 'id' );
		}

		node.id = id;
		mounts[ courier ]();
	}

	function scan() {
		[].forEach.call( document.querySelectorAll( '.nashenski-fluent-box:not([data-nashenski-mounted])' ), mount );
	}

	new MutationObserver( scan ).observe( document.body, { childList: true, subtree: true } );
	scan();
}() );
