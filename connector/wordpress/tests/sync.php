<?php
/**
 * Test harness: runs the same steps as the Apply and Undo buttons of the
 * Change batches section, from the command line, against the real Brain
 * Bank saved on Tools > Brain Bank, then reads the product pages as a visitor.
 *
 *   php sync.php /path/to/wordpress apply|undo [--expect='{"sku": ["Attribute: value", ...]}']
 *
 * apply: the batch that waits. undo: the latest applied batch.
 * --expect: what each product's page and stored facts must show afterwards
 * (an empty list: no Technical details tab).
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[2] ) ) {
	exit( "Usage: php sync.php /path/to/wordpress apply|undo [--expect=JSON]\n" );
}
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require rtrim( $argv[1], '/' ) . '/wp-load.php';

if ( ! function_exists( 'bbc_sync_start' ) ) {
	exit( "The Brain Bank Connector plugin 0.5.1 is not active on this site.\n" );
}
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins ? $admins[0]->ID : 0 );

$mode   = $argv[2];
$status = bbc_sync_status( true );
if ( ! $status['ok'] ) {
	echo 'Check for changes failed: ', bbc_error_text( $status['error'] ), "\n";
	exit( 1 );
}
$batch = 'apply' === $mode ? $status['data']['ready'] : $status['data']['undoable'];
if ( ! $batch ) {
	echo "Nothing to $mode.\n";
	exit( 1 );
}
echo ucfirst( $mode ), ' change batch ', $batch['number'], ': ', bbc_sync_numbers( $batch ), "\n";

$failures = 0;
function check( $ok, $label, $detail = '' ) {
	global $failures;
	echo ( $ok ? '  ok   ' : '  FAIL ' ), $label, ( ! $ok && '' !== $detail ? ' (' . $detail . ')' : '' ), "\n";
	$failures += $ok ? 0 : 1;
}

/** Runs one step; on a "try again" answer waits like the browser (Retry-After), 5 times at most. */
function bbc_harness_sync_step( callable $run ) {
	for ( $tries = 0; ; $tries++ ) {
		$result = $run();
		if ( ! is_wp_error( $result ) || 'bbc_retry' !== $result->get_error_code() || $tries >= 5 ) {
			return $result;
		}
		$data = $result->get_error_data();
		$wait = min( 60, max( 5, is_array( $data ) && ! empty( $data['retry_after'] ) ? (int) $data['retry_after'] : 10 ) );
		echo '  ', $result->get_error_message(), " Trying again in $wait s.\n";
		sleep( $wait );
	}
}

$view = bbc_harness_sync_step(
	function () use ( $batch, $mode ) {
		return bbc_sync_start( $batch['number'], $mode );
	}
);
for ( $i = 0; ! is_wp_error( $view ) && 'done' !== $view['step'] && $i < 500; $i++ ) {
	$step = array( 'pages' => 'bbc_sync_page', 'cleanup' => 'bbc_sync_cleanup' );
	$view = bbc_harness_sync_step( isset( $step[ $view['step'] ] ) ? $step[ $view['step'] ] : 'bbc_sync_finish' );
}
if ( is_wp_error( $view ) ) {
	echo 'Stopped: ', $view->get_error_message(), "\n";
	exit( 1 );
}
echo '  ', $view['message'], "\n";

foreach ( $argv as $arg ) {
	if ( 0 !== strpos( $arg, '--expect=' ) ) {
		continue;
	}
	foreach ( json_decode( substr( $arg, 9 ), true ) as $sku => $lines ) {
		$id     = wc_get_product_id_by_sku( $sku );
		$stored = array_map(
			function ( $f ) {
				return $f['attribute'] . ': ' . $f['value'] . ( $f['unit'] ? ' ' . $f['unit'] : '' );
			},
			bbc_product_facts( $id )
		);
		check( $lines === $stored, "$sku stores " . ( $lines ? implode( '; ', $lines ) : 'nothing' ), implode( '; ', $stored ) );

		// The page a visitor gets (no cookies), with the tab or without it.
		$response = wp_remote_get( get_permalink( $id ), array( 'timeout' => 20, 'user-agent' => 'Mozilla/5.0 (e2e visitor)' ) );
		$html     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
		$has_tab  = false !== strpos( $html, 'data-brain-bank-details="1"' );
		if ( $lines ) {
			$all = true;
			foreach ( $lines as $line ) {
				list( $attribute, $value ) = explode( ': ', $line, 2 );
				$all = $all && false !== strpos( $html, '>' . esc_html( $attribute ) . '</th>' ) && false !== strpos( $html, '>' . esc_html( $value ) . '</td>' );
			}
			check( $has_tab && $all && false !== strpos( $html, 'Technical details' ), "$sku page shows the Technical details tab with its facts" );
		} else {
			check( ! $has_tab && '' !== $html, "$sku page has no Technical details tab" );
		}
		// The plugin's own read of the same page (sent to Brain Bank as a source) never has the block.
		$own = bbc_fetch_own( get_permalink( $id ) );
		check( is_string( $own ) && false === strpos( bbc_stable_page( $own ), 'data-brain-bank-details' ), "$sku page as sent to Brain Bank has no block" );
	}
}
exit( $failures ? 1 : 0 );
