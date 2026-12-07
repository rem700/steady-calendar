/**
 * Block editor UI for Calmora Calendar. Plain JS (no build step).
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
			wp.apiFetch( { path: '/calmora-calendar/v1/calendars' } )
				.then( setCalendars )
				.catch( function ( err ) {
					setCalendars( err && 'rest_forbidden' === err.code ? 'forbidden' : [] );
				} );
		}, [] );

		if ( null === calendars ) {
			return el( c.Spinner );
		}
		if ( 'forbidden' === calendars ) {
			return el(
				'p',
				null,
				__( 'Only administrators can choose calendars. Without a choice, the block shows every calendar.', 'calmora-calendar' )
			);
		}
		if ( ! calendars.length ) {
			return el(
				'p',
				null,
				__( 'No calendars yet. Go to Calmora Calendar in the admin menu to add a calendar link or connect Google.', 'calmora-calendar' )
			);
		}

		var chosen = props.value || [];
		return el(
			'div',
			null,
			el( 'p', { className: 'components-base-control__help' }, __( 'Leave all unticked to use every calendar.', 'calmora-calendar' ) ),
			calendars.map( function ( cal ) {
				return el( c.CheckboxControl, {
					key: cal.key,
					label: cal.name + ( 'hidden' === cal.privacy ? ' — ' + __( 'hidden, blocks free slots only', 'calmora-calendar' ) : '' ),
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

	var DEFAULT = __( 'Default (site settings)', 'calmora-calendar' );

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
			{ label: __( 'Show', 'calmora-calendar' ), value: 'yes' },
			{ label: __( 'Hide', 'calmora-calendar' ), value: 'no' },
		];

		return [
			el( be.PanelColorSettings, {
				key: 'colors',
				title: __( 'Calendar colours', 'calmora-calendar' ),
				initialOpen: false,
				enableAlpha: true,
				__experimentalIsRenderedInSidebar: true,
				colorSettings: [
					colour( 'accent', __( 'Accent', 'calmora-calendar' ) ),
					colour( 'event_bg', __( 'Event background', 'calmora-calendar' ) ),
					colour( 'event_text', __( 'Event text', 'calmora-calendar' ) ),
					colour( 'button_bg', __( 'Buttons', 'calmora-calendar' ) ),
					colour( 'button_text', __( 'Button text', 'calmora-calendar' ) ),
					colour( 'today_bg', __( 'Today highlight', 'calmora-calendar' ) ),
					colour( 'grid_color', __( 'Grid lines', 'calmora-calendar' ) ),
					colour( 'surface', __( 'Calendar background', 'calmora-calendar' ) ),
					colour( 'heading_color', __( 'Title', 'calmora-calendar' ) ),
				],
			} ),
			el(
				c.PanelBody,
				{ key: 'type', title: __( 'Typography & shape', 'calmora-calendar' ), initialOpen: false },
				choice( __( 'Title font', 'calmora-calendar' ), 'heading_font', look, setLook, [
					{ label: __( 'Same as headings in the theme', 'calmora-calendar' ), value: 'heading' },
					{ label: __( 'Same as body text', 'calmora-calendar' ), value: 'body' },
				] ),
				choice( __( 'Title size', 'calmora-calendar' ), 'title_size', look, setLook, [
					{ label: 'S', value: 's' }, { label: 'M', value: 'm' }, { label: 'L', value: 'l' }, { label: 'XL', value: 'xl' },
				] ),
				choice( __( 'Event text size', 'calmora-calendar' ), 'event_size', look, setLook, [
					{ label: 'S', value: 's' }, { label: 'M', value: 'm' }, { label: 'L', value: 'l' },
				] ),
				choice( __( 'Button text', 'calmora-calendar' ), 'uppercase', look, setLook, [
					{ label: _x( 'Normal', 'text case', 'calmora-calendar' ), value: 'no' },
					{ label: __( 'UPPERCASE', 'calmora-calendar' ), value: 'yes' },
				] ),
				el( c.RangeControl, {
					label: __( 'Corner radius (px)', 'calmora-calendar' ),
					value: look.radius,
					min: 0,
					max: 32,
					allowReset: true,
					resetFallbackValue: undefined,
					onChange: function ( v ) {
						setLook( 'radius', v === undefined ? '' : v );
					},
				} ),
				choice( __( 'Event style', 'calmora-calendar' ), 'event_style', look, setLook, [
					{ label: __( 'Filled', 'calmora-calendar' ), value: 'filled' },
					{ label: __( 'Soft tint', 'calmora-calendar' ), value: 'soft' },
					{ label: __( 'Outline', 'calmora-calendar' ), value: 'outline' },
					{ label: __( 'Dot', 'calmora-calendar' ), value: 'dot' },
				] ),
				choice( __( 'Button style', 'calmora-calendar' ), 'button_style', look, setLook, [
					{ label: __( 'Filled', 'calmora-calendar' ), value: 'filled' },
					{ label: __( 'Outline', 'calmora-calendar' ), value: 'outline' },
					{ label: __( 'Text only', 'calmora-calendar' ), value: 'text' },
				] ),
				choice( __( 'Grid lines', 'calmora-calendar' ), 'grid', look, setLook, [
					{ label: __( 'Full grid', 'calmora-calendar' ), value: 'full' },
					{ label: __( 'Horizontal only', 'calmora-calendar' ), value: 'horizontal' },
					{ label: __( 'No lines (tiles)', 'calmora-calendar' ), value: 'none' },
				] ),
				choice( __( 'Spacing', 'calmora-calendar' ), 'density', look, setLook, [
					{ label: __( 'Compact', 'calmora-calendar' ), value: 'compact' },
					{ label: _x( 'Normal', 'spacing', 'calmora-calendar' ), value: 'normal' },
					{ label: __( 'Roomy', 'calmora-calendar' ), value: 'roomy' },
				] ),
				choice( __( 'Shadow', 'calmora-calendar' ), 'shadow', look, setLook, [
					{ label: __( 'None', 'calmora-calendar' ), value: 'none' },
					{ label: __( 'Soft card', 'calmora-calendar' ), value: 'soft' },
				] )
			),
			el(
				c.PanelBody,
				{ key: 'content', title: __( 'Toolbar & content', 'calmora-calendar' ), initialOpen: false },
				choice( __( 'Toolbar layout', 'calmora-calendar' ), 'toolbar', look, setLook, [
					{ label: __( 'Title in the centre', 'calmora-calendar' ), value: 'centered' },
					{ label: __( 'Title on the left', 'calmora-calendar' ), value: 'title-left' },
				] ),
				choice( __( '“Today” button', 'calmora-calendar' ), 'today_button', look, setLook, yesNo ),
				choice( __( 'View switcher', 'calmora-calendar' ), 'view_switcher', look, setLook, yesNo ),
				choice( __( 'Weekends', 'calmora-calendar' ), 'weekends', look, setLook, yesNo ),
				choice( __( 'Week numbers', 'calmora-calendar' ), 'week_numbers', look, setLook, yesNo ),
				choice( __( 'Times in month view', 'calmora-calendar' ), 'month_times', look, setLook, yesNo )
			),
		];
	}

	wp.blocks.registerBlockType( 'calmora-calendar/calendar', {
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
						{ title: __( 'Calendar', 'calmora-calendar' ), initialOpen: true },
						el( c.SelectControl, {
							label: __( 'Show', 'calmora-calendar' ),
							value: a.mode,
							options: [
								{ label: __( 'Events (calendar)', 'calmora-calendar' ), value: '' },
								{ label: __( 'Free slots for booking', 'calmora-calendar' ), value: 'availability' },
							],
							help: 'availability' === a.mode
								? __( 'Visitors see only free times, never your events. Working hours and request options: Calmora Calendar → Free slots.', 'calmora-calendar' )
								: undefined,
							onChange: function ( v ) {
								set( { mode: v } );
							},
						} ),
						'availability' !== a.mode && el( c.SelectControl, {
							label: __( 'Starting view', 'calmora-calendar' ),
							value: a.view,
							options: [
								{ label: __( 'Default (from plugin settings)', 'calmora-calendar' ), value: '' },
								{ label: __( 'Month', 'calmora-calendar' ), value: 'month' },
								{ label: __( 'Week', 'calmora-calendar' ), value: 'week' },
								{ label: __( 'Day', 'calmora-calendar' ), value: 'day' },
								{ label: __( 'List', 'calmora-calendar' ), value: 'list' },
							],
							onChange: function ( v ) {
								set( { view: v } );
							},
						} ),
						'availability' !== a.mode && el( c.SelectControl, {
							label: __( 'Event colours', 'calmora-calendar' ),
							value: a.eventColors,
							options: [
								{ label: __( 'Default (from plugin settings)', 'calmora-calendar' ), value: '' },
								{ label: __( 'Theme accent colour', 'calmora-calendar' ), value: 'theme' },
								{ label: __( 'Colours from Google Calendar', 'calmora-calendar' ), value: 'google' },
							],
							onChange: function ( v ) {
								set( { eventColors: v } );
							},
						} )
					),
					el(
						c.PanelBody,
						{ title: __( 'Calendars', 'calmora-calendar' ), initialOpen: true },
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
					{ className: 'calmora-calendar-editor-note' },
					el( 'strong', null, __( 'Calmora Calendar', 'calmora-calendar' ) ),
					' — ',
					'availability' === a.mode
						? __( 'free slots. The interactive view appears on the published page.', 'calmora-calendar' )
						: __( 'upcoming events preview. The interactive calendar appears on the published page.', 'calmora-calendar' )
				),
				el( ServerSideRender, { block: 'calmora-calendar/calendar', attributes: a } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
