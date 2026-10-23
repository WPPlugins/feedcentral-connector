<?php
/**
 * W31 — the single-Post "mark reviewed / needs review" admin action. Writes ONLY the local
 * Rights_Evidence_Meta_Keys::POST_REVIEWED postmeta — never a Central call, never a mutation of
 * anything Central considers evidence. This is deliberately a Site-LOCAL operator tracking flag,
 * not a legal determination and not shared with any other Site: a human on THIS site
 * acknowledging they have looked at the evidence for THIS site's own Post, nothing more. See
 * Rights_Evidence_Meta_Keys::POST_REVIEWED's own doc comment for the boundary this must never
 * cross.
 */

namespace NewsCentralConnector\RightsEvidence;

use NewsCentralConnector\Sync\Post_Meta_Keys;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Rights_Evidence_Review_Controller {

	const NONCE_ACTION = 'news_central_connector_rights_evidence_review';
	const NONCE_FIELD  = 'news_central_connector_rights_evidence_review_nonce';

	const RESULT_UNAUTHORIZED  = 'rights_evidence_review_unauthorized';
	const RESULT_INVALID_NONCE = 'rights_evidence_review_invalid_nonce';
	const RESULT_INVALID_POST  = 'rights_evidence_review_invalid_post';
	const RESULT_DONE          = 'rights_evidence_review_done';

	/**
	 * @param array<string,mixed> $post_data Unslashed, text-sanitized data from Request_Input::post() — the nonce plus 'post_id' and
	 *   'reviewed' ('1' to mark reviewed, anything else to mark needs-review).
	 * @return string One of the RESULT_* constants.
	 */
	public function set_reviewed( array $post_data ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::RESULT_UNAUTHORIZED;
		}

		$nonce = \NewsCentralConnector\Admin\Request_Input::nonce( $post_data, self::NONCE_FIELD );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return self::RESULT_INVALID_NONCE;
		}

		$post_id = isset( $post_data['post_id'] ) && is_scalar( $post_data['post_id'] ) ? absint( $post_data['post_id'] ) : 0;

		// Only a Post this plugin itself materialized (carries the Article Id identity meta) is
		// eligible — never an arbitrary WordPress Post, same discipline as Media_Retry_Controller.
		if ( $post_id <= 0 || '' === (string) get_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, true ) ) {
			return self::RESULT_INVALID_POST;
		}

		// Object-level capability: beyond the site-level gate above, the user must be allowed to edit this specific Post.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::RESULT_UNAUTHORIZED;
		}

		$reviewed = isset( $post_data['reviewed'] ) && '1' === (string) $post_data['reviewed'];
		update_post_meta( $post_id, Rights_Evidence_Meta_Keys::POST_REVIEWED, $reviewed ? '1' : '' );

		return self::RESULT_DONE;
	}
}
