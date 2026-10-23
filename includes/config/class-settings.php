<?php
/**
 * Non-secret plugin configuration. The credential itself lives in
 * Credential_Store, never here — kept as two classes specifically so a
 * future audit of "where can the secret possibly be read from" has one
 * file to check, not this one too.
 */

namespace NewsCentralConnector\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	const OPTION_BASE_URL             = 'news_central_connector_base_url';
	const OPTION_LAST_CONNECTION_TEST = 'news_central_connector_last_connection_test';
	const OPTION_LAST_TRIAL_REGISTRATION = 'news_central_connector_last_trial_registration';

	/**
	 * The canonical, built-in production FeedCentral API endpoint — used whenever no custom
	 * override is configured (see effective_base_url()). Kept already in Central_Url::normalize()'s
	 * exact output shape (no trailing slash) — proven by a dedicated unit test rather than
	 * re-normalized at runtime, so this class stays free of any dependency on the Api namespace
	 * (Admin already composes Config + Api; Config never depends on Api).
	 */
	const DEFAULT_BASE_URL = 'https://api.feedcentral.io';

	/**
	 * @return string The raw, explicitly-configured custom override, or empty string if the
	 *   admin never set one (i.e. still using the canonical default — see effective_base_url()).
	 *   Used by the Settings form to distinguish "nothing customized" from "customized to X" —
	 *   never use this to decide whether FeedCentral is reachable; use effective_base_url().
	 */
	public function base_url() {
		$value = get_option( self::OPTION_BASE_URL, '' );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * @return string The Base URL actually used for outbound requests: the configured custom
	 *   override, or DEFAULT_BASE_URL if none was ever configured. Every Central_Client
	 *   construction site and every "is FeedCentral connected/configured" check should read this,
	 *   not base_url() — a customer who only ever pastes a credential is fully configured.
	 */
	public function effective_base_url() {
		$raw = $this->base_url();
		return '' === $raw ? self::DEFAULT_BASE_URL : $raw;
	}

	/** @param string $normalized_url Already validated/normalized by Central_Url — this class does not re-validate. */
	public function set_base_url( $normalized_url ) {
		// autoload=false: this plugin has no front-end behaviour in W12 that would need it on
		// every page load — only admin screens read it.
		update_option( self::OPTION_BASE_URL, (string) $normalized_url, false );
	}

	/**
	 * @return array{outcome:string,message:string,timestamp:int}|null
	 */
	public function last_connection_test() {
		$value = get_option( self::OPTION_LAST_CONNECTION_TEST, null );
		if ( ! is_array( $value ) || ! isset( $value['outcome'], $value['message'], $value['timestamp'] ) ) {
			return null;
		}
		return $value;
	}

	/**
	 * Persists ONLY the safe fields — never a raw response body, header, or
	 * stack trace (§20/§21). Callers are trusted to have already redacted;
	 * this method exists to make the shape explicit, not to sanitize.
	 */
	public function record_connection_test( $outcome, $message, $timestamp ) {
		update_option(
			self::OPTION_LAST_CONNECTION_TEST,
			array(
				'outcome'   => (string) $outcome,
				'message'   => (string) $message,
				'timestamp' => (int) $timestamp,
			),
			false
		);
	}

	/**
	 * Site Identity Hardening wave — the SPECIFIC Trial-eligibility outcome
	 * (started/alreadyUsed/siteAlreadyClaimed/notConfigured/identityUnavailable) from the most
	 * recent POST /api/v1/trial registration call, so the Trial page can explain WHY a Trial
	 * didn't start (e.g. "this installation already used its Trial under a different account")
	 * rather than only ever showing "not currently in a Trial" with no context.
	 *
	 * @return array{outcome:string,timestamp:int}|null
	 */
	public function last_trial_registration() {
		$value = get_option( self::OPTION_LAST_TRIAL_REGISTRATION, null );
		if ( ! is_array( $value ) || ! isset( $value['outcome'], $value['timestamp'] ) ) {
			return null;
		}
		return $value;
	}

	public function record_trial_registration( $outcome, $timestamp ) {
		update_option(
			self::OPTION_LAST_TRIAL_REGISTRATION,
			array(
				'outcome'   => (string) $outcome,
				'timestamp' => (int) $timestamp,
			),
			false
		);
	}
}
