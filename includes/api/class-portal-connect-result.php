<?php
/**
 * Wave 2 — the outcome of redeeming a one-click connection authorization code against the
 * FeedCentral Portal, translated into categories the Setup wizard can safely render — never the
 * raw response body. Mirrors Central_Result's own outcome-string shape, but deliberately its own
 * class: this call talks to the Portal's connection-redemption endpoint, not the Consumer API
 * Central_Client wraps, and has a distinct, smaller outcome vocabulary.
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Portal_Connect_Result {

	const REDEEMED    = 'redeemed';
	const NOT_FOUND    = 'not_found';
	const ALREADY_USED = 'already_used';
	const EXPIRED       = 'expired';
	const UNAVAILABLE   = 'unavailable';
	const MALFORMED_RESPONSE = 'malformed_response';

	/** @var string One of the class constants above. */
	private $outcome;

	/** @var string|null Only for REDEEMED. */
	private $credential;

	/** @var string|null Only for REDEEMED. */
	private $site_id;

	private function __construct( $outcome, $credential = null, $site_id = null ) {
		$this->outcome    = $outcome;
		$this->credential = $credential;
		$this->site_id    = $site_id;
	}

	public static function redeemed( $credential, $site_id ) {
		return new self( self::REDEEMED, $credential, $site_id );
	}

	public static function not_found() {
		return new self( self::NOT_FOUND );
	}

	public static function already_used() {
		return new self( self::ALREADY_USED );
	}

	public static function expired() {
		return new self( self::EXPIRED );
	}

	public static function unavailable() {
		return new self( self::UNAVAILABLE );
	}

	public static function malformed_response() {
		return new self( self::MALFORMED_RESPONSE );
	}

	public function outcome() {
		return $this->outcome;
	}

	public function is_success() {
		return self::REDEEMED === $this->outcome;
	}

	public function credential() {
		return $this->credential;
	}

	public function site_id() {
		return $this->site_id;
	}
}
