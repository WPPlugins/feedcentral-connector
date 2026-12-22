<?php
/**
 * The composition root. One controlled bootstrap path (§8) — everything
 * else is wired here, once, on `plugins_loaded`. No significant work
 * happens at file-include time; boot() itself does no remote calls and no
 * database writes on an ordinary page load.
 *
 * Core services are constructed UNCONDITIONALLY, in every runtime context
 * (wp-admin, a normal frontend request, WP-Cron, WP-CLI) — construction
 * alone performs no I/O (Settings/Credential_Store/Wp_Http_Transport all
 * have side-effect-free constructors), so this costs nothing on an
 * ordinary page load. Only the ADMIN UI ITSELF (Admin_Controller's hook
 * registration — menu, admin-post handlers, settings rendering) is
 * scoped to `is_admin()`. This split matters for waves after W12: a
 * future background/incremental-sync job (a WP-Cron callback, which runs
 * with `is_admin() === false`) will need the same core services this
 * class already builds — gating them all behind `is_admin()` here would
 * have made that a bootstrap redesign instead of an additive hook
 * registration. No such cron/sync hook is registered yet — W12 does not
 * own that functionality; only the boundary is made ready for it.
 */

namespace NewsCentralConnector;

use NewsCentralConnector\Admin\Admin_Controller;
use NewsCentralConnector\Api\Wp_Http_Transport;
use NewsCentralConnector\Config\Credential_Store;
use NewsCentralConnector\Config\Settings;
use NewsCentralConnector\Mapping\Category_Mapping_Store;
use NewsCentralConnector\Seo\Aioseo_Seo_Adapter;
use NewsCentralConnector\Seo\Rank_Math_Seo_Adapter;
use NewsCentralConnector\Seo\Seopress_Seo_Adapter;
use NewsCentralConnector\Seo\Standalone_Seo_Adapter;
use NewsCentralConnector\Seo\Yoast_Seo_Adapter;
use NewsCentralConnector\Sync\Sync_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	/** @var self|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
	}

	public function boot() {
		// Core — every runtime context. Object construction alone does no I/O.
		$settings         = new Settings();
		$credential_store = new Credential_Store();
		$transport        = new Wp_Http_Transport();
		$mapping_store    = new Category_Mapping_Store();

		// Content Sync wave — the plugin's own custom cron recurrences (15/30 min, 2/6/12 hours) are
		// registered at FILE-INCLUDE time in news-connector.php now, not here — see that file's own
		// doc comment for why: this method only runs on 'plugins_loaded', which is too late for the
		// activation-hook request itself (real-dynamic-audit finding).

		// W14 §24 — the cron callback, registered UNCONDITIONALLY (this is exactly the case the
		// class doc comment above says this bootstrap split exists for): a WP-Cron dispatch runs
		// with is_admin() === false, so registering this inside the is_admin() block below would
		// mean it never actually fires during a real cron request. No admin dependency, works in
		// every runtime context.
		add_action(
			Sync_Controller::CRON_HOOK,
			function () use ( $settings, $credential_store, $transport, $mapping_store ) {
				// 1.2.0 — an in-place update from 1.1.2 gets its data upgrade before the first sync materializes anything.
				\NewsCentralConnector\Lifecycle\Upgrader::maybe_upgrade();
				( new Sync_Controller( $settings, $credential_store, $transport, $mapping_store ) )
					->run( Sync_Controller::TRIGGER_CRON );
			}
		);

		// A post the site owner trashes/deletes must never be silently recreated by a later sync (any context: wp-admin, WP-CLI, other plugins).
		( new \NewsCentralConnector\Sync\Deleted_Article_Hooks() )->register_hooks();

		// SEO-C §"prefer runtime detection" — a genuine no-op when Yoast/Rank Math/AIOSEO/SEOPress
		// is inactive, registered UNCONDITIONALLY (the same reasoning as the cron hook above: each
		// adapter's own output filters fire on the FRONTEND, which runs with is_admin() ===
		// false, so this must not be gated behind the is_admin() block below).
		( new Yoast_Seo_Adapter() )->register_hooks();
		( new Rank_Math_Seo_Adapter() )->register_hooks();
		( new Aioseo_Seo_Adapter() )->register_hooks();
		( new Seopress_Seo_Adapter() )->register_hooks();

		// SEO-F (owner decision, LOCKED — see DECISIONS.md) — the no-plugin fallback, registered
		// UNCONDITIONALLY for the same reason as the four adapters above: its own
		// register_hooks() is a genuine no-op whenever any supported SEO plugin is active, and its
		// output hooks fire on the FRONTEND (is_admin() === false).
		( new Standalone_Seo_Adapter() )->register_hooks();

		// Admin UI — wp-admin only. W13's mapping RESOLUTION (Mapping_Resolver) is pure and
		// deliberately unused outside the Post-creation path; only the admin CONFIGURATION
		// surface (including the manual "Sync now" trigger) is wired here.
		if ( is_admin() ) {
			// 1.2.0 — see Lifecycle\Upgrader: a plugin update fires no activation hook, so the data upgrade runs on the next admin load.
			add_action( 'admin_init', array( 'NewsCentralConnector\\Lifecycle\\Upgrader', 'maybe_upgrade' ) );
			$admin_controller = new Admin_Controller( $settings, $credential_store, $transport, $mapping_store );
			$admin_controller->register_hooks();
		}
	}
}
