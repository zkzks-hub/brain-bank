<?php
/**
 * What the site says about each product: one item per product, built the
 * same way every time so a chunk sent again has the same bytes.
 *
 * fields holds the content, the product's own meta (ACF included; other
 * plugins' "_" bookkeeping and anything that looks like a credential are left
 * out, see bbc_meta_key_sent), the terms of every product taxonomy, the WooCommerce view of the product (type, prices,
 * attributes, variations), attachments and PDF links. Brain Bank keeps it as
 * sent; the defect report and snapshots read it later.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Brain Bank refuses fields above 512 KB; stay under it. */
const BBC_FIELDS_LIMIT = 500000;

/** Meta that says nothing about the product. */
function bbc_skipped_meta_keys() {
	return apply_filters(
		'bbc_skipped_meta_keys',
		array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug' )
	);
}

/**
 * Meta keys that start with "_" and still describe the product: the
 * WooCommerce product fields and the SEO plugins' title and description.
 * Every other "_" key is a plugin's own bookkeeping and is not sent
 * (quality review M5). ACF's "_name" keys are read for acf_fields only.
 */
function bbc_allowed_hidden_meta_keys() {
	return apply_filters(
		'bbc_allowed_hidden_meta_keys',
		array(
			'_sku', '_global_unique_id', '_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to',
			'_stock', '_stock_status', '_manage_stock', '_backorders', '_low_stock_amount', '_sold_individually',
			'_weight', '_length', '_width', '_height', '_virtual', '_downloadable', '_tax_status', '_tax_class',
			'_thumbnail_id', '_product_image_gallery', '_product_attributes', '_default_attributes', '_product_version',
			'_upsell_ids', '_crosssell_ids', '_product_url', '_button_text', '_wc_average_rating', '_wc_review_count',
			'_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw',
		)
	);
}

/**
 * Keys that may hold credentials or session data, whatever plugin wrote them.
 * Matched on the key name, never sent, not even when allowed above.
 */
function bbc_secret_meta_pattern() {
	return (string) apply_filters( 'bbc_secret_meta_pattern', '/(pass(word|wd)?|token|secret|api_?key|access_?key|private_?key|credential|nonce|session|_transient|oauth|auth_?code)/i' );
}

/** Whether a meta key goes to Brain Bank. */
function bbc_meta_key_sent( $key ) {
	$key = (string) $key;
	if ( '' === $key || in_array( $key, bbc_skipped_meta_keys(), true ) || preg_match( bbc_secret_meta_pattern(), $key ) ) {
		return false;
	}

	return '_' !== $key[0] || in_array( $key, bbc_allowed_hidden_meta_keys(), true );
}

/** Whether products that visitors cannot see (draft, pending, private) are sent too. */
function bbc_send_hidden_products() {
	return (bool) bbc_settings_raw()['send_hidden'];
}

/**
 * Product statuses a family export includes: published and scheduled, plus
 * draft, pending and private only when the setting says so (quality review M5).
 */
function bbc_item_statuses() {
	$statuses = array( 'publish', 'future' );
	if ( bbc_send_hidden_products() ) {
		$statuses = array_merge( $statuses, array( 'draft', 'pending', 'private' ) );
	}

	return apply_filters( 'bbc_item_statuses', $statuses );
}

/**
 * Items for the given product ids, in the order given.
 *
 * @param int[] $ids Product ids.
 * @return array[]
 */
function bbc_build_items( array $ids ) {
	$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
	if ( ! $ids ) {
		return array();
	}

	_prime_post_caches( $ids, false, true );
	$taxonomies = get_object_taxonomies( 'product' );
	$terms      = bbc_terms_by_post( $ids, $taxonomies );
	$children   = bbc_attachments_by_parent( $ids );

	$items = array();
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( ! $post || 'product' !== $post->post_type ) {
			continue;
		}
		$items[] = bbc_build_item( $post, isset( $terms[ $id ] ) ? $terms[ $id ] : array(), isset( $children[ $id ] ) ? $children[ $id ] : array() );
	}

	return $items;
}

