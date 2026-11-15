<?php
/**
 * Sending one family: start, chunks (any order, safe to resend), finish.
 *
 * The plan (which product ids go in which chunk) is fixed when the send
 * starts and kept in the option bbc_job_{term_id}, so an interrupted send
 * resumes with the same chunks. The browser drives the steps one request at a
 * time (admin.js), so no PHP request runs long.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Aim for chunk bodies under this many bytes (Brain Bank refuses 8 MB). */
const BBC_CHUNK_BYTES = 3000000;

function bbc_job_option( $term_id ) {
	return 'bbc_job_' . (int) $term_id;
}

function bbc_get_job( $term_id ) {
	$job = get_option( bbc_job_option( $term_id ), null );

	return is_array( $job ) ? $job : null;
}

function bbc_put_job( array $job ) {
	$job['updated_at'] = time();
	update_option( bbc_job_option( $job['term_id'] ), $job, false );

	return $job;
}

/** Families: the terms of the family taxonomy. */
function bbc_families() {
	$terms = get_terms(
		array(
			'taxonomy'   => bbc_family_taxonomy(),
			'hide_empty' => false,
			'orderby'    => 'name',
		)
	);

	return is_wp_error( $terms ) ? array() : $terms;
}

/** The query for a family's products (child terms included), lowest id first. */
function bbc_family_query_args( $term ) {
	return array(
		'post_type'        => 'product',
		'post_status'      => bbc_item_statuses(),
		'fields'           => 'ids',
		'posts_per_page'   => -1,
		'orderby'          => 'ID',
		'order'            => 'ASC',
		'no_found_rows'    => true,
		'suppress_filters' => true,
		'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			array(
				'taxonomy'         => $term->taxonomy,
				'field'            => 'term_id',
				'terms'            => array( (int) $term->term_id ),
				'include_children' => true,
			),
		),
	);
}

/** Product ids of a family, lowest id first. */
function bbc_family_product_ids( $term ) {
	return array_map( 'intval', get_posts( bbc_family_query_args( $term ) ) );
}

/** The first product of a family (for the preview), or 0. */
function bbc_family_first_product( $term ) {
	$args                   = bbc_family_query_args( $term );
	$args['posts_per_page'] = 1;
	$ids                    = get_posts( $args );

	return $ids ? (int) $ids[0] : 0;
}

/** Seconds the product counts on the screen are kept (quality review L8). */
const BBC_COUNTS_SECONDS = 300;

/**
 * Products per family for the screen, counted at most every 5 minutes: one
 * COUNT query per family instead of loading every id on every page load.
 *
 * @param WP_Term[] $families
 * @param bool      $fresh    Count again now.
 * @return array{at:int, counts:array<int,int>}
 */
function bbc_family_counts( array $families, $fresh = false ) {
	$key    = md5( bbc_family_taxonomy() . '|' . implode( ',', bbc_item_statuses() ) );
	$cached = $fresh ? false : get_transient( 'bbc_family_counts' );
	if ( is_array( $cached ) && isset( $cached['key'], $cached['counts'] ) && $key === $cached['key'] ) {
		$missing = array_diff( wp_list_pluck( $families, 'term_id' ), array_keys( $cached['counts'] ) );
		if ( ! $missing ) {
			return $cached;
		}
	}

	$counts = array();
	foreach ( $families as $term ) {
		$args                   = bbc_family_query_args( $term );
		$args['posts_per_page'] = 1;
		$args['no_found_rows']  = false;
		$query                  = new WP_Query( $args );
		$counts[ (int) $term->term_id ] = (int) $query->found_posts;
	}
	$value = array( 'key' => $key, 'at' => time(), 'counts' => $counts );
	set_transient( 'bbc_family_counts', $value, BBC_COUNTS_SECONDS );

	return $value;
}

/**
 * Split ids into chunks of at most $max items, keeping each chunk's raw text
 * (content, excerpt, meta) under BBC_CHUNK_BYTES. JSON adds escaping, so the
 * real body stays well under Brain Bank's 8 MB.
 *
 * @return int[][]
 */
function bbc_plan_chunks( array $ids, $max ) {
	global $wpdb;

	$sizes = array();
	foreach ( array_chunk( $ids, 500 ) as $part ) {
		$in   = implode( ',', array_map( 'intval', $part ) );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT p.ID, LENGTH(p.post_content) + LENGTH(p.post_excerpt) + COALESCE(SUM(LENGTH(m.meta_value)), 0) AS bytes
			FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.ID IN ($in) GROUP BY p.ID" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		);
		foreach ( $rows as $row ) {
			$sizes[ (int) $row->ID ] = min( (int) $row->bytes, BBC_FIELDS_LIMIT ) + 4000;
		}
	}

	$chunks = array();
	$chunk  = array();
	$bytes  = 0;
	foreach ( $ids as $id ) {
		$size = isset( $sizes[ $id ] ) ? $sizes[ $id ] : 4000;
		if ( $chunk && ( count( $chunk ) >= $max || $bytes + $size > BBC_CHUNK_BYTES ) ) {
			$chunks[] = $chunk;
			$chunk    = array();
			$bytes    = 0;
		}
		$chunk[] = $id;
		$bytes  += $size;
	}
	if ( $chunk ) {
		$chunks[] = $chunk;
	}

	return $chunks;
}

