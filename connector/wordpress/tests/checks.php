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
		$GLOBALS['bbc_check_bodies'][ $args['method'] . ' ' . $path ] = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null;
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
check( '0.5.1' === BBC_VERSION && BBC_VERSION === $header['Version'], 'version 0.5.1 in the header and the constant' );
check( 'tab' === bbc_setting( 'display' ), 'after the upgrade, applied public facts show in a product tab' );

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

// Change batches (0.4.0): apply, undo, full batches, refusals, the product tab.
$fact = function ( $id, $kind, $attribute, $value, $unit = null ) {
	return array( 'id' => $id, 'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit );
};
$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Not a product', 'post_status' => 'publish' ) );
$made[]  = $page_id;
check( false === bbc_write_product_facts( $page_id, array( $fact( 1, 'spec', 'Chip', 'X' ) ), 1 ), 'facts are never written on something that is not a product' );
check( '' === (string) get_post_meta( $page_id, BBC_FACTS_META, true ), 'the page got no facts' );

$draft = $ids['draft'];
bbc_write_product_facts( $draft, array( $fact( 9, 'spec', 'Old', 'value' ) ), 6 );
$state = array( 'number' => 7, 'status' => 'applying', 'full' => false, 'products_set' => 2, 'products_cleared' => 1, 'facts' => 3, 'facts_removed' => 1, 'more' => 0 );
$answers = array(
	'POST /site-batches/7/start'  => array( 200, $state ),
	'POST /site-batches/7/items'  => array(
		200,
		array(
			'items' => array(
				array( 'site_id' => $pub, 'action' => 'set', 'facts' => array( $fact( 2, 'application', 'Use', 'Metal racks' ), $fact( 1, 'spec', 'Response time', '<5', 'ms' ), $fact( 3, 'spec', 'Note', '<script>alert(1)</script>' ), $fact( 4, 'recipe', 'Secret', 'never' ) ) ),
				array( 'site_id' => $draft, 'action' => 'clear', 'facts' => array() ),
				array( 'site_id' => 999999, 'action' => 'set', 'facts' => array( $fact( 5, 'spec', 'Chip', 'Y' ) ) ),
			),
			'next'  => null,
		),
	),
	'POST /site-batches/7/finish' => array( 200, array( 'status' => 'applied' ) + $state ),
	'GET /site-batches'           => array( 200, array( 'ready' => null, 'working' => null, 'undoable' => array( 'status' => 'applied', 'applied_by' => 'Admin' ) + $state, 'recent' => array(), 'shown' => array( 'products' => 1, 'facts' => 3 ), 'page_max' => 50 ) ),
);
$view = bbc_sync_start( 7, 'apply' );
check( is_array( $view ) && 'pages' === $view['step'] && 3 === $view['total'], 'Apply starts the batch in Brain Bank and keeps its place', is_wp_error( $view ) ? $view->get_error_message() : '' );
$sent_start = $GLOBALS['bbc_check_bodies']['POST /api/connector/site-batches/7/start'];
check( 'apply' === $sent_start['mode'] && '0.5.1' === $sent_start['plugin_version'] && '' !== $sent_start['site_user'], 'the start names the mode, the plugin version and the site user' );
$view = bbc_sync_page();
check( is_array( $view ) && 'finish' === $view['step'] && 3 === $view['done'], 'one page writes every product of a small batch' );
$shown = bbc_product_facts( $pub );
check( array( 2, 1, 3 ) === array_column( $shown, 'id' ), 'the product holds the facts it was sent, and an unknown kind is dropped', implode( ',', array_column( $shown, 'id' ) ) );
check( '<5' === $shown[1]['value'] && 'ms' === $shown[1]['unit'], 'values are kept as written ("<5 ms" stays)' );
check( 7 === (int) get_post_meta( $pub, BBC_BATCH_META, true ), 'the product remembers the batch that wrote it' );
check( array() === bbc_product_facts( $draft ) && '' === (string) get_post_meta( $draft, BBC_BATCH_META, true ), 'a cleared product loses its facts' );
$job = bbc_get_sync_job();
check( array( 999999 ) === $job['missing'], 'a product not on this site is listed as missing' );
$view = bbc_sync_finish();
$sent_finish = $GLOBALS['bbc_check_bodies']['POST /api/connector/site-batches/7/finish'];
check( is_array( $view ) && 'done' === $view['step'] && null === bbc_get_sync_job(), 'Brain Bank is told and the batch is done', is_wp_error( $view ) ? $view->get_error_message() : '' );
check( array( 999999 ) === $sent_finish['missing'] && 'apply' === $sent_finish['mode'], 'the finish names the missing products' );
check( false !== strpos( $view['message'], '1 product is no longer on this site' ), 'the message says a product was skipped', $view['message'] );
$log = get_option( 'bbc_sync_log' );
check( 7 === $log[0]['number'] && 'apply' === $log[0]['mode'], 'the site keeps a short log of what it applied' );

// The product page: a tab, escaped, grouped, never for the plugin's own page reads.
$html = bbc_details_html( $pub );
check( false !== strpos( $html, '&lt;script&gt;' ) && false === strpos( $html, '<script>' ), 'the block is escaped' );
check( false !== strpos( $html, '&lt;5 ms' ), 'a value with its unit is shown as written' );
check( strpos( $html, 'Specifications' ) < strpos( $html, 'Applications' ) && false !== strpos( $html, 'data-brain-bank-details="1"' ), 'specifications come first, and the block is marked' );
check( false === stripos( $html, 'brain bank' ) && false === stripos( $html, 'generated' ), 'visitors see the facts only, with no word about where they come from' );
$GLOBALS['product'] = wc_get_product( $pub );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
$tabs = bbc_product_tab( array() );
check( isset( $tabs['brain_bank_details'] ) && 'Technical details' === $tabs['brain_bank_details']['title'], 'a product with facts gets the Technical details tab' );
bbc_save_settings( array( 'tab_title' => 'Specs' ) );
$tabs = bbc_product_tab( array() );
check( 'Specs' === $tabs['brain_bank_details']['title'], 'the tab title can be changed' );
bbc_save_settings( array( 'display' => 'none', 'tab_title' => '' ) );
check( array() === bbc_product_tab( array() ), 'no tab when the setting says not to show them' );
bbc_save_settings( array( 'display' => 'tab' ) );
$_SERVER['HTTP_USER_AGENT'] = 'BrainBankConnector/' . BBC_VERSION . '; ' . home_url( '/' );
check( array() === bbc_product_tab( array() ) && '' === bbc_details_shortcode( array( 'product' => $pub ) ), 'the plugin\'s own page reads never show the block' );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
check( '' !== bbc_details_shortcode( array( 'product' => $pub ) ) && '' === bbc_details_shortcode( array( 'product' => $draft ) ), 'the shortcode shows published products only' );
$GLOBALS['product'] = wc_get_product( $draft );
check( array() === bbc_product_tab( array() ), 'a product without facts gets no tab' );
unset( $GLOBALS['product'], $_SERVER['HTTP_USER_AGENT'] );
$cached = '<main><p>Tag</p>' . $html . '<p>Contact us</p></main>';
check( false === strpos( bbc_stable_page( $cached ), 'Response time' ) && false !== strpos( bbc_stable_page( $cached ), 'Contact us' ), 'a cached page sent as a source loses the block, nothing else' );

// The screen: the latest applied batch can be undone.
delete_option( 'bbc_sync_status' );
$html = render_screen();
check( false !== strpos( $html, 'Latest applied: change batch 7' ) && false !== strpos( $html, 'data-mode="undo"' ), 'the screen offers Undo for the latest applied batch' );

// Undo, with a busy answer on the way and a lock held by another step.
$undo_state = array( 'status' => 'undoing' ) + $state;
$answers = array(
	'POST /site-batches/7/start'  => array( 200, $undo_state ),
	'POST /site-batches/7/items'  => array( 503, array( 'error' => 'updating' ), array( 'retry-after' => '30' ) ),
	'POST /site-batches/7/finish' => array( 200, array( 'status' => 'undone' ) + $state ),
	'GET /site-batches'           => array( 200, array( 'ready' => null, 'working' => null, 'undoable' => null, 'recent' => array(), 'shown' => array( 'products' => 0, 'facts' => 0 ), 'page_max' => 50 ) ),
);
$view = bbc_sync_start( 7, 'undo' );
check( is_array( $view ) && 'undo' === $view['mode'] && 0 === $view['done'], 'Undo starts again from the first product' );
$retry = bbc_sync_page();
check( is_wp_error( $retry ) && 'bbc_retry' === $retry->get_error_code() && 0 === bbc_get_sync_job()['after'], 'Brain Bank updating: the step waits and keeps its place' );
add_option( 'bbc_sync_lock', time() + 60, '', false );
$busy = bbc_sync_page();
check( is_wp_error( $busy ) && 'bbc_retry' === $busy->get_error_code(), 'two steps never run at once' );
bbc_sync_unlock();
$answers['POST /site-batches/7/items'] = array( 200, array( 'items' => array( array( 'site_id' => $pub, 'action' => 'set', 'facts' => array( $fact( 1, 'spec', 'Response time', '<5', 'ms' ) ) ), array( 'site_id' => $draft, 'action' => 'clear', 'facts' => array() ) ), 'next' => null ) );
bbc_sync_page();
$view = bbc_sync_finish();
check( is_array( $view ) && 'done' === $view['step'] && array( 1 ) === array_column( bbc_product_facts( $pub ), 'id' ), 'the undo writes what Brain Bank says the product showed before' );

// A refusal ends the batch on this site and asks Brain Bank again.
$answers = array(
	'POST /site-batches/8/start' => array( 409, array( 'error' => 'replaced', 'detail' => 'A newer change batch replaced this one.' ) ),
	'GET /site-batches'          => array( 200, array( 'ready' => array( 'number' => 9 ) + $state, 'working' => null, 'undoable' => null, 'recent' => array(), 'shown' => array( 'products' => 1, 'facts' => 1 ), 'page_max' => 50 ) ),
);
$refused = bbc_sync_start( 8, 'apply' );
check( is_wp_error( $refused ) && 'bbc_failed' === $refused->get_error_code() && false !== strpos( $refused->get_error_message(), 'newer change batch' ), 'a replaced batch is refused with words' );
check( 9 === (int) bbc_sync_status()['data']['ready']['number'], 'the screen then shows the newer batch' );
$answers['POST /site-batches/8/start'] = array( 401, array( 'error' => 'signature' ) );
$stopped = bbc_sync_start( 8, 'apply' );
check( is_wp_error( $stopped ) && 'bbc_stopped' === $stopped->get_error_code(), 'a connection refusal stops with the place kept' );

// The ready batch on the screen, with its list.
$answers['POST /site-batches/9/items'] = array( 200, array( 'items' => array( array( 'site_id' => $pub, 'action' => 'set', 'facts' => array( $fact( 1, 'spec', 'Response time', '<4', 'ms' ) ), 'before' => array() ) ), 'next' => null ) );
$_GET = array( 'page' => 'brain-bank-connector', 'bbc_sync_preview' => '9', '_wpnonce' => wp_create_nonce( 'bbc_sync_preview_9' ) );
$html = render_screen();
check( false !== strpos( $html, 'Change batch 9 waits to be applied' ) && false !== strpos( $html, 'Apply this batch soon' ), 'the screen shows the waiting batch, and that facts leave the site' );
check( false !== strpos( $html, 'Change batch 9, product by product' ) && false !== strpos( $html, 'Response time: &lt;4 ms' ) && false !== strpos( $html, 'Response time: &lt;5 ms' ), 'See the list shows each product now and after, escaped' );
$_GET['_wpnonce'] = 'expired';
check( false !== strpos( render_screen(), 'This link has expired. Press &quot;See the list&quot; again.' ) || false !== strpos( render_screen(), 'This link has expired. Press "See the list" again.' ), 'a list link without a valid nonce shows nothing' );
$_GET = array();

// A full batch clears products it did not write.
$other = $ids['private'];
bbc_write_product_facts( $other, array( $fact( 8, 'spec', 'Stale', 'value' ) ), 3 );
$full_state = array( 'number' => 10, 'status' => 'applying', 'full' => true, 'products_set' => 1, 'products_cleared' => 0, 'facts' => 1, 'facts_removed' => 0, 'more' => 0 );
$answers = array(
	'POST /site-batches/10/start'  => array( 200, $full_state ),
	'POST /site-batches/10/items'  => array( 200, array( 'items' => array( array( 'site_id' => $pub, 'action' => 'set', 'facts' => array( $fact( 1, 'spec', 'Response time', '<4', 'ms' ) ) ) ), 'next' => null ) ),
	'POST /site-batches/10/finish' => array( 200, array( 'status' => 'applied' ) + $full_state ),
	'GET /site-batches'            => array( 200, array( 'ready' => null, 'working' => null, 'undoable' => null, 'recent' => array(), 'shown' => array( 'products' => 1, 'facts' => 1 ), 'page_max' => 50 ) ),
);
bbc_sync_start( 10, 'apply' );
$view = bbc_sync_page();
check( 'cleanup' === $view['step'], 'a full batch clears the rest after its pages' );
$view = bbc_sync_cleanup();
check( 'finish' === $view['step'] && array() === bbc_product_facts( $other ) && array( 1 ) === array_column( bbc_product_facts( $pub ), 'id' ), 'products the full batch did not name are cleared; its own stay' );
bbc_sync_finish();
delete_option( 'bbc_sync_log' );
delete_option( 'bbc_sync_status' );

// The website chat box (0.5.0): settings, the relay, its guards, Brain Bank's answers passed on safely, the enquiry form.
echo "Website chat box\n";
$relay = function ( $action, $body, array $headers = array() ) {
	$request = new WP_REST_Request( 'POST', '/brain-bank/v1/advisor/' . $action );
	$request->set_header( 'content-type', isset( $headers['content-type'] ) ? $headers['content-type'] : 'application/json' );
	foreach ( $headers as $name => $value ) {
		$request->set_header( $name, $value );
	}
	$request->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );

	return rest_do_request( $request );
};
$sent = function ( $key ) {
	return isset( $GLOBALS['bbc_check_bodies'][ $key ] ) ? $GLOBALS['bbc_check_bodies'][ $key ] : null;
};
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
unset( $_COOKIE[ BBC_ADVISOR_COOKIE ] );
// Generous limits while the relay is tried; the real ones are checked at the end.
$loose = function () {
	return array_fill_keys( array( 'start', 'message', 'feedback', 'brief' ), array( array( 1000, 60 ) ) );
};
add_filter( 'bbc_advisor_limits', $loose );
delete_option( BBC_ADVISOR_STATUS );
delete_option( BBC_ADVISOR_LEADS );

