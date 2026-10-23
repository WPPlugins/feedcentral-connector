<?php
/**
 * Deactivation: W14 §50 — unschedule ONLY this plugin's own cron hook
 * (Sync_Controller::CRON_HOOK), never anything else. Configuration, the credential, the sync
 * cursor/status, and every WordPress Post already created remain untouched — deactivation is
 * not uninstallation (§51: no data-removal policy exists yet).
 */

namespace NewsCentralConnector\Lifecycle;

use NewsCentralConnector\Sync\Sync_Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Deactivation {

	public static function deactivate() {
		wp_clear_scheduled_hook( Sync_Controller::CRON_HOOK );
	}
}
