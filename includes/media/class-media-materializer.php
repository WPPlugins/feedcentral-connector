<?php
/**
 * W15 — turns one Article's `imageUrl` into either an external reference or a real, idempotent
 * WordPress Media Library attachment + Featured Image. This is the ONLY class in the plugin
 * that calls `wp_insert_attachment()`/`wp_upload_bits()`/`set_post_thumbnail()` (mirrors
 * Article_Materializer's own "one class, one responsibility" discipline from W14).
 *
 * §32 — subordinate to Article materialization: this class is called ONLY after
 * Article_Materializer has already reached a durable terminal state for the Post (a stable
 * PostId exists). Its own outcome is a best-effort status, NEVER escalated into a failure that
 * would block Sync_Controller's page-cursor advance (§18, the locked invariant) — every
 * `materialize()` call always returns a status, never throws, and every failure path degrades
 * (falls back to "no attachment this run," never touches an existing valid Featured Image).
 *
 * §16 — identity is the source image URL itself (`Media_Meta_Keys::ATTACHMENT_SOURCE_URL`), so
 * two different Articles that happen to reference the exact same photo reuse one attachment
 * rather than downloading duplicate bytes.
 */

namespace NewsCentralConnector\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Materializer {

	/** No download attempted (or attempted only after mode is checked) — the image is referenced as an external URL, no attachment created. */
	const STATUS_EXTERNAL = 'external';
	/** A real attachment was created or reused AND successfully assigned as the Featured Image this run. */
	const STATUS_LOCALIZED = 'localized';
	/** The image URL is identical to what was already successfully processed — a genuine no-op. */
	const STATUS_UNCHANGED = 'unchanged';
	/** The Article currently has no image at all — a valid, terminal state, not a failure. */
	const STATUS_NO_IMAGE = 'no_image';
	/** Localization was attempted (download/type-validation/attachment-creation) and failed — degrades gracefully, a prior valid Featured Image (if any) is left untouched. Retried on a future sync automatically (the URL is deliberately NOT recorded as processed). */
	const STATUS_UNAVAILABLE = 'unavailable';
	/** The image URL itself failed Media_Url_Validator — never attempted at all. */
	const STATUS_REJECTED = 'rejected';
	/** A new/changed image was successfully localized, but the CURRENT Featured Image was manually changed by an admin since this plugin's last assignment — preserved, not overwritten. */
	const STATUS_PRESERVED = 'preserved';
	/**
	 * ROLLOUT READINESS WAVE follow-up — Central's feed explicitly reported `imageMode:
	 * "suppressed"` (the Site's own SiteImagePreference::None choice, NOT ordinary/legacy image
	 * absence — see materialize()'s own explicit-suppression branch and Central's
	 * ImageMode.Suppressed doc comment). The CURRENT Featured Image association was cleared IF
	 * this plugin owned it; a manually-assigned one is always left untouched. The underlying
	 * attachment (if any) is NEVER deleted — only the post's own thumbnail association/ownership
	 * metadata — so it remains available for reuse the moment the Site's preference changes again.
	 * A valid, deliberate, non-error terminal state — never flagged as an issue in the admin list.
	 */
	const STATUS_SUPPRESSED = 'suppressed';

	/** @var Media_Settings */
	private $settings;

	/** @var Media_Downloader */
	private $downloader;

	public function __construct( ?Media_Settings $settings = null, ?Media_Downloader $downloader = null ) {
		$this->settings   = $settings ?: new Media_Settings();
		$this->downloader = $downloader ?: new Media_Downloader();
	}

