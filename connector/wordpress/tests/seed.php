<?php
/**
 * Test harness: fills an EMPTY scratch WordPress + WooCommerce with families
 * and products for the connector. Never run it on a real site.
 *
 *   php seed.php /path/to/wordpress
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( "Usage: php seed.php /path/to/wordpress\n" );
}
$_SERVER['HTTP_HOST'] = parse_url( 'http://127.0.0.1', PHP_URL_HOST );
require rtrim( $argv[1], '/' ) . '/wp-load.php';

if ( (int) wp_count_posts( 'product' )->publish > 0 ) {
	exit( "This site already has products; the seed only runs on an empty scratch site.\n" );
}

$tax = 'product-subcategory';
$big = wp_insert_term( 'Mount-On-Metal Tags', $tax, array( 'slug' => 'mount-on-metal-tags' ) );
$sub = wp_insert_term( 'High-Temperature Tags', $tax, array( 'slug' => 'high-temperature-tags', 'parent' => $big['term_id'] ) );
$rdr = wp_insert_term( 'Fixed Readers', $tax, array( 'slug' => 'fixed-readers' ) );
wp_insert_term( 'Empty Family', $tax, array( 'slug' => 'empty-family' ) );
$brand = wp_insert_term( 'Xerafy', 'product_brand' );

for ( $i = 1; $i <= 230; $i++ ) {
	$product = new WC_Product_Simple();
	$product->set_name( "On-metal tag $i" );
	$product->set_sku( "MOM-$i" );
	$product->set_status( 0 === $i % 40 ? 'draft' : 'publish' );
	$product->set_regular_price( (string) ( 2 + $i / 100 ) );
	$product->set_description( "<p>Rugged tag $i. Datasheet: <a href=\"https://example.com/files/mom-$i.pdf\">PDF</a></p>" . ( 7 === $i ? str_repeat( '<p>long text é</p>', 40000 ) : '' ) );
	$product->set_short_description( "Tag $i" );
	$id = $product->save();
	wp_set_object_terms( $id, array( (int) ( 0 === $i % 10 ? $sub['term_id'] : $big['term_id'] ) ), $tax );
	if ( ! is_wp_error( $brand ) ) {
		wp_set_object_terms( $id, array( (int) $brand['term_id'] ), 'product_brand' );
	}
	if ( 1 === $i % 50 ) {
		update_post_meta( $id, '_sku', 'DUP-1' ); // a duplicate code every 50 (WooCommerce refuses it through set_sku)
	}
	update_post_meta( $id, 'operating_temperature', '-40 to ' . ( 85 + $i % 3 ) . ' C' );
	update_post_meta( $id, 'specs', array( 'frequency' => '902-928 MHz', 'chip' => 'Monza R6' ) );
	if ( 3 === $i ) {
		update_post_meta( $id, 'huge_meta', str_repeat( 'x', 700000 ) );
	}
	if ( 0 === $i % 25 ) {
		// What other plugins leave in product meta: never sent (quality review M5).
		update_post_meta( $id, 'api_key', 'seed-secret-value' );
		update_post_meta( $id, 'stripe_access_token', 'seed-secret-value' );
		update_post_meta( $id, '_some_plugin_state', 'seed-secret-value' );
	}
}

// A variable reader with a global attribute.
$attr_id = wc_create_attribute( array( 'name' => 'Ports', 'slug' => 'ports' ) );
register_taxonomy( 'pa_ports', 'product' );
$terms = array();
foreach ( array( '2', '4' ) as $value ) {
	$terms[] = wp_insert_term( $value, 'pa_ports' )['term_id'];
}
$attribute = new WC_Product_Attribute();
$attribute->set_id( $attr_id );
$attribute->set_name( 'pa_ports' );
$attribute->set_options( $terms );
$attribute->set_visible( true );
$attribute->set_variation( true );
$local = new WC_Product_Attribute();
$local->set_name( 'Interface' );
$local->set_options( array( 'Ethernet', 'USB' ) );
$reader = new WC_Product_Variable();
$reader->set_name( 'Fixed reader FX' );
$reader->set_sku( 'FX-READER' );
$reader->set_attributes( array( $attribute, $local ) );
$reader_id = $reader->save();
foreach ( array( '2', '4' ) as $value ) {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $reader_id );
	$variation->set_attributes( array( 'pa_ports' => $value ) );
	$variation->set_sku( "FX-$value" );
	$variation->set_regular_price( '1200' );
	$variation->save();
}
wp_set_object_terms( $reader_id, array( (int) $rdr['term_id'] ), $tax );

echo "Seeded 231 products in 3 families plus an empty one.\n";
