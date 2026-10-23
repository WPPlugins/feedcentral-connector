<?php
/**
 * Content Sync wave — registers the plugin's own custom WP-Cron recurrences (15/30 minutes, 2/6/12
 * hours) via the 'cron_schedules' filter. WordPress core ships only 'hourly'/'twicedaily'/'daily'
 * natively; Sync_Settings' own sub-hourly and multi-hour options need this filter to exist at all.
 *
 * Registered UNCONDITIONALLY in Plugin::boot() (not gated by is_admin()) — a real WP-Cron dispatch
 * needs this filter active on every request, exactly the same reasoning already established for
 * the sync cron hook's own registration.
 *
 * §11 of the governing instruction — WP-Cron is traffic-driven, never a real-time guarantee. This
 * class does not claim otherwise; it only makes the recurrence available for wp_schedule_event() to
 * request. It does not add anything shorter than 15 minutes: a busy news site's own visitor traffic
 * already dispatches WP-Cron far more often than that in practice, and exposing e.g. a 1-minute
 * option would invite unreliable, load-adjacent behavior no better than picking 15 minutes today.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cron_Schedules {

	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
	}

	/** @param array<string,array{interval:int,display:string}> $schedules */
	public static function add_schedules( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}
		foreach ( Sync_Settings::custom_schedule_definitions() as $key => $definition ) {
			$schedules[ $key ] = $definition;
		}
		return $schedules;
	}
}
