<?php
/**
 * W14 §49 — the manual "Sync now" admin action: capability + nonce checked, no GET mutation
 * (admin-post.php only), no streamed output. Same "hook-free, directly unit-testable controller"
 * discipline as Connection_Test_Controller/Subscription_Controller — Admin_Controller wires the
 * admin-post.php action and redirect.
 */

namespace NewsCentralConnector\Admin;

use NewsCentralConnector\Sync\Sync_Controller;
use NewsCentralConnector\Sync\Sync_Cursor_Store;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Now_Controller {

	const NONCE_ACTION = 'news_central_connector_sync_now';
	const NONCE_FIELD  = 'news_central_connector_sync_now_nonce';

	const OUTCOME_COOLDOWN = 'cooldown';

	/**
	 * Quota-safety audit — before this, an admin (or a script driving admin-post.php with a
	 * harvested nonce+cookie) mashing "Sync Now" had NO plugin-side limit at all; Sync_Lock's own
	 * TTL only prevents two runs OVERLAPPING, and a fast Central response frees it almost
	 * immediately, so a tight loop could still issue one taxonomy+feed request burst per click.
	 * Deliberately small — this is a floor against a runaway loop, never meant to delay a
	 * genuine, well-spaced manual click, and it never overrides Sync_Lock's own concurrency
	 * guard (both checks still apply; this one just runs first and is cheaper).
	 */
	const MIN_SECONDS_BETWEEN_MANUAL_RUNS = 30;

	/** @var Sync_Controller */
	private $sync_controller;

	/** @var Sync_Cursor_Store */
	private $cursor_store;

	public function __construct( Sync_Controller $sync_controller, ?Sync_Cursor_Store $cursor_store = null ) {
		$this->sync_controller = $sync_controller;
		$this->cursor_store    = $cursor_store ?: new Sync_Cursor_Store();
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post() (for the nonce only).
	 * @return array{outcome:string,summary:string|null,counts:array}|null Sync_Controller::run()'s
	 *   own result (or this controller's own OUTCOME_COOLDOWN result, same shape), or null if the
	 *   request itself was rejected (capability/nonce) before any sync was attempted.
	 */
	public function run( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return null;
		}

		$state = $this->cursor_store->state();
		if ( null !== $state['last_attempt_at'] && ( time() - (int) $state['last_attempt_at'] ) < self::MIN_SECONDS_BETWEEN_MANUAL_RUNS ) {
			return array(
				'outcome' => self::OUTCOME_COOLDOWN,
				'summary' => null,
				'counts'  => array(),
			);
		}

		// P2 fix — Sync_Controller::run_locked() deliberately RE-THROWS an unclassified \Throwable
		// after durably recording it (Connector 1.1.1's own contract: "this must never silently
		// swallow the error merely to update status" — WordPress's own error log/host-level
		// reporting must still see it exactly as before). That rethrow is correct and unchanged;
		// what was missing is a catch HERE, the manual admin-action boundary, converting it into
		// the SAME safe, actionable result shape every other outcome already produces — instead of
		// letting the raw Throwable escape to Admin_Controller::handle_sync_now() and crash the
		// live admin-post.php request into WordPress's generic "critical error" recovery page.
		// Sync_Lock::release() already runs via Sync_Controller's own try/finally regardless of
		// this catch, so lock cleanup is unaffected either way — this only changes what the ADMIN
		// sees, never what gets durably recorded (already done, one layer down, before the rethrow).
		try {
			return $this->sync_controller->run( Sync_Controller::TRIGGER_MANUAL );
		} catch ( \Throwable $e ) {
			return array(
				'outcome' => Sync_Cursor_Store::OUTCOME_RUNTIME_EXCEPTION,
				'summary' => null,
				'counts'  => array(),
			);
		}
	}
}
