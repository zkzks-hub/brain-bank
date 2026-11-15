<?php
/**
 * Removes the plugin's settings and send records. Nothing in Brain Bank changes.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
delete_option( 'bbc_settings' );
delete_transient( 'bbc_family_counts' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bbc\\_job\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
