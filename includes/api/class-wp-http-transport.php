<?php
/**
 * The real transport, used outside tests: WordPress's HTTP API
 * (wp_remote_request), never raw cURL (§9) — this is the only place in the
 * plugin that touches it, so a future audit has exactly one call site to
 * check for redirect/timeout/TLS/SSRF behaviour.
 *
 * SSRF defense: `reject_unsafe_urls => true` is the actual WordPress-core
 * mechanism behind wp_safe_remote_get()/post()/head() — it makes WP_Http
 * apply wp_http_validate_url()'s private/reserved/loopback-address
 * rejection (via the `http_request_host_is_external` filter) to this
 * request. The flag is applied directly here, rather than switching to
 * one of those three verb-specific wrapper functions, because this
 * transport is verb-agnostic (a future Central operation could be a
 * POST) and no generic "safe, any verb" wrapper exists in WordPress
 * core — the flag is the one part of "safe" that is actually verb-
 * independent, so setting it directly gives every method the same
 * protection those wrappers give GET/POST/HEAD specifically.
 *
 * The flag is applied ONLY when the target host is not one of
 * Central_Url::LOCAL_HOSTS — WordPress's own private-address rejection
 * would otherwise block the plugin's OWN intentionally-supported
 * localhost/127.0.0.1 local-development allowance (Central_Url already
 * decided that host is acceptable; this transport does not re-litigate
 * that decision).
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Wp_Http_Transport implements Http_Transport {

	/**
	 * A small, explicit cap — not "follow forever." A base URL that redirects
	 * more than this is treated as misconfigured, not silently chased.
	 */
	const MAX_REDIRECTS = 2;

	public function request( $method, $url, array $headers, $timeout_seconds, $body = null ) {
		$host              = self::host_of( $url );
		$reject_unsafe_urls = ! in_array( $host, Central_Url::LOCAL_HOSTS, true );

		$args = array(
			'method'             => $method,
			'headers'            => $headers,
			'timeout'            => (int) $timeout_seconds,
			'redirection'        => self::MAX_REDIRECTS,
			'sslverify'          => true,
			'reject_unsafe_urls' => $reject_unsafe_urls,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			// WP_Error messages are library-generated (timeout/DNS/refused text), never a
			// leaked response body or header — safe to surface as-is. esc_html() here is
			// defense-in-depth for a static analyzer that cannot know that provenance, not a
			// sign the raw value was ever unsafe.
			throw new Http_Transport_Exception( esc_html( $response->get_error_message() ) );
		}

		$status  = wp_remote_retrieve_response_code( $response );
		$body    = wp_remote_retrieve_body( $response );
		$headers_out = array();
		if ( isset( $response['headers'] ) && is_object( $response['headers'] ) && method_exists( $response['headers'], 'getAll' ) ) {
			$headers_out = $response['headers']->getAll();
		} elseif ( isset( $response['headers'] ) && is_array( $response['headers'] ) ) {
			$headers_out = $response['headers'];
		}

		return new Http_Response( $status, $body, $headers_out );
	}

	private static function host_of( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}
}
