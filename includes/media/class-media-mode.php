<?php
/**
 * W15 §6 — the two supported media modes. External is the safe default; Localized is an
 * explicit, per-Site administrator opt-in (§6/§26/§48: the plugin must never automatically
 * download and permanently host remote images).
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Mode {

	const EXTERNAL  = 'external';
	const LOCALIZED = 'localized';

	const ALL = array( self::EXTERNAL, self::LOCALIZED );

	private function __construct() {
	}

	public static function is_valid( $mode ) {
		return in_array( $mode, self::ALL, true );
	}
}
