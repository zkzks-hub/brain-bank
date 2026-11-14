<?php
/**
 * Scheduled work. The server's cron runs this file every five minutes:
 *
 *   /usr/bin/php <path to the application>/bin/cron.php
 *
 * A lock keeps two runs from overlapping. Each run records its time, which
 * the Super Admin sees on the start page, then runs the WordPress events that
 * are due. The job runner (S3) plugs in where marked and stops after about
 * 50 seconds, so a run always ends before the next one starts.
 *
 * The output is one line per run; the hosting keeps the last run's output.
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit;
}

$xd_started = microtime( true );

register_shutdown_function(
	function () {
		if ( defined( 'XD_CRON_READY' ) ) {
			return;
		}
		if ( ! defined( 'XD_PRIVATE_DIR' ) ) {
			$why = 'brain-bank-private/config.php not found above the web root';
		} elseif ( empty( $GLOBALS['wpdb'] ) || empty( $GLOBALS['wpdb']->dbh ) ) {
			$why = 'cannot connect to the core database';
		} elseif ( function_exists( 'is_blog_installed' ) && ! is_blog_installed() ) {
			$why = 'WordPress is not installed yet (run the installer in the browser)';
		} else {
			$why = 'WordPress stopped while loading';
		}
		echo gmdate( 'c' ) . ' not ready: ' . $why . "\n";
	}
);

require dirname( __DIR__ ) . '/wp/wp-load.php';

define( 'XD_CRON_READY', true );

$xd_lock = fopen( XD_PRIVATE_DIR . '/cron.lock', 'c' );
if ( ! $xd_lock || ! flock( $xd_lock, LOCK_EX | LOCK_NB ) ) {
	echo gmdate( 'c' ) . " skipped: another run is active\n";
	exit( 0 );
}

update_option( 'xd_cron_last_run', time(), false );

// Job runner (S3): run queued jobs here until about 50 seconds have passed.

$xd_due = 0;
foreach ( (array) wp_get_ready_cron_jobs() as $xd_hooks ) {
	$xd_due += count( $xd_hooks );
}

printf(
	"%s ok: WordPress %s, PHP %s, %d WordPress event(s) due, %.2fs\n",
	gmdate( 'c' ),
	get_bloginfo( 'version' ),
	PHP_VERSION,
	$xd_due,
	microtime( true ) - $xd_started
);

// WordPress's own scheduled events (core housekeeping, later the application's).
// wp-cron.php ends the process when it is done, so it comes last.
require ABSPATH . 'wp-cron.php';
