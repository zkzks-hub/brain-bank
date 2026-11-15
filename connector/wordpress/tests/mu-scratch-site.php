<?php
/**
 * Test harness, scratch sites only (copied to wp-content/mu-plugins by ci.sh):
 * the family taxonomy the RFID Canada site has, so seed.php can use it, and
 * an enquiry form page for the chat box (advisor.php): a plain form that
 * says it was sent the way form plugins do (bbc_advisor_enquiry_sent).
 */

add_action(
	'init',
	function () {
		if ( ! taxonomy_exists( 'product-subcategory' ) ) {
			register_taxonomy(
				'product-subcategory',
				'product',
				array(
					'label'        => 'Product subcategories',
					'hierarchical' => true,
					'public'       => true,
					'show_ui'      => true,
				)
			);
		}
	},
	5
);

add_shortcode(
	'e2e_enquiry_form',
	function () {
		return '<form class="e2e-enquiry" data-bbc-enquiry method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="e2e_enquiry">'
			. '<p><label for="e2e-name">Name</label><br><input id="e2e-name" name="your-name" required></p>'
			. '<p><label for="e2e-email">Email</label><br><input id="e2e-email" type="email" name="your-email" required></p>'
			. '<p><label for="e2e-message">Message</label><br><textarea id="e2e-message" name="message" rows="8" cols="60"></textarea></p>'
			. '<p><button type="submit">Send</button></p></form>';
	}
);

function bbc_e2e_enquiry() {
	do_action( 'bbc_advisor_enquiry_sent' );
	wp_safe_redirect( add_query_arg( 'sent', '1', wp_get_referer() ? wp_get_referer() : home_url( '/' ) ) );
	exit;
}
add_action( 'admin_post_nopriv_e2e_enquiry', 'bbc_e2e_enquiry' );
add_action( 'admin_post_e2e_enquiry', 'bbc_e2e_enquiry' );
