<?php
/**
 * Plugin settings stored in a single non-autoloaded option.
 *
 * Secrets (client secret, tokens) are always encrypted at rest via Crypto.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'calmora_calendar_settings';

	/** Keys whose values are encrypted before saving. */
	private const SECRET_KEYS = array( 'client_secret', 'refresh_token', 'access_token' );

	private const DEFAULTS = array(
		'client_id'          => '',
		'client_secret'      => '',
		'refresh_token'      => '',
		'access_token'       => '',
		'access_expires'     => 0,
		'account'            => '',      // Google account (primary calendar id = email).
		'connected_at'       => 0,
		'calendars'          => array(), // Calendar list cache: id => [summary, color, access_role, primary].
		'calendars_fetched'  => 0,
		'selected'           => array(), // Calendar ids chosen for display.
		'last_error'         => '',
		'last_error_at'      => 0,
		'needs_reconnect'    => false,
		'display'            => array(), // Front-end display options, see Frontend::display_options().
		'feeds'              => array(), // Calendar links (.ics): id => [url (encrypted), name, color, added]. See Feeds.
		'privacy'            => array(), // Per calendar: full | busy | hidden. See Settings::privacy().
		'alerts'             => array(), // E-mail alerts: [enabled, email]. See Alerts.
		'availability'       => array(), // Free-slots mode, see Availability::options().
		'renames'            => array(), // Per calendar: lower-cased original title => title shown on the site.
	);

	public const PRIVACY_LEVELS = array( 'full', 'busy', 'hidden' );

	private ?array $data = null;

	private function load(): array {
		if ( null === $this->data ) {
			$stored     = get_option( self::OPTION, array() );
			$this->data = array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
		}
		return $this->data;
	}

	/**
	 * Read a value. Secret values come back decrypted; an undecryptable secret returns ''.
	 *
	 * @return mixed
	 */
	public function get( string $key ) {
		$data  = $this->load();
		$value = $data[ $key ] ?? null;

		if ( in_array( $key, self::SECRET_KEYS, true ) && is_string( $value ) && '' !== $value ) {
			return Crypto::decrypt( $value ) ?? '';
		}
		return $value;
	}

	/**
	 * Write several values at once and persist.
	 */
	public function set( array $values ): void {
		$data = $this->load();

		foreach ( $values as $key => $value ) {
			if ( ! array_key_exists( $key, self::DEFAULTS ) ) {
				continue;
			}
			if ( in_array( $key, self::SECRET_KEYS, true ) && is_string( $value ) && '' !== $value ) {
				$value = Crypto::encrypt( $value );
			}
			$data[ $key ] = $value;
		}

		$this->data = $data;
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Every calendar the site can show: selected Google calendars (while an account is
	 * linked) plus calendar links. Ids of links look like "ics:abc123".
	 *
	 * @return string[]
	 */
	public function source_ids(): array {
		$ids = '' !== (string) $this->get( 'refresh_token' ) ? array_map( 'strval', (array) $this->get( 'selected' ) ) : array();
		foreach ( array_keys( (array) $this->get( 'feeds' ) ) as $feed_id ) {
			$ids[] = Feeds::calendar_id( (string) $feed_id );
		}
		return $ids;
	}

	/**
	 * Name and colour of a calendar for admin screens and the block editor.
	 *
	 * @return array{name: string, color: string, kind: string}
	 */
	public function source_info( string $calendar_id ): array {
		if ( Feeds::is_feed( $calendar_id ) ) {
			$feeds = (array) $this->get( 'feeds' );
			$feed  = $feeds[ substr( $calendar_id, strlen( Feeds::PREFIX ) ) ] ?? array();
			return array(
				'name'  => (string) ( $feed['name'] ?? $calendar_id ),
				'color' => (string) ( $feed['color'] ?? '' ),
				'kind'  => 'ics',
			);
		}
		$calendars = (array) $this->get( 'calendars' );
		return array(
			'name'  => (string) ( $calendars[ $calendar_id ]['summary'] ?? $calendar_id ),
			'color' => (string) ( $calendars[ $calendar_id ]['color'] ?? '' ),
			'kind'  => 'google',
		);
	}

	/**
	 * What visitors see from a calendar: everything, only "Busy" blocks, or nothing
	 * (a hidden calendar still blocks time in the free-slots view).
	 */
	public function privacy( string $calendar_id ): string {
		$map   = (array) $this->get( 'privacy' );
		$level = (string) ( $map[ $calendar_id ] ?? 'full' );
		return in_array( $level, self::PRIVACY_LEVELS, true ) ? $level : 'full';
	}

	/**
	 * Title to show for an event: the site owner's own wording if they renamed it
	 * (e.g. translated a holiday calendar), otherwise the original.
	 */
	public function display_title( string $calendar_id, string $title ): string {
		$map = (array) $this->get( 'renames' );
		if ( '' === $title || empty( $map[ $calendar_id ] ) ) {
			return $title;
		}
		$key = self::title_key( $title );
		return isset( $map[ $calendar_id ][ $key ] ) && '' !== $map[ $calendar_id ][ $key ] ? (string) $map[ $calendar_id ][ $key ] : $title;
	}

	public static function title_key( string $title ): string {
		// Same cleaning as the admin form applies, so a title matches its rename either way.
		$title = trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $title ) ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
	}

	public function has_credentials(): bool {
		return '' !== $this->get( 'client_id' ) && '' !== $this->get( 'client_secret' );
	}

	public function is_connected(): bool {
		return '' !== $this->get( 'refresh_token' ) && ! $this->get( 'needs_reconnect' );
	}

	/**
	 * True when a secret is stored but can no longer be decrypted (salts in wp-config changed).
	 */
	public function secrets_unreadable(): bool {
		$data = $this->load();
		foreach ( self::SECRET_KEYS as $key ) {
			if ( '' !== $data[ $key ] && null === Crypto::decrypt( (string) $data[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	public function record_error( string $message, bool $needs_reconnect = false ): void {
		$this->set(
			array(
				'last_error'      => $message,
				'last_error_at'   => time(),
				'needs_reconnect' => $needs_reconnect || $this->get( 'needs_reconnect' ),
			)
		);
	}

	public function clear_error(): void {
		$this->set(
			array(
				'last_error'      => '',
				'last_error_at'   => 0,
				'needs_reconnect' => false,
			)
		);
	}

	/**
	 * Forget the Google connection but keep the app credentials and calendar choice.
	 */
	public function clear_connection(): void {
		$this->set(
			array(
				'refresh_token'   => '',
				'access_token'    => '',
				'access_expires'  => 0,
				'account'         => '',
				'connected_at'    => 0,
				'needs_reconnect' => false,
				'last_error'      => '',
				'last_error_at'   => 0,
			)
		);
	}
}
