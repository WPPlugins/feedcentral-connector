<?php
/**
 * Wave 2 — the server-to-server half of the WordPress one-click connection flow: redeems the
 * short-lived, single-use authorization code the Portal handed back on the browser redirect for a
 * real, reusable Site credential. Talks to the SAME Consumer API host as Central_Client
 * (Settings::effective_base_url()) — this is a News.Api route, not a News.Portal one; the browser
 * half of this flow talks to the Portal, this half talks to the API, exactly mirroring how
 * Central_Client itself only ever talks to the API host, never the Portal.
 *
 * Deliberately its OWN small client, not a new Central_Client method: this call carries NO
 * credential at all (that is the entire point — this call is how one is obtained), whereas every
 * Central_Client method requires one via auth_headers(). Mixing the two would make it too easy to
 * accidentally attach a stale/wrong Authorization header to this one specific call.
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Portal_Connect_Client {

	const DEFAULT_TIMEOUT_SECONDS = 10;

	/** The canonical FeedCentral Portal's one-click connection entry point — see docs/project-memory's `portal.feedcentral.io` convention (the same canonical-instance approach Settings::DEFAULT_BASE_URL already uses for the API host). Not currently configurable — no self-hosted-Portal deployment story exists yet. */
	const PORTAL_CONNECT_URL = 'https://portal.feedcentral.io/dashboard/connect/wordpress';

	/** @var Http_Transport */
	private $transport;

	/** @var string */
	private $base_url;

	/** @var int */
	private $timeout_seconds;

	public function __construct( Http_Transport $transport, $base_url, $timeout_seconds = self::DEFAULT_TIMEOUT_SECONDS ) {
		$this->transport       = $transport;
		$this->base_url        = $base_url;
		$this->timeout_seconds = $timeout_seconds;
	}

	/**
	 * @param string $plaintext_code The "wpc_..." code from the Portal's redirect — never logged,
	 *   never stored beyond this single call.
	 */
	public function redeem( $plaintext_code ) {
		$url  = Central_Url::build_route( $this->base_url, '/connect/wordpress/redeem' );
		$body = wp_json_encode( array( 'code' => $plaintext_code ) );

		try {
			$response = $this->transport->request( 'POST', $url, array( 'Content-Type' => 'application/json' ), $this->timeout_seconds, $body );
		} catch ( Http_Transport_Exception $exception ) {
			return Portal_Connect_Result::unavailable();
		}

		$status = $response->status_code();

		if ( 200 === $status ) {
			$decoded = json_decode( $response->body(), true );
			if ( ! is_array( $decoded ) || empty( $decoded['credential'] ) || empty( $decoded['siteId'] ) ) {
				return Portal_Connect_Result::malformed_response();
			}
			return Portal_Connect_Result::redeemed( $decoded['credential'], $decoded['siteId'] );
		}

		if ( 404 === $status ) {
			return Portal_Connect_Result::not_found();
		}

		if ( 409 === $status ) {
			return Portal_Connect_Result::already_used();
		}

		if ( 410 === $status ) {
			return Portal_Connect_Result::expired();
		}

		return Portal_Connect_Result::unavailable();
	}
}
