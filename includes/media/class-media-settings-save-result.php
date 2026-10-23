<?php
/**
 * W15 — outcome of a media-settings-save attempt, safe to render directly as an admin notice.
 * Mirrors Admin\Settings_Save_Result exactly (same "hand-rolled, directly testable" discipline).
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Settings_Save_Result {

	const SAVED         = 'media_saved';
	const UNAUTHORIZED  = 'media_unauthorized';
	const INVALID_NONCE = 'media_invalid_nonce';
	const INVALID_MODE  = 'media_invalid_mode';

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

	public static function invalid_mode() {
		return new self( self::INVALID_MODE );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function is_success() {
		return self::SAVED === $this->outcome;
	}
}
