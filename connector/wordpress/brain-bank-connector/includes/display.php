<?php
/**
 * The public facts on product pages: a "Technical details" tab (setting
 * display), and the [brain_bank_details] shortcode for page builders.
 * Everything is escaped; nothing shows for a product without facts.
 *
 * The block carries data-brain-bank-details. Brain Bank leaves it out when it
 * reads the site's own product pages, and the plugin does not show it to its
 * own page requests, so the site never becomes a source of its own copy of
 * Brain Bank's facts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'woocommerce_product_tabs', 'bbc_product_tab', 30 );
add_action( 'init', 'bbc_register_shortcode' );

function bbc_register_shortcode() {
	add_shortcode( 'brain_bank_details', 'bbc_details_shortcode' );
}

/** Whether this request is the plugin reading its own page (files.php, bbc_fetch_own). */
function bbc_is_own_fetch() {
	$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared.

	return 0 === strpos( $agent, 'BrainBankConnector/' );
}

/** The tab's title: the setting, else "Technical details". */
function bbc_details_title() {
	$title = trim( (string) bbc_setting( 'tab_title' ) );

	return (string) apply_filters( 'bbc_product_details_title', '' !== $title ? $title : __( 'Technical details', 'brain-bank-connector' ) );
}

/** Group headings, in the order the page shows them. Filter bbc_product_details_groups to rename them. */
function bbc_details_groups() {
	return (array) apply_filters(
		'bbc_product_details_groups',
		array(
			'spec'          => __( 'Specifications', 'brain-bank-connector' ),
			'application'   => __( 'Applications', 'brain-bank-connector' ),
			'compatibility' => __( 'Compatibility', 'brain-bank-connector' ),
			'limitation'    => __( 'Limits', 'brain-bank-connector' ),
			'other'         => __( 'Other details', 'brain-bank-connector' ),
		)
	);
}

function bbc_product_tab( $tabs ) {
	global $product;
	if ( 'tab' !== bbc_setting( 'display' ) || bbc_is_own_fetch() || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
		return $tabs;
	}
	if ( ! bbc_product_facts( $product->get_id() ) ) {
		return $tabs;
	}
	$tabs['brain_bank_details'] = array(
		'title'    => bbc_details_title(),
		'priority' => 25,
		'callback' => 'bbc_render_product_tab',
	);

	return $tabs;
}

function bbc_render_product_tab() {
	global $product;
	if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
		echo bbc_details_html( $product->get_id(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in bbc_details_html().
	}
}

/** [brain_bank_details] on a product page, or [brain_bank_details product="123"]; heading="no" leaves the title out. */
function bbc_details_shortcode( $atts ) {
	$atts = shortcode_atts(
		array(
			'product' => 0,
			'heading' => 'yes',
		),
		$atts,
		'brain_bank_details'
	);
	$id = absint( $atts['product'] );
	if ( ! $id ) {
		$id = (int) get_the_ID();
	}
	if ( ! $id || bbc_is_own_fetch() || 'publish' !== get_post_status( $id ) ) {
		return '';
	}

	return bbc_details_html( $id, 'no' !== $atts['heading'] );
}

/**
 * The block for a product: a table per group of facts. Empty when the
 * product has none.
 */
function bbc_details_html( $post_id, $heading = true ) {
	$facts = (array) apply_filters( 'bbc_product_details', bbc_product_facts( $post_id ), $post_id );
	if ( ! $facts ) {
		return '';
	}
	$groups = array();
	foreach ( $facts as $fact ) {
		if ( is_array( $fact ) && isset( $fact['kind'], $fact['attribute'], $fact['value'] ) ) {
			$groups[ $fact['kind'] ][] = $fact;
		}
	}
	$labels = bbc_details_groups();
	$out    = '<div class="bbc-details" data-brain-bank-details="1">';
	if ( $heading ) {
		$out .= '<h2>' . esc_html( bbc_details_title() ) . '</h2>';
	}
	foreach ( BBC_FACT_KINDS as $kind ) {
		if ( empty( $groups[ $kind ] ) ) {
			continue;
		}
		$label = isset( $labels[ $kind ] ) ? (string) $labels[ $kind ] : $kind;
		$out  .= '<h3>' . esc_html( $label ) . '</h3>';
		$out  .= '<table class="woocommerce-product-attributes shop_attributes bbc-details-table"><caption class="screen-reader-text">' . esc_html( $label ) . '</caption><tbody>';
		foreach ( $groups[ $kind ] as $fact ) {
			$value = (string) $fact['value'];
			if ( ! empty( $fact['unit'] ) ) {
				$value .= ' ' . $fact['unit'];
			}
			$out .= '<tr class="woocommerce-product-attributes-item"><th class="woocommerce-product-attributes-item__label" scope="row">' . esc_html( $fact['attribute'] )
				. '</th><td class="woocommerce-product-attributes-item__value">' . esc_html( $value ) . '</td></tr>';
		}
		$out .= '</tbody></table>';
	}

	return $out . '</div>';
}
