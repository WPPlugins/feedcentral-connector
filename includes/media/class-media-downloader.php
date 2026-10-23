<?php
/**
 * W15 §9/§10/§12/§31 — the ONLY class that fetches remote image bytes. Deliberately does NOT
 * use WordPress's convenience sideload helpers (`download_url()`/`media_sideload_image()`) —
 * those call `wp_remote_get()` internally, which does NOT set `reject_unsafe_urls`, so
 * WordPress's own SSRF protection would not apply. Instead this uses `wp_safe_remote_get()`
 * directly — WordPress core's real "safe" HTTP wrapper, which DOES set `reject_unsafe_urls` and
 * validates each redirect hop through the same mechanism (`wp_http_validate_url()`), covering
 * exactly the DNS-resolution-dependent cases Media_Url_Validator's pure-string check cannot
 * (§10: "if WordPress's safe request functions already enforce part of this, reuse them").
 *
 * Centralizes the operational defaults (§42) other than trusting scattered magic values:
 * timeout, redirect cap, and byte-size ceiling. Conservative, explicitly not locked product/
 * commercial numbers.
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Downloader {

	const DEFAULT_TIMEOUT_SECONDS = 15;
	const DEFAULT_REDIRECTION     = 3;
	/** 5 MiB — conservative default for a news article image. */
	const DEFAULT_MAX_BYTES = 5 * 1024 * 1024;

	/** @var int */
	private $timeout_seconds;

	/** @var int */
	private $redirection;

	/** @var int */
	private $max_bytes;

	public function __construct(
		$timeout_seconds = self::DEFAULT_TIMEOUT_SECONDS,
		$redirection = self::DEFAULT_REDIRECTION,
		$max_bytes = self::DEFAULT_MAX_BYTES
	) {
		$this->timeout_seconds = (int) $timeout_seconds;
		$this->redirection     = (int) $redirection;
		$this->max_bytes       = (int) $max_bytes;
	}

	/**
	 * @param string $url Already presumed to have passed Media_Url_Validator::is_safe() — this
	 *   method re-checks anyway (defense in depth: never trust a caller's prior check alone for
	 *   the one call site that actually reaches the network).
	 * @return array{ok:bool,reason:string|null,body:string|null}
	 */
	public function download( $url ) {
		if ( ! Media_Url_Validator::is_safe( $url ) ) {
			return $this->failure( 'unsafe_url' );
		}

		// P2 fix — limit_response_size (available on wp_safe_remote_get()/WP_Http since WP 4.4)
		// caps the actual bytes read DURING the transport read itself, never allocating an
		// untrusted oversized response into memory before the size check below can reject it. Set
		// to max_bytes+1, never max_bytes exactly: a legitimate image at or under the real cap is
		// read in full either way and behaves identically to before (the length check below still
		// runs); anything genuinely larger is truncated by WP_Http at (at most) max_bytes+1 bytes
		// — still comfortably more than max_bytes, so the SAME strlen() check below still
		// correctly classifies it 'oversize' and rejects it, but the plugin process never actually
		// buffers more than max_bytes+1 bytes of an oversized/malicious response, regardless of how
		// large the real remote payload is.
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => $this->timeout_seconds,
				'redirection'         => $this->redirection,
				'limit_response_size' => $this->max_bytes + 1,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->failure( 'download_failed' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return $this->failure( 'unexpected_status' );
		}

		// Content-Length is an early, cheap rejection when present — never trusted alone
		// (a server can lie or omit it), so the actual body length is re-checked below too.
		$content_length = wp_remote_retrieve_header( $response, 'content-length' );
		if ( '' !== (string) $content_length && (int) $content_length > $this->max_bytes ) {
			return $this->failure( 'oversize' );
		}

		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return $this->failure( 'empty_body' );
		}
		if ( strlen( $body ) > $this->max_bytes ) {
			return $this->failure( 'oversize' );
		}

		return array( 'ok' => true, 'reason' => null, 'body' => $body );
	}

	private function failure( $reason ) {
		return array( 'ok' => false, 'reason' => $reason, 'body' => null );
	}
}