check( false === bbc_advisor_settings()['show'] && ! bbc_advisor_live(), 'the chat box is off after the upgrade' );
$routes = rest_get_server()->get_routes();
check( isset( $routes['/brain-bank/v1/advisor/(?P<action>start|message|feedback|brief)'] ), 'the relay route is registered' );
$calls = array();
$r     = $relay( 'start', array( 'consent' => true ) );
check( 403 === $r->get_status() && array( 'error' => 'advisor_off' ) === $r->get_data() && array() === $calls, 'while it is off, the relay refuses without calling Brain Bank' );

// Settings.
$page_id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Contact us', 'post_content' => '<form data-bbc-enquiry><textarea name="message"></textarea></form>' ) );
$errors  = array();
$values  = bbc_advisor_values( array( 'advisor_show' => '1', 'advisor_page' => '0' ), $errors );
check( 1 === count( $errors ) && false === $values['advisor_show'], 'switching it on needs the enquiry form page' );
$errors = array();
$values = bbc_advisor_values( array( 'advisor_show' => '1', 'advisor_page' => (string) $page_id, 'advisor_form' => '</style><script>alert(1)</script>', 'advisor_field' => 'textarea[name*="message"]', 'advisor_color' => '#ABCDEF', 'advisor_side' => 'left', 'advisor_label' => str_repeat( 'x', 90 ) ), $errors );
check( 1 === count( $errors ) && ! isset( $values['advisor_form'] ) && 'textarea[name*="message"]' === $values['advisor_field'], 'a selector that could end the style or script is refused' );
check( '#abcdef' === $values['advisor_color'] && 'left' === $values['advisor_side'] && 40 === strlen( $values['advisor_label'] ), 'colour, side and label are cleaned' );
$errors = array();
$values = bbc_advisor_values( array( 'advisor_show' => '1', 'advisor_page' => (string) $page_id, 'advisor_color' => '#abcdef', 'advisor_color_theme' => '1' ), $errors );
check( array() === $errors && '' === $values['advisor_color'], '"Use the theme\'s main colour" keeps no colour of its own' );
bbc_save_settings( $values );
check( $page_id === bbc_advisor_enquiry_page() && '' === bbc_advisor_clean_selector( 'a{}</style>' ), 'the enquiry page is saved' );

