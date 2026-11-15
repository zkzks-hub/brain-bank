<?php
/**
 * Plugin Name:       Brain Bank Connector
 * Description:       Sends the product catalog, one family at a time, to Brain Bank over signed requests, then each product's page and PDFs. Read only: it never changes products.
 * Version:           0.3.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Text Domain:       brain-bank-connector
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BBC_VERSION', '0.3.0' );
define( 'BBC_FILE', __FILE__ );
define( 'BBC_DIR', plugin_dir_path( __FILE__ ) );

/** Who may change the connection and send families. */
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

if ( is_admin() ) {
	require_once BBC_DIR . 'includes/admin.php';
}
