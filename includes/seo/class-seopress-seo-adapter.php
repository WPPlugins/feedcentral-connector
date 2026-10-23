<?php
namespace NewsCentralConnector\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO-G — SEOPress compatibility. A dedicated, self-contained adapter, deliberately NOT merged
 * with Yoast_Seo_Adapter/Rank_Math_Seo_Adapter/Aioseo_Seo_Adapter — SEOPress's own hook names and
 * postmeta keys are independently re-derived facts, not a shared "SEO plugin" abstraction (see
 * this project's own explicit "no generic write_seo_postmeta($plugin, ...)" boundary —
 * DECISIONS.md).
 *
 * Mechanism (FACT — official SEOPress hook docs, seopress.org/support/hooks/filter-meta-title/
 * and seopress.org/support/hooks/filter-meta-description/, re-verified this wave, and FACT —
 * SEOPress's own current `wp-seopress-public` GitHub source,
 * inc/functions/options-titles-metas.php's `seopress_titles_the_title()` /
 * `seopress_titles_the_description_content()`): `seopress_titles_title` and `seopress_titles_desc`
 * are the current, officially documented output filters for the frontend title/meta-description —
 * single-argument callbacks (`function( $title )` / `function( $description )`), no post-id
 * parameter, the same shape as Yoast's `wpseo_title`/Rank Math's `rank_math/frontend/title`. Real
 * call sites confirmed directly in SEOPress's own source:
 * `if ( has_filter( 'seopress_titles_title' ) ) { $tpl = apply_filters( 'seopress_titles_title', $tpl ); }`
 * (and the description equivalent) — both already-template-resolved strings by the time the filter
 * fires, exactly mirroring the other three adapters' own "flat, already-resolved string" contract.
 *
 * Direct-postmeta vs. filter, decided (RECOMMENDATION, same reasoning shape as SEO-D's Rank Math
 * decision, independently re-derived from SEOPress's own facts): `_seopress_titles_title` /
 * `_seopress_titles_desc` ARE confirmed genuine, real, per-post manual-override storage (read
 * directly via `get_post_meta( $post->ID, '_seopress_titles_title', true )` in SEOPress's own
 * `options-titles-metas.php`) — direct writes were considered and rejected as the PRIMARY mechanism
 * for the same reason as every sibling adapter: doing so safely would require NEW FeedCentral-side
 * provenance tracking (an ownership hash) purely to distinguish "FeedCentral's own last-written
 * suggestion" from "a genuine manual edit," which the filter-based design needs none of — it reads
 * SEOPress's own postmeta emptiness as the complete, sufficient manual-override signal (empty =
 * nobody, including FeedCentral, has ever set it via SEOPress's own model) and persists nothing new.
 *
 * Template variables (RECOMMENDATION): SEOPress's title/description fields commonly support dynamic
 * variables (e.g. `%%post_title%%`, `%%sep%%`, `%%sitetitle%%`) resolved by SEOPress's OWN engine
 * before these filters ever fire — this adapter supplies a flat, already-resolved string
 * (`post_title`/`post_excerpt`) and never attempts to reproduce that resolution, identical in kind
 * to the disclosed Yoast/Rank Math/AIOSEO Title-Template limitations.
 *
 * Semantic source: reuses the materialized Post's own `post_title`/`post_excerpt` directly — no
 * `Seo_Suggestion` call at render time (no Central feed item exists any more by then), exactly
 * mirroring the other three adapters' own reasoning.
 *
 * Detection (LOCKED): `defined('SEOPRESS_VERSION')` — confirmed via SEOPress's own current
 * `seopress.php` bootstrap source (`define( 'SEOPRESS_VERSION', '...' )` at file-scope, immediately
 * after the ABSPATH guard, before any hook or class instantiation), the exact same class of stable,
 * documented, early-defined version constant `WPSEO_VERSION`/`RANK_MATH_VERSION`/`AIOSEO_VERSION`
 * are. Injectable via the constructor, mirroring every sibling adapter's own pattern. No stored
 * "SEOPress active" flag — pure runtime detection.
 *
 * Failure isolation (LOCKED): every filter callback wrapped in try/catch — a failure degrades to
 * "SEOPress's own already-resolved value passes through unchanged," never a broken page.
 *
 * Coexistence with Yoast_Seo_Adapter/Rank_Math_Seo_Adapter/Aioseo_Seo_Adapter (evaluated, no STOP
 * condition — same reasoning shape as SEO-D's/SEO-E's own coexistence audits): all four adapters
 * hook entirely separate, non-overlapping filter chains on four separate plugins' own independent
 * rendering pipelines — no shared state or call path between any of them. If more than one is
 * simultaneously active (not a supported configuration, not FeedCentral's responsibility to
 * arbitrate), each adapter independently and correctly supplies the SAME underlying suggestion
 * (`post_title`/`post_excerpt`) to its own target plugin only.
 *
 * Explicitly, permanently OUT OF SCOPE for this class (see DECISIONS.md's SEO-G entry): canonical
 * URL, robots/indexability, Open Graph, Twitter, schema/JSON-LD — no filter for any of them is
 * registered here, enforced permanently by tests/Architecture/NoFrontendSeoOutputTest.php's static
 * scan.
 */

use NewsCentralConnector\Sync\Post_Meta_Keys;

final class Seopress_Seo_Adapter {

	const TITLE_META    = '_seopress_titles_title';
	const METADESC_META = '_seopress_titles_desc';

	/** @var callable */
	private $is_active_check;

	/** @param callable|null $is_active_check Injectable so tests can simulate "SEOPress is active" without a real, un-resettable define(). Production always defaults to the real check. */
	public function __construct( ?callable $is_active_check = null ) {
		$this->is_active_check = $is_active_check ?: function () {
			return defined( 'SEOPRESS_VERSION' );
		};
	}

	public function is_active() {
		return (bool) call_user_func( $this->is_active_check );
	}

	/**
	 * Safe to call unconditionally, every runtime context, every request — a genuine no-op when
	 * SEOPress is inactive (pure runtime detection, no stored flag). Idempotent in the sense that
	 * matters: WordPress's own add_filter() de-duplicates an identical (hook, callback, priority)
	 * registration, so calling this more than once in the same request never accumulates duplicate
	 * hook firings.
	 */
	public function register_hooks() {
		if ( ! $this->is_active() ) {
			return;
		}
		add_filter( 'seopress_titles_title', array( $this, 'filter_title' ) );
		add_filter( 'seopress_titles_desc', array( $this, 'filter_metadesc' ) );
	}

	/** @param string $title SEOPress's own already-resolved title for the current request. */
	public function filter_title( $title ) {
		return $this->maybe_suggest( $title, self::TITLE_META, Post_Meta_Keys::SEO_TITLE_SUGGESTION );
	}

	/** @param string $description SEOPress's own already-resolved meta description for the current request. */
	public function filter_metadesc( $description ) {
		return $this->maybe_suggest( $description, self::METADESC_META, Post_Meta_Keys::SEO_DESCRIPTION_SUGGESTION );
	}

	private function maybe_suggest( $current_value, $seopress_meta_key, $suggestion_meta_key ) {
		try {
			$post_id = $this->resolve_feedcentral_post_id();
			if ( null === $post_id ) {
				return $current_value;
			}

			$manual_value = get_post_meta( $post_id, $seopress_meta_key, true );
			if ( '' !== (string) $manual_value ) {
				return $current_value; // an explicit editor value (or SEOPress's own prior resolution) always wins.
			}

			$suggestion = (string) get_post_meta( $post_id, $suggestion_meta_key, true );

			return '' !== $suggestion ? $suggestion : $current_value;
		} catch ( \Throwable $e ) {
			// Failure isolation (LOCKED) — never let an SEO suggestion failure affect frontend
			// output at all; SEOPress's own already-resolved value simply passes through.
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
