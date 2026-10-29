<?php
/**
 * Admin screen: connection status, Google credentials, connect/disconnect, calendar selection.
 *
 * Every state-changing action goes through admin-post.php with a nonce and a
 * capability check, then redirects back (Post/Redirect/Get) so a page reload
 * never repeats an action.
 *
 * @package SteadyCalendar
 */

namespace SteadyCalendar;

defined( 'ABSPATH' ) || exit;

final class Admin {

	public const SLUG = 'steady-calendar';
	private const CAP = 'manage_options';

	private const ACTIONS = array(
		'save_credentials',
		'connect',
		'disconnect',
		'refresh_calendars',
		'save_selection',
		'sync_now',
		'push_retry',
		'save_display',
		'add_feed',
		'save_feeds',
		'save_availability',
		'save_alerts',
		'test_alert',
	);

	private string $hook = '';
	private Settings $settings;
	private Google_Client $google;
	private Sync $sync;
	private Feeds $feeds;
	private Event_Store $store;
	private Push $push;
	private Alerts $alerts;
	private Availability $availability;
	private Frontend $frontend;

	/**
	 * @param array $services See steady_calendar_services().
	 */
	public function __construct( array $services ) {
		$this->settings     = $services['settings'];
		$this->google       = $services['google'];
		$this->sync         = $services['sync'];
		$this->feeds        = $services['feeds'];
		$this->store        = $services['store'];
		$this->push         = $services['push'];
		$this->alerts       = $services['alerts'];
		$this->availability = $services['availability'];
		$this->frontend     = $services['frontend'];
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_handle_oauth_return' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( STEADY_CAL_FILE ), array( $this, 'action_links' ) );

		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_steady_cal_' . $action, array( $this, 'action_' . $action ) );
		}
	}

	public static function page_url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public function add_menu(): void {
		$this->hook = (string) add_menu_page(
			__( 'Steady Calendar', 'steady-calendar' ),
			__( 'Steady Calendar', 'steady-calendar' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-calendar-alt',
			58
		);
	}

	public function enqueue( string $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}
		$url = plugin_dir_url( STEADY_CAL_FILE );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style( 'steady-cal-admin', $url . 'assets/admin.css', array(), STEADY_CAL_VERSION );
		wp_enqueue_script( 'steady-cal-admin', $url . 'assets/admin.js', array( 'jquery', 'wp-color-picker' ), STEADY_CAL_VERSION, true );
		wp_localize_script(
			'steady-cal-admin',
			'steadyCalAdmin',
			array(
				'copied'  => __( 'Copied', 'steady-calendar' ),
				'palette' => self::theme_palette_hex(),
			)
		);
	}

	/**
	 * @param string[] $links
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'Settings', 'steady-calendar' ) )
		);
		return $links;
	}

	/*
	 * ------------------------------------------------------------------
	 * OAuth return: Google redirects to our page with ?code=…&state=…
	 * (or ?error=…). Handled on admin_init, before any output, so we can
	 * redirect to a clean URL and the one-time code never stays in history.
	 * ------------------------------------------------------------------
	 */

	public function maybe_handle_oauth_return(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the OAuth "state" value is the CSRF check here.
		if ( sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) !== self::SLUG || ( ! isset( $_GET['code'] ) && ! isset( $_GET['error'] ) ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		$state = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) );
		$code  = sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) );
		$error = sanitize_key( wp_unslash( $_GET['error'] ?? '' ) );
		// phpcs:enable

		if ( ! $this->google->verify_state( $state ) ) {
			$this->notice( 'error', __( 'The connection attempt expired or did not start from this site. Please click “Connect” again.', 'steady-calendar' ) );
		} elseif ( 'access_denied' === $error ) {
			$this->notice( 'warning', __( 'Connection cancelled on the Google screen. Nothing was changed.', 'steady-calendar' ) );
		} elseif ( '' !== $error || '' === $code ) {
			$this->notice(
				'error',
				sprintf(
					/* translators: %s: error code returned by Google. */
					__( 'Google did not complete the connection (%s). Please try again.', 'steady-calendar' ),
					$error ?: 'no code'
				)
			);
		} else {
			$result = $this->google->handle_callback( $code );
			if ( is_wp_error( $result ) ) {
				$this->notice( 'error', $result->get_error_message() );
			} elseif ( array() !== (array) $this->settings->get( 'selected' ) ) {
				// Reconnecting with calendars already chosen: bring events up to date right away.
				$this->sync->forget_except( (array) $this->settings->get( 'selected' ) );
				$sync = $this->sync->run( true );
				$this->notice( array() === $sync['errors'] ? 'success' : 'warning', __( 'Connected to Google.', 'steady-calendar' ) . ' ' . $this->sync_summary( $sync ) );
			} else {
				$this->notice( 'success', __( 'Connected to Google. Now choose which calendars to show.', 'steady-calendar' ) );
			}
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/*
	 * ------------------------------------------------------------------
	 * admin-post handlers
	 * ------------------------------------------------------------------
	 */

	public function action_save_credentials(): void {
		$this->guard( 'save_credentials' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$client_id = trim( sanitize_text_field( wp_unslash( $_POST['client_id'] ?? '' ) ) );
		$secret    = trim( sanitize_text_field( wp_unslash( $_POST['client_secret'] ?? '' ) ) );
		// phpcs:enable

		if ( '' === $client_id ) {
			$this->finish( 'error', __( 'Client ID is required.', 'steady-calendar' ) );
		}
		if ( ! preg_match( '/\\.apps\\.googleusercontent\\.com$/', $client_id ) ) {
			$this->finish( 'error', sprintf(
				/* translators: %s: the ending every Google OAuth Client ID has. */
				__( 'This does not look like a Google OAuth Client ID. It should end with “%s”. Make sure you copied the Client ID, not the project ID or the secret.', 'steady-calendar' ),
				'.apps.googleusercontent' . '.com'
			) );
		}
		if ( '' === $secret && '' === $this->settings->get( 'client_secret' ) ) {
			$this->finish( 'error', __( 'Client Secret is required.', 'steady-calendar' ) );
		}

		$client_changed = $client_id !== $this->settings->get( 'client_id' );
		$values         = array( 'client_id' => $client_id );
		if ( '' !== $secret ) {
			$values['client_secret'] = $secret;
		}

		// Tokens belong to a specific OAuth client; switching clients makes them useless.
		// The same applies when tokens can no longer be decrypted.
		$unreadable     = $this->settings->secrets_unreadable();
		$had_connection = $unreadable || '' !== (string) $this->settings->get( 'refresh_token' );
		$reset          = $had_connection && ( $client_changed || $unreadable );
		if ( $reset ) {
			$this->settings->clear_connection();
			if ( $unreadable && '' === $secret ) {
				// The old secret is unreadable too, so it cannot be kept.
				$values['client_secret'] = '';
			}
		}
		$this->settings->set( $values );
		// New credentials are a fresh start: earlier errors were about the old ones.
		if ( ! $this->settings->is_connected() || $reset ) {
			$this->settings->clear_error();
		}

		if ( ! $this->settings->has_credentials() ) {
			$this->finish( 'error', __( 'The saved Client Secret can no longer be read. Please enter it again.', 'steady-calendar' ) );
		}

		if ( $reset ) {
			$message = __( 'Credentials saved. Please connect your Google account again.', 'steady-calendar' );
		} elseif ( $this->settings->is_connected() ) {
			$message = __( 'Credentials saved.', 'steady-calendar' );
		} else {
			$message = __( 'Credentials saved. Now click “Connect Google account”.', 'steady-calendar' );
		}
		$this->finish( 'success', $message );
	}

	public function action_connect(): void {
		$this->guard( 'connect' );

		if ( ! $this->settings->has_credentials() ) {
			$this->finish( 'error', __( 'Enter and save your Client ID and Client Secret first.', 'steady-calendar' ) );
		}

		// External redirect to Google: wp_safe_redirect() would refuse it.
		wp_redirect( $this->google->auth_url() ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public function action_disconnect(): void {
		$this->guard( 'disconnect' );
		$this->push->stop_all(); // Needs the token, so before disconnect().
		$this->google->disconnect();
		// Cached copies of private events should not outlive the permission to read them.
		$this->sync->forget_except( array() );
		$this->finish( 'success', __( 'Disconnected from Google and removed the cached events. Your calendar choices are kept for when you reconnect.', 'steady-calendar' ) );
	}

	public function action_refresh_calendars(): void {
		$this->guard( 'refresh_calendars' );

		$result = $this->google->fetch_calendars();
		if ( is_wp_error( $result ) ) {
			$this->finish( 'error', $result->get_error_message() );
		}
		// fetch_calendars() drops selections for calendars that disappeared; drop their events too.
		$this->sync->forget_except( (array) $this->settings->get( 'selected' ) );
		$this->finish(
			'success',
			sprintf(
				/* translators: %d: number of calendars. */
				_n( 'Calendar list updated: %d calendar found.', 'Calendar list updated: %d calendars found.', count( $result ), 'steady-calendar' ),
				count( $result )
			)
		);
	}

	public function action_save_selection(): void {
		$this->guard( 'save_selection' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$raw      = isset( $_POST['calendars'] ) ? map_deep( (array) wp_unslash( $_POST['calendars'] ), 'sanitize_text_field' ) : array();
		$known    = array_keys( (array) $this->settings->get( 'calendars' ) );
		$selected = array_values( array_intersect( array_map( 'strval', $raw ), $known ) );

		$this->settings->set( array( 'selected' => $selected ) );
		$this->save_privacy( $known );
		$this->save_renames( $selected );
		$this->sync->forget_except( $selected );
		$this->push->maintain( false ); // Closes channels of deselected calendars right away.

		if ( array() === $selected ) {
			$this->finish( 'success', __( 'Saved. No calendars are selected, so nothing will be shown on the site.', 'steady-calendar' ) );
		}

		$sync    = $this->sync->run( false );
		$message = sprintf(
			/* translators: %d: number of calendars. */
			_n( 'Saved: %d calendar selected.', 'Saved: %d calendars selected.', count( $selected ), 'steady-calendar' ),
			count( $selected )
		) . ' ' . $this->sync_summary( $sync );
		$this->finish( array() === $sync['errors'] ? 'success' : 'warning', $message );
	}

	public function action_sync_now(): void {
		$this->guard( 'sync_now' );
		$sync  = $this->sync->run( true );
		$feeds = $this->feeds->run( true );
		if ( ! $sync['ran'] && ! $feeds['ran'] && array() === $sync['errors'] && array() === $feeds['errors'] ) {
			$this->finish( 'warning', __( 'Nothing to sync: connect Google and choose a calendar, or add a calendar link first.', 'steady-calendar' ) );
		}
		$merged = array(
			'ran'    => $sync['ran'] || $feeds['ran'],
			'synced' => $sync['synced'] + $feeds['synced'],
			'errors' => array_merge( $sync['errors'], $feeds['errors'] ),
			'events' => $sync['events'] + $feeds['events'],
		);
		$this->alerts->evaluate();
		$this->finish( array() === $merged['errors'] ? 'success' : 'warning', $this->sync_summary( $merged ) );
	}

	/*
	 * ------------------------------------------------------------------
	 * Calendar links (.ics)
	 * ------------------------------------------------------------------
	 */

	public function action_add_feed(): void {
		$this->guard( 'add_feed' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$url  = esc_url_raw( trim( (string) wp_unslash( $_POST['feed_url'] ?? '' ) ), array( 'http', 'https', 'webcal', 'webcals' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- esc_url_raw() sanitizes; trim() only drops pasted whitespace.
		$name = sanitize_text_field( wp_unslash( $_POST['feed_name'] ?? '' ) );
		// phpcs:enable
		$id = $this->feeds->add( $url, $name );
		if ( is_wp_error( $id ) ) {
			$this->finish( 'error', $id->get_error_message() );
		}
		$state = $this->feeds->state()[ $id ] ?? array();
		$count = (int) ( $state['count'] ?? 0 );
		$this->finish(
			'success',
			sprintf(
				/* translators: 1: calendar name, 2: number of events. */
				_n( 'Calendar “%1$s” added: %2$d event in the next 12 months. It now appears in every calendar on the site that shows all calendars.', 'Calendar “%1$s” added: %2$d events in the next 12 months. It now appears in every calendar on the site that shows all calendars.', $count, 'steady-calendar' ),
				$this->settings->source_info( Feeds::calendar_id( $id ) )['name'],
				$count
			)
		);
	}

	public function action_save_feeds(): void {
		$this->guard( 'save_feeds' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$remove = sanitize_key( wp_unslash( $_POST['remove_feed'] ?? '' ) );
		$names  = map_deep( (array) wp_unslash( $_POST['feed_names'] ?? array() ), 'sanitize_text_field' );
		$colors = map_deep( (array) wp_unslash( $_POST['feed_colors'] ?? array() ), 'sanitize_text_field' );
		// phpcs:enable
		$feeds = $this->feeds->all();
		if ( '' !== $remove && isset( $feeds[ $remove ] ) ) {
			$this->feeds->remove( $remove );
			$map = (array) $this->settings->get( 'privacy' );
			unset( $map[ Feeds::calendar_id( $remove ) ] );
			$this->settings->set( array( 'privacy' => $map ) );
			/* translators: %s: calendar name. */
			$this->finish( 'success', sprintf( __( 'Calendar “%s” removed, together with its events on the site.', 'steady-calendar' ), $feeds[ $remove ]['name'] ) );
		}
		foreach ( $feeds as $id => $feed ) {
			if ( isset( $names[ $id ] ) ) {
				$this->feeds->rename( (string) $id, (string) $names[ $id ] );
			}
			if ( isset( $colors[ $id ] ) ) {
				$this->feeds->recolor( (string) $id, (string) $colors[ $id ] );
			}
		}
		$ids = array();
		foreach ( array_keys( $feeds ) as $id ) {
			$ids[] = Feeds::calendar_id( (string) $id );
		}
		$this->save_privacy( $ids );
		$this->save_renames( $ids );
		$this->finish( 'success', __( 'Calendar links saved.', 'steady-calendar' ) );
	}

	/**
	 * Store the "what visitors see" choice for the given calendars from $_POST['privacy'] (keyed by md5 of the id).
	 *
	 * @param string[] $calendar_ids
	 */
	private function save_privacy( array $calendar_ids ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verified the nonce.
		$posted = map_deep( (array) wp_unslash( $_POST['privacy'] ?? array() ), 'sanitize_key' );
		$map    = (array) $this->settings->get( 'privacy' );
		foreach ( $calendar_ids as $id ) {
			$value = (string) ( $posted[ md5( (string) $id ) ] ?? '' );
			if ( in_array( $value, Settings::PRIVACY_LEVELS, true ) ) {
				if ( 'full' === $value ) {
					unset( $map[ $id ] );
				} else {
					$map[ $id ] = $value;
				}
			}
		}
		$this->settings->set( array( 'privacy' => $map ) );
	}

	/**
	 * Store "shown on the site as" titles posted as rename[md5(calendar)][md5(title)],
	 * with the original in rename_src[…][…]. Renames for titles not in the form are kept.
	 *
	 * @param string[] $calendar_ids
	 */
	private function save_renames( array $calendar_ids ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- callers verified the nonce.
		$posted  = map_deep( (array) wp_unslash( $_POST['rename'] ?? array() ), 'sanitize_text_field' );
		$sources = map_deep( (array) wp_unslash( $_POST['rename_src'] ?? array() ), 'sanitize_text_field' );
		// phpcs:enable
		$map = (array) $this->settings->get( 'renames' );
		foreach ( $calendar_ids as $id ) {
			$h = md5( (string) $id );
			if ( ! isset( $sources[ $h ] ) || ! is_array( $sources[ $h ] ) ) {
				continue;
			}
			$current = (array) ( $map[ $id ] ?? array() );
			foreach ( $sources[ $h ] as $th => $original ) {
				$key = Settings::title_key( (string) $original );
				$new = sanitize_text_field( (string) ( $posted[ $h ][ $th ] ?? '' ) );
				if ( '' === $new || Settings::title_key( $new ) === $key ) {
					unset( $current[ $key ] );
				} else {
					$current[ $key ] = $new;
				}
			}
			if ( array() === $current ) {
				unset( $map[ $id ] );
			} else {
				$map[ $id ] = $current;
			}
		}
		$this->settings->set( array( 'renames' => $map ) );
	}

	/**
	 * Collapsible "Rename events" list: every distinct title of the calendar with a field
	 * for the wording shown on the site (handy for translating a holiday calendar).
	 */
	private function rename_box( string $calendar_id ): string {
		$titles = $this->store->titles_for( $calendar_id );
		if ( array() === $titles ) {
			return '';
		}
		$h       = md5( $calendar_id );
		$map     = (array) ( ( (array) $this->settings->get( 'renames' ) )[ $calendar_id ] ?? array() );
		$renamed = 0;
		$rows    = '';
		foreach ( $titles as $title ) {
			$th    = md5( $title );
			$value = (string) ( $map[ Settings::title_key( $title ) ] ?? '' );
			if ( '' !== $value ) {
				++$renamed;
			}
			$rows .= sprintf(
				'<tr><td>%1$s<input type="hidden" name="rename_src[%2$s][%3$s]" value="%4$s"></td><td><input type="text" name="rename[%2$s][%3$s]" value="%5$s" placeholder="%4$s" class="regular-text" aria-label="%6$s"></td></tr>',
				esc_html( $title ),
				esc_attr( $h ),
				esc_attr( $th ),
				esc_attr( $title ),
				esc_attr( $value ),
				/* translators: %s: original event title. */
				esc_attr( sprintf( __( 'Show “%s” on the site as', 'steady-calendar' ), $title ) )
			);
		}
		$summary = __( 'Rename events', 'steady-calendar' );
		if ( $renamed > 0 ) {
			/* translators: %d: number of renamed titles. */
			$summary .= ' · ' . sprintf( _n( '%d renamed', '%d renamed', $renamed, 'steady-calendar' ), $renamed );
		}
		return '<details class="steady-cal-renames"><summary>' . esc_html( $summary ) . '</summary>'
			. '<p class="description">' . esc_html__( 'Leave a field empty to keep the original title. Useful to translate a holiday calendar for a language version of the site, or to shorten long titles. Applies everywhere this calendar is shown.', 'steady-calendar' ) . '</p>'
			. '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Title in the calendar', 'steady-calendar' ) . '</th><th>' . esc_html__( 'Shown on the site as', 'steady-calendar' ) . '</th></tr></thead><tbody>'
			. $rows . '</tbody></table></details>';
	}

	private function privacy_select( string $calendar_id ): string {
		$current = $this->settings->privacy( $calendar_id );
		$labels  = array(
			'full'   => __( 'Show events', 'steady-calendar' ),
			'busy'   => __( 'Only “Busy”, no details', 'steady-calendar' ),
			'hidden' => __( 'Hidden — only blocks free slots', 'steady-calendar' ),
		);
		$html = sprintf(
			'<select name="privacy[%s]" class="steady-cal-privacy" aria-label="%s">',
			esc_attr( md5( $calendar_id ) ),
			esc_attr__( 'What visitors see', 'steady-calendar' )
		);
		foreach ( $labels as $value => $label ) {
			$html .= sprintf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		return $html . '</select>';
	}

	private function render_feeds(): void {
		$feeds = $this->feeds->all();
		$state = $this->feeds->state();

		echo '<section class="steady-cal-card" id="steady-cal-feeds">';
		echo '<h2>' . esc_html__( 'Calendar links (iCal)', 'steady-calendar' ) . '</h2>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'Show any calendar that offers an iCal / ICS / webcal link: Outlook, Apple iCloud, Airbnb, Booking.com, Teamup, public holidays — or Google’s “secret address in iCal format” without any Google Cloud setup. Links are stored encrypted and checked for changes every 15 minutes.', 'steady-calendar' ) . '</p>';

		if ( array() !== $feeds ) {
			printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
			$this->hidden_fields( 'save_feeds' );
			echo '<table class="widefat striped steady-cal-feeds"><thead><tr>';
			echo '<th scope="col">' . esc_html__( 'Name', 'steady-calendar' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'Status', 'steady-calendar' ) . '</th>';
			echo '<th scope="col">' . esc_html__( 'What visitors see', 'steady-calendar' ) . '</th>';
			echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Remove', 'steady-calendar' ) . '</span></th>';
			echo '</tr></thead><tbody>';
			foreach ( $feeds as $id => $feed ) {
				$entry = $state[ $id ] ?? array();
				$host  = (string) wp_parse_url( $feed['url'], PHP_URL_HOST );
				printf(
					'<tr><td><input type="color" name="feed_colors[%2$s]" value="%1$s" class="steady-cal-color-input" aria-label="%10$s"> <input type="text" name="feed_names[%2$s]" value="%3$s" class="regular-text" aria-label="%4$s"><br><span class="steady-cal-muted">%5$s</span>%9$s</td><td>%6$s</td><td>%7$s</td><td><button type="submit" name="remove_feed" value="%2$s" class="button-link button-link-delete">%8$s</button></td></tr>',
					esc_attr( sanitize_hex_color( $feed['color'] ) ?: '#999' ),
					esc_attr( (string) $id ),
					esc_attr( $feed['name'] ),
					esc_attr__( 'Name', 'steady-calendar' ),
					esc_html( $host ),
					$this->calendar_sync_note( $entry ) . ( ! empty( $entry['truncated'] ) ? ' <span class="steady-cal-muted steady-cal-note">' . esc_html__( 'Very large calendar: only the first 5000 events are shown.', 'steady-calendar' ) . '</span>' : '' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in calendar_sync_note().
					$this->privacy_select( Feeds::calendar_id( (string) $id ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in privacy_select().
					esc_html__( 'Remove', 'steady-calendar' ),
					$this->rename_box( Feeds::calendar_id( (string) $id ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rename_box().
					esc_attr__( 'Colour', 'steady-calendar' )
				);
			}
			echo '</tbody></table>';
			submit_button( __( 'Save changes', 'steady-calendar' ), 'secondary', 'submit', false );
			echo '</form>';
		}

		if ( array() !== $feeds && ! $this->settings->is_connected() ) {
			$this->action_button( 'sync_now', __( 'Check all links now', 'steady-calendar' ) );
		}

		printf( '<form method="post" action="%s" class="steady-cal-add-feed">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( 'add_feed' );
		echo '<h3>' . esc_html__( 'Add a calendar link', 'steady-calendar' ) . '</h3>';
		printf(
			'<p><label for="steady-cal-feed-url">%s</label><br><input type="url" id="steady-cal-feed-url" name="feed_url" class="large-text code" placeholder="webcal://… / https://….ics" required spellcheck="false" autocomplete="off"></p>',
			esc_html__( 'iCal link', 'steady-calendar' )
		);
		printf(
			'<p><label for="steady-cal-feed-name">%s</label><br><input type="text" id="steady-cal-feed-name" name="feed_name" class="regular-text" placeholder="%s"></p>',
			esc_html__( 'Name (optional)', 'steady-calendar' ),
			esc_attr__( 'Taken from the calendar if empty', 'steady-calendar' )
		);
		submit_button( __( 'Add calendar', 'steady-calendar' ), 'primary', 'submit', false );
		echo '</form>';

		echo '<details class="steady-cal-help"><summary>' . esc_html__( 'Where do I find the iCal link?', 'steady-calendar' ) . '</summary><ul>';
		$help = array(
			__( 'Google Calendar: Settings → click the calendar → “Integrate calendar” → “Secret address in iCal format” (private calendars) or “Public address in iCal format”.', 'steady-calendar' ),
			__( 'Outlook.com / Microsoft 365: Settings → Calendar → Shared calendars → Publish a calendar → copy the ICS link.', 'steady-calendar' ),
			__( 'Apple iCloud: in the Calendar app, share the calendar as a “Public Calendar” and copy the webcal:// link.', 'steady-calendar' ),
			__( 'Airbnb: Calendar → Availability → Connect calendars → Export calendar. Booking.com: Rates & Availability → Sync calendars → Export.', 'steady-calendar' ),
		);
		foreach ( $help as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></details>';
		echo '</section>';
	}

	/*
	 * ------------------------------------------------------------------
	 * Free slots
	 * ------------------------------------------------------------------
	 */

	public function action_save_availability(): void {
		$this->guard( 'save_availability' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$post  = map_deep( (array) wp_unslash( $_POST['av'] ?? array() ), 'sanitize_textarea_field' );
		$hours = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$hours[ $day ] = array();
			foreach ( array( 0, 1 ) as $i ) {
				$from = (string) ( $post['hours'][ $day ][ $i ][0] ?? '' );
				$to   = (string) ( $post['hours'][ $day ][ $i ][1] ?? '' );
				if ( '' !== $from && '' !== $to ) {
					$hours[ $day ][] = array( $from, $to );
				}
			}
		}
		$post['hours'] = $hours;
		$this->settings->set( array( 'availability' => Availability::sanitize( $post ) ) );
		update_option( Frontend::AV_USED_OPTION, 1, true );
		$this->finish( 'success', __( 'Free-slot settings saved.', 'steady-calendar' ) );
	}

	private function render_availability(): void {
		if ( array() === $this->settings->source_ids() ) {
			return;
		}
		$av = $this->availability->options();

		echo '<section class="steady-cal-card" id="steady-cal-availability">';
		echo '<h2>' . esc_html__( 'Free slots', 'steady-calendar' ) . '</h2>';
		echo '<p>' . wp_kses(
			__( 'Show visitors when you are free instead of what you are doing: add the <strong>Steady Calendar</strong> block and choose “Free slots”, or use <code>[steady_calendar mode="availability"]</code>. Visitors see only free times — never your events — and send a request with one click. Calendars set to “Hidden” still block time here.', 'steady-calendar' ),
			array(
				'strong' => array(),
				'code'   => array(),
			)
		) . '</p>';

		printf( '<form method="post" action="%s" class="steady-cal-av-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( 'save_availability' );

		echo '<h3>' . esc_html__( 'Working hours', 'steady-calendar' ) . '</h3>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'Leave a day empty if you do not take bookings that day. The second range is optional (for example, after a lunch break). Times are in the site’s time zone.', 'steady-calendar' ) . '</p>';
		echo '<table class="form-table steady-cal-hours" role="presentation"><tbody>';
		$monday = strtotime( 'monday this week', time() );
		for ( $day = 1; $day <= 7; $day++ ) {
			$ranges = $av['hours'][ $day ] ?? array();
			printf( '<tr><th scope="row">%s</th><td>', esc_html( wp_date( 'l', $monday + ( $day - 1 ) * DAY_IN_SECONDS ) ) );
			foreach ( array( 0, 1 ) as $i ) {
				printf(
					'<span class="steady-cal-range"><input type="time" name="av[hours][%1$d][%2$d][0]" value="%3$s" aria-label="%5$s"> – <input type="time" name="av[hours][%1$d][%2$d][1]" value="%4$s" aria-label="%6$s"></span>',
					(int) $day,
					(int) $i,
					esc_attr( (string) ( $ranges[ $i ][0] ?? '' ) ),
					esc_attr( (string) ( $ranges[ $i ][1] ?? '' ) ),
					esc_attr__( 'From', 'steady-calendar' ),
					esc_attr__( 'To', 'steady-calendar' )
				);
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Slots', 'steady-calendar' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		$numbers = array(
			'slot'   => array( __( 'Length of a slot', 'steady-calendar' ), __( 'minutes', 'steady-calendar' ), 10, 720, '' ),
			'step'   => array( __( 'New slot starts every', 'steady-calendar' ), __( 'minutes (0 = right after the previous one)', 'steady-calendar' ), 0, 720, '' ),
			'buffer' => array( __( 'Free time around busy events', 'steady-calendar' ), __( 'minutes before and after', 'steady-calendar' ), 0, 240, '' ),
			'notice' => array( __( 'Earliest booking', 'steady-calendar' ), __( 'hours from now', 'steady-calendar' ), 0, 1440, '' ),
			'days'   => array( __( 'Show free slots for', 'steady-calendar' ), __( 'days ahead', 'steady-calendar' ), 1, Availability::MAX_DAYS, '' ),
		);
		foreach ( $numbers as $key => $def ) {
			printf(
				'<tr><th scope="row"><label for="sc-av-%1$s">%2$s</label></th><td><input type="number" id="sc-av-%1$s" name="av[%1$s]" value="%3$d" min="%4$d" max="%5$d" class="small-text"> %6$s</td></tr>',
				esc_attr( $key ),
				esc_html( $def[0] ),
				(int) $av[ $key ],
				(int) $def[2],
				(int) $def[3],
				esc_html( $def[1] )
			);
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'How visitors send a request', 'steady-calendar' ) . '</h3>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'Fill in one or more. The visitor picks a slot and gets a ready message with the date and time.', 'steady-calendar' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$fields = array(
			'email'     => array( __( 'E-mail', 'steady-calendar' ), 'email', 'you@example.com', '' ),
			'whatsapp'  => array( 'WhatsApp', 'tel', '+36 30 123 4567', __( 'Phone number with country code.', 'steady-calendar' ) ),
			'telegram'  => array( 'Telegram', 'text', '@username', __( 'Telegram does not let websites pre-fill a message, so the text is copied for the visitor to paste.', 'steady-calendar' ) ),
			'instagram' => array( 'Instagram', 'text', '@username', __( 'Opens a direct message; the text is copied for the visitor to paste.', 'steady-calendar' ) ),
			'url'       => array( __( 'Own booking link', 'steady-calendar' ), 'url', 'https://…', __( 'Optional placeholders: {date} {time} {start} {end}.', 'steady-calendar' ) ),
		);
		foreach ( $fields as $key => $def ) {
			printf(
				'<tr><th scope="row"><label for="sc-av-%1$s">%2$s</label></th><td><input type="%3$s" id="sc-av-%1$s" name="av[%1$s]" value="%4$s" class="regular-text" placeholder="%5$s">%6$s</td></tr>',
				esc_attr( $key ),
				esc_html( $def[0] ),
				esc_attr( $def[1] ),
				esc_attr( (string) $av[ $key ] ),
				esc_attr( $def[2] ),
				'' !== $def[3] ? '<p class="description">' . esc_html( $def[3] ) . '</p>' : ''
			);
		}
		printf(
			'<tr><th scope="row"><label for="sc-av-message">%s</label></th><td><textarea id="sc-av-message" name="av[message]" rows="3" class="large-text" placeholder="%s">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Message text', 'steady-calendar' ),
			/* translators: {date} and {time} are placeholders; keep them as they are. */
			esc_attr__( 'Hello! I would like to book {date}, {time}. Is this time still free?', 'steady-calendar' ),
			esc_textarea( (string) $av['message'] ),
			esc_html__( '{date} and {time} are replaced with the chosen slot. Leave empty to use a ready-made text in the language of each page.', 'steady-calendar' )
		);
		echo '</tbody></table>';

		submit_button( __( 'Save free-slot settings', 'steady-calendar' ) );
		echo '</form></section>';
	}

	/*
	 * ------------------------------------------------------------------
	 * E-mail alerts
	 * ------------------------------------------------------------------
	 */

	public function action_save_alerts(): void {
		$this->guard( 'save_alerts' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$email = sanitize_email( wp_unslash( $_POST['alert_email'] ?? '' ) );
		$on    = ! empty( $_POST['alert_enabled'] );
		// phpcs:enable
		$this->settings->set(
			array(
				'alerts' => array(
					'enabled' => $on,
					'email'   => $email,
				),
			)
		);
		$this->finish( 'success', $on ? __( 'Alert settings saved.', 'steady-calendar' ) : __( 'Alerts are off. Problems are still shown on this page.', 'steady-calendar' ) );
	}

	public function action_test_alert(): void {
		$this->guard( 'test_alert' );
		$result = $this->alerts->send_test();
		/* translators: %s: e-mail address. */
		$this->finish( true === $result ? 'success' : 'error', true === $result ? sprintf( __( 'Test e-mail sent to %s. If it does not arrive within a few minutes, check the spam folder or set up an SMTP plugin.', 'steady-calendar' ), $this->alerts->recipient() ) : (string) $result );
	}

	private function render_alerts(): void {
		if ( array() === $this->settings->source_ids() && ! $this->settings->has_credentials() ) {
			return;
		}
		$opts     = $this->alerts->options();
		$problems = $this->alerts->problems();

		echo '<section class="steady-cal-card" id="steady-cal-alerts">';
		echo '<h2>' . esc_html__( 'E-mail alerts', 'steady-calendar' ) . '</h2>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'Get one e-mail when the calendar on your site stops updating — the Google connection is lost, a calendar link fails for over an hour, or automatic checks stop running — and one when it works again.', 'steady-calendar' ) . '</p>';
		if ( array() === $problems ) {
			echo '<p>' . esc_html__( 'Right now: no problems.', 'steady-calendar' ) . '</p>';
		} else {
			echo '<p><strong>' . esc_html__( 'Right now:', 'steady-calendar' ) . '</strong></p><ul class="steady-cal-problems">';
			foreach ( $problems as $message ) {
				echo '<li class="steady-cal-error">' . esc_html( $message ) . '</li>';
			}
			echo '</ul>';
		}

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( 'save_alerts' );
		printf(
			'<p><label><input type="checkbox" name="alert_enabled" value="1" %s> %s</label></p>',
			checked( $opts['enabled'], true, false ),
			esc_html__( 'Send e-mail alerts', 'steady-calendar' )
		);
		printf(
			'<p><label for="steady-cal-alert-email">%s</label><br><input type="email" id="steady-cal-alert-email" name="alert_email" value="%s" class="regular-text" placeholder="%s"></p>',
			esc_html__( 'Send to', 'steady-calendar' ),
			esc_attr( $opts['email'] ),
			esc_attr( (string) get_option( 'admin_email' ) )
		);
		submit_button( __( 'Save', 'steady-calendar' ), 'secondary', 'submit', false );
		echo '</form>';
		$this->action_button( 'test_alert', __( 'Send a test e-mail', 'steady-calendar' ) );
		echo '</section>';
	}

	public function action_save_display(): void {
		$this->guard( 'save_display' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$post  = wp_unslash( $_POST );
		$views = array_values( array_intersect( array_keys( Frontend::VIEWS ), (array) ( $post['views'] ?? array() ) ) );
		// phpcs:enable

		$display = array(
			'view'         => sanitize_key( (string) ( $post['view'] ?? 'month' ) ),
			'views'        => $views,
			'event_colors' => 'google' === ( $post['event_colors'] ?? '' ) ? 'google' : 'theme',
			'show_details' => ! empty( $post['show_details'] ),
			'mobile_list'  => ! empty( $post['mobile_list'] ),
			'formats'      => 'site' === ( $post['formats'] ?? '' ) ? 'site' : 'language',
			'grid_start'   => Frontend::clock( (string) ( $post['grid_start'] ?? '' ), '00:00' ),
			'grid_end'     => Frontend::clock( (string) ( $post['grid_end'] ?? '' ), '24:00' ),
			'grid_step'    => (int) ( $post['grid_step'] ?? 30 ),
			'appearance'   => Appearance::sanitize( (array) ( $post['appearance'] ?? array() ) ),
			'custom_css'   => Appearance::sanitize_css( (string) ( $post['custom_css'] ?? '' ) ),
			'schema'       => ! empty( $post['schema'] ),
			'schema_place' => sanitize_text_field( (string) ( $post['schema_place'] ?? '' ) ),
			'legend'       => ! empty( $post['legend'] ),
		);
		$this->settings->set( array( 'display' => $display ) );
		$this->finish( 'success', __( 'Display settings saved. Calendars on the site use them unless a block overrides them.', 'steady-calendar' ) );
	}

	/**
	 * Theme palette as hex values for the colour pickers.
	 *
	 * @return string[]
	 */
	private static function theme_palette_hex(): array {
		if ( ! function_exists( 'wp_get_global_settings' ) ) {
			return array();
		}
		$out = array();
		foreach ( array( 'theme', 'default' ) as $origin ) {
			$palette = wp_get_global_settings( array( 'color', 'palette', $origin ) );
			foreach ( is_array( $palette ) ? $palette : array() as $entry ) {
				$hex = sanitize_hex_color( (string) ( $entry['color'] ?? '' ) );
				if ( $hex ) {
					$out[] = $hex;
				}
			}
			if ( array() !== $out ) {
				break;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 12 );
	}

	private function render_display(): void {
		if ( array() === $this->settings->source_ids() ) {
			return;
		}
		$opts      = $this->frontend->display_options();
		$look      = $opts['appearance'];
		$schema    = Appearance::schema();

		echo '<section class="steady-cal-card" id="steady-cal-display">';
		echo '<h2>' . esc_html__( 'Show on your site', 'steady-calendar' ) . '</h2>';

		echo '<p>' . wp_kses(
			__( 'In the block editor, add the <strong>Steady Calendar</strong> block — every option below can be changed per block in its sidebar. Elsewhere use the shortcode <code>[steady_calendar]</code>.', 'steady-calendar' ),
			array( 'strong' => array(), 'code' => array() )
		) . '</p>';

		echo '<details class="steady-cal-shortcodes"><summary>' . esc_html__( 'Shortcode examples and calendar keys', 'steady-calendar' ) . '</summary>';
		echo '<ul>';
		foreach ( $this->settings->source_ids() as $id ) {
			printf(
				'<li>%s: <code>[steady_calendar calendars="%s"]</code></li>',
				esc_html( $this->settings->source_info( $id )['name'] ),
				esc_html( Event_Store::public_key( $id ) )
			);
		}
		echo '</ul><p class="steady-cal-muted">' . esc_html__( 'Any appearance option can be added to the shortcode, for example:', 'steady-calendar' ) . ' <code>[steady_calendar view="list" event_style="soft" radius="0" accent="#8b1e1e"]</code></p></details>';

		printf( '<form method="post" action="%s" class="steady-cal-display-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( 'save_display' );

		// --- Behaviour ---
		echo '<h3>' . esc_html__( 'Views and content', 'steady-calendar' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		$view_labels = array(
			'month' => __( 'Month', 'steady-calendar' ),
			'week'  => __( 'Week', 'steady-calendar' ),
			'day'   => __( 'Day', 'steady-calendar' ),
			'list'  => __( 'List', 'steady-calendar' ),
		);
		echo '<tr><th scope="row">' . esc_html__( 'Starting view', 'steady-calendar' ) . '</th><td><select name="view">';
		foreach ( $view_labels as $key => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $opts['view'], $key, false ), esc_html( $label ) );
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Views visitors can switch to', 'steady-calendar' ) . '</th><td><fieldset>';
		foreach ( $view_labels as $key => $label ) {
			printf( '<label class="steady-cal-inline-check"><input type="checkbox" name="views[]" value="%s" %s> %s</label>', esc_attr( $key ), checked( in_array( $key, $opts['views'], true ), true, false ), esc_html( $label ) );
		}
		echo '</fieldset></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Event colours', 'steady-calendar' ) . '</th><td><fieldset>';
		printf( '<label class="steady-cal-inline-check"><input type="radio" name="event_colors" value="theme" %s> %s</label>', checked( 'theme', $opts['event_colors'], false ), esc_html__( 'Theme / settings colour', 'steady-calendar' ) );
		printf( '<label class="steady-cal-inline-check"><input type="radio" name="event_colors" value="google" %s> %s</label>', checked( 'google', $opts['event_colors'], false ), esc_html__( 'Colours from Google Calendar', 'steady-calendar' ) );
		printf(
			'<br><label><input type="checkbox" name="legend" value="1" %s> %s</label>',
			checked( $opts['legend'], true, false ),
			esc_html__( 'With calendar colours: show a legend under a calendar that combines several calendars (visitors can switch each one off)', 'steady-calendar' )
		);
		echo '</fieldset></td></tr>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="show_details" value="1" %s> %s</label><br><label><input type="checkbox" name="mobile_list" value="1" %s> %s</label></td></tr>',
			esc_html__( 'Details', 'steady-calendar' ),
			checked( $opts['show_details'], true, false ),
			esc_html__( 'Show location and description when a visitor opens an event (private events always show only “Busy”)', 'steady-calendar' ),
			checked( $opts['mobile_list'], true, false ),
			esc_html__( 'Switch to the list view on narrow screens (phones)', 'steady-calendar' )
		);
		$steps = array(
			15  => __( '15 minutes', 'steady-calendar' ),
			30  => __( '30 minutes', 'steady-calendar' ),
			60  => __( '1 hour', 'steady-calendar' ),
			120 => __( '2 hours', 'steady-calendar' ),
		);
		printf(
			'<tr><th scope="row">%s</th><td><label>%s <input type="time" name="grid_start" value="%s"></label> &nbsp; <label>%s <input type="text" name="grid_end" value="%s" size="5" pattern="([01]?\d|2[0-4]):[0-5]\d" placeholder="24:00"></label> &nbsp; <label>%s <select name="grid_step">',
			esc_html__( 'Day and week view', 'steady-calendar' ),
			esc_html__( 'From', 'steady-calendar' ),
			esc_attr( $opts['grid_start'] ),
			esc_html__( 'To', 'steady-calendar' ),
			esc_attr( $opts['grid_end'] ),
			esc_html__( 'Rows every', 'steady-calendar' )
		);
		foreach ( $steps as $min => $label ) {
			printf( '<option value="%d" %s>%s</option>', (int) $min, selected( $opts['grid_step'], $min, false ), esc_html( $label ) );
		}
		echo '</select></label><p class="description">' . esc_html__( 'Which hours the time grid shows and how they are divided. Events outside these hours are still listed in the month and list views.', 'steady-calendar' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Dates, times and week start', 'steady-calendar' ) . '</th><td><fieldset>';
		printf(
			'<label><input type="radio" name="formats" value="language" %s> %s</label><br>',
			checked( 'language', $opts['formats'], false ),
			esc_html__( 'Follow the language of the page (recommended for multilingual sites): month names, 24- or 12-hour clock and the first day of the week come from that language automatically', 'steady-calendar' )
		);
		printf(
			'<label><input type="radio" name="formats" value="site" %s> %s</label>',
			checked( 'site', $opts['formats'], false ),
			esc_html__( 'Use the time format and “Week Starts On” from Settings → General for every language', 'steady-calendar' )
		);
		echo '</fieldset></td></tr>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="schema" value="1" %s> %s</label><p><label for="sc-schema-place">%s</label><br><input type="text" id="sc-schema-place" name="schema_place" value="%s" class="regular-text" placeholder="%s"></p></td></tr>',
			esc_html__( 'Search engines', 'steady-calendar' ),
			checked( $opts['schema'], true, false ),
			esc_html__( 'Describe upcoming events to Google and other search engines (Schema.org “Event”), so they can appear in search results. Only events whose calendar is set to “Show events” and that are not private.', 'steady-calendar' ),
			esc_html__( 'Address used when an event has no location', 'steady-calendar' ),
			esc_attr( $opts['schema_place'] ),
			esc_attr__( 'e.g. studio address', 'steady-calendar' )
		);
		echo '</tbody></table>';

		// --- Colours ---
		echo '<h3>' . esc_html__( 'Colours', 'steady-calendar' ) . '</h3>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'Leave a colour empty to take it from your theme automatically. Swatches are your theme’s palette.', 'steady-calendar' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$colour_labels = array(
			'accent'        => __( 'Accent', 'steady-calendar' ),
			'event_bg'      => __( 'Event background', 'steady-calendar' ),
			'event_text'    => __( 'Event text', 'steady-calendar' ),
			'button_bg'     => __( 'Buttons', 'steady-calendar' ),
			'button_text'   => __( 'Button text', 'steady-calendar' ),
			'today_bg'      => __( 'Today highlight', 'steady-calendar' ),
			'grid_color'    => __( 'Grid lines', 'steady-calendar' ),
			'surface'       => __( 'Calendar background', 'steady-calendar' ),
			'heading_color' => __( 'Title', 'steady-calendar' ),
		);
		foreach ( $colour_labels as $key => $label ) {
			$value = (string) ( $look[ $key ] ?? '' );
			printf(
				'<tr><th scope="row"><label for="sc-%1$s">%2$s</label></th><td><input type="text" id="sc-%1$s" name="appearance[%1$s]" value="%3$s" class="steady-cal-color" data-default-color="" placeholder="%4$s"></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $value ),
				esc_attr__( 'automatic', 'steady-calendar' )
			);
		}
		echo '</tbody></table>';

		// --- Typography, shape, toolbar ---
		$choices = array(
			'heading_font'  => array( __( 'Title font', 'steady-calendar' ), array( 'heading' => __( 'Same as theme headings', 'steady-calendar' ), 'body' => __( 'Same as body text', 'steady-calendar' ) ) ),
			'title_size'    => array( __( 'Title size', 'steady-calendar' ), array( 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL' ) ),
			'event_size'    => array( __( 'Event text size', 'steady-calendar' ), array( 's' => 'S', 'm' => 'M', 'l' => 'L' ) ),
			'uppercase'     => array( __( 'Button text', 'steady-calendar' ), array( 'no' => _x( 'Normal', 'text case', 'steady-calendar' ), 'yes' => __( 'UPPERCASE', 'steady-calendar' ) ) ),
			'event_style'   => array( __( 'Event style', 'steady-calendar' ), array( 'filled' => __( 'Filled', 'steady-calendar' ), 'soft' => __( 'Soft tint', 'steady-calendar' ), 'outline' => __( 'Outline', 'steady-calendar' ), 'dot' => __( 'Dot', 'steady-calendar' ) ) ),
			'button_style'  => array( __( 'Button style', 'steady-calendar' ), array( 'filled' => __( 'Filled', 'steady-calendar' ), 'outline' => __( 'Outline', 'steady-calendar' ), 'text' => __( 'Text only', 'steady-calendar' ) ) ),
			'grid'          => array( __( 'Grid lines', 'steady-calendar' ), array( 'full' => __( 'Full grid', 'steady-calendar' ), 'horizontal' => __( 'Horizontal only', 'steady-calendar' ), 'none' => __( 'No lines (tiles)', 'steady-calendar' ) ) ),
			'density'       => array( __( 'Spacing', 'steady-calendar' ), array( 'compact' => __( 'Compact', 'steady-calendar' ), 'normal' => _x( 'Normal', 'spacing', 'steady-calendar' ), 'roomy' => __( 'Roomy', 'steady-calendar' ) ) ),
			'shadow'        => array( __( 'Shadow', 'steady-calendar' ), array( 'none' => __( 'None', 'steady-calendar' ), 'soft' => __( 'Soft card', 'steady-calendar' ) ) ),
			'toolbar'       => array( __( 'Toolbar layout', 'steady-calendar' ), array( 'centered' => __( 'Title in the centre', 'steady-calendar' ), 'title-left' => __( 'Title on the left', 'steady-calendar' ) ) ),
			'today_button'  => array( __( '“Today” button', 'steady-calendar' ), array( 'yes' => __( 'Show', 'steady-calendar' ), 'no' => __( 'Hide', 'steady-calendar' ) ) ),
			'view_switcher' => array( __( 'View switcher', 'steady-calendar' ), array( 'yes' => __( 'Show', 'steady-calendar' ), 'no' => __( 'Hide', 'steady-calendar' ) ) ),
			'weekends'      => array( __( 'Weekends', 'steady-calendar' ), array( 'yes' => __( 'Show', 'steady-calendar' ), 'no' => __( 'Hide', 'steady-calendar' ) ) ),
			'week_numbers'  => array( __( 'Week numbers', 'steady-calendar' ), array( 'no' => __( 'Hide', 'steady-calendar' ), 'yes' => __( 'Show', 'steady-calendar' ) ) ),
			'month_times'   => array( __( 'Times in month view', 'steady-calendar' ), array( 'yes' => __( 'Show', 'steady-calendar' ), 'no' => __( 'Hide', 'steady-calendar' ) ) ),
		);
		$defaults = Appearance::defaults();

		echo '<h3>' . esc_html__( 'Typography, shape and toolbar', 'steady-calendar' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		foreach ( $choices as $key => $def ) {
			if ( ! isset( $schema[ $key ] ) ) {
				continue;
			}
			$current = (string) ( $look[ $key ] ?? $defaults[ $key ] );
			printf( '<tr><th scope="row"><label for="sc-%1$s">%2$s</label></th><td><select id="sc-%1$s" name="appearance[%1$s]">', esc_attr( $key ), esc_html( $def[0] ) );
			foreach ( $def[1] as $value => $label ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $value ), selected( $current, (string) $value, false ), esc_html( $label ) );
			}
			echo '</select></td></tr>';
		}
		printf(
			'<tr><th scope="row"><label for="sc-radius">%s</label></th><td><input type="range" id="sc-radius" name="appearance[radius]" min="0" max="32" value="%d" oninput="this.nextElementSibling.value=this.value + \' px\'"> <output>%d px</output></td></tr>',
			esc_html__( 'Corner radius', 'steady-calendar' ),
			(int) ( $look['radius'] ?? $defaults['radius'] ),
			(int) ( $look['radius'] ?? $defaults['radius'] )
		);
		echo '</tbody></table>';

		// --- Custom CSS ---
		echo '<h3>' . esc_html__( 'Custom CSS', 'steady-calendar' ) . '</h3>';
		echo '<p class="steady-cal-muted">' . wp_kses(
			__( 'For fine-tuning. Loaded only on pages with a calendar. Useful selectors: <code>.steady-calendar</code>, <code>.fc-toolbar-title</code>, <code>.fc-event</code>, <code>.fc-day-today</code>, <code>.steady-calendar__dialog</code>. Variables: <code>--steady-accent</code>, <code>--steady-radius</code>.', 'steady-calendar' ),
			array( 'code' => array() )
		) . '</p>';
		printf( '<textarea name="custom_css" rows="6" class="large-text code" spellcheck="false">%s</textarea>', esc_textarea( $opts['custom_css'] ) );

		submit_button( __( 'Save display settings', 'steady-calendar' ) );
		echo '</form></section>';
	}

	public function action_push_retry(): void {
		$this->guard( 'push_retry' );
		$this->push->maintain( true );
		$error = (string) $this->push->state()['error'];
		$this->finish( '' === $error ? 'success' : 'warning', '' === $error ? __( 'Instant updates are on.', 'steady-calendar' ) : $error );
	}

	/**
	 * One-line, human summary of a sync run.
	 */
	private function sync_summary( array $sync ): string {
		if ( ! $sync['ran'] ) {
			return implode( ' ', $sync['errors'] );
		}
		$message = sprintf(
			/* translators: %d: number of events. */
			_n( 'Synced: %d event in the local copy.', 'Synced: %d events in the local copy.', (int) $sync['events'], 'steady-calendar' ),
			(int) $sync['events']
		);
		if ( array() !== $sync['errors'] ) {
			$message .= ' ' . __( 'Problems:', 'steady-calendar' ) . ' ' . implode( ' · ', $sync['errors'] );
		}
		return $message;
	}

	/*
	 * ------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------
	 */

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}

		echo '<div class="wrap steady-cal">';
		echo '<h1>' . esc_html__( 'Steady Calendar', 'steady-calendar' ) . '</h1>';

		$this->render_notice();
		$this->render_sources();
		$s = $this->settings;
		if ( $s->has_credentials() || $s->secrets_unreadable() || '' !== (string) $s->get( 'refresh_token' ) ) {
			$this->render_status();
		}
		$this->render_calendars();
		$this->render_feeds();
		$this->render_upcoming();
		$this->render_display();
		$this->render_availability();
		$this->render_alerts();
		$this->render_credentials();

		echo '</div>';
	}

	/**
	 * Two ways to bring a calendar in, side by side: a link (quick) or a Google account (live).
	 */
	private function render_sources(): void {
		$s         = $this->settings;
		$feeds     = (array) $s->get( 'feeds' );
		$connected = $s->is_connected() && '' !== (string) $s->get( 'refresh_token' );

		echo '<section class="steady-cal-card steady-cal-sources">';
		echo '<h2>' . esc_html__( 'Connect a calendar', 'steady-calendar' ) . '</h2>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'Choose one way or use both: calendars from all sources can be shown together.', 'steady-calendar' ) . '</p>';
		echo '<div class="steady-cal-source-grid">';

		// Option 1: link.
		echo '<div class="steady-cal-source' . ( array() !== $feeds ? ' is-on' : '' ) . '">';
		echo '<h3>' . esc_html__( 'By link (iCal)', 'steady-calendar' ) . '</h3>';
		echo '<p>' . esc_html__( 'Quickest: copy the iCal link of any calendar — Google, Outlook, Apple iCloud, Airbnb, Booking.com — and paste it. No setup, no account access. Changes appear within 15 minutes.', 'steady-calendar' ) . '</p>';
		echo '<p class="steady-cal-source-state">' . esc_html(
			array() === $feeds
				? __( 'No links yet.', 'steady-calendar' )
				/* translators: %d: number of calendar links. */
				: sprintf( _n( '%d link connected.', '%d links connected.', count( $feeds ), 'steady-calendar' ), count( $feeds ) )
		) . '</p>';
		printf( '<a class="button %s" href="#steady-cal-feed-url" data-focus="steady-cal-feed-url">%s</a>', array() === $feeds ? 'button-primary' : '', esc_html__( 'Add a calendar link', 'steady-calendar' ) );
		echo '</div>';

		// Option 2: Google account.
		echo '<div class="steady-cal-source' . ( $connected ? ' is-on' : '' ) . '">';
		echo '<h3>' . esc_html__( 'Google account', 'steady-calendar' ) . '</h3>';
		echo '<p>' . esc_html__( 'Direct connection: changes appear on the site within seconds, and private calendars work without sharing a secret link. Needs a one-time Google Cloud setup (about 10 minutes).', 'steady-calendar' ) . '</p>';
		if ( $connected ) {
			/* translators: %s: Google account e-mail. */
			echo '<p class="steady-cal-source-state">' . esc_html( sprintf( __( 'Connected: %s', 'steady-calendar' ), (string) $s->get( 'account' ) ) ) . '</p>';
			printf( '<a class="button" href="#steady-cal-google">%s</a>', esc_html__( 'Google settings', 'steady-calendar' ) );
		} elseif ( $s->has_credentials() && ! $s->secrets_unreadable() ) {
			echo '<p class="steady-cal-source-state">' . esc_html__( 'Not connected.', 'steady-calendar' ) . '</p>';
			$this->action_button( 'connect', __( 'Connect Google account', 'steady-calendar' ), array() === $feeds ? 'primary' : 'secondary' );
		} else {
			echo '<p class="steady-cal-source-state">' . esc_html__( 'Not connected.', 'steady-calendar' ) . '</p>';
			printf( '<a class="button" href="#steady-cal-google-setup" data-open="steady-cal-google-setup">%s</a>', esc_html__( 'Set up Google connection', 'steady-calendar' ) );
		}
		echo '</div>';

		echo '</div></section>';
	}

	private function render_status(): void {
		$s          = $this->settings;
		$has_creds  = $s->has_credentials();
		$connected  = $s->is_connected();
		$reconnect  = (bool) $s->get( 'needs_reconnect' );
		$error      = (string) $s->get( 'last_error' );
		$error_at   = (int) $s->get( 'last_error_at' );
		$account    = (string) $s->get( 'account' );
		$since      = (int) $s->get( 'connected_at' );
		$unreadable = $s->secrets_unreadable();
		// "Lost" only makes sense if there was a connection to lose.
		$was_linked = '' !== (string) $s->get( 'refresh_token' );

		if ( $unreadable ) {
			// Checked on every page view, so a stale message from an earlier problem never hides the real cause.
			$error    = Google_Client::unreadable_message();
			$error_at = time();
		}

		if ( $unreadable || ( $reconnect && $was_linked ) ) {
			$state = 'bad';
			$title = __( 'Connection lost', 'steady-calendar' );
		} elseif ( ! $has_creds && array() !== (array) $s->get( 'feeds' ) ) {
			$state = 'idle';
			$title = __( 'Google account: not connected (optional)', 'steady-calendar' );
		} elseif ( ! $has_creds ) {
			$state = 'idle';
			$title = __( 'Not set up yet', 'steady-calendar' );
		} elseif ( ! $connected ) {
			$state = 'idle';
			$title = __( 'Not connected', 'steady-calendar' );
		} elseif ( '' !== $error ) {
			$state = 'warn';
			$title = __( 'Connected, with a recent problem', 'steady-calendar' );
		} elseif ( $this->calendars_with_errors() > 0 ) {
			$state = 'warn';
			$title = sprintf(
				/* translators: %d: number of calendars with sync problems. */
				_n( 'Connected, but %d calendar has a sync problem (see below)', 'Connected, but %d calendars have sync problems (see below)', $this->calendars_with_errors(), 'steady-calendar' ),
				$this->calendars_with_errors()
			);
		} else {
			$state = 'ok';
			$title = __( 'Connected', 'steady-calendar' );
		}

		printf( '<section class="steady-cal-status is-%s" id="steady-cal-google" aria-live="polite">', esc_attr( $state ) );
		printf( '<h2><span class="steady-cal-dot" aria-hidden="true"></span>%s</h2>', esc_html( $title ) );

		if ( $connected && '' !== $account ) {
			printf(
				'<p>%s</p>',
				sprintf(
					/* translators: 1: Google account email, 2: human-readable time span, e.g. "3 days". */
					esc_html__( 'Google account: %1$s · connected %2$s ago', 'steady-calendar' ),
					'<strong>' . esc_html( $account ) . '</strong>',
					esc_html( human_time_diff( $since ) )
				)
			);
		}

		if ( $connected && ! $reconnect ) {
			$this->render_sync_line();
			$this->render_push_line();
		}

		if ( '' !== $error ) {
			printf(
				'<p class="steady-cal-error">%s <span class="steady-cal-muted">(%s)</span></p>',
				esc_html( $error ),
				esc_html(
					sprintf(
						/* translators: %s: human-readable time span. */
						__( '%s ago', 'steady-calendar' ),
						human_time_diff( $error_at )
					)
				)
			);
		}

		if ( ! $has_creds && array() !== (array) $s->get( 'feeds' ) ) {
			echo '<p>' . esc_html__( 'Calendar links work without it. Connect Google only if you want live updates within seconds and private calendars without sharing a secret link — see “Google Cloud setup” below.', 'steady-calendar' ) . '</p>';
			echo '<div class="steady-cal-buttons">';
			$this->action_button( 'sync_now', __( 'Sync now', 'steady-calendar' ), 'primary' );
			echo '</div>';
		} elseif ( ! $has_creds ) {
			echo '<p>' . esc_html__( 'Either add a calendar link (iCal) below — quickest — or follow “Google Cloud setup” at the bottom to connect a Google account directly.', 'steady-calendar' ) . '</p>';
		} elseif ( $unreadable ) {
			echo '<p>' . esc_html__( 'Enter the Client Secret again in “Google Cloud setup” below, then reconnect.', 'steady-calendar' ) . '</p>';
		} elseif ( ! $connected || $reconnect ) {
			$this->action_button( 'connect', $reconnect && $was_linked ? __( 'Reconnect Google account', 'steady-calendar' ) : __( 'Connect Google account', 'steady-calendar' ), 'primary' );
		} else {
			echo '<div class="steady-cal-buttons">';
			if ( array() !== $s->source_ids() ) {
				$this->action_button( 'sync_now', __( 'Sync now', 'steady-calendar' ), 'primary' );
			}
			$this->action_button( 'refresh_calendars', __( 'Refresh calendar list', 'steady-calendar' ) );
			$this->action_button( 'connect', __( 'Reconnect', 'steady-calendar' ) );
			$this->action_button( 'disconnect', __( 'Disconnect', 'steady-calendar' ), 'link-delete' );
			echo '</div>';
		}

		echo '</section>';
	}

	private function render_calendars(): void {
		$calendars = (array) $this->settings->get( 'calendars' );
		if ( ! $this->settings->is_connected() || array() === $calendars ) {
			return;
		}
		$selected = (array) $this->settings->get( 'selected' );
		$fetched  = (int) $this->settings->get( 'calendars_fetched' );

		echo '<section class="steady-cal-card">';
		echo '<h2>' . esc_html__( 'Calendars to show', 'steady-calendar' ) . '</h2>';
		printf(
			'<p class="steady-cal-muted">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: human-readable time span. */
					__( 'List fetched from Google %s ago. Private calendars work too: only events from the calendars you tick here will ever be read.', 'steady-calendar' ),
					human_time_diff( $fetched )
				)
			)
		);

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( 'save_selection' );
		echo '<fieldset class="steady-cal-list"><legend class="screen-reader-text">' . esc_html__( 'Calendars', 'steady-calendar' ) . '</legend>';

		$sync_state = $this->sync->state()['calendars'];

		foreach ( $calendars as $id => $cal ) {
			$id       = (string) $id;
			$field_id = 'steady-cal-' . md5( $id );
			printf(
				'<div class="steady-cal-row"><label for="%1$s"><input type="checkbox" id="%1$s" name="calendars[]" value="%2$s" %3$s> <span class="steady-cal-swatch" style="background:%4$s" aria-hidden="true"></span> %5$s%6$s%7$s</label>%8$s%9$s</div>',
				esc_attr( $field_id ),
				esc_attr( $id ),
				checked( in_array( $id, $selected, true ), true, false ),
				esc_attr( sanitize_hex_color( (string) $cal['color'] ) ?: '#999' ),
				esc_html( (string) $cal['summary'] ),
				$cal['primary'] ? ' <span class="steady-cal-tag">' . esc_html__( 'main', 'steady-calendar' ) . '</span>' : '',
				in_array( $id, $selected, true ) ? $this->calendar_sync_note( $sync_state[ $id ] ?? array() ) : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in calendar_sync_note().
				$this->privacy_select( $id ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in privacy_select().
				in_array( $id, $selected, true ) ? $this->rename_box( $id ) : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rename_box().
			);
		}

		echo '</fieldset>';
		submit_button( __( 'Save selection', 'steady-calendar' ), 'primary', 'submit', false );
		echo '</form></section>';
	}

	private function render_sync_line(): void {
		$selected = (array) $this->settings->get( 'selected' );
		if ( array() === $selected ) {
			echo '<p class="steady-cal-muted">' . esc_html__( 'No calendars selected yet, so nothing is being synced.', 'steady-calendar' ) . '</p>';
			return;
		}

		$state = $this->sync->state();
		$total = 0;
		foreach ( $selected as $id ) {
			$total += (int) ( $state['calendars'][ $id ]['count'] ?? 0 );
		}
		$next = wp_next_scheduled( Sync::CRON_HOOK );

		$parts   = array();
		$parts[] = sprintf(
			/* translators: 1: number of events, 2: number of calendars. */
			__( '%1$s from %2$s', 'steady-calendar' ),
			sprintf( _n( '%d event', '%d events', $total, 'steady-calendar' ), $total ), // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
			sprintf( _n( '%d calendar', '%d calendars', count( $selected ), 'steady-calendar' ), count( $selected ) ) // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
		);
		$parts[] = $state['last_run']
			/* translators: %s: human-readable time span. */
			? sprintf( __( 'checked with Google %s ago', 'steady-calendar' ), human_time_diff( (int) $state['last_run'] ) )
			: __( 'not synced yet', 'steady-calendar' );
		if ( $next ) {
			$parts[] = $next > time()
				/* translators: %s: human-readable time span. */
				? sprintf( __( 'next automatic check in %s', 'steady-calendar' ), human_time_diff( time(), $next ) )
				: __( 'next automatic check is due (runs on the next site visit)', 'steady-calendar' );
		}

		echo '<p>' . esc_html__( 'Events:', 'steady-calendar' ) . ' ' . esc_html( implode( ' · ', $parts ) ) . '</p>';
	}

	private function render_push_line(): void {
		$selected = array_map( 'strval', (array) $this->settings->get( 'selected' ) );
		if ( array() === $selected ) {
			return;
		}
		$data      = $this->push->state();
		$supported = Push::supported();
		$fallback  = __( 'Changes are still picked up by the regular check every 15 minutes.', 'steady-calendar' );
		$label     = '<strong>' . esc_html__( 'Instant updates:', 'steady-calendar' ) . '</strong> ';

		if ( true !== $supported ) {
			printf(
				'<p>%s%s</p>',
				$label, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html(
					/* translators: 1: reason, 2: fallback note. */
					sprintf( __( 'off, because %1$s. %2$s', 'steady-calendar' ), (string) $supported, $fallback )
				)
			);
			return;
		}

		if ( '' !== (string) $data['error'] ) {
			$retry = (int) $data['retry_after'];
			printf(
				'<p>%s<span class="steady-cal-error">%s</span> <span class="steady-cal-muted">%s</span></p>',
				$label, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( (string) $data['error'] ),
				esc_html(
					( $retry > time()
						/* translators: %s: human-readable time span. */
						? sprintf( __( 'Next automatic attempt in %s.', 'steady-calendar' ), human_time_diff( time(), $retry ) ) . ' '
						: '' ) . $fallback
				)
			);
			$this->action_button( 'push_retry', __( 'Try instant updates again', 'steady-calendar' ) );
			return;
		}

		$active      = 0;
		$unsupported = 0;
		$next        = 0;
		foreach ( $selected as $id ) {
			$channel = $data['channels'][ $id ] ?? array();
			if ( ! empty( $channel['unsupported'] ) ) {
				++$unsupported;
			} elseif ( ! empty( $channel['id'] ) && (int) $channel['expires'] > time() ) {
				++$active;
				$renew = (int) $channel['expires'] - min( DAY_IN_SECONDS, intdiv( max( 0, (int) $channel['expires'] - (int) $channel['created'] ), 4 ) );
				$next  = 0 === $next ? $renew : min( $next, $renew );
			}
		}

		if ( 0 === $active && 0 === $unsupported ) {
			printf( '<p>%s%s</p>', $label, esc_html__( 'starting with the next check.', 'steady-calendar' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		$parts = array();
		if ( $active > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: number of calendars with instant updates, 2: number of selected calendars. */
				__( 'on for %1$d of %2$d calendars', 'steady-calendar' ),
				$active,
				count( $selected )
			);
			$parts[] = $data['last_notice']
				/* translators: %s: human-readable time span. */
				? sprintf( __( 'last change notice from Google %s ago', 'steady-calendar' ), human_time_diff( (int) $data['last_notice'] ) )
				: __( 'no change notices received yet', 'steady-calendar' );
			if ( $next > time() ) {
				/* translators: %s: human-readable time span. */
				$parts[] = sprintf( __( 'renewed automatically, next renewal in %s', 'steady-calendar' ), human_time_diff( time(), $next ) );
			}
		}
		if ( $unsupported > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of calendars. */
				_n( '%d calendar does not support instant updates (typical for holiday calendars) and is checked every 15 minutes', '%d calendars do not support instant updates (typical for holiday calendars) and are checked every 15 minutes', $unsupported, 'steady-calendar' ),
				$unsupported
			);
		}
		printf( '<p>%s%s</p>', $label, esc_html( implode( ' · ', $parts ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function calendars_with_errors(): int {
		$state = $this->sync->state()['calendars'];
		$count = 0;
		foreach ( (array) $this->settings->get( 'selected' ) as $id ) {
			if ( ! empty( $state[ $id ]['error'] ) ) {
				++$count;
			}
		}
		return $count;
	}

	private function calendar_sync_note( array $entry ): string {
		if ( ! empty( $entry['error'] ) ) {
			return ' <span class="steady-cal-error steady-cal-note">' . esc_html( (string) $entry['error'] ) . '</span>';
		}
		if ( empty( $entry['checked'] ) ) {
			return ' <span class="steady-cal-muted steady-cal-note">' . esc_html__( 'not synced yet', 'steady-calendar' ) . '</span>';
		}
		$count = (int) ( $entry['count'] ?? 0 );
		return ' <span class="steady-cal-muted steady-cal-note">' . esc_html(
			sprintf(
				/* translators: 1: "N events", 2: human-readable time span. */
				__( '%1$s · checked %2$s ago', 'steady-calendar' ),
				sprintf( _n( '%d event', '%d events', $count, 'steady-calendar' ), $count ), // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
				human_time_diff( (int) $entry['checked'] )
			)
		) . '</span>';
	}

	private function render_upcoming(): void {
		$selected = $this->settings->source_ids();
		if ( array() === $selected ) {
			return;
		}
		$events = $this->store->upcoming( $selected, 10 );

		echo '<section class="steady-cal-card">';
		echo '<h2>' . esc_html__( 'Coming up (from the local copy)', 'steady-calendar' ) . '</h2>';
		echo '<p class="steady-cal-muted">' . esc_html__( 'This is exactly what the site will read. Visitors do not see this preview.', 'steady-calendar' ) . '</p>';

		if ( array() === $events ) {
			echo '<p>' . esc_html__( 'No upcoming events in the selected calendars.', 'steady-calendar' ) . '</p></section>';
			return;
		}

		echo '<table class="widefat striped steady-cal-upcoming"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'When', 'steady-calendar' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Event', 'steady-calendar' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Calendar', 'steady-calendar' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $events as $event ) {
			$info    = $this->settings->source_info( (string) $event['calendar_id'] );
			$privacy = $this->settings->privacy( (string) $event['calendar_id'] );
			$title   = '' !== $event['summary'] ? $this->settings->display_title( (string) $event['calendar_id'], (string) $event['summary'] ) : __( '(no title)', 'steady-calendar' );
			$tag     = '';
			if ( 'hidden' === $privacy ) {
				$tag = __( 'hidden on the site', 'steady-calendar' );
			} elseif ( 'busy' === $privacy || 'private' === $event['visibility'] || 'confidential' === $event['visibility'] ) {
				$tag = __( 'shown as “Busy”', 'steady-calendar' );
			}
			printf(
				'<tr><td>%s</td><td>%s%s</td><td><span class="steady-cal-swatch" style="background:%s" aria-hidden="true"></span> %s</td></tr>',
				esc_html( self::format_when( $event ) ),
				esc_html( $title ),
				'' !== $tag ? ' <span class="steady-cal-tag">' . esc_html( $tag ) . '</span>' : '',
				esc_attr( sanitize_hex_color( $info['color'] ) ?: '#999' ),
				esc_html( $info['name'] )
			);
		}
		echo '</tbody></table></section>';
	}

	/**
	 * Human date/time for an event row, in the site's time zone and formats.
	 */
	public static function format_when( array $event ): string {
		$date_format = (string) get_option( 'date_format' );
		$time_format = (string) get_option( 'time_format' );

		if ( (int) $event['all_day'] ) {
			// All-day dates are calendar dates, not instants: format them as-is.
			$tz    = wp_timezone();
			$start = date_create_immutable( $event['start_date'], $tz );
			$end   = date_create_immutable( $event['end_date'], $tz );
			if ( ! $start ) {
				return '';
			}
			$last = $end ? $end->modify( '-1 day' ) : $start; // Google's end date is exclusive.
			$text = wp_date( $date_format, $start->getTimestamp(), $tz );
			if ( $last > $start ) {
				$text .= ' – ' . wp_date( $date_format, $last->getTimestamp(), $tz );
			}
			return $text . ' · ' . __( 'all day', 'steady-calendar' );
		}

		$start = (int) $event['start_ts'];
		$end   = (int) $event['end_ts'];
		$text  = wp_date( $date_format . ' ' . $time_format, $start );
		if ( $end > $start ) {
			$same_day = wp_date( 'Y-m-d', $start ) === wp_date( 'Y-m-d', $end );
			$text    .= ' – ' . wp_date( $same_day ? $time_format : $date_format . ' ' . $time_format, $end );
		}
		return $text;
	}

	private function render_credentials(): void {
		$s          = $this->settings;
		$has_secret = '' !== $s->get( 'client_secret' );
		$open       = ( ! $s->has_credentials() && array() === (array) $s->get( 'feeds' ) ) || $s->secrets_unreadable();

		echo '<section class="steady-cal-card" id="steady-cal-google-setup">';
		printf( '<details %s>', $open ? 'open' : '' );
		echo '<summary><h2>' . esc_html__( 'Google Cloud setup', 'steady-calendar' ) . '</h2></summary>';

		echo '<ol class="steady-cal-steps">';
		printf(
			'<li>%s</li>',
			sprintf(
				/* translators: %s: link to Google Cloud Console. */
				esc_html__( 'Open %s and create a project (any name).', 'steady-calendar' ),
				'<a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener noreferrer">Google Cloud Console</a>'
			)
		);
		echo '<li>' . esc_html__( 'APIs & Services → Library → find “Google Calendar API” → Enable.', 'steady-calendar' ) . '</li>';
		echo '<li>' . esc_html__( 'Google Auth Platform (OAuth consent screen) → user type “External” → fill in app name and your email. Under Data access, add the scope “…/auth/calendar.readonly”.', 'steady-calendar' ) . '</li>';
		echo '<li>' . esc_html__( 'Clients → Create client → type “Web application”. Under “Authorized redirect URIs” add exactly this address:', 'steady-calendar' );
		printf(
			'<div class="steady-cal-copy"><code id="steady-cal-redirect">%s</code> <button type="button" class="button button-small" data-copy="steady-cal-redirect">%s</button></div></li>',
			esc_html( Google_Client::redirect_uri() ),
			esc_html__( 'Copy', 'steady-calendar' )
		);
		echo '<li>' . esc_html__( 'Copy the Client ID and Client Secret into the form below and save.', 'steady-calendar' ) . '</li>';
		printf(
			'<li><strong>%s</strong> %s</li>',
			esc_html__( 'Important:', 'steady-calendar' ),
			esc_html__( 'on the Audience page, click “Publish app” to move it to “In production”. While the app is in “Testing”, Google cuts off access every 7 days. Google will show an “unverified app” warning when you connect — that is expected for your own private app: click “Advanced” → “Go to … (unsafe)”.', 'steady-calendar' )
		);
		echo '</ol>';

		printf( '<form method="post" action="%s" class="steady-cal-form">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( 'save_credentials' );
		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="steady-cal-client-id">%s</label></th><td><input type="text" id="steady-cal-client-id" name="client_id" class="large-text code" value="%s" autocomplete="off" spellcheck="false" required></td></tr>',
			esc_html__( 'Client ID', 'steady-calendar' ),
			esc_attr( (string) $s->get( 'client_id' ) )
		);
		printf(
			'<tr><th scope="row"><label for="steady-cal-client-secret">%s</label></th><td><input type="password" id="steady-cal-client-secret" name="client_secret" class="large-text code" value="" autocomplete="new-password" spellcheck="false" placeholder="%s" %s><p class="description">%s</p></td></tr>',
			esc_html__( 'Client Secret', 'steady-calendar' ),
			esc_attr( $has_secret ? __( 'Saved — leave empty to keep it', 'steady-calendar' ) : '' ),
			$has_secret ? '' : 'required',
			esc_html__( 'Stored encrypted with your site’s security keys. Never shown again after saving.', 'steady-calendar' )
		);

		echo '</tbody></table>';
		submit_button( __( 'Save credentials', 'steady-calendar' ) );
		echo '</form></details></section>';
	}

	private function render_notice(): void {
		$key    = $this->notice_key();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );

		$type = in_array( $notice['type'] ?? '', array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( (string) ( $notice['message'] ?? '' ) )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------
	 */

	private function action_button( string $action, string $label, string $style = 'secondary' ): void {
		printf( '<form method="post" action="%s" class="steady-cal-inline">', esc_url( admin_url( 'admin-post.php' ) ) );
		$this->hidden_fields( $action );
		if ( 'link-delete' === $style ) {
			printf( '<button type="submit" class="button-link button-link-delete">%s</button>', esc_html( $label ) );
		} else {
			printf( '<button type="submit" class="button button-%s">%s</button>', esc_attr( $style ), esc_html( $label ) );
		}
		echo '</form>';
	}

	private function hidden_fields( string $action ): void {
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( 'steady_cal_' . $action ) );
		wp_nonce_field( 'steady_cal_' . $action );
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to change Steady Calendar settings.', 'steady-calendar' ), 403 );
		}
		check_admin_referer( 'steady_cal_' . $action );
	}

	private function notice( string $type, string $message ): void {
		set_transient( $this->notice_key(), compact( 'type', 'message' ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Store a notice and go back to the settings page.
	 */
	private function finish( string $type, string $message ): void {
		$this->notice( $type, $message );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	private function notice_key(): string {
		return 'steady_cal_notice_' . get_current_user_id();
	}
}