/** The state the browser needs after each step. */
function bbc_job_view( array $job, $message = '' ) {
	$pending = array();
	foreach ( array_keys( $job['chunks'] ) as $index ) {
		$number = $index + 1;
		if ( empty( $job['acked'][ $number ] ) ) {
			$pending[] = $number;
		}
	}

	return array(
		'term_id' => (int) $job['term_id'],
		'status'  => $job['status'],
		'items'   => (int) $job['items'],
		'chunks'  => count( $job['chunks'] ),
		'sent'    => count( $job['chunks'] ) - count( $pending ),
		'pending' => $pending,
		'message' => '' !== $message ? $message : ( isset( $job['message'] ) ? $job['message'] : '' ),
		'files'   => isset( $job['files'] ) ? array(
			'status'   => $job['files']['status'],
			'done'     => (int) $job['files']['next'],
			'products' => (int) $job['files']['products'],
			'text'     => bbc_files_text( $job['files'] ),
		) : null,
	);
}

/** Stop the job with a reason the screen shows. */
function bbc_job_fail( array $job, $message ) {
	$job['status']  = 'failed';
	$job['message'] = $message;

	return bbc_job_view( bbc_put_job( $job ) );
}

/**
 * Start sending a family, or resume the send that is under way.
 *
 * @param int  $term_id Family term id.
 * @param bool $restart Drop an unfinished send and start over.
 * @return array|WP_Error Job view.
 */
function bbc_job_start( $term_id, $restart = false ) {
	$term = get_term( (int) $term_id, bbc_family_taxonomy() );
	if ( ! $term || is_wp_error( $term ) ) {
		return new WP_Error( 'bbc_family', __( 'Unknown family.', 'brain-bank-connector' ) );
	}

	$job = bbc_get_job( $term->term_id );
	if ( $job && 'sending' === $job['status'] && ! $restart ) {
		return bbc_job_resume( $job );
	}
	if ( bbc_files_pending( $job ) && ! $restart ) {
		return bbc_job_view( $job ); // The browser goes on with the files.
	}

	$ping = bbc_settings_raw()['last_ping'];
	$max  = ! empty( $ping['max_chunk_items'] ) ? min( 100, (int) $ping['max_chunk_items'] ) : 100;
	$ids  = bbc_family_product_ids( $term );
	if ( count( $ids ) > ( ! empty( $ping['max_items'] ) ? (int) $ping['max_items'] : 20000 ) ) {
		return new WP_Error( 'bbc_family', __( 'This family has more products than Brain Bank accepts in one export.', 'brain-bank-connector' ) );
	}

	$user = wp_get_current_user();
	$job  = array(
		'term_id'    => (int) $term->term_id,
		'slug'       => $term->slug,
		'name'       => $term->name,
		'export_key' => wp_generate_uuid4(),
		'status'     => 'sending',
		'items'      => count( $ids ),
		'chunks'     => bbc_plan_chunks( $ids, $max ),
		'acked'      => array(),
		'site_user'  => $user && $user->exists() ? $user->user_login : '',
		'started_at' => time(),
		'message'    => '',
	);

	return bbc_job_announce( bbc_put_job( $job ) );
}

/** POST /exports for the job. Sending the same start twice is harmless. */
function bbc_job_announce( array $job ) {
	$result = bbc_api(
		'POST',
		'/exports',
		array(
			'export_key'     => $job['export_key'],
			'family'         => array(
				'site_id' => (int) $job['term_id'],
				'slug'    => $job['slug'],
				'name'    => $job['name'],
			),
			'items'          => (int) $job['items'],
			'chunks'         => count( $job['chunks'] ),
			'site_user'      => mb_substr( $job['site_user'], 0, 120 ),
			'site_url'       => mb_substr( home_url(), 0, 255 ),
			'plugin_version' => BBC_VERSION,
		)
	);

	if ( 200 !== $result['code'] && 201 !== $result['code'] ) {
		$message = bbc_error_text( $result['error'], $result['detail'] );
		if ( bbc_is_retryable( $result ) ) {
			// Nothing decided yet (out of reach, busy, or updating after a
			// deploy): keep the job so the step, or Resume, tries again.
			return bbc_retry_error( $result, $message );
		}
		if ( bbc_is_connection_error( $result ) ) {
			return bbc_stopped_error( $result );
		}

		return bbc_job_fail( $job, $message );
	}

	return bbc_job_after_state( $job, $result['data'] );
}

/** Check Brain Bank's side of an unfinished send before going on. */
function bbc_job_resume( array $job ) {
	$result = bbc_api( 'GET', '/exports/' . $job['export_key'] );
	if ( 404 === $result['code'] && 'unknown_export' === $result['error'] ) {
		return bbc_job_announce( $job );
	}
	if ( 200 !== $result['code'] ) {
		// The send stays as it is: busy or updating tries again, anything else stops until Resume.
		return bbc_is_retryable( $result ) ? bbc_retry_error( $result ) : bbc_stopped_error( $result );
	}

	return bbc_job_after_state( $job, $result['data'] );
}