	/**
	 * @param int                 $post_id The Post Article_Materializer has already durably created/updated.
	 * @param array<string,mixed> $item    The same decoded Central feed item Article_Materializer received.
	 * @return array{status:string,attachment_id:int|null,detail:string|null}
	 */
	public function materialize( $post_id, array $item ) {
		$article_id = isset( $item['articleId'] ) ? (string) $item['articleId'] : '';

		// ROLLOUT READINESS WAVE follow-up — checked BEFORE anything else, and before
		// extract_image_url()/§22's own ordinary-absence handling below. "suppressed" is an
		// EXPLICIT, positive signal from Central (SiteImagePreference::None) that this Site's own
		// preference requires no Featured Image, regardless of what source/AI image data might
		// otherwise exist — the one case safe to act on destructively. Any other value (including
		// an older Central response with no `imageMode` key at all, or the ordinary "none") falls
		// through unchanged to the exact pre-existing §22 behavior below — an ambiguous/legacy
		// absence is NEVER treated as a suppression signal, so a missing/old field can never
		// accidentally clear a Featured Image.
		if ( isset( $item['imageMode'] ) && 'suppressed' === $item['imageMode'] ) {
			return $this->suppress_featured_image( $post_id );
		}

		$image_url  = self::extract_image_url( $item );
		$stored_url = self::stored_image_url( $post_id );

		if ( null === $image_url ) {
			// §22 — a later feed response with no image never clears a prior valid Featured
			// Image; provider/Central absence is never a deletion mandate. This is the ORDINARY/
			// AMBIGUOUS absence path only — explicit suppression is handled above, before this
			// point is ever reached.
			$status = ( null === $stored_url ) ? self::STATUS_NO_IMAGE : self::STATUS_UNCHANGED;
			return $this->finish( $post_id, $status, $this->current_owned_attachment( $post_id ), null, false, null );
		}

		if ( $image_url === $stored_url ) {
			// §15 — same article + same image replay: no-op.
			return $this->finish( $post_id, self::STATUS_UNCHANGED, $this->current_owned_attachment( $post_id ), null, false, $image_url );
		}

		// New, changed, or first-ever image for this Post (§17/§21 are the same code path here —
		// "arrived later" is simply the case where $stored_url was null).
		if ( ! Media_Url_Validator::is_safe( $image_url ) ) {
			return $this->finish( $post_id, self::STATUS_REJECTED, $this->current_owned_attachment( $post_id ), 'unsafe_url', false, $image_url );
		}

		if ( ! $this->settings->is_localized_enabled() ) {
			// §7 — External mode: store the reference only. No download, no attachment, no
			// fabricated _thumbnail_id, no post_content injection (media and content stay
			// separate concerns).
			return $this->finish( $post_id, self::STATUS_EXTERNAL, null, null, true, $image_url );
		}

		return $this->materialize_localized( $post_id, $article_id, $image_url );
	}

	private function materialize_localized( $post_id, $article_id, $image_url ) {
		$attachment_id = $this->find_or_create_attachment( $article_id, $image_url );
		if ( null === $attachment_id ) {
			// §17/§20 — do not record the URL as PROCESSED (POST_IMAGE_URL stays untouched, so a
			// future sync retries it automatically); the URL is still recorded as the last
			// ATTEMPTED one (W16 §16 — a single-Post admin retry action needs it).
			return $this->finish( $post_id, self::STATUS_UNAVAILABLE, $this->current_owned_attachment( $post_id ), 'localization_failed', false, $image_url );
		}

		$assigned = $this->assign_featured_image_if_owned( $post_id, $attachment_id );
		$status   = $assigned ? self::STATUS_LOCALIZED : self::STATUS_PRESERVED;

		return $this->finish( $post_id, $status, $attachment_id, $assigned ? null : 'manual_featured_image_preserved', true, $image_url );
	}