$c = function ( $accent ) {
	bbc_save_settings( array( 'advisor_color' => $accent ) );
	return bbc_advisor_colors();
};
check( array( 'accent' => '#ffeb3b', 'on' => '#111111', 'link' => '#1f2937' ) === $c( '#ffeb3b' ), 'a light colour gets dark text, and links stay readable on white' );
check( array( 'accent' => '#0b5394', 'on' => '#ffffff', 'link' => '#0b5394' ) === $c( '#0b5394' ), 'a dark colour gets white text and is the link colour' );
bbc_save_settings( array( 'advisor_color' => '' ) );

// Nothing a visitor reads says how answers are made.
$words = implode( ' ', bbc_advisor_texts() );
check( ! preg_match( '/\b(ai|a\.i\.|bot|chatbot|artificial|generated|model|gpt|llm|machine|brain bank|robot|automatic|automated)\b/i', $words ), 'no visitor text says how answers are made', $words );
check( false !== strpos( bbc_advisor_texts()['consent'], '90 days' ) && false !== strpos( bbc_advisor_texts()['consent'], '730 days' ), 'the consent line names the retention days' );

// Status: asked of Brain Bank by WP-Cron, never while a page is built.
$answers = array( 'GET /advisor/status' => array( 200, array( 'enabled' => true, 'available' => true, 'topics' => array( 'Tags', 'Readers <b>' ), 'retention_days' => 30, 'lead_days' => 730 ) ) );
bbc_advisor_schedule();
check( false !== wp_next_scheduled( BBC_ADVISOR_CRON ), 'switched on, the status check is scheduled' );
do_action( BBC_ADVISOR_CRON );
$st = bbc_advisor_status();
check( bbc_advisor_live() && array( 'Tags', 'Readers <b>' ) === $st['topics'] && 30 === $st['retention_days'], 'the status run keeps what Brain Bank says' );
$answers = array();
bbc_advisor_refresh_status();
check( bbc_advisor_live() && false === bbc_advisor_status()['ok'], 'Brain Bank out of reach once: the box stays a while' );
bbc_advisor_note_status( array( 'ok_at' => time() - BBC_ADVISOR_STALE - 5 ) );
check( ! bbc_advisor_live(), 'out of reach for half an hour: the box hides' );
bbc_advisor_note_status( array( 'ok' => true, 'ok_at' => time() ) );

