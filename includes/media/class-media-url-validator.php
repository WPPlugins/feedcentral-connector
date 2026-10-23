<?php
/**
 * W15 §9/§10 — the FIRST, cheap layer of remote-image SSRF defense. Pure PHP, zero WordPress
 * function calls (same discipline as Central_Url) — catches the obvious, no-DNS-cost cases
 * (scheme, embedded credentials, literal loopback/private/link-local IPs, the literal string
 * "localhost") before any network call is even attempted.
 *
 * This is NOT the only layer, and deliberately does not try to be a homegrown DNS-security
 * system: a hostname that only RESOLVES to a private address at connection time (DNS rebinding)
 * cannot be caught by static string inspection alone. The second, real layer is
 * Media_Downloader's use of wp_safe_remote_get() — WordPress core's own `reject_unsafe_urls`
 * mechanism, which resolves the hostname and validates the actual connection target (and
 * re-validates each redirect hop) — reused deliberately rather than reimplemented (§10: "if
 * WordPress's safe request functions already enforce part of this, reuse them").
 *
 * A hostname that merely LOOKS like localhost (e.g. "localhost.attacker.example") receives NO
 * special-case exemption here — only an EXACT match to a known-unsafe literal is rejected;
 * everything else is treated as an ordinary hostname and deferred to the real, DNS-aware check.
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Url_Validator {

	private function __construct() {
	}

	public static function is_safe( $raw ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return false;
		}

		$parts = wp_parse_url( trim( $raw ) );
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return false;
		}

		// An embedded credential (https://user:pass@host/) has no legitimate use for a public
		// image reference and is a classic request-smuggling/credential-leak vector.
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		$host = strtolower( $parts['host'] );
		if ( '' === $host ) {
			return false;
		}

		return ! self::is_unsafe_literal_host( $host );
	}

	private static function is_unsafe_literal_host( $host ) {
		if ( 'localhost' === $host ) {
			return true;
		}

		// parse_url() returns an IPv6 literal host wrapped in brackets, e.g. "[::1]".
		$bare_host = trim( $host, '[]' );

		if ( false === filter_var( $bare_host, FILTER_VALIDATE_IP ) ) {
			// Not an IP literal at all — an ordinary hostname, deliberately not pattern-matched
			// or DNS-resolved here (see class doc comment).
			return false;
		}

		// A real IP address: reject loopback/private/reserved/link-local ranges (covers both
		// IPv4 RFC1918 + 127.0.0.0/8 + 169.254.0.0/16 and IPv6 ::1/fc00::/7/fe80::/10 — PHP's
		// own filter flags implement this, not a hand-maintained CIDR list).
		return false === filter_var(
			$bare_host,
			FILTER_VALIDATE_IP,
			FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
		);
	}
}
