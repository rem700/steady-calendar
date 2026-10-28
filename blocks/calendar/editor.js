/**
 * Block editor UI for Steady Calendar. Plain JS (no build step).
 * The preview is the server-rendered event list; the interactive calendar
 * appears on the published page.
 */
( function ( wp ) {
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var _x = wp.i18n._x;
	var be = wp.blockEditor;
	var c = wp.components;
	var ServerSideRender = wp.serverSideRender;

	function CalendarPicker( props ) {
		var state = useState( null );
		var calendars = state[ 0 ];
		var setCalendars = state[ 1 ];

		useEffect( function () {
			wp.apiFetch( { path: '/steady-calendar/v1/calendars' } )
				.then( setCalendars )
				.catch( function () {
					setCalendars( [] );
				} );
		}, [] );

		if ( null === calendars ) {
			return el( c.Spinner );
		}
		if ( ! calendars.length ) {
			return el(
				'p',
				null,
				__( 'No calendars yet. Go to Steady Calendar in the admin menu to add a calendar link or connect Google.', 'steady-calendar' )
			);
		}

		var chosen = props.value || [];
		return el(
			'div',
			null,
			el( 'p', { className: 'components-base-control__help' }, __( 'Leave all unticked to use every calendar.', 'steady-calendar' ) ),
			calendars.map( function ( cal ) {
				return el( c.CheckboxControl, {
					key: cal.key,
					label: cal.name + ( 'hidden' === cal.privacy ? ' — ' + __( 'hidden, blocks free slots only', 'steady-calendar' ) : '' ),
					checked: chosen.indexOf( cal.key ) !== -1,
					onChange: function ( on ) {
						var next = chosen.filter( function ( k ) {
							return k !== cal.key;
						} );
						if ( on ) {
							next.push( cal.key );
						}
						props.onChange( next );
					},
				} );
			} )
		);
	}

	/* ---------- appearance ---------- */

	function usePalette() {
		if ( be.useSettings ) {
			return be.useSettings( 'color.palette' )[ 0 ] || [];
		}
		return ( be.useSetting && be.useSetting( 'color.palette' ) ) || [];
	}

	/** Theme palette colours are stored as CSS variables so the block follows later palette edits. */
	function toStored( hex, palette ) {
		if ( ! hex ) {
			return '';
		}
		var hit = palette.filter( function ( p ) {
			return p.color && p.color.toLowerCase() === hex.toLowerCase();
		} )[ 0 ];
		return hit ? 'var(--wp--preset--color--' + hit.slug + ')' : hex;
	}

	function toHex( stored, palette ) {
		var m = /^var\(--wp--preset--color--([a-z0-9-]+)\)$/.exec( stored || '' );
		if ( ! m ) {
			return stored || undefined;
		}
		var hit = palette.filter( function ( p ) {
			return p.slug === m[ 1 ];
		} )[ 0 ];
		return hit ? hit.color : undefined;
	}

	var DEFAULT = __( 'Default (site settings)', 'steady-calendar' );

	function choice( label, key, look, setLook, options, help ) {
		return el( c.SelectControl, {
			label: label,
			help: help,
			value: look[ key ] || '',
			options: [ { label: DEFAULT, value: '' } ].concat( options ),
			onChange: function ( v ) {
				setLook( key, v );
			},
		} );
	}

	function AppearancePanels( props ) {
		var look = props.value || {};
		var palette = usePalette();
		var setLook = function ( key, value ) {
			var next = Object.assign( {}, look );
			if ( value === '' || value === undefined || value === null ) {
				delete next[ key ];
			} else {
				next[ key ] = value;
			}
			props.onChange( next );
		};
		var colour = function ( key, label ) {
			return {
				label: label,
				value: toHex( look[ key ], palette ),
				onChange: function ( hex ) {
					setLook( key, toStored( hex, palette ) );
				},
			};
		};
		var yesNo = [
			{ label: __( 'Show', 'steady-calendar' ), value: 'yes' },
			{ label: __( 'Hide', 'steady-calendar' ), value: 'no' },
		];

		return [
			el( be.PanelColorSettings, {
				key: 'colors',
				title: __( 'Calendar colours', 'steady-calendar' ),
				initialOpen: false,
				enableAlpha: true,
				__experimentalIsRenderedInSidebar: true,
				colorSettings: [
					colour( 'accent', __( 'Accent', 'steady-calendar' ) ),
					colour( 'event_bg', __( 'Event background', 'steady-calendar' ) ),
					colour( 'event_text', __( 'Event text', 'steady-calendar' ) ),
					colour( 'button_bg', __( 'Buttons', 'steady-calendar' ) ),
					colour( 'button_text', __( 'Button text', 'steady-calendar' ) ),
					colour( 'today_bg', __( 'Today highlight', 'steady-calendar' ) ),
					colour( 'grid_color', __( 'Grid lines', 'steady-calendar' ) ),
					colour( 'surface', __( 'Calendar background', 'steady-calendar' ) ),
					colour( 'heading_color', __( 'Title', 'steady-calendar' ) ),
				],
			} ),
			el(
				c.PanelBody,
				{ key: 'type', title: __( 'Typography & shape', 'steady-calendar' ), initialOpen: false },
				choice( __( 'Title font', 'steady-calendar' ), 'heading_font', look, setLook, [
					{ label: __( 'Same as headings in the theme', 'steady-calendar' ), value: 'heading' },
					{ label: __( 'Same as body text', 'steady-calendar' ), value: 'body' },
				] ),
				choice( __( 'Title size', 'steady-calendar' ), 'title_size', look, setLook, [
					{ label: 'S', value: 's' }, { label: 'M', value: 'm' }, { label: 'L', value: 'l' }, { label: 'XL', value: 'xl' },
				] ),
				choice( __( 'Event text size', 'steady-calendar' ), 'event_size', look, setLook, [
					{ label: 'S', value: 's' }, { label: 'M', value: 'm' }, { label: 'L', value: 'l' },
				] ),
				choice( __( 'Button text', 'steady-calendar' ), 'uppercase', look, setLook, [
					{ label: _x( 'Normal', 'text case', 'steady-calendar' ), value: 'no' },
					{ label: __( 'UPPERCASE', 'steady-calendar' ), value: 'yes' },
				] ),
				el( c.RangeControl, {
					label: __( 'Corner radius (px)', 'steady-calendar' ),
					value: look.radius,
					min: 0,
					max: 32,
					allowReset: true,
					resetFallbackValue: undefined,
					onChange: function ( v ) {
						setLook( 'radius', v === undefined ? '' : v );
					},
				} ),
				choice( __( 'Event style', 'steady-calendar' ), 'event_style', look, setLook, [
					{ label: __( 'Filled', 'steady-calendar' ), value: 'filled' },
					{ label: __( 'Soft tint', 'steady-calendar' ), value: 'soft' },
					{ label: __( 'Outline', 'steady-calendar' ), value: 'outline' },
					{ label: __( 'Dot', 'steady-calendar' ), value: 'dot' },
				] ),
				choice( __( 'Button style', 'steady-calendar' ), 'button_style', look, setLook, [
					{ label: __( 'Filled', 'steady-calendar' ), value: 'filled' },
					{ label: __( 'Outline', 'steady-calendar' ), value: 'outline' },
					{ label: __( 'Text only', 'steady-calendar' ), value: 'text' },
				] ),
				choice( __( 'Grid lines', 'steady-calendar' ), 'grid', look, setLook, [
					{ label: __( 'Full grid', 'steady-calendar' ), value: 'full' },
					{ label: __( 'Horizontal only', 'steady-calendar' ), value: 'horizontal' },
					{ label: __( 'No lines (tiles)', 'steady-calendar' ), value: 'none' },
				] ),
				choice( __( 'Spacing', 'steady-calendar' ), 'density', look, setLook, [
					{ label: __( 'Compact', 'steady-calendar' ), value: 'compact' },
					{ label: _x( 'Normal', 'spacing', 'steady-calendar' ), value: 'normal' },
					{ label: __( 'Roomy', 'steady-calendar' ), value: 'roomy' },
				] ),
				choice( __( 'Shadow', 'steady-calendar' ), 'shadow', look, setLook, [
					{ label: __( 'None', 'steady-calendar' ), value: 'none' },
					{ label: __( 'Soft card', 'steady-calendar' ), value: 'soft' },
				] )
			),
			el(
				c.PanelBody,
				{ key: 'content', title: __( 'Toolbar & content', 'steady-calendar' ), initialOpen: false },
				choice( __( 'Toolbar layout', 'steady-calendar' ), 'toolbar', look, setLook, [
					{ label: __( 'Title in the centre', 'steady-calendar' ), value: 'centered' },
					{ label: __( 'Title on the left', 'steady-calendar' ), value: 'title-left' },
				] ),
				choice( __( '“Today” button', 'steady-calendar' ), 'today_button', look, setLook, yesNo ),
				choice( __( 'View switcher', 'steady-calendar' ), 'view_switcher', look, setLook, yesNo ),
				choice( __( 'Weekends', 'steady-calendar' ), 'weekends', look, setLook, yesNo ),
				choice( __( 'Week numbers', 'steady-calendar' ), 'week_numbers', look, setLook, yesNo ),
				choice( __( 'Times in month view', 'steady-calendar' ), 'month_times', look, setLook, yesNo )
			),
		];
	}

	wp.blocks.registerBlockType( 'steady-calendar/calendar', {
		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = be.useBlockProps();

			return el(
				'div',
				blockProps,
				el(
					be.InspectorControls,
					null,
					el(
						c.PanelBody,
						{ title: __( 'Calendar', 'steady-calendar' ), initialOpen: true },
						el( c.SelectControl, {
							label: __( 'Show', 'steady-calendar' ),
							value: a.mode,
							options: [
								{ label: __( 'Events (calendar)', 'steady-calendar' ), value: '' },
								{ label: __( 'Free slots for booking', 'steady-calendar' ), value: 'availability' },
							],
							help: 'availability' === a.mode
								? __( 'Visitors see only free times, never your events. Working hours and request options: Steady Calendar → Free slots.', 'steady-calendar' )
								: undefined,
							onChange: function ( v ) {
								set( { mode: v } );
							},
						} ),
						'availability' !== a.mode && el( c.SelectControl, {
							label: __( 'Starting view', 'steady-calendar' ),
							value: a.view,
							options: [
								{ label: __( 'Default (from plugin settings)', 'steady-calendar' ), value: '' },
								{ label: __( 'Month', 'steady-calendar' ), value: 'month' },
								{ label: __( 'Week', 'steady-calendar' ), value: 'week' },
								{ label: __( 'Day', 'steady-calendar' ), value: 'day' },
								{ label: __( 'List', 'steady-calendar' ), value: 'list' },
							],
							onChange: function ( v ) {
								set( { view: v } );
							},
						} ),
						'availability' !== a.mode && el( c.SelectControl, {
							label: __( 'Event colours', 'steady-calendar' ),
							value: a.eventColors,
							options: [
								{ label: __( 'Default (from plugin settings)', 'steady-calendar' ), value: '' },
								{ label: __( 'Theme accent colour', 'steady-calendar' ), value: 'theme' },
								{ label: __( 'Colours from Google Calendar', 'steady-calendar' ), value: 'google' },
							],
							onChange: function ( v ) {
								set( { eventColors: v } );
							},
						} )
					),
					el(
						c.PanelBody,
						{ title: __( 'Calendars', 'steady-calendar' ), initialOpen: true },
						el( CalendarPicker, {
							value: a.calendars,
							onChange: function ( v ) {
								set( { calendars: v } );
							},
						} )
					),
					AppearancePanels( {
						value: a.appearance,
						onChange: function ( v ) {
							set( { appearance: v } );
						},
					} )
				),
				el(
					'div',
					{ className: 'steady-calendar-editor-note' },
					el( 'strong', null, __( 'Steady Calendar', 'steady-calendar' ) ),
					' — ',
					'availability' === a.mode
						? __( 'free slots. The interactive view appears on the published page.', 'steady-calendar' )
						: __( 'upcoming events preview. The interactive calendar appears on the published page.', 'steady-calendar' )
				),
				el( ServerSideRender, { block: 'steady-calendar/calendar', attributes: a } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
