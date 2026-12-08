<?php
/**
 * Minimal Google OAuth 2.0 + Calendar API client built on the WordPress HTTP API.
 *
 * No Google SDK on purpose: fewer dependencies means fewer conflicts with
 * other plugins that bundle their own (often different) Google library version.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Google_Client {

	private const AUTH_URL     = 'https://accounts.google.com/o/oauth2/v2/auth';
	private const TOKEN_URL    = 'https://oauth2.googleapis.com/token';
	private const REVOKE_URL   = 'https://oauth2.googleapis.com/revoke';
	private const API_BASE     = 'https://www.googleapis.com/calendar/v3';
	private const SCOPE        = 'https://www.googleapis.com/auth/calendar.readonly';
	private const STATE_TTL    = 15 * MINUTE_IN_SECONDS;
	private const EXPIRY_SKEW  = 60; // Refresh a minute early to avoid using an about-to-expire token.

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public static function unreadable_message(): string {
		return __( 'Stored credentials can no longer be decrypted (the security keys in wp-config.php were changed). Please enter the Client Secret again and reconnect.', 'calmora-calendar' );
	}

	/**
	 * The exact URL Google must redirect back to. Shown in admin so the user can paste it into Google Cloud.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin.php?page=' . Admin::SLUG );
	}

	/**
	 * Build the Google consent URL. Stores a one-time state value bound to the current user.
	 */
	public function auth_url(): string {
		$state = wp_generate_password( 32, false );
		set_transient( $this->state_key(), $state, self::STATE_TTL );

		return add_query_arg(
			array(
				'client_id'              => rawurlencode( (string) $this->settings->get( 'client_id' ) ),
				'redirect_uri'           => rawurlencode( self::redirect_uri() ),
				'response_type'          => 'code',
				'scope'                  => rawurlencode( self::SCOPE ),
				'access_type'            => 'offline',
				// Always ask for consent so Google re-issues a refresh token on reconnect.
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => rawurlencode( $state ),
			),
			self::AUTH_URL
		);
	}

	public function verify_state( string $state ): bool {
		$expected = get_transient( $this->state_key() );
		delete_transient( $this->state_key() );

		return is_string( $expected ) && '' !== $state && hash_equals( $expected, $state );
	}

	/**
	 * Exchange the authorization code for tokens and store them.
	 *
	 * @return true|WP_Error
	 */
	public function handle_callback( string $code ) {
		$response = $this->token_request(
			array(
				'code'         => $code,
				'grant_type'   => 'authorization_code',
				'redirect_uri' => self::redirect_uri(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['refresh_token'] ) ) {
			return new WP_Error(
				'calmora_cal_no_refresh_token',
				__( 'Google did not return a long-term access token. Remove Calmora Calendar from your Google account’s third-party access page and connect again.', 'calmora-calendar' )
			);
		}

		$this->settings->set(
			array(
				'refresh_token'  => (string) $response['refresh_token'],
				'access_token'   => (string) $response['access_token'],
				'access_expires' => time() + (int) $response['expires_in'],
				'connected_at'   => time(),
			)
		);
		$this->settings->clear_error();

		// Fetch the calendar list right away so the admin sees something useful immediately.
		$calendars = $this->fetch_calendars();
		if ( is_wp_error( $calendars ) ) {
			return $calendars;
		}

		return true;
	}

	/**
	 * Return a valid access token, refreshing it if needed.
	 *
	 * @return string|WP_Error
	 */
	public function access_token() {
		if ( $this->settings->secrets_unreadable() ) {
			$this->settings->record_error( self::unreadable_message(), true );
			return new WP_Error( 'calmora_cal_unreadable', self::unreadable_message() );
		}

		$token   = (string) $this->settings->get( 'access_token' );
		$expires = (int) $this->settings->get( 'access_expires' );

		if ( '' !== $token && $expires - self::EXPIRY_SKEW > time() ) {
			return $token;
		}

		$refresh = (string) $this->settings->get( 'refresh_token' );
		if ( '' === $refresh ) {
			return new WP_Error( 'calmora_cal_not_connected', __( 'Not connected to Google.', 'calmora-calendar' ) );
		}

		$response = $this->token_request(
			array(
				'refresh_token' => $refresh,
				'grant_type'    => 'refresh_token',
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$values = array(
			'access_token'   => (string) $response['access_token'],
			'access_expires' => time() + (int) $response['expires_in'],
		);
		// Google may rotate the refresh token; keep the newest one.
		if ( ! empty( $response['refresh_token'] ) ) {
			$values['refresh_token'] = (string) $response['refresh_token'];
		}
		$this->settings->set( $values );

		return $values['access_token'];
	}

	/**
	 * Fetch all calendars the account can see and cache them in settings.
	 *
	 * @return array<string, array>|WP_Error
	 */
	public function fetch_calendars() {
		$calendars  = array();
		$page_token = '';
		$account    = '';

		do {
			$args = array(
				'maxResults'    => 250,
				'showHidden'    => 'true',
				'minAccessRole' => 'reader',
			);
			if ( '' !== $page_token ) {
				$args['pageToken'] = $page_token;
			}

			$body = $this->api_get( '/users/me/calendarList', $args );
			if ( is_wp_error( $body ) ) {
				return $body;
			}

			foreach ( $body['items'] ?? array() as $item ) {
				$id = (string) ( $item['id'] ?? '' );
				if ( '' === $id ) {
					continue;
				}
				$primary          = ! empty( $item['primary'] );
				$calendars[ $id ] = array(
					'summary'     => (string) ( $item['summaryOverride'] ?? $item['summary'] ?? $id ),
					'color'       => (string) ( $item['backgroundColor'] ?? '' ),
					'access_role' => (string) ( $item['accessRole'] ?? '' ),
					'primary'     => $primary,
					'time_zone'   => (string) ( $item['timeZone'] ?? '' ),
				);
				if ( $primary ) {
					$account = $id;
				}
			}

			$page_token = (string) ( $body['nextPageToken'] ?? '' );
		} while ( '' !== $page_token );

		// Primary first, then alphabetical — matches how Google shows them.
		uasort(
			$calendars,
			static fn( array $a, array $b ): int => ( $b['primary'] <=> $a['primary'] ) ?: strcasecmp( $a['summary'], $b['summary'] )
		);

		// Drop selections for calendars that no longer exist or are no longer shared.
		$selected = array_values( array_intersect( (array) $this->settings->get( 'selected' ), array_keys( $calendars ) ) );

		$values = array(
			'calendars'         => $calendars,
			'calendars_fetched' => time(),
			'selected'          => $selected,
		);
		if ( '' !== $account ) {
			$values['account'] = $account;
		}
		$this->settings->set( $values );
		// A successful round trip means any earlier problem is resolved.
		$this->settings->clear_error();

		return $calendars;
	}

	/**
	 * Revoke the token at Google (best effort) and forget the connection locally.
	 */
	public function disconnect(): void {
		$token = (string) $this->settings->get( 'refresh_token' );
		if ( '' !== $token ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout' => 10,
					'body'    => array( 'token' => $token ),
				)
			);
		}
		$this->settings->clear_connection();
	}

	/**
	 * GET a Calendar API endpoint with automatic token handling.
	 *
	 * @return array|WP_Error Decoded JSON body.
	 */
	public function api_get( string $path, array $query = array() ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$url      = add_query_arg( array_map( 'rawurlencode', $query ), self::API_BASE . $path );
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		return $this->parse_response( $response, 'api' );
	}

	/**
	 * POST JSON to a Calendar API endpoint (used for push channels).
	 * Failures are returned, not recorded: push problems are reported separately
	 * from the main connection status, because the plugin still works without push.
	 *
	 * @return array|WP_Error Decoded JSON body (empty array for 204 responses).
	 */
	public function api_post( string $path, array $body ) {
		$token = $this->access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			self::API_BASE . $path,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		return $this->parse_response( $response, 'push' );
	}

	/**
	 * @return array|WP_Error
	 */
	private function token_request( array $params ) {
		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => array_merge(
					array(
						'client_id'     => (string) $this->settings->get( 'client_id' ),
						'client_secret' => (string) $this->settings->get( 'client_secret' ),
					),
					$params
				),
			)
		);

		$body = $this->parse_response( $response, 'token' );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		if ( empty( $body['access_token'] ) ) {
			$error = new WP_Error( 'calmora_cal_bad_token_response', __( 'Google returned an unexpected response while issuing an access token.', 'calmora-calendar' ) );
			$this->settings->record_error( $error->get_error_message() );
			return $error;
		}

		return $body;
	}

	/**
	 * Decode a response and translate Google errors into clear, actionable messages.
	 * Every failure is recorded in settings so the admin status panel can show it.
	 *
	 * @param array|WP_Error $response Result of wp_remote_*().
	 * @return array|WP_Error
	 */
	private function parse_response( $response, string $context ) {
		if ( 'push' === $context ) {
			return $this->parse_push_response( $response );
		}
		if ( is_wp_error( $response ) ) {
			$message = sprintf(
				/* translators: %s: technical error from the HTTP request. */
				__( 'Could not reach Google: %s. This is usually temporary; if it keeps happening, your host may be blocking outgoing connections.', 'calmora-calendar' ),
				$response->get_error_message()
			);
			$this->settings->record_error( $message );
			return new WP_Error( 'calmora_cal_http', $message );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();

		if ( $status >= 200 && $status < 300 ) {
			return $body;
		}

		// Token endpoint errors: { "error": "invalid_grant", "error_description": "..." }.
		// API errors: { "error": { "code": 403, "message": "...", "errors": [ { "reason": "..." } ] } }.
		$code        = is_string( $body['error'] ?? null ) ? $body['error'] : (string) ( $body['error']['errors'][0]['reason'] ?? $body['error']['status'] ?? '' );
		$description = is_string( $body['error_description'] ?? null ) ? $body['error_description'] : (string) ( $body['error']['message'] ?? '' );

		// 404 (one calendar gone) and 410 (sync token expired) are about a single calendar
		// and handled by the sync engine; they say nothing about the Google connection itself.
		if ( 'api' === $context && in_array( $status, array( 404, 410 ), true ) ) {
			return new WP_Error( 'calmora_cal_google_' . $status, $description ?: (string) $status, array( 'status' => $status ) );
		}

		[ $message, $reconnect ] = $this->explain_error( $context, $status, $code, $description );
		$this->settings->record_error( $message, $reconnect );

		return new WP_Error( 'calmora_cal_google_' . ( $code ?: $status ), $message, array( 'status' => $status ) );
	}

	/**
	 * Like parse_response() but never touches the shared error status.
	 *
	 * @param array|WP_Error $response
	 * @return array|WP_Error
	 */
	private function parse_push_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'calmora_cal_http', $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();
		if ( $status >= 200 && $status < 300 ) {
			return $body;
		}
		$message = (string) ( $body['error']['message'] ?? '' );
		$reason  = (string) ( $body['error']['errors'][0]['reason'] ?? '' );
		return new WP_Error(
			'calmora_cal_push_' . ( $reason ?: $status ),
			$message ?: sprintf( 'HTTP %d', $status ),
			array(
				'status' => $status,
				'reason' => $reason,
			)
		);
	}

	/**
	 * @return array{0: string, 1: bool} Human message and whether the user must reconnect.
	 */
	private function explain_error( string $context, int $status, string $code, string $description ): array {
		if ( 'token' === $context && 'invalid_grant' === $code ) {
			return array(
				__( 'Google revoked access. Common causes: the Google Cloud app is still in “Testing” mode (access then expires after 7 days), the account password was changed, or access was removed in the Google account settings. Publish the app to “In production” and reconnect.', 'calmora-calendar' ),
				true,
			);
		}

		if ( 'token' === $context && in_array( $code, array( 'invalid_client', 'unauthorized_client' ), true ) ) {
			return array(
				__( 'Google rejected the Client ID or Client Secret. Check both values in the settings below — they must come from the same OAuth client in Google Cloud.', 'calmora-calendar' ),
				true,
			);
		}

		if ( 'token' === $context && 'redirect_uri_mismatch' === $code ) {
			return array(
				__( 'The redirect URI does not match. Copy the redirect URI shown below into your OAuth client in Google Cloud exactly as written.', 'calmora-calendar' ),
				false,
			);
		}

		if ( 401 === $status ) {
			return array( __( 'Google no longer accepts the saved access. Please reconnect.', 'calmora-calendar' ), true );
		}

		if ( 403 === $status && in_array( $code, array( 'accessNotConfigured', 'SERVICE_DISABLED' ), true ) ) {
			return array( __( 'Google Calendar API is not enabled in your Google Cloud project. Enable it under APIs & Services → Library.', 'calmora-calendar' ), false );
		}

		if ( 403 === $status && in_array( $code, array( 'insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' ), true ) ) {
			return array( __( 'Calendar access was not granted. Reconnect and tick the calendar permission on the Google consent screen.', 'calmora-calendar' ), true );
		}

		if ( 429 === $status || in_array( $code, array( 'rateLimitExceeded', 'userRateLimitExceeded' ), true ) ) {
			return array( __( 'Google is temporarily limiting requests. Calmora Calendar will retry automatically.', 'calmora-calendar' ), false );
		}

		if ( $status >= 500 ) {
			return array( __( 'Google is having temporary problems. Calmora Calendar will retry automatically.', 'calmora-calendar' ), false );
		}

		return array(
			sprintf(
				/* translators: 1: HTTP status code, 2: Google error code, 3: Google error description. */
				__( 'Google returned an error (%1$d %2$s): %3$s', 'calmora-calendar' ),
				$status,
				$code,
				$description ?: __( 'no details', 'calmora-calendar' )
			),
			false,
		);
	}

	private function state_key(): string {
		return 'calmora_cal_oauth_state_' . get_current_user_id();
	}
}
