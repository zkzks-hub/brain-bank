<?php
/**
 * Install drop-in. WordPress loads this file once, while it installs.
 *
 * It replaces the sample content (first post, sample page, first comment)
 * with the settings this application needs.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings written right after the tables and the Super Admin account exist.
 *
 * @param int $user_id ID of the account created by the installer.
 */
function wp_install_defaults( $user_id ) {
	global $wpdb, $wp_rewrite;

	// WordPress expects the default category to exist.
	$wpdb->insert(
		$wpdb->terms,
		array(
			'term_id'    => 1,
			'name'       => 'Uncategorized',
			'slug'       => 'uncategorized',
			'term_group' => 0,
		)
	);
	$wpdb->insert(
		$wpdb->term_taxonomy,
		array(
			'term_id'     => 1,
			'taxonomy'    => 'category',
			'description' => '',
			'parent'      => 0,
			'count'       => 0,
		)
	);

	update_option( 'blogdescription', '' );
	update_option( 'default_role', 'subscriber' );
	update_option( 'default_comment_status', 'closed' );
	update_option( 'default_ping_status', 'closed' );
	update_option( 'default_pingback_flag', 0 );

	// Written directly: the hardening plugin filters these two options, so
	// update_option() would see no change and skip the write.
	foreach ( array( 'users_can_register', 'blog_public' ) as $option ) {
		$wpdb->update( $wpdb->options, array( 'option_value' => '0' ), array( 'option_name' => $option ) );
	}

	// Clean addresses for application screens.
	$wp_rewrite->set_permalink_structure( '/%postname%/' );

	update_user_meta( $user_id, 'show_welcome_panel', 0 );
}