// Start: consent, cookie, the page without query.
$handle  = str_repeat( 'Ab1', 10 ) . 'Zz';
$answers = array( 'POST /advisor/conversations' => array( 201, array( 'conversation' => $handle, 'ref' => 'W-7', 'turns_left' => 12, 'note' => 'x', 'topics' => array( 'Tags' ), 'extra' => 'not passed' ) ) );
$calls   = array();
$r       = $relay( 'start', array( 'page' => home_url( '/x/' ) ) );
check( 422 === $r->get_status() && array() === $calls && ! isset( $_COOKIE[ BBC_ADVISOR_COOKIE ] ), 'no consent: refused, no cookie, no call' );
$r = $relay( 'start', array( 'consent' => true, 'page' => home_url( '/tags/mt-100/?utm_source=x&email=a@b.c#top' ) ) );
$visitor = isset( $_COOKIE[ BBC_ADVISOR_COOKIE ] ) ? $_COOKIE[ BBC_ADVISOR_COOKIE ] : '';
$body    = $sent( 'POST /api/connector/advisor/conversations' );
check( 201 === $r->get_status() && array( 'conversation' => $handle, 'ref' => 'W-7', 'turns_left' => 12, 'topics' => array( 'Tags' ) ) === $r->get_data(), 'start relays and passes on only what the chat box shows' );
check( 1 === preg_match( '/^[a-f0-9]{32}$/', $visitor ) && $visitor === $body['visitor'] && true === $body['consent'], 'the visitor id is made at consent and sent with it' );
check( home_url( '/tags/mt-100/' ) === $body['page'], 'the page goes without query and fragment' );
check( 'no-store, private' === $r->get_headers()['Cache-Control'], 'relay answers are never cached' );
$relay( 'start', array( 'consent' => true, 'page' => 'https://evil.example/x' ) );
check( '' === $sent( 'POST /api/connector/advisor/conversations' )['page'], 'a page of another site is not sent' );

