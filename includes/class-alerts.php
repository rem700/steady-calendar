<?php
/**
 * E-mail alerts: tell the site owner when the calendar on the site stops updating,
 * instead of letting it go stale silently (the most common complaint about other
 * calendar plugins).
 *
 * One e-mail when a problem starts (after a grace period for short hiccups), one when
 * a new kind of problem appears, and one when everything works again. Never a stream.
 *
 * Problems watched:
 *  - the Google connection is lost (access revoked, password changed, keys rotated…);
 *  - a calendar or calendar link has failed to update for over an hour;
 *  - automatic checks have stopped running altogether (WP-Cron disabled or broken).
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

defined( 'ABSPATH' ) || exit;

final class Alerts {

	private const STATE_OPTION = 'calmora_calendar_alert_state';
	private const CHECK_FLAG   = 'calmora_cal_alert_check';
	private const GRACE        = HOUR_IN_SECONDS;
	private const STALE        = 6 * HOUR_IN_SECONDS;

	private Settings $settings;
	private Sync $sync;
	private Feeds $feeds;

	public function __construct( Settings $settings, Sync $sync, Feeds $feeds ) {
		$this->settings = $settings;
		$this->sync     = $sync;
		$this->feeds    = $feeds;
	}

	public function register(): void {
		add_action( 'calmora_calendar_after_sync', array( $this, 'evaluate' ) );
		add_action( 'calmora_calendar_after_feeds_sync', array( $this, 'evaluate' ) );
		// Also checked now and then on ordinary page views: if scheduled tasks have
		// stopped, the hooks above never fire, and that is exactly what must be reported.
		add_action( 'shutdown', array( $this, 'maybe_evaluate' ) );
	}

	public function options(): array {
		$stored = (array) $this->settings->get( 'alerts' );
		return array(
			'enabled' => array_key_exists( 'enabled', $stored ) ? (bool) $stored['enabled'] : true,
			'email'   => (string) ( $stored['email'] ?? '' ),
		);
	}

	public function recipient(): string {
		$email = $this->options()['email'];
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	public function maybe_evaluate(): void {
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		// Atomic: two simultaneous page views must not both check (and both send).
		$last = (int) get_option( self::CHECK_FLAG, 0 );
		if ( time() - $last < 30 * MINUTE_IN_SECONDS ) {
			return;
		}
		if ( 0 === $last ? ! add_option( self::CHECK_FLAG, time(), '', false ) : ! $this->swap_flag( $last ) ) {
			return;
		}
		$this->evaluate();
	}

	private function swap_flag( int $last ): bool {
		global $wpdb;
		// Compare-and-set so only one request wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$won = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) time(), self::CHECK_FLAG, (string) $last ) );
		wp_cache_delete( self::CHECK_FLAG, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $won > 0;
	}

	/**
	 * Compare current problems with what was already reported and send what is new.
	 */
	public function evaluate(): void {
		$state = $this->state();

		// "Checks stopped" is only believed when it persists: right after a quiet night the
		// first visit triggers the overdue check a moment later, which is not a problem.
		$stale = $this->checks_overdue();
		if ( $stale > 0 && 0 === (int) $state['stale_seen'] ) {
			$state['stale_seen'] = time();
		} elseif ( 0 === $stale ) {
			$state['stale_seen'] = 0;
		}
		$problems = $this->problems( (int) $state['stale_seen'] );

		if ( array() !== $problems ) {
			$current  = array_keys( $problems );
			$notified = array_values( array_intersect( $state['notified'], $current ) ); // Forget solved ones.
			$new      = array_diff( $current, $notified );
			if ( array() !== $new && $this->options()['enabled'] && $this->send_problem_mail( $problems ) ) {
				$state['sent'] = time();
				$notified      = $current; // Only what was actually reported counts as reported.
			}
			if ( ! $state['open'] ) {
				$state['since'] = time();
			}
			$state['open']     = true;
			$state['notified'] = $notified;
		} elseif ( $state['open'] ) {
			if ( $this->options()['enabled'] && array() !== $state['notified'] ) {
				$this->send_resolved_mail();
			}
			$stale_seen          = $state['stale_seen'];
			$state               = $this->empty_state();
			$state['stale_seen'] = $stale_seen;
		}
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Seconds since the last automatic check when that is longer than allowed, else 0.
	 */
	private function checks_overdue(): int {
		$last = $this->last_check();
		if ( $last <= 0 || ! $this->has_sources() ) {
			return 0;
		}
		$age = time() - $last;
		return $age > self::STALE ? $age : 0;
	}

	private function has_sources(): bool {
		$s = $this->settings;
		return ( '' !== (string) $s->get( 'refresh_token' ) && ! $s->get( 'needs_reconnect' ) && array() !== (array) $s->get( 'selected' ) ) || array() !== (array) $s->get( 'feeds' );
	}

	private function last_check(): int {
		$last = '' !== (string) $this->settings->get( 'refresh_token' ) ? (int) $this->sync->state()['last_run'] : 0;
		foreach ( $this->feeds->state() as $entry ) {
			$last = max( $last, (int) ( $entry['checked'] ?? 0 ), (int) ( $entry['error_at'] ?? 0 ) );
		}
		return $last;
	}

	/**
	 * Current problems that deserve an e-mail, keyed so a repeat is not re-sent.
	 *
	 * @return array<string, string>
	 */
	public function problems( ?int $stale_seen = null ): array {
		$out      = array();
		$now      = time();
		$s        = $this->settings;
		$linked   = '' !== (string) $s->get( 'refresh_token' );
		$selected = array_map( 'strval', (array) $s->get( 'selected' ) );

		if ( $linked && $s->secrets_unreadable() ) {
			$out['google'] = Google_Client::unreadable_message();
		} elseif ( $linked && $s->get( 'needs_reconnect' ) ) {
			/* translators: %s: reason from Google, e.g. "access was revoked". */
			$out['google'] = sprintf( __( 'The connection to Google was lost: %s Open the plugin page and click “Reconnect Google account”.', 'calmora-calendar' ), (string) $s->get( 'last_error' ) );
		}

		if ( $linked && ! isset( $out['google'] ) ) {
			$sync = $this->sync->state();
			foreach ( $selected as $id ) {
				$entry = $sync['calendars'][ $id ] ?? array();
				$since = (int) ( $entry['error_since'] ?? 0 );
				if ( ! empty( $entry['error'] ) && $since > 0 && $now - $since >= self::GRACE ) {
					$out[ 'cal:' . md5( $id ) ] = $s->source_info( $id )['name'] . ': ' . $entry['error'];
				}
			}
		}

		$feeds = $this->feeds->all();
		$state = $this->feeds->state();
		foreach ( $feeds as $id => $feed ) {
			$entry = $state[ $id ] ?? array();
			$since = (int) ( $entry['error_since'] ?? 0 );
			if ( ! empty( $entry['error'] ) && $since > 0 && $now - $since >= self::GRACE ) {
				$out[ 'ics:' . $id ] = $feed['name'] . ': ' . $entry['error'];
			}
		}

		$stale_seen = $stale_seen ?? (int) $this->state()['stale_seen'];
		$overdue    = $this->checks_overdue();
		if ( ! isset( $out['google'] ) && $overdue > 0 && $stale_seen > 0 && $now - $stale_seen >= self::GRACE ) {
			$last_check = $now - $overdue;
			$out['cron'] = sprintf(
				/* translators: %s: human-readable time span, e.g. "8 hours". */
				__( 'Automatic checks for calendar changes have not run for %s, so the site may show outdated events. WordPress runs scheduled tasks when someone visits the site; if “DISABLE_WP_CRON” is set in wp-config.php, make sure a real cron job calls wp-cron.php, or ask your host.', 'calmora-calendar' ),
				human_time_diff( $last_check, $now )
			);
		}
		return $out;
	}

	/**
	 * @return true|string True on success, otherwise a message.
	 */
	public function send_test() {
		$sent = $this->mail(
			/* translators: %s: site name. */
			sprintf( __( '[%s] Calmora Calendar: test e-mail', 'calmora-calendar' ), self::site_name() ),
			__( 'This is a test from Calmora Calendar. Alerts about calendar problems will arrive at this address.', 'calmora-calendar' )
		);
		return $sent ? true : __( 'WordPress could not send the e-mail. Many hosts need an SMTP plugin for e-mail to work.', 'calmora-calendar' );
	}

	public function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return array_merge( $this->empty_state(), is_array( $state ) ? $state : array() );
	}

	public static function uninstall(): void {
		delete_option( self::STATE_OPTION );
		delete_option( self::CHECK_FLAG );
	}

	private function empty_state(): array {
		return array(
			'open'       => false,
			'since'      => 0,
			'sent'       => 0,
			'notified'   => array(),
			'stale_seen' => 0,
		);
	}

	/**
	 * @param array<string, string> $problems
	 */
	private function send_problem_mail( array $problems ): bool {
		$lines   = array();
		$lines[] = __( 'Calmora Calendar noticed a problem: the calendar on your site may not be showing current events.', 'calmora-calendar' );
		$lines[] = '';
		foreach ( $problems as $message ) {
			$lines[] = '• ' . $message;
		}
		$lines[] = '';
		$lines[] = __( 'The site keeps showing the last events it received until this is fixed.', 'calmora-calendar' );
		/* translators: %s: link to the plugin settings page. */
		$lines[] = sprintf( __( 'Details and fixes: %s', 'calmora-calendar' ), Admin::page_url() );
		$lines[] = '';
		$lines[] = __( 'You will get one more e-mail when everything works again.', 'calmora-calendar' );

		return $this->mail(
			/* translators: %s: site name. */
			sprintf( __( '[%s] Calmora Calendar: calendar updates need attention', 'calmora-calendar' ), self::site_name() ),
			implode( "\n", $lines )
		);
	}

	private function send_resolved_mail(): void {
		$this->mail(
			/* translators: %s: site name. */
			sprintf( __( '[%s] Calmora Calendar: everything works again', 'calmora-calendar' ), self::site_name() ),
			__( 'The calendar problems reported earlier are solved. Your site shows current events again.', 'calmora-calendar' ) . "\n\n" . Admin::page_url()
		);
	}

	private function mail( string $subject, string $body ): bool {
		return (bool) wp_mail( $this->recipient(), $subject, $body );
	}

	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}
}
