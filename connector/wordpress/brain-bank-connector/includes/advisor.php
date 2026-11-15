<?php
/**
 * The website chat box (Brain Bank S11 part 2; docs/ADVISOR.md and
 * docs/CONNECTOR.md "The website advisor").
 *
 * The visitor's browser talks to this site only: a small REST relay under
 * /wp-json/brain-bank/v1/advisor/ signs each request with the connector's
 * secret and passes it to Brain Bank. Brain Bank is never called while a
 * page is being built: whether the box shows comes from a status kept here
 * and refreshed every five minutes by WP-Cron.
 *
 * Privacy: the visitor id is a random value in a first-party, HttpOnly
 * cookie set only after the visitor accepts the consent line; Brain Bank
 * keeps a keyed hash of it. No name, email or address goes to Brain Bank:
 * contact details go through the site's own enquiry form, which only gets
 * the conversation's handle in a hidden field, so the sent form can mark
 * the conversation as an enquiry.
 *
 * Fallback: when the chat is off, limited, slow (the browser waits 25 s) or
 * Brain Bank is down, the visitor is offered the enquiry form instead. The
 * site's pages never wait for Brain Bank.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BBC_ADVISOR_NS          = 'brain-bank/v1';
const BBC_ADVISOR_COOKIE      = 'bbc_advisor_visitor';
const BBC_ADVISOR_STATUS      = 'bbc_advisor_status';
const BBC_ADVISOR_LEADS       = 'bbc_advisor_leads';
const BBC_ADVISOR_CRON        = 'bbc_advisor_cron';
const BBC_ADVISOR_FIELD       = 'bbc_advisor_conversation';
const BBC_ADVISOR_QUESTION    = 500;
/** Seconds the relay waits for one answer; the browser gives up at 25 and offers the form. */
const BBC_ADVISOR_TIMEOUT     = 22;
/** The chat box hides when Brain Bank has not answered the status for this long. */
const BBC_ADVISOR_STALE       = 1800;
/** Enquiries waiting to be told to Brain Bank, at most. */
const BBC_ADVISOR_QUEUE       = 50;

