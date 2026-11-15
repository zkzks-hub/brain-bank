<?php
/**
 * Test harness: checks the plugin inside a real WordPress + WooCommerce, with
 * Brain Bank's answers faked (pre_http_request), so every refusal can be
 * tried. Scratch sites only: it adds and removes its own products, and puts
 * the saved connection back as it found it.
 *
 *   php checks.php /path/to/wordpress
 *
 * Prints one line per check and exits 1 when any fails. Used by ci.sh.
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( "Usage: php checks.php /path/to/wordpress\n" );
}
define( 'WP_ADMIN', true ); // Loads the plugin's screen too.
$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/wp-admin/tools.php';
$bbc_wp_path            = rtrim( $argv[1], "/" );
require $bbc_wp_path . "/wp-load.php";
require_once ABSPATH . 'wp-admin/includes/admin.php';

if ( ! function_exists( 'bbc_render_page' ) ) {
	exit( "The Brain Bank Connector plugin is not active on this site.\n" );
}

$failures = 0;
function check( $ok, $label, $detail = '' ) {
	global $failures;
	echo ( $ok ? '  ok   ' : '  FAIL ' ), $label, ( ! $ok && '' !== $detail ? ' (' . $detail . ')' : '' ), "\n";
	if ( ! $ok ) {
		$failures++;
	}
}

/** Fake Brain Bank: $answers maps "METHOD path-part" to array( code, body, headers ). */
$answers = array();
$calls   = array();
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) use ( &$answers, &$calls ) {
		if ( false === strpos( $url, '/api/connector/' ) ) {
			return $pre;
		}
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
		$calls[] = $args['method'] . ' ' . $path;
		foreach ( $answers as $match => $answer ) {
			list( $method, $part ) = explode( ' ', $match, 2 );
			if ( $method === $args['method'] && false !== strpos( $path, $part ) ) {
				return array(
					'headers'  => isset( $answer[2] ) ? $answer[2] : array(),
					'body'     => wp_json_encode( $answer[1] ),
					'response' => array( 'code' => $answer[0], 'message' => '' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		}

		return new WP_Error( 'http_request_failed', 'No fake answer for ' . $args['method'] . ' ' . $path );
	},
	10,
	3
);

function render_screen() {
	ob_start();
	bbc_render_page();

	return (string) ob_get_clean();
}

$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
$saved_settings = get_option( 'bbc_settings', null );
$tax            = bbc_family_taxonomy();
$made           = array();

echo "Brain Bank Connector ", BBC_VERSION, " checks\n";

// Upgrade from 0.1.0/0.2.0: the saved connection is kept as it was.
$secret = str_repeat( 'k', 40 );
update_option(
	'bbc_settings',
	array(
		'base_url'          => 'https://bb.example.test',
		'connector_id'      => 'bbc_checks01',
		'secret_enc'        => bbc_encrypt( $secret ),
		'secret_last4'      => 'kkkk',
		'site_user'         => '',
		'site_password_enc' => '',
		'family_taxonomy'   => '',
		'last_ping'         => array( 'at' => time(), 'ok' => true, 'company' => 'Acme', 'skew' => 0, 'max_chunk_items' => 50, 'max_items' => 5000 ),
	),
	false
);
check( bbc_is_configured() && bbc_setting( 'secret' ) === $secret, 'a connection saved by 0.2.0 still works' );
check( false === bbc_settings_raw()['send_hidden'], 'products visitors cannot see are off after the upgrade' );
$header = get_file_data( BBC_FILE, array( 'Version' => 'Version' ) );
check( '0.3.0' === BBC_VERSION && BBC_VERSION === $header['Version'], 'version 0.3.0 in the header and the constant' );

// A family with one product of each kind of status.
$term   = wp_insert_term( 'Checks Family', $tax, array( 'slug' => 'bbc-checks-family' ) );
$family = get_term( $term['term_id'], $tax );
$ids    = array();
foreach ( array( 'publish', 'draft', 'private', 'pending', 'future' ) as $status ) {
	$product = new WC_Product_Simple();
	$product->set_name( "Checks $status" );
	$product->set_sku( 'CHK-' . $status . '-' . wp_rand() );
	$product->set_status( $status );
	$product->set_regular_price( '2.50' );
	if ( 'future' === $status ) {
		$product->set_date_created( time() + WEEK_IN_SECONDS );
	}
	$id = $product->save();
	if ( 'future' === $status ) {
		wp_update_post( array( 'ID' => $id, 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ) );
	}
	wp_set_object_terms( $id, array( (int) $family->term_id ), $tax );
	$ids[ $status ] = $id;
	$made[]         = $id;
}
$pub = $ids['publish'];
update_post_meta( $pub, 'operating_temperature', '-40 to 85 C' );
update_post_meta( $pub, 'api_key', 'sk-live-should-not-leave' );
update_post_meta( $pub, 'stripe_access_token', 'tok-should-not-leave' );
update_post_meta( $pub, 'customer_password_hint', 'pw-should-not-leave' );
update_post_meta( $pub, '_other_plugin_state', 'state-should-not-leave' );
update_post_meta( $pub, '_yoast_wpseo_metadesc', 'Rugged tag for metal.' );
update_post_meta( $pub, '_datasheet', home_url( '/wp-content/uploads/checks.pdf' ) );

// What is sent (M5).
$item = bbc_build_items( array( $pub ) )[0];
$meta = $item['fields']['meta'];
$json = (string) bbc_json( $item );
check( isset( $meta['operating_temperature'], $meta['_sku'], $meta['_yoast_wpseo_metadesc'], $meta['_price'] ), 'product fields, WooCommerce and SEO meta are sent' );
check( ! isset( $meta['api_key'] ) && ! isset( $meta['stripe_access_token'] ) && ! isset( $meta['customer_password_hint'] ), 'keys that look like credentials are not sent' );
check( ! isset( $meta['_other_plugin_state'] ) && ! isset( $meta['_datasheet'] ), 'other plugins\' "_" meta is not sent' );
check( false === strpos( $json, 'should-not-leave' ), 'no left-out value appears anywhere in the item' );
check( in_array( home_url( '/wp-content/uploads/checks.pdf' ), $item['fields']['pdf_links'], true ), 'a PDF named in "_" meta still reaches pdf_links' );
check( ! empty( $item['fields']['woocommerce'] ) && 'simple' === $item['fields']['woocommerce']['type'], 'the WooCommerce view is still sent' );
add_filter( 'bbc_allowed_hidden_meta_keys', function ( $keys ) {
	$keys[] = '_datasheet';
	return $keys;
} );
check( isset( bbc_build_items( array( $pub ) )[0]['fields']['meta']['_datasheet'] ), 'filter bbc_allowed_hidden_meta_keys adds a key' );
remove_all_filters( 'bbc_allowed_hidden_meta_keys' );

// Which products (M5).
$sent = bbc_family_product_ids( $family );
check( array( $pub, $ids['future'] ) === $sent, 'only published and scheduled products by default', implode( ',', $sent ) );
bbc_save_settings( array( 'send_hidden' => true ) );
check( 5 === count( bbc_family_product_ids( $family ) ), 'the setting adds draft, pending and private' );
bbc_save_settings( array( 'send_hidden' => false ) );
check( $pub === bbc_family_first_product( $family ), 'the preview takes the first product that would be sent' );

// Counts (L8).
delete_transient( 'bbc_family_counts' );
$first = bbc_family_counts( array( $family ) );
check( 2 === $first['counts'][ $family->term_id ], 'the family count matches what is sent', (string) $first['counts'][ $family->term_id ] );
$extra = wp_insert_post( array( 'post_type' => 'product', 'post_status' => 'publish', 'post_title' => 'Checks extra' ) );
wp_set_object_terms( $extra, array( (int) $family->term_id ), $tax );
$made[] = $extra;
global $wpdb;
$before = $wpdb->num_queries;
$again  = bbc_family_counts( array( $family ) );
check( 2 === $again['counts'][ $family->term_id ] && $wpdb->num_queries - $before <= 2, 'counts come from the 5-minute cache', ( $wpdb->num_queries - $before ) . ' queries' );
check( 3 === bbc_family_counts( array( $family ), true )['counts'][ $family->term_id ], 'a fresh count sees the new product' );
bbc_save_settings( array( 'send_hidden' => true ) );
check( 6 === bbc_family_counts( array( $family ) )['counts'][ $family->term_id ], 'changing which products are sent counts again' );
bbc_save_settings( array( 'send_hidden' => false ) );
wp_delete_post( $extra, true );
delete_transient( 'bbc_family_counts' );

// Brain Bank being updated after a deploy: 503 {"error":"updating"}.
$updating = array( 503, array( 'error' => 'updating' ), array( 'retry-after' => '30' ) );
$answers  = array( 'POST /ping' => $updating );
$ping     = bbc_ping();
check( ! $ping['ok'] && false !== strpos( $ping['message'], 'being updated' ), 'Test connection says Brain Bank is being updated', $ping['message'] );
check( 50 === bbc_settings_raw()['last_ping']['max_chunk_items'], 'a failed test keeps the limits from the last good one' );

$answers = array( 'POST /api/connector/exports' => $updating );
$start   = bbc_job_start( $family->term_id );
$data    = is_wp_error( $start ) ? $start->get_error_data() : array();
check( is_wp_error( $start ) && 'bbc_retry' === $start->get_error_code(), 'start while updating: try again, not failed', is_wp_error( $start ) ? $start->get_error_code() : 'no error' );
check( isset( $data['retry_after'], $data['error'] ) && 30 === $data['retry_after'] && 'updating' === $data['error'], 'the wait Brain Bank asked for (Retry-After) reaches the screen' );
$job = bbc_get_job( $family->term_id );
check( $job && 'sending' === $job['status'], 'the send is kept for Resume' );

// Resume once the update is over: GET says unknown, start is sent again.
$answers = array(
	'GET /api/connector/exports/'  => array( 404, array( 'error' => 'unknown_export' ) ),
	'POST /api/connector/exports'  => array( 201, array( 'status' => 'receiving' ) ),
);
$view = bbc_job_start( $family->term_id );
check( is_array( $view ) && 'sending' === $view['status'] && 1 === count( $view['pending'] ), 'Resume after the update announces the same send', is_wp_error( $view ) ? $view->get_error_message() : '' );

$answers = array( 'PUT /chunks/' => $updating );
$chunk   = bbc_job_send_chunk( $family->term_id, 1 );
check( is_wp_error( $chunk ) && 'bbc_retry' === $chunk->get_error_code(), 'a part while updating: try again' );
$answers = array( 'PUT /chunks/' => array( 401, array( 'error' => 'signature' ) ) );
$chunk   = bbc_job_send_chunk( $family->term_id, 1 );
check( is_wp_error( $chunk ) && 'bbc_stopped' === $chunk->get_error_code() && 'sending' === bbc_get_job( $family->term_id )['status'], 'a wrong secret stops the send but keeps its place' );
$answers = array( 'PUT /chunks/' => array( 200, array( 'received' => 1 ) ) );
$chunk   = bbc_job_send_chunk( $family->term_id, 1 );
check( is_array( $chunk ) && array() === $chunk['pending'], 'the part goes once the secret is fixed' );
$answers = array( 'POST /finish' => $updating );
check( is_wp_error( bbc_job_finish( $family->term_id ) ), 'finish while updating: try again' );
$answers = array( 'POST /finish' => array( 200, array( 'status' => 'complete' ) ) );
$view    = bbc_job_finish( $family->term_id );
check( is_array( $view ) && 'complete' === $view['status'] && 'sending' === $view['files']['status'], 'finish completes and the files come next' );

// Files while updating: the step keeps its place.
$answers = array( 'POST /files/check' => $updating );
add_filter( 'pre_http_request', 'bbc_checks_own_pages', 9, 3 );
function bbc_checks_own_pages( $pre, $args, $url ) {
	if ( false !== strpos( $url, '/api/connector/' ) ) {
		return $pre;
	}

	return array( 'headers' => array(), 'body' => '<!doctype html><html><body>Page</body></html>', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
}
$files = bbc_job_send_files( $family->term_id );
$job   = bbc_get_job( $family->term_id );
check( is_wp_error( $files ) && 'bbc_retry' === $files->get_error_code() && 0 === (int) $job['files']['next'] && 'sending' === $job['files']['status'], 'files while updating: same product again later' );
$answers = array(
	'POST /files/check' => array( 200, array( 'files' => array( array( 'answer' => 'have' ), array( 'answer' => 'have' ) ) ) ),
);
$files = bbc_job_send_files( $family->term_id );
check( is_array( $files ) && 'done' === $files['files']['status'], 'files finish after the update' );
remove_filter( 'pre_http_request', 'bbc_checks_own_pages', 9 );

// Old refusals are unchanged: a refused start still fails the send.
$answers = array( 'POST /api/connector/exports' => array( 422, array( 'error' => 'invalid' ) ) );
$view    = bbc_job_start( $family->term_id, true );
check( is_array( $view ) && 'failed' === $view['status'], 'an invalid start still fails the send' );
$answers = array( 'POST /api/connector/exports' => array( 403, array( 'error' => 'paused' ) ) );
$view    = bbc_job_start( $family->term_id, true );
check( is_wp_error( $view ) && 'bbc_stopped' === $view->get_error_code() && 'sending' === bbc_get_job( $family->term_id )['status'], 'a paused contract stops the start and keeps the send' );

// The step the browser calls: JSON with retry, wait and updating.
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter(
	'wp_die_ajax_handler',
	function () {
		return function ( $message = '' ) {
			if ( is_scalar( $message ) ) {
				echo $message; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test output.
			}
			throw new RuntimeException( 'ajax done' );
		};
	}
);
$answers  = array(
	'GET /api/connector/exports/' => $updating,
	'POST /api/connector/exports' => $updating,
);
$_POST    = array( 'action' => 'bbc_step', 'nonce' => wp_create_nonce( 'bbc_step' ), 'op' => 'start', 'term_id' => (string) $family->term_id );
$_REQUEST = $_POST;
ob_start();
try {
	bbc_ajax_step();
} catch ( RuntimeException $e ) {
	unset( $e );
}
$out = json_decode( (string) ob_get_clean(), true );
check( is_array( $out ) && false === $out['success'] && true === $out['data']['retry'] && 30 === $out['data']['wait'] && true === $out['data']['updating'], 'the browser is told: updating, wait 30 s, try again', wp_json_encode( $out ) );
$_POST['nonce']    = 'wrong';
$_REQUEST['nonce'] = 'wrong';
ob_start();
try {
	bbc_ajax_step();
} catch ( RuntimeException $e ) {
	unset( $e );
}
$out = (string) ob_get_clean();
check( '-1' === trim( $out ) || false !== strpos( $out, '"success":false' ), 'a step without a valid nonce is refused' );
$_POST    = array();
$_REQUEST = array();
remove_all_filters( 'wp_doing_ajax' );
remove_all_filters( 'wp_die_ajax_handler' );

// The screen: no RFID Canada warning on other sites (M10).
$answers = array();
$html    = render_screen();
check( false === strpos( $html, 'RFID Knowledge Review' ) && false === strpos( $html, 'Industry auto-assignment' ), 'a site without RFID Knowledge Review sees no warning about it' );
check( false !== strpos( $html, 'name="send_hidden"' ) && false !== strpos( $html, 'See what is sent' ), 'the screen has the new setting and the preview link' );

$dir = WP_PLUGIN_DIR . '/rfid-knowledge-review';
wp_mkdir_p( $dir );
file_put_contents( $dir . '/rfid-knowledge-review.php', "<?php\n/**\n * Plugin Name: RFID Knowledge Review\n */\n" ); // phpcs:ignore
wp_clean_plugins_cache( false );
$html = render_screen();
check( false !== strpos( $html, 'installed but not active' ), 'with the plugin installed but off, the screen says to activate it' );
eval( 'function rfid_kb_disable_auto_industry_assignment() {}' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- stands in for the RFID plugin's switch.
$html = render_screen();
check( false !== strpos( $html, 'as it should be' ), 'with the switch running, the screen says so' );
unlink( $dir . '/rfid-knowledge-review.php' );
rmdir( $dir );
wp_clean_plugins_cache( false );

// "See what is sent" (M5).
$_GET = array( 'page' => 'brain-bank-connector', 'bbc_preview' => (string) $family->term_id, '_wpnonce' => wp_create_nonce( 'bbc_preview_' . $family->term_id ) );
$html = render_screen();
check( false !== strpos( $html, 'What is sent for one product of Checks Family' ) && false !== strpos( $html, 'operating_temperature' ), 'the preview shows the item for the first product' );
check( false !== strpos( $html, 'api_key' ) && false === strpos( $html, 'should-not-leave' ), 'the preview lists left-out keys by name, never their values' );
$_GET['_wpnonce'] = 'expired';
check( false !== strpos( render_screen(), 'This link has expired' ), 'a preview link without a valid nonce shows nothing' );
$_GET = array();

// A page that only differs by per-request ids and nonces gives the same copy.
$page_a = '<!doctype html><html><body><label for="quantity_6af98aa647041">Qty</label><input id="quantity_6af98aa647041"><input type="hidden" name="woocommerce-nonce" value="a1b2c3d4e5"><script>var s={"restNonce":"abcdef0123"}; var w={wcStoreApiNonceTimestamp: \'1794739613\'};</script><p>SKU ABC_6af98aa647041</p></body></html>';
$page_b = str_replace( array( '6af98aa647041" ', '6af98aa647041">', 'a1b2c3d4e5', 'abcdef0123' ), array( '6af98aa765a9e" ', '6af98aa765a9e">', '9f8e7d6c5b', '0123abcdef' ), str_replace( '1794739613', '1794739614', $page_a ) );
check( $page_a !== $page_b && bbc_stable_page( $page_a ) === bbc_stable_page( $page_b ), 'the same page fetched twice gives the same copy (per-request ids, nonces)' );
check( false !== strpos( bbc_stable_page( $page_a ), 'SKU ABC_6af98aa647041' ), 'text a visitor reads is never changed' );

$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
bbc_own_fetch_setup();
$shuffle_visitor = has_filter( 'woocommerce_product_related_posts_shuffle', '__return_false' );
$_SERVER['HTTP_USER_AGENT'] = 'BrainBankConnector/' . BBC_VERSION . '; ' . home_url( '/' );
bbc_own_fetch_setup();
check( ! $shuffle_visitor && false !== has_filter( 'woocommerce_product_related_posts_shuffle', '__return_false' ), 'related products keep their order only for the connector\'s own read' );
remove_filter( 'woocommerce_product_related_posts_shuffle', '__return_false' );
unset( $_SERVER['HTTP_USER_AGENT'] );

// Clean up.
foreach ( $made as $id ) {
	wp_delete_post( $id, true );
}
delete_option( bbc_job_option( $family->term_id ) );
wp_delete_term( $family->term_id, $tax );
delete_transient( 'bbc_family_counts' );
if ( null === $saved_settings ) {
	delete_option( 'bbc_settings' );
} else {
	update_option( 'bbc_settings', $saved_settings, false );
}

echo $failures ? "$failures check(s) failed.\n" : "All checks passed.\n";
exit( $failures ? 1 : 0 );
