<?php
/**
 * Test harness: runs the same steps as the Send button, from the command line.
 *
 *   php send-family.php /path/to/wordpress <family-slug|--all> [--restart] [--stop-after=N]
 *
 * It uses the connection saved on Tools > Brain Bank. For a scratch site the
 * environment variables BB_URL, BB_CONNECTOR_ID and BB_SECRET save one first.
 * --stop-after=N sends N parts and stops, to try Resume.
 * After the parts it sends the products' pages and PDFs (files/check, files).
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[2] ) ) {
	exit( "Usage: php send-family.php /path/to/wordpress <family-slug|--all> [--restart] [--stop-after=N]\n" );
}
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require rtrim( $argv[1], '/' ) . '/wp-load.php';

if ( ! function_exists( 'bbc_job_start' ) ) {
	exit( "The Brain Bank Connector plugin is not active on this site.\n" );
}
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins ? $admins[0]->ID : 0 );

if ( getenv( 'BB_URL' ) ) {
	bbc_save_settings(
		array(
			'base_url'     => bbc_clean_base_url( getenv( 'BB_URL' ) ),
			'connector_id' => getenv( 'BB_CONNECTOR_ID' ),
			'secret_enc'   => bbc_encrypt( getenv( 'BB_SECRET' ) ),
			'secret_last4' => substr( getenv( 'BB_SECRET' ), -4 ),
		)
	);
}

$ping = bbc_ping();
echo 'Ping: ', $ping['message'], "\n";
if ( ! $ping['ok'] ) {
	exit( 1 );
}

$restart    = in_array( '--restart', $argv, true );
$stop_after = 0;
foreach ( $argv as $arg ) {
	if ( 0 === strpos( $arg, '--stop-after=' ) ) {
		$stop_after = (int) substr( $arg, 13 );
	}
}

$families = bbc_families();
if ( '--all' !== $argv[2] ) {
	$families = array_filter(
		$families,
		function ( $term ) use ( $argv ) {
			return $term->slug === $argv[2];
		}
	);
}
if ( ! $families ) {
	exit( "No such family.\n" );
}

$failed = false;
foreach ( $families as $term ) {
	$t    = microtime( true );
	$view = bbc_job_start( $term->term_id, $restart );
	$sent = 0;
	for ( $round = 0; ! is_wp_error( $view ) && 'sending' === $view['status'] && $round < 4; $round++ ) {
		while ( ! is_wp_error( $view ) && 'sending' === $view['status'] && $view['pending'] ) {
			if ( $stop_after && $sent >= $stop_after ) {
				echo "{$term->slug}: stopped after $sent parts on purpose; run again to resume.\n";
				continue 3;
			}
			$view = bbc_job_send_chunk( $term->term_id, $view['pending'][0] );
			$sent++;
		}
		if ( ! is_wp_error( $view ) && 'sending' === $view['status'] ) {
			$view = bbc_job_finish( $term->term_id );
		}
	}
	if ( is_wp_error( $view ) ) {
		echo "{$term->slug}: ", $view->get_error_message(), "\n";
		$failed = true;
		continue;
	}
	printf( "%s: %s, %d items in %d parts (%d sent now), %.1fs. %s\n", $term->slug, $view['status'], $view['items'], $view['chunks'], $sent, microtime( true ) - $t, $view['message'] );
	$failed = $failed || 'complete' !== $view['status'];

	// Then the pages and PDFs, a few products per step, as the browser does.
	$t     = microtime( true );
	$tries = 0;
	while ( ! is_wp_error( $view ) && isset( $view['files']['status'] ) && 'sending' === $view['files']['status'] ) {
		$step = bbc_job_send_files( $term->term_id );
		if ( is_wp_error( $step ) && 'bbc_retry' === $step->get_error_code() && $tries++ < 5 ) {
			echo "{$term->slug}: ", $step->get_error_message(), " Trying again in 10 s.\n";
			sleep( 10 );
			continue;
		}
		$view = $step;
	}
	if ( is_wp_error( $view ) ) {
		echo "{$term->slug}: files: ", $view->get_error_message(), "\n";
		$failed = true;
	} elseif ( ! empty( $view['files'] ) ) {
		printf( "%s: files %s, %.1fs. %s\n", $term->slug, $view['files']['status'], microtime( true ) - $t, $view['files']['text'] );
		$job = bbc_get_job( $term->term_id );
		foreach ( $job['files']['notes'] as $note ) {
			echo '  - ', $note, "\n";
		}
		$failed = $failed || 'done' !== $view['files']['status'];
	}
}
exit( $failed ? 1 : 0 );
