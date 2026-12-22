<?php
/**
 * Articles Central already delivered (and, where a quota applies, already charged) that the Connector could not publish yet only because their topic has no
 * usable WordPress category mapping. Before this store such an article failed its page, so the cursor could not advance and ONE unmapped topic stalled every
 * later article behind it (found by the Tier-1 acceptance lab). Now the page advances; the article is parked here, and re-read from the page cursor it was
 * delivered on as soon as a mapping that covers its topic exists (Sync_Controller::recover_held()).
 *
 * Bounded: at most MAX_HELD articles. When full, a further unmapped article is NOT parked (add() returns false) and the caller keeps the old safe behaviour
 * (the page fails, the cursor holds) - so nothing is ever dropped silently.
 *
 * Stores only identifiers: article id, its topic keys, and the OPAQUE cursor of the feed page it arrived on (never parsed - it is replayed verbatim).
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Held_Article_Store {

	const OPTION_NAME = 'news_central_connector_held_articles';
	const MAX_HELD    = 200;

	/** @return array<string,array{keys:string[],cursor:string|null,since:int}> keyed by Central article id */
	public function all() {
		$value = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $value ) ) {
			return array();
		}
		$clean = array();
		foreach ( $value as $article_id => $row ) {
			if ( ! is_string( $article_id ) || ! is_array( $row ) ) {
				continue;
			}
			$clean[ $article_id ] = array(
				'keys'   => isset( $row['keys'] ) && is_array( $row['keys'] ) ? array_values( array_filter( $row['keys'], 'is_string' ) ) : array(),
				'cursor' => isset( $row['cursor'] ) && is_string( $row['cursor'] ) && '' !== $row['cursor'] ? $row['cursor'] : null,
				'since'  => isset( $row['since'] ) ? (int) $row['since'] : 0,
			);
		}
		return $clean;
	}

	public function count() {
		return count( $this->all() );
	}

	/**
	 * Parks (or refreshes) an article. Returns false only when the store is full and this article is not already parked.
	 *
	 * @param string[]    $keys   Central topic keys of the article.
	 * @param string|null $cursor The cursor used to request the page that contained it (null = start of feed).
	 */
	public function add( $article_id, array $keys, $cursor, $now ) {
		$all = $this->all();
		if ( ! isset( $all[ $article_id ] ) && count( $all ) >= self::MAX_HELD ) {
			return false;
		}
		$since                = isset( $all[ $article_id ] ) ? $all[ $article_id ]['since'] : (int) $now;
		$all[ $article_id ]   = array(
			'keys'   => array_values( array_unique( array_filter( $keys, 'is_string' ) ) ),
			// Keep the first (earliest) page cursor we ever learned: a refresh from a later re-read must not move the recovery point forward.
			'cursor' => isset( $all[ $article_id ] ) ? $all[ $article_id ]['cursor'] : ( null !== $cursor && '' !== $cursor ? (string) $cursor : null ),
			'since'  => $since,
		);
		$this->save( $all );
		return true;
	}

	/** @param string[] $article_ids */
	public function remove( array $article_ids ) {
		$all = $this->all();
		foreach ( $article_ids as $id ) {
			unset( $all[ $id ] );
		}
		$this->save( $all );
	}

	/** @return array<string,int> topic key => number of parked articles carrying it (a multi-topic article counts under each key). */
	public function counts_by_key() {
		$counts = array();
		foreach ( $this->all() as $row ) {
			foreach ( $row['keys'] as $key ) {
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			}
		}
		ksort( $counts );
		return $counts;
	}

	private function save( array $all ) {
		if ( empty( $all ) ) {
			delete_option( self::OPTION_NAME );
			return;
		}
		update_option( self::OPTION_NAME, $all, false );
	}
}