/** Follow Brain Bank's export state: failed, complete, or still receiving. */
function bbc_job_after_state( array $job, $state ) {
	$status = isset( $state['status'] ) ? $state['status'] : '';
	if ( 'failed' === $status ) {
		return bbc_job_fail( $job, bbc_error_text( 'export_failed' ) );
	}
	if ( 'complete' === $status ) {
		return bbc_job_complete( $job );
	}

	return bbc_job_view( $job );
}

function bbc_job_complete( array $job ) {
	$job['status']      = 'complete';
	$job['finished_at'] = time();
	/* translators: %d: number of products */
	$job['message'] = sprintf( _n( '%d product received by Brain Bank.', '%d products received by Brain Bank.', $job['items'], 'brain-bank-connector' ), $job['items'] );
	foreach ( array_keys( $job['chunks'] ) as $index ) {
		$job['acked'][ $index + 1 ] = true;
	}
	$job['files'] = bbc_files_state_new( $job );

	return bbc_job_view( bbc_put_job( $job ) );
}

/**
 * Send chunk $number of the family's send.
 *
 * @return array|WP_Error Job view; a WP_Error with code bbc_retry means try the same step again later.
 */
function bbc_job_send_chunk( $term_id, $number ) {
	$job    = bbc_get_job( $term_id );
	$number = (int) $number;
	if ( ! $job || 'sending' !== $job['status'] ) {
		return new WP_Error( 'bbc_state', __( 'No send of this family is under way.', 'brain-bank-connector' ) );
	}
	if ( $number < 1 || $number > count( $job['chunks'] ) ) {
		return new WP_Error( 'bbc_state', __( 'Unknown part number.', 'brain-bank-connector' ) );
	}
	if ( ! empty( $job['acked'][ $number ] ) ) {
		return bbc_job_view( $job );
	}

	$items = bbc_build_items( $job['chunks'][ $number - 1 ] );
	if ( count( $items ) !== count( $job['chunks'][ $number - 1 ] ) ) {
		// A product was deleted or moved since the send started.
		return bbc_job_fail( $job, bbc_error_text( 'chunk_differs' ) );
	}

	$result = bbc_api( 'PUT', '/exports/' . $job['export_key'] . '/chunks/' . $number, array( 'items' => $items ) );
	if ( 200 === $result['code'] ) {
		$job                     = bbc_get_job( $term_id ); // Another step may have saved meanwhile.
		$job['acked'][ $number ] = true;

		return bbc_job_view( bbc_put_job( $job ) );
	}
	if ( bbc_is_retryable( $result ) ) {
		return bbc_retry_error( $result );
	}
	if ( bbc_is_connection_error( $result ) ) {
		return bbc_stopped_error( $result );
	}

	return bbc_job_fail( $job, bbc_error_text( $result['error'], bbc_invalid_detail( $result ) ) );
}

/** First validation message of an "invalid" answer, if any. */
function bbc_invalid_detail( array $result ) {
	if ( 'invalid' === $result['error'] && isset( $result['data']['fields'] ) && is_array( $result['data']['fields'] ) ) {
		foreach ( $result['data']['fields'] as $field => $messages ) {
			return $field . ': ' . ( is_array( $messages ) ? implode( ' ', $messages ) : (string) $messages );
		}
	}

	return $result['detail'];
}

/** Ask Brain Bank to close the export. Missing parts are sent again. */
function bbc_job_finish( $term_id ) {
	$job = bbc_get_job( $term_id );
	if ( ! $job ) {
		return new WP_Error( 'bbc_state', __( 'No send of this family is under way.', 'brain-bank-connector' ) );
	}
	if ( 'complete' === $job['status'] ) {
		return bbc_job_view( $job );
	}
	if ( 'sending' !== $job['status'] ) {
		return new WP_Error( 'bbc_state', __( 'No send of this family is under way.', 'brain-bank-connector' ) );
	}

	$result = bbc_api( 'POST', '/exports/' . $job['export_key'] . '/finish', array() );
	if ( 200 === $result['code'] ) {
		return bbc_job_complete( $job );
	}
	if ( 'missing_chunks' === $result['error'] && ! empty( $result['data']['missing'] ) ) {
		foreach ( (array) $result['data']['missing'] as $missing ) {
			unset( $job['acked'][ (int) $missing ] );
		}

		return bbc_job_view( bbc_put_job( $job ), bbc_error_text( 'missing_chunks' ) );
	}
	if ( bbc_is_retryable( $result ) ) {
		return bbc_retry_error( $result );
	}
	if ( bbc_is_connection_error( $result ) ) {
		return bbc_stopped_error( $result );
	}

	return bbc_job_fail( $job, bbc_error_text( $result['error'], $result['detail'] ) );
}
