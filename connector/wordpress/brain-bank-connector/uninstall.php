<?php
/**
 * Removes the plugin's settings, send records, change batch records, the
 * chat box's state and the public facts it wrote on products (its own
 * product meta only). Nothing in
 * Brain Bank changes: after a reinstall, prepare a full batch there.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
delete_option( 'bbc_settings' );
delete_transient( 'bbc_family_counts' );
wp_clear_scheduled_hook( 'bbc_advisor_cron' );
foreach ( array( 'bbc_sync_status', 'bbc_sync_job', 'bbc_sync_log', 'bbc_sync_lock', 'bbc_advisor_status', 'bbc_advisor_leads' ) as $bbc_option ) {
	delete_option( $bbc_option );
}
delete_post_meta_by_key( '_brain_bank_facts' );
delete_post_meta_by_key( '_brain_bank_batch' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bbc\\_job\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
// The chat box's short-lived counters per visitor address.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_bbc\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bbc\\_rl\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
