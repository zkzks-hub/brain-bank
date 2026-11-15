<?php
/**
 * After a family's export is complete: send each product's own files, its page
 * as visitors see it and the PDFs in this site's uploads (docs/CONNECTOR.md
 * "Source files"). Brain Bank never calls the site, so the site sends them.
 *
 * The browser drives it like the parts: one request handles a few products
 * (files/check once, then one files call per file Brain Bank still needs).
 * Progress is kept in the job option, so Resume goes on from the same product.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'bbc_own_fetch_setup' );

/**
 * When the plugin reads one of the site's own pages (bbc_fetch_own), the page
 * should be the same every time it has not changed. WooCommerce shuffles the
 * related products on every view; for the connector's own request it keeps
 * their order instead. Nothing else changes, and nothing changes for visitors.
 */
function bbc_own_fetch_setup() {
	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared.
	if ( 0 === strpos( $agent, 'BrainBankConnector/' ) ) {
		add_filter( 'woocommerce_product_related_posts_shuffle', '__return_false' );
	}
}

/** Brain Bank takes files up to 6 MB (base64 keeps the signed body under 8 MB). */
const BBC_FILE_BYTES = 6291456;

/** Products per request, and the time after which a request stops taking more. */
const BBC_FILES_PRODUCTS = 5;
const BBC_FILES_SECONDS  = 15;

/** Notes kept for the screen (newest last). */
const BBC_FILES_NOTES = 50;

/** Files state of a new complete export. */
function bbc_files_state_new( array $job ) {
	$send = (bool) apply_filters( 'bbc_send_files', true, $job );

	return array(
		'status'   => $send ? 'sending' : 'off',
		'next'     => 0,
		'products' => (int) $job['items'],
		'sent'     => 0,
		'have'     => 0,
		'skipped'  => 0,
		'failed'   => 0,
		'notes'    => array(),
		'message'  => '',
	);
}

/** Whether the job's files are still to be sent. */
function bbc_files_pending( $job ) {
	return is_array( $job ) && 'complete' === $job['status'] && isset( $job['files']['status'] ) && 'sending' === $job['files']['status'];
}

/** One line about the files, for the row. */
function bbc_files_text( array $files ) {
	if ( 'off' === $files['status'] ) {
		return '';
	}
	/* translators: 1: files sent, 2: files Brain Bank already had, 3: files not sent */
	$text = sprintf( __( 'Files: %1$s sent, %2$s already in Brain Bank, %3$s not sent.', 'brain-bank-connector' ), number_format_i18n( $files['sent'] ), number_format_i18n( $files['have'] ), number_format_i18n( $files['skipped'] + $files['failed'] ) );
	if ( 'sending' === $files['status'] ) {
		/* translators: 1: products done, 2: all products */
		$text = sprintf( __( 'Files of %1$s of %2$s products checked.', 'brain-bank-connector' ), number_format_i18n( $files['next'] ), number_format_i18n( $files['products'] ) ) . ' ' . $text;
	}
	if ( 'failed' === $files['status'] && '' !== $files['message'] ) {
		$text .= ' ' . $files['message'];
	}

	return $text;
}

function bbc_files_note( array &$files, $product_id, $url, $reason ) {
	/* translators: 1: product id, 2: file address, 3: reason */
	$files['notes'][] = sprintf( __( 'Product %1$d, %2$s: %3$s', 'brain-bank-connector' ), (int) $product_id, $url, $reason );
	if ( count( $files['notes'] ) > BBC_FILES_NOTES ) {
		$files['notes'] = array_slice( $files['notes'], -BBC_FILES_NOTES );
	}
}

/**
 * Send the files of the next few products of the family's complete export.
 *
 * @return array|WP_Error Job view; a WP_Error with code bbc_retry means try the same step again later.
 */
