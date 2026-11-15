<?php
/**
 * Change batches (docs/CONNECTOR.md "Change batches", docs/SITE-SYNC.md):
 * the public facts Brain Bank prepares for this site's products. The site
 * pulls them; a person applies a batch, a few products per request, and can
 * undo the latest one. Each product's facts are kept in the plugin's own
 * product meta: nothing else of the product is ever changed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The product's public facts: {"batch": n, "facts": [{id, kind, attribute, value, unit}]}. */
const BBC_FACTS_META = '_brain_bank_facts';

/** The change batch that last wrote the product (a full batch clears products it did not write). */
const BBC_BATCH_META = '_brain_bank_batch';

/** The fact kinds Brain Bank publishes, in the order the product page shows them. */
const BBC_FACT_KINDS = array( 'spec', 'application', 'compatibility', 'limitation', 'other' );

/** Products fetched and written per request. */
const BBC_SYNC_PAGE = 25;

/** Products a full batch clears per request. */
const BBC_SYNC_CLEANUP = 200;

/**
 * What Brain Bank says waits for this site, kept for the screen.
 *
 * @param bool $refresh Ask Brain Bank now.
 * @param int  $timeout Seconds to wait for the answer.
 * @return array{ok:bool, at:int, data:array, error:string}
 */
function bbc_sync_status( $refresh = false, $timeout = 60 ) {
	$saved = get_option( 'bbc_sync_status' );
	if ( ! $refresh && is_array( $saved ) ) {
		return $saved;
	}
	if ( ! bbc_is_configured() ) {
		return array( 'ok' => false, 'at' => 0, 'data' => array(), 'error' => 'not_configured' );
	}
	$result = bbc_api( 'GET', '/site-batches', null, $timeout );
	$status = array(
		'ok'    => 200 === $result['code'] && is_array( $result['data'] ),
		'at'    => time(),
		'data'  => 200 === $result['code'] && is_array( $result['data'] ) ? $result['data'] : ( is_array( $saved ) && ! empty( $saved['data'] ) ? $saved['data'] : array() ),
		'error' => 200 === $result['code'] ? '' : ( $result['error'] ? $result['error'] : 'http_' . $result['code'] ),
	);
	update_option( 'bbc_sync_status', $status, false );

	return $status;
}

/** The apply or undo under way on this site, or null. */
function bbc_get_sync_job() {
	$job = get_option( 'bbc_sync_job' );

	return is_array( $job ) && ! empty( $job['number'] ) ? $job : null;
}

function bbc_save_sync_job( array $job ) {
	$job['updated_at'] = time();
	update_option( 'bbc_sync_job', $job, false );

	return $job;
}

/**
 * One step at a time: two people pressing Apply at once never write the
 * same batch twice in parallel. The lock ends by itself after a minute.
 */
function bbc_sync_lock() {
	$until = (int) get_option( 'bbc_sync_lock', 0 );
	if ( $until > time() ) {
		return false;
	}
	delete_option( 'bbc_sync_lock' );

	return add_option( 'bbc_sync_lock', time() + 60, '', false );
}

function bbc_sync_unlock() {
	delete_option( 'bbc_sync_lock' );
}

/** The step's answer when another step runs: wait and try again. */
function bbc_sync_busy() {
	return new WP_Error( 'bbc_retry', __( 'Another change batch step is running on this site; trying again…', 'brain-bank-connector' ), array( 'error' => 'busy', 'retry_after' => 5 ) );
}

/**
 * Start applying or undoing a batch, or resume the one under way.
 *
 * @return array|WP_Error The view for the browser.
 */
