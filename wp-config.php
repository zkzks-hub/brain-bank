<?php
/**
 * Engine configuration.
 *
 * This file holds no secrets. Database credentials and the base address are
 * read from brain-bank-private/config.php, a file that lives on the server,
 * outside the web root and outside this repository. See docs/SETUP.md.
 *
 * WordPress core sits in wp/ and is never edited by hand. The application's
 * own code sits in app/ (the WordPress content folder).
 */

$xd_config = null;

// Look for brain-bank-private/config.php in the folders above this one.
// On a web request, a copy inside the document root is refused.
$xd_docroot = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false;
$xd_dir     = __DIR__;
for ( $xd_i = 0; $xd_i < 6; $xd_i++ ) {
	$xd_parent = dirname( $xd_dir );
	if ( $xd_parent === $xd_dir ) {
		break;
	}
	$xd_dir  = $xd_parent;
	$xd_file = $xd_dir . '/brain-bank-private/config.php';
	if ( ! is_file( $xd_file ) ) {
		continue;
	}
	if ( $xd_docroot && 0 === strpos( realpath( $xd_file ), $xd_docroot . DIRECTORY_SEPARATOR ) ) {
		continue;
	}
	$xd_config = require $xd_file;
	define( 'XD_PRIVATE_DIR', $xd_dir . '/brain-bank-private' );
	break;
}
unset( $xd_docroot, $xd_dir, $xd_i, $xd_parent, $xd_file );

if ( ! is_array( $xd_config ) || empty( $xd_config['base_url'] ) || empty( $xd_config['db_core']['name'] ) ) {
	if ( 'cli' === PHP_SAPI ) {
		fwrite( STDERR, "brain-bank-private/config.php is missing or incomplete.\n" );
		exit( 1 );
	}
	header( 'HTTP/1.1 503 Service Unavailable' );
	header( 'Retry-After: 3600' );
	header( 'Content-Type: text/plain; charset=utf-8' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	exit( 'This service is not configured yet.' );
}

// Core database: every fact, every status, accounts and the activity log.
define( 'DB_NAME', $xd_config['db_core']['name'] );
define( 'DB_USER', $xd_config['db_core']['user'] );
define( 'DB_PASSWORD', $xd_config['db_core']['password'] );
define( 'DB_HOST', isset( $xd_config['db_core']['host'] ) ? $xd_config['db_core']['host'] : 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

// Neutral table prefix. Nothing is named after a client.
$table_prefix = 'xd_';

// Public database: approved public facts only. Written by the publish job.
if ( ! empty( $xd_config['db_public']['name'] ) ) {
	define( 'XD_PUBLIC_DB_NAME', $xd_config['db_public']['name'] );
	define( 'XD_PUBLIC_DB_USER', $xd_config['db_public']['user'] );
	define( 'XD_PUBLIC_DB_PASSWORD', $xd_config['db_public']['password'] );
	define( 'XD_PUBLIC_DB_HOST', isset( $xd_config['db_public']['host'] ) ? $xd_config['db_public']['host'] : 'localhost' );
}

// Optional secret keys. When they are not set, WordPress generates them once
// and keeps them in the core database.
if ( ! empty( $xd_config['keys'] ) && is_array( $xd_config['keys'] ) ) {
	foreach ( $xd_config['keys'] as $xd_name => $xd_value ) {
		if ( preg_match( '/^(AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(KEY|SALT)$/', $xd_name ) && is_string( $xd_value ) && strlen( $xd_value ) >= 32 ) {
			define( $xd_name, $xd_value );
		}
	}
	unset( $xd_name, $xd_value );
}

// One base address. Moving to the company address is a change to this value only.
define( 'WP_HOME', rtrim( $xd_config['base_url'], '/' ) );
define( 'WP_SITEURL', WP_HOME . '/wp' );
define( 'WP_CONTENT_DIR', __DIR__ . '/app' );
define( 'WP_CONTENT_URL', WP_HOME . '/app' );
define( 'WP_DEFAULT_THEME', 'brain-bank' );

// Product name, shown on every screen. One value; the server config can override it.
define( 'XD_PRODUCT_NAME', ! empty( $xd_config['product_name'] ) ? (string) $xd_config['product_name'] : 'Brain Bank' );
define( 'WP_ENVIRONMENT_TYPE', isset( $xd_config['environment'] ) ? $xd_config['environment'] : 'development' );

// Code changes come from the repository only. No editor, no installs, no
// self-updates. Core updates arrive as pull requests (.github/workflows/wp-core.yml).
define( 'DISALLOW_FILE_EDIT', true );
define( 'DISALLOW_FILE_MODS', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_AUTO_UPDATE_CORE', false );
define( 'CORE_UPGRADE_SKIP_NEW_BUNDLED', true );

// Scheduled work runs from the server's cron (bin/cron.php), not from page visits.
define( 'DISABLE_WP_CRON', true );

// HTTPS only.
define( 'FORCE_SSL_ADMIN', true );

// Errors go to a log outside the web root, never to the screen.
define( 'WP_DEBUG', ! empty( $xd_config['debug'] ) );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', WP_DEBUG ? XD_PRIVATE_DIR . '/logs/debug.log' : false );
@ini_set( 'display_errors', '0' );

unset( $xd_config );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/wp/' );
}

require_once ABSPATH . 'wp-settings.php';
