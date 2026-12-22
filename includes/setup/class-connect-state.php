<?php
/**
 * Wave 2 — the WordPress-local half of the one-click connection's CSRF/replay protection: a
 * single in-flight, single-use, high-entropy state nonce generated BEFORE redirecting the browser
 * to the Portal, and verified when the browser comes back. The Portal itself never validates this
 * value (it only echoes it back unchanged) — verification is entirely this site's own
 * responsibility, exactly like any OAuth2 authorization-code client's own state check.
 *
 * One namespaced, autoload-disabled option — same shape as every other small plugin setting. Only
 * one in-flight attempt at a time is supported (starting a new attempt overwrites/invalidates any
 * previous one) — a deliberate simplification: a real admin only ever has one "Connect" click in
 * flight at a time in practice, and an abandoned prior attempt is already harmless (its code, if
 * one was ever issued, independently expires and is single-use on the Portal side regardless).
 */

namespace NewsCentralConnector\Setup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Connect_State {

	const OPTION_NAME = 'news_central_connector_oauth_state';

	/** Matches WordPressConnectionAuthorizationService::CodeLifetime on the Portal side — this is a defensive local bound, not the authoritative expiry (the Portal-issued code has its own, separately enforced). */
	const LIFETIME_SECONDS = 600;

	/** Same prefix as the Portal's own one-time codes, so the API's existing redeem route accepts the verifier unchanged. */
	const VERIFIER_PREFIX = 'sca_';

	/**
	 * Generates the state AND (FC-I-279) a one-time verifier. The verifier never leaves this server except inside the plugin's own HTTPS
	 * redeem request; only its SHA-256 (challenge()) is sent through the browser to the Portal, so nothing redeemable ever crosses a
	 * plain-http redirect.
	 *
	 * @return string The freshly-generated, freshly-stored state value.
	 */
	public function generate() {
		$state    = bin2hex( random_bytes( 16 ) ); // 128 bits — ample for a CSRF nonce.
		$verifier = self::VERIFIER_PREFIX . self::base64url( random_bytes( 32 ) ); // 256 bits, same shape as a Portal-issued code.
		update_option( self::OPTION_NAME, array( 'state' => $state, 'verifier' => $verifier, 'created_at' => time() ), false );
		return $state;
	}

	/** @return string base64url(SHA-256(verifier)) of the attempt in flight, or '' when none is stored. */
	public function challenge() {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || empty( $stored['verifier'] ) ) {
			return '';
		}
		return self::base64url( hash( 'sha256', $stored['verifier'], true ) );
	}

	/**
	 * Single-use regardless of outcome: the stored state is cleared here whether or not it
	 * matches, so a presented value can never be checked twice.
	 *
	 * @return bool
	 */
	public function verify_and_consume( $presented_state ) {
		return null !== $this->consume( $presented_state );
	}

	/**
	 * FC-I-279 — like verify_and_consume(), but returns the attempt's verifier ('' for an attempt stored by an older plugin version) when the
	 * state matches, or null when it does not. Always single-use.
	 *
	 * @return string|null
	 */
	public function consume( $presented_state ) {
		$stored = get_option( self::OPTION_NAME, null );
		delete_option( self::OPTION_NAME );

		if ( ! $this->is_live( $stored ) ) {
			return null;
		}

		if ( ! is_string( $presented_state ) || ! hash_equals( $stored['state'], $presented_state ) ) {
			return null;
		}

		return isset( $stored['verifier'] ) && is_string( $stored['verifier'] ) ? $stored['verifier'] : '';
	}

	/**
	 * FC-I-279 "Finish connecting" — the verifier of the unexpired attempt in flight, WITHOUT consuming it (the customer may press Finish
	 * before authorizing in the Portal). '' when there is none. Only ever handed to Portal_Connect_Client::redeem().
	 *
	 * @return string
	 */
	public function pending_verifier() {
		$stored = get_option( self::OPTION_NAME, null );
		return $this->is_live( $stored ) && ! empty( $stored['verifier'] ) && is_string( $stored['verifier'] ) ? $stored['verifier'] : '';
	}

	/** True while an unexpired one-click attempt that can be finished from WordPress is in flight. */
	public function has_pending_attempt() {
		return '' !== $this->pending_verifier();
	}

	/** Forgets the attempt in flight (after it was redeemed, or definitively failed). */
	public function clear() {
		delete_option( self::OPTION_NAME );
	}

	private function is_live( $stored ) {
		return is_array( $stored ) && ! empty( $stored['state'] ) && ! empty( $stored['created_at'] )
			&& ( time() - (int) $stored['created_at'] ) <= self::LIFETIME_SECONDS;
	}

	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encoding random bytes, not obfuscation.
	}
}
