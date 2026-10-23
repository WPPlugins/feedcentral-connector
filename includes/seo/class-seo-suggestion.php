<?php
namespace NewsCentralConnector\Seo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO-B — the minimal neutral foundation future SEO-C/D/E (Yoast/Rank Math/AIOSEO) adapters can
 * safely consume. This class computes FeedCentral's own INITIAL suggested SEO title/description
 * from data already available on a Central feed item. It has ZERO knowledge of, and zero
 * dependency on, any SEO plugin's classes/constants/storage — see the architecture scan in
 * tests/Architecture/NoFrontendSeoOutputTest.php, which enforces this boundary permanently.
 *
 * This class deliberately does NOT: render anything, write any postmeta, persist anything, call
 * OpenAI or any AI provider, generate canonical URLs/robots directives/Open Graph/Twitter/schema
 * data, or score/analyze content in any way (no 0-100 scores, no keyword density, no readability
 * analysis). See DECISIONS.md's SEO-A/SEO-B entry for the full, deliberately narrow boundary.
 *
 * SEO ownership model (LOCKED, mirrors the Publishing Policy wave's own philosophy): FeedCentral
 * may provide an INITIAL suggested value the moment a Post is first materialized. Once a
 * human/SEO-plugin/site has taken ownership of that value, FeedCentral must not silently
 * overwrite it. "Has ownership been taken" is necessarily detected differently per storage
 * target: a plain WordPress field (post_excerpt) uses the hash-based mechanism already
 * implemented in Article_Materializer (mirroring its own existing title/content conflict
 * detection); a specific SEO plugin's own storage/API needs its OWN adapter-specific detection —
 * deliberately NOT built here, deferred to SEO-C/D/E, since each plugin's storage model differs
 * (Yoast: real postmeta plus a cached Indexables table; Rank Math: real postmeta; AIOSEO: a
 * private custom database table postmeta only shadows for compatibility — see the SEO/H1 Design
 * Lock). This class exists so that future work, not this one.
 *
 * Naming: deliberately never uses the bare word "canonical" for anything here — this codebase
 * already uses "canonical" to mean Central's non-AI-rewritten title/description fields (see
 * Article_Materializer's own doc comments), an unrelated, pre-existing sense that would collide
 * with an SEO "canonical URL" if reused casually.
 *
 * Automatic SEO Pipeline wave — TITLE OWNERSHIP CORRECTION (owner decision, LOCKED, see
 * DECISIONS.md): `title_suggestion()`/`description_suggestion()` are REVERTED to their original,
 * pre-"SEO Intelligence Phase 5" behavior — the deterministic canonical-title/`wp_trim_words()`
 * algorithm ONLY, never preferring `effectiveSeoTitle`/`effectiveSeoDescription`. That earlier
 * precedence step (making `post_title`/`post_excerpt` themselves become the SEO-optimized text)
 * conflated two semantically different fields: `GeneratedTitle`/`GeneratedDescription` (the
 * visible editorial Article title/excerpt/H1) and `SeoTitle`/`SeoDescription` (search-engine
 * metadata) — the owner's explicit contract is that an SEO title MAY equal the editorial title
 * when appropriate, but must never AUTOMATICALLY replace it merely because one exists.
 * `Article_Materializer::sanitized_title()` was reverted to match (dropped its own separate
 * `effectiveSeoTitle` precedence step) — see that method's own doc comment.
 *
 * The REAL SEO-preferring suggestion now lives in `seo_title_suggestion()`/
 * `seo_description_suggestion()` below — called ONCE by `Article_Materializer` at materialize
 * time and persisted into `Post_Meta_Keys::SEO_TITLE_SUGGESTION`/`SEO_DESCRIPTION_SUGGESTION`
 * (independent of, never written to, `post_title`/`post_excerpt`), which is what every SEO plugin
 * adapter (Yoast/Rank Math/AIOSEO/SEOPress) now reads for its own suggestion — see each adapter's
 * own updated doc comment. This is what makes it possible for the SEO title to genuinely differ
 * from the visible Article title without ever touching it.
 *
 * Ownership Mode C (Plugin Managed) needs no WordPress-side code at all — Central simply never
 * generates for a Mode-C Site, so `effectiveSeoTitle`/`effectiveSeoDescription` are absent from
 * the feed and `seo_title_suggestion()`/`seo_description_suggestion()` degrade transparently to
 * the same canonical algorithm every Site already gets.
 */

final class Seo_Suggestion {

	/** A conventional, deliberately modest excerpt/description length — not a hard platform limit. */
	const DESCRIPTION_WORD_COUNT = 40;

	private function __construct() {
	}

	/**
	 * @param array<string,mixed> $item One decoded Central_Client::feed() item row.
	 * @return string Plain text. Same effective-first/title-fallback precedence as
	 *   Article_Materializer::sanitized_title() — a deliberately SEPARATE implementation (not a
	 *   shared call) so this class has no dependency on Article_Materializer, and so a future
	 *   change to one never silently changes the other's already-tested behavior. NEVER prefers
	 *   effectiveSeoTitle — see seo_title_suggestion() below for that.
	 */
	public static function title_suggestion( array $item ) {
		$title = isset( $item['effectiveTitle'] ) && is_string( $item['effectiveTitle'] ) && '' !== $item['effectiveTitle']
			? $item['effectiveTitle']
			: ( isset( $item['title'] ) ? (string) $item['title'] : '' );
		return sanitize_text_field( $title );
	}

	/**
	 * Automatic SEO Pipeline wave — the REAL SEO-title suggestion: prefers Central's AI-generated
	 * `effectiveSeoTitle` when present, falling back to the SAME canonical algorithm
	 * title_suggestion() uses when absent (Ownership Mode C, an older Central, or a Site whose SEO
	 * generation was skipped/rejected) — never empty for any Article that has SOME title.
	 *
	 * @param array<string,mixed> $item One decoded Central_Client::feed() item row.
	 * @return string Plain text.
	 */
	public static function seo_title_suggestion( array $item ) {
		if ( isset( $item['effectiveSeoTitle'] ) && is_string( $item['effectiveSeoTitle'] ) && '' !== $item['effectiveSeoTitle'] ) {
			return sanitize_text_field( $item['effectiveSeoTitle'] );
		}
		return self::title_suggestion( $item );
	}

	/**
	 * @param array<string,mixed> $item One decoded Central_Client::feed() item row.
	 * @param int                 $num_words Word budget passed to wp_trim_words() — WordPress's
	 *   own native, idiomatic excerpt-trimming mechanism, deliberately reused rather than a
	 *   hand-rolled character-based truncator.
	 * @return string Plain text (sanitize_text_field() strips all tags BEFORE trimming — the same
	 *   escaping-before-processing discipline Article_Materializer::built_content() already uses,
	 *   so hostile upstream markup such as "<h1>Injected</h1>" can never survive as a real tag
	 *   here either — see NoFrontendSeoOutputTest.php / ArticleMaterializerTest.php's heading-
	 *   injection tests). Empty string if no suitable description exists — never a fabricated
	 *   value. NEVER prefers effectiveSeoDescription — see seo_description_suggestion() below for
	 *   that.
	 */
	public static function description_suggestion( array $item, $num_words = self::DESCRIPTION_WORD_COUNT ) {
		$description = isset( $item['effectiveDescription'] ) && is_string( $item['effectiveDescription'] ) && '' !== $item['effectiveDescription']
			? $item['effectiveDescription']
			: ( isset( $item['description'] ) && is_string( $item['description'] ) ? $item['description'] : '' );

		$description = sanitize_text_field( $description );
		if ( '' === $description ) {
			return '';
		}

		return wp_trim_words( $description, (int) $num_words );
	}

	/**
	 * Automatic SEO Pipeline wave — the REAL SEO-description suggestion: prefers Central's
	 * AI-generated `effectiveSeoDescription` when present (already crafted to its own owner-locked
	 * character bound, 140-160 chars target, never a raw article-body excerpt — used AS-IS, no
	 * wp_trim_words() re-truncation, which would risk cutting an already-length-correct string at
	 * an unrelated point), falling back to the SAME canonical wp_trim_words() algorithm
	 * description_suggestion() uses when absent.
	 *
	 * @param array<string,mixed> $item One decoded Central_Client::feed() item row.
	 * @param int                 $num_words Word budget passed through to description_suggestion()'s own fallback path.
	 * @return string Plain text.
	 */
	public static function seo_description_suggestion( array $item, $num_words = self::DESCRIPTION_WORD_COUNT ) {
		if ( isset( $item['effectiveSeoDescription'] ) && is_string( $item['effectiveSeoDescription'] ) && '' !== $item['effectiveSeoDescription'] ) {
			return sanitize_text_field( $item['effectiveSeoDescription'] );
		}
		return self::description_suggestion( $item, $num_words );
	}
}
