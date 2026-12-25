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

/**
 * Narrow one plugin's items down to those that stay, those in the database, or
 * the likely ones, and by name.
 */
( function () {
	'use strict';

	Array.prototype.forEach.call( document.querySelectorAll( '[data-sdm-picks]' ), function ( bar ) {
		var details = bar.parentNode;
		var rows = Array.prototype.slice.call( details.querySelectorAll( '[data-sdm-item]' ) );
		var blocks = details.querySelectorAll( '.sdm-items--stack, .sdm-likely' );
		var chips = Array.prototype.slice.call( bar.querySelectorAll( '[data-sdm-show]' ) );
		var find = bar.querySelector( '[data-sdm-find]' );
		var none = bar.querySelector( '[data-sdm-none]' );
		var show = '';

		function apply() {
			var needle = find.value.trim().toLowerCase();
			var shown = 0;

			rows.forEach( function ( row ) {
				var match = ( ! show || row.dataset.sdmItem.split( ' ' ).indexOf( show ) !== -1 ) &&
					( ! needle || row.querySelector( 'code' ).textContent.toLowerCase().indexOf( needle ) !== -1 );
				row.hidden = ! match;
				shown += match ? 1 : 0;
			} );
			// A table with nothing left in it goes too, heading and all.
			Array.prototype.forEach.call( blocks, function ( block ) {
				block.hidden = ! block.querySelector( '[data-sdm-item]:not([hidden])' );
			} );
			none.textContent = shown ? '' : none.dataset.text;
		}

		chips.forEach( function ( chip ) {
			chip.addEventListener( 'click', function () {
				show = chip.dataset.sdmShow;
				chips.forEach( function ( other ) {
					other.setAttribute( 'aria-pressed', String( other === chip ) );
				} );
				apply();
			} );
		} );
		find.addEventListener( 'input', apply );
		bar.hidden = false;
	} );
}() );

/**
 * The scan: ask for one step after another until the server says it is done.
 * Each step saves its progress, so leaving the page only pauses it. Without
 * this script the button still works, one step per click.
 */
( function () {
	'use strict';

	var settings = window.sedimentScan;
	var forms = document.querySelectorAll( '[data-sdm-scan]' );
	if ( ! settings || ! window.fetch || ! window.FormData ) {
		return;
	}

	Array.prototype.forEach.call( forms, function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			run( form );
		} );
	} );

	function run( form ) {
		var box = form.querySelector( '.sdm-progress' );
		var bar = box.querySelector( 'progress' );
		var text = box.querySelector( 'p' );
		var failures = 0;

		Array.prototype.forEach.call( forms, function ( other ) {
			other.querySelector( 'button' ).disabled = true;
		} );
		box.hidden = false;
		say( settings.starting );
		step( true );

		function say( message ) {
			// Screen readers announce every change, so only say something new.
			if ( text.textContent !== message ) {
				text.textContent = message;
			}
		}

		function step( begin ) {
			var body = new FormData( form );
			if ( begin ) {
				body.append( 'begin', '1' );
			}
			window.fetch( settings.url, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					if ( response.status === 403 ) {
						failures = Infinity; // Signed out or not allowed: asking again will not help.
					}
					if ( ! response.ok ) {
						throw new Error( response.status );
					}
					return response.json();
				} )
				.then( function ( answer ) {
					var progress = answer.data;
					if ( ! answer.success || ! progress ) {
						throw new Error( 'refused' );
					}
					failures = 0;
					if ( progress.finished ) {
						bar.value = 100;
						window.location.assign( settings.done + '&view=' + encodeURIComponent( form.elements.view.value ) );
						return;
					}
					bar.value = progress.percent;
					if ( progress.name ) {
						say( settings.reading.replace( '%1$s', function () { return progress.name; } ).replace( '%2$s', progress.done ).replace( '%3$s', progress.total ) );
					}
					// Busy: another tab is scanning. Look in again shortly.
					window.setTimeout( function () { step( begin && progress.busy ); }, progress.busy ? 3000 : 100 );
				} )
				.catch( function () {
					failures++;
					// A host that stops a step is asked for a smaller one next. The
					// waits add up to more than the minute a dead step can hold the lock.
					if ( failures > 8 ) {
						say( settings.failed );
						return;
					}
					say( settings.retrying );
					window.setTimeout( function () { step( begin ); }, 2000 * failures );
				} );
		}
	}
}() );
