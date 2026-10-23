<?php
/**
 * Publishing Policy wave — handles the publishing-settings form submission: capability check,
 * nonce check, enum validation, save. Mirrors Media\Media_Settings_Controller exactly
 * (wp_verify_nonce() rather than check_admin_referer() so failure is a return value, not a
 * wp_die(), for testability).
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Publishing_Settings_Controller {

	const NONCE_ACTION = 'news_central_connector_publishing_settings';
	const NONCE_FIELD  = 'news_central_connector_publishing_settings_nonce';

	/** @var Publishing_Settings */
	private $settings;

	public function __construct( ?Publishing_Settings $settings = null ) {
		$this->settings = $settings ?: new Publishing_Settings();
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post().
	 * @return Publishing_Settings_Save_Result
	 */
	public function handle_save( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Publishing_Settings_Save_Result::unauthorized();
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return Publishing_Settings_Save_Result::invalid_nonce();
		}

		$mode = isset( $post_data['publishing_mode'] ) && is_string( $post_data['publishing_mode'] ) ? sanitize_text_field( $post_data['publishing_mode'] ) : '';
		if ( ! $this->settings->set_mode( $mode ) ) {
			return Publishing_Settings_Save_Result::invalid_mode();
		}

		return Publishing_Settings_Save_Result::saved();
	}
}
