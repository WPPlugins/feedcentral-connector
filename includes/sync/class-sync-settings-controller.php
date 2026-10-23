<?php
/**
 * Content Sync wave — handles the sync-settings form submission: capability check, nonce check,
 * validation, save, and (§ the wave's own core requirement) actually RE-APPLYING the new interval
 * to WP-Cron via Sync_Scheduler::apply() — a saved-but-not-applied interval would be a silent no-op
 * that only takes effect on the next lucky activation, which is not good enough for a setting the
 * owner explicitly wants to control sync cadence with. Mirrors Publishing\Publishing_Settings_Controller's
 * shape (wp_verify_nonce() rather than check_admin_referer(), for the same testability reason).
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Settings_Controller {

	const NONCE_ACTION = 'news_central_connector_sync_settings';
	const NONCE_FIELD  = 'news_central_connector_sync_settings_nonce';

	/** @var Sync_Settings */
	private $settings;

	public function __construct( ?Sync_Settings $settings = null ) {
		$this->settings = $settings ?: new Sync_Settings();
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post().
	 * @return Sync_Settings_Save_Result
	 */
	public function handle_save( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return Sync_Settings_Save_Result::unauthorized();
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return Sync_Settings_Save_Result::invalid_nonce();
		}

		$interval = isset( $post_data['sync_interval'] ) && is_string( $post_data['sync_interval'] ) ? sanitize_text_field( $post_data['sync_interval'] ) : '';
		$max_new  = isset( $post_data['max_new_articles_per_run'] ) && is_scalar( $post_data['max_new_articles_per_run'] ) ? absint( $post_data['max_new_articles_per_run'] ) : Sync_Settings::DEFAULT_MAX_NEW_ARTICLES_PER_RUN;

		if ( ! $this->settings->set( $interval, $max_new ) ) {
			return Sync_Settings_Save_Result::invalid_interval();
		}

		// The core of this wave: actually re-apply the newly-saved interval to WP-Cron now, rather
		// than leaving the old schedule running until some future activation happens to reset it.
		Sync_Scheduler::apply( $this->settings );

		return Sync_Settings_Save_Result::saved();
	}
}
