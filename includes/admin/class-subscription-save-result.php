<?php
/**
 * Outcome of a topic-selection/category-mapping save attempt — safe to render directly as an
 * admin notice. W13 §23: SAVED_DEGRADED is distinct from SAVED — Central accepted the new
 * subscription set (the authoritative save), but at least one local WordPress category mapping
 * could not be stored; the admin needs to know their selection took effect even though a
 * mapping needs re-checking, not just see a generic success message.
 */

namespace NewsCentralConnector\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Subscription_Save_Result {

	const SAVED           = 'saved';
	const SAVED_DEGRADED  = 'saved_degraded';
	const UNAUTHORIZED    = 'unauthorized';
	const INVALID_NONCE   = 'invalid_nonce';
	const NOT_CONFIGURED  = 'not_configured';
	const CENTRAL_ERROR   = 'central_error';

	/** @var string */
	private $outcome;

	/** @var string|null Only for CENTRAL_ERROR — one of Central_Result's outcome constants, for message rendering. */
	private $central_outcome;

	private function __construct( $outcome, $central_outcome ) {
		$this->outcome         = $outcome;
		$this->central_outcome = $central_outcome;
	}

	public static function saved() {
		return new self( self::SAVED, null );
	}

	public static function saved_degraded() {
		return new self( self::SAVED_DEGRADED, null );
	}

	public static function unauthorized() {
		return new self( self::UNAUTHORIZED, null );
	}

	public static function invalid_nonce() {
		return new self( self::INVALID_NONCE, null );
	}

	public static function not_configured() {
		return new self( self::NOT_CONFIGURED, null );
	}

	public static function central_error( $central_outcome ) {
		return new self( self::CENTRAL_ERROR, $central_outcome );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function central_outcome() {
		return $this->central_outcome;
	}

	public function is_success() {
		return self::SAVED === $this->outcome || self::SAVED_DEGRADED === $this->outcome;
	}
}
