<?php
/**
 * Test harness: the website chat box end to end. Switches the chat box on
 * with an enquiry page, then talks to the site's own relay over HTTP as a
 * visitor's browser does (cookie jar, JSON, same-origin headers), with the
 * real Brain Bank saved on Tools > Brain Bank behind it. Addresses come from
 * rest_url() and get_permalink(), so plain and pretty permalinks both work.
 *
 *   php advisor.php /path/to/wordpress http://127.0.0.1:8098 on|off
 *
 * on:  the box shows, a conversation runs (two questions, a rating, the
 *      brief), the enquiry form is sent, refusals are checked.
 * off: run after Brain Bank switched the advisor off: the relay says so, and
 *      the pages stop offering the box (the enquiry page keeps its script).
 *
 * No model is routed in the scratch Brain Bank, so questions are answered
 * "not available, our team can help": the relay, the handoff, the brief and
 * the enquiry are what this proves. Answers themselves are proven by
 * Brain Bank's own tests (tests/Feature/AdvisorTest.php).
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[3] ) ) {
	exit( "Usage: php advisor.php /path/to/wordpress http://site on|off\n" );
}
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require rtrim( $argv[1], '/' ) . '/wp-load.php';
if ( ! function_exists( 'bbc_advisor_relay' ) ) {
	exit( "The Brain Bank Connector plugin 0.5.1 is not active on this site.\n" );
}
$site = rtrim( $argv[2], '/' );
$mode = $argv[3];
$jar  = sys_get_temp_dir() . '/bbc-advisor-e2e-cookies.txt';

$failures = 0;
function check( $ok, $label, $detail = '' ) {
	global $failures;
	echo ( $ok ? '  ok   ' : '  FAIL ' ), $label, ( ! $ok && '' !== $detail ? ' (' . $detail . ')' : '' ), "\n";
	if ( ! $ok ) {
		$failures++;
	}
}

/** One HTTP request as a browser; returns [code, headers, body]. */
function http( $method, $url, $body = null, array $headers = array(), $cookies = true ) {
	global $jar;
	$ch = curl_init( $url );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true,
			CURLOPT_TIMEOUT        => 40,
			CURLOPT_HTTPHEADER     => $headers,
		)
	);
	if ( $cookies ) {
		curl_setopt( $ch, CURLOPT_COOKIEJAR, $jar );
		curl_setopt( $ch, CURLOPT_COOKIEFILE, $jar );
	}
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	$raw  = (string) curl_exec( $ch );
	$size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	curl_close( $ch );

	return array( $code, substr( $raw, 0, $size ), substr( $raw, $size ) );
}

function relay( $action, array $body, array $extra = array(), $cookies = true ) {
	global $site;
	// A header in $extra replaces the browser's own of the same name.
	$headers = array( 'content-type' => 'application/json', 'accept' => 'application/json', 'origin' => $site, 'sec-fetch-site' => 'same-origin' );
	foreach ( $extra as $line ) {
		list( $name, $value ) = array_map( 'trim', explode( ':', $line, 2 ) );
		$headers[ strtolower( $name ) ] = $value;
	}
	$lines = array();
	foreach ( $headers as $name => $value ) {
		$lines[] = $name . ': ' . $value;
	}
	list( $code, $head, $raw ) = http( 'POST', rest_url( 'brain-bank/v1/advisor/' . $action ), wp_json_encode( $body ), $lines, $cookies );
	$data = json_decode( $raw, true );

	return array( $code, is_array( $data ) ? $data : array(), $head );
}