// Guards: another site, a form post, too many questions.
$calls = array();
$r1    = $relay( 'start', array( 'consent' => true ), array( 'origin' => 'https://evil.example' ) );
$r2    = $relay( 'start', array( 'consent' => true ), array( 'sec_fetch_site' => 'cross-site' ) );
$r3    = $relay( 'start', 'consent=1', array( 'content-type' => 'application/x-www-form-urlencoded' ) );
check( 403 === $r1->get_status() && 403 === $r2->get_status() && 415 === $r3->get_status() && array() === $calls, 'requests from another site, and non-JSON posts, are refused before Brain Bank' );
$r = $relay( 'start', array( 'consent' => true ), array( 'origin' => home_url(), 'sec_fetch_site' => 'same-origin' ) );
check( 201 === $r->get_status(), 'the site\'s own pages pass' );

// A question: Brain Bank's answer, cleaned; only links to this site.
$turn    = array(
	'conversation' => $handle, 'turn' => 1, 'status' => 'answered', 'answer' => array( array( 'text' => "Reads 6 m.\x07", 'sources' => array( 1 ) ) ),
	'sources' => array( array( 'n' => 1, 'product' => 'MT-100', 'attribute' => 'Read range', 'value' => '6 m', 'fact_id' => 501 ) ),
	'products' => array( array( 'title' => 'MT-100', 'code' => 'MT-100', 'url' => home_url( '/p/mt-100/' ) ), array( 'title' => 'Elsewhere', 'code' => null, 'url' => 'https://evil.example/p' ), array( 'title' => 'Script', 'url' => 'javascript:alert(1)' ) ),
	'clarify' => null, 'say' => null, 'handoff' => array( 'offered' => false, 'reason' => null, 'say' => null ), 'note' => 'Check the details with our team before you order.', 'turns_left' => 11,
);
$answers = array( 'POST /messages' => array( 200, $turn ) );
$r       = $relay( 'message', array( 'conversation' => $handle, 'question' => '  How far does it read?  ', 'page' => home_url( '/p/' ) ) );
$d       = $r->get_data();
check( 200 === $r->get_status() && 'Reads 6 m.' === $d['answer'][0]['text'] && 'answered' === $d['status'] && 11 === $d['turns_left'], 'a turn is relayed and its text cleaned' );
check( home_url( '/p/mt-100/' ) === $d['products'][0]['url'] && '' === $d['products'][1]['url'] && '' === $d['products'][2]['url'], 'product links are kept only when they point at this site' );
check( ! isset( $d['sources'][0]['fact_id'] ) && ! isset( $d['conversation'] ), 'fields the chat box does not show are not passed on' );
check( 'How far does it read?' === $sent( 'POST /api/connector/advisor/conversations/' . $handle . '/messages' )['question'] && $visitor === $sent( 'POST /api/connector/advisor/conversations/' . $handle . '/messages' )['visitor'], 'the question and the cookie\'s visitor id go to Brain Bank' );
$calls = array();
$short = $relay( 'message', array( 'conversation' => $handle, 'question' => 'x' ) );
$long  = $relay( 'message', array( 'conversation' => $handle, 'question' => str_repeat( 'é', 501 ) ) );
$bad   = $relay( 'message', array( 'conversation' => '../../ping', 'question' => 'Hello there' ) );
check( 422 === $short->get_status() && 422 === $long->get_status() && 404 === $bad->get_status() && array() === $calls, 'too short, too long, or a bad handle: refused here' );
$keep = $_COOKIE[ BBC_ADVISOR_COOKIE ];
unset( $_COOKIE[ BBC_ADVISOR_COOKIE ] );
$r = $relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello there' ) );
check( 404 === $r->get_status() && array() === $calls, 'no cookie: "not found", so the chat box starts again' );
$_COOKIE[ BBC_ADVISOR_COOKIE ] = $keep;

