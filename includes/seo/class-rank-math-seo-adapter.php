<?php
namespace NewsCentralConnector\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO-D — Rank Math SEO compatibility. A dedicated, self-contained adapter, deliberately NOT
 * merged with Yoast_Seo_Adapter — the two plugins' hook names, postmeta keys, and (per this
 * wave's own research) storage-safety reasoning are all independent facts, not a shared "SEO
 * plugin" abstraction (see this project's own explicit "no generic write_seo_postmeta($plugin,
 * ...)" boundary — DECISIONS.md).
 *
 * Mechanism (FACT — official Rank Math docs, rankmath.com/kb/filters-hooks-api-developer/,
 * re-verified this session, and FACT — Rank Math's own current `seo-by-rank-math` GitHub source):
 * `rank_math/frontend/title` and `rank_math/frontend/description` are the current, officially
 * documented output filters for the frontend title/meta-description — single-argument callbacks
 * (`function( $title )` / `function( $description )`), no post-id parameter, same shape as Yoast's
 * `wpseo_title`.
 *
 * Direct-postmeta vs. filter, decided (RECOMMENDATION, reasoned from this session's research —
 * not a blind copy of the Yoast adapter's choice): `rank_math_title`/`rank_math_description`
 * ARE confirmed genuine, real, per-post storage (unlike AIOSEO's compatibility-only shadow
 * postmeta) — direct writes were seriously considered. Rejected as the PRIMARY mechanism for two
 * independent reasons: (1) Rank Math has its own transient-based caching layer (confirmed for its
 * sitemap output; Rank Math's own support KB separately documents a "Database Tools > Remove Rank
 * Math Transients" fix for settings/postmeta changes "not reflecting" — a smaller-scale but real
 * analogue of Yoast's Indexables-staleness risk, not as architecturally-confirmed but not ruled
 * out either); (2) safely tracking "is the current non-empty postmeta value FeedCentral's own
 * last-written suggestion, or a genuine manual edit" would require NEW FeedCentral-side
 * persistence (an ownership hash, exactly like Post_Meta_Keys::EXCERPT_HASH) purely to distinguish
 * those two cases — Rank Math's own postmeta carries no such provenance marker itself. The
 * filter-based design needs neither: it reads Rank Math's OWN postmeta emptiness as the complete,
 * sufficient manual-override signal (empty = nobody, including FeedCentral, has ever set it via
 * Rank Math's own model) and persists nothing new. Same reasoning shape as the Yoast adapter,
 * independently re-derived from Rank Math's own distinct facts, not copied uncritically.
 *
 * Trade-off, disclosed (identical in kind to the Yoast adapter's own, independently confirmed
 * true for Rank Math by the real runtime gate — see VALIDATION.md): FeedCentral's suggestion
 * never appears pre-filled inside Rank Math's own Edit-Post metabox fields (only in actual
 * rendered output), since a filter influences output, not stored, editor-visible state.
 *
 * Template variables (RECOMMENDATION): Rank Math's title/description fields commonly support
 * template variables (e.g. `%title%`, `%sitename%`, `%sep%`) resolved by Rank Math's OWN engine
 * before these filters ever fire — this adapter supplies a flat, already-resolved string
 * (`post_title`/`post_excerpt`) and never attempts to reproduce Rank Math's own variable/template
 * substitution. Confirmed by the real runtime gate: when FeedCentral's suggestion applies, the
 * site's own Title/description template formatting (e.g. an automatic separator/sitename suffix a
 * genuinely Rank-Math-resolved value would carry) is bypassed for that value, identical in kind to
 * the disclosed Yoast Title-Template limitation — not fixed here, for the same reason (would
 * require duplicating Rank Math's own templating engine, explicitly out of scope).
 *
 * Automatic SEO Pipeline wave — TITLE OWNERSHIP CORRECTION: reads
 * `Post_Meta_Keys::SEO_TITLE_SUGGESTION`/`SEO_DESCRIPTION_SUGGESTION` (FeedCentral's own
 * persisted SEO-specific suggestion), never `post_title`/`post_excerpt` directly — see
 * Yoast_Seo_Adapter's own updated doc comment for the full reasoning (`post_title`/`post_excerpt`
 * are now always the editorial title/excerpt, never the SEO-optimized text).
 *
 * Detection (LOCKED): `defined('RANK_MATH_VERSION')` — confirmed via Rank Math's own current
 * `rank-math.php` bootstrap source (`define( 'RANK_MATH_VERSION', $this->version )`), the exact
 * same class of stable, documented version constant Yoast's `WPSEO_VERSION` is. Injectable via the
 * constructor for tests, mirroring both `Config\Credential_Store` and `Yoast_Seo_Adapter`'s own
 * pattern. No stored "Rank Math active" flag — pure runtime detection.
 *
 * Failure isolation (LOCKED): every filter callback wrapped in try/catch — a failure degrades to
 * "Rank Math's own already-resolved value passes through unchanged," never a broken page.
 *
 * Coexistence with Yoast_Seo_Adapter (evaluated, no STOP condition — see DECISIONS.md's SEO-D
 * entry for the full reasoning): the two adapters hook entirely separate, non-overlapping filter
 * chains on entirely separate plugins' own independent rendering pipelines (`wpseo_title` vs.
 * `rank_math/frontend/title`) — there is no shared state or call path between them. If both Yoast
 * and Rank Math happen to be simultaneously active (not a supported configuration, and not
 * FeedCentral's responsibility to arbitrate), each adapter independently and correctly supplies
 * the SAME underlying suggestion (`post_title`/`post_excerpt`) to its own target plugin — this is
 * never "FeedCentral outputting two different values," only "the same FeedCentral value offered
 * consistently to whichever plugin(s) ask for it." Confirmed empirically by the real runtime gate.
 *
 * Explicitly, permanently OUT OF SCOPE for this class (see DECISIONS.md's SEO-D entry): canonical
 * URL, robots/indexability, Open Graph, Twitter, schema/JSON-LD — no filter for any of them is
 * registered here, enforced permanently by tests/Architecture/NoFrontendSeoOutputTest.php's static
 * scan.
 */

use NewsCentralConnector\Sync\Post_Meta_Keys;

final class Rank_Math_Seo_Adapter {

	const TITLE_META    = 'rank_math_title';
	const METADESC_META = 'rank_math_description';

	/** @var callable */
	private $is_active_check;

	/** @param callable|null $is_active_check Injectable so tests can simulate "Rank Math is active" without a real, un-resettable define(). Production always defaults to the real check. */
	public function __construct( ?callable $is_active_check = null ) {
		$this->is_active_check = $is_active_check ?: function () {
			return defined( 'RANK_MATH_VERSION' );
		};
	}

	public function is_active() {
		return (bool) call_user_func( $this->is_active_check );
	}

	/**
	 * Safe to call unconditionally, every runtime context, every request — a genuine no-op when
	 * Rank Math is inactive (pure runtime detection, no stored flag). Idempotent in the sense that
	 * matters: WordPress's own add_filter() de-duplicates an identical (hook, callback, priority)
	 * registration, so calling this more than once in the same request never accumulates duplicate
	 * hook firings.
	 */
	public function register_hooks() {
		if ( ! $this->is_active() ) {
			return;
		}
		add_filter( 'rank_math/frontend/title', array( $this, 'filter_title' ) );
		add_filter( 'rank_math/frontend/description', array( $this, 'filter_metadesc' ) );
	}

	/** @param string $title Rank Math's own already-resolved title for the current request. */
	public function filter_title( $title ) {
		return $this->maybe_suggest( $title, self::TITLE_META, Post_Meta_Keys::SEO_TITLE_SUGGESTION );
	}

	/** @param string $description Rank Math's own already-resolved meta description for the current request. */
	public function filter_metadesc( $description ) {
		return $this->maybe_suggest( $description, self::METADESC_META, Post_Meta_Keys::SEO_DESCRIPTION_SUGGESTION );
	}

	private function maybe_suggest( $current_value, $rank_math_meta_key, $suggestion_meta_key ) {
		try {
			$post_id = $this->resolve_feedcentral_post_id();
			if ( null === $post_id ) {
				return $current_value;
			}

			$manual_value = get_post_meta( $post_id, $rank_math_meta_key, true );
			if ( '' !== (string) $manual_value ) {
				return $current_value; // an explicit editor value (or Rank Math's own prior resolution) always wins.
			}

			$suggestion = (string) get_post_meta( $post_id, $suggestion_meta_key, true );

			return '' !== $suggestion ? $suggestion : $current_value;
		} catch ( \Throwable $e ) {
			// Failure isolation (LOCKED) — never let an SEO suggestion failure affect frontend
			// output at all; Rank Math's own already-resolved value simply passes through.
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