	/**
	 * ROLLOUT READINESS WAVE follow-up — clears the CURRENT Featured Image association only if
	 * this plugin itself owns it (the exact same ownership check assign_featured_image_if_owned()
	 * already applies before ASSIGNING one, applied here in reverse before REMOVING one) — a
	 * manually/admin-assigned Featured Image this plugin does not own is always left completely
	 * untouched. NEVER deletes the underlying attachment post — only the post's own
	 * `_thumbnail_id`/ownership metadata — so a previously-downloaded Source or AI attachment
	 * remains in the Media Library, fully available for reuse the instant the Site's preference
	 * changes again (find_or_create_attachment()'s §16 dedup-by-source-URL reuse operates at the
	 * ATTACHMENT level, entirely independent of this POST-level clearing). Idempotent — a repeat
	 * call when already clear is a no-op. Mode-independent: also correctly clears the
	 * External-mode reference (POST_IMAGE_URL/POST_MEDIA_STATUS, via the same finish() call every
	 * other branch uses) for a Site that has no WordPress-native `_thumbnail_id` at all.
	 */
	private function suppress_featured_image( $post_id ) {
		$current_thumbnail_id = (int) get_post_thumbnail_id( $post_id );
		$owned_id              = (int) get_post_meta( $post_id, Media_Meta_Keys::POST_THUMBNAIL_OWNER, true );

		if ( $current_thumbnail_id > 0 && $current_thumbnail_id === $owned_id ) {
			delete_post_thumbnail( $post_id );
			delete_post_meta( $post_id, Media_Meta_Keys::POST_THUMBNAIL_OWNER );
		}
		// else: either already clear, or a manually-assigned Featured Image this plugin does not
		// own — left completely untouched either way, same discipline as
		// assign_featured_image_if_owned()'s own conflict detection.

		// record_url=true with a null $image_url clears POST_IMAGE_URL to '' (finish()'s own
		// (string) cast) — this post genuinely shows no image now, unlike the ordinary-absence
		// branch above, which deliberately preserves it. POST_LAST_ATTEMPTED_IMAGE_URL is left
		// untouched (finish() only ever sets it for a non-null $image_url) — nothing was attempted
		// this round.
		return $this->finish( $post_id, self::STATUS_SUPPRESSED, null, null, true, null );
	}

	/** §16 — reuse an existing plugin-created attachment for the same source URL before ever downloading anything. */
	private function find_or_create_attachment( $article_id, $image_url ) {
		$existing = $this->find_attachment_by_source_url( $image_url );
		if ( null !== $existing ) {
			return $existing;
		}

		$download = $this->downloader->download( $image_url );
		if ( ! $download['ok'] ) {
			return null;
		}

		$type = Media_Type_Validator::validate( $download['body'] );
		if ( ! $type['ok'] ) {
			return null;
		}

		return $this->create_attachment( $article_id, $image_url, $download['body'], $type['mime'] );
	}

	private function find_attachment_by_source_url( $image_url ) {
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Dedup lookup: exactly one attachment (posts_per_page 1) by its recorded source URL, so an image is never downloaded twice; the plugin deliberately has no custom table.
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => Media_Meta_Keys::ATTACHMENT_SOURCE_URL,
				'meta_value'     => $image_url,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		return ! empty( $ids ) ? (int) $ids[0] : null;
	}

	/** Uses WordPress-native primitives throughout (§8/§31) — wp_upload_bits() for safe on-disk placement, wp_insert_attachment()/wp_generate_attachment_metadata() for the real attachment row, never a hand-rolled upload path. */
	private function create_attachment( $article_id, $image_url, $bytes, $mime ) {
		$filename = self::filename_for( $image_url, $mime );
		$upload   = wp_upload_bits( $filename, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			return null;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => sanitize_file_name( basename( $upload['file'] ) ),
				'post_status'    => 'inherit',
				'post_content'   => '',
			),
			$upload['file']
		);

