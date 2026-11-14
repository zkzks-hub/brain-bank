<?php
/**
 * Expert Desk theme helpers: the page frame shared by every screen.
 */

defined( 'ABSPATH' ) || exit;

/**
 * URL of a theme asset, versioned by its modification time.
 *
 * @param string $file Path inside assets/.
 */
function xd_asset_url( $file ) {
	$path = get_template_directory() . '/assets/' . $file;
	$ver  = is_file( $path ) ? (string) filemtime( $path ) : '0';
	return get_template_directory_uri() . '/assets/' . $file . '?v=' . $ver;
}

/**
 * Workspace name from the server config, for example the client's name.
 */
function xd_workspace_name() {
	return defined( 'XD_WORKSPACE_NAME' ) ? XD_WORKSPACE_NAME : '';
}

/**
 * Opening of every screen.
 *
 * @param string $title Screen title, shown in the browser tab.
 * @param string $body  Class on the body element.
 */
function xd_screen_open( $title, $body = '' ) {
	?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<title><?php echo esc_html( $title . ' | Expert Desk' ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( xd_asset_url( 'app.css' ) ); ?>">
</head>
<body class="<?php echo esc_attr( $body ); ?>">
<a class="xd-skip" href="#main">Skip to content</a>
	<?php
}

/**
 * Product mark: the name, with the maker underneath.
 */
function xd_brand() {
	?>
	<div class="xd-brand">
		<span class="xd-brand__name">Expert Desk</span>
		<span class="xd-brand__by">by ParaGuru</span>
	</div>
	<?php
}

/**
 * Closing of every screen.
 */
function xd_screen_close() {
	?>
<footer class="xd-footer">
	<p>&copy; <?php echo esc_html( gmdate( 'Y' ) ); ?> ParaGuru LLC</p>
</footer>
</body>
</html>
	<?php
}

/**
 * Setup checks shown to the Super Admin on the start page.
 * Each item: label, state (ok|warn|fail), detail.
 */
function xd_setup_checks() {
	global $wpdb;

	$checks = array();

	$checks[] = array(
		'label'  => 'WordPress engine',
		'state'  => 'ok',
		'detail' => 'Version ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION,
	);

	$checks[] = array(
		'label'  => 'Core database',
		'state'  => 'ok',
		'detail' => DB_NAME . ', server ' . $wpdb->db_version(),
	);

	if ( ! defined( 'XD_PUBLIC_DB_NAME' ) ) {
		$checks[] = array(
			'label'  => 'Public database',
			'state'  => 'fail',
			'detail' => 'Not set in the server config.',
		);
	} else {
		$ok = false;
		if ( function_exists( 'mysqli_init' ) ) {
			mysqli_report( MYSQLI_REPORT_OFF );
			$link = mysqli_init();
			$ok   = $link && @mysqli_real_connect( $link, XD_PUBLIC_DB_HOST, XD_PUBLIC_DB_USER, XD_PUBLIC_DB_PASSWORD, XD_PUBLIC_DB_NAME );
			if ( $link ) {
				@mysqli_close( $link );
			}
		}
		$checks[] = array(
			'label'  => 'Public database',
			'state'  => $ok ? 'ok' : 'fail',
			'detail' => XD_PUBLIC_DB_NAME . ( $ok ? ', connected with its own user' : ', connection failed' ),
		);
	}

	$last = (int) get_option( 'xd_cron_last_run', 0 );
	if ( ! $last ) {
		$checks[] = array(
			'label'  => 'Server cron',
			'state'  => 'warn',
			'detail' => 'No run recorded yet.',
		);
	} else {
		$age      = time() - $last;
		$checks[] = array(
			'label'  => 'Server cron',
			'state'  => $age <= 15 * MINUTE_IN_SECONDS ? 'ok' : 'warn',
			'detail' => 'Last run ' . human_time_diff( $last ) . ' ago (' . gmdate( 'Y-m-d H:i', $last ) . ' UTC)',
		);
	}

	$checks[] = array(
		'label'  => 'Sign-up',
		'state'  => get_option( 'users_can_register' ) ? 'fail' : 'ok',
		'detail' => get_option( 'users_can_register' ) ? 'Open' : 'Closed. Accounts by invitation only.',
	);

	$checks[] = array(
		'label'  => 'Search engines',
		'state'  => get_option( 'blog_public' ) ? 'fail' : 'ok',
		'detail' => get_option( 'blog_public' ) ? 'Allowed' : 'Asked not to index any page.',
	);

	return $checks;
}
