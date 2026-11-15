<?php
/**
 * Which of a product's files the site sends after an export: its page
 * (published products only) and the PDFs it names on the site's own host.
 *
 * Plain PHP with no WordPress calls: it copies the site part of Brain Bank's
 * App\Catalog\Sources::candidates() rule, and Brain Bank's own tests load this
 * file to keep the two equal. Brain Bank refuses any address its own rule does
 * not name, so the two must agree.
 */

if ( ! defined( 'BBC_SITE_FILES_LOADED' ) ) {
	define( 'BBC_SITE_FILES_LOADED', true );

	/**
	 * The site files of one exported item, in the order Brain Bank lists them.
	 *
	 * @param array  $item      An item as sent in the export (status, url, fields).
	 * @param string $site_host Host of the site's home address.
	 * @return array[] Each: kind (page|datasheet), url.
	 */
	function bbc_site_files( array $item, $site_host ) {
		$fields = isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array();
		$found  = array();
		$add    = function ( $kind, $raw ) use ( &$found, $site_host ) {
			$url = bbc_clean_source_url( $raw );
			if ( null === $url || isset( $found[ $url ] ) ) {
				return;
			}
			// First kind wins, as on Brain Bank; outside addresses are fetched there, not sent.
			$found[ $url ] = bbc_same_host( bbc_url_host( $url ), (string) $site_host ) ? $kind : null;
		};

		if ( isset( $item['status'] ) && 'publish' === $item['status'] ) {
			$add( 'page', isset( $item['url'] ) && is_string( $item['url'] ) ? $item['url'] : null );
		}
		foreach ( isset( $fields['attachments'] ) ? (array) $fields['attachments'] : array() as $file ) {
			if ( is_array( $file ) && false !== strpos( strtolower( isset( $file['mime'] ) && is_scalar( $file['mime'] ) ? (string) $file['mime'] : '' ), 'pdf' ) ) {
				$add( 'datasheet', isset( $file['url'] ) && is_string( $file['url'] ) ? $file['url'] : null );
			}
		}
		foreach ( isset( $fields['pdf_links'] ) ? (array) $fields['pdf_links'] : array() as $link ) {
			$add( 'datasheet', is_string( $link ) ? $link : null );
		}
		foreach ( bbc_source_texts( $fields ) as $text ) {
			if ( ! preg_match_all( '#(?:https?:)?//[a-z0-9.-]+\.[a-z]{2,63}(?::\d+)?(?:/[^\s"\'<>()\\\\]*)?#i', $text, $m ) ) {
				continue;
			}
			foreach ( $m[0] as $link ) {
				$clean = bbc_clean_source_url( $link );
				if ( null === $clean || preg_match( '#\.(?:jpe?g|png|gif|webp|svg|ico|css|js|mp4|webm|zip)(?:\?|$)#i', $clean ) ) {
					continue;
				}
				if ( preg_match( '#\.pdf(?:\?|$)#i', $clean ) ) {
					$add( 'datasheet', $clean );
				}
			}
		}

		$files = array();
		foreach ( $found as $url => $kind ) {
			if ( null !== $kind ) {
				$files[] = array( 'kind' => $kind, 'url' => (string) $url );
			}
		}

		return $files;
	}

	/** Content, short description and the site's own text meta (not "_" keys) that hold an address. */
	function bbc_source_texts( array $fields ) {
		$texts = array(
			isset( $fields['content'] ) && is_scalar( $fields['content'] ) ? (string) $fields['content'] : '',
			isset( $fields['excerpt'] ) && is_scalar( $fields['excerpt'] ) ? (string) $fields['excerpt'] : '',
		);
		foreach ( isset( $fields['meta'] ) ? (array) $fields['meta'] : array() as $key => $value ) {
			if ( is_string( $value ) && 0 !== strpos( (string) $key, '_' ) && false !== strpos( $value, '//' ) ) {
				$texts[] = $value;
			}
		}

		return array_values(
			array_filter(
				$texts,
				function ( $text ) {
					return '' !== $text;
				}
			)
		);
	}

	/** Same cleaning as Brain Bank's Sources::cleanUrl(): entities decoded, no #fragment, http(s) only. */
	function bbc_clean_source_url( $url ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$url = rtrim( (string) preg_replace( '/#.*$/s', '', $url ), '.,;:!?\'"' );
		if ( strlen( $url ) > 1000 || ! preg_match( '#^https?://#i', $url ) || null === bbc_url_host( $url ) ) {
			return null;
		}

		return $url;
	}

	function bbc_url_host( $url ) {
		$host = parse_url( (string) $url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- plain PHP on purpose.

		return is_string( $host ) && '' !== $host ? strtolower( $host ) : null;
	}

	/** Hosts equal once "www." is dropped. */
	function bbc_same_host( $a, $b ) {
		if ( null === $a ) {
			return false;
		}
		$strip = function ( $host ) {
			return (string) preg_replace( '/^www\./', '', strtolower( (string) $host ) );
		};

		return $strip( $a ) === $strip( $b );
	}
}
