<?php
/**
 * Publishing Policy wave — the Site's configured first-materialization publishing mode. One
 * namespaced, autoload-disabled option — same shape/justification as every other small plugin
 * setting (Settings/Media_Settings/Category_Mapping_Store).
 *
 * The safe fallback default is ALWAYS Publishing_Mode::AUTO_PUBLISH, structurally: this is what
 * makes an EXISTING installation's upgrade path safe. A standard WordPress plugin update (the
 * common case — auto-update or a manual file replace while the plugin stays active) never fires
 * an activation hook, so Lifecycle\Activation::activate()'s own explicit fresh-install/upgrade
 * seeding (see that class) never even runs for most existing sites updating to this feature. It
 * is THIS class's own get_option() default — not Activation's seeding — that is the primary
 * guarantee an existing installation keeps behaving exactly as it did before this feature shipped
 * (owner decision: preserve Auto Publish, never silently switch to a safer default). Activation's
 * seeding only additionally covers: (a) a genuinely fresh install (explicit pending_review), and
 * (b) the rarer case of an admin deliberately deactivating and reactivating an existing site
 * post-upgrade (explicit auto_publish, matching what was already implied).
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Publishing_Settings {

	const OPTION_NAME = 'news_central_connector_publishing_mode';

	public function mode() {
		$value = get_option( self::OPTION_NAME, Publishing_Mode::AUTO_PUBLISH );
		return Publishing_Mode::is_valid( $value ) ? $value : Publishing_Mode::AUTO_PUBLISH;
	}

	/** @return bool False (and no write) if $mode is not a recognized Publishing_Mode value. */
	public function set_mode( $mode ) {
		if ( ! Publishing_Mode::is_valid( $mode ) ) {
			return false;
		}
		update_option( self::OPTION_NAME, $mode, false );
		return true;
	}
}
