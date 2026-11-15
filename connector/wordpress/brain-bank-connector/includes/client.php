<?php
/**
 * Signed calls to Brain Bank's /api/connector (docs/CONNECTOR.md).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BBC_API_PREFIX = '/api/connector';

/**
 * Send one signed request.
 *
 * @param string     $method GET, POST or PUT.
 * @param string     $path   Under /api/connector, for example '/ping'.
 * @param array|null $body   Encoded as JSON; null sends an empty body.
 * @param int        $timeout Seconds to wait for the answer.
 * @return array{code:int, data:array|null, error:string, detail:string, retry_after:int}
 *         code 0 means the request did not reach Brain Bank. retry_after is
 *         the wait Brain Bank asked for (Retry-After, seconds, at most 120), or 0.
 */
function bbc_api( $method, $path, $body = null, $timeout = 60 ) {
	if ( ! bbc_is_configured() ) {
		return array( 'code' => 0, 'data' => null, 'error' => 'not_configured', 'detail' => '', 'retry_after' => 0 );
	}

	$path    = BBC_API_PREFIX . '/' . ltrim( $path, '/' );
	$payload = null === $body ? '' : bbc_json( $body );
	if ( false === $payload ) {
		return array( 'code' => 0, 'data' => null, 'error' => 'encode', 'detail' => json_last_error_msg(), 'retry_after' => 0 );
	}

	$headers = bbc_signature_headers( bbc_setting( 'connector_id' ), bbc_setting( 'secret' ), $method, $path, $payload );
	$headers['Accept'] = 'application/json';
	if ( '' !== $payload ) {
		$headers['Content-Type'] = 'application/json';
	}
	$user = bbc_setting( 'site_user' );
	if ( '' !== $user ) {
		$headers['Authorization'] = 'Basic ' . base64_encode( $user . ':' . bbc_setting( 'site_password' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	$response = wp_remote_request(
		bbc_setting( 'base_url' ) . $path,
		array(
			'method'      => $method,
			'headers'     => $headers,
			'body'        => '' === $payload ? null : $payload,
			'timeout'     => (int) $timeout,
			'redirection' => 0,
			'user-agent'  => 'BrainBankConnector/' . BBC_VERSION . '; ' . home_url( '/' ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return array( 'code' => 0, 'data' => null, 'error' => 'network', 'detail' => $response->get_error_message(), 'retry_after' => 0 );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	$data = is_array( $data ) ? $data : null;

	$error = '';
	if ( $code < 200 || $code >= 300 ) {
		if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			$error = $data['error'];
		} elseif ( 401 === $code ) {
			$error = 'site_password';
		} elseif ( $code >= 300 && $code < 400 ) {
			$error = 'redirect';
		} else {
			$error = 'http_' . $code;
		}
	}

	$wait = (string) wp_remote_retrieve_header( $response, 'retry-after' );

	return array(
		'code'        => $code,
		'data'        => $data,
		'error'       => $error,
		'detail'      => isset( $data['detail'] ) && is_string( $data['detail'] ) ? $data['detail'] : '',
		'retry_after' => ctype_digit( $wait ) ? min( 120, (int) $wait ) : 0,
	);
}

/**
 * Whether a refusal is passing: out of reach, too many requests, a repeat, an
 * update under way or a server error. The step keeps its place and runs again.
 */
function bbc_is_retryable( array $result ) {
	return 0 === $result['code']
		|| in_array( $result['error'], array( 'rate_limited', 'replayed', 'updating' ), true )
		|| $result['code'] >= 500;
}

/**
 * Whether a refusal is about the connection, not the send: wrong secret,
 * switched off, paused contract, clock. Waiting does not help, but the send
 * is not broken either: it stops, keeps its place, and Resume goes on once
 * the connection is fixed.
 */
function bbc_is_connection_error( array $result ) {
	return in_array(
		$result['error'],
		array( 'not_configured', 'site_password', 'redirect', 'unknown_connector', 'bad_headers', 'clock', 'signature', 'connector_off', 'no_secret', 'paused' ),
		true
	);
}

/** Stop the step and keep the send's place (bbc_is_connection_error). */
function bbc_stopped_error( array $result ) {
	return new WP_Error( 'bbc_stopped', bbc_error_text( $result['error'], $result['detail'] ) . ' ' . __( 'Then press Resume.', 'brain-bank-connector' ) );
}

/**
 * A "try the same step again later" answer for the browser, with the wait
 * Brain Bank asked for.
 */
function bbc_retry_error( array $result, $message = null ) {
	if ( null === $message ) {
		$message = bbc_error_text( $result['error'], 'network' === $result['error'] ? $result['detail'] : '' );
	}

	return new WP_Error(
		'bbc_retry',
		$message,
		array(
			'error'       => (string) $result['error'],
			'retry_after' => isset( $result['retry_after'] ) ? (int) $result['retry_after'] : 0,
		)
	);
}

/** The JSON the plugin sends: the same input always gives the same bytes. */
function bbc_json( $value ) {
	if ( is_array( $value ) && array() === $value ) {
		return '{}';
	}

	return wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
}

/** A refusal code in words, for the admin screen. */
function bbc_error_text( $code, $detail = '' ) {
	$texts = array(
		'not_configured'     => __( 'Enter the Brain Bank address, connector id and secret first.', 'brain-bank-connector' ),
		'network'            => __( 'Brain Bank could not be reached.', 'brain-bank-connector' ),
		'encode'             => __( 'The data could not be encoded as JSON.', 'brain-bank-connector' ),
		'site_password'      => __( 'Brain Bank refused the site password (user or password wrong).', 'brain-bank-connector' ),
		'redirect'           => __( 'Brain Bank answered with a redirect. Check the address (https, with or without www).', 'brain-bank-connector' ),
		'unknown_connector'  => __( 'Brain Bank does not know this connector id.', 'brain-bank-connector' ),
		'bad_headers'        => __( 'The request headers were malformed.', 'brain-bank-connector' ),
		'clock'              => __( 'This computer\'s clock is more than 5 minutes off. Correct the date and time, then try again.', 'brain-bank-connector' ),
		'signature'          => __( 'The secret does not match. Paste the secret shown on Brain Bank\'s Site connection screen.', 'brain-bank-connector' ),
		'replayed'           => __( 'The request was refused as a repeat. Try again.', 'brain-bank-connector' ),
		'connector_off'      => __( 'The connection is switched off in Brain Bank (Accept requests from the site).', 'brain-bank-connector' ),
		'no_secret'          => __( 'Brain Bank has no readable secret for this connector. Make a new secret there.', 'brain-bank-connector' ),
		'paused'             => __( 'The company has no running contract in Brain Bank.', 'brain-bank-connector' ),
		'too_large'          => __( 'A request was larger than 8 MB.', 'brain-bank-connector' ),
		'rate_limited'       => __( 'Brain Bank got too many requests this minute. The send waits and goes on by itself; if it stops, press Resume.', 'brain-bank-connector' ),
		'updating'           => __( 'Brain Bank is being updated, which usually takes under a minute. The send waits and goes on by itself; if it stops, press Resume.', 'brain-bank-connector' ),
		'export_key_taken'   => __( 'This export id was used with other numbers. Start the family again.', 'brain-bank-connector' ),
		'export_failed'      => __( 'Brain Bank marked this export failed (a newer send of the family, or no chunk for 24 hours). Start the family again.', 'brain-bank-connector' ),
		'unknown_export'     => __( 'Brain Bank does not know this export.', 'brain-bank-connector' ),
		'chunk_differs'      => __( 'Products changed while the family was being sent. Start the family again.', 'brain-bank-connector' ),
		'missing_chunks'     => __( 'Some parts did not arrive.', 'brain-bank-connector' ),
		'item_count'         => __( 'Brain Bank counted a different number of products.', 'brain-bank-connector' ),
		'invalid'            => __( 'Brain Bank refused the data as invalid.', 'brain-bank-connector' ),
		'item_too_large'     => __( 'A product\'s data is over 512 KB.', 'brain-bank-connector' ),
		'duplicate_item'     => __( 'A product was sent twice in one export.', 'brain-bank-connector' ),
		'export_not_complete' => __( 'Brain Bank takes files only for a complete export. Send the family again.', 'brain-bank-connector' ),
		'not_in_export'      => __( 'Brain Bank says the export does not name this address for this product (the product changed after the send). Send the family again.', 'brain-bank-connector' ),
		'file_too_large'     => __( 'Brain Bank takes files up to 6 MB.', 'brain-bank-connector' ),
		'not_a_pdf'          => __( 'Brain Bank says the file is not a PDF.', 'brain-bank-connector' ),
		'not_a_page'         => __( 'Brain Bank says the page is not a web page.', 'brain-bank-connector' ),
		'replaced'           => __( 'A newer change batch replaced this one. Check for changes again.', 'brain-bank-connector' ),
		'not_ready'          => __( 'This change batch is not waiting to be applied any more. Check for changes again.', 'brain-bank-connector' ),
		'not_undoable'       => __( 'Only the latest applied change batch, or the one being applied, can be undone.', 'brain-bank-connector' ),
		'wrong_state'        => __( 'Brain Bank says this change batch is in another state. Check for changes again.', 'brain-bank-connector' ),
		'not_finished'       => __( 'Some products of this change batch were not fetched yet. Press Resume.', 'brain-bank-connector' ),
		'unknown_batch'      => __( 'Brain Bank does not know this change batch.', 'brain-bank-connector' ),
		'busy'               => __( 'Another change batch step is running on this site.', 'brain-bank-connector' ),
	);
	$text = isset( $texts[ $code ] ) ? $texts[ $code ] : sprintf( /* translators: %s: error code */ __( 'Brain Bank answered: %s.', 'brain-bank-connector' ), $code );

	return '' === $detail ? $text : $text . ' ' . $detail;
}

/**
 * Test the connection and remember the answer for the screen.
 *
 * @return array{ok:bool, message:string}
 */
function bbc_ping() {
	$sent   = time();
	$result = bbc_api( 'POST', '/ping', array() );
	$ok     = 200 === $result['code'] && ! empty( $result['data']['ok'] );
	$before = bbc_settings_raw()['last_ping'];

	$ping = array(
		'at'      => $sent,
		'ok'      => $ok,
		'error'   => $ok ? '' : $result['error'],
		'company' => $ok && isset( $result['data']['company'] ) ? (string) $result['data']['company'] : '',
		'skew'    => $ok && isset( $result['data']['server_time'] ) ? (int) $result['data']['server_time'] - $sent : 0,
		// A failed test keeps the limits Brain Bank gave last time.
		'max_chunk_items' => $ok && isset( $result['data']['max_chunk_items'] ) ? (int) $result['data']['max_chunk_items'] : ( ! empty( $before['max_chunk_items'] ) ? (int) $before['max_chunk_items'] : 100 ),
		'max_items'       => $ok && isset( $result['data']['max_items'] ) ? (int) $result['data']['max_items'] : ( ! empty( $before['max_items'] ) ? (int) $before['max_items'] : 20000 ),
	);
	bbc_save_settings( array( 'last_ping' => $ping ) );

	if ( ! $ok ) {
		$detail = 'network' === $result['error'] ? $result['detail'] : '';

		return array( 'ok' => false, 'message' => bbc_error_text( $result['error'] ? $result['error'] : 'http_' . $result['code'], $detail ) );
	}

	/* translators: %s: company name in Brain Bank */
	$message = sprintf( __( 'Connected to Brain Bank as %s.', 'brain-bank-connector' ), $ping['company'] );
	if ( abs( $ping['skew'] ) > 60 ) {
		/* translators: %d: seconds */
		$message .= ' ' . sprintf( __( 'Warning: this computer\'s clock differs from Brain Bank by %d seconds; requests fail above 300.', 'brain-bank-connector' ), $ping['skew'] );
	}

	return array( 'ok' => true, 'message' => $message );
}
