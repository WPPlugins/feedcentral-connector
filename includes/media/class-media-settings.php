<?php
/**
 * W15 §6/§28 — the Site's configured media mode. One namespaced, autoload-disabled option —
 * same shape/justification as every other small plugin setting (Settings/Category_Mapping_Store).
 *
 * WordPress Trial/Free Provider Image Policy (owner-approved) — the RUNTIME fallback here
 * (used when no explicit choice has ever been written) deliberately stays Media_Mode::EXTERNAL,
 * unchanged: this is the SAFETY NET for any installation whose activation hook has not (yet, or
 * ever again) run since this policy shipped — exactly the same "preserve existing behavior for
 * anyone this update doesn't explicitly reach" philosophy Publishing_Settings::mode() already
 * established for the Publishing Policy wave (see that class's own doc comment; DECISIONS.md's
 * Rights/Images entry has the full record). The actual NEW default — Localized, for a genuinely
 * fresh install only — is seeded explicitly by Activation::activate() at first-activation time,
 * mirroring Publishing_Settings's own fresh-install-vs-reactivation distinction field-for-field.
 * An installation that has EVER explicitly saved a mode (including explicitly choosing External)
 * has a real row in wp_options that this method returns verbatim, never falling through to
 * either default — set_mode() is the only writer, reachable only from an administrator's own
 * form submission (Media_Settings_Controller::save()).
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Settings {

	const OPTION_NAME = 'news_central_connector_media_mode';

	public function mode() {
		$value = get_option( self::OPTION_NAME, Media_Mode::EXTERNAL );
		return Media_Mode::is_valid( $value ) ? $value : Media_Mode::EXTERNAL;
	}

	public function is_localized_enabled() {
		return Media_Mode::LOCALIZED === $this->mode();
	}

	/** @return bool False (and no write) if $mode is not a recognized Media_Mode value. */
	public function set_mode( $mode ) {
		if ( ! Media_Mode::is_valid( $mode ) ) {
			return false;
		}
		update_option( self::OPTION_NAME, $mode, false );
		return true;
	}
}
