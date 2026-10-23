<?php
/**
 * W15 — every plugin-owned meta key the media module writes, on both Posts and attachments.
 * Same "one place, no scattered magic strings" discipline as Sync\Post_Meta_Keys.
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Meta_Keys {

	private function __construct() {
	}

	// ---------------------------------------------------------------- Post-level meta

	/** The Central imageUrl value last successfully processed (external-recorded or localized) for this Post — the identity used to detect a changed/late-arriving image without re-fetching anything. Never cleared to null merely because a later feed response has no image (§22). */
	const POST_IMAGE_URL = '_news_central_connector_media_image_url';

	/** The media module's own last outcome for this Post — diagnostic only (§43), never read by Article_Materializer/Sync_Controller. */
	const POST_MEDIA_STATUS = '_news_central_connector_media_status';

	/** The attachment ID this plugin itself last assigned as the featured image — the ownership marker §23/§24's conflict detection compares against the CURRENT featured image. */
	const POST_THUMBNAIL_OWNER = '_news_central_connector_media_thumbnail_owner';

	/** W16 — the imageUrl last ATTEMPTED, regardless of outcome (unlike POST_IMAGE_URL, which only ever records a successfully-processed URL). Exists so a single-Post retry action knows what to retry without needing a fresh Central call. */
	const POST_LAST_ATTEMPTED_IMAGE_URL = '_news_central_connector_media_last_attempted_url';

	// ---------------------------------------------------------------- Attachment-level meta

	/** The identity key: the exact source image URL this attachment was created from — the sole basis for cross-article attachment reuse (§16). Never a provider/article id. */
	const ATTACHMENT_SOURCE_URL = '_news_central_connector_media_source_url';

	/** Provenance only — the Central Article Id that FIRST caused this attachment to be created. Never used for identity or ownership — multiple articles may legitimately share one attachment (§16). */
	const ATTACHMENT_FIRST_ARTICLE_ID = '_news_central_connector_media_first_article_id';
}
