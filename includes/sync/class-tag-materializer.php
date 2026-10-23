<?php
/**
 * Complete WordPress Article wave — turns one Central feed item's normalized `tags` array into
 * real WordPress `post_tag` taxonomy term relationships. This is the ONLY class in the plugin
 * that calls `wp_insert_term()`/`wp_set_object_terms()`/`wp_remove_object_terms()` (mirrors
 * Article_Materializer's/Media_Materializer's own "one class, one responsibility" discipline).
 *
 * Subordinate to Article materialization (same discipline as Media_Materializer, §32 in that
 * class's own doc comment): called ONLY after Article_Materializer has already reached a durable
 * terminal state for the Post. A tag-assignment failure is ALWAYS best-effort — never escalated
 * into a failure that would block Sync_Controller's page-cursor advance, and never corrupts an
 * already-assigned tag relationship. A malformed/failed individual term is skipped, never fatal
 * to the whole materialization (owner decision §29).
 *
 * Ownership model (mirrors Media_Materializer's POST_THUMBNAIL_OWNER pattern, applied to a SET):
 * Post_Meta_Keys::TAG_TERM_IDS records exactly which post_tag term IDs THIS plugin itself last
 * assigned. On resync, only a term ID present in that previously-owned set may ever be removed —
 * an admin's own manually-added tag (never recorded there) is never touched, matching the same
 * "never destructively alter unrelated taxonomy state" rule §9 of the governing task requires.
 *
 * Existing-tag reuse (§27): `term_exists()` is WordPress's own case-insensitive/normalized
 * lookup — "Apple", "apple", "APPLE" all resolve to the SAME term via WordPress's own taxonomy
 * behavior, never three independent terms merely because Central's own normalization differs
 * from an existing site term's exact casing.
 */

namespace NewsCentralConnector\Sync;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Tag_Materializer {

	const TAXONOMY = 'post_tag';

	/** Defense-in-depth mirror of the SAME bound News.Application.AiContent.ArticleTagPolicy.MaxTagCount already enforces server-side — never an independently-chosen number (same discipline as Article_Materializer::MIN_ARTICLE_WORD_COUNT). */
	const MAX_TAGS = 8;

	/** Defense-in-depth mirror of ArticleTagPolicy.MaxTagLength. */
	const MAX_TAG_LENGTH = 40;

	/**
	 * @param int                 $post_id The Post Article_Materializer has already durably created/updated.
	 * @param array<string,mixed> $item    The same decoded Central feed item Article_Materializer received.
	 * @return array{status:string,term_ids:int[]}
	 */
	public function materialize( $post_id, array $item ) {
		if ( ! isset( $item['tags'] ) || ! is_array( $item['tags'] ) ) {
			// Central genuinely omitted the field (an older Central build, or the field simply
			// was not part of this response) — absence is never a deletion mandate, same
			// discipline Media_Materializer already applies to a missing imageUrl.
			return array( 'status' => 'not_provided', 'term_ids' => array() );
		}

		$sanitized = $this->sanitize_incoming_tags( $item['tags'] );

		$target_ids = array();
		foreach ( $sanitized as $tag_name ) {
			$term_id = $this->find_or_create_term( $tag_name );
			if ( null !== $term_id ) {
				$target_ids[] = $term_id;
			}
		}
		$target_ids = array_values( array_unique( $target_ids ) );

		$previously_owned_ids = $this->owned_term_ids( $post_id );

		// Add every target term without touching anything already on the Post that this plugin
		// does not own (append = true — WordPress-native additive assignment, never destructive).
		if ( ! empty( $target_ids ) ) {
			wp_set_object_terms( $post_id, $target_ids, self::TAXONOMY, true );
		}

		// Remove only what THIS plugin previously owned and is no longer in the new target set —
		// an admin-added tag was never in $previously_owned_ids, so it is structurally
		// unreachable here.
		$to_remove = array_values( array_diff( $previously_owned_ids, $target_ids ) );
		if ( ! empty( $to_remove ) ) {
			wp_remove_object_terms( $post_id, $to_remove, self::TAXONOMY );
		}

		update_post_meta( $post_id, Post_Meta_Keys::TAG_TERM_IDS, wp_json_encode( $target_ids ) );

		return array( 'status' => 'materialized', 'term_ids' => $target_ids );
	}

	/**
	 * Defense-in-depth mirror of the authoritative Central-side ArticleTagPolicy — Central is the
	 * real, primary sanitization boundary (this codebase's own single-source-of-truth discipline,
	 * same as MIN_ARTICLE_WORD_COUNT's own doc comment), but a malformed/hostile feed response
	 * must never corrupt this Post's taxonomy either. Never throws — an invalid entry is simply
	 * dropped.
	 *
	 * @param mixed[] $raw_tags
	 * @return string[]
	 */
	private function sanitize_incoming_tags( array $raw_tags ) {
		$seen   = array();
		$result = array();

		foreach ( $raw_tags as $raw ) {
			if ( count( $result ) >= self::MAX_TAGS ) {
				break;
			}
			if ( ! is_string( $raw ) ) {
				continue;
			}

			$cleaned = trim( wp_strip_all_tags( $raw ) );
			$cleaned = preg_replace( '/\s+/', ' ', $cleaned );

			if ( '' === $cleaned || mb_strlen( $cleaned ) > self::MAX_TAG_LENGTH ) {
				continue;
			}

			$key = mb_strtolower( $cleaned );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$result[] = $cleaned;
		}

		return $result;
	}

	/** @return int|null WordPress term_exists() semantics: reuse an existing term (case/whitespace-normalized by WordPress core itself), otherwise create one via wp_insert_term(). Never throws — a WP_Error from either call is treated as "could not resolve this one tag," skipped, never fatal to the rest. */
	private function find_or_create_term( $tag_name ) {
		$existing = term_exists( $tag_name, self::TAXONOMY );
		if ( is_array( $existing ) && isset( $existing['term_id'] ) ) {
			return (int) $existing['term_id'];
		}

		$created = wp_insert_term( $tag_name, self::TAXONOMY );
		if ( is_wp_error( $created ) ) {
			// term_exists() itself can race with a concurrent insert (another process/request
			// creating the identical term between our lookup and our insert) — WordPress reports
			// this as a 'term_exists' WP_Error carrying the winning term's id; recover it rather
			// than dropping a perfectly valid, now-existing tag.
			$error_data = $created->get_error_data( 'term_exists' );
			if ( is_numeric( $error_data ) ) {
				return (int) $error_data;
			}
			return null;
		}

		return isset( $created['term_id'] ) ? (int) $created['term_id'] : null;
	}

	/** @return int[] */
	private function owned_term_ids( $post_id ) {
		$stored = get_post_meta( $post_id, Post_Meta_Keys::TAG_TERM_IDS, true );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return array();
		}

		$decoded = json_decode( $stored, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'intval', $decoded ) ) );
	}
}
