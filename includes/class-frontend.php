<?php
/**
 * Front-end display: block, shortcode, public events endpoint, theme-matched styling.
 *
 * Privacy rules applied to everything visitors can see:
 *  - Calendars are referred to by a short hash (calendar ids are often e-mail addresses).
 *  - Events marked private/confidential in Google show only as "Busy", without details.
 *  - Descriptions are reduced to a small set of safe HTML tags.
 *
 * @package SteadyCalendar
 */

namespace SteadyCalendar;

use DateTimeImmutable;
use Exception;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Frontend {

	public const SHORTCODE  = 'steady_calendar';
	/** Set once a free-slots view exists; until then the slot endpoint stays closed. */
	public const AV_USED_OPTION = 'steady_calendar_availability_used';
	public const BLOCK      = 'steady-calendar/calendar';
	private const MAX_RANGE = 400 * DAY_IN_SECONDS;
	private const CACHE_TTL = 10 * MINUTE_IN_SECONDS;

	/** Views offered on the front end, mapped to FullCalendar view names. */
	public const VIEWS = array(
		'month' => 'dayGridMonth',
		'week'  => 'timeGridWeek',
		'day'   => 'timeGridDay',
		'list'  => 'listMonth',
	);

	/** Row heights offered for the day/week time grid, in minutes. */
	public const GRID_STEPS = array( 15, 30, 60, 120 );

	/** Google's event colour palette (colorId => hex), as shown in Google Calendar. */
	private const GOOGLE_EVENT_COLORS = array(
		'1'  => '#7986cb',
		'2'  => '#33b679',
		'3'  => '#8e24aa',
		'4'  => '#e67c73',
		'5'  => '#f6bf26',
		'6'  => '#f4511e',
		'7'  => '#039be5',
		'8'  => '#616161',
		'9'  => '#3f51b5',
		'10' => '#0b8043',
		'11' => '#d50000',
	);

	private const ALLOWED_DESCRIPTION_HTML = array(
		'a'      => array( 'href' => true ),
		'b'      => array(),
		'strong' => array(),
		'i'      => array(),
		'em'     => array(),
		'u'      => array(),
		'br'     => array(),
		'p'      => array(),
		'ul'     => array(),
		'ol'     => array(),
		'li'     => array(),
	);

	private Settings $settings;
	private Event_Store $store;
	private Availability $availability;

	/** @var array<string, array> Events for Schema.org markup, collected while calendars render. */
	private array $schema_events = array();

	public function __construct( Settings $settings, Event_Store $store, Availability $availability ) {
		$this->settings     = $settings;
		$this->store        = $store;
		$this->availability = $availability;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_assets_and_block' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wp_footer', array( $this, 'print_schema' ) );
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Options
	 * ------------------------------------------------------------------
	 */

	public static function display_defaults(): array {
		return array(
			'view'         => 'month',
			'views'        => array( 'month', 'week', 'list' ),
			'event_colors' => 'theme',  // theme | google
			'show_details' => true,
			'mobile_list'  => true,
			'formats'      => 'language', // language = follow the page language's conventions; site = WordPress settings
			'appearance'   => array(),  // See Appearance::schema(); empty values = from the theme.
			'custom_css'   => '',
			'schema'       => true,     // Schema.org Event markup for search engines.
			'schema_place' => '',       // Location used in that markup when an event has none.
			'legend'       => true,     // Legend with per-calendar toggles when several coloured calendars are combined.
			'grid_start'   => '00:00',  // Day/week grid: first hour shown.
			'grid_end'     => '24:00',  // Day/week grid: last hour shown.
			'grid_step'    => 30,       // Day/week grid: minutes per row.
		);
	}

	public function display_options(): array {
		$stored = (array) $this->settings->get( 'display' );
		$opts   = array_merge( self::display_defaults(), $stored );

		$opts['views'] = array_values( array_intersect( array_keys( self::VIEWS ), (array) $opts['views'] ) );
		if ( array() === $opts['views'] ) {
			$opts['views'] = array( 'month' );
		}
		if ( ! in_array( $opts['view'], $opts['views'], true ) ) {
			$opts['view'] = $opts['views'][0];
		}
		$opts['event_colors'] = 'google' === $opts['event_colors'] ? 'google' : 'theme';
		$opts['appearance']   = Appearance::sanitize( $opts['appearance'] );
		$opts['custom_css']   = Appearance::sanitize_css( (string) $opts['custom_css'] );
		$opts['formats']      = 'site' === $opts['formats'] ? 'site' : 'language';
		$opts['show_details'] = (bool) $opts['show_details'];
		$opts['mobile_list']  = (bool) $opts['mobile_list'];
		$opts['schema']       = (bool) $opts['schema'];
		$opts['schema_place'] = sanitize_text_field( (string) $opts['schema_place'] );
		$opts['legend']       = (bool) $opts['legend'];
		$opts['grid_start']   = self::clock( (string) $opts['grid_start'], '00:00' );
		$opts['grid_end']     = self::clock( (string) $opts['grid_end'], '24:00' );
		if ( $opts['grid_end'] <= $opts['grid_start'] ) {
			$opts['grid_end'] = '24:00';
		}
		$opts['grid_step'] = in_array( (int) $opts['grid_step'], self::GRID_STEPS, true ) ? (int) $opts['grid_step'] : 30;
		return $opts;
	}

	/*
	 * ------------------------------------------------------------------
	 * Assets & block
	 * ------------------------------------------------------------------
	 */

	public function register_assets_and_block(): void {
		$url = plugin_dir_url( STEADY_CAL_FILE );

		// Only a tiny loader goes into the page. It fetches the calendar scripts when a
		// calendar is about to scroll into view, so pages (and calendars far down a page)
		// do not pay for them up front. The free-slots view does not need FullCalendar at all.
		wp_register_script( 'steady-calendar-loader', $url . 'assets/loader.js', array(), STEADY_CAL_VERSION, true );
		wp_add_inline_script(
			'steady-calendar-loader',
			'window.steadyCalendarLoader = ' . wp_json_encode(
				array(
					'fc'  => array(
						$url . 'assets/vendor/fullcalendar/fullcalendar.min.js?ver=6.1.22',
						$url . 'assets/vendor/fullcalendar/locales-all.min.js?ver=6.1.22',
					),
					'app' => $url . 'assets/calendar.js?ver=' . STEADY_CAL_VERSION,
				)
			) . ';',
			'before'
		);
		wp_register_style( 'steady-calendar', $url . 'assets/calendar.css', array(), STEADY_CAL_VERSION );

		wp_register_script(
			'steady-calendar-block-editor',
			$url . 'blocks/calendar/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-api-fetch', 'wp-server-side-render' ),
			STEADY_CAL_VERSION,
			true
		);
		wp_set_script_translations( 'steady-calendar-block-editor', 'steady-calendar', STEADY_CAL_DIR . 'languages' );

		register_block_type(
			STEADY_CAL_DIR . 'blocks/calendar',
			array( 'render_callback' => array( $this, 'render_block' ) )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param array|string $atts
	 */
	public function shortcode( $atts ): string {
		$defaults = array(
			'mode'         => '',
			'view'         => '',
			'calendars'    => '',
			'event_colors' => '',
			'class'        => '',
		);
		// Every appearance option can also be set on the shortcode, e.g. [steady_calendar event_style="soft" radius="0"].
		foreach ( array_keys( Appearance::schema() ) as $key ) {
			$defaults[ $key ] = '';
		}
		$atts       = shortcode_atts( $defaults, (array) $atts, self::SHORTCODE );
		$keys       = array_filter( array_map( 'trim', explode( ',', (string) $atts['calendars'] ) ) );
		$appearance = array_intersect_key( $atts, Appearance::schema() );
		$extra      = implode( ' ', array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $atts['class'], -1, PREG_SPLIT_NO_EMPTY ) ) );

		return $this->render( (string) $atts['view'], $keys, (string) $atts['event_colors'], $appearance, $extra, null, (string) $atts['mode'] );
	}

	/**
	 * @param array $attributes Block attributes.
	 */
	public function render_block( $attributes ): string {
		$attributes = (array) $attributes;
		return $this->render(
			(string) ( $attributes['view'] ?? '' ),
			array_map( 'strval', (array) ( $attributes['calendars'] ?? array() ) ),
			(string) ( $attributes['eventColors'] ?? '' ),
			(array) ( $attributes['appearance'] ?? array() ),
			'',
			'block',
			(string) ( $attributes['mode'] ?? '' )
		);
	}

	/**
	 * @param string[]    $keys       Public calendar keys; empty = all selected calendars.
	 * @param array       $appearance Per-calendar appearance overrides.
	 * @param string      $extra_class Additional wrapper classes (shortcode "class").
	 * @param string|null $context    'block' to let WordPress add block-support classes/styles.
	 * @param string      $mode       'calendar' (default) or 'availability' (free slots).
	 */
	public function render( string $view, array $keys, string $event_colors, array $appearance, string $extra_class, ?string $context, string $mode = '' ): string {
		$opts      = $this->display_options();
		$calendars = $this->resolve_keys( $keys );
		$mode      = 'availability' === $mode ? 'availability' : 'calendar';
		if ( 'calendar' === $mode ) {
			// Hidden calendars only block free time; they never appear in the calendar itself.
			$calendars = array_values(
				array_filter(
					$calendars,
					function ( string $id ): bool {
						return 'hidden' !== $this->settings->privacy( $id );
					}
				)
			);
		}
		$look      = Appearance::resolve( $opts['appearance'], $appearance );
		if ( empty( $look['accent'] ) ) {
			$theme_accent = self::theme_accent();
			if ( '' !== $theme_accent ) {
				$look['accent'] = $theme_accent;
			}
		}
		$class = trim( 'steady-calendar ' . ( 'availability' === $mode ? 'steady-calendar--availability ' : '' ) . Appearance::classes( $look ) . ' ' . $extra_class );
		$style = Appearance::css_vars( $look );
		$wrapper_attributes = 'block' === $context
			? get_block_wrapper_attributes(
				array(
					'class' => $class,
					'style' => $style,
				)
			)
			: 'class="' . esc_attr( $class ) . '"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' );

		if ( array() === $calendars ) {
			// Visitors see nothing; editors get a hint instead of a silent gap.
			if ( current_user_can( 'manage_options' ) ) {
				return '<div ' . $wrapper_attributes . '><p class="steady-calendar__notice">'
					. esc_html__( 'Steady Calendar: no calendar to show yet. Connect Google or add a calendar link under Steady Calendar in the admin. (Only administrators see this message.)', 'steady-calendar' )
					. '</p></div>';
			}
			return '';
		}

		$view = isset( self::VIEWS[ $view ] ) ? $view : $opts['view'];
		if ( ! in_array( $view, $opts['views'], true ) ) {
			$views = array_values( array_unique( array_merge( array( $view ), $opts['views'] ) ) );
		} else {
			$views = $opts['views'];
		}
		$colors = in_array( $event_colors, array( 'theme', 'google' ), true ) ? $event_colors : $opts['event_colors'];

		$config = array(
			'endpoint'    => rest_url( 'steady-calendar/v1/events' ),
			'keys'        => array_map( array( Event_Store::class, 'public_key' ), $calendars ),
			'view'        => self::VIEWS[ $view ],
			'views'       => array_values( array_map( static fn( $v ) => self::VIEWS[ $v ], $views ) ),
			'colors'      => $colors,
			'mobileList'  => $opts['mobile_list'],
			'grid'        => array(
				'start' => $opts['grid_start'] . ':00',
				'end'   => $opts['grid_end'] . ':00',
				'step'  => sprintf( '%02d:%02d:00', intdiv( $opts['grid_step'], 60 ), $opts['grid_step'] % 60 ),
			),
			// The page's language as set by WordPress (or Polylang/WPML for this page).
			'locale'      => self::bcp47_locale(),
			'rtl'         => is_rtl(),
			// With 'language', week start and 12/24-hour clock come from the language's own
			// conventions in the visitor's browser; with 'site', from Settings → General.
			'formats'     => $opts['formats'],
			'firstDay'    => 'site' === $opts['formats'] ? (int) get_option( 'start_of_week', 1 ) : null,
			'hour12'      => 'site' === $opts['formats'] ? (bool) preg_match( '/[aAgh]/', (string) get_option( 'time_format' ) ) : null,
			'look'        => Appearance::script_options( $look ),
			'now'         => wp_date( 'Y-m-d\TH:i:s' ),
			'labels'      => array(
				'busy'          => __( 'Busy', 'steady-calendar' ),
				'noTitle'       => __( '(no title)', 'steady-calendar' ),
				'allDay'        => __( 'All day', 'steady-calendar' ),
				'location'      => __( 'Location', 'steady-calendar' ),
				'addToCalendar' => __( 'Add to my Google Calendar', 'steady-calendar' ),
				'close'         => __( 'Close', 'steady-calendar' ),
				'loadError'     => __( 'Events could not be loaded right now. Please try again later.', 'steady-calendar' ),
				'openMap'       => __( 'Open in Google Maps', 'steady-calendar' ),
				'legend'        => __( 'Calendars shown', 'steady-calendar' ),
			),
			// View button names: our own wording when this language has a plugin translation
			// (FullCalendar's are sometimes odd, e.g. "Agenda" for the list); otherwise FullCalendar's.
			'viewNames'   => ( is_textdomain_loaded( 'steady-calendar' ) || 0 === strpos( determine_locale(), 'en' ) ) ? array(
				'today' => __( 'Today', 'steady-calendar' ),
				'month' => __( 'Month', 'steady-calendar' ),
				'week'  => __( 'Week', 'steady-calendar' ),
				'day'   => __( 'Day', 'steady-calendar' ),
				'list'  => __( 'List', 'steady-calendar' ),
			) : null,
		);

		if ( 'google' === $colors && $opts['legend'] && count( $calendars ) > 1 && 'availability' !== $mode ) {
			$config['legend'] = $this->legend( $calendars );
		}

		if ( 'availability' === $mode ) {
			$config = $this->availability_config( $config, $calendars );
		} elseif ( $opts['schema'] ) {
			$this->collect_schema( $calendars );
		}

		wp_enqueue_style( 'steady-calendar' );
		wp_enqueue_script( 'steady-calendar-loader' );
		static $css_added = false;
		if ( ! $css_added && '' !== $opts['custom_css'] ) {
			wp_add_inline_style( 'steady-calendar', $opts['custom_css'] );
			$css_added = true;
		}

		$attributes = $wrapper_attributes . ' data-steady-calendar="' . esc_attr( (string) wp_json_encode( $config ) ) . '"';
		$inner      = 'availability' === $mode ? $this->availability_fallback() : $this->fallback_list( $calendars, $opts );
		return '<div ' . $attributes . '>' . $inner . '</div>';
	}

	/**
	 * Legend entries. Names are shown to visitors, so a calendar whose events appear only as
	 * "Busy" is labelled "Busy" (its own name may be personal), and a Google calendar named
	 * like an e-mail address gets a neutral label.
	 *
	 * @param string[] $calendars
	 */
	private function legend( array $calendars ): array {
		$out = array();
		foreach ( $calendars as $id ) {
			$info = $this->settings->source_info( $id );
			$name = $info['name'];
			if ( 'busy' === $this->settings->privacy( $id ) ) {
				$name = __( 'Busy', 'steady-calendar' );
			} elseif ( false !== strpos( $name, '@' ) ) {
				$name = __( 'Calendar', 'steady-calendar' );
			}
			$out[] = array(
				'key'   => Event_Store::public_key( $id ),
				'name'  => $name,
				'color' => (string) ( sanitize_hex_color( $info['color'] ) ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Settings for the free-slots view. Labels are in the page's language.
	 *
	 * @param string[] $calendars
	 */
	private function availability_config( array $config, array $calendars ): array {
		$av = $this->availability->options();

		$config['mode']     = 'availability';
		$config['endpoint'] = rest_url( 'steady-calendar/v1/availability' );
		// The slot endpoint only answers for exactly this set of calendars (signed), so the
		// busy pattern of a single (perhaps hidden) calendar cannot be requested on its own.
		$config['sig'] = self::sign_keys( $config['keys'] );
		if ( ! get_option( self::AV_USED_OPTION ) ) {
			update_option( self::AV_USED_OPTION, 1, true );
		}
		$config['days']     = 7;
		$config['actions']  = array(
			'email'     => $av['email'],
			'whatsapp'  => $av['whatsapp'],
			'telegram'  => $av['telegram'],
			'instagram' => $av['instagram'],
			'url'       => $av['url'],
		);
		/* translators: {date} and {time} are replaced with the chosen day and time; keep them as they are. */
		$config['message'] = '' !== $av['message'] ? $av['message'] : __( 'Hello! I would like to book {date}, {time}. Is this time still free?', 'steady-calendar' );
		$config['subject'] = __( 'Booking request', 'steady-calendar' );
		$config['canEdit'] = current_user_can( 'manage_options' );
		$config['labels']  = array_merge(
			$config['labels'],
			array(
				'prev'        => __( 'Previous days', 'steady-calendar' ),
				'next'        => __( 'Next days', 'steady-calendar' ),
				'noSlots'     => __( 'No free time', 'steady-calendar' ),
				'noneInRange' => __( 'No free time on these days.', 'steady-calendar' ),
				'nextFree'    => __( 'Next free day:', 'steady-calendar' ),
				'noMore'      => __( 'No free time in the coming weeks. Please contact us directly.', 'steady-calendar' ),
				'chosen'      => __( 'Request this time', 'steady-calendar' ),
				'how'         => __( 'Send a request — we will confirm the time:', 'steady-calendar' ),
				'email'       => __( 'E-mail', 'steady-calendar' ),
				'whatsapp'    => 'WhatsApp',
				'telegram'    => 'Telegram',
				'instagram'   => 'Instagram',
				'url'         => __( 'Book online', 'steady-calendar' ),
				'copied'      => __( 'The message is copied — paste it into the chat.', 'steady-calendar' ),
				'noAction'    => __( 'Contact us to book this time.', 'steady-calendar' ),
				'setupHint'   => __( 'Administrators only: add an e-mail, WhatsApp, Telegram, Instagram or booking link under Steady Calendar → Free slots, so visitors can send a request.', 'steady-calendar' ),
				'slotsFor'    => __( 'Free times', 'steady-calendar' ),
			)
		);
		unset( $config['view'], $config['views'], $config['colors'], $config['mobileList'], $config['viewNames'] );
		return $config;
	}

	private function availability_fallback(): string {
		return '<p class="steady-calendar__fallback">' . esc_html__( 'Free times are shown here. If you do not see them, please enable JavaScript or contact us directly.', 'steady-calendar' ) . '</p>';
	}

	/*
	 * ------------------------------------------------------------------
	 * Schema.org events (search engines)
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param string[] $calendars
	 */
	private function collect_schema( array $calendars ): void {
		$public = array_values(
			array_filter(
				$calendars,
				function ( string $id ): bool {
					return 'full' === $this->settings->privacy( $id );
				}
			)
		);
		foreach ( $this->store->upcoming( $public, 30 ) as $row ) {
			if ( self::is_private( $row ) || '' === trim( (string) $row['summary'] ) || 'cancelled' === $row['status'] ) {
				continue;
			}
			$this->schema_events[ (string) $row['uid'] ] = $row;
			if ( count( $this->schema_events ) >= 30 ) {
				break;
			}
		}
	}

	public function print_schema(): void {
		if ( array() === $this->schema_events ) {
			return;
		}
		$opts  = $this->display_options();
		$page  = is_singular() ? (string) get_permalink() : home_url( '/' );
		$graph = array();
		foreach ( $this->schema_events as $row ) {
			$graph[] = $this->schema_event( $row, $opts, $page );
		}
		// JSON_HEX_TAG/AMP: no "<", ">" or "&" survive, so text from a calendar can never end
		// the script element or switch the HTML parser into another state.
		$json = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $graph,
			),
			JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		echo "\n<script type=\"application/ld+json\" class=\"steady-calendar-schema\">" . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function schema_event( array $row, array $opts, string $page ): array {
		$tz = wp_timezone();
		if ( (int) $row['all_day'] ) {
			$start = (string) $row['start_date'];
			$last  = date_create_immutable( (string) $row['end_date'], $tz );
			$end   = $last ? $last->modify( '-1 day' )->format( 'Y-m-d' ) : $start; // Exclusive → inclusive.
		} else {
			$start = wp_date( 'c', (int) $row['start_ts'] );
			$end   = wp_date( 'c', (int) $row['end_ts'] );
		}
		$event = array(
			'@type'       => 'Event',
			'name'        => wp_strip_all_tags( $this->settings->display_title( (string) $row['calendar_id'], (string) $row['summary'] ) ),
			'startDate'   => $start,
			'endDate'     => $end,
			'eventStatus' => 'https://schema.org/EventScheduled',
			'url'         => $page,
			'organizer'   => array(
				'@type' => 'Organization',
				'name'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'url'   => home_url( '/' ),
			),
		);
		$place = trim( wp_strip_all_tags( (string) $row['location'] ) );
		$place = '' !== $place ? $place : $opts['schema_place'];
		if ( '' !== $place ) {
			$online = (bool) preg_match( '#^https?://#i', $place );
			$event['eventAttendanceMode'] = $online ? 'https://schema.org/OnlineEventAttendanceMode' : 'https://schema.org/OfflineEventAttendanceMode';
			$event['location']            = $online
				? array(
					'@type' => 'VirtualLocation',
					'url'   => $place,
				)
				: array(
					'@type'   => 'Place',
					'name'    => $place,
					'address' => $place,
				);
		}
		$description = trim( wp_strip_all_tags( (string) $row['description'] ) );
		if ( '' !== $description ) {
			$event['description'] = wp_html_excerpt( $description, 300, '…' );
		}
		return $event;
	}

	/**
	 * Plain list of upcoming events: shown before JavaScript runs, to search engines,
	 * and to visitors without JavaScript. Replaced by the interactive calendar.
	 *
	 * @param string[] $calendars
	 */
	private function fallback_list( array $calendars, array $opts ): string {
		$events = $this->store->upcoming( $calendars, 10 );
		if ( array() === $events ) {
			return '<p class="steady-calendar__fallback">' . esc_html__( 'No upcoming events.', 'steady-calendar' ) . '</p>';
		}
		$html = '<ul class="steady-calendar__fallback">';
		foreach ( $events as $event ) {
			$private = self::is_private( $event ) || 'busy' === $this->settings->privacy( (string) $event['calendar_id'] );
			$title   = $private ? __( 'Busy', 'steady-calendar' ) : ( '' !== $event['summary'] ? $this->settings->display_title( (string) $event['calendar_id'], (string) $event['summary'] ) : __( '(no title)', 'steady-calendar' ) );
			$html   .= '<li><span class="steady-calendar__when">' . esc_html( Admin::format_when( $event ) ) . '</span> '
				. '<span class="steady-calendar__title">' . esc_html( $title ) . '</span>';
			if ( ! $private && $opts['show_details'] && '' !== $event['location'] ) {
				$html .= ' <span class="steady-calendar__location">' . esc_html( $event['location'] ) . '</span>';
			}
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	/*
	 * ------------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------------
	 */

	public function register_routes(): void {
		register_rest_route(
			'steady-calendar/v1',
			'/events',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_events' ),
				// Public on purpose: it only returns what the site already shows to visitors.
				'permission_callback' => '__return_true',
				'args'                => array(
					'start'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'end'    => array(
						'type'     => 'string',
						'required' => true,
					),
					'keys'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'colors' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			'steady-calendar/v1',
			'/availability',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_availability' ),
				// Public on purpose: only start/end times of free slots, nothing about events.
				'permission_callback' => '__return_true',
				'args'                => array(
					'start' => array(
						'type'    => 'string',
						'default' => '',
					),
					'days'  => array(
						'type'    => 'integer',
						'default' => 7,
					),
					'keys'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'sig'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			'steady-calendar/v1',
			'/calendars',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_calendars' ),
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
			)
		);
	}

	public function rest_events( WP_REST_Request $request ): WP_REST_Response {
		$from = self::parse_floating( (string) $request['start'] );
		$to   = self::parse_floating( (string) $request['end'] );
		if ( null === $from || null === $to || $to <= $from ) {
			return new WP_REST_Response( array( 'message' => 'Invalid range.' ), 400 );
		}
		if ( $to - $from > self::MAX_RANGE ) {
			$to = $from + self::MAX_RANGE;
		}

		// Whole days only, so arbitrary ranges cannot create endless cache entries.
		$from = $from - ( ( $from + wp_timezone()->getOffset( new DateTimeImmutable( '@' . $from ) ) ) % DAY_IN_SECONDS );
		$to   = $from + (int) ceil( ( $to - $from ) / DAY_IN_SECONDS ) * DAY_IN_SECONDS;

		$keys      = array_filter( array_map( 'trim', explode( ',', (string) $request['keys'] ) ) );
		$calendars = $this->resolve_keys( $keys );
		sort( $calendars );
		$opts      = $this->display_options();
		$colors    = in_array( $request['colors'], array( 'theme', 'google' ), true ) ? (string) $request['colors'] : $opts['event_colors'];

		$cache_key = 'steady_cal_ev_' . md5( implode( '|', array( implode( ',', $calendars ), $from, $to, $colors, wp_json_encode( $opts ), wp_json_encode( $this->settings->get( 'privacy' ) ), wp_json_encode( $this->settings->get( 'feeds' ) ), wp_json_encode( $this->settings->get( 'renames' ) ), Event_Store::data_version() ) ) );
		$events    = get_transient( $cache_key );

		if ( ! is_array( $events ) ) {
			$events    = array();
			$cal_info  = (array) $this->settings->get( 'calendars' );
			$privacy  = array();
			foreach ( $calendars as $id ) {
				$privacy[ $id ] = $this->settings->privacy( $id );
			}
			$visible = array_keys( array_diff( $privacy, array( 'hidden' ) ) );
			foreach ( $this->store->in_range( $visible, $from, $to ) as $row ) {
				$events[] = $this->to_fullcalendar( $row, $opts, $colors, $cal_info, 'busy' === ( $privacy[ $row['calendar_id'] ] ?? 'full' ) );
			}
			set_transient( $cache_key, $events, self::CACHE_TTL );
		}

		$response = new WP_REST_Response( $events, 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		return $response;
	}

	public function rest_availability( WP_REST_Request $request ): WP_REST_Response {
		$keys = array_values( array_filter( array_map( 'trim', explode( ',', (string) $request['keys'] ) ) ) );
		if ( ! get_option( self::AV_USED_OPTION ) || array() === $keys || ! hash_equals( self::sign_keys( $keys ), (string) $request['sig'] ) ) {
			return new WP_REST_Response( array( 'message' => 'Not available.' ), 404 );
		}
		$start = (string) $request['start'];
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) || $start < wp_date( 'Y-m-d' ) ) {
			$start = wp_date( 'Y-m-d' );
		}
		$calendars = $this->resolve_keys( $keys );
		sort( $calendars );
		$result = $this->availability->slots( $calendars, $start, (int) $request['days'] );

		$response = new WP_REST_Response( $result, 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		return $response;
	}

	public function rest_calendars(): WP_REST_Response {
		$out = array();
		foreach ( $this->settings->source_ids() as $id ) {
			$info  = $this->settings->source_info( $id );
			$out[] = array(
				'key'     => Event_Store::public_key( $id ),
				'name'    => $info['name'],
				'color'   => $info['color'],
				'kind'    => $info['kind'],
				'privacy' => $this->settings->privacy( $id ),
			);
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * One stored row as a FullCalendar event object. Times are sent as "floating"
	 * wall-clock strings in the site's time zone, so every visitor sees the site's
	 * local times (the calendar runs in UTC mode, which displays them unchanged).
	 */
	private function to_fullcalendar( array $row, array $opts, string $colors, array $cal_info, bool $busy_only = false ): array {
		$private = $busy_only || self::is_private( $row );
		$details = $opts['show_details'] && ! $private;
		$all_day = (bool) (int) $row['all_day'];

		$event = array(
			'id'            => substr( (string) $row['uid'], 0, 16 ),
			// Labels like "Busy" are added by the page in its own language: this response is
			// shared by every language version of the site (and cached), so it carries no words.
			'title'         => $private ? '' : $this->settings->display_title( (string) $row['calendar_id'], (string) $row['summary'] ),
			'allDay'        => $all_day,
			'start'         => $all_day ? $row['start_date'] : wp_date( 'Y-m-d\TH:i:s', (int) $row['start_ts'] ),
			'end'           => $all_day ? $row['end_date'] : wp_date( 'Y-m-d\TH:i:s', (int) $row['end_ts'] ),
			'classNames'    => $private ? array( 'is-private' ) : array(),
			'extendedProps' => array(
				'private'     => $private,
				'cal'         => Event_Store::public_key( (string) $row['calendar_id'] ),
				'location'    => $details ? (string) $row['location'] : '',
				'description' => $details ? self::clean_description( (string) $row['description'] ) : '',
				'addUrl'      => $private ? '' : self::google_template_url( array_merge( $row, array( 'summary' => $this->settings->display_title( (string) $row['calendar_id'], (string) $row['summary'] ) ) ), $details ),
			),
		);

		if ( 'google' === $colors ) {
			$color = self::GOOGLE_EVENT_COLORS[ (string) $row['color_id'] ] ?? $this->settings->source_info( (string) $row['calendar_id'] )['color'];
			$color = (string) ( sanitize_hex_color( $color ) ?? '' );
			if ( '' !== $color ) {
				$event['backgroundColor'] = $color;
				$event['borderColor']     = $color;
				$event['textColor']       = self::readable_on( $color );
			}
		}
		return $event;
	}

	/*
	 * ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Public keys -> selected calendar ids. Unknown keys are ignored; no keys = all selected.
	 *
	 * @param string[] $keys
	 * @return string[]
	 */
	private function resolve_keys( array $keys ): array {
		$selected = $this->settings->source_ids();
		if ( array() === $keys ) {
			return $selected;
		}
		$by_key = array();
		foreach ( $selected as $id ) {
			$by_key[ Event_Store::public_key( $id ) ] = $id;
		}
		$out = array();
		foreach ( $keys as $key ) {
			if ( isset( $by_key[ $key ] ) ) {
				$out[] = $by_key[ $key ];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** "9:00" → "09:00"; anything invalid → $fallback. "24:00" is allowed as an end. */
	public static function clock( string $value, string $fallback ): string {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', trim( $value ), $m ) || (int) $m[2] > 59 || (int) $m[1] > 24 || ( 24 === (int) $m[1] && '00' !== $m[2] ) ) {
			return $fallback;
		}
		return sprintf( '%02d:%s', (int) $m[1], $m[2] );
	}

	/**
	 * @param string[] $keys
	 */
	private static function sign_keys( array $keys ): string {
		sort( $keys );
		return substr( hash_hmac( 'sha256', 'availability|' . implode( ',', $keys ), wp_salt( 'nonce' ) ), 0, 24 );
	}

	private static function is_private( array $row ): bool {
		return in_array( (string) $row['visibility'], array( 'private', 'confidential' ), true );
	}

	/**
	 * FullCalendar (in UTC mode) sends range bounds like "2026-09-28T00:00:00Z" that we
	 * treat as wall-clock time in the site's zone, matching how event times are sent.
	 */
	private static function parse_floating( string $value ): ?int {
		$value = substr( trim( $value ), 0, 19 );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/', $value ) ) {
			return null;
		}
		try {
			return ( new DateTimeImmutable( str_replace( 'T', ' ', $value ), wp_timezone() ) )->getTimestamp();
		} catch ( Exception $e ) {
			return null;
		}
	}

	private static function clean_description( string $html ): string {
		$html = wp_kses( $html, self::ALLOWED_DESCRIPTION_HTML, array( 'http', 'https', 'mailto', 'tel' ) );
		// Google stores plain-text line breaks as \n; keep them visible.
		if ( false === strpos( $html, '<' ) ) {
			$html = nl2br( $html );
		}
		return trim( $html );
	}

	/**
	 * "Add to Google Calendar" link. Built with rawurlencode so Cyrillic and other
	 * non-Latin text survives (a known bug in other calendar plugins).
	 */
	private static function google_template_url( array $row, bool $details ): string {
		if ( (int) $row['all_day'] ) {
			$dates = str_replace( '-', '', (string) $row['start_date'] ) . '/' . str_replace( '-', '', (string) $row['end_date'] );
		} else {
			$dates = gmdate( 'Ymd\THis\Z', (int) $row['start_ts'] ) . '/' . gmdate( 'Ymd\THis\Z', (int) $row['end_ts'] );
		}
		$params = array(
			'action' => 'TEMPLATE',
			'text'   => (string) $row['summary'],
			'dates'  => $dates,
		);
		if ( $details && '' !== $row['location'] ) {
			$params['location'] = (string) $row['location'];
		}
		if ( $details && '' !== $row['description'] ) {
			$params['details'] = wp_strip_all_tags( (string) $row['description'] );
		}
		$query = array();
		foreach ( $params as $key => $value ) {
			$query[] = $key . '=' . rawurlencode( $value );
		}
		return 'https://calendar.google.com/calendar/render?' . implode( '&', $query );
	}

	private static function readable_on( string $hex ): string {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$channel = static function ( string $h ): float {
			$c = hexdec( $h ) / 255;
			return $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		};
		$l = 0.2126 * $channel( substr( $hex, 0, 2 ) ) + 0.7152 * $channel( substr( $hex, 2, 2 ) ) + 0.0722 * $channel( substr( $hex, 4, 2 ) );
		// Pick whichever of black/white has the higher WCAG contrast ratio.
		return ( $l + 0.05 ) / 0.05 > 1.05 / ( $l + 0.05 ) ? '#000000' : '#ffffff';
	}

	/**
	 * Accent colour from a block theme's settings: the link colour from Global Styles,
	 * or a palette colour named like an accent. Classic themes return '' and the script
	 * reads the link colour from the page instead.
	 */
	public static function theme_accent(): string {
		if ( ! function_exists( 'wp_theme_has_theme_json' ) || ! wp_theme_has_theme_json() ) {
			return '';
		}
		$link = wp_get_global_styles( array( 'elements', 'link', 'color', 'text' ) );
		if ( is_string( $link ) && '' !== $link ) {
			$css = self::preset_to_css( $link );
			if ( '' !== $css ) {
				return $css;
			}
		}
		$palette = wp_get_global_settings( array( 'color', 'palette', 'theme' ) );
		if ( is_array( $palette ) ) {
			$slugs = wp_list_pluck( $palette, 'slug' );
			foreach ( array( 'primary', 'accent', 'accent-1', 'secondary', 'vivid-cyan-blue' ) as $wanted ) {
				if ( in_array( $wanted, $slugs, true ) ) {
					return 'var(--wp--preset--color--' . $wanted . ')';
				}
			}
		}
		return '';
	}

	private static function preset_to_css( string $value ): string {
		if ( 0 === strpos( $value, 'var:preset|color|' ) ) {
			return 'var(--wp--preset--color--' . sanitize_key( substr( $value, 17 ) ) . ')';
		}
		if ( preg_match( '/^var\(--wp--preset--color--[a-z0-9-]+\)$/', $value ) ) {
			return $value;
		}
		return (string) ( sanitize_hex_color( $value ) ?? '' );
	}

	/**
	 * Current WordPress locale as a BCP 47 tag ("ru_RU" → "ru-RU", "de_DE_formal" → "de-DE").
	 * Multilingual plugins switch this per page, so each language version gets its own.
	 */
	private static function bcp47_locale(): string {
		$parts = explode( '_', determine_locale() );
		$tag   = strtolower( $parts[0] ?? 'en' );
		if ( isset( $parts[1] ) && preg_match( '/^[A-Za-z]{2}$|^\d{3}$/', $parts[1] ) ) {
			$tag .= '-' . strtoupper( $parts[1] );
		}
		return '' !== $tag ? $tag : 'en';
	}
}