if ( 'on' === $mode ) {
	@unlink( $jar ); // phpcs:ignore
	$page = get_page_by_path( 'contact-us' );
	$page_id = $page ? $page->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Contact us', 'post_name' => 'contact-us', 'post_content' => '[e2e_enquiry_form]' ) );
	bbc_save_settings( array( 'advisor_show' => true, 'advisor_page' => $page_id, 'advisor_color' => '#0b5394' ) );
	$status = bbc_advisor_refresh_status( 15 );
	check( $status['ok'] && $status['enabled'] && $status['available'] && bbc_advisor_live(), 'Brain Bank says the advisor answers for this site', wp_json_encode( $status ) );

	list( $code, , $html ) = http( 'GET', $site . '/', null, array(), false );
	check( 200 === $code && false !== strpos( $html, 'assets/advisor.js' ) && false !== strpos( $html, '"launcher":true' ) && false !== strpos( $html, '--bbc-a-accent:#0b5394' ), 'the home page offers the chat box in the chosen colour' );
	check( false === strpos( $html, 'wp_rest' ) && false === strpos( $html, BBC_ADVISOR_COOKIE ), 'pages carry no nonce and set no cookie (they stay cacheable)' );
	check( false !== strpos( $html, '"enquiryUrl":' . wp_json_encode( get_permalink( $page_id ), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) ), 'the enquiry page is in the settings' );

	list( $code, $data ) = relay( 'start', array( 'consent' => true, 'page' => $site . '/tags/?utm_source=e2e&email=x@y.z' ), array( 'Origin: https://evil.example' ) );
	check( 403 === $code && 'cross_site' === $data['error'], 'a request from another site is refused' );

	list( $code, $data, $head ) = relay( 'start', array( 'consent' => true, 'page' => $site . '/tags/?utm_source=e2e&email=x@y.z' ) );
	check( 201 === $code && 32 === strlen( $data['conversation'] ) && 0 === strpos( $data['ref'], 'W-' ), 'consent starts a conversation', $code . ' ' . wp_json_encode( $data ) );
	check( 1 === preg_match( '/^set-cookie: ' . BBC_ADVISOR_COOKIE . '=[a-f0-9]{32};[^\r\n]*httponly/im', $head ) && 1 === preg_match( '/^set-cookie: ' . BBC_ADVISOR_COOKIE . '=[^\r\n]*samesite=lax/im', $head ), 'the visitor cookie is first party, HttpOnly, SameSite=Lax' );
	check( false !== stripos( $head, 'cache-control: no-store' ), 'relay answers are not cached' );
	$handle = $data['conversation'];

	list( $code, $data ) = relay( 'message', array( 'conversation' => $handle, 'question' => 'Which tag reads on metal containers?' ) );
	check( 429 === $code && 'too_fast' === $data['error'], 'a first question within two seconds is refused (a person reads the consent line first)' );
	sleep( 3 );
	list( $code, $data ) = relay( 'message', array( 'conversation' => $handle, 'question' => 'Which tag reads on metal containers?', 'page' => $site . '/tags/' ) );
	check( 200 === $code && in_array( $data['status'], array( 'failed', 'not_answered' ), true ) && 1 === $data['turn'], 'a question is relayed to Brain Bank and answered', $code . ' ' . wp_json_encode( $data ) );
	list( $code, $data ) = relay( 'message', array( 'conversation' => $handle, 'question' => 'What is the price of 500 tags?' ) );
	check( 200 === $code && $data['handoff']['offered'] && 'price' === $data['handoff']['reason'] && '' !== $data['handoff']['say'], 'a price question offers the team', wp_json_encode( $data ) );
	list( $code ) = relay( 'feedback', array( 'conversation' => $handle, 'turn' => 1, 'rating' => 'down' ) );
	check( 200 === $code, 'a rating is relayed' );

	list( $code, $data ) = relay( 'message', array( 'conversation' => $handle, 'question' => 'Hello again' ), array(), false );
	check( 404 === $code && 'not_found' === $data['error'], 'without the cookie the conversation is not found' );

	list( $code, $data ) = relay( 'brief', array( 'conversation' => $handle ) );
	$brief = isset( $data['brief'] ) ? $data['brief'] : '';
	check( 200 === $code && 0 === strpos( $brief, 'Website chat W-' ) && false !== strpos( $brief, "1. Which tag reads on metal containers?\n2. What is the price of 500 tags?" ) && false !== strpos( $brief, 'Passed to the team for: Price' ), 'the brief lists the questions and why the team takes over', $brief );
	check( false === strpos( $brief, $handle ) && false === strpos( $brief, 'utm_source' ), 'the brief holds neither the handle nor the query' );

	// The enquiry form, sent with the chat's hidden field: the conversation becomes an enquiry.
	list( $code ) = http( 'POST', $site . '/wp-admin/admin-post.php', http_build_query( array( 'action' => 'e2e_enquiry', 'your-name' => 'Test', 'your-email' => 'test@example.test', 'message' => $brief, BBC_ADVISOR_FIELD => $handle ) ), array( 'Content-Type: application/x-www-form-urlencoded', 'Referer: ' . get_permalink( $page_id ) ) );
	check( 302 === $code && false === get_option( BBC_ADVISOR_LEADS ), 'the sent form told Brain Bank at once', (string) $code );
}

if ( 'off' === $mode ) {
	list( $code, $data ) = relay( 'start', array( 'consent' => true ) );
	check( 403 === $code && 'advisor_off' === $data['error'], 'switched off in Brain Bank: the relay says so', $code . ' ' . wp_json_encode( $data ) );
	wp_cache_delete( BBC_ADVISOR_STATUS, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	check( ! bbc_advisor_live(), 'and the site stops offering the box at once' );
	list( , , $html ) = http( 'GET', $site . '/', null, array(), false );
	check( false === strpos( $html, 'assets/advisor.js' ), 'pages no longer load the chat box' );
	list( , , $html ) = http( 'GET', get_permalink( get_page_by_path( 'contact-us' ) ), null, array(), false );
	check( false !== strpos( $html, 'assets/advisor.js' ) && false !== strpos( $html, '"launcher":false' ), 'the enquiry page keeps its script, to fill in the form, without the button' );
	bbc_save_settings( array( 'advisor_show' => false ) );
}

echo $failures ? "$failures check(s) failed.\n" : "Chat box checks passed.\n";
exit( $failures ? 1 : 0 );
