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

	/** @return string The freshly-generated, freshly-stored state value. */
	public function generate() {
		$state = bin2hex( random_bytes( 16 ) ); // 128 bits — ample for a CSRF nonce.
		update_option( self::OPTION_NAME, array( 'state' => $state, 'created_at' => time() ), false );
		return $state;
	}

	/**
	 * Single-use regardless of outcome: the stored state is cleared here whether or not it
	 * matches, so a presented value can never be checked twice.
	 *
	 * @return bool
	 */
	public function verify_and_consume( $presented_state ) {
		$stored = get_option( self::OPTION_NAME, null );
		delete_option( self::OPTION_NAME );

		if ( ! is_array( $stored ) || empty( $stored['state'] ) || empty( $stored['created_at'] ) ) {
			return false;
		}

		if ( ( time() - (int) $stored['created_at'] ) > self::LIFETIME_SECONDS ) {
			return false;
		}

		return is_string( $presented_state ) && hash_equals( $stored['state'], $presented_state );
	}
}
