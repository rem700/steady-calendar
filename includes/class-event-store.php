<?php
/**
 * Local copy of events from the selected Google calendars.
 *
 * The site reads events from this table only, so page loads never wait for
 * Google and a temporary Google outage never empties the calendar on the site.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

defined( 'ABSPATH' ) || exit;

final class Event_Store {

	public const DB_VERSION = '1';
	private const DB_OPTION = 'calmora_calendar_db_version';
	private const BATCH     = 100;

	/** Columns written on every upsert, in order. */
	private const COLUMNS = array(
		'uid'          => '%s',
		'cal_hash'     => '%s',
		'calendar_id'  => '%s',
		'event_id'     => '%s',
		'recurring_id' => '%s',
		'status'       => '%s',
		'visibility'   => '%s',
		'transparency' => '%s',
		'all_day'      => '%d',
		'start_ts'     => '%d',
		'end_ts'       => '%d',
		'start_date'   => '%s',
		'end_date'     => '%s',
		'time_zone'    => '%s',
		'summary'      => '%s',
		'description'  => '%s',
		'location'     => '%s',
		'html_link'    => '%s',
		'color_id'     => '%s',
		'updated_ts'   => '%d',
		'run_id'       => '%d',
	);

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'calmora_cal_events';
	}

	/**
	 * Create or upgrade the table. Cheap to call: does nothing when already current.
	 * Runs on every load (not only on activation) because uploading a new zip over
	 * an active plugin does not fire the activation hook.
	 */
	public static function maybe_install(): void {
		if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		// dbDelta is picky: two spaces after PRIMARY KEY, one column per line.
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid char(40) NOT NULL,
  cal_hash char(32) NOT NULL,
  calendar_id varchar(255) NOT NULL,
  event_id varchar(255) NOT NULL,
  recurring_id varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'confirmed',
  visibility varchar(20) NOT NULL DEFAULT 'default',
  transparency varchar(20) NOT NULL DEFAULT 'opaque',
  all_day tinyint(1) NOT NULL DEFAULT 0,
  start_ts bigint(20) NOT NULL,
  end_ts bigint(20) NOT NULL,
  start_date varchar(10) NOT NULL DEFAULT '',
  end_date varchar(10) NOT NULL DEFAULT '',
  time_zone varchar(64) NOT NULL DEFAULT '',
  summary text NOT NULL,
  description longtext NOT NULL,
  location text NOT NULL,
  html_link text NOT NULL,
  color_id varchar(10) NOT NULL DEFAULT '',
  updated_ts bigint(20) NOT NULL DEFAULT 0,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY uid (uid),
  KEY cal_start (cal_hash,start_ts),
  KEY end_ts (end_ts)
) {$charset};"
		);

		update_option( self::DB_OPTION, self::DB_VERSION, true );
	}

	public static function uninstall(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( self::DB_OPTION );
	}

	/**
	 * Changes whenever stored events change; used as a cache key for the public endpoint.
	 */
	public static function data_version(): int {
		return (int) get_option( 'calmora_calendar_data_version', 0 );
	}

	private static function touch(): void {
		update_option( 'calmora_calendar_data_version', time() . wp_rand( 100, 999 ), true );
	}

	/**
	 * Short, non-reversible public key for a calendar. Calendar ids are often e-mail
	 * addresses, so they never appear in page source; blocks and shortcodes use this key.
	 */
	public static function public_key( string $calendar_id ): string {
		return substr( self::cal_hash( $calendar_id ), 0, 12 );
	}

	public static function cal_hash( string $calendar_id ): string {
		return md5( $calendar_id );
	}

	/**
	 * Turn a Google event resource into a table row. Returns null for items we cannot place in time.
	 *
	 * @param array  $item         Event resource from events.list.
	 * @param string $calendar_id  Calendar the event belongs to.
	 * @param string $calendar_tz  Calendar's own time zone, used for all-day events.
	 * @param int    $run_id       Marker for this sync run (see delete_stale()).
	 */
	public static function row_from_google( array $item, string $calendar_id, string $calendar_tz, int $run_id ): ?array {
		$event_id = (string) ( $item['id'] ?? '' );
		$start    = $item['start'] ?? array();
		$end      = $item['end'] ?? array();
		if ( '' === $event_id || ! is_array( $start ) || ! is_array( $end ) ) {
			return null;
		}

		$tz_name = (string) ( $start['timeZone'] ?? '' );
		if ( '' === $tz_name ) {
			$tz_name = $calendar_tz;
		}
		$tz = self::zone( $tz_name );

		try {
			if ( isset( $start['date'] ) ) {
				$all_day    = 1;
				$start_date = (string) $start['date'];
				// Google's end date for all-day events is exclusive; keep it that way.
				$end_date = (string) ( $end['date'] ?? $start_date );
				$start_ts = ( new DateTimeImmutable( $start_date . ' 00:00:00', $tz ) )->getTimestamp();
				$end_ts   = ( new DateTimeImmutable( $end_date . ' 00:00:00', $tz ) )->getTimestamp();
			} elseif ( isset( $start['dateTime'] ) ) {
				$all_day    = 0;
				$start_date = '';
				$end_date   = '';
				$start_ts   = ( new DateTimeImmutable( (string) $start['dateTime'] ) )->getTimestamp();
				$end_ts     = isset( $end['dateTime'] ) ? ( new DateTimeImmutable( (string) $end['dateTime'] ) )->getTimestamp() : $start_ts;
			} else {
				return null;
			}
			$updated_ts = isset( $item['updated'] ) ? ( new DateTimeImmutable( (string) $item['updated'] ) )->getTimestamp() : 0;
		} catch ( Exception $e ) {
			return null;
		}

		return array(
			'uid'          => sha1( $calendar_id . '|' . $event_id ),
			'cal_hash'     => self::cal_hash( $calendar_id ),
			'calendar_id'  => $calendar_id,
			'event_id'     => $event_id,
			'recurring_id' => (string) ( $item['recurringEventId'] ?? '' ),
			'status'       => (string) ( $item['status'] ?? 'confirmed' ),
			'visibility'   => (string) ( $item['visibility'] ?? 'default' ),
			'transparency' => (string) ( $item['transparency'] ?? 'opaque' ),
			'all_day'      => $all_day,
			'start_ts'     => $start_ts,
			'end_ts'       => max( $start_ts, $end_ts ),
			'start_date'   => $start_date,
			'end_date'     => $end_date,
			'time_zone'    => substr( $tz_name, 0, 64 ),
			'summary'      => (string) ( $item['summary'] ?? '' ),
			'description'  => (string) ( $item['description'] ?? '' ),
			'location'     => (string) ( $item['location'] ?? '' ),
			'html_link'    => (string) ( $item['htmlLink'] ?? '' ),
			'color_id'     => substr( (string) ( $item['colorId'] ?? '' ), 0, 10 ),
			'updated_ts'   => $updated_ts,
			'run_id'       => $run_id,
		);
	}

	/**
	 * Insert or update rows in batches.
	 *
	 * @param array[] $rows Rows from row_from_google().
	 */
	public function upsert( array $rows ): bool {
		global $wpdb;
		$table   = self::table();
		$columns = array_keys( self::COLUMNS );
		$formats = '(' . implode( ',', array_values( self::COLUMNS ) ) . ')';
		$updates = array();
		foreach ( $columns as $column ) {
			if ( 'uid' !== $column ) {
				$updates[] = "{$column}=VALUES({$column})";
			}
		}

		foreach ( array_chunk( $rows, self::BATCH ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $row ) {
				$placeholders[] = $formats;
				foreach ( $columns as $column ) {
					$values[] = $row[ $column ];
				}
			}

			// Column names come from the COLUMNS constant, never from input.
			$sql = 'INSERT INTO %i (' . implode( ',', $columns ) . ') VALUES ' . implode( ',', $placeholders )
				. ' ON DUPLICATE KEY UPDATE ' . implode( ',', $updates );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built above.
			if ( false === $wpdb->query( $wpdb->prepare( $sql, array_merge( array( $table ), $values ) ) ) ) {
				return false;
			}
		}
		self::touch();
		return true;
	}

	/**
	 * After a complete window fetch: remove this calendar's rows that the fetch did not touch
	 * (deleted or cancelled in Google, or moved out of the window).
	 */
	public function delete_stale( string $calendar_id, int $run_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = (int) $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE cal_hash = %s AND run_id <> %d', self::table(), self::cal_hash( $calendar_id ), $run_id )
		);
		self::touch();
		return $deleted;
	}

	public function delete_calendar( string $calendar_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = (int) $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE cal_hash = %s', self::table(), self::cal_hash( $calendar_id ) )
		);
		self::touch();
		return $deleted;
	}

	/**
	 * @param string[] $keep Calendar ids whose events stay; everything else is removed.
	 */
	public function delete_calendars_except( array $keep ): int {
		global $wpdb;
		$table = self::table();
		self::touch();
		if ( array() === $keep ) {
			return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$hashes       = array_map( array( self::class, 'cal_hash' ), $keep );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- only %s placeholders are interpolated.
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE cal_hash NOT IN ({$placeholders})", array_merge( array( $table ), $hashes ) ) );
	}

	/**
	 * Distinct event titles of a calendar, earliest first (for the rename list in the admin).
	 *
	 * @return string[]
	 */
	public function titles_for( string $calendar_id, int $limit = 60 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT summary FROM %i WHERE cal_hash = %s AND summary <> '' AND visibility NOT IN ('private','confidential') GROUP BY summary ORDER BY MIN(start_ts) ASC LIMIT %d",
				self::table(),
				self::cal_hash( $calendar_id ),
				$limit
			)
		);
		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	public function count_for( string $calendar_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE cal_hash = %s', self::table(), self::cal_hash( $calendar_id ) )
		);
	}

	/**
	 * Events that have not ended yet, soonest first.
	 *
	 * @param string[] $calendar_ids
	 * @return array[]
	 */
	public function upcoming( array $calendar_ids, int $limit = 10, ?int $now = null ): array {
		if ( array() === $calendar_ids ) {
			return array();
		}
		global $wpdb;
		$now          = $now ?? time();
		$hashes       = array_map( array( self::class, 'cal_hash' ), $calendar_ids );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$args         = array_merge( array( self::table() ), $hashes, array( $now, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- only %s placeholders are interpolated.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				"SELECT * FROM %i WHERE cal_hash IN ({$placeholders}) AND end_ts > %d AND status <> 'cancelled' ORDER BY start_ts ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				$args
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Events overlapping [from, to), for the public calendar.
	 *
	 * @param string[] $calendar_ids
	 * @return array[]
	 */
	public function in_range( array $calendar_ids, int $from, int $to, int $limit = 2000 ): array {
		if ( array() === $calendar_ids ) {
			return array();
		}
		global $wpdb;
		$hashes       = array_map( array( self::class, 'cal_hash' ), $calendar_ids );
		$placeholders = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$args         = array_merge( array( self::table() ), $hashes, array( $from, $to, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- only %s placeholders are interpolated.
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				"SELECT * FROM %i WHERE cal_hash IN ({$placeholders}) AND end_ts > %d AND start_ts < %d AND status <> 'cancelled' ORDER BY start_ts ASC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				$args
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	private static function zone( string $name ): DateTimeZone {
		if ( '' !== $name ) {
			try {
				return new DateTimeZone( $name );
			} catch ( Exception $e ) {
				// Fall through to the site zone.
			}
		}
		return wp_timezone();
	}
}
