<?php

namespace NewsCentralConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralized plugin version and compatibility baseline.
 *
 * One place for every future wave's schema/data upgrade routine to check
 * against, and one place for the compatibility guard to read its floor
 * from — never scattered across files.
 *
 * W12 baseline is deliberately conservative — chosen to be safely below
 * anything the code actually written in this wave requires. PHP 7.4
 * supports typed properties and arrow functions, which is all this plugin
 * currently uses; nothing here needs PHP 8 syntax. W32 audited/fixed
 * WordPress.org compliance content against this baseline and found no
 * reason to raise it; W33 (first public release, version bumped to 1.0.0)
 * re-confirmed the same conclusion — see docs/project-memory/DECISIONS.md's
 * W33 entry.
 *
 * CONNECTOR RELEASE READINESS WAVE — bumped 1.0.0 -> 1.1.0 (minor, not
 * patch): 32 commits landed on the Connector between the v1.0.0 tag and this
 * bump, comprising several genuinely new, backward-compatible customer-
 * facing feature sets (Full Article AI Rewrite, the AI Featured Image
 * pipeline including this wave's own explicit-None-suppression fix, real
 * WordPress Tags, SEO feed-field wiring, four SEO-plugin compatibility
 * adapters, and Connector-version telemetry — new in this same wave, see
 * class-central-client.php) — not a patch-only change. No breaking change to
 * an already-installed Site's stored configuration, credential, identity, or
 * synced content was found or introduced — see DECISIONS.md's "Connector
 * Release Readiness Wave" entry for the full v1.0.0 -> 1.1.0 audit. Left
 * `DATA_SCHEMA_VERSION` unchanged — none of the audited changes introduced an
 * upgrade ROUTINE that needs one (the existing fresh-install-vs-reactivation
 * default-seeding pattern in class-activation.php already covers every
 * behavior-preservation case these changes touch).
 *
 * POST-W35 COMMERCIAL-READINESS CLOSURE — bumped 1.1.0 -> 1.1.1 (patch): one
 * bounded reliability fix, Sync_Controller now durably records an
 * OUTCOME_RUNTIME_EXCEPTION status (via the SAME already-existing
 * Sync_Cursor_Store both cron and manual triggers already share) when an
 * unclassified \Throwable escapes the sync execution path, before rethrowing
 * it unchanged — closes the one real gap the W35 Phase 12 observability audit
 * found (ordinary classified sync failures were already durably recorded;
 * only this one unclassified-exception case was silently going stale). No
 * schema/option shape change, no upgrade routine needed — `DATA_SCHEMA_VERSION`
 * stays unchanged, same reasoning as the 1.1.0 bump above.
 *
 * ONBOARDING WIZARD FIRST-SYNC TRUTHFULNESS — bumped 1.1.1 -> 1.1.2 (patch,
 * CANDIDATE; not yet released): the Setup wizard no longer marks First Sync
 * complete or shows a success notice for a failed/cooldown/locked run, offers
 * an in-wizard retry through the same cooldown and lock, and gives each Connect
 * failure its own guidance. No schema/option shape change; `DATA_SCHEMA_VERSION`
 * stays unchanged.
 *
 * 1.1.3 was built in the repository but never published. 1.2.0 (FC-F-079, owner approval E,
 * 2026-12-02) is the consolidated release after the public 1.1.2: the four 1.1.3 fixes, the FC-F-043
 * content-withdrawal processor (GET /api/v1/content-withdrawals; the backend's
 * ContentWithdrawalPolicy.MinimumConnectorVersion is 1.2.0, so this release MUST carry it), the
 * one-click connect compatibility work, actionable refusal messages with Plans/troubleshooting links,
 * the onboarding checklist and the upgrade routine. DATA_SCHEMA_VERSION 1 -> 2: Lifecycle\Upgrader
 * records posts trashed under 1.1.2.
 */
final class Version {

	const PLUGIN_VERSION = '1.2.0';

	/** Bumped only when a future wave introduces an actual upgrade routine to run against it (see Lifecycle\Upgrader). */
	const DATA_SCHEMA_VERSION = 2;

	const MIN_PHP_VERSION = '7.4';

	const MIN_WP_VERSION = '6.0';

	private function __construct() {
	}
}
