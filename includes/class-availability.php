<?php
/**
 * Free-slots mode: turns working hours minus busy time into bookable slots.
 *
 * Visitors only ever receive start/end times of free slots — never event titles,
 * calendars or anything else — so even private calendars can safely feed it.
 * A "request" button then opens e-mail, WhatsApp, Telegram, Instagram or any booking
 * link with the chosen time filled in; nothing is written to Google.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use DateTimeImmutable;
use Exception;

defined( 'ABSPATH' ) || exit;

final class Availability {

	private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;
	public const MAX_DAYS   = 180;

	private Settings $settings;
	private Event_Store $store;

	public function __construct( Settings $settings, Event_Store $store ) {
		$this->settings = $settings;
		$this->store    = $store;
	}

	public static function defaults(): array {
		$weekday = array( array( '10:00', '18:00' ) );
		return array(
			// ISO weekday (1 = Monday … 7 = Sunday) => up to two [from, to] ranges.
			'hours'     => array(
				1 => $weekday,
				2 => $weekday,
				3 => $weekday,
				4 => $weekday,
				5 => $weekday,
				6 => array(),
				7 => array(),
			),
			'slot'      => 60,  // Minutes per slot.
			'step'      => 0,   // Minutes between slot starts; 0 = same as slot length.
			'buffer'    => 0,   // Minutes kept free before and after busy time.
			'notice'    => 12,  // Hours: earliest bookable time from now.
			'days'      => 30,  // How far ahead slots are offered.
			'email'     => '',
			'whatsapp'  => '',
			'telegram'  => '',
			'instagram' => '',
			'url'       => '',  // Own booking link; may contain {date} {time} {start} {end}.
			'message'   => '',  // Empty = default text in the page's language.
		);
	}

	public function options(): array {
		return self::sanitize( (array) $this->settings->get( 'availability' ) );
	}

	public static function sanitize( array $in ): array {
		$d   = self::defaults();
		$out = $d;

		if ( isset( $in['hours'] ) && is_array( $in['hours'] ) ) {
			for ( $day = 1; $day <= 7; $day++ ) {
				$ranges = array();
				foreach ( (array) ( $in['hours'][ $day ] ?? array() ) as $range ) {
					$from = self::clock( (string) ( $range[0] ?? '' ) );
					$to   = self::clock( (string) ( $range[1] ?? '' ) );
					if ( null !== $from && null !== $to && self::minutes( $to ) > self::minutes( $from ) ) {
						$ranges[] = array( $from, $to );
					}
				}
				$out['hours'][ $day ] = array_slice( $ranges, 0, 2 );
			}
		}
		$out['slot']   = self::bounded( $in['slot'] ?? $d['slot'], 10, 720, $d['slot'] );
		$out['step']   = (int) ( $in['step'] ?? 0 ) <= 0 ? 0 : self::bounded( $in['step'], 5, 720, 0 );
		$out['buffer'] = self::bounded( $in['buffer'] ?? 0, 0, 240, 0 );
		$out['notice'] = self::bounded( $in['notice'] ?? $d['notice'], 0, 24 * 60, $d['notice'] );
		$out['days']   = self::bounded( $in['days'] ?? $d['days'], 1, self::MAX_DAYS, $d['days'] );

		$out['email']     = (string) sanitize_email( (string) ( $in['email'] ?? '' ) );
		$out['whatsapp']  = preg_replace( '/\D+/', '', (string) ( $in['whatsapp'] ?? '' ) );
		$out['telegram']  = preg_replace( '/[^A-Za-z0-9_]/', '', ltrim( trim( (string) ( $in['telegram'] ?? '' ) ), '@' ) );
		$out['instagram'] = preg_replace( '/[^A-Za-z0-9_.]/', '', ltrim( trim( (string) ( $in['instagram'] ?? '' ) ), '@' ) );
		$url              = trim( (string) ( $in['url'] ?? '' ) );
		// Keep the {placeholders} readable: esc_url_raw would encode the braces.
		$out['url']     = preg_match( '#^https?://[^\s"<>]+$#i', $url ) ? $url : '';
		$out['message'] = sanitize_textarea_field( (string) ( $in['message'] ?? '' ) );
		return $out;
	}

	/** True when at least one way to send a request is configured. */
	public static function has_action( array $opts ): bool {
		return '' !== $opts['email'] || '' !== $opts['whatsapp'] || '' !== $opts['telegram'] || '' !== $opts['instagram'] || '' !== $opts['url'];
	}

	/*
	 * ------------------------------------------------------------------
	 * Slots
	 * ------------------------------------------------------------------
	 */

	/**
	 * Free slots for [start_date, start_date + days), plus the first later date that has any.
	 *
	 * @param string[] $calendar_ids Calendars whose busy time blocks slots (hidden ones included).
	 * @return array{days: array[], next: ?string, today: string, last: string}
	 */
	public function slots( array $calendar_ids, string $start_date, int $days ): array {
		$opts  = $this->options();
		$tz    = wp_timezone();
		$today = wp_date( 'Y-m-d' );
		$last  = wp_date( 'Y-m-d', time() + ( $opts['days'] - 1 ) * DAY_IN_SECONDS );
		$days  = max( 1, min( 31, $days ) );

		$all = $this->horizon( $calendar_ids, $opts );

		$out  = array();
		$next = null;
		try {
			$cursor = new DateTimeImmutable( $start_date . ' 00:00:00', $tz );
		} catch ( Exception $e ) {
			$cursor = new DateTimeImmutable( $today . ' 00:00:00', $tz );
		}
		$end = $cursor->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
		for ( $i = 0; $i < $days; $i++ ) {
			$date  = $cursor->modify( '+' . $i . ' days' )->format( 'Y-m-d' );
			$out[] = array(
				'date'  => $date,
				'slots' => $all[ $date ] ?? array(),
			);
		}
		foreach ( $all as $date => $slots ) {
			if ( $date >= $end && array() !== $slots ) {
				$next = $date;
				break;
			}
		}
		return array(
			'days'  => $out,
			'next'  => $next,
			'today' => $today,
			'last'  => $last,
		);
	}

	/**
	 * All free slots from today to the end of the booking horizon, by date (cached briefly).
	 *
	 * @return array<string, array<int, array{start: string, end: string}>>
	 */
	private function horizon( array $calendar_ids, array $opts ): array {
		$bucket    = (int) floor( time() / self::CACHE_TTL );
		$cache_key = 'calmora_cal_av_' . md5( wp_json_encode( array( $calendar_ids, $opts, Event_Store::data_version(), $bucket, wp_timezone_string() ) ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$tz       = wp_timezone();
		$now      = time();
		$earliest = $now + $opts['notice'] * HOUR_IN_SECONDS;
		$first    = new DateTimeImmutable( wp_date( 'Y-m-d' ) . ' 00:00:00', $tz );
		$horizon  = $first->modify( '+' . $opts['days'] . ' days' )->getTimestamp();
		$slot     = $opts['slot'] * MINUTE_IN_SECONDS;
		$step     = ( $opts['step'] > 0 ? $opts['step'] : $opts['slot'] ) * MINUTE_IN_SECONDS;
		$buffer   = $opts['buffer'] * MINUTE_IN_SECONDS;

		$busy = $this->busy( $calendar_ids, $first->getTimestamp() - DAY_IN_SECONDS, $horizon + DAY_IN_SECONDS, $buffer );

		$out = array();
		for ( $i = 0; $i < $opts['days']; $i++ ) {
			$day   = $first->modify( '+' . $i . ' days' );
			$date  = $day->format( 'Y-m-d' );
			$slots = array();
			foreach ( $opts['hours'][ (int) $day->format( 'N' ) ] ?? array() as $range ) {
				$ws = self::at( $day, $range[0] );
				$we = self::at( $day, $range[1] );
				for ( $t = $ws; $t + $slot <= $we; $t += $step ) {
					if ( $t < $earliest || $t >= $horizon || self::overlaps( $busy, $t, $t + $slot ) ) {
						continue;
					}
					$slots[] = array(
						'start' => wp_date( 'H:i', $t ),
						'end'   => wp_date( 'H:i', $t + $slot ),
					);
				}
			}
			$out[ $date ] = $slots;
		}

		set_transient( $cache_key, $out, self::CACHE_TTL );
		return $out;
	}

	/**
	 * Busy intervals, merged and sorted. Events marked "free" (transparent) do not block,
	 * cancelled ones neither; tentative ones do.
	 *
	 * @return array<int, array{0:int,1:int}>
	 */
	private function busy( array $calendar_ids, int $from, int $to, int $buffer ): array {
		$intervals = array();
		foreach ( $this->store->in_range( $calendar_ids, $from, $to, 10000 ) as $row ) {
			if ( 'transparent' === $row['transparency'] || 'cancelled' === $row['status'] ) {
				continue;
			}
			$intervals[] = array( (int) $row['start_ts'] - $buffer, (int) $row['end_ts'] + $buffer );
		}
		usort(
			$intervals,
			static function ( array $a, array $b ): int {
				return $a[0] <=> $b[0];
			}
		);
		$merged = array();
		foreach ( $intervals as $iv ) {
			$last = count( $merged ) - 1;
			if ( $last >= 0 && $iv[0] <= $merged[ $last ][1] ) {
				$merged[ $last ][1] = max( $merged[ $last ][1], $iv[1] );
			} else {
				$merged[] = $iv;
			}
		}
		return $merged;
	}

	private static function overlaps( array $busy, int $start, int $end ): bool {
		// Binary search for the first interval ending after $start.
		$lo = 0;
		$hi = count( $busy );
		while ( $lo < $hi ) {
			$mid = intdiv( $lo + $hi, 2 );
			if ( $busy[ $mid ][1] <= $start ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid;
			}
		}
		return isset( $busy[ $lo ] ) && $busy[ $lo ][0] < $end;
	}

	/** Timestamp of a wall-clock time ("09:30", "24:00") on a given local day. */
	private static function at( DateTimeImmutable $day, string $clock ): int {
		$minutes = self::minutes( $clock );
		return $day->setTime( intdiv( $minutes, 60 ) % 24, $minutes % 60 )->modify( $minutes >= 1440 ? '+1 day' : '+0 days' )->getTimestamp();
	}

	private static function clock( string $value ): ?string {
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', $value, $m ) ) {
			return null;
		}
		$h = (int) $m[1];
		$i = (int) $m[2];
		if ( $i > 59 || $h > 24 || ( 24 === $h && 0 !== $i ) ) {
			return null;
		}
		return sprintf( '%02d:%02d', $h, $i );
	}

	private static function minutes( string $clock ): int {
		[ $h, $i ] = array_map( 'intval', explode( ':', $clock ) );
		return $h * 60 + $i;
	}

	/**
	 * @param mixed $value
	 */
	private static function bounded( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $value ) );
	}
}