// Brain Bank's refusals: passed on, or "unavailable" (never how the site is wired).
$cases = array(
	array( array( 410, array( 'error' => 'ended' ) ), 410, 'ended' ),
	array( array( 429, array( 'error' => 'too_fast' ), array( 'retry-after' => '2' ) ), 429, 'too_fast' ),
	array( array( 409, array( 'error' => 'busy' ) ), 409, 'busy' ),
	array( array( 401, array( 'error' => 'signature' ) ), 503, 'unavailable' ),
	array( array( 503, array( 'error' => 'updating' ) ), 503, 'unavailable' ),
	array( array( 500, array( 'message' => 'Server Error' ) ), 503, 'unavailable' ),
);
foreach ( $cases as $case ) {
	$answers = array( 'POST /messages' => $case[0] );
	$r       = $relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello there' ) );
	check( $case[1] === $r->get_status() && array( 'error' => $case[2] ) === $r->get_data(), "Brain Bank {$case[0][0]} becomes {$case[1]} {$case[2]}" );
}
$answers = array( 'POST /messages' => array( 429, array( 'error' => 'too_fast' ), array( 'retry-after' => '2' ) ) );
check( '2' === $relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello there' ) )->get_headers()['Retry-After'], 'Retry-After is passed on' );
check( 'signature' === bbc_advisor_status()['error'], 'a connection refusal is kept for the admin screen' );
$answers = array();
$r       = $relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello there' ) );
check( 503 === $r->get_status() && '30' === $r->get_headers()['Retry-After'], 'Brain Bank out of reach: unavailable, try in 30 s' );
$answers = array( 'POST /messages' => array( 403, array( 'error' => 'advisor_off' ) ) );
$r       = $relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello there' ) );
check( 403 === $r->get_status() && ! bbc_advisor_live(), 'switched off in Brain Bank: the next pages hide the box at once' );
bbc_advisor_note_status( array( 'enabled' => true, 'available' => true, 'ok' => true, 'ok_at' => time(), 'error' => '' ) );

// Limits per visitor address on this site.
remove_filter( 'bbc_advisor_limits', $loose );
add_filter( 'bbc_advisor_limits', $tight = function () {
	return array( 'feedback' => array( array( 2, 60 ) ) );
} );
$answers = array( 'POST /feedback' => array( 200, array( 'ok' => true ) ) );
$f1      = $relay( 'feedback', array( 'conversation' => $handle, 'turn' => 1, 'rating' => 'up' ) );
$f2      = $relay( 'feedback', array( 'conversation' => $handle, 'turn' => 1, 'rating' => 'nonsense' ) );
$f3      = $relay( 'feedback', array( 'conversation' => $handle, 'turn' => 1, 'rating' => 'down' ) );
check( 200 === $f1->get_status() && null === $sent( 'POST /api/connector/advisor/conversations/' . $handle . '/feedback' )['rating'] && 429 === $f3->get_status() && 'rate_limited' === $f3->get_data()['error'], 'ratings are relayed (unknown = taken back), and an address is limited' );
remove_filter( 'bbc_advisor_limits', $tight );

// The brief: lines kept, control characters out.
$answers = array( 'POST /brief' => array( 200, array( 'conversation' => $handle, 'ref' => 'W-7', 'brief' => "Website chat W-7\nTheir questions\x07\n1. <b>Tags</b>?" ) ) );
$r       = $relay( 'brief', array( 'conversation' => $handle ) );
check( 200 === $r->get_status() && array( 'ref' => 'W-7', 'brief' => "Website chat W-7\nTheir questions \n1. <b>Tags</b>?" ) === $r->get_data(), 'the brief keeps its lines and nothing else' );

// The enquiry form was sent: the conversation becomes an enquiry; a failure waits for WP-Cron.
$calls = array();
do_action( 'elementor_pro/forms/new_record' );
check( array() === $calls, 'a form without the chat\'s hidden field tells Brain Bank nothing' );
$_POST[ BBC_ADVISOR_FIELD ] = $handle;
$answers = array( 'POST /lead' => array( 503, array( 'error' => 'updating' ) ) );
do_action( 'wpcf7_mail_sent' );
$queue = get_option( BBC_ADVISOR_LEADS );
check( array( 'POST /api/connector/advisor/conversations/' . $handle . '/lead' ) === $calls && $visitor === $sent( 'POST /api/connector/advisor/conversations/' . $handle . '/lead' )['visitor'], 'a sent form with the field tells Brain Bank, with the cookie\'s visitor id' );
check( is_array( $queue ) && 1 === count( $queue ) && $handle === $queue[0]['handle'], 'Brain Bank updating: the enquiry waits in the queue' );
$answers = array( 'POST /lead' => array( 200, array( 'ok' => true, 'ref' => 'W-7', 'first' => true ) ) );
bbc_advisor_flush_leads();
check( false === get_option( BBC_ADVISOR_LEADS ), 'the next run tells Brain Bank and empties the queue' );
unset( $_POST[ BBC_ADVISOR_FIELD ] );

// The real limits: ten questions a minute from one address.
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . wp_rand( 1, 250 );
$answers = array( 'POST /messages' => array( 200, $turn ) );
$codes   = array();
for ( $i = 0; $i < 11; $i++ ) {
	$codes[] = $relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello there' ) )->get_status();
}
check( array_fill( 0, 10, 200 ) === array_slice( $codes, 0, 10 ) && 429 === $codes[10], 'one address: ten questions a minute, then "wait"', implode( ',', $codes ) );

// Switched off: no more runs.
bbc_save_settings( array( 'advisor_show' => false ) );
bbc_advisor_schedule();
check( false === wp_next_scheduled( BBC_ADVISOR_CRON ), 'switched off, the status check is no longer scheduled' );
wp_delete_post( $page_id, true );
delete_option( BBC_ADVISOR_STATUS );
unset( $_COOKIE[ BBC_ADVISOR_COOKIE ] );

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
