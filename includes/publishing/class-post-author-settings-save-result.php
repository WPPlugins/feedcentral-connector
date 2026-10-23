<?php
/**
 * Onboarding wave — outcome of a Post-Author-settings-save attempt, safe to render directly as an
 * admin notice. Mirrors Publishing\Publishing_Settings_Save_Result exactly.
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Post_Author_Settings_Save_Result {

	const SAVED         = 'post_author_saved';
	const UNAUTHORIZED  = 'post_author_unauthorized';
	const INVALID_NONCE = 'post_author_invalid_nonce';
	const INVALID_USER  = 'post_author_invalid_user';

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

	public static function invalid_user() {
		return new self( self::INVALID_USER );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function is_success() {
		return self::SAVED === $this->outcome;
	}
}
