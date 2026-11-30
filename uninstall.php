<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Removes everything Calmora Calendar stored; access at Google is revoked best-effort.
 *
 * @package CalmoraCalendar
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
$calmora_cal_settings_obj = new CalmoraCalendar\Settings();
if ( $calmora_cal_settings_obj->is_connected() ) {
	$calmora_cal_google = new CalmoraCalendar\Google_Client( $calmora_cal_settings_obj );
	$calmora_cal_sync   = new CalmoraCalendar\Sync( $calmora_cal_settings_obj, $calmora_cal_google, new CalmoraCalendar\Event_Store() );
	( new CalmoraCalendar\Push( $calmora_cal_settings_obj, $calmora_cal_google, $calmora_cal_sync ) )->stop_all();
}

$calmora_cal_settings = get_option( 'calmora_calendar_settings' );
if ( is_array( $calmora_cal_settings ) && ! empty( $calmora_cal_settings['refresh_token'] ) ) {
	$calmora_cal_token = CalmoraCalendar\Crypto::decrypt( (string) $calmora_cal_settings['refresh_token'] );
	if ( $calmora_cal_token ) {
		wp_remote_post(
			'https://oauth2.googleapis.com/revoke',
			array(
				'timeout' => 5,
				'body'    => array( 'token' => $calmora_cal_token ),
			)
		);
	}
}

delete_option( 'calmora_calendar_settings' );
delete_option( 'calmora_calendar_availability_used' );
CalmoraCalendar\Event_Store::uninstall();
CalmoraCalendar\Sync::uninstall();
CalmoraCalendar\Push::uninstall();
CalmoraCalendar\Feeds::uninstall();
CalmoraCalendar\Alerts::uninstall();

global $wpdb;
// Per-user OAuth state and notice transients.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_calmora_cal_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_calmora_cal_' ) . '%'
	)
);