/**
 * @param WP_Post $post
 * @param array   $terms       taxonomy => list of terms.
 * @param int[]   $attached    Attachment ids whose parent is this product.
 * @return array
 */
function bbc_build_item( $post, array $terms, array $attached ) {
	$all  = bbc_post_meta( $post->ID );
	$meta = bbc_sent_meta( $all );
	$woo  = bbc_woo_view( $post->ID );

	$attachment_ids = $attached;
	if ( ! empty( $meta['_thumbnail_id'] ) ) {
		$attachment_ids[] = (int) $meta['_thumbnail_id'];
	}
	if ( ! empty( $meta['_product_image_gallery'] ) && is_string( $meta['_product_image_gallery'] ) ) {
		$attachment_ids = array_merge( $attachment_ids, array_map( 'intval', explode( ',', $meta['_product_image_gallery'] ) ) );
	}
	$acf = array_intersect_key( bbc_acf_map( $all ), $meta );
	foreach ( $acf as $name => $field ) {
		if ( in_array( $field['type'], array( 'file', 'image', 'gallery' ), true ) && isset( $meta[ $name ] ) ) {
			foreach ( (array) $meta[ $name ] as $value ) {
				if ( is_numeric( $value ) ) {
					$attachment_ids[] = (int) $value;
				}
			}
		}
	}

	$sku = isset( $meta['_sku'] ) && is_string( $meta['_sku'] ) && '' !== trim( $meta['_sku'] ) ? $meta['_sku'] : null;

	$fields = array(
		'post_type'    => $post->post_type,
		'slug'         => $post->post_name,
		'parent'       => (int) $post->post_parent,
		'menu_order'   => (int) $post->menu_order,
		'created_at'   => bbc_iso( $post->post_date_gmt ),
		'content'      => $post->post_content,
		'excerpt'      => $post->post_excerpt,
		'meta'         => $meta,
		'acf_fields'   => $acf,
		'terms'        => $terms,
		'woocommerce'  => $woo,
		'attachments'  => bbc_attachments( $attachment_ids ),
		'pdf_links'    => bbc_pdf_links( $post->post_content, bbc_pdf_meta( $all ) ),
	);
	$fields = apply_filters( 'bbc_item_fields', $fields, $post );
	$fields = bbc_fit_fields( $fields );

	return array(
		'site_id'     => (int) $post->ID,
		'kind'        => 'product',
		'sku'         => $sku,
		'title'       => $post->post_title,
		'status'      => $post->post_status,
		'url'         => get_permalink( $post ),
		'modified_at' => bbc_iso( $post->post_modified_gmt ),
		'fields'      => $fields,
	);
}

/** GMT database date to ISO 8601, or null. */
function bbc_iso( $gmt ) {
	if ( ! $gmt || '0000-00-00 00:00:00' === $gmt ) {
		return null;
	}

	return str_replace( ' ', 'T', $gmt ) . 'Z';
}

/** All meta of a post, unserialized; a key with several values becomes a list. */
function bbc_post_meta( $post_id ) {
	$all  = get_post_meta( $post_id );
	$skip = bbc_skipped_meta_keys();
	$out  = array();
	if ( ! is_array( $all ) ) {
		return $out;
	}
	ksort( $all, SORT_STRING );
	foreach ( $all as $key => $values ) {
		if ( in_array( $key, $skip, true ) ) {
			continue;
		}
		$values      = array_map( 'maybe_unserialize', (array) $values );
		$out[ $key ] = 1 === count( $values ) ? $values[0] : array_values( $values );
	}

	return $out;
}

/**
 * Meta read for PDF addresses: also "_" keys (a datasheet field may be one),
 * never a key that looks like a credential. Only the addresses are sent.
 */
function bbc_pdf_meta( array $meta ) {
	$out = array();
	foreach ( $meta as $key => $value ) {
		if ( ! in_array( (string) $key, bbc_skipped_meta_keys(), true ) && ! preg_match( bbc_secret_meta_pattern(), (string) $key ) ) {
			$out[ $key ] = $value;
		}
	}

	return $out;
}

