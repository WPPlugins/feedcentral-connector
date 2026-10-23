<?php
namespace NewsCentralConnector\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO-C — Yoast SEO compatibility. Registers the two current, OFFICIALLY DOCUMENTED Yoast output
 * filters (developer.yoast.com's own Titles API / Descriptions API pages — re-verified this
 * session) rather than writing `_yoast_wpseo_title`/`_yoast_wpseo_metadesc` postmeta directly.
 *
 * Why filters, not direct postmeta writes (re-verified this session, confirmed via Yoast's own
 * current `wordpress-seo` source — the presenter classes still call
 * `apply_filters( 'wpseo_metadesc', $meta_description, $this->presentation )` on the Indexables-
 * era rendering path): Yoast's Indexables architecture (introduced v14, overhauled again v20.2)
 * computes and CACHES SEO output into a separate `yoast_indexable` database table; there are
 * multiple still-open reports on Yoast's own GitHub of a direct `update_post_meta()` write not
 * reliably propagating into that cache without an explicit reindex. Filters compute at render
 * time, on the same code path Yoast itself already uses, and are immune to that staleness risk
 * entirely — this is the current official mechanism, not merely the prior turn's assumption.
 *
 * KNOWN, DISCLOSED LIMITATION (found this session, not resolved — flagged for the real-runtime
 * gate, see VALIDATION.md): Yoast's REST field `yoast_head_json` (used by block-theme/Site-Editor
 * previews and any headless/JS-driven consumer) uses a DIFFERENT internal code path than the
 * classic `wp_head` frontend render — confirmed, for a different filter
 * (`wpseo_json_ld_output`/schema), that this REST path does NOT apply that filter at all. Whether
 * `wpseo_title`/`wpseo_metadesc` are equally applied on the `yoast_head_json` path could not be
 * confirmed or refuted from documentation/source research alone this session — this is exactly the
 * kind of gap only a real WordPress+Yoast runtime proves. The classic frontend path (what the vast
 * majority of real page views/search-engine crawls actually see) IS proven safe by this design.
 *
 * Semantic source: deliberately does NOT call Seo_Suggestion at render time — no Central feed item
 * exists any more by then (it was consumed into the Post at materialize() time and discarded).
 *
 * Automatic SEO Pipeline wave — TITLE OWNERSHIP CORRECTION: reads
 * `Post_Meta_Keys::SEO_TITLE_SUGGESTION`/`SEO_DESCRIPTION_SUGGESTION` — FeedCentral's own
 * persisted SEO-specific suggestion, computed via `Seo_Suggestion::seo_title_suggestion()`/
 * `seo_description_suggestion()` at materialize time (see `Article_Materializer::write_meta()`).
 * PREVIOUSLY this reused `post_title`/`post_excerpt` directly — that only worked because a now-
 * reverted precedence step in `Article_Materializer` had made those WordPress-native fields
 * themselves become the SEO-optimized text; `post_title`/`post_excerpt` are now ALWAYS the
 * editorial title/excerpt (`GeneratedTitle`/`GeneratedDescription`), so reusing them here would
 * silently feed Yoast the wrong (non-SEO-optimized) value whenever a real `effectiveSeoTitle`/
 * `effectiveSeoDescription` differs from the editorial one — see DECISIONS.md for the full
 * ownership-correction reasoning.
 *
 * Manual-edit precedence (LOCKED, owner rule — "manual user value wins"): Yoast's own
 * `_yoast_wpseo_title`/`_yoast_wpseo_metadesc` postmeta ARE genuine, real, editor-facing storage
 * (confirmed, unlike AIOSEO's compatibility-only shadow postmeta) — empty means "no per-post
 * manual override has ever been set" (Yoast's own title/description TEMPLATE settings, if any, are
 * stored elsewhere, never in this per-post key), non-empty means an editor (or a prior real Yoast
 * write) explicitly owns it. Checked fresh on every filter invocation — no FeedCentral-side
 * "did I set this" flag is stored anywhere; Yoast's own postmeta state already answers the
 * question.
 *
 * Detection (LOCKED): `defined('WPSEO_VERSION')`, Yoast's own documented, stable version constant
 * — injectable via the constructor for tests, mirroring Config\Credential_Store's own
 * injectable-constant-reader pattern (a raw PHP `define()` cannot be un-set within one test
 * process). No hard dependency: `register_hooks()` is a pure no-op when Yoast is inactive, and this
 * class is never referenced from the plugin header or any required-dependency check.
 *
 * Failure isolation (LOCKED): every filter callback is wrapped in try/catch — a failure here
 * degrades to "no FeedCentral suggestion, Yoast's own normal value passes through unchanged,"
 * never a broken page or a broken sync.
 *
 * Explicitly, permanently OUT OF SCOPE for this class (see DECISIONS.md's SEO-C entry): canonical
 * URL, robots/indexability, Open Graph, Twitter, schema/JSON-LD — no filter for any of them is
 * registered here, enforced permanently by tests/Architecture/NoFrontendSeoOutputTest.php's static
 * scan.
 */

use NewsCentralConnector\Sync\Post_Meta_Keys;

final class Yoast_Seo_Adapter {

	const TITLE_META    = '_yoast_wpseo_title';
	const METADESC_META = '_yoast_wpseo_metadesc';

	/** @var callable */
	private $is_active_check;

	/** @param callable|null $is_active_check Injectable so tests can simulate "Yoast is active" without a real, un-resettable define(). Production always defaults to the real check. */
	public function __construct( ?callable $is_active_check = null ) {
		$this->is_active_check = $is_active_check ?: function () {
			return defined( 'WPSEO_VERSION' );
		};
	}

	public function is_active() {
		return (bool) call_user_func( $this->is_active_check );
	}

	/**
	 * Safe to call unconditionally, every runtime context, every request — a genuine no-op when
	 * Yoast is inactive (§ "prefer runtime detection," no stored "Yoast active" flag anywhere).
	 * Idempotent in the sense that matters: WordPress's own add_filter() de-duplicates an identical
	 * (hook, callback, priority) registration, so calling this more than once in the same request
	 * never accumulates duplicate hook firings.
	 */
	public function register_hooks() {
		if ( ! $this->is_active() ) {
			return;
		}
		add_filter( 'wpseo_title', array( $this, 'filter_title' ) );
		add_filter( 'wpseo_metadesc', array( $this, 'filter_metadesc' ) );
	}

	/** @param string $title Yoast's own already-resolved title for the current request. */
	public function filter_title( $title ) {
		return $this->maybe_suggest( $title, self::TITLE_META, Post_Meta_Keys::SEO_TITLE_SUGGESTION );
	}

	/** @param string $description Yoast's own already-resolved meta description for the current request. */
	public function filter_metadesc( $description ) {
		return $this->maybe_suggest( $description, self::METADESC_META, Post_Meta_Keys::SEO_DESCRIPTION_SUGGESTION );
	}

	private function maybe_suggest( $current_value, $yoast_meta_key, $suggestion_meta_key ) {
		try {
			$post_id = $this->resolve_feedcentral_post_id();
			if ( null === $post_id ) {
				return $current_value;
			}

			$manual_value = get_post_meta( $post_id, $yoast_meta_key, true );
			if ( '' !== (string) $manual_value ) {
				return $current_value; // an explicit editor value (or Yoast's own prior resolution) always wins.
			}

			$suggestion = (string) get_post_meta( $post_id, $suggestion_meta_key, true );

			return '' !== $suggestion ? $suggestion : $current_value;
		} catch ( \Throwable $e ) {
			// Failure isolation (LOCKED) — never let an SEO suggestion failure affect frontend
			// output at all; Yoast's own already-resolved value simply passes through.
			return $current_value;
		}
	}

	/**
	 * @return int|null The current singular Post's id, ONLY if it is one this plugin actually
	 *   materialized (carries Post_Meta_Keys::ARTICLE_ID) — null for every other page (archives,
	 *   pages, non-FeedCentral posts, anything not a single 'post').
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
