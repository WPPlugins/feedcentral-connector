<?php
/**
 * W16 §16 — the single-Post "retry media localization" admin action. Media-only: uses the
 * existing Media_Materializer directly, never re-runs Article_Materializer, never touches
 * Sync_Cursor_Store/Sync_Lock. Safe to invoke repeatedly (idempotent — Media_Materializer's own
 * URL-identity rules decide whether anything actually changes).
 */

namespace NewsCentralConnector\Media;

use NewsCentralConnector\Sync\Post_Meta_Keys;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Retry_Controller {

	const NONCE_ACTION = 'news_central_connector_media_retry';
	const NONCE_FIELD  = 'news_central_connector_media_retry_nonce';

	const RESULT_UNAUTHORIZED   = 'media_retry_unauthorized';
	const RESULT_INVALID_NONCE  = 'media_retry_invalid_nonce';
	const RESULT_INVALID_POST   = 'media_retry_invalid_post';
	const RESULT_NO_IMAGE       = 'media_retry_no_image';
	const RESULT_DONE           = 'media_retry_done';

	/** @var Media_Materializer */
	private $materializer;

	public function __construct( ?Media_Materializer $materializer = null ) {
		$this->materializer = $materializer ?: new Media_Materializer();
	}

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post() — the nonce plus 'post_id'.
	 * @return string One of the RESULT_* constants.
	 */
	public function retry( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::RESULT_UNAUTHORIZED;
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return self::RESULT_INVALID_NONCE;
		}

		$post_id = isset( $post_data['post_id'] ) && is_scalar( $post_data['post_id'] ) ? absint( $post_data['post_id'] ) : 0;

		// Only a Post this plugin itself materialized (i.e. carries the Article Id identity meta)
		// is eligible — never an arbitrary WordPress Post.
		if ( $post_id <= 0 || '' === (string) get_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, true ) ) {
			return self::RESULT_INVALID_POST;
		}

		// Object-level capability: beyond the site-level gate above, the user must be allowed to edit this specific Post.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::RESULT_UNAUTHORIZED;
		}

		$article_id = (string) get_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, true );
		$image_url  = self::last_known_image_url( $post_id );

		if ( null === $image_url ) {
			return self::RESULT_NO_IMAGE;
		}

		$this->materializer->materialize( $post_id, array( 'articleId' => $article_id, 'imageUrl' => $image_url ) );

		return self::RESULT_DONE;
	}

	/**
	 * Prefers the last-ATTEMPTED url (works even after a failure, which never updates
	 * POST_IMAGE_URL) — falls back to the last-successfully-processed url for a Post
	 * materialized before this field existed.
	 */
	private static function last_known_image_url( $post_id ) {
		$attempted = get_post_meta( $post_id, Media_Meta_Keys::POST_LAST_ATTEMPTED_IMAGE_URL, true );
		if ( is_string( $attempted ) && '' !== $attempted ) {
			return $attempted;
		}
		$processed = get_post_meta( $post_id, Media_Meta_Keys::POST_IMAGE_URL, true );
		return ( is_string( $processed ) && '' !== $processed ) ? $processed : null;
	}
}
