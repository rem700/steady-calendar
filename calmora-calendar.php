<?php
/**
 * Plugin Name:       Calmora Calendar
 * Description:       Reliable calendar display for WordPress: Google Calendar or any iCal link, free-slot booking requests, stable connection and clear status.
 * Version:           0.6.9
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Katya
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       calmora-calendar
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'CALMORA_CAL_VERSION', '0.6.9' );
define( 'CALMORA_CAL_FILE', __FILE__ );
define( 'CALMORA_CAL_DIR', plugin_dir_path( __FILE__ ) );

require_once CALMORA_CAL_DIR . 'includes/class-crypto.php';
require_once CALMORA_CAL_DIR . 'includes/class-settings.php';
require_once CALMORA_CAL_DIR . 'includes/class-google-client.php';
require_once CALMORA_CAL_DIR . 'includes/class-event-store.php';
require_once CALMORA_CAL_DIR . 'includes/class-ics.php';
require_once CALMORA_CAL_DIR . 'includes/class-sync.php';
require_once CALMORA_CAL_DIR . 'includes/class-feeds.php';
require_once CALMORA_CAL_DIR . 'includes/class-push.php';
require_once CALMORA_CAL_DIR . 'includes/class-alerts.php';
require_once CALMORA_CAL_DIR . 'includes/class-availability.php';
require_once CALMORA_CAL_DIR . 'includes/class-appearance.php';
require_once CALMORA_CAL_DIR . 'includes/class-frontend.php';
require_once CALMORA_CAL_DIR . 'includes/class-admin.php';

/**
 * Shared service instances.
 *
 * @return array{settings: CalmoraCalendar\Settings, google: CalmoraCalendar\Google_Client, store: CalmoraCalendar\Event_Store, sync: CalmoraCalendar\Sync, feeds: CalmoraCalendar\Feeds, push: CalmoraCalendar\Push, alerts: CalmoraCalendar\Alerts, availability: CalmoraCalendar\Availability, frontend: CalmoraCalendar\Frontend}
 */
function calmora_calendar_services(): array {
	static $services = null;
	if ( null === $services ) {
		$settings = new CalmoraCalendar\Settings();
		$google   = new CalmoraCalendar\Google_Client( $settings );
		$store    = new CalmoraCalendar\Event_Store();
		$sync     = new CalmoraCalendar\Sync( $settings, $google, $store );
		$feeds    = new CalmoraCalendar\Feeds( $settings, $store );
		$avail    = new CalmoraCalendar\Availability( $settings, $store );
		$services = array(
			'settings'     => $settings,
			'google'       => $google,
			'store'        => $store,
			'sync'         => $sync,
			'feeds'        => $feeds,
			'push'         => new CalmoraCalendar\Push( $settings, $google, $sync ),
			'alerts'       => new CalmoraCalendar\Alerts( $settings, $sync, $feeds ),
			'availability' => $avail,
			'frontend'     => new CalmoraCalendar\Frontend( $settings, $store, $avail ),
		);
	}
	return $services;
}

register_activation_hook(
	__FILE__,
	static function (): void {
		// Stored without autoload: holds encrypted tokens and is only needed on demand.
		add_option( CalmoraCalendar\Settings::OPTION, array(), '', false );
		CalmoraCalendar\Event_Store::maybe_install();
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		CalmoraCalendar\Sync::unschedule();
		// The webhook endpoint disappears with the plugin; tell Google to stop calling it.
		calmora_calendar_services()['push']->stop_all();
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		CalmoraCalendar\Event_Store::maybe_install();

		$s = calmora_calendar_services();
		$s['sync']->register();
		$s['feeds']->register();
		$s['push']->register();
		$s['alerts']->register();
		$s['frontend']->register();

		if ( is_admin() ) {
			( new CalmoraCalendar\Admin( $s ) )->register();
		}
	}
);
