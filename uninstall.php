<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Removes everything Steady Calendar stored; access at Google is revoked best-effort.
 *
 * @package SteadyCalendar
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-crypto.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-google-client.php';
require_once __DIR__ . '/includes/class-event-store.php';
require_once __DIR__ . '/includes/class-sync.php';
require_once __DIR__ . '/includes/class-feeds.php';
require_once __DIR__ . '/includes/class-alerts.php';
require_once __DIR__ . '/includes/class-push.php';
require_once __DIR__ . '/includes/class-admin.php';

// Tell Google to stop sending notifications to an endpoint that is about to disappear.
// (Channels expire by themselves within 7 days, so this is best effort.)
$steady_cal_settings_obj = new SteadyCalendar\Settings();
if ( $steady_cal_settings_obj->is_connected() ) {
	$steady_cal_google = new SteadyCalendar\Google_Client( $steady_cal_settings_obj );
	$steady_cal_sync   = new SteadyCalendar\Sync( $steady_cal_settings_obj, $steady_cal_google, new SteadyCalendar\Event_Store() );
	( new SteadyCalendar\Push( $steady_cal_settings_obj, $steady_cal_google, $steady_cal_sync ) )->stop_all();
}

$steady_cal_settings = get_option( 'steady_calendar_settings' );
if ( is_array( $steady_cal_settings ) && ! empty( $steady_cal_settings['refresh_token'] ) ) {
	$steady_cal_token = SteadyCalendar\Crypto::decrypt( (string) $steady_cal_settings['refresh_token'] );
	if ( $steady_cal_token ) {
		wp_remote_post(
			'https://oauth2.googleapis.com/revoke',
			array(
				'timeout' => 5,
				'body'    => array( 'token' => $steady_cal_token ),
			)
		);
	}
}

delete_option( 'steady_calendar_settings' );
delete_option( 'steady_calendar_availability_used' );
SteadyCalendar\Event_Store::uninstall();
SteadyCalendar\Sync::uninstall();
SteadyCalendar\Push::uninstall();
SteadyCalendar\Feeds::uninstall();
SteadyCalendar\Alerts::uninstall();

global $wpdb;
// Per-user OAuth state and notice transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_steady_cal_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_steady_cal_' ) . '%'
	)
);