		if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
			return null;
		}

		// wp_generate_attachment_metadata() lives in wp-admin/includes/image.php, which WordPress
		// only autoloads inside wp-admin — NOT during WP-Cron or WP-CLI, both real execution
		// contexts for this module (§34/§39: "cron/non-admin path can execute Media module"). The
		// standard WordPress-native fix (used throughout core and Core-adjacent code that creates
		// attachments outside wp-admin) is to load it on demand.
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/image.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( function_exists( 'wp_generate_attachment_metadata' ) ) {
			$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		update_post_meta( $attachment_id, Media_Meta_Keys::ATTACHMENT_SOURCE_URL, $image_url );
		update_post_meta( $attachment_id, Media_Meta_Keys::ATTACHMENT_FIRST_ARTICLE_ID, $article_id );

		return (int) $attachment_id;
	}

	/**
	 * §23/§24 — idempotent, ownership-aware assignment. Only overwrites the Featured Image if
	 * the CURRENT one is either unset or still the attachment this plugin itself last assigned;
	 * an admin's manual change is detected and preserved, never silently clobbered.
	 */
	private function assign_featured_image_if_owned( $post_id, $attachment_id ) {
		$current_thumbnail_id = (int) get_post_thumbnail_id( $post_id );
		$owned_id             = (int) get_post_meta( $post_id, Media_Meta_Keys::POST_THUMBNAIL_OWNER, true );

		if ( $current_thumbnail_id > 0 && $current_thumbnail_id !== $owned_id ) {
			return false;
		}

		if ( $current_thumbnail_id === $attachment_id ) {
			return true; // already correct — idempotent no-op.
		}

		set_post_thumbnail( $post_id, $attachment_id );
		update_post_meta( $post_id, Media_Meta_Keys::POST_THUMBNAIL_OWNER, $attachment_id );
		return true;
	}

	private function current_owned_attachment( $post_id ) {
		$owned = (int) get_post_meta( $post_id, Media_Meta_Keys::POST_THUMBNAIL_OWNER, true );
		return $owned > 0 ? $owned : null;
	}

	private static function stored_image_url( $post_id ) {
		$value = get_post_meta( $post_id, Media_Meta_Keys::POST_IMAGE_URL, true );
		return ( is_string( $value ) && '' !== $value ) ? $value : null;
	}

	/**
	 * W21 §31/§39-style discipline (mirrors Article_Materializer::sanitized_title's own
	 * effective-first, canonical-fallback rule exactly): prefers Central's already-resolved
	 * `effectiveImageUrl` (source-provider image when present, else Central's own AI-generated
	 * image, else null — see EfArticleFeedStore's own doc comment for the fallback-ordering
	 * decision) over the legacy `imageUrl` field. `effectiveImageUrl` already equals `imageUrl`
	 * whenever no generated image applies (Central's own fallback rule), so this is never a
	 * behavior change for an Article that has its own source image; it only starts rendering a
	 * generated image once Central actually supplies one. Falls back to `imageUrl` only for
	 * defense against an older/non-compliant Central response that omitted the newer field
	 * despite Central_Client's required-field check.
	 */
	private static function extract_image_url( array $item ) {
		if ( isset( $item['effectiveImageUrl'] ) && is_string( $item['effectiveImageUrl'] ) ) {
			$trimmed = trim( $item['effectiveImageUrl'] );
			if ( '' !== $trimmed ) {
				return $trimmed;
			}
			return null;
		}

		if ( ! isset( $item['imageUrl'] ) || ! is_string( $item['imageUrl'] ) ) {
			return null;
		}
		$trimmed = trim( $item['imageUrl'] );
		return '' !== $trimmed ? $trimmed : null;
	}

	/** §11 — the URL's own extension is cosmetic only (never trusted for type decisions, see Media_Type_Validator); this derives a real one from the VALIDATED mime so WordPress's own filetype checks stay consistent with actual content. */
	private static function filename_for( $image_url, $mime ) {
		$path     = wp_parse_url( $image_url, PHP_URL_PATH );
		$basename = $path ? sanitize_file_name( basename( $path ) ) : '';
		if ( '' === $basename || false === strpos( $basename, '.' ) ) {
			$basename = 'news-central-media-' . substr( md5( $image_url ), 0, 16 ) . self::extension_for_mime( $mime );
		}
		return $basename;
	}

	private static function extension_for_mime( $mime ) {
		switch ( $mime ) {
			case 'image/jpeg':
				return '.jpg';
			case 'image/png':
				return '.png';
			case 'image/gif':
				return '.gif';
			case 'image/webp':
				return '.webp';
			default:
				return '.img';
		}
	}

	private function finish( $post_id, $status, $attachment_id, $detail, $record_url, $image_url ) {
		if ( $record_url ) {
			update_post_meta( $post_id, Media_Meta_Keys::POST_IMAGE_URL, (string) $image_url );
		}
		// W16 §16 — recorded independently of $record_url/outcome (whenever a URL was genuinely
		// attempted at all), so a single-Post retry action always knows what to retry, including
		// after a failure that deliberately does NOT update POST_IMAGE_URL.
		if ( null !== $image_url ) {
			update_post_meta( $post_id, Media_Meta_Keys::POST_LAST_ATTEMPTED_IMAGE_URL, (string) $image_url );
		}
		update_post_meta( $post_id, Media_Meta_Keys::POST_MEDIA_STATUS, $status );

		return array( 'status' => $status, 'attachment_id' => $attachment_id, 'detail' => $detail );
	}
}
