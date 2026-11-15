<?php
/**
 * Connection settings.
 *
 * One option, bbc_settings, not autoloaded. The secret and the site password
 * are stored encrypted with a key derived from this site's AUTH salts, so a
 * database dump alone does not reveal them. A constant in wp-config.php wins
 * over the stored value (BRAIN_BANK_URL, BRAIN_BANK_CONNECTOR_ID,
 * BRAIN_BANK_SECRET, BRAIN_BANK_SITE_USER, BRAIN_BANK_SITE_PASSWORD).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BBC_OPTION = 'bbc_settings';

/** Map of setting => wp-config constant that overrides it. */
function bbc_setting_constants() {
	return array(
		'base_url'      => 'BRAIN_BANK_URL',
		'connector_id'  => 'BRAIN_BANK_CONNECTOR_ID',
		'secret'        => 'BRAIN_BANK_SECRET',
		'site_user'     => 'BRAIN_BANK_SITE_USER',
		'site_password' => 'BRAIN_BANK_SITE_PASSWORD',
	);
}

function bbc_settings_raw() {
	$stored = get_option( BBC_OPTION, array() );

	return wp_parse_args(
		is_array( $stored ) ? $stored : array(),
		array(
			'base_url'          => '',
			'connector_id'      => '',
			'secret_enc'        => '',
			'secret_last4'      => '',
			'site_user'         => '',
			'site_password_enc' => '',
			'family_taxonomy'   => '',
			'send_hidden'       => false,
			'display'           => 'tab',
			'tab_title'         => '',
			'last_ping'         => array(),
		)
	);
}

/** True when the value comes from wp-config.php and cannot be edited here. */
function bbc_setting_locked( $key ) {
	$constants = bbc_setting_constants();

	return isset( $constants[ $key ] ) && defined( $constants[ $key ] );
}

/**
 * One setting, decrypted. Returns '' when not set or no longer readable.
 *
 * @param string $key base_url, connector_id, secret, site_user, site_password, family_taxonomy, display, tab_title.
 */
function bbc_setting( $key ) {
	$constants = bbc_setting_constants();
	if ( isset( $constants[ $key ] ) && defined( $constants[ $key ] ) ) {
		return (string) constant( $constants[ $key ] );
	}
	$raw = bbc_settings_raw();
	if ( 'secret' === $key || 'site_password' === $key ) {
		return bbc_decrypt( $raw[ $key . '_enc' ] );
	}
	if ( 'family_taxonomy' === $key ) {
		return bbc_family_taxonomy();
	}

	return isset( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
}

/** The taxonomy whose terms are the families. */
function bbc_family_taxonomy() {
	$raw = bbc_settings_raw();
	$tax = $raw['family_taxonomy'];
	if ( '' === $tax ) {
		$tax = taxonomy_exists( 'product-subcategory' ) ? 'product-subcategory' : 'product_cat';
	}

	return (string) apply_filters( 'bbc_family_taxonomy', $tax );
}

function bbc_is_configured() {
	return '' !== bbc_setting( 'base_url' ) && '' !== bbc_setting( 'connector_id' ) && '' !== bbc_setting( 'secret' );
}

function bbc_save_settings( array $values ) {
	$raw = array_merge( bbc_settings_raw(), $values );
	update_option( BBC_OPTION, $raw, false );
}

function bbc_crypto_key() {
	return sodium_crypto_generichash( wp_salt( 'auth' ) . '|brain-bank-connector', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
}

function bbc_encrypt( $plain ) {
	if ( '' === $plain ) {
		return '';
	}
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

	return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, bbc_crypto_key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
}

/** '' when empty, or when the salts changed since it was saved. */
function bbc_decrypt( $stored ) {
	if ( '' === $stored ) {
		return '';
	}
	$data = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	if ( false === $data || strlen( $data ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
		return '';
	}
	$plain = sodium_crypto_secretbox_open(
		substr( $data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
		substr( $data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
		bbc_crypto_key()
	);

	return false === $plain ? '' : $plain;
}

/**
 * Check a Brain Bank address. HTTPS is required, except for localhost, so the
 * site password never travels in clear text.
 *
 * @return string|WP_Error The address without trailing slash.
 */
function bbc_clean_base_url( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	$url   = untrailingslashit( esc_url_raw( $url, array( 'https', 'http' ) ) );
	$parts = wp_parse_url( $url );
	if ( empty( $parts['host'] ) ) {
		return new WP_Error( 'bbc_url', __( 'The Brain Bank address is not a valid address.', 'brain-bank-connector' ) );
	}
	$local = in_array( $parts['host'], array( 'localhost', '127.0.0.1' ), true );
	if ( 'https' !== $parts['scheme'] && ! $local ) {
		return new WP_Error( 'bbc_url', __( 'The Brain Bank address must start with https://.', 'brain-bank-connector' ) );
	}
	if ( ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) ) {
		return new WP_Error( 'bbc_url', __( 'Enter the address without ? or #.', 'brain-bank-connector' ) );
	}

	return $url;
}
