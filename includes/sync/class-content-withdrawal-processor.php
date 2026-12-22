<?php
/**
 * FC-F-043 published-content withdrawal (policy: docs/proposals/fc-f-043-wp-revocation-policy.md in the FeedCentral repository).
 *
 * When the rights behind a licensed full article end (expired, revoked, or withdrawn by the origin), FeedCentral withdraws the AI rewrite derived
 * from it. The article feed has no "unpublish": it simply stops sending the article. This class reads Central's separate withdrawal list
 * (GET /api/v1/content-withdrawals) and moves the FeedCentral post of each listed article to the WordPress Trash, so the derived text leaves the
 * public site. Rights take precedence over editorial ownership here — the ONE exception to "sync never changes post_status" (Article_Materializer):
 * the post is trashed even if an editor changed it since, because an edited rewrite still carries the withdrawn substance. Trash (not permanent
 * deletion) keeps it recoverable by the site owner, and WordPress empties the Trash on its own schedule (EMPTY_TRASH_DAYS, 30 by default),
 * which also removes its revisions. The article is remembered as removed (Deleted_Article_Store), so a later feed update never recreates it.
 *
 * Only posts carrying this plugin's own article-id meta are ever touched, and only ids Central listed; Central lists first-party (licensed
 * full-content) articles only, never a GNews/NewsData article. Idempotent: a post already in the Trash, permanently deleted, or never created is a
 * no-op. The withdrawal cursor advances only after every item of a page reached a terminal state; a failed trash keeps the page for the next run.
 */

namespace NewsCentralConnector\Sync;

use NewsCentralConnector\Api\Central_Client;
use NewsCentralConnector\Api\Central_Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Content_Withdrawal_Processor {

	/** Stored cursor of GET /api/v1/content-withdrawals (opaque, verbatim from Central). */
	const OPTION_NAME = 'news_central_connector_withdrawal_cursor';

	const PAGE_SIZE = 100;

	/** Bounded work per sync run; the rest continues on the next run from the stored cursor. */
	const MAX_PAGES_PER_RUN = 5;

	/** @var Deleted_Article_Store */
	private $deleted_articles;

	public function __construct( ?Deleted_Article_Store $deleted_articles = null ) {
		$this->deleted_articles = $deleted_articles ?: new Deleted_Article_Store();
	}

	/**
	 * @param callable $still_locked Returns false once this run lost the sync lock (then nothing more is touched).
	 * @return array{trashed:int,already_gone:int,failed:int,available:bool} available=false when Central does not offer the list (older server,
	 *   error, no permission): nothing was changed and the next run retries.
	 */
	public function process( Central_Client $client, $now, callable $still_locked ) {
		$counts = array( 'trashed' => 0, 'already_gone' => 0, 'failed' => 0, 'available' => true );
		$cursor = $this->cursor();

		for ( $page_index = 0; $page_index < self::MAX_PAGES_PER_RUN; $page_index++ ) {
			$result = $client->content_withdrawals( $cursor, self::PAGE_SIZE );
			if ( Central_Result::WITHDRAWALS_LOADED !== $result->outcome() ) {
				$counts['available'] = false;
				return $counts;
			}

			$page        = $result->withdrawals_page();
			$page_failed = false;
			foreach ( $page['items'] as $item ) {
				if ( ! $still_locked() ) {
					return $counts; // never touch anything without the lock; the cursor stays where it was.
				}
				$outcome = $this->withdraw( (string) $item['articleId'], $now );
				++$counts[ $outcome ];
				if ( 'failed' === $outcome ) {
					$page_failed = true;
				}
			}

			if ( $page_failed ) {
				return $counts; // replay this page next run (idempotent).
			}

			if ( null !== $page['nextCursor'] && '' !== $page['nextCursor'] ) {
				$cursor = $page['nextCursor'];
				update_option( self::OPTION_NAME, $cursor, false );
			}

			if ( ! $page['hasMore'] || empty( $page['items'] ) ) {
				return $counts;
			}
		}

		return $counts;
	}

	/** @return string|null */
	public function cursor() {
		$value = get_option( self::OPTION_NAME, null );
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/** @return string 'trashed' | 'already_gone' | 'failed' */
	private function withdraw( $article_id, $now ) {
		if ( '' === $article_id ) {
			return 'already_gone';
		}

		$this->deleted_articles->remember( $article_id, $now ); // never recreated by a later feed update, whatever happens below.

		$found = false;
		foreach ( $this->post_ids( $article_id ) as $post_id ) { // every duplicate, if one ever existed
			$post = get_post( $post_id );
			if ( ! $post || 'trash' === $post->post_status ) {
				continue;
			}
			$found = true;
			update_post_meta( $post_id, Post_Meta_Keys::RIGHTS_WITHDRAWN_AT, gmdate( 'c', (int) $now ) );
			$trashed = wp_trash_post( $post_id );
			if ( ! $trashed ) {
				return 'failed';
			}
		}

		return $found ? 'trashed' : 'already_gone';
	}

	/** @return int[] */
	private function post_ids( $article_id ) {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Same idempotency lookup as Article_Materializer (FeedCentral's article id meta), bounded.
		$ids = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'meta_key'       => Post_Meta_Keys::ARTICLE_ID,
				'meta_value'     => $article_id,
				'posts_per_page' => 10,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}
}
