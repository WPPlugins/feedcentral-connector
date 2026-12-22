<?php
/**
 * Remembers the FeedCentral articles whose WordPress post the site owner deliberately trashed or permanently deleted, so a later sync never silently
 * recreates them. (WordPress "any" post-status lookups do not see trashed posts, so without this record a trashed post was re-created as a duplicate and a
 * permanently deleted one could come back whenever the feed re-delivered the article.)
 *
 * Restoring a post from the trash removes its record. Bounded (oldest records are dropped first once MAX_ENTRIES is reached); the plugin never deletes
 * posts itself, so every record here is a human decision.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Deleted_Article_Store {

	const OPTION_NAME = 'news_central_connector_deleted_articles';
	const MAX_ENTRIES = 2000;

	public function has( $article_id ) {
		$all = $this->all();
		return isset( $all[ self::key( $article_id ) ] );
	}

	public function remember( $article_id, $now ) {
		$all                                 = $this->all();
		$all[ self::key( $article_id ) ]     = (int) $now;
		if ( count( $all ) > self::MAX_ENTRIES ) {
			asort( $all );
			$all = array_slice( $all, count( $all ) - self::MAX_ENTRIES, null, true );
		}
		update_option( self::OPTION_NAME, $all, false );
	}

	/**
	 * Records several article ids in ONE option write (used by the 1.2.0 upgrade routine). An id already recorded keeps its original time.
	 *
	 * @param string[] $article_ids
	 */
	public function remember_many( array $article_ids, $now ) {
		$all = $this->all();
		foreach ( $article_ids as $article_id ) {
			$key = self::key( $article_id );
			if ( '' !== $key && ! isset( $all[ $key ] ) ) {
				$all[ $key ] = (int) $now;
			}
		}
		if ( count( $all ) > self::MAX_ENTRIES ) {
			asort( $all );
			$all = array_slice( $all, count( $all ) - self::MAX_ENTRIES, null, true );
		}
		if ( ! empty( $all ) ) {
			update_option( self::OPTION_NAME, $all, false );
		}
	}

	public function forget( $article_id ) {
		$all = $this->all();
		unset( $all[ self::key( $article_id ) ] );
		if ( empty( $all ) ) {
			delete_option( self::OPTION_NAME );
			return;
		}
		update_option( self::OPTION_NAME, $all, false );
	}

	/** @return array<string,int> */
	private function all() {
		$value = get_option( self::OPTION_NAME, array() );
		return is_array( $value ) ? $value : array();
	}

	/** Central ids are Guids with unpredictable case/dashes: compare on a normalized form. */
	private static function key( $article_id ) {
		return strtolower( str_replace( '-', '', (string) $article_id ) );
	}
}
