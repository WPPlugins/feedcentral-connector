<?php
/**
 * The seam between the Central client and however the HTTP request actually
 * happens. The production implementation wraps WordPress's HTTP API
 * (wp_remote_*, never raw cURL — §9); tests inject a fake so the client's
 * mapping logic is provable without a network call or a WordPress stub for
 * every function wp_remote_get itself would need.
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface Http_Transport {

	/**
	 * @param string      $method
	 * @param string      $url
	 * @param string[]    $headers
	 * @param int         $timeout_seconds
	 * @param string|null $body W13 — a raw request body (e.g. JSON for PUT /subscriptions). Null for a verb with no body (every W12 call).
	 * @return Http_Response
	 * @throws Http_Transport_Exception On a network/timeout/DNS-level failure — never for a valid HTTP response, however unexpected its status.
	 */
	public function request( $method, $url, array $headers, $timeout_seconds, $body = null );
}