/** The part of the meta that is sent (bbc_meta_key_sent). */
function bbc_sent_meta( array $meta ) {
	$out = array();
	foreach ( $meta as $key => $value ) {
		if ( bbc_meta_key_sent( $key ) ) {
			$out[ $key ] = $value;
		}
	}

	return $out;
}

/**
 * ACF field names, labels and types for the meta of one product (ACF stores
 * the field key under "_name"). Empty when ACF is not active.
 */
function bbc_acf_map( array $meta ) {
	if ( ! function_exists( 'acf_get_field' ) ) {
		return array();
	}
	$map = array();
	foreach ( $meta as $key => $value ) {
		if ( '_' !== substr( $key, 0, 1 ) || ! is_string( $value ) || 0 !== strpos( $value, 'field_' ) ) {
			continue;
		}
		$name = substr( $key, 1 );
		if ( ! array_key_exists( $name, $meta ) ) {
			continue;
		}
		$field = acf_get_field( $value );
		if ( $field ) {
			$map[ $name ] = array(
				'key'   => $value,
				'label' => isset( $field['label'] ) ? (string) $field['label'] : '',
				'type'  => isset( $field['type'] ) ? (string) $field['type'] : '',
			);
		}
	}
	ksort( $map, SORT_STRING );

	return $map;
}

/** taxonomy => terms, per post, in one query. */
function bbc_terms_by_post( array $ids, array $taxonomies ) {
	if ( ! $taxonomies ) {
		return array();
	}
	$terms = wp_get_object_terms(
		$ids,
		$taxonomies,
		array(
			'fields'                 => 'all_with_object_id',
			'orderby'                => 'term_id',
			'update_term_meta_cache' => false,
		)
	);
	$out = array();
	if ( is_wp_error( $terms ) ) {
		return $out;
	}
	foreach ( $terms as $term ) {
		$out[ (int) $term->object_id ][ $term->taxonomy ][] = array(
			'id'     => (int) $term->term_id,
			'slug'   => $term->slug,
			'name'   => $term->name,
			'parent' => (int) $term->parent,
		);
	}
	foreach ( $out as &$by_tax ) {
		ksort( $by_tax, SORT_STRING );
	}

	return $out;
}

/** Attachment ids by parent post, in one query. */
function bbc_attachments_by_parent( array $ids ) {
	$rows = get_posts(
		array(
			'post_type'        => 'attachment',
			'post_status'      => 'inherit',
			'post_parent__in'  => $ids,
			'posts_per_page'   => -1,
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		)
	);
	$out = array();
	foreach ( $rows as $row ) {
		$out[ (int) $row->post_parent ][] = (int) $row->ID;
	}

	return $out;
}

/** id, address, type and title of each attachment, sorted by id. */
function bbc_attachments( array $ids ) {
	$ids = array_unique( array_filter( array_map( 'intval', $ids ) ) );
	sort( $ids );
	$out = array();
	foreach ( $ids as $id ) {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			continue;
		}
		$out[] = array(
			'id'    => $id,
			'url'   => wp_get_attachment_url( $id ),
			'mime'  => $post->post_mime_type,
			'title' => $post->post_title,
		);
	}

	return $out;
}

/** Every PDF address in the content and in text meta, once, sorted. */
function bbc_pdf_links( $content, array $meta ) {
	$texts = array( (string) $content );
	array_walk_recursive(
		$meta,
		function ( $value ) use ( &$texts ) {
			if ( is_string( $value ) && false !== stripos( $value, '.pdf' ) ) {
				$texts[] = $value;
			}
		}
	);
	$links = array();
	foreach ( $texts as $text ) {
		if ( preg_match_all( '#(?:https?:)?//[^\s"\'<>()]+?\.pdf(?:\?[^\s"\'<>()]*)?(?=[\s"\'<>()]|$)#i', $text, $m ) ) {
			$links = array_merge( $links, $m[0] );
		}
	}
	$links = array_values( array_unique( $links ) );
	sort( $links, SORT_STRING );

	return $links;
}

/**
 * The WooCommerce view of a product: what its own screens show. Null when
 * WooCommerce is not active.
 */
