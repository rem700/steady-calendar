/**
 * Calmora Calendar loader: the only script that ships with the page.
 *
 * The calendar scripts (FullCalendar and the plugin's own code) are fetched only when a
 * calendar is close to scrolling into view, so a calendar far down a long page, or on a
 * page most visitors never scroll through, costs nothing up front. Until then the
 * server-rendered list of upcoming events is shown, which is also what search engines see.
 */
( function () {
	'use strict';

	var conf = window.calmoraCalendarLoader;
	if ( ! conf ) {
		return;
	}
	var pending = {};

	function load( src ) {
		if ( ! pending[ src ] ) {
			pending[ src ] = new Promise( function ( resolve, reject ) {
				var s = document.createElement( 'script' );
				s.src = src;
				s.async = false; // Keep execution order: FullCalendar, its languages, then the app.
				s.onload = resolve;
				s.onerror = reject;
				document.head.appendChild( s );
			} );
		}
		return pending[ src ];
	}

	function loadAll( list ) {
		return list.reduce( function ( chain, src ) {
			return chain.then( function () {
				return load( src );
			} );
		}, Promise.resolve() );
	}

	function modeOf( node ) {
		try {
			return JSON.parse( node.getAttribute( 'data-calmora-calendar' ) ).mode || 'calendar';
		} catch ( e ) {
			return 'calendar';
		}
	}

	function start( node ) {
		if ( node.dataset.scLoading ) {
			return;
		}
		node.dataset.scLoading = '1';
		var scripts = ( modeOf( node ) === 'availability' ? [] : conf.fc ).concat( [ conf.app ] );
		loadAll( scripts )
			.then( function () {
				if ( window.CalmoraCalendar ) {
					window.CalmoraCalendar.init( node );
				}
			} )
			.catch( function () {
				// Network trouble: keep the server-rendered list.
			} );
	}

	function boot() {
		var nodes = document.querySelectorAll( '[data-calmora-calendar]' );
		if ( ! nodes.length ) {
			return;
		}
		if ( ! ( 'IntersectionObserver' in window ) ) {
			Array.prototype.forEach.call( nodes, start );
			return;
		}
		var io = new IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						io.unobserve( entry.target );
						start( entry.target );
					}
				} );
			},
			{ rootMargin: '600px 0px' }
		);
		Array.prototype.forEach.call( nodes, function ( node ) {
			io.observe( node );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