function bbc_sync_start( $number, $mode ) {
	$number = (int) $number;
	if ( $number < 1 || ! in_array( $mode, array( 'apply', 'undo' ), true ) ) {
		return new WP_Error( 'bbc_state', __( 'Unknown change batch.', 'brain-bank-connector' ) );
	}
	$job = bbc_get_sync_job();
	if ( $job && ( (int) $job['number'] !== $number || $job['mode'] !== $mode ) && ! ( 'undo' === $mode && (int) $job['number'] === $number ) ) {
		/* translators: %d: batch number */
		return new WP_Error( 'bbc_state', sprintf( __( 'Change batch %d is under way on this site. Resume it first.', 'brain-bank-connector' ), (int) $job['number'] ) );
	}
	if ( ! bbc_sync_lock() ) {
		return bbc_sync_busy();
	}
	try {
		$user   = wp_get_current_user();
		$result = bbc_api(
			'POST',
			'/site-batches/' . $number . '/start',
			array(
				'mode'           => $mode,
				'site_user'      => $user && $user->exists() ? $user->display_name : '',
				'plugin_version' => BBC_VERSION,
			)
		);
		if ( 200 !== $result['code'] ) {
			return bbc_sync_refusal( $result );
		}
		$state = $result['data'];
		if ( ! $job || $job['mode'] !== $mode ) {
			$job = array(
				'number'     => $number,
				'mode'       => $mode,
				'full'       => 'apply' === $mode && ! empty( $state['full'] ),
				'after'      => 0,
				'done'       => 0,
				'total'      => (int) $state['products_set'] + (int) $state['products_cleared'],
				'missing'    => array(),
				'step'       => 'pages',
				'started_at' => time(),
			);
		}

		return bbc_sync_view( bbc_save_sync_job( $job ) );
	} finally {
		bbc_sync_unlock();
	}
}

/**
 * Fetch the next page of the batch and write it on the products.
 *
 * @return array|WP_Error The view for the browser.
 */
function bbc_sync_page() {
	$job = bbc_get_sync_job();
	if ( ! $job || 'pages' !== $job['step'] ) {
		return new WP_Error( 'bbc_state', __( 'No change batch is being fetched. Check for changes again.', 'brain-bank-connector' ) );
	}
	if ( ! bbc_sync_lock() ) {
		return bbc_sync_busy();
	}
	try {
		$result = bbc_api(
			'POST',
			'/site-batches/' . (int) $job['number'] . '/items',
			array(
				'for'   => $job['mode'],
				'after' => (int) $job['after'],
				'limit' => BBC_SYNC_PAGE,
			)
		);
		if ( 200 !== $result['code'] || ! isset( $result['data']['items'] ) || ! is_array( $result['data']['items'] ) ) {
			return 200 === $result['code'] ? new WP_Error( 'bbc_state', bbc_error_text( 'invalid' ) ) : bbc_sync_refusal( $result );
		}
		foreach ( $result['data']['items'] as $item ) {
			$site_id = isset( $item['site_id'] ) ? absint( $item['site_id'] ) : 0;
			if ( ! $site_id ) {
				continue;
			}
			$facts = 'set' === ( isset( $item['action'] ) ? $item['action'] : '' ) && isset( $item['facts'] ) && is_array( $item['facts'] ) ? $item['facts'] : array();
			if ( ! bbc_write_product_facts( $site_id, $facts, (int) $job['number'] ) ) {
				$job['missing'][] = $site_id;
			}
			$job['after'] = max( (int) $job['after'], $site_id );
			$job['done']++;
		}
		$next = isset( $result['data']['next'] ) ? $result['data']['next'] : null;
		if ( null === $next ) {
			$job['step'] = $job['full'] ? 'cleanup' : 'finish';
		} else {
			$job['after'] = absint( $next );
		}
		$job['missing'] = array_values( array_unique( array_map( 'absint', $job['missing'] ) ) );

		return bbc_sync_view( bbc_save_sync_job( $job ) );
	} finally {
		bbc_sync_unlock();
	}
}

/**
 * A full batch: clear every product this batch did not write, a few hundred
 * per request.
 *
 * @return array|WP_Error The view for the browser.
 */
function bbc_sync_cleanup() {
	global $wpdb;
	$job = bbc_get_sync_job();
	if ( ! $job || 'cleanup' !== $job['step'] ) {
		return new WP_Error( 'bbc_state', __( 'Nothing to clear.', 'brain-bank-connector' ) );
	}
	if ( ! bbc_sync_lock() ) {
		return bbc_sync_busy();
	}
	try {
		// Products with facts whose batch is not this one (or that have no batch at all).
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT f.post_id FROM {$wpdb->postmeta} f
				LEFT JOIN {$wpdb->postmeta} b ON b.post_id = f.post_id AND b.meta_key = %s
				WHERE f.meta_key = %s AND ( b.meta_value IS NULL OR b.meta_value <> %s )
				GROUP BY f.post_id LIMIT %d",
				BBC_BATCH_META,
				BBC_FACTS_META,
				(string) (int) $job['number'],
				BBC_SYNC_CLEANUP
			)
		);
		foreach ( $ids as $id ) {
			bbc_clear_product_facts( (int) $id );
		}
		if ( count( $ids ) < BBC_SYNC_CLEANUP ) {
			$job['step'] = 'finish';
		}
		$job['cleared'] = ( isset( $job['cleared'] ) ? (int) $job['cleared'] : 0 ) + count( $ids );

		return bbc_sync_view( bbc_save_sync_job( $job ) );
	} finally {
		bbc_sync_unlock();
	}
}

