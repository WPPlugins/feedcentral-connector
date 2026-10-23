<?php
/**
 * The single place where this plugin reads raw request superglobals.
 *
 * Every state-changing admin-post handler obtains its input through post(), which checks the
 * capability and the handler's own nonce BEFORE any posted value is touched, then returns an
 * unslashed, text-sanitized copy. Controllers therefore never see a raw $_POST, and a request
 * that fails either check reaches them as an empty array (which they report as an ordinary
 * unauthorized / invalid-nonce outcome, exactly as before).
 *
 * The query_*() readers serve read-only display and navigation parameters only (a notice slug,
 * a page number, a filter). Callers validate them against an allowlist or cast them; none of
 * them changes state.
 */

namespace NewsCentralConnector\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Request_Input {

	/**
	 * @param string $nonce_field  Name of the posted nonce field.
	 * @param string $nonce_action Nonce action the form was rendered with.
	 * @return array<string,mixed> Unslashed, sanitized POST data — or an empty array when the
	 *   current user lacks `manage_options` or the nonce is missing/invalid.
	 */
	public static function post( $nonce_field, $nonce_action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		$nonce = isset( $_POST[ $nonce_field ] ) && is_string( $_POST[ $nonce_field ] )
			? sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) )
			: '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			return array();
		}

		// Nonce verified above. map_deep() applies sanitize_text_field() to every scalar leaf.
		return map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by map_deep() on this line; nonce verified above.
	}

	/** The nonce string out of already-collected input, or '' (never an array/object). */
	public static function nonce( array $data, $field ) {
		return isset( $data[ $field ] ) && is_string( $data[ $field ] ) ? $data[ $field ] : '';
	}

	/** Read-only query-string text (display flag / nav / filter), sanitized; '' when absent. */
	public static function query_text( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display/navigation value; every caller validates it against an allowlist, and none changes state.
		if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
	}

	/** Read-only query-string positive integer (e.g. pagination); 0 when absent or invalid. */
	public static function query_int( $key ) {
		$value = self::query_text( $key );
		return '' === $value ? 0 : absint( $value );
	}

	/** Whether a read-only query-string key is present at all. */
	public static function query_has( $key ) {
		return '' !== self::query_text( $key );
	}
}
