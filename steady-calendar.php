<?php
/**
 * Plugin Name:       Steady Calendar
 * Description:       Reliable calendar display for WordPress: Google Calendar or any iCal link, free-slot booking requests, stable connection and clear status.
 * Version:           0.6.7
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Katya
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       steady-calendar
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'STEADY_CAL_VERSION', '0.6.7' );
define( 'STEADY_CAL_FILE', __FILE__ );
define( 'STEADY_CAL_DIR', plugin_dir_path( __FILE__ ) );

require_once STEADY_CAL_DIR . 'includes/class-crypto.php';
require_once STEADY_CAL_DIR . 'includes/class-settings.php';
require_once STEADY_CAL_DIR . 'includes/class-google-client.php';
require_once STEADY_CAL_DIR . 'includes/class-event-store.php';
require_once STEADY_CAL_DIR . 'includes/class-ics.php';
require_once STEADY_CAL_DIR . 'includes/class-sync.php';
require_once STEADY_CAL_DIR . 'includes/class-feeds.php';
require_once STEADY_CAL_DIR . 'includes/class-push.php';
require_once STEADY_CAL_DIR . 'includes/class-alerts.php';
require_once STEADY_CAL_DIR . 'includes/class-availability.php';
require_once STEADY_CAL_DIR . 'includes/class-appearance.php';
require_once STEADY_CAL_DIR . 'includes/class-frontend.php';
require_once STEADY_CAL_DIR . 'includes/class-admin.php';

/**
 * Shared service instances.
 *
 * @return array{settings: SteadyCalendar\Settings, google: SteadyCalendar\Google_Client, store: SteadyCalendar\Event_Store, sync: SteadyCalendar\Sync, feeds: SteadyCalendar\Feeds, push: SteadyCalendar\Push, alerts: SteadyCalendar\Alerts, availability: SteadyCalendar\Availability, frontend: SteadyCalendar\Frontend}
 */
function steady_calendar_services(): array {
	static $services = null;
	if ( null === $services ) {
		$settings = new SteadyCalendar\Settings();
		$google   = new SteadyCalendar\Google_Client( $settings );
		$store    = new SteadyCalendar\Event_Store();
		$sync     = new SteadyCalendar\Sync( $settings, $google, $store );
		$feeds    = new SteadyCalendar\Feeds( $settings, $store );
		$avail    = new SteadyCalendar\Availability( $settings, $store );
		$services = array(
			'settings'     => $settings,
			'google'       => $google,
			'store'        => $store,
			'sync'         => $sync,
			'feeds'        => $feeds,
			'push'         => new SteadyCalendar\Push( $settings, $google, $sync ),
			'alerts'       => new SteadyCalendar\Alerts( $settings, $sync, $feeds ),
			'availability' => $avail,
			'frontend'     => new SteadyCalendar\Frontend( $settings, $store, $avail ),
		);
	}
	return $services;
}

register_activation_hook(
	__FILE__,
	static function (): void {
		// Stored without autoload: holds encrypted tokens and is only needed on demand.
		add_option( SteadyCalendar\Settings::OPTION, array(), '', false );
		SteadyCalendar\Event_Store::maybe_install();
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		SteadyCalendar\Sync::unschedule();
		// The webhook endpoint disappears with the plugin; tell Google to stop calling it.
		steady_calendar_services()['push']->stop_all();
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		// Bundled translations, for languages not yet available from translate.wordpress.org.
		load_plugin_textdomain( 'steady-calendar', false, dirname( plugin_basename( STEADY_CAL_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound

		SteadyCalendar\Event_Store::maybe_install();

		$s = steady_calendar_services();
		$s['sync']->register();
		$s['feeds']->register();
		$s['push']->register();
		$s['alerts']->register();
		$s['frontend']->register();

		if ( is_admin() ) {
			( new SteadyCalendar\Admin( $s ) )->register();
		}
	}
);
