<?php
/**
 * Removes the plugin's settings, send records, change batch records and the
 * public facts it wrote on products (its own product meta only). Nothing in
 * Brain Bank changes: after a reinstall, prepare a full batch there.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
delete_option( 'bbc_settings' );
delete_transient( 'bbc_family_counts' );
foreach ( array( 'bbc_sync_status', 'bbc_sync_job', 'bbc_sync_log', 'bbc_sync_lock' ) as $bbc_option ) {
	delete_option( $bbc_option );
}
delete_post_meta_by_key( '_brain_bank_facts' );
delete_post_meta_by_key( '_brain_bank_batch' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bbc\\_job\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
