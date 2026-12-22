<?php
/**
 * Plugin Name:       FeedCentral Connector
 * Description:       Connects this WordPress site to a FeedCentral instance, syncs articles into real WordPress Posts, and optionally localizes source media. Capability availability (such as AI-rewritten text or localized images) is controlled server-side by the Site's assigned FeedCentral Plan.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            FeedCentral
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       feedcentral-connector
 *
 * Talks ONLY to a FeedCentral Consumer API instance; never calls GNews,
 * NewsData.io, OpenAI, or any other upstream provider directly (see
 * docs/project-memory/DECISIONS.md in the main News repository).
 *
 * No "Plugin URI" is declared yet: https://feedcentral.io is the owner-
 * approved canonical public domain (see docs/project-memory/DECISIONS.md's
 * PRE-W33 FeedCentral rebranding entry), but a specific plugin-page URI
 * under it is not yet locked — added once one exists, rather than
 * shipping a placeholder.
 *
 * No "Domain Path" is declared: this plugin ships no bundled translation
 * files. WordPress.org hosts translations for approved plugins centrally
 * regardless of this header — see docs/project-memory/DECISIONS.md's W32
 * entry for the full reasoning.
 *
 * Internal PHP namespace (NewsCentralConnector\), option/postmeta-key
 * prefixes, the cron hook, and nonce action names intentionally remain
 * "news_central_connector_*" — pure internal identifiers with zero
 * WordPress.org/user visibility; renaming them would be high-churn with no
 * user-facing benefit (see the PRE-W33 rebranding entry in
 * docs/project-memory/DECISIONS.md for the full boundary this follows).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * This block MUST remain valid on any PHP version this plugin could be
 * installed under, including versions far below the plugin's own required
 * baseline — it is the thing that DETECTS "too old" safely. Everything
 * below it (namespaces, typed properties, the rest of the codebase) is
 * only ever reached once that has already been confirmed. This is the
 * only place in the plugin that intentionally avoids the coding style
 * used everywhere else, for exactly that reason.
 */
if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>FeedCentral Connector requires PHP 7.4 or higher (running ' . esc_html( PHP_VERSION ) . '). The plugin has not been loaded.</p></div>';
		}
	);
	return;
}

define( 'NEWS_CENTRAL_CONNECTOR_FILE', __FILE__ );
define( 'NEWS_CENTRAL_CONNECTOR_DIR', __DIR__ );

require_once __DIR__ . '/includes/class-autoloader.php';
NewsCentralConnector\Autoloader::register();

// Real-dynamic-audit finding — this MUST happen here, at file-include time, not inside
// Plugin::boot() (which only runs on 'plugins_loaded'): register_activation_hook()'s callback
// fires during THIS SAME request, immediately after WordPress include_once()s this file, which is
// BEFORE 'plugins_loaded' ever fires for a plugin that was previously inactive. Activation::activate()
// calls wp_schedule_event() with the Site's current interval — if that interval is one of this
// plugin's own custom recurrences (15/30 min, 2/6/12 hours), the 'cron_schedules' filter must
// already be registered or wp_schedule_event() silently fails to schedule anything. This never
// surfaced against the 'hourly' fresh-install default (a WP-core-native key, needing no filter at
// all) — only against a Site that had already chosen a custom interval before reactivating.
NewsCentralConnector\Sync\Cron_Schedules::register();

register_activation_hook( __FILE__, array( 'NewsCentralConnector\\Lifecycle\\Activation', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'NewsCentralConnector\\Lifecycle\\Deactivation', 'deactivate' ) );

add_action(
	'plugins_loaded',
	function () {
		if ( ! NewsCentralConnector\Compatibility::is_compatible() ) {
			NewsCentralConnector\Compatibility::register_incompatibility_notice();
			return;
		}

		NewsCentralConnector\Plugin::instance()->boot();
	}
);