add_action( 'rest_api_init', 'bbc_advisor_routes' );
add_action( 'wp_enqueue_scripts', 'bbc_advisor_assets' );
add_filter( 'cron_schedules', 'bbc_advisor_schedules' ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- five minutes, on purpose.
add_action( 'init', 'bbc_advisor_schedule' );
add_action( BBC_ADVISOR_CRON, 'bbc_advisor_cron_run' );

// The site's enquiry forms: a sent form with the hidden conversation field makes the conversation an enquiry.
add_action( 'elementor_pro/forms/new_record', 'bbc_advisor_form_sent', 10, 0 );
add_action( 'wpcf7_mail_sent', 'bbc_advisor_form_sent', 10, 0 );
add_action( 'wpforms_process_complete', 'bbc_advisor_form_sent', 10, 0 );
add_action( 'gform_after_submission', 'bbc_advisor_form_sent', 10, 0 );
/** Other form plugins: do_action( 'bbc_advisor_enquiry_sent' ) after a successful send. */
add_action( 'bbc_advisor_enquiry_sent', 'bbc_advisor_form_sent', 10, 0 );

/* ---------------------------------------------------------------------
 * Settings
 * ------------------------------------------------------------------- */

/** The chat box's settings, with their defaults. */
function bbc_advisor_settings() {
	$raw = bbc_settings_raw();

	return array(
		'show'    => ! empty( $raw['advisor_show'] ),
		'page'    => isset( $raw['advisor_page'] ) ? absint( $raw['advisor_page'] ) : 0,
		'form'    => isset( $raw['advisor_form'] ) ? (string) $raw['advisor_form'] : '',
		'field'   => isset( $raw['advisor_field'] ) ? (string) $raw['advisor_field'] : '',
		'label'   => isset( $raw['advisor_label'] ) ? (string) $raw['advisor_label'] : '',
		'title'   => isset( $raw['advisor_title'] ) ? (string) $raw['advisor_title'] : '',
		'color'   => isset( $raw['advisor_color'] ) ? (string) $raw['advisor_color'] : '',
		'side'    => isset( $raw['advisor_side'] ) && 'left' === $raw['advisor_side'] ? 'left' : 'right',
		'consent' => isset( $raw['advisor_consent'] ) ? (string) $raw['advisor_consent'] : '',
	);
}

/** A CSS selector a person typed: kept only when it holds nothing that could end the style or script it goes into. */
function bbc_advisor_clean_selector( $selector ) {
	$selector = trim( bbc_plain( $selector, 200 ) );

	return preg_match( '/^[A-Za-z0-9_\-\s\.#\[\]="\'^$*~|:(),>+]*$/', $selector ) && false === strpos( $selector, '</' ) ? $selector : '';
}

/** #rrggbb, or '' when it is not one. */
function bbc_advisor_clean_color( $color ) {
	$color = strtolower( trim( (string) $color ) );

	return preg_match( '/^#[0-9a-f]{6}$/', $color ) ? $color : '';
}

/** The colour the box uses: the setting, else the theme's main colour, else a dark slate. */
function bbc_advisor_accent() {
	$color = bbc_advisor_clean_color( bbc_advisor_settings()['color'] );
	if ( '' !== $color ) {
		return $color;
	}
	// Astra (the RFID Canada theme) keeps its main colour in astra-settings.
	$astra = get_option( 'astra-settings' );
	if ( is_array( $astra ) && ! empty( $astra['theme-color'] ) && bbc_advisor_clean_color( $astra['theme-color'] ) ) {
		return bbc_advisor_clean_color( $astra['theme-color'] );
	}
	if ( function_exists( 'wp_get_global_settings' ) ) {
		$palette = wp_get_global_settings( array( 'color', 'palette', 'theme' ) );
		if ( is_array( $palette ) ) {
			foreach ( array( 'primary', 'accent', 'contrast' ) as $slug ) {
				foreach ( $palette as $entry ) {
					if ( isset( $entry['slug'], $entry['color'] ) && $slug === $entry['slug'] && bbc_advisor_clean_color( $entry['color'] ) ) {
						return bbc_advisor_clean_color( $entry['color'] );
					}
				}
			}
		}
	}

	return '#1f2937';
}

/** WCAG relative luminance of #rrggbb. */
function bbc_advisor_luminance( $hex ) {
	$out = 0.0;
	foreach ( array( array( 1, 0.2126 ), array( 3, 0.7152 ), array( 5, 0.0722 ) ) as $channel ) {
		$c    = hexdec( substr( $hex, $channel[0], 2 ) ) / 255;
		$c    = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		$out += $channel[1] * $c;
	}

	return $out;
}

function bbc_advisor_contrast( $a, $b ) {
	$la = bbc_advisor_luminance( $a );
	$lb = bbc_advisor_luminance( $b );

	return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
}

/**
 * The box's colours: the accent for the button and the visitor's messages,
 * the text on it (white or near-black, whichever reads better), and a link
 * colour that reads on white (the accent when it does, else dark slate).
 *
 * @return array{accent:string, on:string, link:string}
 */
function bbc_advisor_colors() {
	$accent = bbc_advisor_accent();
	$on     = bbc_advisor_contrast( $accent, '#ffffff' ) >= bbc_advisor_contrast( $accent, '#111111' ) ? '#ffffff' : '#111111';
	$link   = bbc_advisor_contrast( $accent, '#ffffff' ) >= 4.5 ? $accent : '#1f2937';

	return array( 'accent' => $accent, 'on' => $on, 'link' => $link );
}

/** The page with the enquiry form, or 0. */
function bbc_advisor_enquiry_page() {
	$page = bbc_advisor_settings()['page'];

	return $page && 'publish' === get_post_status( $page ) ? $page : 0;
}

/* ---------------------------------------------------------------------
 * Status: whether Brain Bank's advisor answers for this site
 * ------------------------------------------------------------------- */

/** @return array{ok:bool, enabled:bool, available:bool, topics:array, retention_days:int, lead_days:int, at:int, ok_at:int, error:string} */
function bbc_advisor_status() {
	$saved = get_option( BBC_ADVISOR_STATUS );

	return wp_parse_args(
		is_array( $saved ) ? $saved : array(),
		array( 'ok' => false, 'enabled' => false, 'available' => false, 'topics' => array(), 'retention_days' => 90, 'lead_days' => 730, 'at' => 0, 'ok_at' => 0, 'error' => '' )
	);
}

/** Ask Brain Bank now and keep the answer. */
function bbc_advisor_refresh_status( $timeout = 8 ) {
	$status = bbc_advisor_status();
	if ( ! bbc_is_configured() ) {
		$status = array_merge( $status, array( 'ok' => false, 'enabled' => false, 'available' => false, 'at' => time(), 'error' => 'not_configured' ) );
		update_option( BBC_ADVISOR_STATUS, $status, true );

		return $status;
	}
	$result = bbc_api( 'GET', '/advisor/status', null, $timeout );
	if ( 200 === $result['code'] && is_array( $result['data'] ) ) {
		$d      = $result['data'];
		$topics = array();
		foreach ( isset( $d['topics'] ) && is_array( $d['topics'] ) ? array_slice( $d['topics'], 0, 8 ) : array() as $topic ) {
			if ( is_string( $topic ) && '' !== trim( $topic ) ) {
				$topics[] = bbc_plain( $topic, 80 );
			}
		}
		$status = array(
			'ok'             => true,
			'enabled'        => ! empty( $d['enabled'] ),
			'available'      => ! empty( $d['available'] ),
			'topics'         => $topics,
			'retention_days' => isset( $d['retention_days'] ) ? max( 1, (int) $d['retention_days'] ) : 90,
			'lead_days'      => isset( $d['lead_days'] ) ? max( 1, (int) $d['lead_days'] ) : 730,
			'at'             => time(),
			'ok_at'          => time(),
			'error'          => '',
		);
	} else {
		// Out of reach: keep what Brain Bank said last; the box hides once that is older than BBC_ADVISOR_STALE.
		$status = array_merge( $status, array( 'ok' => false, 'at' => time(), 'error' => $result['error'] ? $result['error'] : 'http_' . $result['code'] ) );
	}
	update_option( BBC_ADVISOR_STATUS, $status, true );

	return $status;
}

/** A relay answer told us something about the advisor: keep it, so the next pages show or hide the box at once. */
function bbc_advisor_note_status( array $change ) {
	$status = array_merge( bbc_advisor_status(), $change );
	if ( bbc_advisor_status() !== $status ) {
		update_option( BBC_ADVISOR_STATUS, $status, true );
	}
}

/** Whether the chat box can be offered to visitors now (the person's switch, the connection, Brain Bank's answer). */
function bbc_advisor_live() {
	if ( ! bbc_advisor_settings()['show'] || ! bbc_is_configured() ) {
		return false;
	}
	$status = bbc_advisor_status();

	return $status['enabled'] && $status['available'] && $status['ok_at'] > time() - BBC_ADVISOR_STALE;
}

/* ---------------------------------------------------------------------
 * WP-Cron: the status every five minutes, and enquiries waiting
 * ------------------------------------------------------------------- */

function bbc_advisor_schedules( $schedules ) {
	$schedules['bbc_five_minutes'] = array(
		'interval' => 300,
		'display'  => __( 'Every five minutes (Brain Bank chat box)', 'brain-bank-connector' ),
	);

	return $schedules;
}

/** Scheduled while the chat box is switched on, or enquiries wait; removed otherwise. */
function bbc_advisor_schedule() {
	$want = bbc_advisor_settings()['show'] || get_option( BBC_ADVISOR_LEADS );
	$next = wp_next_scheduled( BBC_ADVISOR_CRON );
	if ( $want && ! $next ) {
		wp_schedule_event( time() + 60, 'bbc_five_minutes', BBC_ADVISOR_CRON );
	} elseif ( ! $want && $next ) {
		wp_clear_scheduled_hook( BBC_ADVISOR_CRON );
	}
}

function bbc_advisor_cron_run() {
	if ( bbc_advisor_settings()['show'] ) {
		bbc_advisor_refresh_status();
	}
	bbc_advisor_flush_leads();
}

/* ---------------------------------------------------------------------
 * The relay
 * ------------------------------------------------------------------- */

function bbc_advisor_routes() {
	register_rest_route(
		BBC_ADVISOR_NS,
		'/advisor/(?P<action>start|message|feedback|brief)',
		array(
			'methods'             => 'POST',
			'callback'            => 'bbc_advisor_relay',
			// Public on purpose: visitors are not signed in. Guarded in bbc_advisor_guard().
			'permission_callback' => '__return_true',
		)
	);
}

/**
 * A refusal for the browser: {"error": code}, never cached.
 *
 * @param int $retry Seconds for Retry-After, or 0.
 */
function bbc_advisor_refuse( $code, $status, $retry = 0 ) {
	$response = new WP_REST_Response( array( 'error' => $code ), $status );
	bbc_advisor_no_store( $response );
	if ( $retry > 0 ) {
		$response->header( 'Retry-After', (string) (int) $retry );
	}

	return $response;
}

function bbc_advisor_no_store( WP_REST_Response $response ) {
	$response->header( 'Cache-Control', 'no-store, private' );
	$response->header( 'X-Robots-Tag', 'noindex' );
}

/** This site's host, lower case. */
function bbc_advisor_host() {
	return strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
}

/** The address of the visitor's page on this site without query and fragment (no personal data), or ''. */
function bbc_advisor_page( $page ) {
	if ( ! is_string( $page ) || strlen( $page ) > 2000 ) {
		return '';
	}
	$parts = wp_parse_url( $page );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
		|| strtolower( $parts['host'] ) !== bbc_advisor_host() ) {
		return '';
	}

	return esc_url_raw( strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' ) );
}

/** The visitor's address, hashed with this site's salt (kept in short-lived counters only). */
function bbc_advisor_client() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- hashed, never shown.
	/** Behind a proxy that does not set REMOTE_ADDR, return the visitor's address here. */
	$ip = (string) apply_filters( 'bbc_advisor_client_ip', $ip );

	return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
}

