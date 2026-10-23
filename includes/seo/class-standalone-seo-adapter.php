<?php
namespace NewsCentralConnector\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO-F (owner decision, LOCKED — see DECISIONS.md "Standalone WordPress SEO Gap Closed") — the
 * no-SEO-plugin fallback. Before this wave, `Post_Meta_Keys::SEO_TITLE_SUGGESTION`/
 * `SEO_DESCRIPTION_SUGGESTION` were computed and persisted (Automatic SEO Pipeline wave) but only
 * ever surfaced through one of the four adapter classes in this directory — with none of Yoast/
 * Rank Math/AIOSEO/SEOPress active, the generated SEO title/description existed in the database
 * but never reached the public page at all. The owner's explicit contract: FeedCentral SEO must
 * work correctly with NO plugin too, not only as an input to one.
 *
 * Scope, deliberately as narrow as the four adapters' own SEO-B non-interference boundary already
 * enforces (see NoFrontendSeoOutputTest.php, updated this wave to allow exactly this file, and
 * only this file, to touch the two hooks below): document TITLE and meta DESCRIPTION only.
 * Canonical, robots, Open Graph, Twitter, and schema/JSON-LD remain permanently out of scope —
 * WordPress core already emits a correct canonical on its own (verified live via a real E2E), and
 * building a competing implementation of the rest is a separate, undecided product question this
 * class does not touch.
 *
 * Mechanism (both are WordPress core's own official APIs, never a template/theme override):
 *  - `pre_get_document_title` — the standard full-override hook `wp_get_document_title()` checks
 *    FIRST; returning a non-empty string here is used AS-IS, no further processing, no automatic
 *    site-name suffix. This is deliberate: the owner's contract is "document title = SeoTitle",
 *    not "SeoTitle plus whatever WordPress would have appended."
 *  - `wp_head` — WordPress has no core filter for meta description at all (that gap is exactly
 *    why Yoast/Rank Math/etc. exist); `wp_head` is the same, ordinary hook any theme already uses
 *    to add arbitrary `<head>` markup. Output is capped to at most one `<meta name="description">`
 *    tag, only for a FeedCentral-managed singular Post that has a real, non-empty suggestion.
 *
 * No "manual value wins" precedence exists here, unlike the four plugin adapters: WordPress core
 * itself has no native per-post "SEO title"/"meta description" field for a human editor to have
 * set in the first place (a plain `post_title` edit is a DIFFERENT, editorial field — see the
 * class doc comment's own title/H1 contract). The suggestion is used whenever it is non-empty;
 * "no suggestion at all" (an old post materialized before these meta keys existed, or the article
 * genuinely has no title at all) degrades to WordPress's own normal default — never a broken or
 * empty custom tag.
 *
 * Detection (mirrors the other four adapters' own injectable-constant-reader pattern exactly):
 * active only when NONE of `WPSEO_VERSION`/`RANK_MATH_VERSION`/`AIOSEO_VERSION`/`SEOPRESS_VERSION`
 * is defined — the same real, plugin-load-time constants those adapters already use, never a
 * folder-name/file-existence check (which would false-positive on an installed-but-inactive
 * plugin). `register_hooks()` is a genuine no-op whenever any one of the four is active — the
 * standalone fallback and a supported plugin's own adapter can never both render output for the
 * same request.
 *
 * Failure isolation (LOCKED, same discipline as every other adapter): every callback is wrapped
 * in try/catch. A title-resolution failure degrades to WordPress's own default title. A
 * meta-description failure emits nothing at all — never a broken page, never a malformed tag.
 */

use NewsCentralConnector\Sync\Post_Meta_Keys;

final class Standalone_Seo_Adapter {

	/** @var callable */
	private $any_supported_plugin_active_check;

	/** @param callable|null $any_supported_plugin_active_check Injectable so tests can simulate any combination of the four supported plugins without real, un-resettable define()s. Production always defaults to the real check. */
	public function __construct( ?callable $any_supported_plugin_active_check = null ) {
		$this->any_supported_plugin_active_check = $any_supported_plugin_active_check ?: function () {
			return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' );
		};
	}

	/** @return bool True only when none of the four supported SEO plugins is active. */
	public function is_active() {
		return ! (bool) call_user_func( $this->any_supported_plugin_active_check );
	}

	/**
	 * Safe to call unconditionally, every runtime context, every request — a genuine no-op
	 * whenever any supported SEO plugin is active. add_filter()/add_action() de-duplicate an
	 * identical (hook, callback, priority) registration, so calling this more than once in the
	 * same request never accumulates duplicate output.
	 */
	public function register_hooks() {
		if ( ! $this->is_active() ) {
			return;
		}
		add_filter( 'pre_get_document_title', array( $this, 'filter_document_title' ) );
		add_action( 'wp_head', array( $this, 'render_meta_description' ) );
	}

	/** @param string $title WordPress core's own already-resolved default title for the current request. */
	public function filter_document_title( $title ) {
		try {
			$post_id = $this->resolve_feedcentral_post_id();
			if ( null === $post_id ) {
				return $title;
			}
			$suggestion = (string) get_post_meta( $post_id, Post_Meta_Keys::SEO_TITLE_SUGGESTION, true );
			return '' !== $suggestion ? $suggestion : $title;
		} catch ( \Throwable $e ) {
			// Failure isolation (LOCKED) — WordPress's own default title passes through unchanged.
			return $title;
		}
	}

	/** Echoes at most one `<meta name="description">` tag, or nothing at all. */
	public function render_meta_description() {
		try {
			$post_id = $this->resolve_feedcentral_post_id();
			if ( null === $post_id ) {
				return;
			}
			$suggestion = (string) get_post_meta( $post_id, Post_Meta_Keys::SEO_DESCRIPTION_SUGGESTION, true );
			if ( '' === $suggestion ) {
				return;
			}
			echo '<meta name="description" content="' . esc_attr( $suggestion ) . '" />' . "\n";
		} catch ( \Throwable $e ) {
			// Failure isolation (LOCKED) — no tag at all, never a broken/empty one.
		}
	}

	/**
	 * @return int|null The current singular Post's id, ONLY if it is one this plugin actually
	 *   materialized (carries Post_Meta_Keys::ARTICLE_ID) — null for every other page (archives,
	 *   pages, non-FeedCentral posts, anything not a single 'post'). Identical scoping to every
	 *   other adapter's own resolve_feedcentral_post_id() — deliberately not a shared helper (see
	 *   Seo_Suggestion's own doc comment on why this module keeps its pieces independently
	 *   testable rather than sharing implementation).
	 */
	private function resolve_feedcentral_post_id() {
		if ( ! is_singular( 'post' ) ) {
			return null;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return null;
		}
		$article_id = get_post_meta( $post_id, Post_Meta_Keys::ARTICLE_ID, true );
		return '' !== (string) $article_id ? (int) $post_id : null;
	}
}
