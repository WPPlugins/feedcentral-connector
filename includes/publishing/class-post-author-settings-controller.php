<?php
/**
 * Onboarding wave — handles the Post-Author-settings form submission: capability check, nonce
 * check, eligibility validation, save. Mirrors Publishing_Settings_Controller exactly.
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Post_Author_Settings_Controller {

	const NONCE_ACTION = 'news_central_connector_post_author_settings';
	const NONCE_FIELD  = 'news_central_connector_post_author_settings_nonce';

	/** @var Post_Author_Settings */
	private $settings;

	public function __construct( ?Post_Author_Settings $settings = null ) {
		$this->settings = $settings ?: new Post_Author_Settings();
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post().
	 * @return Post_Author_Settings_Save_Result
	 */
	public function handle_save( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Post_Author_Settings_Save_Result::unauthorized();
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return Post_Author_Settings_Save_Result::invalid_nonce();
		}

		$user_id = isset( $post_data['post_author_id'] ) && is_scalar( $post_data['post_author_id'] ) ? absint( $post_data['post_author_id'] ) : 0;
		if ( ! $this->settings->set_user_id( $user_id ) ) {
			return Post_Author_Settings_Save_Result::invalid_user();
		}

		return Post_Author_Settings_Save_Result::saved();
	}
}
