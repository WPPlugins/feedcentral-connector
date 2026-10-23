<?php
namespace NewsCentralConnector\Lifecycle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activation: safe and minimal (§17 of the W12 brief). No remote calls, no provider setup, no AI
 * configuration — recording the installed plugin/schema version, plus (W14 §50) scheduling this
 * plugin's own incremental-sync cron hook if it isn't already scheduled.
 *
 * Idempotent: activating an already-activated plugin (WordPress does this on every reactivation,
 * and on every deactivate->reactivate cycle) must not duplicate the schedule or corrupt anything
 * — reactivation resumes from the already-persisted Sync_Cursor_Store state, untouched here.
 *
 * Publishing Policy wave — fresh-install vs. upgrade default seeding (LOCKED, see
 * DECISIONS.md's Publishing Policy entry): OPTION_SCHEMA_VERSION being absent is already, here,
 * the exact "this is a genuinely first-ever activation" signal (a pre-existing site upgrading to
 * a new plugin version already has it set to a prior version string). Reused, not reinvented, to
 * decide the Publishing_Settings default: a fresh install seeds Publishing_Mode::PENDING_REVIEW;
 * an install that already had a schema version (i.e. was already installed — whether this
 * activate() call is its very first activation-hook-firing at all, or a later deactivate-then-
 * reactivate cycle) seeds Publishing_Mode::AUTO_PUBLISH, preserving the behavior that already
 * existed. Note this is a SECONDARY safety net, not the primary one: a standard WordPress plugin
 * UPDATE (auto-update, or a manual file replace while the plugin stays active) never fires an
 * activation hook at all, so most existing installations never run this method again after
 * upgrading — for them, Publishing_Settings::mode()'s own safe default (also AUTO_PUBLISH) is
 * what actually preserves current behavior. This method's seeding only additionally covers a
 * genuinely fresh install, and the narrower deactivate/reactivate-after-upgrade case. Idempotent
 * exactly like the schema-version write above: only ever writes once, only if the option does not
 * already hold an explicit value (so a repeat activation never overwrites an admin's own
 * already-saved choice).
 *
 * WordPress Trial/Free Provider Image Policy wave — media-mode default seeding, field-for-field
 * the SAME fresh-install-vs-reactivation distinction the Publishing Policy wave above already
 * established (LOCKED, supersedes W15's original "External is always the default" decision — see
 * DECISIONS.md's Rights/Images entry): a genuinely fresh install seeds Media_Mode::LOCALIZED —
 * provider image localization is now the intended normal behavior, not an opt-in an admin has to
 * discover; an install that already existed (a reactivation, or an upgrade that happens to fire
 * this hook) seeds Media_Mode::EXTERNAL, preserving the exact behavior it already had. Same
 * "SECONDARY safety net" caveat as the Publishing Policy wave: a standard plugin update/file
 * replace while the plugin stays active never fires this hook at all, so most existing
 * installations never run this method again after upgrading — for them, Media_Settings::mode()'s
 * own unchanged EXTERNAL runtime fallback is what actually preserves current behavior. Idempotent
 * identically: only ever writes once, only if the option does not already hold an explicit value.
 *
 * Content Sync wave — the hardcoded 'hourly' recurrence this class used to schedule directly is
 * now Sync_Settings' own default, applied via Sync_Scheduler::schedule_if_missing() (the same
 * "only if nothing is currently scheduled" idempotency this class always had, now centralized so
 * Activation/Cron_Controller's repair action/the settings-save reschedule path can never drift
 * apart on what "the configured interval" means). Sync_Settings::DEFAULT_INTERVAL is exactly
 * 'hourly' — this is a behavior-preserving refactor, not a cadence change, for every existing site.
 *
 * Onboarding wave — a genuinely fresh, single-site, interactive activation additionally arms a
 * one-time redirect flag (OPTION_REDIRECT_FLAG), consumed by Admin_Controller's admin_init check
 * to send the admin to FeedCentral Setup on their very next admin page load. Deliberately NOT
 * armed for: a network/multisite activation ($network_wide === true — WordPress core passes this
 * to the activation-hook callback automatically), a bulk activation from the Plugins list, or
 * WP-CLI (WP_CLI defined) — redirecting any of those would either be meaningless (no single admin
 * screen exists for a network activation to return to) or actively disruptive (hijacking a
 * bulk-activation or scripted-CLI response). Never armed on an upgrade/reactivation
 * ($is_fresh_install === false) — an already-configured install must never be forced back into
 * onboarding.
 *
 * P2 fix — bulk-activation detection. `$_GET['activate-multi']` (the original signal here) is
 * NEVER present during the real activation request itself: verified against WordPress core's own
 * source (wp-admin/plugins.php's 'activate-selected' case) — that flag is appended only to the
 * SEPARATE, non-activating redirect TARGET url the bulk handler sends the browser to afterward
 * (`plugins.php?activate-multi=true&...`), a fresh follow-up GET where no activation hook runs at
 * all. The real, reliable signal present DURING the actual request is `$_POST['checked']` — core's
 * bulk form always submits the selected plugin files this way (`case 'activate-selected':` reads
 * `$_POST['checked']`); core's single-plugin "Activate" link is a plain GET with no `checked` key
 * at all. Confirmed against the real vendored core checkout, not assumed.
 */

use NewsCentralConnector\Media\Media_Mode;
use NewsCentralConnector\Media\Media_Settings;
use NewsCentralConnector\Publishing\Publishing_Mode;
use NewsCentralConnector\Publishing\Publishing_Settings;
use NewsCentralConnector\Sync\Sync_Scheduler;
use NewsCentralConnector\Sync\Sync_Settings;
use NewsCentralConnector\Version;

final class Activation {

	const OPTION_SCHEMA_VERSION = 'news_central_connector_schema_version';
	const OPTION_REDIRECT_FLAG  = 'news_central_connector_activation_redirect';

	/**
	 * @param bool $network_wide WordPress core passes this automatically to an activation-hook
	 *   callback that declares the parameter — true when activated network-wide on multisite.
	 */
	public static function activate( $network_wide = false ) {
		// Captured BEFORE the schema-version write below, so it reflects whether THIS call is the
		// first activation ever seen, not whatever the write is about to make it look like.
		$is_fresh_install = ( false === get_option( self::OPTION_SCHEMA_VERSION, false ) );

		// update_option is itself idempotent (a no-op write of the same value is harmless), and
		// there is no schema/table to create — this exists only so a future wave's upgrade
		// routine has a version number to compare against.
		if ( $is_fresh_install ) {
			update_option( self::OPTION_SCHEMA_VERSION, Version::DATA_SCHEMA_VERSION, false );
		}

		// Publishing Policy wave — see this class's own doc comment above for the full reasoning.
		if ( false === get_option( Publishing_Settings::OPTION_NAME, false ) ) {
			$default_mode = $is_fresh_install ? Publishing_Mode::PENDING_REVIEW : Publishing_Mode::AUTO_PUBLISH;
			update_option( Publishing_Settings::OPTION_NAME, $default_mode, false );
		}

		// WordPress Trial/Free Provider Image Policy wave — see this class's own doc comment
		// above for the full reasoning; field-for-field the same pattern as Publishing_Settings
		// immediately above, applied to media mode instead of publishing mode.
		if ( false === get_option( Media_Settings::OPTION_NAME, false ) ) {
			$default_media_mode = $is_fresh_install ? Media_Mode::LOCALIZED : Media_Mode::EXTERNAL;
			update_option( Media_Settings::OPTION_NAME, $default_media_mode, false );
		}

		// §50 — schedule once; schedule_if_missing() guards against a duplicate/reset schedule on
		// repeat activation, using whatever interval Sync_Settings currently holds (the site's own
		// prior choice, or the default 'hourly' for a fresh install). No immediate remote call here
		// — the first run happens whenever WP-Cron next dispatches, exactly like before.
		Sync_Scheduler::schedule_if_missing( new Sync_Settings() );

		// Onboarding wave — see class doc comment above for the full fail-safe reasoning, and the
		// P2 fix note there for exactly why $_POST['checked'] (not $_GET['activate-multi']) is the
		// real, request-time bulk-activation signal.
		$is_bulk_activation = self::is_bulk_activation_request();
		$is_cli              = defined( 'WP_CLI' ) && WP_CLI;
		if ( $is_fresh_install && ! $network_wide && ! $is_bulk_activation && ! $is_cli ) {
			update_option( self::OPTION_REDIRECT_FLAG, true, false );
		}
	}

	/**
	 * True only for core's own verified "Activate selected" bulk request: the request carries
	 * core's 'bulk-plugins' nonce (already checked by core before this hook fires; re-verified
	 * here so the posted list is only ever read from an authenticated request) and a `checked`
	 * array. Read-only signal — nothing is changed from these values.
	 */
	private static function is_bulk_activation_request() {
		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'bulk-plugins' ) ) {
			return false;
		}
		return isset( $_POST['checked'] ) && is_array( $_POST['checked'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- presence/type check only; the value is never read.
	}
}
