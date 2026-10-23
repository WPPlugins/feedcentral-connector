<?php
/**
 * Content Sync wave — outcome of a sync-settings-save attempt, safe to render directly as an
 * admin notice. Mirrors Publishing\Publishing_Settings_Save_Result exactly.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Sync_Settings_Save_Result {

	const SAVED            = 'sync_settings_saved';
	const UNAUTHORIZED     = 'sync_settings_unauthorized';
	const INVALID_NONCE    = 'sync_settings_invalid_nonce';
	const INVALID_INTERVAL = 'sync_settings_invalid_interval';

	/** @var string */
	private $outcome;

	private function __construct( $outcome ) {
		$this->outcome = $outcome;
	}

	public static function saved() {
		return new self( self::SAVED );
	}

	public static function unauthorized() {
		return new self( self::UNAUTHORIZED );
	}

	public static function invalid_nonce() {
		return new self( self::INVALID_NONCE );
	}

	public static function invalid_interval() {
		return new self( self::INVALID_INTERVAL );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function is_success() {
		return self::SAVED === $this->outcome;
	}
}
