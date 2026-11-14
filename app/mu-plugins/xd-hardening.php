<?php
/**
 * Plugin Name: Hardening
 * Description: Security baseline for the engine. Always on.
 * Version: 0.1.0
 */

defined( 'ABSPATH' ) || exit;

/*
 * Sign-up stays closed. Accounts are created by the Super Admin only.
 */
add_filter( 'pre_option_users_can_register', '__return_zero' );

/*
 * XML-RPC, pingbacks and application passwords are off.
 * The server rules also refuse xmlrpc.php.
 */
add_filter( 'xmlrpc_enabled', '__return_false' );
add_filter( 'xmlrpc_methods', '__return_empty_array' );
add_filter( 'pings_open', '__return_false' );
add_filter( 'comments_open', '__return_false' );
add_filter( 'wp_is_application_passwords_available', '__return_false' );
add_filter(
	'wp_headers',
	function ( $headers ) {
		unset( $headers['X-Pingback'] );
		return $headers;
	}
);

/*
 * REST API: signed-in users only.
 * Priority 101 runs after the core cookie and nonce check. That check returns
 * true for a request without a valid nonce and signs it out, so anything that
 * is not an error is judged here by whether a user is still signed in.
 */
add_filter(
	'rest_authentication_errors',
	function ( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'xd_sign_in_required', 'Sign in required.', array( 'status' => 401 ) );
		}
		return $result;
	},
	101
);

/*
 * Nothing that lists users or content to the outside: no sitemaps, no author
 * archives, no discovery links, no generator tag, no emoji scripts.
 */
add_filter( 'wp_sitemaps_enabled', '__return_false' );
add_filter( 'author_rewrite_rules', '__return_empty_array' );
add_filter( 'the_generator', '__return_empty_string' );
add_action(
	'init',
	function () {
		remove_action( 'wp_head', 'wp_generator' );
		remove_action( 'wp_head', 'rsd_link' );
		remove_action( 'wp_head', 'feed_links', 2 );
		remove_action( 'wp_head', 'feed_links_extra', 3 );
		remove_action( 'wp_head', 'rest_output_link_wp_head' );
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head' );
		remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
		remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
		remove_action( 'wp_print_styles', 'print_emoji_styles' );
		remove_action( 'admin_print_styles', 'print_emoji_styles' );
	}
);

/*
 * Every page tells search engines to stay away. The server sends the same
 * header for static files.
 */
add_filter( 'pre_option_blog_public', '__return_zero' );
add_action(
	'send_headers',
	function () {
		header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
	}
);

/*
 * Sign-in errors never say whether the account exists.
 */
add_filter(
	'login_errors',
	function () {
		return 'The sign-in details are not correct.';
	}
);

/*
 * Secure cookies whenever the request is HTTPS.
 */
add_filter( 'secure_signon_cookie', 'is_ssl' );
add_filter( 'secure_logged_in_cookie', 'is_ssl' );

/*
 * WordPress never rewrites .htaccess. The file comes from the repository, and
 * a server-side change to it would block the next deploy.
 */
add_filter( 'flush_rewrite_rules_hard', '__return_false' );

/*
 * The WordPress toolbar never shows on application screens.
 */
add_filter( 'show_admin_bar', '__return_false' );
