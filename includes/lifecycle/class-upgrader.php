<?php
/**
 * Connector 1.2.0 — data upgrade for sites updated in place from 1.1.2 (or earlier).
 *
 * A WordPress plugin update never fires the activation hook, so Activation cannot do this. The
 * routine runs on the next wp-admin load (admin_init) or, at the latest, at the start of the next
 * cron sync, before any article is materialized. It is keyed on Activation::OPTION_SCHEMA_VERSION:
 *
 *   - absent → do nothing (a fresh install: Activation writes the current schema version itself);
 *   - 1      → schema 2: record every FeedCentral post that is in the Trash right now in the
 *              Deleted_Article_Store. 1.1.2 did not record owner deletions, so without this a post the
 *              owner trashed under 1.1.2 would be recreated as a new post when the article is
 *              delivered again (Article_Materializer looks up existing posts with post_status 'any',
 *              which excludes the Trash). Posts permanently deleted under 1.1.2 left no trace and
 *              cannot be recovered here;
 *   - 2      → nothing to do.
 *
 * Settings, the stored credential, category mappings, the sync cursor and the WP-Cron schedule are
 * read by 1.2.0 exactly as 1.1.2 wrote them; no other migration is needed. Idempotent; local only.
 */

namespace NewsCentralConnector\Lifecycle;

use NewsCentralConnector\Sync\Deleted_Article_Store;
use NewsCentralConnector\Sync\Post_Meta_Keys;
use NewsCentralConnector\Version;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Upgrader {

	/** @return bool True when an upgrade step ran. */
	public static function maybe_upgrade() {
		$stored = get_option( Activation::OPTION_SCHEMA_VERSION, false );
		if ( false === $stored ) {
			return false;
		}
		$stored = (int) $stored;
		if ( $stored >= Version::DATA_SCHEMA_VERSION ) {
			return false;
		}

		if ( $stored < 2 ) {
			self::record_trashed_feedcentral_posts();
		}

		update_option( Activation::OPTION_SCHEMA_VERSION, Version::DATA_SCHEMA_VERSION, false );
		return true;
	}

	private static function record_trashed_feedcentral_posts() {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-time upgrade query, bounded by the store's own size limit.
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'trash',
				'meta_key'       => Post_Meta_Keys::ARTICLE_ID,
				'posts_per_page' => Deleted_Article_Store::MAX_ENTRIES,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key

		$article_ids = array();
		foreach ( $ids as $post_id ) {
			$article_id = get_post_meta( (int) $post_id, Post_Meta_Keys::ARTICLE_ID, true );
			if ( is_string( $article_id ) && '' !== $article_id ) {
				$article_ids[] = $article_id;
			}
		}

		if ( ! empty( $article_ids ) ) {
			( new Deleted_Article_Store() )->remember_many( $article_ids, time() );
		}
	}
}
