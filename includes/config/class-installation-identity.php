<?php
/**
 * Site Identity Hardening wave — a non-secret, locally-generated identifier for THIS WordPress
 * installation, stored in wp_options. This is a SECONDARY signal only (per the LOCKED product
 * rule): it is never itself the authoritative Trial-claim identity, never derived from the
 * Connector credential or from any Customer/Site id, and never grants authorization by itself —
 * a user can clone a WordPress database, restore a backup, or reinstall the plugin, all of which
 * can carry this same value along with them. The SERVER-side canonical installation identity
 * (home_url()-derived, normalized by SiteIdentityNormalizer) remains the sole authoritative
 * anti-abuse key; this value exists only to give Central something extra to correlate/audit with
 * in the future, transmitted alongside the real installation URL in
 * Central_Client::register_installation().
 */

namespace NewsCentralConnector\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Installation_Identity {

	const OPTION_NAME = 'news_central_connector_installation_id';

	/**
	 * Generated exactly once, the first time this is called with no existing value — stable
	 * across every later call (ordinary requests, deactivate/reactivate, credential changes,
	 * reconnect, Setup Wizard resume) because it is never regenerated once an option row exists.
	 *
	 * @return string A UUID-shaped string. Never secret — safe to log, safe to transmit, safe to
	 *   show in the admin UI if ever useful for support/debugging.
	 */
	public function get() {
		$existing = get_option( self::OPTION_NAME, '' );
		if ( is_string( $existing ) && '' !== $existing ) {
			return $existing;
		}

		$generated = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : self::fallback_uuid();
		update_option( self::OPTION_NAME, $generated, false );
		return $generated;
	}

	/**
	 * wp_generate_uuid4() has existed since WordPress 4.7 and this plugin's own readme declares
	 * "Requires at least: 6.0", so this path is realistically unreachable in production — kept
	 * only as a defensive fallback (e.g. a stripped-down test bootstrap that stubs less of
	 * WordPress core than a real install would), never as the primary code path.
	 */
	private static function fallback_uuid() {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );
		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 12, 4 ),
			substr( $hex, 16, 4 ),
			substr( $hex, 20, 12 )
		);
	}
}
