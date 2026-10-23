<?php
/**
 * A successfully-completed HTTP exchange (any status code — 500 is still a
 * "response," not a transport failure). Deliberately does not retain
 * request headers, so there is no `Authorization` value anywhere in this
 * object for a caller to accidentally log.
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Http_Response {

	/** @var int */
	private $status_code;

	/** @var string */
	private $body;

	/** @var string[] Lower-cased header names to values. */
	private $headers;

	public function __construct( $status_code, $body, array $headers ) {
		$this->status_code = (int) $status_code;
		$this->body        = (string) $body;
		$this->headers     = array_change_key_case( $headers, CASE_LOWER );
	}

	public function status_code() {
		return $this->status_code;
	}

	public function body() {
		return $this->body;
	}

	public function header( $name ) {
		$name = strtolower( $name );
		return isset( $this->headers[ $name ] ) ? $this->headers[ $name ] : null;
	}
}