/**
 * Per-address limits on this site, before Brain Bank's own: a person asks a
 * few questions a minute; a script that makes new visitor ids is stopped here.
 *
 * @return int 0, or the seconds to wait.
 */
function bbc_advisor_throttle( $action ) {
	$limits = array(
		'start'    => array( array( 10, 3600 ) ),
		'message'  => array( array( 10, 60 ), array( 80, 3600 ) ),
		'feedback' => array( array( 30, 60 ) ),
		'brief'    => array( array( 10, 3600 ) ),
	);
	$limits = (array) apply_filters( 'bbc_advisor_limits', $limits );
	$who    = bbc_advisor_client();
	foreach ( isset( $limits[ $action ] ) ? $limits[ $action ] : array() as $limit ) {
		list( $max, $window ) = $limit;
		$slot  = (int) floor( time() / $window );
		$key   = 'bbc_rl_' . substr( md5( $action . '|' . $window . '|' . $slot . '|' . $who ), 0, 24 );
		$count = (int) get_transient( $key );
		if ( $count >= $max ) {
			return max( 1, ( $slot + 1 ) * $window - time() );
		}
		set_transient( $key, $count + 1, $window );
	}

	return 0;
}

/** The visitor id from the cookie, or ''. */
function bbc_advisor_visitor() {
	$id = isset( $_COOKIE[ BBC_ADVISOR_COOKIE ] ) ? (string) $_COOKIE[ BBC_ADVISOR_COOKIE ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked below.

	return preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $id ) ? $id : '';
}

