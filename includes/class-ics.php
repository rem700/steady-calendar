<?php
/**
 * iCalendar (RFC 5545) reader for calendar feeds (.ics links from Google, Outlook,
 * Apple, Airbnb, Booking and others).
 *
 * Covers what real-world feeds use: folded lines, escaped text, time zones (IANA,
 * Windows names from Outlook, "/vendor/…/Europe/Berlin" style ids, VTIMEZONE with
 * X-LIC-LOCATION), all-day and multi-day events, DURATION, recurring events
 * (DAILY/WEEKLY/MONTHLY/YEARLY with INTERVAL, COUNT, UNTIL, BYDAY incl. "2TU"/"-1FR",
 * BYMONTHDAY, BYMONTH, BYSETPOS, WKST), EXDATE, RDATE and moved/cancelled single
 * occurrences (RECURRENCE-ID).
 *
 * Pure PHP without WordPress calls, so it can be tested on its own.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

defined( 'ABSPATH' ) || exit;

final class Ics {

	/** Safety limits: a broken or hostile feed must not exhaust memory or time. */
	private const MAX_PERIODS   = 50000;
	private const MAX_INSTANCES = 5000;
	/** Total recurrence periods examined per feed: bounds CPU for hostile or broken feeds. */
	private const MAX_TOTAL_PERIODS = 300000;

	private const WEEKDAYS = array( 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7 );

	/** Windows time zone names (Outlook / Exchange) → IANA. */
	private const WINDOWS_ZONES = array(
		'dateline standard time'          => 'Etc/GMT+12',
		'hawaiian standard time'          => 'Pacific/Honolulu',
		'alaskan standard time'           => 'America/Anchorage',
		'pacific standard time'           => 'America/Los_Angeles',
		'pacific standard time (mexico)'  => 'America/Tijuana',
		'us mountain standard time'       => 'America/Phoenix',
		'mountain standard time'          => 'America/Denver',
		'central standard time'           => 'America/Chicago',
		'canada central standard time'    => 'America/Regina',
		'central america standard time'   => 'America/Guatemala',
		'central standard time (mexico)'  => 'America/Mexico_City',
		'eastern standard time'           => 'America/New_York',
		'us eastern standard time'        => 'America/Indianapolis',
		'sa pacific standard time'        => 'America/Bogota',
		'atlantic standard time'          => 'America/Halifax',
		'newfoundland standard time'      => 'America/St_Johns',
		'e. south america standard time'  => 'America/Sao_Paulo',
		'argentina standard time'         => 'America/Buenos_Aires',
		'pacific sa standard time'        => 'America/Santiago',
		'gmt standard time'               => 'Europe/London',
		'greenwich standard time'         => 'Atlantic/Reykjavik',
		'utc'                             => 'UTC',
		'coordinated universal time'      => 'UTC',
		'w. europe standard time'         => 'Europe/Berlin',
		'central europe standard time'    => 'Europe/Budapest',
		'central european standard time'  => 'Europe/Warsaw',
		'romance standard time'           => 'Europe/Paris',
		'w. central africa standard time' => 'Africa/Lagos',
		'gtb standard time'               => 'Europe/Bucharest',
		'e. europe standard time'         => 'Europe/Chisinau',
		'fle standard time'               => 'Europe/Kiev',
		'kaliningrad standard time'       => 'Europe/Kaliningrad',
		'russian standard time'           => 'Europe/Moscow',
		'belarus standard time'           => 'Europe/Minsk',
		'turkey standard time'            => 'Europe/Istanbul',
		'israel standard time'            => 'Asia/Jerusalem',
		'egypt standard time'             => 'Africa/Cairo',
		'south africa standard time'      => 'Africa/Johannesburg',
		'arabian standard time'           => 'Asia/Dubai',
		'arab standard time'              => 'Asia/Riyadh',
		'iran standard time'              => 'Asia/Tehran',
		'georgian standard time'          => 'Asia/Tbilisi',
		'caucasus standard time'          => 'Asia/Yerevan',
		'azerbaijan standard time'        => 'Asia/Baku',
		'ekaterinburg standard time'      => 'Asia/Yekaterinburg',
		'west asia standard time'         => 'Asia/Tashkent',
		'pakistan standard time'          => 'Asia/Karachi',
		'india standard time'             => 'Asia/Kolkata',
		'central asia standard time'      => 'Asia/Almaty',
		'se asia standard time'           => 'Asia/Bangkok',
		'china standard time'             => 'Asia/Shanghai',
		'singapore standard time'         => 'Asia/Singapore',
		'taipei standard time'            => 'Asia/Taipei',
		'tokyo standard time'             => 'Asia/Tokyo',
		'korea standard time'             => 'Asia/Seoul',
		'aus eastern standard time'       => 'Australia/Sydney',
		'e. australia standard time'      => 'Australia/Brisbane',
		'cen. australia standard time'    => 'Australia/Adelaide',
		'w. australia standard time'      => 'Australia/Perth',
		'new zealand standard time'       => 'Pacific/Auckland',
	);

	/** Zone for all-day dates (the site's zone: a day is a day where the site is). */
	private DateTimeZone $default_tz;
	/** Zone for "floating" times without a zone (the feed's X-WR-TIMEZONE, else the site's). */
	private DateTimeZone $float_tz;
	private int $periods_used = 0;
	private bool $over_budget = false;
	/** @var array<string, DateTimeZone> */
	private array $zone_cache = array();
	/** @var array<string, string> TZID → X-LIC-LOCATION from VTIMEZONE blocks. */
	private array $vtimezones = array();

	private function __construct( DateTimeZone $default_tz ) {
		$this->default_tz = $default_tz;
		$this->float_tz   = $default_tz;
	}

	/**
	 * Read a feed and return every event occurrence overlapping [from, to).
	 *
	 * @param string       $text       Raw .ics content.
	 * @param DateTimeZone $default_tz Zone for "floating" times and all-day dates when the feed names none.
	 * @return array{name: string, time_zone: string, events: array[], truncated: bool}
	 */
	public static function parse( string $text, DateTimeZone $default_tz, int $from, int $to ): array {
		$parser = new self( $default_tz );
		return $parser->run( $text, $from, $to );
	}

	/** Quick check used before trusting a download. */
	public static function looks_like_calendar( string $text ): bool {
		return false !== stripos( substr( ltrim( $text, "\xEF\xBB\xBF \t\r\n" ), 0, 200 ), 'BEGIN:VCALENDAR' );
	}

	/*
	 * ------------------------------------------------------------------
	 * Reading the file
	 * ------------------------------------------------------------------
	 */

	private function run( string $text, int $from, int $to ): array {
		$text  = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text  = (string) preg_replace( "/\n[ \t]/", '', $text ); // Unfold continuation lines.
		$text  = preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		$lines = explode( "\n", (string) $text );

		$calendar = array();
		$events   = array();
		$stack    = array();
		$current  = null;
		$tz_id    = '';
		$tz_loc   = '';

		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$prop = self::parse_line( $line );
			if ( null === $prop ) {
				continue;
			}
			[ $name, $params, $value ] = $prop;

			if ( 'BEGIN' === $name ) {
				$component = strtoupper( trim( $value ) );
				$stack[]   = $component;
				if ( 'VEVENT' === $component && 2 === count( $stack ) ) {
					$current = array();
				} elseif ( 'VTIMEZONE' === $component ) {
					$tz_id  = '';
					$tz_loc = '';
				}
				continue;
			}
			if ( 'END' === $name ) {
				$component = strtoupper( trim( $value ) );
				if ( 'VEVENT' === $component && 2 === count( $stack ) && null !== $current ) {
					$events[] = $current;
					$current  = null;
				} elseif ( 'VTIMEZONE' === $component && '' !== $tz_id && '' !== $tz_loc ) {
					$this->vtimezones[ $tz_id ] = $tz_loc;
				}
				array_pop( $stack );
				continue;
			}

			$depth = count( $stack );
			$top   = $stack[ $depth - 1 ] ?? '';
			if ( null !== $current && 2 === $depth && 'VEVENT' === $top ) {
				$current[ $name ][] = array( $params, $value );
			} elseif ( 'VTIMEZONE' === $top ) {
				if ( 'TZID' === $name ) {
					$tz_id = trim( $value );
				} elseif ( 'X-LIC-LOCATION' === $name ) {
					$tz_loc = trim( $value );
				}
			} elseif ( 1 === $depth && 'VCALENDAR' === $top ) {
				$calendar[ $name ] = $value;
			}
		}

		$cal_tz = '';
		if ( ! empty( $calendar['X-WR-TIMEZONE'] ) ) {
			$zone = $this->zone( (string) $calendar['X-WR-TIMEZONE'] );
			if ( null !== $zone ) {
				$this->float_tz = $zone;
				$cal_tz         = $zone->getName();
			}
		}

		$out       = array();
		$truncated = false;
		$masters   = array();
		$overrides = array();
		$by_uid    = array();
		foreach ( $events as $props ) {
			$event = $this->read_event( $props );
			if ( null === $event ) {
				continue;
			}
			if ( null !== $event['recurrence_id'] ) {
				$overrides[] = $event;
			} else {
				// Some generators reuse one UID for unrelated events: keep them apart.
				if ( isset( $by_uid[ $event['uid'] ] ) && '' === $event['rrule'] ) {
					$event['uid'] .= '#' . self::key( $event['start'], $event['all_day'] );
				}
				$by_uid[ $event['uid'] ] = $event;
				$masters[]               = $event;
			}
		}

		// A moved occurrence often omits CLASS/TRANSP: it must never be less private than its series.
		foreach ( $overrides as $i => $o ) {
			$m = $by_uid[ $o['uid'] ] ?? null;
			if ( null === $m ) {
				continue;
			}
			if ( self::privacy_rank( $m['visibility'] ) > self::privacy_rank( $o['visibility'] ) ) {
				$overrides[ $i ]['visibility'] = $m['visibility'];
			}
			if ( ! $o['transp_set'] ) {
				$overrides[ $i ]['transparency'] = $m['transparency'];
			}
		}

		// Occurrences replaced by a RECURRENCE-ID event, per UID.
		$replaced = array();
		foreach ( $overrides as $o ) {
			$replaced[ $o['uid'] ][ $o['recurrence_id'] ] = true;
		}

		foreach ( $masters as $m ) {
			foreach ( $this->occurrences( $m, $replaced[ $m['uid'] ] ?? array(), $from, $to ) as $occ ) {
				$out[] = $occ;
				if ( count( $out ) >= self::MAX_INSTANCES ) {
					$truncated = true;
					break 2;
				}
			}
		}
		foreach ( $overrides as $o ) {
			if ( 'cancelled' === $o['status'] || count( $out ) >= self::MAX_INSTANCES ) {
				continue;
			}
			$occ = $this->instance( $o, $o['start'], $o['recurrence_id'], true );
			if ( $this->over_budget ) {
				$truncated = true;
			}
			if ( $occ['end_ts'] > $from && $occ['start_ts'] < $to ) {
				$out[] = $occ;
			}
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				return $a['start_ts'] <=> $b['start_ts'];
			}
		);

		return array(
			'name'      => isset( $calendar['X-WR-CALNAME'] ) ? self::unescape( (string) $calendar['X-WR-CALNAME'] ) : '',
			'time_zone' => $cal_tz,
			'events'    => $out,
			'truncated' => $truncated || $this->over_budget,
		);
	}

	/**
	 * "DTSTART;TZID="Europe/Berlin":20261028T100000" → ['DTSTART', ['TZID' => 'Europe/Berlin'], '20261028T100000'].
	 * Colons and semicolons inside quoted parameter values are respected.
	 *
	 * @return array{0: string, 1: array<string, string>, 2: string}|null
	 */
	private static function parse_line( string $line ): ?array {
		$len    = strlen( $line );
		$quoted = false;
		$colon  = -1;
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $line[ $i ];
			if ( '"' === $ch ) {
				$quoted = ! $quoted;
			} elseif ( ':' === $ch && ! $quoted ) {
				$colon = $i;
				break;
			}
		}
		if ( $colon < 1 ) {
			return null;
		}
		$head  = substr( $line, 0, $colon );
		$value = substr( $line, $colon + 1 );

		$parts  = array();
		$buf    = '';
		$quoted = false;
		$hlen   = strlen( $head );
		for ( $i = 0; $i < $hlen; $i++ ) {
			$ch = $head[ $i ];
			if ( '"' === $ch ) {
				$quoted = ! $quoted;
				$buf   .= $ch;
			} elseif ( ';' === $ch && ! $quoted ) {
				$parts[] = $buf;
				$buf     = '';
			} else {
				$buf .= $ch;
			}
		}
		$parts[] = $buf;

		$name   = strtoupper( trim( (string) array_shift( $parts ) ) );
		$params = array();
		foreach ( $parts as $part ) {
			$eq = strpos( $part, '=' );
			if ( false === $eq ) {
				continue;
			}
			$params[ strtoupper( trim( substr( $part, 0, $eq ) ) ) ] = trim( substr( $part, $eq + 1 ), " \t\"" );
		}
		return array( $name, $params, $value );
	}

	private static function unescape( string $text ): string {
		return strtr(
			$text,
			array(
				'\\n'  => "\n",
				'\\N'  => "\n",
				'\\,'  => ',',
				'\\;'  => ';',
				'\\\\' => '\\',
			)
		);
	}

	/** First value of a property, or ''. */
	private static function first( array $props, string $name ): string {
		return isset( $props[ $name ][0] ) ? (string) $props[ $name ][0][1] : '';
	}

	/*
	 * ------------------------------------------------------------------
	 * Events
	 * ------------------------------------------------------------------
	 */

	private function read_event( array $props ): ?array {
		if ( empty( $props['DTSTART'][0] ) ) {
			return null;
		}
		[ $sp, $sv ] = $props['DTSTART'][0];
		$start       = $this->parse_datetime( $sv, $sp );
		if ( null === $start ) {
			return null;
		}
		$all_day = $start['all_day'];

		// Duration in whole days (all-day) or seconds (timed).
		$days    = 0;
		$seconds = 0;
		if ( ! empty( $props['DTEND'][0] ) ) {
			$end = $this->parse_datetime( $props['DTEND'][0][1], $props['DTEND'][0][0] );
			if ( null !== $end ) {
				if ( $all_day ) {
					$days = (int) $start['dt']->diff( $end['dt'] )->format( '%r%a' );
				} else {
					$seconds = $end['dt']->getTimestamp() - $start['dt']->getTimestamp();
				}
			}
		} elseif ( ! empty( $props['DURATION'][0] ) ) {
			$dur     = self::parse_duration( (string) $props['DURATION'][0][1] );
			$days    = $all_day ? $dur['days'] : 0;
			$seconds = $all_day ? 0 : $dur['days'] * 86400 + $dur['seconds'];
		} elseif ( $all_day ) {
			$days = 1;
		}
		if ( $all_day ) {
			$days = max( 1, $days );
		}
		$seconds = max( 0, $seconds );

		$uid = trim( self::first( $props, 'UID' ) );
		if ( '' === $uid ) {
			$uid = md5( $sv . '|' . self::first( $props, 'SUMMARY' ) );
		}

		$recurrence_id = null;
		if ( ! empty( $props['RECURRENCE-ID'][0] ) ) {
			$rid = $this->parse_datetime( $props['RECURRENCE-ID'][0][1], $props['RECURRENCE-ID'][0][0] );
			if ( null !== $rid ) {
				$recurrence_id = self::key( $rid['dt'], $rid['all_day'] );
			}
		}

		$exdates = array();
		foreach ( (array) ( $props['EXDATE'] ?? array() ) as $ex ) {
			foreach ( explode( ',', (string) $ex[1] ) as $value ) {
				$d = $this->parse_datetime( trim( $value ), $ex[0] + array( 'VALUE' => $all_day ? 'DATE' : '' ) );
				if ( null !== $d ) {
					$exdates[ self::key( $d['dt'], $all_day ) ] = true;
				}
			}
		}
		$rdates = array();
		foreach ( (array) ( $props['RDATE'] ?? array() ) as $rd ) {
			if ( 'PERIOD' === strtoupper( $rd[0]['VALUE'] ?? '' ) ) {
				continue;
			}
			foreach ( explode( ',', (string) $rd[1] ) as $value ) {
				$d = $this->parse_datetime( trim( $value ), $rd[0] );
				if ( null !== $d ) {
					$rdates[] = $all_day ? $d['dt'] : $d['dt']->setTimezone( $start['dt']->getTimezone() );
				}
			}
		}

		$updated = 0;
		foreach ( array( 'LAST-MODIFIED', 'DTSTAMP' ) as $stamp ) {
			if ( ! empty( $props[ $stamp ][0] ) ) {
				$d = $this->parse_datetime( $props[ $stamp ][0][1], $props[ $stamp ][0][0] );
				if ( null !== $d ) {
					$updated = $d['dt']->getTimestamp();
					break;
				}
			}
		}

		$class  = strtoupper( trim( self::first( $props, 'CLASS' ) ) );
		$transp = strtoupper( trim( self::first( $props, 'TRANSP' ) ) );
		$busy   = strtoupper( trim( self::first( $props, 'X-MICROSOFT-CDO-BUSYSTATUS' ) ) );
		$status = strtoupper( trim( self::first( $props, 'STATUS' ) ) );

		return array(
			'uid'           => $uid,
			'start'         => $start['dt'],
			'all_day'       => $all_day,
			'days'          => $days,
			'seconds'       => $seconds,
			'rrule'         => self::first( $props, 'RRULE' ),
			'exdates'       => $exdates,
			'rdates'        => $rdates,
			'recurrence_id' => $recurrence_id,
			'summary'       => self::unescape( self::first( $props, 'SUMMARY' ) ),
			'description'   => self::unescape( self::first( $props, 'DESCRIPTION' ) ),
			'location'      => self::unescape( self::first( $props, 'LOCATION' ) ),
			'url'           => trim( self::first( $props, 'URL' ) ),
			'status'        => 'CANCELLED' === $status ? 'cancelled' : ( 'TENTATIVE' === $status ? 'tentative' : 'confirmed' ),
			'visibility'    => 'PRIVATE' === $class ? 'private' : ( 'CONFIDENTIAL' === $class ? 'confidential' : 'default' ),
			// Outlook marks "free" time with its own property instead of TRANSP.
			'transparency'  => 'TRANSPARENT' === $transp || 'FREE' === $busy ? 'transparent' : 'opaque',
			'transp_set'    => '' !== $transp || '' !== $busy,
			'updated_ts'    => $updated,
		);
	}

	/**
	 * Every occurrence of a (possibly recurring) event that overlaps the window.
	 *
	 * @param array<string, bool> $replaced Occurrence keys that have their own RECURRENCE-ID event.
	 * @return array[]
	 */
	private function occurrences( array $event, array $replaced, int $from, int $to ): array {
		if ( 'cancelled' === $event['status'] ) {
			return array();
		}
		$starts = '' === $event['rrule']
			? array( $event['start'] )
			: $this->expand( $event['start'], $event['all_day'], $event['rrule'], $from, $to );
		// RFC 5545: DTSTART is always an occurrence, even if the rule itself would skip it.
		if ( '' !== $event['rrule'] ) {
			array_unshift( $starts, $event['start'] );
		}
		foreach ( $event['rdates'] as $rdate ) {
			$starts[] = $rdate;
		}

		$out  = array();
		$seen = array();
		foreach ( $starts as $start ) {
			$key = self::key( $start, $event['all_day'] );
			if ( isset( $seen[ $key ] ) || isset( $event['exdates'][ $key ] ) || isset( $replaced[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$occ          = $this->instance( $event, $start, '' === $event['rrule'] && array() === $event['rdates'] ? '' : $key, false );
			if ( $occ['end_ts'] > $from && $occ['start_ts'] < $to ) {
				$out[] = $occ;
			}
		}
		return $out;
	}

	/**
	 * One concrete occurrence in a neutral shape (turned into a table row by the caller).
	 *
	 * @param string $key Occurrence key ('' for a one-off event).
	 */
	private function instance( array $event, DateTimeImmutable $start, string $key, bool $is_override ): array {
		if ( $event['all_day'] ) {
			$first  = $start->format( 'Y-m-d' );
			$next   = $start->modify( '+' . $event['days'] . ' days' );
			$s_ts   = ( new DateTimeImmutable( $first . ' 00:00:00', $this->default_tz ) )->getTimestamp();
			$e_ts   = ( new DateTimeImmutable( $next->format( 'Y-m-d' ) . ' 00:00:00', $this->default_tz ) )->getTimestamp();
			$s_date = $first;
			$e_date = $next->format( 'Y-m-d' );
		} else {
			$s_ts   = $start->getTimestamp();
			$e_ts   = $s_ts + $event['seconds'];
			$s_date = '';
			$e_date = '';
		}
		return array(
			'id'           => '' === $key ? $event['uid'] : $event['uid'] . '_' . $key,
			'recurring_id' => '' === $key ? '' : $event['uid'],
			'all_day'      => $event['all_day'] ? 1 : 0,
			'start_ts'     => $s_ts,
			'end_ts'       => max( $s_ts, $e_ts ),
			'start_date'   => $s_date,
			'end_date'     => $e_date,
			'time_zone'    => $event['all_day'] ? $this->default_tz->getName() : $start->getTimezone()->getName(),
			'summary'      => $event['summary'],
			'description'  => $event['description'],
			'location'     => $event['location'],
			'url'          => $event['url'],
			'status'       => $event['status'],
			'visibility'   => $event['visibility'],
			'transparency' => $event['transparency'],
			'updated_ts'   => $event['updated_ts'],
			'override'     => $is_override,
		);
	}

	private static function privacy_rank( string $visibility ): int {
		return 'confidential' === $visibility ? 2 : ( 'private' === $visibility ? 1 : 0 );
	}

	/** Stable key of an occurrence start: date for all-day, UTC instant for timed. */
	private static function key( DateTimeImmutable $dt, bool $all_day ): string {
		return $all_day ? $dt->format( 'Ymd' ) : gmdate( 'Ymd\THis\Z', $dt->getTimestamp() );
	}

	/*
	 * ------------------------------------------------------------------
	 * Dates, durations, zones
	 * ------------------------------------------------------------------
	 */

	/**
	 * @return array{dt: DateTimeImmutable, all_day: bool}|null
	 */
	private function parse_datetime( string $value, array $params ): ?array {
		$value = strtoupper( trim( $value ) );
		try {
			if ( 'DATE' === strtoupper( $params['VALUE'] ?? '' ) || preg_match( '/^\d{8}$/', $value ) ) {
				$value = substr( $value, 0, 8 );
				if ( ! preg_match( '/^\d{8}$/', $value ) ) {
					return null;
				}
				$dt = DateTimeImmutable::createFromFormat( '!Ymd', $value, $this->default_tz );
				return $dt ? array( 'dt' => $dt, 'all_day' => true ) : null;
			}
			if ( ! preg_match( '/^(\d{8})T(\d{4})(\d{2})?(Z)?$/', $value, $m ) ) {
				return null;
			}
			$stamp = $m[1] . 'T' . $m[2] . ( '' !== ( $m[3] ?? '' ) ? $m[3] : '00' );
			if ( ! empty( $m[4] ) ) {
				$zone = new DateTimeZone( 'UTC' );
			} elseif ( ! empty( $params['TZID'] ) ) {
				$zone = $this->zone( (string) $params['TZID'] ) ?? $this->float_tz;
			} else {
				$zone = $this->float_tz; // Floating time.
			}
			$dt = DateTimeImmutable::createFromFormat( 'Ymd\THis', $stamp, $zone );
			return $dt ? array( 'dt' => $dt, 'all_day' => false ) : null;
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * @return array{days: int, seconds: int}
	 */
	private static function parse_duration( string $value ): array {
		if ( ! preg_match( '/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/i', trim( $value ), $m ) ) {
			return array(
				'days'    => 0,
				'seconds' => 0,
			);
		}
		$days    = (int) ( $m[2] ?? 0 ) * 7 + (int) ( $m[3] ?? 0 );
		$seconds = (int) ( $m[4] ?? 0 ) * 3600 + (int) ( $m[5] ?? 0 ) * 60 + (int) ( $m[6] ?? 0 );
		if ( '-' === ( $m[1] ?? '' ) ) {
			return array(
				'days'    => 0,
				'seconds' => 0,
			);
		}
		return array(
			'days'    => $days,
			'seconds' => $seconds,
		);
	}

	/**
	 * Find a usable zone for a TZID however the feed spelled it.
	 */
	private function zone( string $tzid ): ?DateTimeZone {
		$tzid = trim( $tzid, " \t\"" );
		if ( '' === $tzid ) {
			return null;
		}
		if ( array_key_exists( $tzid, $this->zone_cache ) ) {
			return $this->zone_cache[ $tzid ];
		}

		$candidates = array( $tzid );
		if ( isset( $this->vtimezones[ $tzid ] ) ) {
			$candidates[] = $this->vtimezones[ $tzid ];
		}
		// "/mozilla.org/20050126_1/Europe/Berlin", "/softwarestudio.org/Olson_20011030_5/America/New_York".
		if ( false !== strpos( $tzid, '/' ) ) {
			$parts = array_values( array_filter( explode( '/', $tzid ), 'strlen' ) );
			$n     = count( $parts );
			if ( $n >= 3 ) {
				$candidates[] = $parts[ $n - 3 ] . '/' . $parts[ $n - 2 ] . '/' . $parts[ $n - 1 ];
			}
			if ( $n >= 2 ) {
				$candidates[] = $parts[ $n - 2 ] . '/' . $parts[ $n - 1 ];
			}
		}
		$lower = strtolower( $tzid );
		if ( isset( self::WINDOWS_ZONES[ $lower ] ) ) {
			$candidates[] = self::WINDOWS_ZONES[ $lower ];
		}
		// Outlook display names: "(UTC+01:00) Amsterdam, Berlin, Bern, Rome, Stockholm, Vienna".
		$offset = null;
		if ( preg_match( '/^\((?:UTC|GMT)\s*(?:([+-])(\d{1,2}):?(\d{2}))?\)\s*(.*)$/i', $tzid, $m ) ) {
			foreach ( preg_split( '/\s*,\s*/', (string) $m[4] ) as $city ) {
				$city = str_replace( ' ', '_', trim( $city ) );
				foreach ( array( 'Europe', 'America', 'Asia', 'Africa', 'Australia', 'Pacific', 'Atlantic' ) as $area ) {
					$candidates[] = $area . '/' . $city;
				}
			}
			$offset = '' !== ( $m[1] ?? '' ) ? $m[1] . str_pad( $m[2], 2, '0', STR_PAD_LEFT ) . ':' . $m[3] : '+00:00';
		}

		$found = null;
		foreach ( $candidates as $name ) {
			if ( ! preg_match( '#^[A-Za-z_+\-/0-9:]+$#', $name ) ) {
				continue;
			}
			try {
				$found = new DateTimeZone( $name );
				break;
			} catch ( Exception $e ) {
				continue;
			}
		}
		if ( null === $found && null !== $offset ) {
			try {
				$found = new DateTimeZone( $offset );
			} catch ( Exception $e ) {
				$found = null;
			}
		}
		$this->zone_cache[ $tzid ] = $found;
		return $found;
	}

	/*
	 * ------------------------------------------------------------------
	 * Recurrence (RRULE)
	 * ------------------------------------------------------------------
	 */

	/**
	 * Start times of a recurring event, in order, up to the end of the window.
	 * Rules using parts this reader does not support yield only the first occurrence
	 * rather than wrong dates.
	 *
	 * @return DateTimeImmutable[]
	 */
	private function expand( DateTimeImmutable $start, bool $all_day, string $rrule, int $from, int $to ): array {
		$rule = array();
		foreach ( explode( ';', strtoupper( trim( $rrule ) ) ) as $part ) {
			$eq = strpos( $part, '=' );
			if ( false !== $eq ) {
				$rule[ substr( $part, 0, $eq ) ] = substr( $part, $eq + 1 );
			}
		}
		$freq = $rule['FREQ'] ?? '';
		foreach ( array( 'BYWEEKNO', 'BYYEARDAY', 'BYHOUR', 'BYMINUTE', 'BYSECOND' ) as $unsupported ) {
			if ( isset( $rule[ $unsupported ] ) ) {
				return array( $start );
			}
		}
		if ( ! in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			return array( $start );
		}

		$interval = max( 1, (int) ( $rule['INTERVAL'] ?? 1 ) );
		$count    = isset( $rule['COUNT'] ) ? max( 0, (int) $rule['COUNT'] ) : null;
		$until    = null;
		if ( isset( $rule['UNTIL'] ) ) {
			// Without "Z", UNTIL is in the same zone as DTSTART.
			$u_params = 'Z' === substr( $rule['UNTIL'], -1 ) ? array() : array( 'TZID' => $start->getTimezone()->getName() );
			$u        = $this->parse_datetime( $rule['UNTIL'], $u_params );
			if ( null !== $u ) {
				// A date-only UNTIL (or any UNTIL of an all-day series) includes that whole day.
				$until = $u['all_day'] || $all_day
					? ( new DateTimeImmutable( $u['dt']->format( 'Y-m-d' ) . ' 23:59:59', $start->getTimezone() ) )->getTimestamp()
					: $u['dt']->getTimestamp();
			}
		}

		$by_month    = self::int_list( $rule['BYMONTH'] ?? '' );
		$by_monthday = self::int_list( $rule['BYMONTHDAY'] ?? '' );
		$by_setpos   = self::int_list( $rule['BYSETPOS'] ?? '' );
		$by_day      = array();
		foreach ( array_filter( explode( ',', $rule['BYDAY'] ?? '' ) ) as $d ) {
			if ( preg_match( '/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', trim( $d ), $m ) ) {
				$by_day[] = array( '' === $m[1] ? 0 : (int) $m[1], self::WEEKDAYS[ $m[2] ] );
			}
		}
		$wkst = self::WEEKDAYS[ $rule['WKST'] ?? 'MO' ] ?? 1;

		$time  = $start->format( 'H:i:s' );
		$zone  = $start->getTimezone();
		$first = $start->getTimestamp();
		$out   = array();
		$n     = 0;

		// Period anchors: the day / week start / first of month / 1 January containing DTSTART.
		$anchor = $start->setTime( 0, 0, 0 );
		if ( 'WEEKLY' === $freq ) {
			$back   = ( (int) $anchor->format( 'N' ) - $wkst + 7 ) % 7;
			$anchor = $anchor->modify( '-' . $back . ' days' );
		} elseif ( 'MONTHLY' === $freq ) {
			$anchor = $anchor->modify( 'first day of this month' );
		} elseif ( 'YEARLY' === $freq ) {
			$anchor = $anchor->setDate( (int) $anchor->format( 'Y' ), 1, 1 );
		}

		// Without COUNT, nothing before the window matters: start just before it instead of
		// walking from DTSTART (a daily rule from 1990 would otherwise cost 13 000 steps).
		$p0 = 0;
		if ( null === $count && $from > $first ) {
			$f    = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( $zone );
			$diff = $anchor->diff( $f );
			$span = 0;
			if ( 'DAILY' === $freq ) {
				$span = (int) $diff->format( '%a' );
			} elseif ( 'WEEKLY' === $freq ) {
				$span = intdiv( (int) $diff->format( '%a' ), 7 );
			} elseif ( 'MONTHLY' === $freq ) {
				$span = $diff->y * 12 + $diff->m;
			} else {
				$span = $diff->y;
			}
			$p0 = max( 0, intdiv( $span, $interval ) - 1 );
		}
		$start_counted = false;

		for ( $p = $p0; $p < $p0 + self::MAX_PERIODS; $p++ ) {
			if ( ++$this->periods_used > self::MAX_TOTAL_PERIODS ) {
				$this->over_budget = true;
				break;
			}
			$k = $p * $interval;
			switch ( $freq ) {
				case 'DAILY':
					$period = $anchor->modify( '+' . $k . ' days' );
					$dates  = array( $period );
					break;
				case 'WEEKLY':
					$period = $anchor->modify( '+' . ( $k * 7 ) . ' days' );
					$dates  = array();
					$wanted = array() === $by_day ? array( (int) $start->format( 'N' ) ) : array_column( $by_day, 1 );
					for ( $i = 0; $i < 7; $i++ ) {
						$d = $period->modify( '+' . $i . ' days' );
						if ( in_array( (int) $d->format( 'N' ), $wanted, true ) ) {
							$dates[] = $d;
						}
					}
					break;
				case 'MONTHLY':
					$period = $anchor->modify( '+' . $k . ' months' );
					$dates  = $this->month_dates( $period, $start, $by_monthday, $by_day );
					break;
				default: // YEARLY.
					$period = $anchor->modify( '+' . $k . ' years' );
					$dates  = $this->year_dates( $period, $start, $by_month, $by_monthday, $by_day );
					break;
			}

			// Everything later than the window is irrelevant (COUNT only needs what came before).
			if ( $period->getTimestamp() > $to + 86400 ) {
				break;
			}

			// Filters that narrow every frequency.
			$dates = array_values(
				array_filter(
					$dates,
					static function ( DateTimeImmutable $d ) use ( $by_month, $by_monthday, $by_day, $freq ): bool {
						if ( array() !== $by_month && ! in_array( (int) $d->format( 'n' ), $by_month, true ) ) {
							return false;
						}
						if ( 'DAILY' === $freq || 'WEEKLY' === $freq ) {
							if ( array() !== $by_monthday && ! self::matches_monthday( $d, $by_monthday ) ) {
								return false;
							}
							if ( 'DAILY' === $freq && array() !== $by_day && ! in_array( (int) $d->format( 'N' ), array_column( $by_day, 1 ), true ) ) {
								return false;
							}
						}
						return true;
					}
				)
			);
			usort(
				$dates,
				static function ( DateTimeImmutable $a, DateTimeImmutable $b ): int {
					return $a <=> $b;
				}
			);
			if ( array() !== $by_setpos && array() !== $dates ) {
				$picked = array();
				$total  = count( $dates );
				foreach ( $by_setpos as $pos ) {
					$idx = $pos > 0 ? $pos - 1 : $total + $pos;
					if ( isset( $dates[ $idx ] ) ) {
						$picked[ $idx ] = $dates[ $idx ];
					}
				}
				ksort( $picked );
				$dates = array_values( $picked );
			}

			foreach ( $dates as $d ) {
				$occ = $all_day ? $d : new DateTimeImmutable( $d->format( 'Y-m-d' ) . ' ' . $time, $zone );
				$ts  = $occ->getTimestamp();
				if ( $ts < $first ) {
					continue;
				}
				if ( ! $start_counted ) {
					$start_counted = true;
					// DTSTART is an occurrence of its own (added by the caller); if the rule
					// itself skips it, it still uses up one of COUNT.
					if ( $ts > $first && null !== $count && 0 === $p0 ) {
						$count = max( 0, $count - 1 );
					}
				}

				if ( null !== $until && $ts > $until ) {
					return $out;
				}
				if ( null !== $count && $n >= $count ) {
					return $out;
				}
				++$n;
				if ( $ts > $to ) {
					return $out;
				}
				$out[] = $occ;
			}
		}
		return $out;
	}

	/**
	 * Candidate days of one month for MONTHLY (and YEARLY with BYMONTH) rules.
	 *
	 * @param array<int, array{0:int,1:int}> $by_day
	 * @return DateTimeImmutable[]
	 */
	private function month_dates( DateTimeImmutable $month, DateTimeImmutable $start, array $by_monthday, array $by_day ): array {
		$first = $month->modify( 'first day of this month' );
		$len   = (int) $first->format( 't' );
		$days  = array();

		if ( array() !== $by_day ) {
			foreach ( $by_day as [ $ord, $wd ] ) {
				$matches = array();
				for ( $i = 1; $i <= $len; $i++ ) {
					if ( (int) $first->modify( '+' . ( $i - 1 ) . ' days' )->format( 'N' ) === $wd ) {
						$matches[] = $i;
					}
				}
				if ( 0 === $ord ) {
					$days = array_merge( $days, $matches );
				} else {
					$idx = $ord > 0 ? $ord - 1 : count( $matches ) + $ord;
					if ( isset( $matches[ $idx ] ) ) {
						$days[] = $matches[ $idx ];
					}
				}
			}
			if ( array() !== $by_monthday ) {
				$md   = self::resolve_monthdays( $by_monthday, $len );
				$days = array_values( array_intersect( $days, $md ) );
			}
		} elseif ( array() !== $by_monthday ) {
			$days = self::resolve_monthdays( $by_monthday, $len );
		} else {
			$dom = (int) $start->format( 'j' );
			if ( $dom <= $len ) {
				$days = array( $dom );
			}
		}

		$out = array();
		foreach ( array_unique( $days ) as $day ) {
			$out[] = $first->modify( '+' . ( $day - 1 ) . ' days' );
		}
		return $out;
	}

	/**
	 * @return DateTimeImmutable[]
	 */
	private function year_dates( DateTimeImmutable $year, DateTimeImmutable $start, array $by_month, array $by_monthday, array $by_day ): array {
		$y = (int) $year->format( 'Y' );

		// "BYDAY=20MO" without BYMONTH: the n-th weekday of the whole year.
		if ( array() === $by_month && array() !== $by_day && array() === $by_monthday && 0 !== $by_day[0][0] ) {
			$out = array();
			foreach ( $by_day as [ $ord, $wd ] ) {
				$matches = array();
				$d       = $year->setDate( $y, 1, 1 );
				while ( (int) $d->format( 'Y' ) === $y ) {
					if ( (int) $d->format( 'N' ) === $wd ) {
						$matches[] = $d;
					}
					$d = $d->modify( '+1 day' );
				}
				$idx = $ord > 0 ? $ord - 1 : count( $matches ) + $ord;
				if ( isset( $matches[ $idx ] ) ) {
					$out[] = $matches[ $idx ];
				}
			}
			return $out;
		}

		$plain_day = array() !== $by_day && 0 === max( array_map( 'abs', array_column( $by_day, 0 ) ) );
		if ( array() !== $by_month ) {
			$months = $by_month;
		} elseif ( array() !== $by_monthday || $plain_day ) {
			$months = range( 1, 12 ); // "Every 1st of the month" / "every Monday", all year round.
		} else {
			$months = array( (int) $start->format( 'n' ) );
		}
		$out    = array();
		foreach ( $months as $month ) {
			if ( $month < 1 || $month > 12 ) {
				continue;
			}
			$out = array_merge( $out, $this->month_dates( $year->setDate( $y, $month, 1 ), $start, $by_monthday, $by_day ) );
		}
		return $out;
	}

	/**
	 * @return int[] Day numbers within a month of $len days (negative values count from the end).
	 */
	private static function resolve_monthdays( array $by_monthday, int $len ): array {
		$out = array();
		foreach ( $by_monthday as $md ) {
			$day = $md > 0 ? $md : $len + $md + 1;
			if ( $day >= 1 && $day <= $len ) {
				$out[] = $day;
			}
		}
		return $out;
	}

	private static function matches_monthday( DateTimeImmutable $d, array $by_monthday ): bool {
		return in_array( (int) $d->format( 'j' ), self::resolve_monthdays( $by_monthday, (int) $d->format( 't' ) ), true );
	}

	/**
	 * @return int[]
	 */
	private static function int_list( string $value ): array {
		$out = array();
		foreach ( explode( ',', $value ) as $v ) {
			$v = trim( $v );
			if ( '' !== $v && preg_match( '/^[+-]?\d+$/', $v ) ) {
				$out[] = (int) $v;
			}
		}
		return $out;
	}
}
