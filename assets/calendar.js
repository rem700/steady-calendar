/**
 * Calmora Calendar front end.
 *
 * Colours are not hard-coded: they are derived from the page the calendar sits on
 * (text colour, link colour or the theme accent passed by the server), so the
 * calendar looks like part of the theme in light and dark designs alike.
 */
( function () {
	'use strict';

	// Width tiers of the calendar box itself (not the screen).
	var MOBILE = 520;
	var COMPACT = 700;
	var TINY = 360;

	/* ---------- colour helpers ---------- */

	function parseRgb( value ) {
		var m = /rgba?\(\s*([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,\s/]+([\d.]+%?))?/.exec( value || '' );
		if ( ! m ) {
			return null;
		}
		var a = m[ 4 ] === undefined ? 1 : ( m[ 4 ].indexOf( '%' ) > -1 ? parseFloat( m[ 4 ] ) / 100 : parseFloat( m[ 4 ] ) );
		return { r: +m[ 1 ], g: +m[ 2 ], b: +m[ 3 ], a: a };
	}

	function rgba( c, alpha ) {
		return 'rgba(' + Math.round( c.r ) + ',' + Math.round( c.g ) + ',' + Math.round( c.b ) + ',' + alpha + ')';
	}

	function luminance( c ) {
		var f = function ( v ) {
			v /= 255;
			return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
		};
		return 0.2126 * f( c.r ) + 0.7152 * f( c.g ) + 0.0722 * f( c.b );
	}

	function contrast( a, b ) {
		var l1 = luminance( a ) + 0.05;
		var l2 = luminance( b ) + 0.05;
		return l1 > l2 ? l1 / l2 : l2 / l1;
	}

	function mix( a, b, t ) {
		return { r: a.r + ( b.r - a.r ) * t, g: a.g + ( b.g - a.g ) * t, b: a.b + ( b.b - a.b ) * t, a: 1 };
	}

	/** Resolve any CSS colour (including var(...)) to rgb by letting the browser compute it. */
	function resolve( host, css, prop ) {
		var probe = document.createElement( 'span' );
		probe.style.cssText = 'position:absolute;width:0;height:0;overflow:hidden;visibility:hidden;';
		probe.style[ prop || 'color' ] = css;
		host.appendChild( probe );
		var out = parseRgb( getComputedStyle( probe )[ prop || 'color' ] );
		host.removeChild( probe );
		return out;
	}

	/** First non-transparent background going up the tree (the colour the calendar sits on). */
	function backgroundOf( node ) {
		while ( node && node.nodeType === 1 ) {
			var c = parseRgb( getComputedStyle( node ).backgroundColor );
			if ( c && c.a > 0.5 ) {
				return c;
			}
			node = node.parentElement;
		}
		return { r: 255, g: 255, b: 255, a: 1 };
	}

	/** The theme's accent: server-provided --calmora-accent, else link colour, else button colour. */
	function accentOf( host, text ) {
		var declared = getComputedStyle( host ).getPropertyValue( '--calmora-accent' ).trim();
		if ( declared ) {
			var d = resolve( host, declared );
			if ( d ) {
				return d;
			}
		}
		var a = document.createElement( 'a' );
		a.href = '#';
		a.textContent = 'x';
		a.style.cssText = 'position:absolute;visibility:hidden;';
		host.appendChild( a );
		var link = parseRgb( getComputedStyle( a ).color );
		host.removeChild( a );
		if ( link && contrast( link, text ) > 1.15 ) {
			return link;
		}
		var b = document.createElement( 'button' );
		b.className = 'wp-element-button';
		b.style.cssText = 'position:absolute;visibility:hidden;';
		host.appendChild( b );
		var btn = parseRgb( getComputedStyle( b ).backgroundColor );
		host.removeChild( b );
		if ( btn && btn.a > 0.5 && contrast( btn, { r: 255, g: 255, b: 255 } ) > 1.3 ) {
			return btn;
		}
		return link || text;
	}

	var BLACK = { r: 0, g: 0, b: 0, a: 1 };
	var WHITE = { r: 255, g: 255, b: 255, a: 1 };

	function readableOn( c ) {
		return contrast( c, WHITE ) >= contrast( c, BLACK ) ? WHITE : BLACK;
	}

	/** A colour the site owner set (any CSS colour or theme palette var), resolved to rgb. */
	function declared( host, name ) {
		var v = getComputedStyle( host ).getPropertyValue( name ).trim();
		return v ? resolve( host, v ) : null;
	}

	/**
	 * Turn the page's colours plus any colours chosen in the settings into the
	 * concrete values the stylesheet uses (suffix -c = computed). Text on coloured
	 * surfaces is picked for contrast unless the owner chose it explicitly.
	 */
	function applyTheme( host ) {
		var cs = getComputedStyle( host );
		var text = parseRgb( cs.color ) || BLACK;
		var surface = declared( host, '--calmora-surface' );
		var bg = surface && surface.a > 0.5 ? surface : backgroundOf( host );
		var accent = accentOf( host, text );
		var dark = luminance( bg ) < 0.4;
		var shade = dark ? WHITE : BLACK;

		var eventBg = declared( host, '--calmora-event-bg' ) || accent;
		var eventText = declared( host, '--calmora-event-text' ) || readableOn( eventBg );
		var buttonBg = declared( host, '--calmora-button-bg' ) || accent;
		var buttonText = declared( host, '--calmora-button-text' ) || readableOn( buttonBg );
		var grid = declared( host, '--calmora-grid' );
		var today = declared( host, '--calmora-today-bg' );
		var heading = declared( host, '--calmora-heading-color' );

		var vars = {
			'--calmora-text-c': rgba( text, 1 ),
			'--calmora-bg-c': rgba( bg, 1 ),
			'--calmora-accent-c': rgba( accent, 1 ),
			'--calmora-event-bg-c': rgba( eventBg, 1 ),
			'--calmora-event-text-c': rgba( eventText, 1 ),
			'--calmora-button-bg-c': rgba( buttonBg, 1 ),
			'--calmora-button-text-c': rgba( buttonText, 1 ),
			'--calmora-button-hover-c': rgba( mix( buttonBg, shade, 0.18 ), 1 ),
			'--calmora-grid-c': grid ? rgba( grid, grid.a ) : rgba( text, 0.16 ),
			'--calmora-today-c': today ? rgba( today, today.a ) : rgba( accent, dark ? 0.22 : 0.1 ),
			'--calmora-heading-c': heading ? rgba( heading, 1 ) : 'inherit',
			'--calmora-subtle-c': rgba( text, dark ? 0.08 : 0.05 ),
			'--calmora-muted-c': rgba( text, 0.68 ),
			'--calmora-soft-overlay': rgba( bg, dark ? 0.72 : 0.84 ),
		};

		// Heading font: borrow whatever the theme uses for <h2> in this spot.
		if ( host.classList.contains( 'sc-heading-font-heading' ) ) {
			var h = document.createElement( 'h2' );
			h.style.cssText = 'position:absolute;visibility:hidden;margin:0;';
			h.textContent = 'x';
			host.appendChild( h );
			var hs = getComputedStyle( h );
			vars[ '--calmora-heading-font' ] = hs.fontFamily;
			vars[ '--calmora-heading-weight' ] = hs.fontWeight;
			vars[ '--calmora-heading-transform' ] = hs.textTransform;
			vars[ '--calmora-heading-spacing' ] = hs.letterSpacing;
			host.removeChild( h );
		}

		Object.keys( vars ).forEach( function ( k ) {
			host.style.setProperty( k, vars[ k ] );
		} );
		host.classList.toggle( 'is-dark', dark );
	}

	/* ---------- language ---------- */

	/**
	 * Everything language-specific is looked up at run time from the page's locale:
	 * the browser's Intl data (date formats, 12/24 h clock, first day of the week)
	 * and FullCalendar's bundled locale files (calendar words like "all day").
	 * Nothing here lists languages.
	 */
	function intlLocale( tag ) {
		try {
			var ok = Intl.DateTimeFormat.supportedLocalesOf( [ tag ] );
			return ok.length ? ok[ 0 ] : undefined;
		} catch ( e ) {
			return undefined;
		}
	}

	/** FullCalendar locale object for "ru-RU" → "ru-ru", then "ru"; null if none ships. */
	function fcLocaleData( tag ) {
		var all = ( window.FullCalendar && FullCalendar.globalLocales ) || [];
		var wanted = String( tag || '' ).toLowerCase();
		var tries = [ wanted, wanted.split( '-' )[ 0 ] ];
		for ( var i = 0; i < tries.length; i++ ) {
			for ( var j = 0; j < all.length; j++ ) {
				if ( all[ j ].code === tries[ i ] ) {
					return all[ j ];
				}
			}
		}
		return null;
	}

	function uses12h( loc ) {
		try {
			var o = new Intl.DateTimeFormat( loc, { hour: 'numeric' } ).resolvedOptions();
			if ( o.hourCycle ) {
				return o.hourCycle === 'h11' || o.hourCycle === 'h12';
			}
			return !! o.hour12;
		} catch ( e ) {
			return false;
		}
	}

	/** First day of the week for a locale: Intl week info where the browser has it. */
	function weekStart( loc ) {
		try {
			var l = new Intl.Locale( loc );
			var info = typeof l.getWeekInfo === 'function' ? l.getWeekInfo() : l.weekInfo;
			if ( info && info.firstDay ) {
				return info.firstDay % 7; // Intl: 1 = Monday … 7 = Sunday; FullCalendar: 0 = Sunday.
			}
		} catch ( e ) {}
		return null;
	}

	/**
	 * Resolve the page language once: which tag Intl understands, which FullCalendar
	 * locale to load, clock and week start (unless the site chose its own settings).
	 */
	// Per-view options; button names come from the plugin's translation when it has one.
	function viewOptions( cfg, look ) {
		var out = { dayGridMonth: { displayEventTime: look.monthTimes !== false } };
		var names = cfg.viewNames;
		if ( names ) {
			[ 'dayGridMonth', 'timeGridWeek', 'dayGridWeek', 'timeGridDay', 'listMonth', 'listWeek', 'listYear' ].forEach( function ( v ) {
				var kind = v.indexOf( 'list' ) === 0 ? 'list' : ( /Month$/.test( v ) ? 'month' : ( /Day$/.test( v ) ? 'day' : 'week' ) );
				if ( names[ kind ] ) {
					out[ v ] = out[ v ] || {};
					out[ v ].buttonText = names[ kind ];
				}
			} );
		}
		return out;
	}

	function resolveLanguage( cfg ) {
		var loc = intlLocale( cfg.locale ) || intlLocale( String( cfg.locale ).split( '-' )[ 0 ] );
		var fc = fcLocaleData( cfg.locale );
		var lang = {
			intl: loc,
			fcCode: fc ? fc.code : 'en',
			hour12: cfg.formats === 'site' && cfg.hour12 !== null ? cfg.hour12 : uses12h( loc ),
			firstDay: null,
			allDayText: ( fc && ( fc.allDayText || ( fc.buttonText && fc.buttonText.allDay ) ) ) || cfg.labels.allDay,
		};
		if ( cfg.formats === 'site' && cfg.firstDay !== null ) {
			lang.firstDay = cfg.firstDay;
		} else if ( ! fc || ! fc.week ) {
			// FullCalendar has no data for this language: ask the browser instead.
			lang.firstDay = weekStart( loc || cfg.locale );
		}
		return lang;
	}

	/* ---------- event details dialog ---------- */

	function formatWhen( event, cfg, lang ) {
		var dateOpts = { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' };
		var timeOpts = { timeZone: 'UTC', hour: 'numeric', minute: '2-digit', hour12: lang.hour12 };
		var loc = lang.intl;
		var d = new Intl.DateTimeFormat( loc, dateOpts );
		var t = new Intl.DateTimeFormat( loc, timeOpts );
		var start = event.start;
		var end = event.end;

		if ( event.allDay ) {
			var last = end ? new Date( end.getTime() - 86400000 ) : start;
			var text = d.format( start );
			if ( last > start ) {
				text += ' – ' + d.format( last );
			}
			return text + ' · ' + lang.allDayText;
		}
		if ( ! end ) {
			return d.format( start ) + ', ' + t.format( start );
		}
		if ( start.toISOString().slice( 0, 10 ) === end.toISOString().slice( 0, 10 ) ) {
			return d.format( start ) + ', ' + t.format( start ) + ' – ' + t.format( end );
		}
		return d.format( start ) + ', ' + t.format( start ) + ' – ' + d.format( end ) + ', ' + t.format( end );
	}

	function makeDialog( host, cfg ) {
		var dlg = document.createElement( 'dialog' );
		dlg.className = 'calmora-calendar__dialog';
		dlg.setAttribute( 'aria-labelledby', 'sc-dlg-title-' + host.dataset.scId );
		dlg.innerHTML =
			'<div class="calmora-calendar__dialog-inner">' +
			'<button type="button" class="calmora-calendar__close" aria-label=""><span aria-hidden="true">×</span></button>' +
			'<h3 class="calmora-calendar__dialog-title"></h3>' +
			'<p class="calmora-calendar__dialog-when"></p>' +
			'<p class="calmora-calendar__dialog-location"></p>' +
			'<div class="calmora-calendar__dialog-description"></div>' +
			'<p class="calmora-calendar__dialog-actions"><a class="calmora-calendar__add" target="_blank" rel="noopener noreferrer"></a></p>' +
			'</div>';
		dlg.querySelector( '.calmora-calendar__dialog-title' ).id = 'sc-dlg-title-' + host.dataset.scId;
		dlg.querySelector( '.calmora-calendar__close' ).setAttribute( 'aria-label', cfg.labels.close );
		dlg.querySelector( '.calmora-calendar__close' ).addEventListener( 'click', function () {
			dlg.close();
		} );
		dlg.addEventListener( 'click', function ( e ) {
			// Click on the backdrop closes the dialog.
			if ( e.target === dlg ) {
				dlg.close();
			}
		} );
		host.appendChild( dlg );
		return dlg;
	}

	function showEvent( dlg, event, cfg, lang, opener ) {
		var p = event.extendedProps;
		dlg.querySelector( '.calmora-calendar__dialog-title' ).textContent = event.title;
		dlg.querySelector( '.calmora-calendar__dialog-when' ).textContent = formatWhen( event, cfg, lang );

		var loc = dlg.querySelector( '.calmora-calendar__dialog-location' );
		loc.textContent = '';
		if ( p.location ) {
			var a = document.createElement( 'a' );
			a.href = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent( p.location );
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			a.textContent = p.location;
			a.title = cfg.labels.openMap;
			loc.appendChild( a );
		}
		loc.hidden = ! p.location;

		var desc = dlg.querySelector( '.calmora-calendar__dialog-description' );
		// Description HTML is reduced on the server to a few safe tags (wp_kses).
		desc.innerHTML = p.description || '';
		desc.hidden = ! p.description;

		var add = dlg.querySelector( '.calmora-calendar__add' );
		add.textContent = cfg.labels.addToCalendar;
		add.href = p.addUrl || '#';
		add.parentNode.hidden = ! p.addUrl;

		dlg.onclose = function () {
			if ( opener && opener.focus ) {
				opener.focus();
			}
		};
		if ( typeof dlg.showModal === 'function' ) {
			dlg.showModal();
		} else {
			dlg.setAttribute( 'open', '' );
		}
	}

	/* ---------- calendar ---------- */

	var counter = 0;

	function init( host ) {
		if ( host.dataset.scReady ) {
			return;
		}
		host.dataset.scReady = '1';
		host.dataset.scId = String( ++counter );

		var cfg;
		try {
			cfg = JSON.parse( host.getAttribute( 'data-calmora-calendar' ) );
		} catch ( e ) {
			return;
		}
		if ( cfg.mode === 'availability' ) {
			initAvailability( host, cfg );
			return;
		}
		if ( ! window.FullCalendar ) {
			return; // Leave the server-rendered list in place.
		}

		applyTheme( host );
		var lang = resolveLanguage( cfg );
		if ( cfg.rtl ) {
			host.setAttribute( 'dir', 'rtl' );
		}

		var mount = document.createElement( 'div' );
		mount.className = 'calmora-calendar__app';
		host.appendChild( mount );
		var dlg = makeDialog( host, cfg );

		var narrow = function () {
			return host.clientWidth < MOBILE;
		};
		var userPicked = false;
		var initial = cfg.view;
		if ( cfg.mobileList && narrow() && initial !== 'listMonth' ) {
			initial = 'listMonth';
		}

		var errorBox = document.createElement( 'p' );
		errorBox.className = 'calmora-calendar__error';
		errorBox.hidden = true;
		errorBox.textContent = cfg.labels.loadError;
		host.appendChild( errorBox );

		var look = cfg.look || {};
		var views = cfg.views.slice();
		if ( views.indexOf( initial ) === -1 ) {
			views.push( initial );
		}
		var nav = 'prev,next' + ( look.todayButton === false ? '' : ' today' );
		var switcher = look.viewSwitcher === false || views.length < 2 ? '' : views.join( ',' );
		var toolbar = look.toolbar === 'title-left'
			? { left: 'title', center: '', right: nav + ( switcher ? ' ' + switcher : '' ) }
			: { left: nav, center: 'title', right: switcher };

		// Taller rows for longer steps, so an hour-long event in a 2-hour row stays readable.
		var stepMin = 30;
		if ( cfg.grid && cfg.grid.step ) {
			var parts = cfg.grid.step.split( ':' );
			stepMin = parseInt( parts[ 0 ], 10 ) * 60 + parseInt( parts[ 1 ], 10 );
			if ( stepMin > 30 ) {
				host.style.setProperty( '--calmora-slot-h', Math.min( 6, 1.5 + ( stepMin - 30 ) / 30 * 1.1 ).toFixed( 2 ) + 'em' );
			}
		}

		var hiddenCals = {};
		var calendar = new FullCalendar.Calendar( mount, {
			initialView: initial,
			locale: lang.fcCode,
			timeZone: 'UTC', // Events arrive as site-local wall-clock times; show them unchanged.
			now: cfg.now,
			height: 'auto',
			dayMaxEvents: true,
			nowIndicator: true,
			// With a day view on offer, clicking a date in the month opens that day.
			navLinks: views.indexOf( 'timeGridDay' ) > -1,
			navLinkDayClick: 'timeGridDay',
			slotMinTime: ( cfg.grid && cfg.grid.start ) || '00:00:00',
			slotMaxTime: ( cfg.grid && cfg.grid.end ) || '24:00:00',
			slotDuration: ( cfg.grid && cfg.grid.step ) || '00:30:00',
			slotLabelInterval: ( cfg.grid && cfg.grid.step ) || '01:00:00',
			scrollTime: ( cfg.grid && cfg.grid.start ) || '08:00:00',
			headerToolbar: toolbar,
			weekends: look.weekends !== false,
			weekNumbers: !! look.weekNumbers,
			eventDisplay: look.eventStyle === 'dot' ? 'list-item' : 'auto',
			views: viewOptions( cfg, look ),
			// Week grid in a tight box: weekday letter above the day number (no "П, 26" squeeze).
			dayHeaderContent: function ( arg ) {
				if ( arg.view.type !== 'timeGridWeek' || host.clientWidth >= MOBILE ) {
					return arg.text;
				}
				var wd = new Intl.DateTimeFormat( lang.intl, { weekday: 'narrow', timeZone: 'UTC' } ).format( arg.date );
				var span = document.createElement( 'span' );
				span.className = 'calmora-calendar__dh';
				var a = document.createElement( 'b' );
				a.textContent = wd;
				var n = document.createElement( 'span' );
				n.textContent = String( arg.date.getUTCDate() );
				span.appendChild( a );
				span.appendChild( n );
				return { domNodes: [ span ] };
			},
			buttonText: cfg.viewNames && cfg.viewNames.today ? { today: cfg.viewNames.today } : undefined,
			eventTimeFormat: { hour: 'numeric', minute: '2-digit', meridiem: 'short', hour12: lang.hour12 },
			slotLabelFormat: { hour: 'numeric', minute: '2-digit', meridiem: 'short', hour12: lang.hour12 },
			// Rows of an hour or more are labelled as ranges ("10:00–12:00"), so it is clear
			// where the day ends, not only where each row starts.
			slotLabelContent: function ( arg ) {
				if ( stepMin < 60 ) {
					return arg.text;
				}
				var f = new Intl.DateTimeFormat( lang.intl, { timeZone: 'UTC', hour: 'numeric', minute: '2-digit', hour12: lang.hour12 } );
				var end = new Date( arg.date.getTime() + stepMin * 60000 );
				var limit = cfg.grid && cfg.grid.end ? cfg.grid.end.split( ':' ) : null;
				if ( limit ) {
					var max = new Date( arg.date.getTime() );
					max.setUTCHours( parseInt( limit[ 0 ], 10 ), parseInt( limit[ 1 ], 10 ), 0, 0 );
					if ( end > max ) {
						end = max;
					}
				}
				var span = document.createElement( 'span' );
				span.className = 'calmora-calendar__slot-range';
				span.textContent = f.format( arg.date ) + '–' + f.format( end );
				return { domNodes: [ span ] };
			},
			// Titles for private / untitled events are added here, in the page's language.
			eventDataTransform: function ( e ) {
				if ( e.extendedProps && e.extendedProps.private ) {
					e.title = cfg.labels.busy;
				} else if ( ! e.title ) {
					e.title = cfg.labels.noTitle;
				}
				return e;
			},
			events: {
				url: cfg.endpoint,
				// A function, so switching calendars off in the legend changes the next request.
				extraParams: function () {
					var visible = cfg.keys.filter( function ( k ) {
						return ! hiddenCals[ k ];
					} );
					return { keys: visible.length ? visible.join( ',' ) : '-', colors: cfg.colors };
				},
				failure: function () {
					errorBox.hidden = false;
				},
				success: function () {
					errorBox.hidden = true;
				},
			},
			eventClick: function ( info ) {
				info.jsEvent.preventDefault();
				showEvent( dlg, info.event, cfg, lang, info.el );
			},
			eventDidMount: function ( info ) {
				// Make events reachable and announceable from the keyboard.
				info.el.setAttribute( 'tabindex', '0' );
				info.el.setAttribute( 'role', 'button' );
				// Titles may be hidden in a tight box; keep them available on hover / to screen readers.
				info.el.setAttribute( 'title', info.event.title );
				info.el.setAttribute( 'aria-label', info.event.title );
				info.el.addEventListener( 'keydown', function ( e ) {
					if ( e.key === 'Enter' || e.key === ' ' ) {
						e.preventDefault();
						showEvent( dlg, info.event, cfg, lang, info.el );
					}
				} );
			},
			viewDidMount: function () {
				applySize();
			},
			loading: function ( on ) {
				host.classList.toggle( 'is-loading', on );
			},
		} );

		// Fit the box: size classes plus shorter weekday headers when space is tight.
		var lastHeader = '';
		function headerFormat( type, w ) {
			if ( type.indexOf( 'list' ) === 0 ) {
				return null;
			}
			if ( /Month$/.test( type ) ) {
				return w < MOBILE ? { weekday: 'narrow' } : { weekday: 'short' };
			}
			if ( type === 'timeGridDay' ) {
				return { weekday: 'long', day: 'numeric', month: 'long' };
			}
			if ( w < MOBILE ) {
				return { weekday: 'narrow', day: 'numeric' };
			}
			return w < COMPACT
				? { weekday: 'short', day: 'numeric' }
				: { weekday: 'short', month: 'numeric', day: 'numeric', omitCommas: true };
		}
		function applySize() {
			var w = host.clientWidth;
			if ( ! w ) {
				return;
			}
			host.classList.toggle( 'is-compact', w < COMPACT );
			host.classList.toggle( 'is-narrow', w < MOBILE );
			host.classList.toggle( 'is-tiny', w < TINY );
			if ( ! calendar ) {
				return;
			}
			var fmt = headerFormat( calendar.view.type, w );
			var key = JSON.stringify( fmt );
			if ( fmt && key !== lastHeader ) {
				lastHeader = key;
				// Deferred: changing options while FullCalendar is mounting a view is not allowed.
				setTimeout( function () {
					calendar.setOption( 'dayHeaderFormat', fmt );
				}, 0 );
			}
		}

		if ( lang.firstDay !== null ) {
			calendar.setOption( 'firstDay', lang.firstDay );
		}
		calendar.render();
		host.classList.add( 'is-ready' );
		if ( cfg.legend && cfg.legend.length > 1 ) {
			host.insertBefore( makeLegend( cfg, hiddenCals, calendar ), errorBox );
		}

		// Remember that the visitor chose a view so resizing does not override it.
		mount.addEventListener( 'click', function ( e ) {
			if ( e.target.closest && e.target.closest( '.fc-button, [data-navlink]' ) && ! e.target.closest( '.fc-prev-button,.fc-next-button,.fc-today-button' ) ) {
				userPicked = true;
			}
		} );

		applySize();
		if ( 'ResizeObserver' in window ) {
			var wasNarrow = narrow();
			var lastWidth = host.clientWidth;
			var frame = 0;
			new ResizeObserver( function () {
				cancelAnimationFrame( frame );
				frame = requestAnimationFrame( function () {
					// Only width matters; height changes (content, loading) must not feed back into a loop.
					if ( host.clientWidth === lastWidth ) {
						return;
					}
					lastWidth = host.clientWidth;
					var now = narrow();
					applySize();
					if ( cfg.mobileList && now !== wasNarrow && ! userPicked ) {
						calendar.changeView( now ? 'listMonth' : cfg.view );
					}
					wasNarrow = now;
					calendar.updateSize();
				} );
			} ).observe( host );
		} else {
			window.addEventListener( 'resize', applySize );
		}
	}

	/* ---------- legend ---------- */

	/** One toggle per combined calendar: colour, name, on/off. */
	function makeLegend( cfg, hidden, calendar ) {
		var box = document.createElement( 'div' );
		box.className = 'calmora-calendar__legend';
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-label', cfg.labels.legend );
		cfg.legend.forEach( function ( item ) {
			var b = document.createElement( 'button' );
			b.type = 'button';
			b.className = 'calmora-calendar__legend-item';
			b.setAttribute( 'aria-pressed', 'true' );
			var sw = document.createElement( 'span' );
			sw.className = 'calmora-calendar__legend-swatch';
			sw.setAttribute( 'aria-hidden', 'true' );
			if ( item.color ) {
				sw.style.background = item.color;
				sw.style.borderColor = item.color;
			}
			var label = document.createElement( 'span' );
			label.textContent = item.name;
			b.appendChild( sw );
			b.appendChild( label );
			b.addEventListener( 'click', function () {
				hidden[ item.key ] = ! hidden[ item.key ];
				b.setAttribute( 'aria-pressed', hidden[ item.key ] ? 'false' : 'true' );
				calendar.refetchEvents();
			} );
			box.appendChild( b );
		} );
		return box;
	}

	/* ---------- free slots ---------- */

	function ymd( d ) {
		return d.toISOString().slice( 0, 10 );
	}

	function addDays( dateStr, n ) {
		var d = new Date( dateStr + 'T00:00:00Z' );
		d.setUTCDate( d.getUTCDate() + n );
		return ymd( d );
	}

	/** "2026-10-29" + "10:00" as a Date whose UTC fields hold that wall-clock time. */
	function wall( dateStr, clock ) {
		return new Date( dateStr + 'T' + ( clock || '00:00' ) + ':00Z' );
	}

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( text !== undefined ) {
			n.textContent = text;
		}
		return n;
	}

	function copyText( text ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			return navigator.clipboard.writeText( text ).catch( function () {} );
		}
		var ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.style.cssText = 'position:fixed;opacity:0;';
		document.body.appendChild( ta );
		ta.select();
		try {
			document.execCommand( 'copy' );
		} catch ( e ) {}
		document.body.removeChild( ta );
		return Promise.resolve();
	}

	/**
	 * Free slots: days with bookable times. Only times come from the server — no events.
	 * Picking a time opens a small panel with ready-made requests (e-mail, WhatsApp, …).
	 */
	function initAvailability( host, cfg ) {
		applyTheme( host );
		var lang = resolveLanguage( cfg );
		if ( cfg.rtl ) {
			host.setAttribute( 'dir', 'rtl' );
		}
		host.classList.add( 'is-ready' );

		var fmtDay = new Intl.DateTimeFormat( lang.intl, { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'short' } );
		var fmtLong = new Intl.DateTimeFormat( lang.intl, { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' } );
		var fmtTime = new Intl.DateTimeFormat( lang.intl, { timeZone: 'UTC', hour: 'numeric', minute: '2-digit', hour12: lang.hour12 } );
		var fmtRangeStart = new Intl.DateTimeFormat( lang.intl, { timeZone: 'UTC', day: 'numeric', month: 'short' } );
		var fmtRangeEnd = new Intl.DateTimeFormat( lang.intl, { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' } );

		var app = el( 'div', 'calmora-calendar__av' );
		var bar = el( 'div', 'calmora-calendar__av-bar' );
		var title = el( 'h2', 'calmora-calendar__av-title' );
		title.setAttribute( 'aria-live', 'polite' );
		var nav = el( 'div', 'calmora-calendar__av-nav' );
		var prev = el( 'button', 'calmora-calendar__btn calmora-calendar__btn--icon' );
		var next = el( 'button', 'calmora-calendar__btn calmora-calendar__btn--icon' );
		prev.type = next.type = 'button';
		prev.setAttribute( 'aria-label', cfg.labels.prev );
		next.setAttribute( 'aria-label', cfg.labels.next );
		prev.innerHTML = '<span aria-hidden="true">‹</span>';
		next.innerHTML = '<span aria-hidden="true">›</span>';
		nav.appendChild( prev );
		nav.appendChild( next );
		bar.appendChild( title );
		bar.appendChild( nav );
		var grid = el( 'div', 'calmora-calendar__av-days' );
		var note = el( 'div', 'calmora-calendar__av-note' );
		note.hidden = true;
		var errorBox = el( 'p', 'calmora-calendar__error', cfg.labels.loadError );
		errorBox.hidden = true;
		app.appendChild( bar );
		app.appendChild( grid );
		app.appendChild( note );
		app.appendChild( errorBox );
		host.appendChild( app );

		if ( cfg.canEdit && ! Object.keys( cfg.actions ).some( function ( k ) {
			return cfg.actions[ k ];
		} ) ) {
			app.appendChild( el( 'p', 'calmora-calendar__notice', cfg.labels.setupHint ) );
		}

		var dlg = makeRequestDialog( host, cfg );
		var start = null;
		var today = null;
		var last = null;

		function sizeClasses() {
			var w = host.clientWidth;
			host.classList.toggle( 'is-compact', w < COMPACT );
			host.classList.toggle( 'is-narrow', w < MOBILE );
			host.classList.toggle( 'is-tiny', w < TINY );
		}
		sizeClasses();
		if ( 'ResizeObserver' in window ) {
			var lastW = host.clientWidth;
			new ResizeObserver( function () {
				if ( host.clientWidth !== lastW ) {
					lastW = host.clientWidth;
					sizeClasses();
				}
			} ).observe( host );
		}

		function render( data ) {
			today = data.today;
			last = data.last;
			grid.textContent = '';
			var first = data.days[ 0 ].date;
			var lastShown = data.days[ data.days.length - 1 ].date;
			title.textContent = fmtRangeStart.format( wall( first ) ) + ' – ' + fmtRangeEnd.format( wall( lastShown ) );
			prev.disabled = first <= today;
			next.disabled = addDays( lastShown, 1 ) > last;

			var any = false;
			data.days.forEach( function ( day ) {
				var col = el( 'section', 'calmora-calendar__av-day' );
				if ( day.date === today ) {
					col.classList.add( 'is-today' );
				}
				if ( day.date > last ) {
					col.classList.add( 'is-beyond' );
				}
				var h = el( 'h3', 'calmora-calendar__av-date', fmtDay.format( wall( day.date ) ) );
				col.appendChild( h );
				var list = el( 'div', 'calmora-calendar__av-slots' );
				list.setAttribute( 'role', 'list' );
				list.setAttribute( 'aria-label', cfg.labels.slotsFor + ': ' + fmtLong.format( wall( day.date ) ) );
				if ( ! day.slots.length ) {
					col.classList.add( 'is-empty' );
					list.appendChild( el( 'span', 'calmora-calendar__av-none', cfg.labels.noSlots ) );
				}
				day.slots.forEach( function ( slot ) {
					any = true;
					var b = el( 'button', 'calmora-calendar__slot', fmtTime.format( wall( day.date, slot.start ) ) );
					b.type = 'button';
					b.setAttribute( 'role', 'listitem' );
					b.setAttribute( 'aria-label', fmtLong.format( wall( day.date ) ) + ', ' + fmtTime.format( wall( day.date, slot.start ) ) + ' – ' + fmtTime.format( wall( day.date, slot.end ) ) );
					b.addEventListener( 'click', function () {
						openRequest( dlg, cfg, {
							date: day.date,
							start: slot.start,
							end: slot.end,
							longDate: fmtLong.format( wall( day.date ) ),
							time: fmtTime.format( wall( day.date, slot.start ) ) + '–' + fmtTime.format( wall( day.date, slot.end ) ),
						}, b );
					} );
					list.appendChild( b );
				} );
				col.appendChild( list );
				grid.appendChild( col );
			} );

			note.textContent = '';
			note.hidden = any;
			if ( ! any ) {
				if ( data.next ) {
					note.appendChild( el( 'span', '', cfg.labels.noneInRange + ' ' ) );
					var jump = el( 'button', 'calmora-calendar__btn', cfg.labels.nextFree + ' ' + fmtDay.format( wall( data.next ) ) );
					jump.type = 'button';
					jump.addEventListener( 'click', function () {
						load( data.next );
					} );
					note.appendChild( jump );
				} else {
					note.appendChild( el( 'span', '', cfg.labels.noMore ) );
				}
			}
		}

		function load( from ) {
			host.classList.add( 'is-loading' );
			var url = cfg.endpoint + ( cfg.endpoint.indexOf( '?' ) > -1 ? '&' : '?' ) +
				'start=' + encodeURIComponent( from || '' ) + '&days=' + ( cfg.days || 7 ) + '&keys=' + encodeURIComponent( cfg.keys.join( ',' ) ) + '&sig=' + encodeURIComponent( cfg.sig || '' );
			fetch( url, { credentials: 'same-origin' } )
				.then( function ( r ) {
					if ( ! r.ok ) {
						throw new Error( r.status );
					}
					return r.json();
				} )
				.then( function ( data ) {
					errorBox.hidden = true;
					start = data.days[ 0 ].date;
					render( data );
				} )
				.catch( function () {
					errorBox.hidden = false;
				} )
				.then( function () {
					host.classList.remove( 'is-loading' );
				} );
		}

		prev.addEventListener( 'click', function () {
			var p = addDays( start, -( cfg.days || 7 ) );
			load( p < today ? today : p );
		} );
		next.addEventListener( 'click', function () {
			load( addDays( start, cfg.days || 7 ) );
		} );
		load( '' );
	}

	function makeRequestDialog( host, cfg ) {
		var dlg = document.createElement( 'dialog' );
		dlg.className = 'calmora-calendar__dialog calmora-calendar__request';
		dlg.innerHTML =
			'<div class="calmora-calendar__dialog-inner">' +
			'<button type="button" class="calmora-calendar__close"><span aria-hidden="true">×</span></button>' +
			'<h3 class="calmora-calendar__dialog-title"></h3>' +
			'<p class="calmora-calendar__dialog-when"></p>' +
			'<p class="calmora-calendar__request-how"></p>' +
			'<div class="calmora-calendar__request-actions"></div>' +
			'<p class="calmora-calendar__request-copied" hidden></p>' +
			'</div>';
		var id = 'sc-req-title-' + ( ++counter );
		dlg.setAttribute( 'aria-labelledby', id );
		dlg.querySelector( '.calmora-calendar__dialog-title' ).id = id;
		dlg.querySelector( '.calmora-calendar__close' ).setAttribute( 'aria-label', cfg.labels.close );
		dlg.querySelector( '.calmora-calendar__close' ).addEventListener( 'click', function () {
			dlg.close();
		} );
		dlg.addEventListener( 'click', function ( e ) {
			if ( e.target === dlg ) {
				dlg.close();
			}
		} );
		host.appendChild( dlg );
		return dlg;
	}

	function fill( template, slot, encode ) {
		var map = {
			'{date}': slot.longDate,
			'{time}': slot.time,
			'{start}': slot.date + ' ' + slot.start,
			'{end}': slot.date + ' ' + slot.end,
		};
		return template.replace( /\{(date|time|start|end)\}/g, function ( m ) {
			return encode ? encodeURIComponent( map[ m ] ) : map[ m ];
		} );
	}

	function openRequest( dlg, cfg, slot, opener ) {
		var a = cfg.actions || {};
		var message = fill( cfg.message, slot, false );
		dlg.querySelector( '.calmora-calendar__dialog-title' ).textContent = cfg.labels.chosen;
		dlg.querySelector( '.calmora-calendar__dialog-when' ).textContent = slot.longDate + ', ' + slot.time;
		var how = dlg.querySelector( '.calmora-calendar__request-how' );
		var box = dlg.querySelector( '.calmora-calendar__request-actions' );
		var copied = dlg.querySelector( '.calmora-calendar__request-copied' );
		box.textContent = '';
		copied.hidden = true;

		var links = [];
		if ( a.url ) {
			links.push( { key: 'url', href: fill( a.url, slot, true ) } );
		}
		if ( a.whatsapp ) {
			links.push( { key: 'whatsapp', href: 'https://wa.me/' + a.whatsapp + '?text=' + encodeURIComponent( message ) } );
		}
		if ( a.telegram ) {
			links.push( { key: 'telegram', href: 'https://t.me/' + a.telegram, copy: true } );
		}
		if ( a.instagram ) {
			links.push( { key: 'instagram', href: 'https://ig.me/m/' + a.instagram, copy: true } );
		}
		if ( a.email ) {
			links.push( { key: 'email', href: 'mailto:' + a.email + '?subject=' + encodeURIComponent( cfg.subject ) + '&body=' + encodeURIComponent( message ) } );
		}
		how.textContent = links.length ? cfg.labels.how : cfg.labels.noAction;

		links.forEach( function ( l ) {
			var link = el( 'a', 'calmora-calendar__btn calmora-calendar__request-' + l.key, cfg.labels[ l.key ] );
			link.href = l.href;
			if ( l.key !== 'email' ) {
				link.target = '_blank';
				link.rel = 'noopener noreferrer';
			}
			if ( l.copy ) {
				link.addEventListener( 'click', function () {
					copyText( message );
					copied.textContent = cfg.labels.copied;
					copied.hidden = false;
				} );
			}
			box.appendChild( link );
		} );

		dlg.onclose = function () {
			if ( opener && opener.focus ) {
				opener.focus();
			}
		};
		if ( typeof dlg.showModal === 'function' ) {
			dlg.showModal();
		} else {
			dlg.setAttribute( 'open', '' );
		}
	}

	/* ---------- start ---------- */

	window.CalmoraCalendar = { init: init };

	// Normally the loader (assets/loader.js) calls init() when a calendar scrolls near.
	// Without it (e.g. a theme that enqueues this file directly), start everything now.
	if ( ! window.calmoraCalendarLoader ) {
		var boot = function () {
			var nodes = document.querySelectorAll( '[data-calmora-calendar]' );
			for ( var i = 0; i < nodes.length; i++ ) {
				init( nodes[ i ] );
			}
		};
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', boot );
		} else {
			boot();
		}
	}
} )();
