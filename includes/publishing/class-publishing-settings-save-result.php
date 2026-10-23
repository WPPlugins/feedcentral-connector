<?php
/**
 * Publishing Policy wave — outcome of a publishing-settings-save attempt, safe to render
 * directly as an admin notice. Mirrors Media\Media_Settings_Save_Result exactly (same
 * hand-rolled, directly testable discipline).
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Publishing_Settings_Save_Result {

	const SAVED         = 'publishing_saved';
	const UNAUTHORIZED  = 'publishing_unauthorized';
	const INVALID_NONCE = 'publishing_invalid_nonce';
	const INVALID_MODE  = 'publishing_invalid_mode';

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
