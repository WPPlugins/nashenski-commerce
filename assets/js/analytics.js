/**
 * WooCommerce > Analytics > Couriers. Readable source, no build step: WooCommerce's own report
 * components (date range filter, summary numbers, table) with plain wp.element calls.
 * Data: GET /nashenski/v1/reports/couriers?after=&before= (local site time).
 */
( function ( wp, wc, data ) {
	'use strict';

	if ( ! wp || ! wp.hooks || ! wp.element || ! wc || ! wc.components || ! data ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var components = wc.components;
	var text = data.text;

	/**
	 * The picked date range as "Y-m-d\TH:i:s" strings, from WooCommerce's date helpers.
	 */
	function range( query ) {
		var settings = ( wc.wcSettings && wc.wcSettings.getSetting ) ? wc.wcSettings.getSetting( 'wcAdminSettings', {} ) : {};
		var fallback = settings.woocommerce_default_date_range || 'period=month&compare=previous_year';
		if ( wc.date && wc.date.getCurrentDates && wc.date.appendTimestamp ) {
			var dates = wc.date.getCurrentDates( query, fallback ).primary;
			return {
				after: wc.date.appendTimestamp( dates.after, 'start' ),
				before: wc.date.appendTimestamp( dates.before, 'end' ),
			};
		}
		// Without wc.date: this month so far.
		var now = new Date();
		var pad = function ( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		};
		var day = now.getFullYear() + '-' + pad( now.getMonth() + 1 );
		return { after: day + '-01T00:00:00', before: day + '-' + pad( now.getDate() ) + 'T23:59:59' };
	}

	function summaryNumber( label, value ) {
		return el( components.SummaryNumber, { key: label, label: label, value: String( value ), href: '' } );
	}

	function Report( props ) {
		var query = props.query || {};
		var dates = range( query );
		var state = useState( { loading: true, report: null, error: false } );
		var view = state[ 0 ];
		var setView = state[ 1 ];

		useEffect(
			function () {
				var live = true;
				setView( { loading: true, report: null, error: false } );
				wp.apiFetch( { path: wp.url.addQueryArgs( data.route, dates ) } )
					.then( function ( report ) {
						if ( live ) {
							setView( { loading: false, report: report, error: false } );
						}
					} )
					.catch( function ( failure ) {
						if ( live ) {
							// A range over a year has its own text from the route.
							setView( { loading: false, report: null, error: ( failure && 'rest_invalid_param' === failure.code && failure.message ) || true } );
						}
					} );
				return function () {
					live = false;
				};
			},
			[ dates.after, dates.before ]
		);

		var report = view.report;
		var parts = [
			el( components.ReportFilters, { key: 'filters', query: query, path: props.path, report: data.report, filters: [], advancedFilters: {} } ),
		];

		if ( view.error ) {
			parts.push( el( 'div', { key: 'error', className: 'notice notice-error inline' }, el( 'p', null, true === view.error ? text.failed : view.error ) ) );
			return el( wp.element.Fragment, null, parts );
		}

		if ( view.loading || ! report ) {
			parts.push( el( components.SummaryListPlaceholder, { key: 'summary-loading', numberOfItems: 6 } ) );
		} else {
			var totals = report.totals;
			var numbers = [
				summaryNumber( text.orders, totals.orders ),
				summaryNumber( text.waybills, totals.waybills ),
				summaryNumber( text.delivered, totals.delivered ),
				summaryNumber( text.back, totals.back ),
				summaryNumber( text.returnRate, totals.display.return_rate ),
				summaryNumber( text.cod, totals.display.cod ),
			];
			if ( report.carts ) {
				numbers.push( summaryNumber( text.recovered, report.carts.recovered + ' / ' + report.carts.saved ) );
				numbers.push( summaryNumber( text.recValue, report.carts.display.recovered_value ) );
			}
			parts.push(
				el( components.SummaryList, { key: 'summary' }, function () {
					return numbers;
				} )
			);
		}

		var headers = [
			{ key: 'courier', label: text.courier, required: true, isLeftAligned: true },
			{ key: 'orders', label: text.orders, isNumeric: true },
			{ key: 'waybills', label: text.waybills, isNumeric: true },
			{ key: 'delivered', label: text.delivered, isNumeric: true },
			{ key: 'back', label: text.back, isNumeric: true },
			{ key: 'return_rate', label: text.returnRate, isNumeric: true },
			{ key: 'cod', label: text.cod, isNumeric: true },
			{ key: 'cost', label: text.cost, isNumeric: true },
		];
		var rows = ( report ? report.couriers : [] ).map( function ( row ) {
			return [
				{ display: row.courier, value: row.courier },
				{ display: String( row.orders ), value: row.orders },
				{ display: String( row.waybills ), value: row.waybills },
				{ display: String( row.delivered ), value: row.delivered },
				{ display: String( row.back ), value: row.back },
				{ display: row.display.return_rate, value: row.return_rate },
				{ display: row.display.cod, value: row.cod },
				{ display: row.display.cost, value: row.cost },
			];
		} );

		parts.push(
			el( components.TableCard, {
				key: 'table',
				title: text.byCourier,
				headers: headers,
				rows: rows,
				rowsPerPage: Math.max( rows.length, 1 ),
				totalRows: rows.length,
				isLoading: view.loading,
				query: query,
				showMenu: false,
				emptyMessage: text.none,
			} )
		);
		parts.push( el( 'p', { key: 'note', className: 'description' }, text.note ) );

		return el( wp.element.Fragment, null, parts );
	}

	wp.hooks.addFilter( 'woocommerce_admin_reports_list', 'nashenski/couriers', function ( reports ) {
		return reports.concat( [
			{
				report: data.report,
				title: text.title,
				component: Report,
				navArgs: { id: 'nashenski-analytics-couriers' },
			},
		] );
	} );
} )( window.wp, window.wc, window.nashenskiAnalytics );
