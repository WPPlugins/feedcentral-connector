<?php
/**
 * A minimal, redacting diagnostics logger (§21). Not a logging platform —
 * a single function every future wave can call instead of inventing its
 * own error_log() call, so redaction stays centralized in one place.
 *
 * Writes only when WP_DEBUG_LOG is enabled, via PHP's error_log(), which
 * WordPress itself already routes to the configured debug log — no new
 * log destination, no verbose-by-default behaviour.
 */

namespace NewsCentralConnector\Diagnostics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Logger {

	/** Values that must never reach the log, matched case-insensitively as substrings of the context key. */
	const REDACTED_KEY_PATTERNS = array( 'credential', 'authorization', 'secret', 'password', 'token', 'apikey', 'api_key', 'connection_code', 'authorization_code', 'auth_code', 'oauth_state', 'callback_url' );

	/**
	 * @param string               $message A fixed, static message — never string-built from a raw response body.
	 * @param array<string,mixed>  $context Structured context; any key matching a redacted pattern is replaced with "[redacted]" regardless of its value.
	 */
	public static function warning( $message, array $context = array() ) {
		self::write( 'WARNING', $message, $context );
	}

	public static function error( $message, array $context = array() ) {
		self::write( 'ERROR', $message, $context );
	}

	private static function write( $level, $message, array $context ) {
		if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the plugin's one deliberate, redacted, debug-log-gated log call.
		error_log( self::render( $level, $message, $context ) );
	}

	/**
	 * The exact line that would be logged (no WP_DEBUG_LOG gate, no I/O) - public so the redaction is unit-testable. Defence in depth on top of
	 * key-name redaction: any secret-SHAPED value (a one-time connection code "sca_..." or a credential "nws_...") is scrubbed from the message and
	 * from every string value, whatever key it arrives under.
	 *
	 * @param string              $level
	 * @param string              $message
	 * @param array<string,mixed> $context
	 * @return string
	 */
	public static function render( $level, $message, array $context = array() ) {
		$safe_context = self::redact( $context );
		$line          = sprintf( '[feedcentral-connector] %s: %s', $level, self::scrub( (string) $message ) );
		if ( ! empty( $safe_context ) ) {
			$line .= ' ' . wp_json_encode( $safe_context );
		}

		return $line;
	}

	private static function redact( array $context ) {
		$safe = array();
		foreach ( $context as $key => $value ) {
			$safe[ $key ] = self::is_sensitive_key( $key ) ? '[redacted]' : self::scrub_value( $value );
		}
		return $safe;
	}

	/** @param mixed $value */
	private static function scrub_value( $value ) {
		if ( is_string( $value ) ) {
			return self::scrub( $value );
		}
		if ( is_array( $value ) ) {
			return self::redact( $value );
		}
		return $value;
	}

	private static function scrub( $text ) {
		return (string) preg_replace( '/\b(?:sca|nws)_[A-Za-z0-9_\-]{16,}/', '[redacted]', $text );
	}

	private static function is_sensitive_key( $key ) {
		$lower = strtolower( (string) $key );
		foreach ( self::REDACTED_KEY_PATTERNS as $pattern ) {
			if ( false !== strpos( $lower, $pattern ) ) {
				return true;
			}
		}
		return false;
	}
}
