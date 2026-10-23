<?php
/**
 * Validation/normalization for the News Central base URL. Security-sensitive
 * configuration (§10 of the W12 brief): the admin who sets it is a trusted
 * surface, but the client still enforces a safe baseline rather than
 * concatenating whatever was typed directly into outbound requests.
 *
 * Pure logic — no WordPress function calls — so it is unit-testable without
 * any WordPress stub.
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Central_Url {

	/** Exact-match local-development hostnames allowed to use plain HTTP. Nothing fuzzy/pattern-based. */
	const LOCAL_HOSTS = array( 'localhost', '127.0.0.1' );

	private function __construct() {
	}

	/**
	 * @param string $raw
	 * @return string|null The normalized (trailing-slash-stripped) URL, or null if invalid.
	 */
	public static function normalize( $raw ) {
		if ( ! is_string( $raw ) ) {
			return null;
		}

		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		// wp_parse_url() (WordPress.org guideline): same result as parse_url() but consistent
		// across PHP versions. The plugin only runs inside WordPress, so it is always available.
		$parts = wp_parse_url( $raw );
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );

		if ( 'https' !== $scheme ) {
			if ( ! ( 'http' === $scheme && in_array( $host, self::LOCAL_HOSTS, true ) ) ) {
				return null;
			}
		}

		// A credential embedded in the URL itself (https://user:pass@host/) is never accepted —
		// the credential belongs only in the dedicated, redacted credential setting.
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		// A query string on a base URL almost always signals a pasted, wrong value (a full API
		// call URL, a tracking link) rather than a genuine Central root — reject rather than
		// silently drop it.
		if ( isset( $parts['query'] ) ) {
			return null;
		}

		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';

		return $scheme . '://' . $host . $port . $path;
	}

	public static function is_valid( $raw ) {
		return null !== self::normalize( $raw );
	}

	public static function build_route( $normalized_base_url, $route ) {
		return $normalized_base_url . '/' . ltrim( $route, '/' );
	}
}
