<?php
/**
 * W32 — uninstall logic, kept as a plain testable class (same shape as Activation/Deactivation)
 * rather than inline in uninstall.php, so the fake-WordPress test harness can exercise it exactly
 * like every other lifecycle path. uninstall.php itself stays a two-line guard + delegate — the
 * one place in this plugin that intentionally stays untested-by-unit-test, for the same reason
 * news-connector.php's own pre-bootstrap PHP-version guard does: it must remain trivially
 * reviewable by eye, since WordPress invokes it directly and a test cannot safely exercise its
 * `exit;` branch without terminating the test process itself.
 *
 * LOCKED policy (docs/project-memory/DECISIONS.md's W32 entry) — see uninstall.php's own doc
 * comment for the full reasoning: purge plugin-owned options/secrets, never touch Posts, Media
 * Library attachments, or content-bound postmeta.
 */

namespace NewsCentralConnector\Lifecycle;

use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Installation_Identity;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Mapping\Subscription_Snapshot;
use NewsCentralConnector\Media\Media_Settings;
use NewsCentralConnector\Publishing\Post_Author_Settings;
use NewsCentralConnector\Publishing\Publishing_Settings;
use NewsCentralConnector\Setup\Connect_State;
use NewsCentralConnector\Setup\Setup_State;
use NewsCentralConnector\Sync\Sync_Controller;
use NewsCentralConnector\Sync\Sync_Cursor_Store;
use NewsCentralConnector\Sync\Sync_Lock;
use NewsCentralConnector\Sync\Sync_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Uninstaller {

	/**
	 * Every plugin-owned wp_options row, read from each option store's own constant — the same
	 * "one place, no scattered magic strings" discipline the plugin already uses for postmeta
	 * keys. A future option added to any of these classes must be added here explicitly; this is
	 * deliberately not derived by reflection/convention-scanning, since an uninstall routine must
	 * never silently start deleting something nobody reviewed.
	 *
	 * Real-runtime-gate finding (Wave 3 final validation) — Post_Author_Settings::OPTION_NAME,
	 * Setup_State::OPTION_NAME, and Activation::OPTION_REDIRECT_FLAG (all added by the Onboarding
	 * wave) and Connect_State::OPTION_NAME (added by Wave 2) had never been added here: exactly
	 * the failure mode this doc comment warns about, caught only by a real "Delete Plugin"
	 * WordPress-triggered uninstall, never by a unit test (Uninstaller's own doc comment already
	 * explains why uninstall.php's real trigger path is gate-tested, not unit-tested).
	 *
	 * @return string[]
	 */
	public static function option_names() {
		return array(
			Settings::OPTION_BASE_URL,
			Settings::OPTION_LAST_CONNECTION_TEST,
			Settings::OPTION_LAST_TRIAL_REGISTRATION,
			Credential_Store::OPTION_NAME, // The stored API credential — must be removed.
			Category_Mapping_Store::OPTION_NAME,
			Subscription_Snapshot::OPTION_NAME,
			Sync_Cursor_Store::OPTION_NAME,
			Sync_Lock::OPTION_NAME,
			\NewsCentralConnector\Sync\Held_Article_Store::OPTION_NAME,
			\NewsCentralConnector\Sync\Deleted_Article_Store::OPTION_NAME,
			\NewsCentralConnector\Sync\Content_Withdrawal_Processor::OPTION_NAME, // FC-F-043 withdrawal cursor
			Media_Settings::OPTION_NAME,
			Publishing_Settings::OPTION_NAME,
			Sync_Settings::OPTION_NAME,
			Activation::OPTION_SCHEMA_VERSION,
			Post_Author_Settings::OPTION_NAME,
			Setup_State::OPTION_NAME,
			Connect_State::OPTION_NAME,
			Activation::OPTION_REDIRECT_FLAG,
			// Site Identity Hardening wave — non-secret, informational-only; removing it on
			// uninstall is safe (a reinstall generates a fresh one) because the AUTHORITATIVE
			// anti-abuse record is the server-side ConnectorTrialClaim, keyed by this
			// installation's own home_url()-derived identity, never by this UUID.
			Installation_Identity::OPTION_NAME,
		);
	}

	public static function uninstall() {
		foreach ( self::option_names() as $option_name ) {
			delete_option( $option_name );
		}

		// Defensive only — Deactivation already clears this on every deactivation, which
		// WordPress always runs before uninstall. Harmless if already cleared; never touches any
		// other hook.
		wp_clear_scheduled_hook( Sync_Controller::CRON_HOOK );

		/*
		 * Deliberately NOT done here, per the LOCKED W32 uninstall policy:
		 *
		 *   - No Post-deletion call of any kind — every Post this plugin ever created remains
		 *     (see tests/Architecture/NoProviderCallsTest.php's own scan for the enforced boundary
		 *     on the actual forbidden function names).
		 *   - No attachment-deletion call of any kind — every Media Library item this plugin ever
		 *     downloaded/localized remains.
		 *   - No postmeta deletion — Sync\Post_Meta_Keys, Media\Media_Meta_Keys, and
		 *     RightsEvidence\Rights_Evidence_Meta_Keys values already attached to existing content
		 *     are left exactly as they are, since they describe that content and may be useful
		 *     again on reinstall.
		 */
	}
}
