<?php
/**
 * Publishing Policy wave — the three supported first-materialization publishing modes, mapped
 * directly onto native WordPress post_status values. Deliberately no custom post status and no
 * fourth "Scheduled" mode — native WordPress scheduling (post_status=future + a future post_date,
 * set by an editor from the normal Edit Post screen) already covers that case; a FeedCentral
 * article is by definition already-published upstream, so "schedule this for later" is not a
 * first-materialization concept this plugin needs to own.
 */

namespace NewsCentralConnector\Publishing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Publishing_Mode {

	const AUTO_PUBLISH   = 'auto_publish';
	const PENDING_REVIEW = 'pending_review';
	const DRAFT          = 'draft';

	const ALL = array( self::AUTO_PUBLISH, self::PENDING_REVIEW, self::DRAFT );

	private function __construct() {
	}

	public static function is_valid( $mode ) {
		return in_array( $mode, self::ALL, true );
	}

	/**
	 * @param string $mode One of the ALL constants.
	 * @return string The native WordPress post_status to use at first materialization. An
	 *   unrecognized $mode fails safe to the current, already-shipped behavior (publish) rather
	 *   than an unsafe guess — callers are expected to have already validated $mode via
	 *   is_valid(); this is a defensive floor, not the primary validation point.
	 */
	public static function post_status_for( $mode ) {
		switch ( $mode ) {
			case self::PENDING_REVIEW:
				return 'pending';
			case self::DRAFT:
				return 'draft';
			case self::AUTO_PUBLISH:
			default:
				return 'publish';
		}
	}
}
