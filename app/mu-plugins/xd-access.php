<?php
/**
 * Plugin Name: Access gate
 * Description: Guests see the sign-in screen and nothing else. Members never reach the WordPress admin screens.
 * Version: 0.1.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Route of the current front-end request, relative to the base address.
 * An empty string is the application's home.
 */
function xd_current_route() {
	$base = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : '/';
	$path = trailingslashit( $path );

	if ( 0 !== strpos( $path, $base ) ) {
		return '';
	}

	$route = trim( substr( $path, strlen( $base ) ), '/' );

	return 'index.php' === $route ? '' : $route;
}

/**
 * Who may open the WordPress admin screens: the platform Super Admin only,
 * for maintenance. Company accounts, their roles and departments are
 * application records (S2), never WordPress administrators.
 */
function xd_can_use_wp_admin() {
	return current_user_can( 'manage_options' );
}

/**
 * Render one application screen from the theme and stop.
 *
 * @param string $screen Screen name, a file in the theme's screens/ folder.
 * @param int    $status HTTP status.
 * @param array  $data   Values the screen needs.
 */
function xd_render_screen( $screen, $status = 200, $data = array() ) {
	status_header( $status );
	nocache_headers();
	header( 'Content-Type: text/html; charset=utf-8' );
	header( "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'" );

	$template = locate_template( 'screens/' . sanitize_key( $screen ) . '.php' );

	if ( $template ) {
		$xd = $data;
		require $template;
	} else {
		echo '<!doctype html><meta charset="utf-8"><title>Unavailable</title><p>This service is unavailable. Please try again later.</p>';
	}

	exit;
}

/*
 * Sign-in. The form posts to the application's home and is handled here.
 * Lockout, second factor and emailed sign-in links arrive in S2.
 */
$GLOBALS['xd_sign_in_error'] = '';

add_action(
	'init',
	function () {
		if ( is_admin() || wp_doing_ajax() || wp_installing() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			return;
		}
		if ( ! isset( $_POST['xd_action'] ) || 'sign_in' !== $_POST['xd_action'] ) {
			return;
		}

		if ( is_user_logged_in() ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		$nonce = isset( $_POST['xd_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['xd_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'xd_sign_in' ) ) {
			$GLOBALS['xd_sign_in_error'] = 'The page was open too long. Please sign in again.';
			return;
		}

		$login    = isset( $_POST['xd_login'] ) ? sanitize_text_field( wp_unslash( $_POST['xd_login'] ) ) : '';
		$password = isset( $_POST['xd_password'] ) ? (string) wp_unslash( $_POST['xd_password'] ) : '';

		if ( '' === $login || '' === $password ) {
			$GLOBALS['xd_sign_in_error'] = 'Enter your email or username and your password.';
			return;
		}

		$user = wp_signon(
			array(
				'user_login'    => $login,
				'user_password' => $password,
				'remember'      => ! empty( $_POST['xd_remember'] ),
			),
			is_ssl()
		);

		if ( is_wp_error( $user ) ) {
			$GLOBALS['xd_sign_in_error'] = 'The sign-in details are not correct.';
			return;
		}

		wp_safe_redirect( home_url( '/' ) );
		exit;
	},
	5
);

/*
 * Every front-end request ends here, before WordPress picks a template.
 * Guests get the sign-in screen at the home address and are sent there from
 * anywhere else. Members get application screens only: no posts, feeds,
 * archives or other WordPress output.
 */
add_action(
	'template_redirect',
	function () {
		if ( wp_installing() ) {
			return;
		}

		$route = xd_current_route();

		if ( ! is_user_logged_in() ) {
			if ( '' !== $route || ( ! empty( $_GET ) ) ) {
				wp_safe_redirect( home_url( '/' ), 302 );
				exit;
			}
			xd_render_screen( 'sign-in', 200, array( 'error' => $GLOBALS['xd_sign_in_error'] ) );
		}

		if ( '' === $route ) {
			xd_render_screen( 'home' );
		}

		xd_render_screen( 'not-found', 404 );
	},
	0
);

/*
 * wp-login.php is not used. Guests are sent to the sign-in screen. Signing
 * out still goes through it, because WordPress checks the sign-out nonce there.
 */
add_filter(
	'login_url',
	function () {
		return home_url( '/' );
	}
);

add_action(
	'login_init',
	function () {
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : 'login';
		if ( 'logout' === $action && is_user_logged_in() ) {
			return;
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
);

add_filter(
	'logout_redirect',
	function () {
		return home_url( '/' );
	}
);

/*
 * The WordPress admin screens are for the Super Admin only. Everyone else is
 * sent back to the application. Background requests (admin-ajax.php) pass.
 */
add_action(
	'admin_init',
	function () {
		if ( wp_doing_ajax() || xd_can_use_wp_admin() ) {
			return;
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
);

/*
 * The installer and the database upgrade screen stay reachable for the
 * Super Admin only once WordPress is installed.
 */
add_action(
	'init',
	function () {
		$script = isset( $_SERVER['SCRIPT_FILENAME'] ) ? realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) : false;
		$guard  = array( realpath( ABSPATH . 'wp-admin/install.php' ), realpath( ABSPATH . 'wp-admin/upgrade.php' ) );
		if ( ! $script || ! in_array( $script, $guard, true ) ) {
			return;
		}
		if ( ! is_blog_installed() || xd_can_use_wp_admin() ) {
			return;
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	},
	0
);

/*
 * The six-monthly "confirm the admin email" screen lives on wp-login.php,
 * which this application does not show.
 */
add_filter( 'admin_email_check_interval', '__return_zero' );
