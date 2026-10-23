<?php
/**
 * Content Sync wave — the ONE place that actually calls wp_schedule_event()/wp_clear_scheduled_hook()
 * for the sync cron hook, so Activation, the settings-save controller, and the cron-repair action
 * all apply the exact same "unschedule whatever is there, then (re)schedule per the CURRENT
 * Sync_Settings" logic rather than three independent, potentially-drifting call sites.
 *
 * Idempotent and safe to call unconditionally, any time: unscheduling a hook that isn't scheduled
 * is a harmless no-op in WordPress, and re-scheduling always starts from a clean slate first, so
 * calling this twice in a row (or after the interval hasn't actually changed) never produces a
 * duplicate schedule.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Scheduler {

	private function __construct() {
	}

	/** Clears any existing schedule for the sync hook, then schedules it fresh per $settings' current interval — or leaves it unscheduled if the interval is 'manual'. */
	public static function apply( Sync_Settings $settings ) {
		wp_clear_scheduled_hook( Sync_Controller::CRON_HOOK );

		$recurrence = Sync_Settings::wp_recurrence_key( $settings->interval() );
		if ( null === $recurrence ) {
			return; // 'manual' — the Site relies on the explicit "Sync Now" action only.
		}

		wp_schedule_event( time(), $recurrence, Sync_Controller::CRON_HOOK );
	}

	/** Schedules only if nothing is currently scheduled — the narrow, non-destructive "repair a missing schedule" case Cron_Controller's own repair action needs (never clears/replaces an existing, still-valid schedule). */
	public static function schedule_if_missing( Sync_Settings $settings ) {
		if ( false !== wp_next_scheduled( Sync_Controller::CRON_HOOK ) ) {
			return false;
		}
		$recurrence = Sync_Settings::wp_recurrence_key( $settings->interval() );
		if ( null === $recurrence ) {
			return false; // 'manual' — nothing to repair; absence of a schedule is the correct state.
		}
		wp_schedule_event( time(), $recurrence, Sync_Controller::CRON_HOOK );
		return true;
	}
}
