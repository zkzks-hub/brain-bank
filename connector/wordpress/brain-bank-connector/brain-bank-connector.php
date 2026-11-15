<?php
/**
 * Plugin Name:       Brain Bank Connector
 * Description:       Sends the product catalog, one family at a time, to Brain Bank over signed requests, then each product's page and PDFs. Shows the public facts Brain Bank prepares on product pages, after a person applies each change batch; the latest one can be undone. Adds a chat box that answers visitors from those public facts and hands them to the site's own enquiry form.
 * Version:           0.5.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Text Domain:       brain-bank-connector
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BBC_VERSION', '0.5.0' );
define( 'BBC_FILE', __FILE__ );
define( 'BBC_DIR', plugin_dir_path( __FILE__ ) );

/** Who may change the connection and the chat box, send families, and apply or undo change batches. */
if ( ! defined( 'BBC_CAPABILITY' ) ) {
	define( 'BBC_CAPABILITY', 'manage_options' );
}

require_once BBC_DIR . 'includes/signature.php';
require_once BBC_DIR . 'includes/settings.php';
require_once BBC_DIR . 'includes/client.php';
require_once BBC_DIR . 'includes/items.php';
require_once BBC_DIR . 'includes/export.php';
require_once BBC_DIR . 'includes/site-files.php';
require_once BBC_DIR . 'includes/files.php';
require_once BBC_DIR . 'includes/sync.php';
require_once BBC_DIR . 'includes/display.php';
require_once BBC_DIR . 'includes/advisor.php';

register_deactivation_hook( __FILE__, 'bbc_deactivate' );

/** Deactivated: no more WP-Cron runs (settings and facts stay until the plugin is deleted). */
function bbc_deactivate() {
	wp_clear_scheduled_hook( 'bbc_advisor_cron' );
}

if ( is_admin() ) {
	require_once BBC_DIR . 'includes/admin.php';
	require_once BBC_DIR . 'includes/sync-admin.php';
	require_once BBC_DIR . 'includes/advisor-admin.php';
}
