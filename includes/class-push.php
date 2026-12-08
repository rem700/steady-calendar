<?php
/**
 * Instant updates: Google push notifications ("watch" channels).
 *
 * For every selected calendar the site opens a channel; Google then calls our REST
 * endpoint within seconds of any change and we sync just that calendar. Channels
 * expire (we ask for 7 days), so they are renewed a day ahead by the regular cron.
 *
 * Push is an accelerator, not a dependency: if it is unavailable (no HTTPS, Google
 * refuses, endpoint blocked) the 15-minute check keeps everything correct.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

final class Push {

	public const REST_NAMESPACE = 'calmora-calendar/v1';
	public const REST_ROUTE     = '/push';
	private const OPTION        = 'calmora_calendar_push';
	private const TTL           = 7 * DAY_IN_SECONDS;
	private const RENEW_BEFORE  = DAY_IN_SECONDS;
	private const RETRY_AFTER   = 6 * HOUR_IN_SECONDS;
	private const UNSUPPORTED_RECHECK = 7 * DAY_IN_SECONDS;

	private Settings $settings;
	private Google_Client $google;
	private Sync $sync;

	/** @var string[] Calendars to sync after the HTTP response has been sent. */
	private array $pending = array();

	public function __construct( Settings $settings, Google_Client $google, Sync $sync ) {
		$this->settings = $settings;
		$this->google   = $google;
		$this->sync     = $sync;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		// Renew/open channels on the same cron tick that checks for changes.
		add_action( 'calmora_calendar_after_sync', array( $this, 'maintain_after_sync' ) );
	}

	public function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_notification' ),
				// Google cannot authenticate as a WordPress user; each request is checked
				// against the secret token of a channel we opened (see handle_notification()).
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function address(): string {
		/**
		 * Filter the URL Google sends change notifications to.
		 *
		 * @param string $address
		 */
		return (string) apply_filters( 'calmora_calendar_push_address', rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) );
	}

	/**
	 * Google only delivers to public HTTPS addresses.
	 *
	 * @return true|string True, or a human reason why push cannot work on this site.
	 */
	public static function supported() {
		$url    = self::address();
		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		$reason = true;
		if ( 'https' !== $scheme ) {
			$reason = __( 'the site is not served over HTTPS, and Google only sends notifications to HTTPS addresses', 'calmora-calendar' );
		} elseif ( 'localhost' === $host || preg_match( '/^(127\.|10\.|192\.168\.|::1)|\.(local|test|localhost)$/', $host ) ) {
			$reason = __( 'the site runs on a local address that Google cannot reach', 'calmora-calendar' );
		}

		/**
		 * Filter whether push notifications can be used on this site.
		 *
		 * @param true|string $reason True when supported, otherwise the reason.
		 */
		return apply_filters( 'calmora_calendar_push_supported', $reason );
	}

	/*
	 * ------------------------------------------------------------------
	 * Incoming notifications
	 * ------------------------------------------------------------------
	 */

	public function handle_notification( WP_REST_Request $request ): WP_REST_Response {
		$channel_id = (string) $request->get_header( 'x-goog-channel-id' );
		$token      = (string) $request->get_header( 'x-goog-channel-token' );
		$resource   = (string) $request->get_header( 'x-goog-resource-id' );
		$state      = (string) $request->get_header( 'x-goog-resource-state' );

		$calendar_id = $this->calendar_for( $channel_id, $token, $resource );

		// Always answer 200 quickly: Google retries non-2xx answers, and a forged request
		// learns nothing from the reply. Unknown or forged requests simply do nothing.
		if ( null === $calendar_id ) {
			return new WP_REST_Response( null, 200 );
		}

		if ( 'sync' !== $state ) {
			$data                    = $this->state();
			$data['last_notice']     = time();
			$data['last_notice_cal'] = $calendar_id;
			$this->save_state( $data );

			$this->pending[] = $calendar_id;
			if ( 1 === count( $this->pending ) ) {
				add_action( 'shutdown', array( $this, 'process_pending' ), 1 );
			}
		}

		return new WP_REST_Response( null, 200 );
	}

	/**
	 * Runs after the response: Google gets its 200 immediately, the sync happens afterwards.
	 */
	public function process_pending(): void {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$calendars     = array_values( array_unique( $this->pending ) );
		$this->pending = array();

		$result = $this->sync->run( false, $calendars );
		if ( ! $result['ran'] && array() !== $result['errors'] ) {
			// Another sync holds the lock. Make sure a check follows shortly instead of
			// waiting for the next 15-minute tick (no-op if one is already queued).
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Sync::CRON_HOOK );
		}
	}

	private function calendar_for( string $channel_id, string $token, string $resource ): ?string {
		if ( '' === $channel_id || '' === $token ) {
			return null;
		}
		foreach ( $this->state()['channels'] as $calendar_id => $channel ) {
			if ( empty( $channel['id'] ) || ! hash_equals( (string) $channel['id'], $channel_id ) ) {
				continue;
			}
			if ( ! hash_equals( (string) $channel['token'], $token ) ) {
				return null;
			}
			if ( '' !== $resource && '' !== (string) $channel['resource_id'] && ! hash_equals( (string) $channel['resource_id'], $resource ) ) {
				return null;
			}
			return (string) $calendar_id;
		}
		return null;
	}

	/*
	 * ------------------------------------------------------------------
	 * Channel lifecycle
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param array $result Sync result (unused).
	 */
	public function maintain_after_sync( $result ): void {
		$this->maintain( false );
	}

	/**
	 * Make sure every selected calendar has a live channel and nothing else does.
	 *
	 * @param bool $force Ignore the back-off after an earlier failure (admin action).
	 */
	public function maintain( bool $force ): void {
		if ( ! $this->settings->is_connected() ) {
			return;
		}

		$selected = array_map( 'strval', (array) $this->settings->get( 'selected' ) );
		$data     = $this->state();
		$address  = self::address();

		// Close channels of calendars that are no longer selected.
		foreach ( $data['channels'] as $calendar_id => $channel ) {
			if ( ! in_array( (string) $calendar_id, $selected, true ) ) {
				$this->stop( $channel );
				unset( $data['channels'][ $calendar_id ] );
			}
		}

		$supported = self::supported();
		if ( true !== $supported ) {
			$data['error']    = (string) $supported;
			$data['error_at'] = time();
			$this->save_state( $data );
			return;
		}
		if ( ! $force && (int) $data['retry_after'] > time() ) {
			$this->save_state( $data );
			return;
		}

		$failed = false;
		foreach ( $selected as $calendar_id ) {
			$channel = $data['channels'][ $calendar_id ] ?? array();

			if ( ! empty( $channel['unsupported'] ) && time() - (int) $channel['checked'] < self::UNSUPPORTED_RECHECK && ! $force ) {
				continue;
			}
			if ( ! empty( $channel['id'] ) && (int) $channel['expires'] - time() > self::renew_margin( $channel ) && ( $channel['address'] ?? '' ) === $address ) {
				continue;
			}

			$new = $this->open( $calendar_id, $address );
			if ( is_wp_error( $new ) ) {
				if ( 'pushNotSupportedForRequestedResource' === ( ( (array) $new->get_error_data() )['reason'] ?? '' ) ) {
					// Some calendars (e.g. public holiday calendars) never support push. Not an error.
					$data['channels'][ $calendar_id ] = array(
						'unsupported' => true,
						'checked'     => time(),
					);
					continue;
				}
				$data['error']       = $this->explain( $new );
				$data['error_at']    = time();
				$data['retry_after'] = time() + self::RETRY_AFTER;
				$failed              = true;
				break; // Address-level problems affect every calendar; do not repeat the same failure.
			}

			// Open the new channel first, then close the old one, so no change slips through.
			if ( ! empty( $channel['id'] ) ) {
				$this->stop( $channel );
			}
			$data['channels'][ $calendar_id ] = $new;
		}

		if ( ! $failed ) {
			$data['error']       = '';
			$data['error_at']    = 0;
			$data['retry_after'] = 0;
		}
		$this->save_state( $data );
	}

	/**
	 * How long before expiry a channel is renewed: a day, or a quarter of its lifetime
	 * if Google granted a shorter one (never less than one cron interval), so a short
	 * channel is not reopened on every check.
	 */
	private static function renew_margin( array $channel ): int {
		$lifetime = (int) $channel['expires'] - (int) ( $channel['created'] ?? 0 );
		return (int) min( self::RENEW_BEFORE, max( 15 * MINUTE_IN_SECONDS, intdiv( max( 0, $lifetime ), 4 ) ) );
	}

	/**
	 * @return array|WP_Error Channel record.
	 */
	private function open( string $calendar_id, string $address ) {
		$id    = wp_generate_uuid4();
		$token = wp_generate_password( 40, false );

		$body = $this->google->api_post(
			'/calendars/' . rawurlencode( $calendar_id ) . '/events/watch',
			array(
				'id'      => $id,
				'type'    => 'web_hook',
				'address' => $address,
				'token'   => $token,
				'params'  => array( 'ttl' => (string) self::TTL ),
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		// Google reports expiration in milliseconds.
		$expires = isset( $body['expiration'] ) ? (int) floor( (float) $body['expiration'] / 1000 ) : time() + self::TTL;

		return array(
			'id'          => $id,
			'resource_id' => (string) ( $body['resourceId'] ?? '' ),
			'token'       => $token,
			'expires'     => $expires,
			'created'     => time(),
			'address'     => $address,
		);
	}

	private function stop( array $channel ): void {
		if ( empty( $channel['id'] ) || empty( $channel['resource_id'] ) ) {
			return;
		}
		// Best effort: an unstopped channel just expires on its own.
		$this->google->api_post(
			'/channels/stop',
			array(
				'id'         => (string) $channel['id'],
				'resourceId' => (string) $channel['resource_id'],
			)
		);
	}

	/**
	 * Close every channel (disconnect, deactivation, uninstall).
	 */
	public function stop_all(): void {
		$data = $this->state();
		if ( '' !== (string) $this->settings->get( 'refresh_token' ) ) {
			foreach ( $data['channels'] as $channel ) {
				$this->stop( (array) $channel );
			}
		}
		$data['channels']    = array();
		$data['retry_after'] = 0;
		$this->save_state( $data );
	}

	private function explain( WP_Error $error ): string {
		$data   = (array) $error->get_error_data();
		$status = (int) ( $data['status'] ?? 0 );
		$reason = (string) ( $data['reason'] ?? '' );
		$raw    = $error->get_error_message();

		if ( in_array( $reason, array( 'push.webhookUrlUnauthorized', 'webhookUrlUnauthorized', 'unauthorizedWebHookCallbackChannel' ), true ) || ( 401 === $status && false !== stripos( $raw, 'webhook' ) ) ) {
			return sprintf(
				/* translators: %s: error text from Google. */
				__( 'Google refused to send notifications to this site’s address. Google may require the domain to be verified for this Google Cloud project (Search Console). Google said: %s', 'calmora-calendar' ),
				$raw
			);
		}
		if ( 400 === $status && false !== stripos( $raw, 'https' ) ) {
			return sprintf(
				/* translators: %s: error text from Google. */
				__( 'Google did not accept the notification address. It must be a public HTTPS address with a valid certificate. Google said: %s', 'calmora-calendar' ),
				$raw
			);
		}
		return sprintf(
			/* translators: %s: error text from Google. */
			__( 'Google could not start instant updates: %s', 'calmora-calendar' ),
			$raw
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------
	 */

	public function state(): array {
		$data = get_option( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();
		return array_merge(
			array(
				'channels'        => array(),
				'error'           => '',
				'error_at'        => 0,
				'retry_after'     => 0,
				'last_notice'     => 0,
				'last_notice_cal' => '',
			),
			$data
		);
	}

	private function save_state( array $data ): void {
		update_option( self::OPTION, $data, false );
	}

	public static function uninstall(): void {
		delete_option( self::OPTION );
	}
}
