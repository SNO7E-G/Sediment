/**
 * Sediment — filter and sort the plugin list, and open the plugin a link from
 * the Plugins screen points at. The screen works without it; this only adds
 * conveniences, so it does nothing if the list is missing.
 */
( function () {
	'use strict';

	var list = document.querySelector( '[data-sdm-list]' );
	var toolbar = document.querySelector( '.sdm-toolbar' );
	if ( ! list || ! toolbar ) {
		return;
	}

	var rows = Array.prototype.slice.call( list.children );
	var filter = toolbar.querySelector( '[data-sdm-filter]' );
	var sort = toolbar.querySelector( '[data-sdm-sort]' );
	var count = toolbar.querySelector( '[data-sdm-count]' );
	var template = count.getAttribute( 'data-template' ) || '%1$s / %2$s';

	var orders = {
		left: function ( a, b ) {
			return Number( b.dataset.left ) - Number( a.dataset.left ) || byName( a, b );
		},
		autoload: function ( a, b ) {
			return Number( b.dataset.autoload ) - Number( a.dataset.autoload ) || orders.left( a, b );
		},
		name: byName,
		inactive: function ( a, b ) {
			return Number( a.dataset.active ) - Number( b.dataset.active ) || orders.left( a, b );
		}
	};

	function byName( a, b ) {
		return a.dataset.name.localeCompare( b.dataset.name );
	}

	function apply() {
		var needle = filter.value.trim().toLowerCase();
		var shown = 0;

		rows.slice().sort( orders[ sort.value ] || byName ).forEach( function ( row ) {
			var match = ! needle || row.dataset.name.indexOf( needle ) !== -1;
			row.hidden = ! match;
			shown += match ? 1 : 0;
			list.appendChild( row );
		} );

		count.textContent = template.replace( '%1$s', shown ).replace( '%2$s', rows.length );
	}

	function openTarget() {
		var id = window.location.hash.slice( 1 );
		var row = id ? document.getElementById( id ) : null;
		if ( ! row || ! list.contains( row ) ) {
			return;
		}
		var details = row.querySelector( 'details' );
		if ( details ) {
			details.open = true;
		}
		row.hidden = false;
		row.scrollIntoView( { block: 'start' } );
	}

	toolbar.hidden = false;
	filter.addEventListener( 'input', apply );
	sort.addEventListener( 'change', apply );
	window.addEventListener( 'hashchange', openTarget );

	apply();
	openTarget();
}() );
