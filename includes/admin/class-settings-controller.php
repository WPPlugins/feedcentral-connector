<?php
/**
 * Handles the settings form submission: capability check, nonce check,
 * sanitization, validation, save. Deliberately not the full WordPress
 * Settings API — a hand-rolled controller with the same protections
 * (§12 explicitly allows "an equally appropriate native mechanism") is
 * far easier to unit-test in isolation than the Settings API's global
 * registry, and every protection it requires (capability, nonce,
 * sanitize, validate, escape) is still present.
 *
 * Uses wp_verify_nonce() rather than check_admin_referer() on purpose:
 * the built-in helper wp_die()s on failure, which is correct for a real
 * request but untestable as a pure return value — this class returns a
 * Save_Result instead, so both production code and tests can inspect the
 * outcome without a fatal in the middle of a test run.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Api\Central_Url;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings_Controller {

	const NONCE_ACTION = 'news_central_connector_settings';
	const NONCE_FIELD  = 'news_central_connector_settings_nonce';

	/** @var Settings */
	private $settings;

	/** @var Credential_Store */
	private $credential_store;

	public function __construct( Settings $settings, Credential_Store $credential_store ) {
		$this->settings         = $settings;
		$this->credential_store = $credential_store;
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post().
	 * @return Settings_Save_Result
	 */
	public function handle_save( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Settings_Save_Result::unauthorized();
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return Settings_Save_Result::invalid_nonce();
		}

		$raw_url = isset( $post_data['base_url'] ) && is_string( $post_data['base_url'] ) ? sanitize_text_field( $post_data['base_url'] ) : '';
		if ( '' === $raw_url ) {
			// A blank Base URL means "use the canonical FeedCentral endpoint" (Settings::
			// DEFAULT_BASE_URL), never an error — this is what makes the credential-only setup
			// flow (paste credential, Save, done) actually work now that the field lives inside
			// the collapsed "Advanced" disclosure. Clears any previously-configured custom
			// override, same as leaving the field empty in the form always has meant "nothing
			// customized" for base_url()'s own raw/underlying contract.
			$this->settings->set_base_url( '' );
		} else {
			$normalized_url = Central_Url::normalize( $raw_url );
			if ( null === $normalized_url ) {
				return Settings_Save_Result::invalid_url();
			}
			$this->settings->set_base_url( $normalized_url );
		}

		// §28: a blank submitted credential field must NOT unintentionally erase a configured
		// secret. Only a field present AND non-blank changes it; clearing requires the explicit
		// "remove credential" action, handled separately (see handle_remove_credential()).
		if ( isset( $post_data['credential'] ) && is_string( $post_data['credential'] ) ) {
			$raw_credential = sanitize_text_field( $post_data['credential'] );
			if ( '' !== $raw_credential ) {
				if ( $this->credential_store->is_externally_managed() ) {
					return Settings_Save_Result::credential_externally_managed();
				}
				$this->credential_store->set( $raw_credential );
			}
		}

		return Settings_Save_Result::saved();
	}

	/**
	 * The explicit, separate "remove credential" action (§28) — never triggered by merely
	 * submitting a blank field.
	 */
	public function handle_remove_credential( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Settings_Save_Result::unauthorized();
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return Settings_Save_Result::invalid_nonce();
		}

		if ( $this->credential_store->is_externally_managed() ) {
			return Settings_Save_Result::credential_externally_managed();
		}

		$this->credential_store->set( '' );
		return Settings_Save_Result::saved();
	}
}