/** Make the visitor id and set its cookie: first party, HttpOnly, SameSite=Lax, one day. */
function bbc_advisor_new_visitor() {
	$id = bin2hex( random_bytes( 16 ) );
	if ( ! headers_sent() ) {
		setcookie(
			BBC_ADVISOR_COOKIE,
			$id,
			array(
				'expires'  => time() + DAY_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
	$_COOKIE[ BBC_ADVISOR_COOKIE ] = $id;

	return $id;
}

/**
 * Before any request reaches Brain Bank: the box is on here, the request
 * comes from this site's own pages as JSON, and the address is within its
 * limits.
 *
 * @return WP_REST_Response|null A refusal, or null to go on.
 */
function bbc_advisor_guard( WP_REST_Request $request, $action ) {
	if ( ! bbc_advisor_settings()['show'] || ! bbc_is_configured() ) {
		return bbc_advisor_refuse( 'advisor_off', 403 );
	}
	// Browsers name the page that sent a request; a request from another site is refused.
	$origin = (string) $request->get_header( 'origin' );
	if ( '' !== $origin && strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) !== bbc_advisor_host() ) {
		return bbc_advisor_refuse( 'cross_site', 403 );
	}
	$fetch = strtolower( (string) $request->get_header( 'sec_fetch_site' ) );
	if ( '' !== $fetch && ! in_array( $fetch, array( 'same-origin', 'none' ), true ) ) {
		return bbc_advisor_refuse( 'cross_site', 403 );
	}
	// JSON only: a form on another site cannot send it without the browser asking first.
	if ( false === stripos( (string) $request->get_header( 'content_type' ), 'application/json' ) || ! is_array( $request->get_json_params() ) ) {
		return bbc_advisor_refuse( 'invalid', 415 );
	}
	$wait = bbc_advisor_throttle( $action );
	if ( $wait > 0 ) {
		return bbc_advisor_refuse( 'rate_limited', 429, $wait );
	}

	return null;
}

/** A conversation handle from the browser, or ''. */
function bbc_advisor_handle( $value ) {
	return is_string( $value ) && preg_match( '/^[A-Za-z0-9]{32}$/', $value ) ? $value : '';
}

/** One relayed request from the chat box. */
function bbc_advisor_relay( WP_REST_Request $request ) {
	$action  = (string) $request['action'];
	$refused = bbc_advisor_guard( $request, $action );
	if ( $refused ) {
		return $refused;
	}
	$body = (array) $request->get_json_params();

	if ( 'start' === $action ) {
		if ( true !== ( isset( $body['consent'] ) ? $body['consent'] : null ) ) {
			return bbc_advisor_refuse( 'consent', 422 );
		}
		$visitor = bbc_advisor_visitor();
		if ( '' === $visitor ) {
			$visitor = bbc_advisor_new_visitor();
		}
		$result = bbc_api( 'POST', '/advisor/conversations', array( 'visitor' => $visitor, 'consent' => true, 'page' => bbc_advisor_page( isset( $body['page'] ) ? $body['page'] : '' ) ), 10 );

		return bbc_advisor_answer( $result, 'start' );
	}

	$handle  = bbc_advisor_handle( isset( $body['conversation'] ) ? $body['conversation'] : '' );
	$visitor = bbc_advisor_visitor();
	if ( '' === $handle || '' === $visitor ) {
		// No cookie (cleared, or another browser): the chat box starts a new conversation.
		return bbc_advisor_refuse( 'not_found', 404 );
	}
	$path = '/advisor/conversations/' . $handle;

	if ( 'message' === $action ) {
		$question = isset( $body['question'] ) && is_string( $body['question'] ) ? trim( wp_check_invalid_utf8( $body['question'], true ) ) : '';
		$length   = function_exists( 'mb_strlen' ) ? mb_strlen( $question ) : strlen( $question );
		if ( $length < 2 || $length > BBC_ADVISOR_QUESTION ) {
			return bbc_advisor_refuse( 'question', 422 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( BBC_ADVISOR_TIMEOUT + 20 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- some hosts forbid it; the default limit is longer anyway.
		}
		$result = bbc_api( 'POST', $path . '/messages', array( 'visitor' => $visitor, 'question' => $question, 'page' => bbc_advisor_page( isset( $body['page'] ) ? $body['page'] : '' ) ), BBC_ADVISOR_TIMEOUT );

		return bbc_advisor_answer( $result, 'message' );
	}

	if ( 'feedback' === $action ) {
		$turn   = isset( $body['turn'] ) ? (int) $body['turn'] : 0;
		$rating = isset( $body['rating'] ) && in_array( $body['rating'], array( 'up', 'down' ), true ) ? $body['rating'] : null;
		if ( $turn < 1 || $turn > 1000 ) {
			return bbc_advisor_refuse( 'invalid', 422 );
		}

		return bbc_advisor_answer( bbc_api( 'POST', $path . '/feedback', array( 'visitor' => $visitor, 'turn' => $turn, 'rating' => $rating ), 10 ), 'feedback' );
	}

	return bbc_advisor_answer( bbc_api( 'POST', $path . '/brief', array( 'visitor' => $visitor ), 10 ), 'brief' );
}

/**
 * Brain Bank's answer, for the browser. Only the fields the chat box shows
 * are passed on; a product link is kept only when it points at this site.
 * Anything Brain Bank says about its own connection (secret, switch,
 * contract, updates, out of reach) becomes "unavailable", so visitors never
 * read how the site is wired.
 */
function bbc_advisor_answer( array $result, $action ) {
	$code = (int) $result['code'];
	$data = is_array( $result['data'] ) ? $result['data'] : array();

	if ( $code >= 200 && $code < 300 ) {
		if ( 'start' === $action ) {
			bbc_advisor_note_status( array( 'enabled' => true, 'available' => true, 'ok' => true, 'ok_at' => time(), 'error' => '' ) );
			$out = array(
				'conversation' => bbc_advisor_handle( isset( $data['conversation'] ) ? $data['conversation'] : '' ),
				'ref'          => isset( $data['ref'] ) && is_string( $data['ref'] ) ? bbc_plain( $data['ref'], 20 ) : '',
				'turns_left'   => isset( $data['turns_left'] ) ? max( 0, (int) $data['turns_left'] ) : 0,
				'topics'       => array_values( array_filter( array_map( 'strval', isset( $data['topics'] ) && is_array( $data['topics'] ) ? array_slice( $data['topics'], 0, 8 ) : array() ) ) ),
			);
			if ( '' === $out['conversation'] ) {
				return bbc_advisor_refuse( 'unavailable', 503 );
			}
		} elseif ( 'message' === $action ) {
			$out = bbc_advisor_turn( $data );
		} elseif ( 'brief' === $action ) {
			$out = array(
				'ref'   => isset( $data['ref'] ) && is_string( $data['ref'] ) ? bbc_plain( $data['ref'], 20 ) : '',
				'brief' => isset( $data['brief'] ) && is_string( $data['brief'] ) ? bbc_advisor_text( $data['brief'], 4000 ) : '',
			);
		} else {
			$out = array( 'ok' => true );
		}
		$response = new WP_REST_Response( $out, 'start' === $action ? 201 : 200 );
		bbc_advisor_no_store( $response );

		return $response;
	}

	$error = (string) $result['error'];
	if ( 'advisor_off' === $error ) {
		bbc_advisor_note_status( array( 'enabled' => false, 'available' => false, 'ok' => true, 'ok_at' => time() ) );

		return bbc_advisor_refuse( 'advisor_off', 403 );
	}
	if ( 'limited' === $error ) {
		bbc_advisor_note_status( array( 'available' => false ) );

		return bbc_advisor_refuse( 'limited', 429 );
	}
	$passed = array(
		'not_found'    => 404,
		'ended'        => 410,
		'question'     => 422,
		'too_fast'     => 429,
		'rate_limited' => 429,
		'busy'         => 409,
	);
	if ( isset( $passed[ $error ] ) ) {
		return bbc_advisor_refuse( $error, $passed[ $error ], min( 60, (int) $result['retry_after'] ) );
	}
	if ( bbc_is_connection_error( $result ) ) {
		// The site's connection is wrong (secret, switch, contract): the admin screen says so.
		bbc_advisor_note_status( array( 'ok' => false, 'error' => $error ) );
	}

	return bbc_advisor_refuse( 'unavailable', 503, 0 === $code || $code >= 500 ? 30 : 0 );
}

/** One line of text from Brain Bank, at most $length characters, control characters out (newlines kept when $lines). */
function bbc_advisor_text( $text, $length, $lines = true ) {
	$text = wp_check_invalid_utf8( (string) $text, true );
	$text = (string) preg_replace( $lines ? '/[\x00-\x09\x0B-\x1F\x7F]+/u' : '/[\x00-\x1F\x7F]+/u', ' ', $text );
	$text = trim( $text );

	return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
}

/** A product link: kept only when it points at this site. */
function bbc_advisor_link( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return '';
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
		|| strtolower( $parts['host'] ) !== bbc_advisor_host() ) {
		return '';
	}

	return esc_url_raw( $url );
}

/** A turn as the chat box shows it (docs/CONNECTOR.md "The website advisor"). */
function bbc_advisor_turn( array $d ) {
	$answer = array();
	foreach ( isset( $d['answer'] ) && is_array( $d['answer'] ) ? array_slice( $d['answer'], 0, 8 ) : array() as $s ) {
		if ( is_array( $s ) && isset( $s['text'] ) && is_string( $s['text'] ) ) {
			$answer[] = array(
				'text'    => bbc_advisor_text( $s['text'], 600, false ),
				'sources' => array_values( array_map( 'intval', isset( $s['sources'] ) && is_array( $s['sources'] ) ? array_slice( $s['sources'], 0, 10 ) : array() ) ),
			);
		}
	}
	$sources = array();
	foreach ( isset( $d['sources'] ) && is_array( $d['sources'] ) ? array_slice( $d['sources'], 0, 30 ) : array() as $s ) {
		if ( is_array( $s ) ) {
			$sources[] = array(
				'n'         => isset( $s['n'] ) ? (int) $s['n'] : 0,
				'product'   => isset( $s['product'] ) ? bbc_advisor_text( $s['product'], 200, false ) : '',
				'attribute' => isset( $s['attribute'] ) ? bbc_advisor_text( $s['attribute'], 200, false ) : '',
				'value'     => isset( $s['value'] ) ? bbc_advisor_text( $s['value'], 300, false ) : '',
			);
		}
	}
	$products = array();
	foreach ( isset( $d['products'] ) && is_array( $d['products'] ) ? array_slice( $d['products'], 0, 5 ) : array() as $p ) {
		if ( is_array( $p ) && ! empty( $p['title'] ) ) {
			$products[] = array(
				'title' => bbc_advisor_text( $p['title'], 200, false ),
				'code'  => isset( $p['code'] ) && is_string( $p['code'] ) ? bbc_advisor_text( $p['code'], 80, false ) : '',
				'url'   => bbc_advisor_link( isset( $p['url'] ) ? $p['url'] : '' ),
			);
		}
	}
	$handoff = isset( $d['handoff'] ) && is_array( $d['handoff'] ) ? $d['handoff'] : array();
	$status  = isset( $d['status'] ) && in_array( $d['status'], array( 'answered', 'partial', 'not_answered', 'handoff', 'failed', 'limited' ), true ) ? $d['status'] : 'failed';
	$line    = function ( $key, $length ) use ( $d ) {
		return isset( $d[ $key ] ) && is_string( $d[ $key ] ) ? bbc_advisor_text( $d[ $key ], $length, false ) : '';
	};

	return array(
		'turn'       => isset( $d['turn'] ) ? (int) $d['turn'] : 0,
		'status'     => $status,
		'limit'      => isset( $d['limit'] ) && is_string( $d['limit'] ) ? sanitize_key( $d['limit'] ) : '',
		'answer'     => $answer,
		'sources'    => $sources,
		'products'   => $products,
		'clarify'    => $line( 'clarify', 300 ),
		'say'        => $line( 'say', 300 ),
		'handoff'    => array(
			'offered' => ! empty( $handoff['offered'] ),
			'reason'  => isset( $handoff['reason'] ) && is_string( $handoff['reason'] ) ? sanitize_key( $handoff['reason'] ) : '',
			'say'     => isset( $handoff['say'] ) && is_string( $handoff['say'] ) ? bbc_advisor_text( $handoff['say'], 300, false ) : '',
		),
		'note'       => $line( 'note', 200 ),
		'turns_left' => isset( $d['turns_left'] ) ? max( 0, (int) $d['turns_left'] ) : 0,
	);
}

/* ---------------------------------------------------------------------
 * The enquiry form: a sent form makes the conversation an enquiry
 * ------------------------------------------------------------------- */

/**
 * After the site's form was sent (Elementor Pro, Contact Form 7, WPForms,
 * Gravity Forms, or do_action( 'bbc_advisor_enquiry_sent' )): when it carries
 * the chat's hidden field and the visitor's cookie, tell Brain Bank. A slow
 * or failed call never holds up or breaks the form: it waits in a short
 * queue for the next WP-Cron run.
 */
function bbc_advisor_form_sent() {
	static $done = false;
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the form plugin checked its own request; this only reads one id.
	$handle  = bbc_advisor_handle( isset( $_POST[ BBC_ADVISOR_FIELD ] ) ? wp_unslash( $_POST[ BBC_ADVISOR_FIELD ] ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- matched against [A-Za-z0-9]{32}.
	$visitor = bbc_advisor_visitor();
	if ( $done || '' === $handle || '' === $visitor || ! bbc_is_configured() ) {
		return;
	}
	$done = true;
	if ( ! bbc_advisor_send_lead( $handle, $visitor, 4 ) ) {
		bbc_advisor_queue_lead( $handle, $visitor );
	}
}

/** @return bool true when Brain Bank has it, or will never take it (unknown conversation). */
function bbc_advisor_send_lead( $handle, $visitor, $timeout ) {
	$result = bbc_api( 'POST', '/advisor/conversations/' . $handle . '/lead', array( 'visitor' => $visitor ), $timeout );

	return ( 200 === $result['code'] ) || in_array( $result['error'], array( 'not_found', 'invalid' ), true );
}

function bbc_advisor_queue_lead( $handle, $visitor ) {
	$queue = get_option( BBC_ADVISOR_LEADS );
	$queue = is_array( $queue ) ? $queue : array();
	foreach ( $queue as $item ) {
		if ( $item['handle'] === $handle ) {
			return;
		}
	}
	$queue[] = array( 'handle' => $handle, 'visitor' => $visitor, 'at' => time(), 'tries' => 0 );
	update_option( BBC_ADVISOR_LEADS, array_slice( $queue, -BBC_ADVISOR_QUEUE ), false );
	bbc_advisor_schedule();
}

/** Tell Brain Bank the enquiries that wait; each is tried up to 12 times (an hour) and dropped after a day. */
function bbc_advisor_flush_leads() {
	$queue = get_option( BBC_ADVISOR_LEADS );
	if ( ! is_array( $queue ) || ! $queue ) {
		return;
	}
	$left = array();
	foreach ( $queue as $item ) {
		if ( ! isset( $item['handle'], $item['visitor'] ) || $item['at'] < time() - DAY_IN_SECONDS || $item['tries'] >= 12 ) {
			continue;
		}
		if ( ! bbc_advisor_send_lead( $item['handle'], $item['visitor'], 8 ) ) {
			$item['tries']++;
			$left[] = $item;
		}
	}
	if ( $left ) {
		update_option( BBC_ADVISOR_LEADS, $left, false );
	} else {
		delete_option( BBC_ADVISOR_LEADS );
	}
}

/* ---------------------------------------------------------------------
 * The chat box on the site's pages
 * ------------------------------------------------------------------- */

/** Whether this page gets the chat box (filter bbc_advisor_show to leave pages out). */
function bbc_advisor_page_wanted() {
	if ( is_admin() || is_feed() || is_embed() || bbc_is_own_fetch() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return false;
	}
	$wanted = true;
	// Checkout, cart and account pages: a visitor there is busy with something else.
	if ( ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
		$wanted = false;
	}

	return (bool) apply_filters( 'bbc_advisor_show', $wanted );
}

/** The texts the chat box shows. Every one can be changed with the filter bbc_advisor_texts. */
function bbc_advisor_texts() {
	$status = bbc_advisor_status();
	$s      = bbc_advisor_settings();
	$consent = trim( $s['consent'] );
	if ( '' === $consent ) {
		$consent = sprintf(
			/* translators: 1: days a conversation is kept, 2: days one sent with the enquiry form is kept */
			__( 'We answer from our published product information. Please do not share personal details here. We keep your questions for up to %1$s days, or %2$s days when you send them to our team with the enquiry form, to answer you and to improve our product information.', 'brain-bank-connector' ),
			number_format_i18n( $status['retention_days'] ),
			number_format_i18n( $status['lead_days'] )
		);
	}

	return (array) apply_filters(
		'bbc_advisor_texts',
		array(
			'label'      => '' !== trim( $s['label'] ) ? $s['label'] : __( 'Ask about our products', 'brain-bank-connector' ),
			'title'      => '' !== trim( $s['title'] ) ? $s['title'] : __( 'Product questions', 'brain-bank-connector' ),
			'subtitle'   => __( 'Answers from our published product information', 'brain-bank-connector' ),
			'consent'    => $consent,
			'privacy'    => __( 'Privacy policy', 'brain-bank-connector' ),
			'start'      => __( 'Start', 'brain-bank-connector' ),
			'starting'   => __( 'Starting…', 'brain-bank-connector' ),
			'close'      => __( 'Close', 'brain-bank-connector' ),
			'question'   => __( 'Your question', 'brain-bank-connector' ),
			'placeholder' => __( 'For example: which tag reads on metal?', 'brain-bank-connector' ),
			'send'       => __( 'Send', 'brain-bank-connector' ),
			/* translators: 1: characters typed, 2: characters allowed */
			'count'      => __( '%1$s of %2$s characters', 'brain-bank-connector' ),
			'keys'       => __( 'Enter sends, Shift and Enter starts a new line.', 'brain-bank-connector' ),
			'you'        => __( 'You asked:', 'brain-bank-connector' ),
			'we'         => __( 'Answer:', 'brain-bank-connector' ),
			'waiting'    => __( 'Looking that up…', 'brain-bank-connector' ),
			/* translators: %s: list of product families */
			'topics'     => __( 'You can ask about: %s.', 'brain-bank-connector' ),
			'sources'    => __( 'Where this comes from', 'brain-bank-connector' ),
			/* translators: %s: source number */
			'source'     => __( 'source %s', 'brain-bank-connector' ),
			'products'   => __( 'Products', 'brain-bank-connector' ),
			'helpful'    => __( 'Was this helpful?', 'brain-bank-connector' ),
			'yes'        => __( 'Yes', 'brain-bank-connector' ),
			'no'         => __( 'No', 'brain-bank-connector' ),
			'thanks'     => __( 'Thank you for telling us.', 'brain-bank-connector' ),
			'handoff'    => __( 'Send my questions to our team', 'brain-bank-connector' ),
			'preparing'  => __( 'Preparing your enquiry…', 'brain-bank-connector' ),
			'contact'    => __( 'Contact our team', 'brain-bank-connector' ),
			'down'       => __( 'Questions here are not available right now. Our team can help you instead.', 'brain-bank-connector' ),
			'slow'       => __( 'This is taking longer than it should. Our team can help you instead, or try again in a moment.', 'brain-bank-connector' ),
			'wait'       => __( 'Please wait a moment before your next question.', 'brain-bank-connector' ),
			/* translators: 1: fewest characters, 2: most characters */
			'length'     => __( 'Questions are %1$s to %2$s characters long.', 'brain-bank-connector' ),
			'oneLeft'    => __( 'One question left in this chat.', 'brain-bank-connector' ),
			/* translators: %s: number of questions */
			'left'       => __( '%s questions left in this chat.', 'brain-bank-connector' ),
			'full'       => __( 'This chat has reached its limit. Our team can take it from here.', 'brain-bank-connector' ),
			'restart'    => __( 'New chat', 'brain-bank-connector' ),
			'prefilled'  => __( 'Your questions from the chat are in the message below. You can change them before you send the form.', 'brain-bank-connector' ),
		)
	);
}

/** The chat box's script and style, with its settings (no nonce: pages stay cacheable). */
function bbc_advisor_assets() {
	if ( ! bbc_advisor_settings()['show'] || ! bbc_is_configured() || ! bbc_advisor_page_wanted() ) {
		return;
	}
	$live    = bbc_advisor_live();
	$enquiry = bbc_advisor_enquiry_page();
	$here    = $enquiry && is_page( $enquiry );
	// The enquiry page always gets the script, to fill in the form, even while the chat itself is unavailable.
	if ( ! $live && ! $here ) {
		return;
	}
	$s      = bbc_advisor_settings();
	$colors = bbc_advisor_colors();
	$url    = plugin_dir_url( BBC_FILE );
	wp_enqueue_style( 'bbc-advisor', $url . 'assets/advisor.css', array(), BBC_VERSION );
	wp_add_inline_style( 'bbc-advisor', sprintf( ':root{--bbc-a-accent:%1$s;--bbc-a-on-accent:%2$s;--bbc-a-link:%3$s}', $colors['accent'], $colors['on'], $colors['link'] ) );
	wp_enqueue_script( 'bbc-advisor', $url . 'assets/advisor.js', array(), BBC_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	$status  = bbc_advisor_status();
	$privacy = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
	$config  = array(
		'api'         => esc_url_raw( rest_url( BBC_ADVISOR_NS . '/advisor/' ) ),
		'launcher'    => $live,
		'side'        => $s['side'],
		'enquiryUrl'  => $enquiry ? esc_url_raw( get_permalink( $enquiry ) ) : '',
		'enquiryPage' => $here,
		'form'        => bbc_advisor_clean_selector( $s['form'] ),
		'field'       => bbc_advisor_clean_selector( $s['field'] ),
		'hidden'      => BBC_ADVISOR_FIELD,
		'privacyUrl'  => $privacy ? esc_url_raw( $privacy ) : '',
		'topics'      => $status['topics'],
		'min'         => 2,
		'max'         => BBC_ADVISOR_QUESTION,
		'timeout'     => 25000,
		'firstGap'    => 2200,
		'text'        => bbc_advisor_texts(),
	);
	wp_add_inline_script( 'bbc-advisor', 'window.bbcAdvisor=' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
}
