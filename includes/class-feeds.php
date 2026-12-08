<?php
/**
 * Calendar feeds by link (.ics / iCal / webcal): Outlook, Apple iCloud, Airbnb, Booking,
 * Teamup, sports schedules, public holidays, or Google's own "secret address in iCal format".
 * No Google account or Cloud project is needed for these.
 *
 * Each feed is downloaded on the same 15-minute schedule as Google calendars, with
 * conditional requests (ETag / Last-Modified) so an unchanged feed costs almost nothing,
 * and fully re-read at least every few hours because the display window moves.
 * As with Google, old events are removed only after a complete, successful read.
 *
 * Feed links often contain a private token, so they are stored encrypted and never
 * appear on the site.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Feeds {

	public const PREFIX         = 'ics:';
	public const MAX_FEEDS      = 20;
	private const STATE_OPTION  = 'calmora_calendar_feeds_state';
	private const LOCK_OPTION   = 'calmora_calendar_feeds_lock';
	private const LOCK_TTL      = 10 * MINUTE_IN_SECONDS;
	private const FULL_EVERY    = 6 * HOUR_IN_SECONDS;
	private const MAX_BYTES     = 8 * MB_IN_BYTES;
	private const TIMEOUT       = 20;
	private const TIME_BUDGET   = 45;

	/** Colours for feeds (Google calendars bring their own). */
	private const COLORS = array( '#3f51b5', '#0b8043', '#d50000', '#f4511e', '#8e24aa', '#039be5', '#e67c73', '#33b679', '#f6bf26', '#616161' );

	private Settings $settings;
	private Event_Store $store;

	public function __construct( Settings $settings, Event_Store $store ) {
		$this->settings = $settings;
		$this->store    = $store;
	}

	public function register(): void {
		add_action( Sync::CRON_HOOK, array( $this, 'run_from_cron' ), 20 );
	}

	public function run_from_cron(): void {
		$this->run( false );
	}

	/*
	 * ------------------------------------------------------------------
	 * Feed list
	 * ------------------------------------------------------------------
	 */

	/**
	 * @return array<string, array{url: string, name: string, color: string, added: int}> Keyed by feed id; URL decrypted.
	 */
	public function all(): array {
		$out   = array();
		$i     = 0;
		$feeds = (array) $this->settings->get( 'feeds' );
		foreach ( $feeds as $id => $feed ) {
			$url        = Crypto::decrypt( (string) ( $feed['url'] ?? '' ) );
			$out[ $id ] = array(
				'url'   => (string) $url,
				'name'  => (string) ( $feed['name'] ?? '' ),
				'color' => (string) ( $feed['color'] ?? self::COLORS[ $i % count( self::COLORS ) ] ),
				'added' => (int) ( $feed['added'] ?? 0 ),
			);
			++$i;
		}
		return $out;
	}

	public static function calendar_id( string $feed_id ): string {
		return self::PREFIX . $feed_id;
	}

	public static function is_feed( string $calendar_id ): bool {
		return 0 === strpos( $calendar_id, self::PREFIX );
	}

	/**
	 * Add a feed after checking that the link really returns a calendar.
	 *
	 * @return string|WP_Error Feed id.
	 */
	public function add( string $url, string $name ) {
		$url = self::normalize_url( $url );
		if ( '' === $url ) {
			return new WP_Error( 'calmora_cal_feed_url', __( 'This does not look like a calendar link. It should start with https:// or webcal:// — in Google Calendar, Outlook or Apple Calendar look for “iCal”, “ICS” or “Subscribe” / “Publish calendar”.', 'calmora-calendar' ) );
		}
		$feeds = (array) $this->settings->get( 'feeds' );
		if ( count( $feeds ) >= self::MAX_FEEDS ) {
			return new WP_Error( 'calmora_cal_feed_limit', __( 'You have reached the maximum number of calendar links.', 'calmora-calendar' ) );
		}
		foreach ( $this->all() as $feed ) {
			if ( $feed['url'] === $url ) {
				return new WP_Error( 'calmora_cal_feed_dupe', __( 'This calendar link has already been added.', 'calmora-calendar' ) );
			}
		}

		$download = $this->download( $url, array() );
		if ( is_wp_error( $download ) ) {
			return $download;
		}
		if ( 304 === $download['status'] ) {
			return new WP_Error( 'calmora_cal_feed_empty', __( 'The calendar link did not return any content.', 'calmora-calendar' ) );
		}

		$id = strtolower( wp_generate_password( 10, false, false ) );
		if ( '' === trim( $name ) ) {
			$parsed = Ics::parse( $download['body'], wp_timezone(), time(), time() + 1 );
			$name   = '' !== $parsed['name'] ? $parsed['name'] : (string) wp_parse_url( $url, PHP_URL_HOST );
		}
		$feeds[ $id ] = array(
			'url'   => Crypto::encrypt( $url ),
			'name'  => sanitize_text_field( $name ),
			'color' => self::COLORS[ count( $feeds ) % count( self::COLORS ) ],
			'added' => time(),
		);
		$this->settings->set( array( 'feeds' => $feeds ) );

		// Store the events right away from the download we already have.
		$state        = $this->state();
		$state[ $id ] = $this->store_download( $id, $download, $this->entry( array() ) );
		$this->save_state( $state );

		return $id;
	}

	public function recolor( string $id, string $color ): void {
		$feeds = (array) $this->settings->get( 'feeds' );
		$color = (string) sanitize_hex_color( $color );
		if ( isset( $feeds[ $id ] ) && '' !== $color ) {
			$feeds[ $id ]['color'] = $color;
			$this->settings->set( array( 'feeds' => $feeds ) );
		}
	}

	public function rename( string $id, string $name ): void {
		$feeds = (array) $this->settings->get( 'feeds' );
		if ( isset( $feeds[ $id ] ) && '' !== trim( $name ) ) {
			$feeds[ $id ]['name'] = sanitize_text_field( $name );
			$this->settings->set( array( 'feeds' => $feeds ) );
		}
	}

	public function remove( string $id ): void {
		$feeds = (array) $this->settings->get( 'feeds' );
		unset( $feeds[ $id ] );
		$this->settings->set( array( 'feeds' => $feeds ) );
		$state = $this->state();
		unset( $state[ $id ] );
		$this->save_state( $state );
		$this->store->delete_calendar( self::calendar_id( $id ) );
	}

	/**
	 * webcal:// is just https:// for calendar apps. Only public web addresses are accepted.
	 */
	public static function normalize_url( string $url ): string {
		$url = trim( $url );
		if ( 0 === stripos( $url, 'webcals://' ) ) {
			$url = 'https://' . substr( $url, 10 );
		} elseif ( 0 === stripos( $url, 'webcal://' ) ) {
			$url = 'https://' . substr( $url, 9 );
		}
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		// Whether the host is public is checked on every download (wp_safe_remote_get).
		return ( '' !== $url && '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ) ? $url : '';
	}

	/*
	 * ------------------------------------------------------------------
	 * Sync
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param bool          $force_full Ignore "not modified" and re-read every feed.
	 * @param string[]|null $only       Feed ids to sync.
	 * @return array{ran: bool, synced: int, errors: string[], events: int}
	 */
	public function run( bool $force_full = false, ?array $only = null ): array {
		$result = array(
			'ran'    => false,
			'synced' => 0,
			'errors' => array(),
			'events' => 0,
		);
		$feeds  = $this->all();
		if ( array() === $feeds ) {
			return $result;
		}
		if ( ! $this->acquire_lock() ) {
			$result['errors'][] = __( 'Another sync is already running. Try again in a minute.', 'calmora-calendar' );
			return $result;
		}
		$result['ran'] = true;
		$started       = time();
		try {
			$state = array_intersect_key( $this->state(), $feeds );
			// Least recently checked first, so a slow feed cannot starve the others.
			uksort(
				$feeds,
				static function ( $a, $b ) use ( $state ): int {
					return (int) ( $state[ $a ]['checked'] ?? 0 ) <=> (int) ( $state[ $b ]['checked'] ?? 0 );
				}
			);
			foreach ( $feeds as $id => $feed ) {
				if ( null !== $only && ! in_array( $id, $only, true ) ) {
					continue;
				}
				// Stay well inside PHP's time limit; the rest waits for the next run.
				if ( time() - $started > self::TIME_BUDGET ) {
					break;
				}
				$entry        = $this->sync_feed( (string) $id, $feed, $this->entry( $state[ $id ] ?? array() ), $force_full );
				$state[ $id ] = $entry;
				$this->save_state( $state ); // After every feed: progress survives a timeout.
				if ( '' === $entry['error'] ) {
					++$result['synced'];
				} else {
					$result['errors'][] = $feed['name'] . ': ' . $entry['error'];
				}
				$result['events'] += (int) $entry['count'];
			}
			$this->save_state( $state );
		} finally {
			$this->release_lock();
		}

		/** This action is documented in includes/class-sync.php */
		do_action( 'calmora_calendar_after_feeds_sync', $result );
		return $result;
	}

	private function entry( array $entry ): array {
		return array_merge(
			array(
				'checked'       => 0,
				'full'          => 0,
				'count'         => 0,
				'error'         => '',
				'error_at'      => 0,
				'error_since'   => 0,
				'etag'          => '',
				'last_modified' => '',
				'hash'          => '',
				'truncated'     => false,
			),
			$entry
		);
	}

	private function sync_feed( string $id, array $feed, array $entry, bool $force_full ): array {
		$fresh   = ! $force_full && (int) $entry['full'] > 0 && time() - (int) $entry['full'] < self::FULL_EVERY && '' === $entry['error'];
		$headers = array();
		if ( $fresh ) {
			if ( '' !== $entry['etag'] ) {
				$headers['If-None-Match'] = $entry['etag'];
			}
			if ( '' !== $entry['last_modified'] ) {
				$headers['If-Modified-Since'] = $entry['last_modified'];
			}
		}

		$download = $this->download( $feed['url'], $headers );
		if ( is_wp_error( $download ) ) {
			return $this->fail( $entry, $download->get_error_message() );
		}
		$entry['checked'] = time();
		if ( 304 === $download['status'] ) {
			return $this->ok( $entry );
		}
		if ( $fresh && md5( $download['body'] ) === $entry['hash'] ) {
			// Same content as last time and the window has not moved enough to matter.
			return $this->ok( $entry );
		}
		return $this->store_download( $id, $download, $entry );
	}

	/**
	 * Parse a downloaded feed into the event table.
	 */
	private function store_download( string $id, array $download, array $entry ): array {
		[ $from, $to ] = Sync::window();
		$calendar_id   = self::calendar_id( $id );
		$parsed        = Ics::parse( $download['body'], wp_timezone(), $from, $to );
		$run_id        = (int) ( microtime( true ) * 1000 );
		$rows          = array();
		foreach ( $parsed['events'] as $occ ) {
			$rows[] = self::row( $occ, $calendar_id, $run_id );
		}
		if ( ! $this->store->upsert( $rows ) ) {
			return $this->fail( $entry, __( 'Could not save events to the database.', 'calmora-calendar' ) );
		}
		$this->store->delete_stale( $calendar_id, $run_id );

		$entry['checked']       = time();
		$entry['full']          = time();
		$entry['count']         = count( $rows );
		$entry['hash']          = md5( $download['body'] );
		$entry['etag']          = $download['etag'];
		$entry['last_modified'] = $download['last_modified'];
		$entry['truncated']     = $parsed['truncated'];
		return $this->ok( $entry );
	}

	/**
	 * One occurrence from Ics::parse() as an event-table row (same shape as Google rows).
	 */
	public static function row( array $occ, string $calendar_id, int $run_id ): array {
		$url = (string) $occ['url'];
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = '';
		}
		return array(
			'uid'          => sha1( $calendar_id . '|' . $occ['id'] ),
			'cal_hash'     => Event_Store::cal_hash( $calendar_id ),
			'calendar_id'  => $calendar_id,
			'event_id'     => substr( (string) $occ['id'], 0, 255 ),
			'recurring_id' => substr( (string) $occ['recurring_id'], 0, 255 ),
			'status'       => (string) $occ['status'],
			'visibility'   => (string) $occ['visibility'],
			'transparency' => (string) $occ['transparency'],
			'all_day'      => (int) $occ['all_day'],
			'start_ts'     => (int) $occ['start_ts'],
			'end_ts'       => (int) $occ['end_ts'],
			'start_date'   => (string) $occ['start_date'],
			'end_date'     => (string) $occ['end_date'],
			'time_zone'    => substr( (string) $occ['time_zone'], 0, 64 ),
			'summary'      => (string) $occ['summary'],
			'description'  => (string) $occ['description'],
			'location'     => (string) $occ['location'],
			'html_link'    => $url,
			'color_id'     => '',
			'updated_ts'   => (int) $occ['updated_ts'],
			'run_id'       => $run_id,
		);
	}

	/**
	 * @return array{status: int, body: string, etag: string, last_modified: string}|WP_Error
	 */
	private function download( string $url, array $headers ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 5,
				'limit_response_size' => self::MAX_BYTES,
				'headers'             => $headers + array( 'Accept' => 'text/calendar, text/plain;q=0.9, */*;q=0.5' ),
				'user-agent'          => 'CalmoraCalendar/' . CALMORA_CAL_VERSION . '; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			if ( false !== stripos( $message, 'valid URL' ) ) {
				$message = __( 'This address cannot be used: it must be a public web address (not a local or private network address).', 'calmora-calendar' );
			} elseif ( false !== stripos( $message, 'timed out' ) ) {
				$message = __( 'The calendar server did not answer in time. It will be tried again automatically.', 'calmora-calendar' );
			} else {
				/* translators: %s: technical error message. */
				$message = sprintf( __( 'Could not download the calendar (%s). It will be tried again automatically.', 'calmora-calendar' ), $message );
			}
			return new WP_Error( 'calmora_cal_feed_http', $message );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 304 === $status ) {
			return array(
				'status'        => 304,
				'body'          => '',
				'etag'          => '',
				'last_modified' => '',
			);
		}
		if ( 401 === $status || 403 === $status ) {
			return new WP_Error( 'calmora_cal_feed_denied', __( 'The calendar server refused access. If this is a private (secret) link, it may have been reset — copy the current link from your calendar app and add it again.', 'calmora-calendar' ) );
		}
		if ( 404 === $status || 410 === $status ) {
			return new WP_Error( 'calmora_cal_feed_gone', __( 'The calendar was not found at this link. It may have been deleted, unpublished, or the link changed.', 'calmora-calendar' ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			/* translators: %d: HTTP status code. */
			return new WP_Error( 'calmora_cal_feed_status', sprintf( __( 'The calendar server answered with an error (HTTP %d). It will be tried again automatically.', 'calmora-calendar' ), $status ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( ! Ics::looks_like_calendar( $body ) ) {
			return new WP_Error( 'calmora_cal_feed_format', __( 'This link opens a web page, not a calendar file. Use the link labelled “iCal”, “ICS” or “Subscribe”, not the address of the calendar’s web page.', 'calmora-calendar' ) );
		}
		return array(
			'status'        => $status,
			'body'          => $body,
			'etag'          => (string) wp_remote_retrieve_header( $response, 'etag' ),
			'last_modified' => (string) wp_remote_retrieve_header( $response, 'last-modified' ),
		);
	}

	private function ok( array $entry ): array {
		$entry['error']       = '';
		$entry['error_at']    = 0;
		$entry['error_since'] = 0;
		return $entry;
	}

	private function fail( array $entry, string $message ): array {
		$entry['error']       = $message;
		$entry['error_at']    = time();
		$entry['error_since'] = (int) $entry['error_since'] > 0 ? (int) $entry['error_since'] : time();
		return $entry;
	}

	/*
	 * ------------------------------------------------------------------
	 * State & lock
	 * ------------------------------------------------------------------
	 */

	public function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	private function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	public static function uninstall(): void {
		delete_option( self::STATE_OPTION );
		delete_option( self::LOCK_OPTION );
	}

	private function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK_OPTION, 0 ) > self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
			return add_option( self::LOCK_OPTION, time(), '', false );
		}
		return false;
	}

	private function release_lock(): void {
		delete_option( self::LOCK_OPTION );
	}
}