function bbc_woo_view( $post_id ) {
	if ( ! function_exists( 'wc_get_product' ) ) {
		return null;
	}
	$product = wc_get_product( $post_id );
	if ( ! $product ) {
		return null;
	}

	$view = array(
		'type'           => $product->get_type(),
		'sku'            => $product->get_sku( 'edit' ),
		'regular_price'  => $product->get_regular_price( 'edit' ),
		'sale_price'     => $product->get_sale_price( 'edit' ),
		'price'          => $product->get_price( 'edit' ),
		'stock_status'   => $product->get_stock_status( 'edit' ),
		'manage_stock'   => $product->get_manage_stock( 'edit' ),
		'stock_quantity' => $product->get_stock_quantity( 'edit' ),
		'weight'         => $product->get_weight( 'edit' ),
		'dimensions'     => array(
			'length' => $product->get_length( 'edit' ),
			'width'  => $product->get_width( 'edit' ),
			'height' => $product->get_height( 'edit' ),
		),
		'image_id'       => (int) $product->get_image_id( 'edit' ),
		'gallery_ids'    => array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ),
		'attributes'     => bbc_woo_attributes( $product ),
		'variations'     => array(),
	);

	if ( $product->is_type( 'variable' ) ) {
		foreach ( array_slice( $product->get_children(), 0, 200 ) as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation ) {
				continue;
			}
			$view['variations'][] = array(
				'id'            => (int) $child_id,
				'sku'           => $variation->get_sku( 'edit' ),
				'status'        => $variation->get_status( 'edit' ),
				'regular_price' => $variation->get_regular_price( 'edit' ),
				'sale_price'    => $variation->get_sale_price( 'edit' ),
				'attributes'    => $variation->get_attributes( 'edit' ),
			);
		}
	}

	return $view;
}

/** Attribute => label, values (term names for global attributes), flags. */
function bbc_woo_attributes( $product ) {
	$out = array();
	foreach ( $product->get_attributes( 'edit' ) as $key => $attribute ) {
		if ( ! is_object( $attribute ) || ! method_exists( $attribute, 'get_name' ) ) {
			continue;
		}
		$is_tax = $attribute->is_taxonomy();
		$values = array();
		if ( $is_tax ) {
			foreach ( $attribute->get_terms() ? $attribute->get_terms() : array() as $term ) {
				$values[] = $term->name;
			}
		} else {
			$values = array_values( $attribute->get_options() );
		}
		$out[ $key ] = array(
			'label'     => wc_attribute_label( $attribute->get_name(), $product ),
			'taxonomy'  => $is_tax ? $attribute->get_name() : null,
			'values'    => $values,
			'visible'   => (bool) $attribute->get_visible(),
			'variation' => (bool) $attribute->get_variation(),
		);
	}
	ksort( $out, SORT_STRING );

	return $out;
}

/**
 * Keep the encoded fields under Brain Bank's 512 KB limit: long meta values,
 * then the content, are cut and listed under "truncated" so the defect report
 * can say so. Most products never reach this.
 */
function bbc_fit_fields( array $fields ) {
	if ( strlen( (string) bbc_json( $fields ) ) <= BBC_FIELDS_LIMIT ) {
		return $fields;
	}
	$truncated = array();
	foreach ( $fields['meta'] as $key => $value ) {
		$encoded = (string) bbc_json( $value );
		if ( strlen( $encoded ) > 20000 ) {
			$fields['meta'][ $key ] = array(
				'truncated' => true,
				'bytes'     => strlen( $encoded ),
				'start'     => mb_strcut( is_string( $value ) ? $value : $encoded, 0, 2000, 'UTF-8' ),
			);
			$truncated[] = 'meta.' . $key;
		}
	}
	$fields['truncated'] = $truncated;
	$size                = strlen( (string) bbc_json( $fields ) );
	if ( $size > BBC_FIELDS_LIMIT ) {
		$keep              = max( 0, strlen( $fields['content'] ) - ( $size - BBC_FIELDS_LIMIT ) - 20000 );
		$fields['content'] = mb_strcut( $fields['content'], 0, (int) ( $keep / 2 ), 'UTF-8' );
		$fields['truncated'][] = 'content';
	}

	return $fields;
}
