<?php
/**
 * W16 §14 — the Media admin page's list data source: every real WordPress Post this plugin has
 * ever run media materialization against, bounded and paginated (§14/§23/§24: no unbounded scan,
 * no custom database table — reuses the exact `get_posts()` meta_key/meta_value query shape
 * Article_Materializer/Media_Materializer already rely on, which real WordPress executes as an
 * indexed wp_postmeta join, not an in-memory scan).
 */

namespace NewsCentralConnector\Media;

use NewsCentralConnector\Sync\Post_Meta_Keys;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_List_Query {

	const DEFAULT_PER_PAGE = 20;

	/**
	 * @param int         $page          1-based page number.
	 * @param int         $per_page      Bounded page size — never "all."
	 * @param string|null $status_filter W16 §2 follow-up — an optional exact
	 *   `Media_Materializer::STATUS_*` value to filter to (e.g. "show only issues"). Pushed down
	 *   into the query itself (an exact `meta_value` match — the same shape every other
	 *   meta-keyed lookup in this plugin already uses), never filtered in PHP after a bounded
	 *   fetch, so pagination stays correct at any scale. Null means no filter (current behavior).
	 * @return array{items:array[],page:int,per_page:int,has_more:bool} Each item:
	 *   {post_id:int,post_title:string,image_url:string|null,last_attempted_url:string|null,
	 *   status:string|null,attachment_id:int,manual_override:bool,source_name:string,
	 *   source_url:string}
	 */
	public function page( $page = 1, $per_page = self::DEFAULT_PER_PAGE, $status_filter = null ) {
		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin-only, paginated (per_page+1) list of this plugin's own posts keyed by its own postmeta key; no custom table is used by design.
		$query = array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin-only Media screen, paged (per_page + 1, no_found_rows); the key is the plugin's own per-post media status written on every synced Post, and a custom table would be a disproportionate schema change.
			'meta_key'       => Media_Meta_Keys::POST_MEDIA_STATUS,
			'posts_per_page' => $per_page + 1,
			'offset'         => ( $page - 1 ) * $per_page,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		);
		if ( null !== $status_filter && '' !== $status_filter ) {
			$query['meta_value'] = $status_filter; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Optional admin status filter on the same bounded, paginated query.
		}

		// Fetch one extra id to learn "has more" without a second/expensive count query — the
		// same trick EfArticleFeedStore (Central-side) uses for its own HasMore signal. An
		// explicit 'offset' (computed from the REAL per_page) is used rather than 'paged', since
		// 'paged' combined with a padded posts_per_page (+1) would offset by the wrong step size.
		$ids = get_posts( $query );

		$has_more = count( $ids ) > $per_page;
		$ids      = array_slice( $ids, 0, $per_page );

		$items = array();
		foreach ( $ids as $post_id ) {
			$items[] = $this->row_for( (int) $post_id );
		}

		return array( 'items' => $items, 'page' => $page, 'per_page' => $per_page, 'has_more' => $has_more );
	}

	private function row_for( $post_id ) {
		$post                  = get_post( $post_id );
		$owned_attachment_id   = (int) get_post_meta( $post_id, Media_Meta_Keys::POST_THUMBNAIL_OWNER, true );
		$current_attachment_id = (int) get_post_thumbnail_id( $post_id );

		return array(
			'post_id'             => $post_id,
			'post_title'          => $post ? (string) $post->post_title : '',
			'image_url'           => self::nullable_string( get_post_meta( $post_id, Media_Meta_Keys::POST_IMAGE_URL, true ) ),
			'last_attempted_url'  => self::nullable_string( get_post_meta( $post_id, Media_Meta_Keys::POST_LAST_ATTEMPTED_IMAGE_URL, true ) ),
			'status'              => self::nullable_string( get_post_meta( $post_id, Media_Meta_Keys::POST_MEDIA_STATUS, true ) ),
			'attachment_id'       => $current_attachment_id,
			// §17 — a manual override is: the Post currently HAS a Featured Image, this plugin
			// DID assign one at some point, and the two no longer agree.
			'manual_override'     => ( $current_attachment_id > 0 && $owned_attachment_id > 0 && $current_attachment_id !== $owned_attachment_id ),
			'source_name'         => self::nullable_string( get_post_meta( $post_id, Post_Meta_Keys::SOURCE_NAME, true ) ),
			'source_url'          => self::nullable_string( get_post_meta( $post_id, Post_Meta_Keys::SOURCE_URL, true ) ),
		);
	}

	private static function nullable_string( $value ) {
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}
}
