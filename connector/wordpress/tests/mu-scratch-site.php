<?php
/**
 * Test harness, scratch sites only (copied to wp-content/mu-plugins by ci.sh):
 * the family taxonomy the RFID Canada site has, so seed.php can use it.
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
