<?php
/**
 * Keeps the local event table in step with Google.
 *
 * Per calendar, each run:
 *  1. Asks Google "what changed since last time?" with a sync token. This is one small
 *     request that usually returns nothing, so it is cheap to do often.
 *  2. Only if something changed (or the local copy is older than FULL_EVERY, or this is
 *     the first run) re-reads the display window with recurring events expanded, upserts
 *     every event, and removes local events Google no longer returns.
 *
 * A failure in step 2 never deletes anything: stale rows are removed only after a complete,
 * successful read, so the site keeps showing the last good data during Google outages.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Sync {

	public const CRON_HOOK     = 'calmora_cal_sync';
	public const CRON_SCHEDULE = 'calmora_cal_quarter_hour';
	private const STATE_OPTION = 'calmora_calendar_sync';
	private const LOCK_OPTION  = 'calmora_calendar_sync_lock';
	private const LOCK_TTL     = 10 * MINUTE_IN_SECONDS;
	private const FULL_EVERY   = 6 * HOUR_IN_SECONDS;
	private const MAX_EVENTS   = 5000; // Per calendar per window; protects memory on huge calendars.

	private Settings $settings;
	private Google_Client $google;
	private Event_Store $store;

	public function __construct( Settings $settings, Google_Client $google, Event_Store $store ) {
		$this->settings = $settings;
		$this->google   = $google;
		$this->store    = $store;
	}

	public function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::CRON_HOOK, array( $this, 'run_from_cron' ) );

		// Also (re)schedule on load: updating by zip upload does not fire the activation hook.
		// Done on init because scheduling reads the translated schedule label.
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	public function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * @param array $schedules
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (Calmora Calendar)', 'calmora-calendar' ),
		);
		return $schedules;
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public function run_from_cron(): void {
		$this->run( false );
	}

	/**
	 * Display window: what part of each calendar is copied locally.
	 *
	 * @return array{0:int,1:int} [from, to] as Unix timestamps.
	 */
	public static function window( ?int $now = null ): array {
		$now    = $now ?? time();
		$window = array(
			'past_days'   => 31,
			'future_days' => 366,
		);
		/**
		 * Filter how many days back and ahead are synced.
		 *
		 * @param array $window { past_days: int, future_days: int }
		 */
		$window = (array) apply_filters( 'calmora_calendar_sync_window', $window );

		$from = $now - max( 0, (int) $window['past_days'] ) * DAY_IN_SECONDS;
		$to   = $now + max( 1, (int) $window['future_days'] ) * DAY_IN_SECONDS;
		// Round to whole days so the window does not shift on every run.
		return array( $from - ( $from % DAY_IN_SECONDS ), $to - ( $to % DAY_IN_SECONDS ) + DAY_IN_SECONDS );
	}

	/**
	 * Sync all selected calendars.
	 *
	 * @param bool          $force_full Re-read every calendar even if Google reports no changes ("Sync now").
	 * @param string[]|null $only       Limit the run to these calendars (push notification for one calendar).
	 * @return array{ran: bool, synced: int, errors: string[], events: int}
	 */
	public function run( bool $force_full = false, ?array $only = null ): array {
		$result = array(
			'ran'    => false,
			'synced' => 0,
			'errors' => array(),
			'events' => 0,
		);

		$selected = array_values( (array) $this->settings->get( 'selected' ) );
		if ( ! $this->settings->is_connected() || array() === $selected ) {
			return $result;
		}
		if ( ! $this->acquire_lock() ) {
			$result['errors'][] = __( 'Another sync is already running. Try again in a minute.', 'calmora-calendar' );
			return $result;
		}

		$targets = null === $only ? $selected : array_values( array_intersect( $selected, $only ) );

		$result['ran'] = true;
		try {
			$state     = $this->state();
			$calendars = (array) $this->settings->get( 'calendars' );

			foreach ( $targets as $calendar_id ) {
				$calendar_id = (string) $calendar_id;
				$tz          = (string) ( $calendars[ $calendar_id ]['time_zone'] ?? '' );
				$entry       = $state['calendars'][ $calendar_id ] ?? array();

				$entry = $this->sync_calendar( $calendar_id, $tz, $entry, $force_full );

				$state['calendars'][ $calendar_id ] = $entry;
				if ( '' === $entry['error'] ) {
					++$result['synced'];
				} else {
					$name               = (string) ( $calendars[ $calendar_id ]['summary'] ?? $calendar_id );
					$result['errors'][] = $name . ': ' . $entry['error'];
				}
				$result['events'] += (int) $entry['count'];

				// Without a connection there is no point trying the remaining calendars.
				if ( ! $this->settings->is_connected() ) {
					break;
				}
			}

			// Forget state for calendars that are no longer selected.
			$state['calendars'] = array_intersect_key( $state['calendars'], array_flip( $selected ) );
			$state['last_run']  = time();
			if ( array() === $result['errors'] ) {
				$state['last_ok'] = time();
			}
			$this->save_state( $state );
		} finally {
			$this->release_lock();
		}

		/**
		 * Fires after a sync run, e.g. so push channels can be renewed by the same cron tick.
		 *
		 * @param array $result Result of the run.
		 */
		do_action( 'calmora_calendar_after_sync', $result );

		return $result;
	}

	/**
	 * @return array Updated state entry for the calendar.
	 */
	private function sync_calendar( string $calendar_id, string $tz, array $entry, bool $force_full ): array {
		$entry = array_merge(
			array(
				'token'    => '',
				'checked'  => 0,
				'full'     => 0,
				'count'    => 0,
				'error'    => '',
				'error_at' => 0,
			),
			$entry
		);

		$need_full = $force_full || '' === $entry['token'] || 0 === (int) $entry['full'] || time() - (int) $entry['full'] > self::FULL_EVERY;

		// Step 1: cheap change check (also refreshes the sync token).
		if ( '' !== $entry['token'] ) {
			$changes = $this->changes_since( $calendar_id, (string) $entry['token'] );
			if ( is_wp_error( $changes ) && 410 === $this->status_of( $changes ) ) {
				// Token expired (Google does this occasionally): start over.
				$entry['token'] = '';
				$need_full      = true;
			} elseif ( is_wp_error( $changes ) ) {
				return $this->fail( $entry, $changes );
			} else {
				$entry['token'] = $changes['token'];
				$need_full      = $need_full || $changes['changed'];
			}
		}

		if ( '' === $entry['token'] ) {
			$token = $this->initial_token( $calendar_id );
			if ( is_wp_error( $token ) ) {
				return $this->fail( $entry, $token );
			}
			$entry['token'] = $token;
		}

		$entry['checked'] = time();

		// Step 2: re-read the window only when needed.
		if ( $need_full ) {
			$count = $this->refresh_window( $calendar_id, $tz );
			if ( is_wp_error( $count ) ) {
				return $this->fail( $entry, $count );
			}
			$entry['full']  = time();
			$entry['count'] = $count;
		}

		$entry['error']       = '';
		$entry['error_at']    = 0;
		$entry['error_since'] = 0;
		return $entry;
	}

	/**
	 * Ask Google whether anything changed since the token was issued.
	 *
	 * @return array{changed: bool, token: string}|WP_Error
	 */
	private function changes_since( string $calendar_id, string $token ) {
		$changed = false;
		$query   = array(
			'syncToken'  => $token,
			'maxResults' => 2500,
			'fields'     => 'nextPageToken,nextSyncToken,items(id)',
		);

		do {
			$body = $this->google->api_get( $this->events_path( $calendar_id ), $query );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			if ( ! empty( $body['items'] ) ) {
				$changed = true;
			}
			$next  = (string) ( $body['nextPageToken'] ?? '' );
			$query = array(
				'pageToken'  => $next,
				'maxResults' => 2500,
				'fields'     => 'nextPageToken,nextSyncToken,items(id)',
			);
		} while ( '' !== $next );

		$new_token = (string) ( $body['nextSyncToken'] ?? '' );
		if ( '' === $new_token ) {
			return new WP_Error( 'calmora_cal_no_sync_token', __( 'Google did not return a sync token.', 'calmora-calendar' ) );
		}

		return array(
			'changed' => $changed,
			'token'   => $new_token,
		);
	}

	/**
	 * Page through the calendar without expanding anything just to obtain a sync token.
	 *
	 * @return string|WP_Error
	 */
	private function initial_token( string $calendar_id ) {
		$query = array(
			'maxResults' => 2500,
			'fields'     => 'nextPageToken,nextSyncToken',
		);

		do {
			$body = $this->google->api_get( $this->events_path( $calendar_id ), $query );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$next  = (string) ( $body['nextPageToken'] ?? '' );
			$query = array(
				'pageToken'  => $next,
				'maxResults' => 2500,
				'fields'     => 'nextPageToken,nextSyncToken',
			);
		} while ( '' !== $next );

		$token = (string) ( $body['nextSyncToken'] ?? '' );
		if ( '' === $token ) {
			return new WP_Error( 'calmora_cal_no_sync_token', __( 'Google did not return a sync token.', 'calmora-calendar' ) );
		}
		return $token;
	}

	/**
	 * Read every event in the display window (recurring events expanded) and store it.
	 *
	 * @return int|WP_Error Number of events stored.
	 */
	private function refresh_window( string $calendar_id, string $tz ) {
		[ $from, $to ] = self::window();
		$run_id        = (int) ( microtime( true ) * 1000 );
		$query         = array(
			'singleEvents' => 'true',
			'orderBy'      => 'startTime',
			'showDeleted'  => 'false',
			'timeMin'      => gmdate( 'Y-m-d\TH:i:s\Z', $from ),
			'timeMax'      => gmdate( 'Y-m-d\TH:i:s\Z', $to ),
			'maxResults'   => 2500,
			'fields'       => 'nextPageToken,timeZone,items(id,status,summary,description,location,start,end,htmlLink,colorId,visibility,transparency,recurringEventId,updated)',
		);
		$rows          = array();

		do {
			$body = $this->google->api_get( $this->events_path( $calendar_id ), $query );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			if ( '' === $tz && ! empty( $body['timeZone'] ) ) {
				$tz = (string) $body['timeZone'];
			}
			foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
				if ( ! is_array( $item ) || 'cancelled' === ( $item['status'] ?? '' ) ) {
					continue;
				}
				$row = Event_Store::row_from_google( $item, $calendar_id, $tz, $run_id );
				if ( null !== $row ) {
					$rows[] = $row;
				}
			}
			if ( count( $rows ) > self::MAX_EVENTS ) {
				$rows = array_slice( $rows, 0, self::MAX_EVENTS );
				break;
			}
			$next             = (string) ( $body['nextPageToken'] ?? '' );
			$query['pageToken'] = $next;
		} while ( '' !== $next );

		if ( ! $this->store->upsert( $rows ) ) {
			return new WP_Error( 'calmora_cal_db', __( 'Could not save events to the database.', 'calmora-calendar' ) );
		}
		// Only after a complete read: drop what Google no longer has.
		$this->store->delete_stale( $calendar_id, $run_id );

		// A full successful round trip proves the connection is healthy.
		if ( '' !== (string) $this->settings->get( 'last_error' ) && ! $this->settings->get( 'needs_reconnect' ) ) {
			$this->settings->clear_error();
		}

		return count( $rows );
	}

	private function fail( array $entry, WP_Error $error ): array {
		$status = $this->status_of( $error );
		if ( 404 === $status ) {
			$entry['error'] = __( 'Google says this calendar no longer exists or is no longer shared with this account. Click “Refresh calendar list”.', 'calmora-calendar' );
		} else {
			$entry['error'] = $error->get_error_message();
		}
		$entry['error_at']    = time();
		$entry['error_since'] = (int) ( $entry['error_since'] ?? 0 ) > 0 ? (int) $entry['error_since'] : time();
		return $entry;
	}

	private function status_of( WP_Error $error ): int {
		$data = $error->get_error_data();
		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}

	private function events_path( string $calendar_id ): string {
		return '/calendars/' . rawurlencode( $calendar_id ) . '/events';
	}

	/*
	 * ------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------
	 */

	public function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array_merge(
			array(
				'calendars' => array(),
				'last_run'  => 0,
				'last_ok'   => 0,
			),
			$state
		);
	}

	private function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Drop sync state and cached events for calendars that are not in $keep.
	 *
	 * @param string[] $keep
	 */
	public function forget_except( array $keep ): void {
		$state              = $this->state();
		$state['calendars'] = array_intersect_key( $state['calendars'], array_flip( $keep ) );
		$this->save_state( $state );
		// Calendar links (.ics feeds) are managed separately and always stay.
		foreach ( array_keys( (array) $this->settings->get( 'feeds' ) ) as $feed_id ) {
			$keep[] = Feeds::calendar_id( (string) $feed_id );
		}
		$this->store->delete_calendars_except( $keep );
	}

	public static function uninstall(): void {
		delete_option( self::STATE_OPTION );
		delete_option( self::LOCK_OPTION );
		self::unschedule();
	}

	/*
	 * ------------------------------------------------------------------
	 * Lock: add_option() is atomic (unique option_name), so two overlapping
	 * cron runs cannot both get it. A crashed run's lock expires after LOCK_TTL.
	 * ------------------------------------------------------------------
	 */

	private function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK_OPTION, 0 );
		if ( time() - $since > self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
			return add_option( self::LOCK_OPTION, time(), '', false );
		}
		return false;
	}

	private function release_lock(): void {
		delete_option( self::LOCK_OPTION );
	}
}
