<?php
/**
 * W16 §4 — a small local cache of the Site's subscription set, written ONLY as a side effect of
 * an already-happening Subscription_Controller save (never a new remote call of its own) so the
 * Overview page can show a subscription count from persisted state (§22: no remote call merely
 * to render an admin page). If this Site has never saved subscriptions since this cache existed,
 * count() is honestly null ("unknown"), never guessed.
 */

namespace NewsCentralConnector\Mapping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Subscription_Snapshot {

	const OPTION_NAME = 'news_central_connector_subscription_snapshot';

	/** @param string[] $category_keys The Site's full subscription set, exactly as just confirmed by Central's own reply to replace_subscriptions(). */
	public function record( array $category_keys, $timestamp ) {
		update_option(
			self::OPTION_NAME,
			array( 'category_keys' => array_values( $category_keys ), 'recorded_at' => (int) $timestamp ),
			false
		);
	}

	/** @return array{category_keys:string[],recorded_at:int}|null Null if never recorded. */
	public function get() {
		$value = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $value ) || ! isset( $value['category_keys'], $value['recorded_at'] ) || ! is_array( $value['category_keys'] ) ) {
			return null;
		}
		return $value;
	}
}
