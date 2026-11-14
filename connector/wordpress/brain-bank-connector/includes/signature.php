<?php
/**
 * Request signing (docs/CONNECTOR.md, "Signing").
 *
 * Plain PHP with no WordPress calls, so Brain Bank's own tests can load this
 * file and check it against the server's App\Connector\Signature.
 *
 * Signed text: v1 \n time \n nonce \n METHOD \n /path \n sha256(body)
 */

if ( ! defined( 'BBC_SIGNATURE_LOADED' ) ) {
	define( 'BBC_SIGNATURE_LOADED', true );

	/**
	 * Hex HMAC-SHA256 of one request.
	 *
	 * @param string $secret Connector secret.
	 * @param int    $time   Unix time in seconds.
	 * @param string $nonce  16 to 64 characters [A-Za-z0-9_-].
	 * @param string $method HTTP method.
	 * @param string $path   Path only, for example /api/connector/ping.
	 * @param string $body   Raw body ('' when empty).
	 * @return string
	 */
	function bbc_sign( $secret, $time, $nonce, $method, $path, $body ) {
		$payload = implode(
			"\n",
			array(
				'v1',
				(string) (int) $time,
				$nonce,
				strtoupper( $method ),
				'/' . ltrim( $path, '/' ),
				hash( 'sha256', $body ),
			)
		);

		return hash_hmac( 'sha256', $payload, $secret );
	}

	/**
	 * The four connector headers for one request.
	 *
	 * @return array<string,string>
	 */
	function bbc_signature_headers( $connector_id, $secret, $method, $path, $body, $time = null, $nonce = null ) {
		$time  = null === $time ? time() : (int) $time;
		$nonce = null === $nonce ? bin2hex( random_bytes( 16 ) ) : $nonce;

		return array(
			'X-Brain-Bank-Connector' => $connector_id,
			'X-Brain-Bank-Time'      => (string) $time,
			'X-Brain-Bank-Nonce'     => $nonce,
			'X-Brain-Bank-Signature' => bbc_sign( $secret, $time, $nonce, $method, $path, $body ),
		);
	}
}
