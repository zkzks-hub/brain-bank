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
 * @return array{code:int, data:array|null, error:string, detail:string}
 *         code 0 means the request did not reach Brain Bank.
 */
function bbc_api( $method, $path, $body = null ) {
	if ( ! bbc_is_configured() ) {
		return array( 'code' => 0, 'data' => null, 'error' => 'not_configured', 'detail' => '' );
	}

	$path    = BBC_API_PREFIX . '/' . ltrim( $path, '/' );
	$payload = null === $body ? '' : bbc_json( $body );
	if ( false === $payload ) {
		return array( 'code' => 0, 'data' => null, 'error' => 'encode', 'detail' => json_last_error_msg() );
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
			'timeout'     => 60,
			'redirection' => 0,
			'user-agent'  => 'BrainBankConnector/' . BBC_VERSION . '; ' . home_url( '/' ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return array( 'code' => 0, 'data' => null, 'error' => 'network', 'detail' => $response->get_error_message() );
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

	return array(
		'code'   => $code,
		'data'   => $data,
		'error'  => $error,
		'detail' => isset( $data['detail'] ) && is_string( $data['detail'] ) ? $data['detail'] : '',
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
		'rate_limited'       => __( 'Too many requests a minute. Wait a minute and resume.', 'brain-bank-connector' ),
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

	$ping = array(
		'at'      => $sent,
		'ok'      => $ok,
		'error'   => $ok ? '' : $result['error'],
		'company' => $ok && isset( $result['data']['company'] ) ? (string) $result['data']['company'] : '',
		'skew'    => $ok && isset( $result['data']['server_time'] ) ? (int) $result['data']['server_time'] - $sent : 0,
		'max_chunk_items' => $ok && isset( $result['data']['max_chunk_items'] ) ? (int) $result['data']['max_chunk_items'] : 100,
		'max_items'       => $ok && isset( $result['data']['max_items'] ) ? (int) $result['data']['max_items'] : 20000,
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