/**
 * Tell Brain Bank the batch is applied or undone, with who did it.
 *
 * @return array|WP_Error The view for the browser.
 */
function bbc_sync_finish() {
	$job = bbc_get_sync_job();
	if ( ! $job || 'finish' !== $job['step'] ) {
		return new WP_Error( 'bbc_state', __( 'The change batch is not ready to finish.', 'brain-bank-connector' ) );
	}
	if ( ! bbc_sync_lock() ) {
		return bbc_sync_busy();
	}
	try {
		$user   = wp_get_current_user();
		$result = bbc_api(
			'POST',
			'/site-batches/' . (int) $job['number'] . '/finish',
			array(
				'mode'      => $job['mode'],
				'site_user' => $user && $user->exists() ? $user->display_name : '',
				'missing'   => array_slice( array_values( $job['missing'] ), 0, 2000 ),
			)
		);
		if ( 200 !== $result['code'] ) {
			return bbc_sync_refusal( $result );
		}
		$log = get_option( 'bbc_sync_log', array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'number'  => (int) $job['number'],
				'mode'    => $job['mode'],
				'at'      => time(),
				'user'    => $user && $user->exists() ? $user->display_name : '',
				'done'    => (int) $job['done'],
				'missing' => count( $job['missing'] ),
				'cleared' => isset( $job['cleared'] ) ? (int) $job['cleared'] : 0,
			)
		);
		update_option( 'bbc_sync_log', array_slice( $log, 0, 10 ), false );
		delete_option( 'bbc_sync_job' );
		bbc_sync_status( true, 15 );
		$job['step'] = 'done';

		return bbc_sync_view( $job );
	} finally {
		bbc_sync_unlock();
	}
}

/** A refusal of Brain Bank about a batch, for the browser: passing ones are tried again, the rest stop with words. */
function bbc_sync_refusal( array $result ) {
	if ( bbc_is_retryable( $result ) ) {
		return bbc_retry_error( $result );
	}
	if ( bbc_is_connection_error( $result ) ) {
		return bbc_stopped_error( $result );
	}
	// The batch can no longer be worked on as the plugin knew it: start from what Brain Bank says now.
	if ( in_array( $result['error'], array( 'replaced', 'not_ready', 'not_undoable', 'unknown_batch' ), true ) ) {
		delete_option( 'bbc_sync_job' );
		bbc_sync_status( true, 15 );
	}

	return new WP_Error( 'bbc_failed', bbc_error_text( $result['error'], $result['detail'] ) );
}

/** The numbers of a batch in one line. */
function bbc_sync_numbers( array $batch ) {
	return sprintf(
		/* translators: 1: products updated, 2: products cleared, 3: facts */
		__( '%1$s products updated, %2$s cleared, %3$s facts.', 'brain-bank-connector' ),
		number_format_i18n( (int) $batch['products_set'] ),
		number_format_i18n( (int) $batch['products_cleared'] ),
		number_format_i18n( (int) $batch['facts'] )
	);
}

/** Where the apply or undo stands, for the browser. */
function bbc_sync_view( array $job ) {
	$undo = 'undo' === $job['mode'];
	if ( 'done' === $job['step'] ) {
		$missing = count( $job['missing'] );
		$message = $undo
			/* translators: 1: batch number, 2: products */
			? sprintf( _n( 'Change batch %1$d is undone on %2$s product, without facts that are no longer public.', 'Change batch %1$d is undone on %2$s products, without facts that are no longer public.', (int) $job['done'], 'brain-bank-connector' ), (int) $job['number'], number_format_i18n( $job['done'] ) )
			/* translators: 1: batch number, 2: products */
			: sprintf( _n( 'Change batch %1$d is applied: %2$s product updated.', 'Change batch %1$d is applied: %2$s products updated.', (int) $job['done'], 'brain-bank-connector' ), (int) $job['number'], number_format_i18n( $job['done'] ) );
		if ( $missing ) {
			/* translators: %s: number of products */
			$message .= ' ' . sprintf( _n( '%s product is no longer on this site and was skipped.', '%s products are no longer on this site and were skipped.', $missing, 'brain-bank-connector' ), number_format_i18n( $missing ) );
		}
	} else {
		$message = '';
	}

	return array(
		'number'  => (int) $job['number'],
		'mode'    => $job['mode'],
		'step'    => $job['step'],
		'done'    => (int) $job['done'],
		'total'   => (int) $job['total'],
		'message' => $message,
	);
}

