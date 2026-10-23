<?php
/**
 * Outcome of a settings-save attempt — safe to render directly as an admin notice.
 */

namespace NewsCentralConnector\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings_Save_Result {

	const SAVED                       = 'saved';
	const UNAUTHORIZED                = 'unauthorized';
	const INVALID_NONCE               = 'invalid_nonce';
	const INVALID_URL                 = 'invalid_url';
	const CREDENTIAL_EXTERNALLY_MANAGED = 'credential_externally_managed';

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

	public static function invalid_url() {
		return new self( self::INVALID_URL );
	}

	public static function credential_externally_managed() {
		return new self( self::CREDENTIAL_EXTERNALLY_MANAGED );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function is_success() {
		return self::SAVED === $this->outcome;
	}
}