function bbc_job_send_files( $term_id ) {
	$job = bbc_get_job( $term_id );
	if ( ! $job || 'complete' !== $job['status'] || empty( $job['files'] ) ) {
		return new WP_Error( 'bbc_state', __( 'No sending of files is under way for this family.', 'brain-bank-connector' ) );
	}
	if ( 'sending' !== $job['files']['status'] ) {
		return bbc_job_view( $job );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be disabled on the host.
	}

	$ids       = $job['chunks'] ? array_merge( ...array_values( $job['chunks'] ) ) : array();
	$files     = $job['files'];
	$site_host = (string) bbc_url_host( home_url() );
	$started   = microtime( true );

	// Read the files of the next products.
	$ready = array();
	$next  = (int) $files['next'];
	$taken = 0;
	while ( $next < count( $ids ) && $taken < BBC_FILES_PRODUCTS && ( 0 === $taken || microtime( true ) - $started < BBC_FILES_SECONDS ) ) {
		$id    = (int) $ids[ $next ];
		$items = bbc_build_items( array( $id ) );
		foreach ( $items ? bbc_site_files( $items[0], $site_host ) : array() as $file ) {
			$read = bbc_read_site_file( $file );
			if ( is_wp_error( $read ) ) {
				$files['skipped']++;
				bbc_files_note( $files, $id, $file['url'], $read->get_error_message() );
				continue;
			}
			$ready[] = $read + array( 'site_id' => $id );
		}
		$next++;
		$taken++;
	}

	// Ask which ones Brain Bank needs, then send those.
	foreach ( array_chunk( $ready, 50 ) as $batch ) {
		$check = array();
		foreach ( $batch as $file ) {
			$check[] = array( 'site_id' => $file['site_id'], 'kind' => $file['kind'], 'url' => $file['url'], 'sha256' => $file['sha256'] );
		}
		$result = bbc_api( 'POST', '/exports/' . $job['export_key'] . '/files/check', array( 'files' => $check ) );
		if ( 200 !== $result['code'] || ! isset( $result['data']['files'] ) || ! is_array( $result['data']['files'] ) ) {
			return bbc_files_stop( $job, $files, $result );
		}
		foreach ( $batch as $i => $file ) {
			$answer = isset( $result['data']['files'][ $i ]['answer'] ) ? $result['data']['files'][ $i ]['answer'] : '';
			if ( 'have' === $answer ) {
				$files['have']++;
				continue;
			}
			if ( 'send' !== $answer ) {
				$files['failed']++;
				bbc_files_note( $files, $file['site_id'], $file['url'], bbc_error_text( 'not_in_export' ) );
				continue;
			}
			$content = null !== $file['body'] ? $file['body'] : file_get_contents( $file['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
			if ( false === $content || hash( 'sha256', $content ) !== $file['sha256'] ) {
				$files['failed']++;
				bbc_files_note( $files, $file['site_id'], $file['url'], __( 'the file changed or could not be read while it was being sent.', 'brain-bank-connector' ) );
				continue;
			}
			$sent = bbc_api(
				'POST',
				'/exports/' . $job['export_key'] . '/files',
				array(
					'site_id' => $file['site_id'],
					'kind'    => $file['kind'],
					'url'     => $file['url'],
					'content' => base64_encode( $content ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the protocol sends files as base64.
				)
			);
			unset( $content );
			if ( 200 === $sent['code'] ) {
				$files['sent']++;
				continue;
			}
			if ( bbc_files_retryable( $sent ) || in_array( $sent['error'], array( 'export_not_complete', 'unknown_export' ), true ) ) {
				return bbc_files_stop( $job, $files, $sent );
			}
			$files['failed']++;
			bbc_files_note( $files, $file['site_id'], $file['url'], bbc_error_text( $sent['error'], $sent['detail'] ) );
		}
	}

	$files['next'] = $next;
	if ( $next >= count( $ids ) ) {
		$files['status'] = 'done';
	}
	$job['files'] = $files;
	$job          = bbc_put_job( $job );

	return bbc_job_view( $job );
}

function bbc_files_retryable( array $result ) {
	return bbc_is_retryable( $result );
}

/**
 * Stop this step. Busy or out of reach: keep the place (counts of this step
 * are dropped, the step runs again). Anything else stops the files for good.
 */
function bbc_files_stop( array $job, array $files, array $result ) {
	$message = bbc_error_text( $result['error'], 'network' === $result['error'] ? $result['detail'] : '' );
	if ( bbc_files_retryable( $result ) ) {
		return bbc_retry_error( $result, $message );
	}
	if ( bbc_is_connection_error( $result ) ) {
		return bbc_stopped_error( $result ); // Counts of this step are dropped; Resume runs it again.
	}
	$job['files']            = $files;
	$job['files']['status']  = 'failed';
	$job['files']['message'] = $message;

	return bbc_job_view( bbc_put_job( $job ) );
}

/**
 * Read one site file: a PDF from the uploads folder on disk, else the address
 * itself from this site (the product page always: it is what visitors see).
 *
 * @param array $file kind, url.
 * @return array|WP_Error kind, url, sha256, path (file on disk) or body (fetched).
 */
function bbc_read_site_file( array $file ) {
	$path = 'datasheet' === $file['kind'] ? bbc_upload_path( $file['url'] ) : null;
	if ( null !== $path ) {
		$size = filesize( $path );
		if ( false === $size ) {
			return new WP_Error( 'bbc_file', __( 'the file could not be read.', 'brain-bank-connector' ) );
		}
		if ( $size > BBC_FILE_BYTES ) {
			return bbc_too_large( $size );
		}
		$head = (string) file_get_contents( $path, false, null, 0, 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		if ( '%PDF-' !== $head ) {
			return new WP_Error( 'bbc_file', __( 'the file is not a PDF.', 'brain-bank-connector' ) );
		}

		return array( 'kind' => $file['kind'], 'url' => $file['url'], 'sha256' => hash_file( 'sha256', $path ), 'path' => $path, 'body' => null );
	}

	$body = bbc_fetch_own( $file['url'] );
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	if ( 'datasheet' === $file['kind'] && 0 !== strpos( $body, '%PDF-' ) ) {
		return new WP_Error( 'bbc_file', __( 'the address does not give a PDF.', 'brain-bank-connector' ) );
	}
	if ( 'page' === $file['kind'] && ! preg_match( '/<(?:!doctype\s+html|html)[\s>]/i', substr( $body, 0, 4096 ) ) ) {
		return new WP_Error( 'bbc_file', __( 'the address does not give a web page.', 'brain-bank-connector' ) );
	}
	if ( 'page' === $file['kind'] ) {
		$body = bbc_stable_page( $body, $file['url'] );
	}

	return array( 'kind' => $file['kind'], 'url' => $file['url'], 'sha256' => hash( 'sha256', $body ), 'path' => null, 'body' => $body );
}

/**
 * The page without the parts that change on every request, so an unchanged
 * page has the same sha256 each send and Brain Bank answers "have" instead of
 * storing a new copy. Only markup a visitor never reads is touched:
 * - per-request element ids made with uniqid() (WooCommerce's quantity field:
 *   id="quantity_6af98aa647041"), in id, for and aria-* attributes;
 * - WordPress nonces and their times: hidden fields named *nonce*, and
 *   *nonce* keys with a 10-character hex or 10-digit value in inline scripts;
 * - the Technical details block of this plugin (display.php), so Brain Bank
 *   never reads its own published facts back as a source of them.
 * Filter bbc_stable_page for a theme's own tokens.
 */
function bbc_stable_page( $body, $url = '' ) {
	$body = (string) preg_replace( '/(\b(?:id|for|aria-[a-z]+)=(["\'])[A-Za-z][\w-]*?[_-])[0-9a-f]{13}(?=\2)/', '${1}0', $body );
	$body = (string) preg_replace( '/(<input\b[^>]*\bname=(["\'])[^"\']*nonce[^"\']*\2[^>]*\bvalue=(["\']))[0-9a-f]{10}(?=\3)/i', '${1}0', $body );
	$body = (string) preg_replace( '/(<input\b[^>]*\bvalue=(["\']))[0-9a-f]{10}(\2[^>]*\bname=(["\'])[^"\']*nonce[^"\']*\4)/i', '${1}0${3}', $body );
	// Inline scripts: "restNonce": "abc…", wcStoreApiNonce: 'abc…', wcStoreApiNonceTimestamp: '1794739613'.
	$body = (string) preg_replace( '/(\b[A-Za-z_]*nonce[A-Za-z_]*["\']?\s*[:=]\s*(["\']))(?:[0-9a-f]{10}|[0-9]{10})(?=\2)/i', '${1}0', $body );
	// The site's own copy of Brain Bank's facts (display.php), when a page cache served it anyway: never sent back as a source.
	$body = (string) preg_replace( '#<div class="bbc-details" data-brain-bank-details="1">.*?</div>#s', '', $body );

	return (string) apply_filters( 'bbc_stable_page', $body, $url );
}

function bbc_too_large( $bytes ) {
	/* translators: %s: file size */
	return new WP_Error( 'bbc_file', sprintf( __( 'over 6 MB (%s), not sent.', 'brain-bank-connector' ), size_format( $bytes, 1 ) ) );
}

/**
 * The file in the uploads folder that an address of this site points at, or
 * null when it is not there. Never a path outside the uploads folder.
 */
function bbc_upload_path( $url ) {
	$uploads = wp_upload_dir( null, false );
	if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
		return null;
	}
	$base_host = bbc_url_host( $uploads['baseurl'] );
	if ( null === $base_host || ! bbc_same_host( bbc_url_host( $url ), $base_host ) ) {
		return null;
	}
	$base_path = untrailingslashit( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH ) );
	$path      = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
	if ( 0 !== strpos( $path, $base_path . '/' ) || false !== strpos( $path, "\0" ) ) {
		return null;
	}

	$root = realpath( $uploads['basedir'] );
	$real = realpath( $uploads['basedir'] . substr( $path, strlen( $base_path ) ) );
	if ( false === $root || false === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
		return null;
	}
	$root = trailingslashit( wp_normalize_path( $root ) );
	$real = wp_normalize_path( $real );
	if ( 'Windows' === PHP_OS_FAMILY ) {
		$inside = 0 === stripos( $real, $root );
	} else {
		$inside = 0 === strpos( $real, $root );
	}

	return $inside ? $real : null;
}

/**
 * GET an address of this site as a visitor (no cookies).
 *
 * @return string|WP_Error The body.
 */
function bbc_fetch_own( $url ) {
	$args     = apply_filters(
		'bbc_own_request_args',
		array(
			'timeout'             => 20,
			'redirection'         => 3,
			'limit_response_size' => BBC_FILE_BYTES + 1,
			'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
			'user-agent'          => 'BrainBankConnector/' . BBC_VERSION . '; ' . home_url( '/' ),
			'headers'             => array( 'Cache-Control' => 'no-cache' ),
		),
		$url
	);
	$response = wp_remote_get( $url, $args );
	if ( is_wp_error( $response ) ) {
		/* translators: %s: error message */
		return new WP_Error( 'bbc_file', sprintf( __( 'the site did not answer (%s).', 'brain-bank-connector' ), $response->get_error_message() ) );
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		/* translators: %d: HTTP status */
		return new WP_Error( 'bbc_file', sprintf( __( 'the site answered HTTP %d.', 'brain-bank-connector' ), $code ) );
	}
	$body = (string) wp_remote_retrieve_body( $response );
	if ( strlen( $body ) > BBC_FILE_BYTES ) {
		return bbc_too_large( strlen( $body ) );
	}
	if ( '' === $body ) {
		return new WP_Error( 'bbc_file', __( 'the site answered with nothing.', 'brain-bank-connector' ) );
	}

	return $body;
}
