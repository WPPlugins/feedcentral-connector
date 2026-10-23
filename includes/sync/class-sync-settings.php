<?php
/**
 * Content Sync wave — Site-configurable sync cadence and per-run import volume, added ahead of
 * real-site field testing after an audit found two real, previously-uncontrolled risks: (1) the
 * hardcoded 'hourly' cron recurrence combined with Sync_Controller::MAX_PAGES_PER_RUN (5) means a
 * Site with a genuine backlog could burn up to 5 `consumer.feed.read` charges every single hour
 * (up to 120/day) with zero owner visibility or control — a real risk to a Site trying to spread a
 * bounded monthly request allowance evenly; (2) there was no way to bound how many NEW WordPress
 * Posts a single sync run could create, so a first sync against an account with substantial
 * existing FeedCentral history could import a large batch at once, regardless of Publishing Policy
 * (even "Pending Review" content still floods the post list/editor queue).
 *
 * Deliberately two SEPARATE knobs, not one, because they protect two different things: interval
 * bounds REQUEST cost (each poll costs exactly 1 `consumer.feed.read` charge server-side,
 * regardless of how many articles it returns — confirmed against Central's own
 * EfEntitlementEngine.CheckAndChargeAsync call site, quantity always 1), while max-new-articles
 * bounds CONTENT VOLUME (post-list/editor-queue size), independent of request cost. A Site in
 * Auto Publish mode gets its effective PUBLISH rate bounded by the same max-new-articles cap as a
 * natural consequence (publish status is decided once, at the moment a Post is first created) —
 * deliberately not a third, separate "publish pacing" mechanism/queue, per the owner's own
 * "do not create an unbounded WordPress queue" instruction.
 *
 * One namespaced, autoload-disabled option — same shape as every other small plugin setting
 * (Settings/Media_Settings/Publishing_Settings/Category_Mapping_Store).
 *
 * Conservative defaults, unchanged behavior for every existing site (LOCKED): interval defaults to
 * 'hourly' — the exact recurrence every site already runs today, never silently tightened or
 * loosened. max_new_articles_per_run defaults to 5 — low enough to protect a 1-2-article/day site
 * from a flood, high enough to be practically usable. Neither default was chosen to represent a
 * commercial/pricing decision — purely a field-test/operational safety floor.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Settings {

	const OPTION_NAME = 'news_central_connector_sync_settings';

	/** Never scheduled — the Site relies entirely on the manual "Sync Now" action (or a real server cron hitting wp-cron.php, which still dispatches whatever IS scheduled — with 'manual' selected, nothing is). */
	const INTERVAL_MANUAL = 'manual';
	const INTERVAL_EVERY_15_MINUTES = 'every_15_minutes';
	const INTERVAL_EVERY_30_MINUTES = 'every_30_minutes';
	const INTERVAL_HOURLY           = 'hourly';
	const INTERVAL_EVERY_2_HOURS    = 'every_2_hours';
	const INTERVAL_EVERY_6_HOURS    = 'every_6_hours';
	const INTERVAL_EVERY_12_HOURS   = 'every_12_hours';
	const INTERVAL_DAILY            = 'daily';

	const DEFAULT_INTERVAL              = self::INTERVAL_HOURLY;
	const DEFAULT_MAX_NEW_ARTICLES_PER_RUN = 5;

	/** A generous but bounded ceiling — this is a safety floor, not a commercial quota; an admin who genuinely wants more must still stay within what their FeedCentral plan allows (server-side entitlement remains authoritative regardless of this number). */
	const MAX_NEW_ARTICLES_CEILING = 500;

	/** @return string[] Every valid interval key, in ascending-frequency-then-manual display order. */
	public static function valid_intervals() {
		return array(
			self::INTERVAL_MANUAL,
			self::INTERVAL_EVERY_15_MINUTES,
			self::INTERVAL_EVERY_30_MINUTES,
			self::INTERVAL_HOURLY,
			self::INTERVAL_EVERY_2_HOURS,
			self::INTERVAL_EVERY_6_HOURS,
			self::INTERVAL_EVERY_12_HOURS,
			self::INTERVAL_DAILY,
		);
	}

	public static function is_valid_interval( $interval ) {
		return in_array( $interval, self::valid_intervals(), true );
	}

	private function values() {
		$value = get_option( self::OPTION_NAME, array() );
		return is_array( $value ) ? $value : array();
	}

	/** @return string One of the INTERVAL_* constants. Never an invalid stored value — falls back to the safe, behavior-preserving default. */
	public function interval() {
		$values   = $this->values();
		$interval = isset( $values['interval'] ) ? $values['interval'] : self::DEFAULT_INTERVAL;
		return self::is_valid_interval( $interval ) ? $interval : self::DEFAULT_INTERVAL;
	}

	/** @return int Always >= 1 (a 0-or-negative stored value would silently stall every sync forever, never a legitimate intent) and <= MAX_NEW_ARTICLES_CEILING. */
	public function max_new_articles_per_run() {
		$values = $this->values();
		$raw    = isset( $values['max_new_articles_per_run'] ) ? (int) $values['max_new_articles_per_run'] : self::DEFAULT_MAX_NEW_ARTICLES_PER_RUN;
		if ( $raw < 1 ) {
			return self::DEFAULT_MAX_NEW_ARTICLES_PER_RUN;
		}
		return min( $raw, self::MAX_NEW_ARTICLES_CEILING );
	}

	/**
	 * @param string $interval One of the INTERVAL_* constants.
	 * @param int    $max_new_articles_per_run
	 * @return bool False (no write) if $interval is invalid.
	 */
	public function set( $interval, $max_new_articles_per_run ) {
		if ( ! self::is_valid_interval( $interval ) ) {
			return false;
		}
		$bounded = max( 1, min( (int) $max_new_articles_per_run, self::MAX_NEW_ARTICLES_CEILING ) );
		update_option(
			self::OPTION_NAME,
			array(
				'interval'                  => $interval,
				'max_new_articles_per_run' => $bounded,
			),
			false
		);
		return true;
	}

	/**
	 * @return array<string,int>|null The WordPress recurrence-in-seconds this interval key needs,
	 *   for the custom keys WordPress does not ship natively — null for 'manual' (nothing to
	 *   schedule) and for WordPress's own built-in 'hourly'/'daily' (already registered by core,
	 *   registering them again would be harmless but redundant).
	 */
	public static function custom_schedule_definitions() {
		return array(
			self::INTERVAL_EVERY_15_MINUTES => array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => 'Every 15 minutes (FeedCentral)' ),
			self::INTERVAL_EVERY_30_MINUTES => array( 'interval' => 30 * MINUTE_IN_SECONDS, 'display' => 'Every 30 minutes (FeedCentral)' ),
			self::INTERVAL_EVERY_2_HOURS    => array( 'interval' => 2 * HOUR_IN_SECONDS, 'display' => 'Every 2 hours (FeedCentral)' ),
			self::INTERVAL_EVERY_6_HOURS    => array( 'interval' => 6 * HOUR_IN_SECONDS, 'display' => 'Every 6 hours (FeedCentral)' ),
			self::INTERVAL_EVERY_12_HOURS   => array( 'interval' => 12 * HOUR_IN_SECONDS, 'display' => 'Every 12 hours (FeedCentral)' ),
		);
	}

	/** @return string|null The WordPress-recognized recurrence key wp_schedule_event() needs for this interval, or null for 'manual' (never scheduled). WordPress's own built-in keys ('hourly'/'daily') are used as-is; the custom ones are registered via the 'cron_schedules' filter (see Cron_Schedules::register()) under the SAME key names used here, so this method and that filter never drift apart. */
	public static function wp_recurrence_key( $interval ) {
		if ( self::INTERVAL_MANUAL === $interval ) {
			return null;
		}
		if ( self::INTERVAL_HOURLY === $interval ) {
			return 'hourly';
		}
		if ( self::INTERVAL_DAILY === $interval ) {
			return 'daily';
		}
		return $interval; // one of the custom keys — registered under its own name, see custom_schedule_definitions().
	}
}