/**
 * Write a product's public facts, or clear them when $facts is empty.
 * Returns false when the site has no such product.
 */
function bbc_write_product_facts( $post_id, array $facts, $number ) {
	$post = get_post( $post_id );
	if ( ! $post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
		return false;
	}
	$clean = bbc_clean_facts( $facts );
	if ( ! $clean ) {
		bbc_clear_product_facts( $post_id );

		return true;
	}
	$stored = wp_json_encode( array( 'batch' => (int) $number, 'facts' => $clean ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	update_post_meta( $post_id, BBC_FACTS_META, wp_slash( $stored ) );
	update_post_meta( $post_id, BBC_BATCH_META, (int) $number );
	bbc_product_changed( $post_id );

	return true;
}

function bbc_clear_product_facts( $post_id ) {
	$had = '' !== (string) get_post_meta( $post_id, BBC_FACTS_META, true );
	delete_post_meta( $post_id, BBC_FACTS_META );
	delete_post_meta( $post_id, BBC_BATCH_META );
	if ( $had ) {
		bbc_product_changed( $post_id );
	}
}

/** A product's shown facts changed: its caches go, and page caches can listen (bbc_product_details_changed). */
function bbc_product_changed( $post_id ) {
	clean_post_cache( $post_id );
	if ( function_exists( 'wc_delete_product_transients' ) ) {
		wc_delete_product_transients( $post_id );
	}
	do_action( 'bbc_product_details_changed', $post_id );
}

/**
 * Facts as Brain Bank sends them, checked: known kinds, plain text within
 * Brain Bank's own limits. Anything else is dropped.
 *
 * @return list<array{id:int, kind:string, attribute:string, value:string, unit:?string}>
 */
function bbc_clean_facts( array $facts ) {
	$clean = array();
	foreach ( $facts as $fact ) {
		if ( ! is_array( $fact ) || empty( $fact['id'] ) || ! isset( $fact['kind'], $fact['attribute'], $fact['value'] )
			|| ! in_array( $fact['kind'], BBC_FACT_KINDS, true ) || ! is_scalar( $fact['attribute'] ) || ! is_scalar( $fact['value'] ) ) {
			continue;
		}
		$attribute = bbc_plain( $fact['attribute'], 120 );
		$value     = bbc_plain( $fact['value'], 500 );
		$unit      = isset( $fact['unit'] ) && is_scalar( $fact['unit'] ) ? bbc_plain( $fact['unit'], 40 ) : '';
		if ( '' === $attribute || '' === $value ) {
			continue;
		}
		$clean[] = array(
			'id'        => absint( $fact['id'] ),
			'kind'      => $fact['kind'],
			'attribute' => $attribute,
			'value'     => $value,
			'unit'      => '' === $unit ? null : $unit,
		);
	}

	return $clean;
}

/**
 * Plain text: valid UTF-8, no control characters, one line, at most $length
 * characters. Kept as written ("<5 ms" stays): it is escaped where it is shown.
 */
function bbc_plain( $text, $length ) {
	$text = wp_check_invalid_utf8( (string) $text, true );
	$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $text ) );

	return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
}

/**
 * The public facts the site shows for a product.
 *
 * @return list<array{id:int, kind:string, attribute:string, value:string, unit:?string}>
 */
function bbc_product_facts( $post_id ) {
	$stored = get_post_meta( (int) $post_id, BBC_FACTS_META, true );
	if ( ! is_string( $stored ) || '' === $stored ) {
		return array();
	}
	$data = json_decode( $stored, true );

	return is_array( $data ) && isset( $data['facts'] ) && is_array( $data['facts'] ) ? bbc_clean_facts( $data['facts'] ) : array();
}
