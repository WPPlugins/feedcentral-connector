<?php
/**
 * Onboarding wave — the thin orchestration layer behind the FeedCentral Setup wizard. Deliberately
 * NEVER reimplements a single existing save behavior: every wizard step delegates to the exact
 * same controller the corresponding Advanced/manual page already uses (Settings_Controller,
 * Subscription_Controller, Sync_Settings_Controller, Publishing_Settings_Controller,
 * Post_Author_Settings_Controller, Media_Settings_Controller, Sync_Now_Controller), and only
 * additionally marks the matching Setup_State step complete on success. This is what makes "visit
 * Setup" and "visit the Advanced page directly" produce byte-identical saved state — there is
 * exactly one save path per concern, never two.
 *
 * A multi-controller step (Publishing/Schedule combines Sync_Settings + Publishing_Settings +
 * Post_Author_Settings into one wizard screen) works because each existing controller reads ONLY
 * its own nonce field and its own named form fields from the shared $post_data array — rendering
 * all three forms' fields (including each one's own wp_nonce_field()) inside ONE <form> is
 * sufficient; no existing controller needed to change.
 */

namespace NewsCentralConnector\Setup;

use NewsCentralConnector\Admin\Settings_Controller;
use NewsCentralConnector\Admin\Subscription_Controller;
use NewsCentralConnector\Admin\Sync_Now_Controller;
use NewsCentralConnector\Media\Media_Settings_Controller;
use NewsCentralConnector\Publishing\Post_Author_Settings_Controller;
use NewsCentralConnector\Publishing\Publishing_Settings_Controller;
use NewsCentralConnector\Sync\Sync_Cursor_Store;
use NewsCentralConnector\Sync\Sync_Settings_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Setup_Controller {

	/** @var Settings_Controller */
	private $settings_controller;

	/** @var Subscription_Controller */
	private $subscription_controller;

	/** @var Sync_Settings_Controller */
	private $sync_settings_controller;

	/** @var Publishing_Settings_Controller */
	private $publishing_settings_controller;

	/** @var Post_Author_Settings_Controller */
	private $post_author_settings_controller;

	/** @var Media_Settings_Controller */
	private $media_settings_controller;

	/** @var Sync_Now_Controller */
	private $sync_now_controller;

	/** @var Setup_State */
	private $setup_state;

	public function __construct(
		Settings_Controller $settings_controller,
		Subscription_Controller $subscription_controller,
		Sync_Settings_Controller $sync_settings_controller,
		Publishing_Settings_Controller $publishing_settings_controller,
		Post_Author_Settings_Controller $post_author_settings_controller,
		Media_Settings_Controller $media_settings_controller,
		Sync_Now_Controller $sync_now_controller,
		?Setup_State $setup_state = null
	) {
		$this->settings_controller             = $settings_controller;
		$this->subscription_controller         = $subscription_controller;
		$this->sync_settings_controller        = $sync_settings_controller;
		$this->publishing_settings_controller  = $publishing_settings_controller;
		$this->post_author_settings_controller = $post_author_settings_controller;
		$this->media_settings_controller       = $media_settings_controller;
		$this->sync_now_controller             = $sync_now_controller;
		$this->setup_state                     = $setup_state ?: new Setup_State();
	}

	/** Connect step (Advanced/manual credential entry — the only path until Wave 2's one-click connection exists). */
	public function handle_connect( array $post_data ) {
		$result = $this->settings_controller->handle_save( $post_data );
		if ( $result->is_success() ) {
			$this->setup_state->mark_complete( Setup_State::STEP_CONNECT );
		}
		return $result;
	}

	/**
	 * Choose News — subscribes only (submits category_keys[] with no wp_categories; an empty
	 * mapping for a key is already a valid, legitimate persisted state per
	 * Subscription_Controller's own doc comment). Sequenced as its own wizard step so an admin
	 * picks WHAT they want before deciding HOW it maps to WordPress categories.
	 */
	public function handle_choose_news( array $post_data ) {
		$result = $this->subscription_controller->handle_save( $post_data );
		if ( $result->is_success() ) {
			$this->setup_state->mark_complete( Setup_State::STEP_CHOOSE_NEWS );
		}
		return $result;
	}

	/**
	 * Map Categories — the SAME underlying Subscription_Controller::handle_save() call
	 * (full-replace by design), now carrying both the already-chosen category_keys[] (so
	 * resubmitting here never accidentally unsubscribes anything) and this step's own
	 * wp_categories[] mapping selections.
	 */
	public function handle_map_categories( array $post_data ) {
		$result = $this->subscription_controller->handle_save( $post_data );
		if ( $result->is_success() ) {
			$this->setup_state->mark_complete( Setup_State::STEP_MAP_CATEGORIES );
		}
		return $result;
	}

	/**
	 * Publishing / Schedule — combines three independently-existing settings into one wizard
	 * screen. All three must succeed for the step to be marked complete; a partial failure leaves
	 * the step incomplete (so the wizard correctly asks the admin to revisit it) even though
	 * whichever of the three DID save is genuinely saved (no rollback — each is its own real,
	 * independent option, exactly as it already is on the Advanced pages).
	 *
	 * @return array{sync:Sync_Settings_Save_Result,publishing:Publishing_Settings_Save_Result,author:Post_Author_Settings_Save_Result}
	 */
	public function handle_publishing( array $post_data ) {
		$sync_result   = $this->sync_settings_controller->handle_save( $post_data );
		$pub_result    = $this->publishing_settings_controller->handle_save( $post_data );
		$author_result = $this->post_author_settings_controller->handle_save( $post_data );

		if ( $sync_result->is_success() && $pub_result->is_success() && $author_result->is_success() ) {
			$this->setup_state->mark_complete( Setup_State::STEP_PUBLISHING );
		}

		return array( 'sync' => $sync_result, 'publishing' => $pub_result, 'author' => $author_result );
	}

	/** AI & Media — Media mode only (AI itself is read-only status, nothing to save — see class-setup-page.php). */
	public function handle_media( array $post_data ) {
		$result = $this->media_settings_controller->handle_save( $post_data );
		if ( $result->is_success() ) {
			$this->setup_state->mark_complete( Setup_State::STEP_AI_MEDIA );
		}
		return $result;
	}

	/** Review/Ready has nothing of its own to save — it only confirms the admin has seen the summary before starting First Sync. Capability+nonce checked here directly (no existing controller to delegate to, since no Advanced page equivalent exists for "I reviewed this"). */
	public function handle_review_confirmed( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::review_nonce_field() );
		if ( ! wp_verify_nonce( $nonce, self::review_nonce_action() ) ) {
			return false;
		}
		$this->setup_state->mark_complete( Setup_State::STEP_REVIEW );
		return true;
	}

	const NONCE_ACTION_REVIEW = 'news_central_connector_setup_review';
	const NONCE_FIELD_REVIEW  = 'news_central_connector_setup_review_nonce';

	public static function review_nonce_action() {
		return self::NONCE_ACTION_REVIEW;
	}

	public static function review_nonce_field() {
		return self::NONCE_FIELD_REVIEW;
	}

	/**
	 * First Sync — deliberately reuses Sync_Now_Controller exactly as-is (same manual-trigger
	 * cooldown, same Sync_Lock concurrency guard, same nonce). Onboarding policy requirement: this
	 * is ONLY ever called from an explicit "Start First Sync" submission — nothing in this wizard
	 * auto-runs it merely because earlier steps completed.
	 *
	 * The step is marked complete ONLY when the run genuinely justifies it (a successful run, or a
	 * partial-failure run that still made real progress). A cooldown, a lock, a Central error, a
	 * contract error, a runtime exception, a lost lock or "not configured" are all safely retryable
	 * (the same button, through the same cooldown/lock rules) and must never read as "done".
	 *
	 * @return array{outcome:string,summary:string|null,counts:array}|null Sync_Now_Controller::run()'s own result.
	 */
	public function handle_first_sync( array $post_data ) {
		$result = $this->sync_now_controller->run( $post_data );
		if ( self::first_sync_completes( self::classify_first_sync( $result ) ) ) {
			$this->setup_state->mark_complete( Setup_State::STEP_FIRST_SYNC );
		}
		return $result;
	}

	const FIRST_SYNC_SUCCESS  = 'first_sync_success';
	const FIRST_SYNC_PARTIAL  = 'first_sync_partial';
	const FIRST_SYNC_COOLDOWN = 'first_sync_cooldown';
	const FIRST_SYNC_LOCKED   = 'first_sync_locked';
	const FIRST_SYNC_FAILED   = 'first_sync_failed';

	/**
	 * Pure classification of a Sync_Now_Controller::run() result into a wizard notice slug. A null
	 * result means the request was rejected before any attempt (capability/nonce).
	 *
	 * @param array|null $result
	 * @return string One of the FIRST_SYNC_* constants, or 'unauthorized'.
	 */
	public static function classify_first_sync( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['outcome'] ) ) {
			return 'unauthorized';
		}
		switch ( $result['outcome'] ) {
			case Sync_Cursor_Store::OUTCOME_SUCCESS:
				return self::FIRST_SYNC_SUCCESS;
			case Sync_Cursor_Store::OUTCOME_PARTIAL_FAILURE:
				$counts   = isset( $result['counts'] ) && is_array( $result['counts'] ) ? $result['counts'] : array();
				$progress = 0;
				foreach ( array( 'created', 'updated', 'unchanged' ) as $key ) {
					$progress += isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0;
				}
				return $progress > 0 ? self::FIRST_SYNC_PARTIAL : self::FIRST_SYNC_FAILED;
			case Sync_Now_Controller::OUTCOME_COOLDOWN:
				return self::FIRST_SYNC_COOLDOWN;
			case Sync_Cursor_Store::OUTCOME_LOCKED:
				return self::FIRST_SYNC_LOCKED;
			default:
				return self::FIRST_SYNC_FAILED;
		}
	}

	/** @param string $slug A classify_first_sync() result. */
	public static function first_sync_completes( $slug ) {
		return self::FIRST_SYNC_SUCCESS === $slug || self::FIRST_SYNC_PARTIAL === $slug;
	}

	/** @return Setup_State */
	public function state() {
		return $this->setup_state;
	}
}
