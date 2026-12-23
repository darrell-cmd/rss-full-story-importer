<?php
/**
 * Removes the plugin's settings and stored data when it is deleted from the Plugins screen.
 * Imported posts, events, venues and images are left in place.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'rfsi_settings', 'rfsi_log', 'rfsi_seen', 'rfsi_failures', 'rfsi_last_run', 'rfsi_poll_urls' ) as $option ) {
	delete_option( $option );
}

global $wpdb;
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'rfsi_poll_' ) . '%' ) );

delete_site_transient( 'rfsi_github_release' );
wp_clear_scheduled_hook( 'rfsi_run_import' );
