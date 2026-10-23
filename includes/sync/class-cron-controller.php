<?php
/**
 * W16 §12 — cron VISIBILITY plus a narrow, idempotent repair action. Not a cron manager: reads
 * WordPress's own real scheduled-event state (wp_next_scheduled()) and, only if this plugin's
 * own sync hook is unexpectedly missing, re-schedules it via Sync_Scheduler::schedule_if_missing()
 * (the Site's currently-configured Sync_Settings interval, never a hardcoded one) — never invoked
 * automatically on page render (§22/§29 — idempotent, safe to invoke more than once, never
 * creates a duplicate schedule).
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cron_Controller {

	const NONCE_ACTION = 'news_central_connector_repair_schedule';
	const NONCE_FIELD  = 'news_central_connector_repair_schedule_nonce';

	const RESULT_UNAUTHORIZED  = 'cron_unauthorized';
	const RESULT_INVALID_NONCE = 'cron_invalid_nonce';
	const RESULT_ALREADY_OK    = 'cron_already_scheduled';
	const RESULT_REPAIRED      = 'cron_repaired';
	/** Content Sync wave — "not scheduled" is the CORRECT state when the Site has chosen manual-only sync; never something to repair. */
	const RESULT_MANUAL_MODE   = 'cron_manual_mode';

	/** @var Sync_Settings */
	private $settings;

	public function __construct( ?Sync_Settings $settings = null ) {
		$this->settings = $settings ?: new Sync_Settings();
	}

	/** @return array{scheduled:bool,next_run_at:int|null,manual:bool} Safe to render directly — no internals beyond a boolean/timestamp/flag. */
	public function status() {
		$next = wp_next_scheduled( Sync_Controller::CRON_HOOK );
		return array(
			'scheduled'   => false !== $next,
			'next_run_at' => false !== $next ? (int) $next : null,
			'manual'      => Sync_Settings::INTERVAL_MANUAL === $this->settings->interval(),
		);
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post() (for the nonce only).
	 * @return string One of the RESULT_* constants.
	 */
	public function repair( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::RESULT_UNAUTHORIZED;
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return self::RESULT_INVALID_NONCE;
		}

		if ( Sync_Settings::INTERVAL_MANUAL === $this->settings->interval() ) {
			return self::RESULT_MANUAL_MODE;
		}

		if ( false !== wp_next_scheduled( Sync_Controller::CRON_HOOK ) ) {
			return self::RESULT_ALREADY_OK;
		}

		Sync_Scheduler::schedule_if_missing( $this->settings );
		return self::RESULT_REPAIRED;
	}
}
