<?php
/**
 * W32 — uninstall entry point. WordPress requires this exact file/guard shape to run this code
 * ONLY when a site administrator explicitly deletes the plugin — never on ordinary deactivation,
 * which stays exactly as narrow as Lifecycle\Deactivation already is (cron only).
 *
 * Kept deliberately thin: all real behavior lives in the testable Lifecycle\Uninstaller class
 * (see its own doc comment for why, and for the full LOCKED policy this implements). This plugin
 * has no network-activation-aware behavior anywhere else (confirmed: no `is_multisite()`/
 * network-admin code exists in this codebase), so this file is deliberately single-site only —
 * WordPress itself already runs uninstall.php once per site for a network-wide deletion, which is
 * the correct behavior for a plugin with no network-level shared state to also clean up.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-autoloader.php';
NewsCentralConnector\Autoloader::register();

NewsCentralConnector\Lifecycle\Uninstaller::uninstall();
