<?php
/**
 * A network-level failure — timeout, DNS resolution failure, connection
 * refused. Distinct from any real HTTP response, however unexpected its
 * status code.
 */

namespace NewsCentralConnector\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Http_Transport_Exception extends \RuntimeException {
}
